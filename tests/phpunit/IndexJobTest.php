<?php
/**
 * Covers IndexJob (SPEC §8 F2, §12).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Jobs;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Jobs\IndexJob;
use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\Queue;
use Performant\SiteSearch\Searcher;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/search/create.php';

/**
 * Tests for the class of the same name.
 */
class IndexJobTest extends WP_UnitTestCase {

	/**
	 * Row => post ID.
	 *
	 * @var array<int, int>
	 */
	private $ids = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		Lock::clear();
		Events::clear();
		update_option( 'perfsearch_db_version', 1 );
		delete_option( State::OPTION );
		IndexJob::register();
		\Performant\SiteSearch\Jobs\BuildJob::register();
		$this->ids = perfsearch_lab_create_fixture();
		$indexer   = new Indexer( 0, Extractor::skip_terms() );
		foreach ( $this->ids as $id ) {
			$post = get_post( $id );
			if ( Extractor::is_searchable( $post ) ) {
				$indexer->index( $post );
			}
		}
		Queue::clear();
		State::write(
			static function () {
				return array(
					'index'      => 'ready',
					'types'      => Extractor::indexed_types(),
					'skip_terms' => Extractor::skip_terms(),
				);
			}
		);
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		Lock::clear();
		Tables::drop_all();
		delete_option( 'perfsearch_db_version' );
		parent::tear_down();
	}

	private function set_index( string $index ): void {
		State::write(
			static function () use ( $index ) {
				return array( 'index' => $index );
			}
		);
	}

	private function work(): void {
		$this->assertFalse( IndexJob::run( microtime( true ) + 20 ) );
	}

	private function found( string $text ): array {
		$state  = State::get();
		$result = Searcher::search( $text, Extractor::indexed_types(), $state );
		$this->assertIsArray( $result );
		$flip = array_flip( $this->ids );
		$rows = array_map(
			static function ( $r ) use ( $flip ) {
				return $flip[ $r['id'] ];
			},
			$result['rows']
		);
		sort( $rows );
		return $rows;
	}

	private function indexed( int $row ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = %d', $this->ids[ $row ] ) );
	}

	public function test_edited_post_is_reindexed() {
		wp_update_post( array( 'ID' => $this->ids[6], 'post_title' => 'Winter stew' ) );
		Queue::add( Queue::POST, array( $this->ids[6] ) );
		$this->work();
		$this->assertContains( 6, $this->found( 'stew' ) );
		$this->assertSame( array(), array_diff( $this->found( 'soup' ), array( 5 ) ) );
		$this->assertSame( 0, Queue::stats()['count'] );
	}

	public function test_trashed_and_protected_posts_leave_the_index() {
		wp_trash_post( $this->ids[1] );
		wp_update_post( array( 'ID' => $this->ids[3], 'post_password' => 'x' ) );
		Queue::add( Queue::POST, array( $this->ids[1], $this->ids[3] ) );
		$this->work();
		$this->assertFalse( $this->indexed( 1 ) );
		$this->assertFalse( $this->indexed( 3 ) );
	}

	public function test_deleted_post_leaves_postings() {
		global $wpdb;
		$id = $this->ids[1];
		wp_delete_post( $id, true );
		Queue::add( Queue::POST, array( $id ) );
		$this->work();
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'postings' ) . " WHERE post_id = $id" ) );
		$this->assertFalse( $this->indexed( 1 ) );
	}

	public function test_counters_and_state_after_a_batch() {
		global $wpdb;
		Queue::add( Queue::POST, array( $this->ids[2] ) );
		$this->work();
		$s = State::get();
		$this->assertNotNull( $s['last_indexed_at'] );
		$this->assertSame( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) ), $s['docs'] );
		$this->assertSame( (int) $wpdb->get_var( 'SELECT SUM(len) FROM ' . Tables::name( 'docs' ) ), $s['total_len'] );
	}

	public function test_term_row_pages_through_posts() {
		global $wpdb;
		$tt  = 987654;
		$ids = range( 1000, 2199 );
		foreach ( array_chunk( $ids, 400 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id) VALUES (" . implode( ", $tt), (", $chunk ) . ", $tt)" );
		}
		Queue::add( Queue::TERM, array( $tt ) );
		$counts = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 'more', IndexJob::batch( (string) Lock::take( 'index' ), microtime( true ) + 20 ) );
			Lock::clear();
			$counts[] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 1' );
			// Drop the post rows so the next pass shows only what that pass added.
			$wpdb->query( 'DELETE FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 1' );
		}
		$this->assertSame( array( 500, 500, 200 ), $counts );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 2' ) );
		$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = $tt" );
	}

	public function test_over_cap_asks_for_a_build() {
		global $wpdb;
		$wpdb->query( 'INSERT INTO ' . Tables::name( 'queue' ) . ' (kind, object_id, cursor_id, queued) SELECT 1, seq, 0, NOW() FROM (SELECT @r := @r + 1 AS seq FROM information_schema.columns a, information_schema.columns b, (SELECT @r := 100000) v LIMIT 20001) t' );
		$this->assertTrue( Queue::over_cap() );
		$this->work();
		$this->assertSame( 'building', State::get()['index'] );
	}

	public function test_building_ends_without_a_write_and_stopped_clears() {
		Queue::add( Queue::POST, array( $this->ids[2] ) );
		$this->set_index( 'building' );
		$before = State::get();
		$this->work();
		$this->assertSame( $before, State::get() );
		$this->assertSame( 1, Queue::stats()['count'] );
		$this->set_index( 'stopped' );
		$this->work();
		$this->assertSame( 0, Queue::stats()['count'] );
	}

	public function test_three_failures_stop_retrying() {
		Queue::add( Queue::POST, array( $this->ids[2] ) );
		add_filter(
			'query',
			static function ( $sql ) {
				return str_contains( $sql, Tables::name( 'postings' ) ) && preg_match( '/^\s*(INSERT|DELETE)/', $sql ) ? 'INSERT INTO nonexistent_table_x VALUES (1)' : $sql;
			}
		);
		for ( $i = 0; $i < 3; $i++ ) {
			wp_clear_scheduled_hook( 'perfsearch_job_index' );
			$this->work();
		}
		$s = State::get();
		$this->assertSame( 3, $s['failed_batches'] );
		$this->assertSame( 'ready', $s['index'] );
		$this->assertNotEmpty( $s['last_error']['text'] );
		$this->assertCount( 3, Events::recent( 10, 'failure' ) );
		$this->assertFalse( wp_next_scheduled( 'perfsearch_job_index' ) );
	}

	public function test_dropped_docs_table_stops_the_index() {
		Queue::add( Queue::POST, array( $this->ids[2] ) );
		$GLOBALS['wpdb']->query( 'DROP TABLE ' . Tables::name( 'docs' ) );
		$this->work();
		$s = State::get();
		$this->assertSame( 'stopped', $s['index'] );
		$this->assertSame( 'table_missing', $s['stopped_by'] );
	}

	public function test_held_lock_ends_and_wake_picks_up() {
		Queue::add( Queue::POST, array( $this->ids[2] ) );
		$token = Lock::take( 'build' );
		$this->work();
		$this->assertSame( 1, Queue::stats()['count'] );
		Lock::free( $token );
		wp_clear_scheduled_hook( 'perfsearch_job_index' );
		IndexJob::wake();
		$this->assertNotFalse( wp_next_scheduled( 'perfsearch_job_index' ) );
		$this->work();
		$this->assertSame( 0, Queue::stats()['count'] );
	}

	public function test_empty_queue_schedules_nothing() {
		wp_clear_scheduled_hook( 'perfsearch_job_index' );
		IndexJob::wake();
		$this->assertFalse( wp_next_scheduled( 'perfsearch_job_index' ) );
		Queue::add( Queue::POST, array( $this->ids[2] ) );
		$this->work();
		$this->assertFalse( wp_next_scheduled( 'perfsearch_job_index' ) );
	}
}
