<?php
/**
 * Covers BuildJob (SPEC §8 F1 "The build", §12).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Ancestors;
use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Jobs\BuildJob;
use Performant\SiteSearch\Jobs\IndexJob;
use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\Queue;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class BuildJobTest extends WP_UnitTestCase {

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
		update_option( 'perfsearch_db_version', 1 );
		BuildJob::register();
		IndexJob::register();
		wp_clear_scheduled_hook( 'perfsearch_job_index' );
	}

	public function tear_down() {
		Ancestors::force_bbpress( null );
		foreach ( array( 'forum', 'topic', 'reply' ) as $type ) {
			unregister_post_type( $type );
		}
		global $wp_post_statuses;
		unset( $wp_post_statuses['closed'] );
		remove_all_filters( 'query' );
		remove_all_filters( 'perfsearch_max_posts' );
		Lock::clear();
		Tables::drop_all();
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->posts} WHERE post_type = 'post'" );
		delete_option( 'perfsearch_db_version' );
		parent::tear_down();
	}

	private function posts( int $n ): array {
		return self::factory()->post->create_many( $n, array( 'post_title' => 'Sourdough bread', 'post_content' => 'Flour water salt.' ) );
	}

	private function run_job(): void {
		for ( $i = 0; $i < 20; $i++ ) {
			if ( ! wp_next_scheduled( 'perfsearch_job_build' ) ) {
				break;
			}
			wp_clear_scheduled_hook( 'perfsearch_job_build' );
			do_action( 'perfsearch_job_build' );
		}
	}

	private function docs(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( 'SELECT post_id FROM ' . Tables::name( 'docs' ) . ' ORDER BY post_id DESC' ) );
	}

	/**
	 * Makes inserts into postings fail: the first one only, or every one.
	 *
	 * @param bool $once Only the first.
	 */
	private function break_inserts( bool $once ): void {
		$fail = true;
		add_filter(
			'query',
			function ( $sql ) use ( &$fail, $once ) {
				if ( $fail && str_starts_with( ltrim( $sql ), 'INSERT' ) && str_contains( $sql, Tables::name( 'postings' ) ) ) {
					$fail = ! $once;
					return 'INSERT INTO nonexistent_table_x VALUES (1)';
				}
				return $sql;
			}
		);
	}

	private function batch( string $id ): string {
		$token = Lock::take( 'build' );
		$out   = BuildJob::batch( $token, $id, microtime( true ) + 20 );
		Lock::free( $token );
		return $out;
	}

	public function test_builds_only_searchable_posts() {
		$this->posts( 12 );
		$hidden = array(
			self::factory()->post->create( array( 'post_status' => 'draft' ) ),
			self::factory()->post->create( array( 'post_password' => 'x' ) ),
			self::factory()->post->create( array( 'post_status' => 'private' ) ),
			self::factory()->post->create( array( 'post_status' => 'trash' ) ),
		);

		$fired = array();
		add_action(
			'perfsearch_index_built',
			function ( $n ) use ( &$fired ) {
				$fired[] = $n;
			}
		);

		BuildJob::request();
		$this->run_job();

		$state = State::get();
		$this->assertSame( 'ready', $state['index'] );
		$this->assertSame( 12, $state['docs'] );
		$this->assertNotNull( $state['built_at'] );
		$this->assertCount( 12, $this->docs() );
		$this->assertSame( array( 12 ), $fired );
		$this->assertCount( 1, Events::recent( 10, 'event' ) );
		$this->assertContains( (int) get_option( 'default_category' ), $state['skip_terms'] );
		$this->assertSame( array(), $this->postings_of( $hidden ), 'Hidden posts must get no postings rows.' );
		$build = Events::recent( 1, 'event' )[0];
		$this->assertSame( array( 'build', 12 ), array( $build['type'], $build['data']['posts'] ) );
	}

	/**
	 * The post IDs, of the given list, that have at least one postings row.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return int[]
	 */
	private function postings_of( array $post_ids ): array {
		global $wpdb;
		$in = implode( ',', array_map( 'intval', $post_ids ) );
		return array_map( 'intval', $wpdb->get_col( 'SELECT DISTINCT post_id FROM ' . Tables::name( 'postings' ) . " WHERE post_id IN ($in)" ) );
	}

	public function test_max_posts_keeps_highest_ids() {
		$ids = $this->posts( 12 );
		add_filter( 'perfsearch_max_posts', fn() => 10 );
		BuildJob::request();
		$this->run_job();
		rsort( $ids );
		$this->assertSame( array_slice( $ids, 0, 10 ), $this->docs() );
	}

	public function test_skipped_category_stays_out_of_terms() {
		global $wpdb;
		$breakfast = self::factory()->category->create( array( 'name' => 'Breakfast' ) );
		$post      = self::factory()->post->create( array( 'post_title' => 'Sourdough bread' ) );
		wp_set_post_categories( $post, array( (int) get_option( 'default_category' ), $breakfast ) );

		BuildJob::request();
		$this->run_job();

		$terms    = Tables::name( 'terms' );
		$postings = Tables::name( 'postings' );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM $terms WHERE term = 'uncategorized'" ) );
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM $terms WHERE term = 'breakfast'" ) );
		$in_terms = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $postings p INNER JOIN $terms t ON t.term_id = p.term_id WHERE t.term = 'breakfast' AND p.tf_terms > 0 AND p.post_id = %d",
				$post
			)
		);
		$this->assertSame( 1, (int) $in_terms );
	}

	public function test_batches_of_100() {
		$ids = $this->posts( 250 );
		rsort( $ids );
		$id = BuildJob::request();
		$this->assertSame( 'more', $this->batch( $id ) );
		$s = State::get();
		$this->assertSame( array( 100, $ids[99] ), array( $s['build_done'], $s['build_cursor'] ) );
		$this->assertSame( 'more', $this->batch( $id ) );
		$s = State::get();
		$this->assertSame( array( 200, $ids[199] ), array( $s['build_done'], $s['build_cursor'] ) );
		$this->assertSame( 'more', $this->batch( $id ) );
		// Four walk batches, not three (100, 100, 50): batch 3 indexes 201–250 and returns 'more'; batch 4
		// finds no post, which ends the cursor walk (SPEC F1: the walk ends when the next query finds no post),
		// so build_done stays 250 and the catch-up finishes on batch 5.
		$this->assertSame( 250, State::get()['build_done'] );
		$this->assertSame( 'more', $this->batch( $id ) );
		$this->assertSame( 'done', $this->batch( $id ) );
		$this->assertSame( 'ready', State::get()['index'] );
	}

	public function test_one_failed_batch_is_retried() {
		$this->posts( 3 );
		$id = BuildJob::request();
		$this->break_inserts( true );
		$this->assertSame( 'failed', $this->batch( $id ) );
		$s = State::get();
		$this->assertNull( $s['build_cursor'] );
		$this->assertSame( 0, $s['build_done'] );
		$this->assertSame( 1, $s['failed_batches'] );
		$out = $this->batch( $id );
		$this->assertSame( 'more', $out, wp_json_encode( State::get()['last_error'] ) );
		$s = State::get();
		$this->assertSame( 3, $s['build_done'] );
		$this->assertSame( 0, $s['failed_batches'] );
		$this->assertCount( 3, $this->docs() );
	}

	public function test_three_failures_stop_the_build() {
		$this->posts( 3 );
		$id = BuildJob::request();
		$this->break_inserts( false );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 'failed', $this->batch( $id ) );
		}
		$s = State::get();
		$this->assertSame( 'stopped', $s['index'] );
		$this->assertSame( 'build_failed', $s['stopped_by'] );
		$this->assertStringContainsString( '…', $s['last_error']['text'] );
		$this->assertStringNotContainsString( 'nonexistent_table_x', $s['last_error']['text'] );
		$this->assertCount( 3, Events::recent( 10, 'failure' ) );
		foreach ( Events::recent( 10, 'failure' ) as $failure ) {
			$this->assertStringNotContainsString( 'nonexistent_table_x', wp_json_encode( $failure ) );
		}
	}

	public function test_missing_table_stops_at_once_and_a_new_request_recovers() {
		global $wpdb;
		$this->posts( 150 );
		$id = BuildJob::request();
		$this->assertSame( 'more', $this->batch( $id ) );
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'postings' ) );
		$this->assertSame( 'failed', $this->batch( $id ) );
		$s = State::get();
		$this->assertSame( array( 'stopped', 'table_missing' ), array( $s['index'], $s['stopped_by'] ) );
		$this->assertSame( 'postings', Events::recent( 1, 'failure' )[0]['data']['object'] );
		BuildJob::request();
		$this->run_job();
		$this->assertSame( 'ready', State::get()['index'] );
	}

	public function test_cancel_and_newer_request_end_the_older_run() {
		$this->posts( 150 );
		$id = BuildJob::request();
		$this->assertSame( 'more', $this->batch( $id ) );
		State::write( fn() => array( 'index' => 'stopped', 'stopped_by' => 'cancel' ) );
		$before = $this->docs();
		$this->assertSame( 'ended', $this->batch( $id ) );
		$this->assertSame( $before, $this->docs() );

		$old = BuildJob::request();
		$this->assertSame( 'more', $this->batch( $old ) );
		BuildJob::request();
		$this->assertSame( 'ended', $this->batch( $old ) );
		$this->run_job();
		$this->assertSame( 'ready', State::get()['index'] );
		$this->assertCount( 150, $this->docs() );
	}

	public function test_killed_build_resumes_from_cursor() {
		$this->posts( 250 );
		$id    = BuildJob::request();
		$token = Lock::take( 'build' );
		$this->assertSame( 'more', BuildJob::batch( $token, $id, microtime( true ) + 20 ) );
		$old  = array( 'holder' => 'build', 'token' => $token, 'heartbeat' => time() - 360 );
		$wpdb = $GLOBALS['wpdb'];
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $old ) ), array( 'option_name' => Lock::OPTION ) );
		wp_cache_delete( Lock::OPTION, 'options' );
		$this->run_job();
		$this->assertSame( 'ready', State::get()['index'] );
		$this->assertCount( 250, $this->docs() );
	}

	public function test_fresh_lock_held_by_another_defers() {
		$this->posts( 2 );
		BuildJob::request();
		Lock::take( 'index' );
		BuildJob::run( microtime( true ) + 20 );
		$this->assertSame( 0, State::get()['build_done'] );
		$this->assertNotFalse( wp_next_scheduled( 'perfsearch_job_build' ) );
	}

	public function test_is_stalled() {
		$state = array( 'index' => 'building', 'build_requested_at' => time() - 660 );
		$this->assertTrue( BuildJob::is_stalled( $state, null ) );
		$state['build_requested_at'] = time() - 540;
		$this->assertFalse( BuildJob::is_stalled( $state, null ) );
		$this->assertTrue( BuildJob::is_stalled( $state, array( 'heartbeat' => time() - 660 ) ) );
	}

	public function test_empty_site_is_ready_in_one_batch() {
		$id = BuildJob::request();
		$this->assertSame( 'more', $this->batch( $id ) );
		$this->assertSame( 'done', $this->batch( $id ) );
		$s = State::get();
		$this->assertSame( array( 'ready', 0 ), array( $s['index'], $s['docs'] ) );
	}

	public function test_without_db_version_no_query_on_our_tables() {
		delete_option( 'perfsearch_db_version' );
		$this->posts( 2 );
		BuildJob::request();
		$seen = false;
		add_filter(
			'query',
			function ( $sql ) use ( &$seen ) {
				$seen = $seen || str_contains( $sql, 'perfsearch_docs' ) || str_contains( $sql, 'perfsearch_terms' );
				return $sql;
			}
		);
		BuildJob::run( microtime( true ) + 20 );
		$this->assertFalse( $seen );
	}

	/**
	 * Walks every post, leaving the build in its catch-up stage.
	 *
	 * @param string $id Build ID.
	 */
	private function walk_all( string $id ): void {
		while ( null === State::get()['walk_ended_at'] ) {
			$this->assertSame( 'more', $this->batch( $id ) );
		}
	}

	/**
	 * Queues posts as if saved during the build, due 100 seconds later, so the
	 * current batches do not pick them up and the test can check they wait.
	 *
	 * @param int[] $ids Post IDs.
	 */
	private function queue_later( array $ids ): void {
		global $wpdb;
		Queue::add( Queue::POST, $ids );
		$in = implode( ',', array_map( 'intval', $ids ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Tables::name( 'queue' ) . " SET queued = %s WHERE object_id IN ($in)", gmdate( 'Y-m-d H:i:s', time() + 100 ) ) );
	}

	public function test_catch_up_indexes_rows_queued_during_the_walk_and_leaves_later_ones() {
		$ids = $this->posts( 150 );
		$id  = BuildJob::request();
		$this->assertSame( 'more', $this->batch( $id ) );
		Queue::add( Queue::POST, array_slice( $ids, 0, 40 ) );
		$this->walk_all( $id );
		$later = array_slice( $ids, 40, 10 );
		$this->queue_later( $later );
		$this->assertSame( 'building', State::get()['index'] );
		$this->assertSame( State::get()['build_total'], State::get()['build_done'] );
		$this->run_job();
		$this->assertSame( 'ready', State::get()['index'] );
		$this->assertCount( 150, $this->docs() );
		$this->assertSame( 10, Queue::stats()['count'] );
		$this->assertNotFalse( wp_next_scheduled( 'perfsearch_job_index' ) );
	}

	public function test_catch_up_still_building_keeps_progress() {
		$ids = $this->posts( 3 );
		$id  = BuildJob::request();
		$this->assertSame( 'more', $this->batch( $id ) );
		Queue::add( Queue::POST, $ids );
		$this->assertSame( 'more', $this->batch( $id ) );
		$s = State::get();
		$this->assertSame( 'building', $s['index'] );
		$this->assertSame( array( 3, 3 ), array( $s['build_done'], $s['build_total'] ) );
		$this->assertSame( 'more', $this->batch( $id ) );
		$this->assertSame( 'done', $this->batch( $id ) );
	}

	public function test_no_rows_after_the_walk_schedules_no_index_job() {
		$this->posts( 2 );
		BuildJob::request();
		$this->run_job();
		$this->assertSame( 'ready', State::get()['index'] );
		$this->assertFalse( wp_next_scheduled( 'perfsearch_job_index' ) );
	}

	public function test_queue_over_cap_starts_a_new_build_that_empties_it() {
		$this->posts( 3 );
		$id = BuildJob::request();
		$this->assertSame( 'more', $this->batch( $id ) );
		Queue::add( Queue::POST, range( 1000000, 1020000 ) );
		$this->assertSame( 20001, Queue::stats()['count'] );
		$this->assertSame( 'ended', $this->batch( $id ) );
		$new = State::get()['build_id'];
		$this->assertNotSame( $id, $new );
		$this->assertSame( 'more', $this->batch( $new ) );
		$this->assertSame( 0, Queue::stats()['count'] );
	}

	public function test_three_failed_catch_up_batches_stop_the_build() {
		$ids = $this->posts( 2 );
		$id  = BuildJob::request();
		$this->assertSame( 'more', $this->batch( $id ) );
		Queue::add( Queue::POST, $ids );
		$this->walk_all( $id );
		$this->break_inserts( false );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 'failed', $this->batch( $id ) );
		}
		$s = State::get();
		$this->assertSame( array( 'stopped', 'build_failed' ), array( $s['index'], $s['stopped_by'] ) );
		$this->assertSame( 2, Queue::stats()['count'] );
	}

	public function test_build_indexes_a_closed_topic_and_its_reply_with_bbpress() {
		foreach ( array( 'forum', 'topic', 'reply' ) as $type ) {
			register_post_type( $type, array( 'public' => true, 'exclude_from_search' => true ) );
		}
		register_post_status( 'closed', array( 'public' => true ) );
		Ancestors::force_bbpress( true );
		$forum   = self::factory()->post->create( array( 'post_type' => 'forum' ) );
		$topic   = self::factory()->post->create( array( 'post_type' => 'topic', 'post_status' => 'closed', 'post_parent' => $forum ) );
		$reply   = self::factory()->post->create( array( 'post_type' => 'reply', 'post_parent' => $topic ) );
		$private = self::factory()->post->create( array( 'post_type' => 'forum', 'post_status' => 'private' ) );
		$hidden  = self::factory()->post->create( array( 'post_type' => 'topic', 'post_parent' => $private ) );

		BuildJob::request();
		$this->run_job();

		$docs = $this->docs();
		$this->assertContains( $topic, $docs );
		$this->assertContains( $reply, $docs );
		$this->assertNotContains( $hidden, $docs );
	}
}
