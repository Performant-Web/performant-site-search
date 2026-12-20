<?php
/**
 * Covers Cli (SPEC §8 F7, §12).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Cli;
use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Jobs\BuildJob;
use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class CliTest extends WP_UnitTestCase {

	/**
	 * Output lines.
	 *
	 * @var string[]
	 */
	private array $lines = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->posts} WHERE post_type = 'post'" );
		Lock::clear();
		Events::clear();
		delete_option( State::OPTION );
		delete_option( 'perfsearch_settings' );
		update_option( 'perfsearch_db_version', 1 );
		BuildJob::register();
		wp_clear_scheduled_hook( 'perfsearch_job_build' );
		$this->lines = array();
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		Lock::clear();
		Tables::drop_all();
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->posts} WHERE post_type = 'post'" );
		delete_option( 'perfsearch_db_version' );
		wp_clear_scheduled_hook( 'perfsearch_job_build' );
		parent::tear_down();
	}

	private function out(): callable {
		return function ( string $line ): void {
			$this->lines[] = $line;
		};
	}

	private function last(): string {
		return (string) end( $this->lines );
	}

	private function posts( int $n ): void {
		self::factory()->post->create_many( $n, array( 'post_title' => 'Sourdough bread', 'post_content' => 'Flour water salt.' ) );
	}

	private function scheduled(): int {
		return count( _get_cron_array() ? array_filter( _get_cron_array(), fn( $hooks ) => isset( $hooks['perfsearch_job_build'] ) ) : array() );
	}

	public function test_build_twelve_posts() {
		$this->posts( 12 );
		$this->assertSame( 0, ( new Cli() )->run_build( $this->out() ) );
		$this->assertSame( 'Search is on. 12 posts indexed.', $this->last() );
		$state = State::get();
		$this->assertSame( 'ready', $state['index'] );
		$this->assertSame( 12, $state['docs'] );
		$this->assertNull( Lock::current() );
		$this->assertSame( 0, $this->scheduled() );
	}

	public function test_refuses_when_running() {
		$this->posts( 2 );
		$id    = State::request_build();
		$token = Lock::take( 'build' );
		$this->assertSame( 1, ( new Cli() )->run_build( $this->out() ) );
		$this->assertSame( 'A build is already running', $this->last() );
		$this->assertSame( $id, State::get()['build_id'] );
		Lock::free( $token );
	}

	public function test_stalled_build_is_replaced() {
		$this->posts( 2 );
		State::request_build();
		State::write( fn() => array( 'build_requested_at' => time() - 660 ) );
		$this->assertSame( 0, ( new Cli() )->run_build( $this->out() ) );
		$this->assertSame( 'ready', State::get()['index'] );
	}

	public function test_lock_held_hands_over_to_background() {
		$this->posts( 2 );
		$token = Lock::take( 'index' );
		$this->assertSame( 1, ( new Cli() )->run_build( $this->out(), null, 0 ) );
		$this->assertSame( 'Another job of ours is still running; the build will continue in the background', $this->last() );
		$this->assertSame( 1, $this->scheduled() );
		Lock::free( $token );
	}

	public function test_cancel_between_batches() {
		$this->posts( 250 );
		$calls = 0;
		$stop  = function () use ( &$calls ) {
			if ( 1 === ++$calls ) {
				State::write( fn() => array( 'index' => 'stopped', 'stopped_by' => 'cancel' ) );
			}
		};
		$this->assertSame( 1, ( new Cli() )->run_build( $this->out(), $stop ) );
		$this->assertSame( 'The build was cancelled', $this->last() );
		$this->assertNull( Lock::current() );
		$state = State::get();
		$this->assertSame( array( 'stopped', 'cancel' ), array( $state['index'], $state['stopped_by'] ) );
	}

	public function test_newer_build_replaces() {
		$this->posts( 250 );
		$calls = 0;
		$newer = function () use ( &$calls ) {
			if ( 1 === ++$calls ) {
				State::request_build();
			}
		};
		$this->assertSame( 1, ( new Cli() )->run_build( $this->out(), $newer ) );
		$this->assertSame( 'A newer build replaced this one', $this->last() );
	}

	public function test_failing_inserts_stop_the_build() {
		$this->posts( 5 );
		add_filter(
			'query',
			function ( $sql ) {
				if ( str_starts_with( ltrim( $sql ), 'INSERT' ) && str_contains( $sql, Tables::name( 'postings' ) ) ) {
					return 'INSERT INTO nonexistent_table_x VALUES (1)';
				}
				return $sql;
			}
		);
		$this->assertSame( 1, ( new Cli() )->run_build( $this->out() ) );
		$this->assertStringStartsWith( 'The index could not be built: ', $this->last() );
		$state = State::get();
		$this->assertSame( array( 'stopped', 'build_failed' ), array( $state['index'], $state['stopped_by'] ) );
		$this->assertNull( Lock::current() );
	}

	public function test_status_json() {
		$this->posts( 12 );
		$cli = new Cli();
		$cli->run_build( function () {} );
		$this->assertSame( 0, $cli->run_status( 'json', $this->out() ) );
		$data = json_decode( $this->lines[0], true );
		$this->assertSame( 'ready', $data['state'] );
		$this->assertSame( 12, $data['posts'] );
		$this->assertSame( 0, $data['queue'] );
		$this->assertNull( $data['oldest_queued'] );
		$this->assertSame( 'off', $data['counts'] );
		$this->assertIsNumeric( $data['size_mb'] );
		$this->assertCount( 9, $data );
	}

	public function test_status_table_lists_nine_fields_in_order() {
		$this->assertSame( 0, ( new Cli() )->run_status( 'table', $this->out() ) );
		$fields = array_map( fn( $l ) => explode( "\t", $l )[0], array_slice( $this->lines, 1 ) );
		$this->assertSame( array( 'state', 'posts', 'words', 'queue', 'oldest_queued', 'built_at', 'last_error', 'counts', 'size_mb' ), $fields );
	}

	public function test_status_unknown_format() {
		$this->assertSame( 2, ( new Cli() )->run_status( 'xml', $this->out() ) );
		$this->assertSame( 'Unknown format: xml. Use table or json.', $this->last() );
	}

	public function test_status_missing_queue_table() {
		$GLOBALS['wpdb']->query( 'DROP TABLE ' . Tables::name( 'queue' ) );
		$this->assertSame( 1, ( new Cli() )->run_status( 'json', $this->out() ) );
		$this->assertNotSame( '', $this->last() );
	}
}
