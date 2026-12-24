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
use Performant\SiteSearch\Jobs\IndexJob;
use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\Queue;
use Performant\SiteSearch\Searcher;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/e2e/fixtures/search-lab.php';
require_once dirname( __DIR__ ) . '/fixtures/search/create.php';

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

	/**
	 * Rows the search printed, and the format it asked for.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $rows = array();

	/**
	 * The format the search printed its rows in, or null when it printed none.
	 *
	 * @var string|null
	 */
	private ?string $shown = null;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->posts}" );
		Lock::clear();
		Events::clear();
		delete_option( State::OPTION );
		delete_option( 'perfsearch_settings' );
		update_option( 'perfsearch_db_version', 1 );
		BuildJob::register();
		IndexJob::register();
		wp_clear_scheduled_hook( 'perfsearch_job_index' );
		wp_clear_scheduled_hook( 'perfsearch_job_build' );
		$this->lines = array();
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		Lock::clear();
		Tables::drop_all();
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->posts}" );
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

	public function test_build_catches_up_and_wakes_the_index_job() {
		global $wpdb;
		self::factory()->post->create_many( 3, array( 'post_title' => 'Sourdough bread' ) );
		$ids   = get_posts( array( 'fields' => 'ids', 'numberposts' => 3 ) );
		$step  = 0;
		$later = $ids[0];
		$code  = ( new Cli() )->run_build(
			$this->out(),
			function () use ( &$step, $ids, $later, $wpdb ) {
				++$step;
				if ( 1 === $step ) {
					Queue::add( Queue::POST, array( $ids[1], $ids[2] ) );
				}
				if ( 2 === $step ) {
					Queue::add( Queue::POST, array( $later ) );
					$wpdb->query( $wpdb->prepare( 'UPDATE ' . Tables::name( 'queue' ) . ' SET queued = %s WHERE object_id = %d', gmdate( 'Y-m-d H:i:s', time() + 100 ), $later ) );
				}
			}
		);
		$this->assertSame( 0, $code, implode( "\n", $this->lines ) );
		$this->assertSame( 'ready', State::get()['index'] );
		$this->assertSame( 3, State::get()['docs'] );
		$this->assertSame( 1, Queue::stats()['count'] );
		$this->assertNotFalse( wp_next_scheduled( 'perfsearch_job_index' ) );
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

	private function build(): void {
		( new Cli() )->run_build( function () {} );
	}

	private function search( string $text, string $limit = '20', string $format = 'json' ): int {
		$this->rows  = array();
		$this->shown = null;
		return ( new Cli() )->run_search(
			$text,
			$limit,
			$format,
			$this->out(),
			function ( array $rows, string $shown_format ): void {
				$this->rows  = $rows;
				$this->shown = $shown_format;
			}
		);
	}

	public function test_search_ids_are_the_matching_posts() {
		$a = self::factory()->post->create( array( 'post_title' => 'Sourdough bread' ) );
		$b = self::factory()->post->create( array( 'post_title' => 'Sourdough starter' ) );
		$this->build();
		$this->assertSame( 0, $this->search( 'sourdough', '20', 'ids' ) );
		$this->assertSame( 'ids', $this->shown );
		$ids = array_column( $this->rows, 'id' );
		sort( $ids );
		$this->assertSame( array( min( $a, $b ), max( $a, $b ) ), $ids );
		$this->assertSame( array( 1, 2 ), array_column( $this->rows, 'rank' ) );
	}

	public function test_json_rows_have_seven_columns_three_decimal_scores_and_the_limit() {
		$this->posts( 2 );
		$this->build();
		$this->assertSame( 0, $this->search( 'sourdough', '1', 'json' ) );
		$this->assertCount( 1, $this->rows );
		$this->assertSame( array( 'rank', 'id', 'type', 'score', 'matched', 'whole', 'title' ), array_keys( $this->rows[0] ) );
		$this->assertSame( 1, $this->rows[0]['rank'] );
		$this->assertSame( 'post', $this->rows[0]['type'] );
		$this->assertMatchesRegularExpression( '/^\d+\.\d{3}$/', $this->rows[0]['score'] );
	}

	public function test_lab_fixture_ids_are_post_one_then_page_three_in_order() {
		$ids = perfsearch_lab_create_fixture();
		$this->build();
		$this->assertSame( 0, $this->search( 'sourdough', '20', 'ids' ) );
		$this->assertSame( array( $ids[1], $ids[3] ), array_column( $this->rows, 'id' ) );
	}

	public function test_lab_fixture_json_gives_ranks_one_and_two() {
		$ids = perfsearch_lab_create_fixture();
		$this->build();
		$this->assertSame( 0, $this->search( 'sourdough', '20', 'json' ) );
		$this->assertSame( array( 1, 2 ), array_column( $this->rows, 'rank' ) );
		$this->assertSame( array( $ids[1], $ids[3] ), array_column( $this->rows, 'id' ) );
	}

	public function test_search_with_counts_on_writes_no_count_row() {
		global $wpdb;
		update_option( 'perfsearch_settings', array( 'log' => 1 ) );
		perfsearch_lab_create_fixture();
		$this->build();
		$this->assertSame( 0, $this->search( 'sourdough', '20', 'ids' ) );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'log' ) ) );
	}

	public function test_nothing_found_is_an_empty_list() {
		$this->posts( 2 );
		$this->build();
		$this->assertSame( 0, $this->search( 'zzzz' ) );
		$this->assertSame( array(), $this->rows );
	}

	public function test_refuses_values_we_check() {
		$this->posts( 2 );
		$this->build();
		$this->assertSame( 2, $this->search( 'sourdough', '0' ) );
		$this->assertSame( '--limit must be a number from 1 to 500.', $this->last() );
		$this->assertSame( 2, $this->search( 'sourdough', '501' ) );
		$this->assertSame( 2, $this->search( 'sourdough', 'many' ) );
		$this->assertSame( 2, $this->search( 'sourdough', '20', 'xml' ) );
		$this->assertSame( 'Unknown format: xml. Use table, json, csv or ids.', $this->last() );
		$this->assertSame( 2, $this->search( '!!!' ) );
		$this->assertSame( 'Type at least one word of two letters or more.', $this->last() );
		$this->assertNull( $this->shown );
	}

	public function test_not_ready_index_stops_the_search() {
		$this->posts( 2 );
		State::request_build();
		$this->assertSame( 1, $this->search( 'sourdough' ) );
		$this->assertSame( "The index isn't ready", $this->last() );
	}

	public function test_failing_ranking_reports_the_error_and_counts_no_failure() {
		$this->posts( 2 );
		$this->build();
		add_filter(
			'query',
			function ( $sql ) {
				$is_read = str_starts_with( ltrim( $sql ), 'SELECT' ) && str_contains( $sql, Tables::name( 'terms' ) );
				return $is_read ? 'SELECT * FROM nonexistent_table_x' : $sql;
			}
		);
		$this->assertSame( 1, $this->search( 'sourdough' ) );
		$this->assertStringStartsWith( 'The search failed: ', $this->last() );
		$this->assertSame( 0, State::get()['search_failures'] );
	}

	public function test_titles_have_no_tags_or_control_characters() {
		$id = self::factory()->post->create( array( 'post_title' => 'Sourdough bread' ) );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_title' => "<b>Sourdough</b> bread\x1b[31m" ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		$this->build();
		$this->assertSame( 0, $this->search( 'sourdough' ) );
		$this->assertSame( 'Sourdough bread[31m', $this->rows[0]['title'] );
	}

	private function ready_with_queue( int $n ): void {
		$this->posts( $n );
		$this->build();
		Queue::add( Queue::POST, get_posts( array( 'fields' => 'ids', 'numberposts' => -1 ) ) );
	}

	private function queue_size(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'queue' ) );
	}

	public function test_update_works_a_changed_post() {
		$id = self::factory()->post->create( array( 'post_title' => 'Summer soup' ) );
		$this->build();
		wp_update_post( array( 'ID' => $id, 'post_title' => 'Winter stew' ) );
		Queue::add( Queue::POST, array( $id ) );
		$this->assertSame( 0, ( new Cli() )->run_update( $this->out() ) );
		$this->assertSame( 0, $this->queue_size() );
		$state  = State::get();
		$result = Searcher::search( 'stew', Searcher::covered_types( $state ), $state );
		$this->assertSame( array( $id ), array_map( 'intval', array_column( $result['rows'], 'id' ) ) );
		$this->assertNull( Lock::current() );
	}

	public function test_update_works_250_rows_in_one_call() {
		$this->ready_with_queue( 250 );
		$this->assertSame( 0, ( new Cli() )->run_update( $this->out() ) );
		$this->assertSame( 0, $this->queue_size() );
		$this->assertSame( 'The queue is empty. 250 posts indexed.', $this->last() );
		$this->assertNull( Lock::current() );
	}

	public function test_update_refuses_when_not_ready() {
		foreach ( array( 'building', 'stopped' ) as $index ) {
			delete_option( 'perfsearch_lock' );
			State::write( fn() => array( 'index' => $index ) );
			$this->assertSame( 1, ( new Cli() )->run_update( $this->out() ) );
			$this->assertSame( "The index isn't ready", $this->last() );
			$this->assertFalse( get_option( 'perfsearch_lock' ) );
			$this->assertNull( Lock::current() );
		}
	}

	public function test_update_stops_when_another_holder_has_the_lock() {
		$this->ready_with_queue( 3 );
		$this->assertNotNull( Lock::take( 'index' ) );
		$this->assertSame( 1, ( new Cli() )->run_update( $this->out() ) );
		$this->assertSame( 'Another job of ours is running', $this->last() );
		$this->assertSame( 3, $this->queue_size() );
	}

	public function test_failing_inserts_stop_the_update() {
		$this->ready_with_queue( 3 );
		add_filter(
			'query',
			function ( $sql ) {
				if ( str_starts_with( ltrim( $sql ), 'INSERT' ) && str_contains( $sql, Tables::name( 'postings' ) ) ) {
					return 'INSERT INTO nonexistent_table_x VALUES (1)';
				}
				return $sql;
			}
		);
		$this->assertSame( 1, ( new Cli() )->run_update( $this->out() ) );
		$this->assertStringStartsWith( 'The update failed:', $this->last() );
		$this->assertStringNotContainsString( 'nonexistent_table_x', $this->last() );
		$this->assertNull( Lock::current() );
	}

	/**
	 * A site that never had the plugin set up gets its tables on the first command (SPEC §11).
	 *
	 * @group ms-required
	 */
	public function test_status_sets_up_an_older_site_first() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		Tables::drop_all();
		delete_option( 'perfsearch_db_version' );
		$this->assertCount( count( Tables::ALL ), Tables::missing() );
		( new Cli() )->run_status( 'table', $this->out() );
		$this->assertSame( array(), Tables::missing() );
		$this->assertSame( 'building', State::get()['index'] );
	}
}
