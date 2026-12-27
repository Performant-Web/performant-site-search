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
use Performant\SiteSearch\Watcher;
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

	const FAKE_TT = 987654;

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
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = " . self::FAKE_TT );
		Jobs::use_runner( 'wp-cron' );
		Watcher::reset();
		\Performant\SiteSearch\Ancestors::reset();
		remove_all_filters( 'query' );
		Lock::clear();
		Tables::drop_all();
		delete_option( 'perfsearch_db_version' );
		parent::tear_down();
	}

	private function forum_types(): void {
		foreach ( array( 'lab_forum', 'lab_topic', 'lab_reply' ) as $type ) {
			register_post_type( $type, array( 'public' => true ) );
		}
		add_filter( 'perfsearch_ancestor_types', array( $this, 'f18_checked' ) );
		add_filter( 'perfsearch_parent_types', array( $this, 'f18_parents' ) );
		\Performant\SiteSearch\Ancestors::reset();
		State::write(
			static function () {
				return array( 'types' => Extractor::indexed_types() );
			}
		);
	}

	public function f18_checked() {
		return array( 'lab_topic', 'lab_reply' );
	}

	public function f18_parents() {
		return array( 'lab_forum', 'lab_topic' );
	}

	private function f18_make( string $type, int $parent_id = 0, array $args = array() ): int {
		$id = self::factory()->post->create( array_merge( array( 'post_type' => $type, 'post_parent' => $parent_id ), $args ) );
		( new Indexer( 0, Extractor::skip_terms() ) )->index( get_post( $id ) );
		return $id;
	}

	private function in_docs( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = %d', $id ) );
	}

	/**
	 * F18 box 1.
	 */
	public function test_private_forum_removes_topic_and_reply_and_publishing_restores_them() {
		$this->forum_types();
		$forum = $this->f18_make( 'lab_forum' );
		$topic = $this->f18_make( 'lab_topic', $forum );
		$reply = $this->f18_make( 'lab_reply', $topic );
		$this->assertTrue( $this->in_docs( $reply ) );
		Watcher::register();
		wp_update_post( array( 'ID' => $forum, 'post_status' => 'private' ) );
		Watcher::flush();
		Watcher::reset();
		$this->work();
		$this->assertFalse( $this->in_docs( $topic ) );
		$this->assertFalse( $this->in_docs( $reply ) );
		wp_update_post( array( 'ID' => $forum, 'post_status' => 'publish' ) );
		Watcher::flush();
		Watcher::reset();
		$this->work();
		$this->assertTrue( $this->in_docs( $topic ) );
		$this->assertTrue( $this->in_docs( $reply ) );
		$this->assertSame( 0, Queue::stats()['count'] );
	}

	/**
	 * F18 box 2.
	 */
	public function test_topic_password_removes_its_reply() {
		$this->forum_types();
		$forum = $this->f18_make( 'lab_forum' );
		$topic = $this->f18_make( 'lab_topic', $forum );
		$reply = $this->f18_make( 'lab_reply', $topic );
		Watcher::register();
		wp_update_post( array( 'ID' => $topic, 'post_password' => 'x' ) );
		Watcher::flush();
		Watcher::reset();
		$this->work();
		$this->assertFalse( $this->in_docs( $reply ) );
	}

	/**
	 * F18 box 3: passes of 500 by ID.
	 */
	public function test_600_topics_are_worked_in_two_passes() {
		global $wpdb;
		$this->forum_types();
		$forum  = $this->f18_make( 'lab_forum' );
		$topics = self::factory()->post->create_many( 600, array( 'post_type' => 'lab_topic', 'post_parent' => $forum ) );
		sort( $topics );
		$this->assertTrue( Queue::add( Queue::DESCENDANTS, array( $forum ) ) > 0 );
		$row = Queue::oldest( 10 )[0];
		$this->assertSame( Queue::DESCENDANTS, $row['kind'] );

		$this->assertTrue( $this->pass( $row ) );
		$this->assertSame( 500, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 1' ) );
		$this->assertSame( $topics[499], (int) $wpdb->get_var( 'SELECT cursor_id FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 3' ) );
		// Topics are parent types: each one has its own kind 3 row.
		$this->assertSame( 501, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 3' ) );

		$wpdb->query( 'DELETE FROM ' . Tables::name( 'queue' ) . ' WHERE kind IN (1, 3) AND object_id <> ' . $forum );
		$row = Queue::oldest( 10 )[0];
		$this->assertSame( $topics[499], $row['cursor_id'] );
		$this->assertTrue( $this->pass( $row ) );
		$this->assertSame( 100, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 1' ) );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 3 AND object_id = ' . $forum ) );
	}

	private function pass( array $row ): bool {
		$full = false;
		return null === IndexJob::work( array( $row ), new Indexer( 0, Extractor::skip_terms() ), microtime( true ) + 20, $full );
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

	/**
	 * The two runners of SPEC §12 F2.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function runners(): array {
		return array(
			'wp-cron'          => array( 'wp-cron' ),
			'action-scheduler' => array( 'action-scheduler' ),
		);
	}

	private function use_runner( string $runner ): void {
		if ( 'action-scheduler' === $runner && ( ! function_exists( 'as_schedule_single_action' ) || ! did_action( 'action_scheduler_init' ) ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded.' );
		}
		Jobs::use_runner( $runner );
	}

	/**
	 * Runs on both job runners.
	 *
	 * @dataProvider runners
	 * @param string $runner Runner name.
	 */
	public function test_edited_post_is_reindexed( string $runner ) {
		$this->use_runner( $runner );
		wp_update_post( array( 'ID' => $this->ids[6], 'post_title' => 'Winter stew' ) );
		Queue::add( Queue::POST, array( $this->ids[6] ) );
		$this->work();
		$this->assertContains( 6, $this->found( 'stew' ) );
		$this->assertSame( array( 5 ), $this->found( 'soup' ) );
		$this->assertSame( 0, Queue::stats()['count'] );
	}

	/**
	 * Runs on both job runners.
	 *
	 * @dataProvider runners
	 * @param string $runner Runner name.
	 */
	public function test_renamed_tag_is_reindexed_through_its_term_row( string $runner ) {
		$this->use_runner( $runner );
		Watcher::register();
		$term = get_term_by( 'name', 'Baking', 'post_tag' );
		$this->assertNotFalse( $term );
		wp_update_term( $term->term_id, 'post_tag', array( 'name' => 'Patisserie' ) );
		Watcher::flush();
		$this->work();
		$this->assertSame( array( 1, 2 ), $this->found( 'patisserie' ) );
		$this->assertSame( array(), $this->found( 'baking' ) );
		$this->assertSame( 0, Queue::stats()['count'] );
	}

	public function test_post_moved_to_an_unsearchable_type_leaves_the_index() {
		Watcher::register();
		$this->assertTrue( $this->indexed( 11 ) );
		set_post_type( $this->ids[11], 'lab_note' );
		Queue::add( Queue::POST, array( $this->ids[11] ) );
		$this->work();
		$this->assertFalse( $this->indexed( 11 ) );
		$this->assertSame( array(), $this->found( 'flatbread' ) );
	}

	/**
	 * SPEC §12 F2: one batch is 100 queue rows, oldest first (queued, then kind, then object ID).
	 */
	public function test_a_batch_works_100_rows() {
		global $wpdb;
		$ids = range( 900000, 900149 );
		Queue::add( Queue::POST, $ids );
		// The last ten IDs were queued earlier, so they are the oldest and must go first despite their higher IDs.
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Tables::name( 'queue' ) . ' SET queued = %s WHERE object_id >= %d', '2020-01-01 00:00:00', 900140 ) );
		$this->assertSame( 150, Queue::stats()['count'] );
		IndexJob::batch( (string) Lock::take( 'index' ), microtime( true ) + 20 );
		$this->assertSame( 50, Queue::stats()['count'] );
		// 900140-900149 and 900000-900089 are the 100 oldest; 900090-900139 remain, in order.
		$this->assertSame( range( 900090, 900139 ), array_column( Queue::oldest( 200 ), 'object_id' ) );
	}

	public function test_a_past_deadline_still_works_one_row() {
		Queue::add( Queue::POST, array( 900001, 900002, 900003 ) );
		IndexJob::batch( (string) Lock::take( 'index' ), microtime( true ) - 5 );
		$this->assertSame( 2, Queue::stats()['count'] );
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
		$id    = $this->ids[1];
		$terms = Tables::name( 'terms' );
		$sql   = "SELECT t.term, t.doc_count FROM $terms t JOIN " . Tables::name( 'postings' ) . " p ON p.term_id = t.term_id WHERE p.post_id = $id";
		$was   = $wpdb->get_results( $sql, OBJECT_K );
		$this->assertNotEmpty( $was );
		wp_delete_post( $id, true );
		Queue::add( Queue::POST, array( $id ) );
		$this->work();
		foreach ( $was as $word => $row ) {
			$now = $wpdb->get_var( $wpdb->prepare( "SELECT doc_count FROM $terms WHERE term = %s", $word ) );
			$this->assertSame( (int) $row->doc_count - 1, (int) $now, "doc_count of $word" );
		}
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
		$tt  = self::FAKE_TT;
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
	}

	public function test_over_cap_asks_for_a_build() {
		global $wpdb;
		$wpdb->query( 'INSERT INTO ' . Tables::name( 'queue' ) . ' (kind, object_id, cursor_id, queued) SELECT 1, seq, 0, NOW() FROM (SELECT @r := @r + 1 AS seq FROM information_schema.columns a, information_schema.columns b, (SELECT @r := 100000) v LIMIT 20001) t' );
		$this->assertTrue( Queue::over_cap(), 'The 20,001 queue rows were not created.' );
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

	public function test_state_turning_building_while_the_lock_is_held_ends_the_batch() {
		Queue::add( Queue::POST, array( $this->ids[2] ) );
		$token = (string) Lock::take( 'index' );
		$this->set_index( 'building' );
		$this->assertSame( 'ended', IndexJob::batch( $token, microtime( true ) + 20 ) );
		$this->assertSame( 1, Queue::stats()['count'] );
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
		$this->assertStringContainsString( '…', $s['last_error']['text'] );
		$this->assertStringNotContainsString( Tables::name( 'postings' ), $s['last_error']['text'] );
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
