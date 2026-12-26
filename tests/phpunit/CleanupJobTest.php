<?php
/**
 * Covers CleanupJob (SPEC §8 F2, §12).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB

use Performant\SiteSearch\Core\Jobs;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Jobs\BuildJob;
use Performant\SiteSearch\Jobs\CleanupJob;
use Performant\SiteSearch\Jobs\IndexJob;
use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\Lifecycle;
use Performant\SiteSearch\Queue;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class CleanupJobTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Jobs::use_runner( 'wp-cron' );
		Jobs::unschedule_all();
		Tables::drop_all();
		Tables::ensure();
		Lock::clear();
		update_option( 'perfsearch_db_version', 1 );
		delete_option( 'perfsearch_settings' );
		CleanupJob::register();
		IndexJob::register();
		BuildJob::register();
		$this->set_state( 'ready' );
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		Lock::clear();
		Jobs::unschedule_all();
		Jobs::use_runner( 'wp-cron' );
		Tables::drop_all();
		delete_option( 'perfsearch_db_version' );
		delete_option( State::OPTION );
		parent::tear_down();
	}

	private function set_state( string $index, array $more = array() ): void {
		delete_option( State::OPTION );
		State::write(
			static function () use ( $index, $more ) {
				return array_merge(
					array(
						'index'      => $index,
						'types'      => Extractor::indexed_types(),
						'skip_terms' => Extractor::skip_terms(),
					),
					$more
				);
			}
		);
	}

	private function run_job(): void {
		$this->assertFalse( CleanupJob::run( microtime( true ) + 20 ) );
	}

	private function log_row( int $days_ago, string $key ): void {
		global $wpdb;
		$wpdb->insert(
			Tables::name( 'log' ),
			array(
				'day'        => gmdate( 'Y-m-d', time() - $days_ago * DAY_IN_SECONDS ),
				'query_hash' => md5( $key ),
				'query'      => $key,
				'searches'   => 1,
			)
		);
	}

	private function rows( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( $table ) );
	}

	public function test_counts_older_than_the_window_are_deleted() {
		$this->log_row( 90, 'old' );
		$this->log_row( 89, 'kept' );
		$this->run_job();
		global $wpdb;
		$this->assertSame( array( 'kept' ), $wpdb->get_col( 'SELECT query FROM ' . Tables::name( 'log' ) ) );
	}

	public function test_old_counts_go_in_batches_of_at_most_1000() {
		for ( $i = 0; $i < 2500; $i++ ) {
			$this->log_row( 100, "q$i" );
		}
		$this->assertSame( 1000, CleanupJob::count_batch() );
		$this->assertSame( 1000, CleanupJob::count_batch() );
		$this->assertSame( 500, CleanupJob::count_batch() );
		$this->assertSame( 0, $this->rows( 'log' ) );
	}

	public function test_an_unused_word_and_its_trigrams_are_deleted() {
		global $wpdb;
		$wpdb->insert(
			Tables::name( 'terms' ),
			array(
				'term'      => 'abc',
				'len'       => 3,
				'doc_count' => 0,
			)
		);
		$unused = (int) $wpdb->insert_id;
		$wpdb->insert(
			Tables::name( 'terms' ),
			array(
				'term'      => 'xyz',
				'len'       => 3,
				'doc_count' => 2,
			)
		);
		$used = (int) $wpdb->insert_id;
		foreach ( array( $unused, $used ) as $id ) {
			$wpdb->insert(
				Tables::name( 'trigrams' ),
				array(
					'gram'    => 'abc',
					'term_id' => $id,
				)
			);
		}
		$this->set_state( 'ready', array( 'terms' => 2 ) );
		$this->run_job();
		$this->assertSame( 1, $this->rows( 'terms' ) );
		$this->assertSame( 1, $this->rows( 'trigrams' ) );
		$this->assertSame( 1, State::get()['terms'] );
	}

	public function test_the_index_job_runs_nothing_while_cleanup_holds_the_lock() {
		Queue::add( Queue::POST, array( 1 ) );
		$token = Lock::take( 'cleanup' );
		$this->assertNotNull( $token );
		IndexJob::run( microtime( true ) + 20 );
		$this->assertSame( 1, Queue::stats()['count'] );
		Lock::free( $token );
	}

	public function test_a_stopped_index_is_not_rebuilt_when_types_changed() {
		$this->set_state( 'stopped', array( 'types' => array( 'nothing' ) ) );
		$this->run_job();
		$this->assertSame( 'stopped', State::get()['index'] );
	}

	public function test_changed_types_ask_for_a_build() {
		$this->set_state( 'ready', array( 'types' => array( 'nothing' ) ) );
		$this->run_job();
		$this->assertSame( 'building', State::get()['index'] );
	}

	public function test_a_changed_default_category_asks_for_a_build() {
		$term = self::factory()->category->create();
		$this->set_state( 'ready' );
		update_option( 'default_category', $term );
		$this->run_job();
		$this->assertSame( 'building', State::get()['index'] );
	}

	public function test_a_held_lock_does_nothing() {
		$this->set_state( 'ready', array( 'types' => array( 'nothing' ) ) );
		$this->log_row( 100, 'old' );
		$token = Lock::take( 'index' );
		$this->run_job();
		$this->assertSame( 1, $this->rows( 'log' ) );
		$this->assertSame( 'ready', State::get()['index'] );
		Lock::free( $token );
	}

	public function test_a_retry_is_due_thirty_minutes_later_before_midnight_utc() {
		$noon = gmmktime( 12, 0, 0, 12, 24, 2026 );
		$this->assertSame( $noon + 1800, CleanupJob::retry_time( $noon ) );
		$almost = gmmktime( 23, 29, 59, 12, 24, 2026 );
		$this->assertSame( $almost + 1800, CleanupJob::retry_time( $almost ) );
	}

	public function test_no_retry_is_due_when_it_would_fall_after_midnight_utc() {
		$this->assertNull( CleanupJob::retry_time( gmmktime( 23, 30, 0, 12, 24, 2026 ) ) );
		$this->assertNull( CleanupJob::retry_time( gmmktime( 23, 45, 0, 12, 24, 2026 ) ) );
	}

	public function test_a_missing_queue_table_stops_a_ready_index() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'queue' ) );
		$this->run_job();
		$state = State::get();
		$this->assertSame( 'stopped', $state['index'] );
		$this->assertSame( 'table_missing', $state['stopped_by'] );
	}

	public function test_all_old_counts_are_gone_after_one_run() {
		for ( $i = 0; $i < 2500; $i++ ) {
			$this->log_row( 100, "q$i" );
		}
		$this->run_job();
		$this->assertSame( 0, $this->rows( 'log' ) );
	}

	private function daily_events(): int {
		$n = 0;
		foreach ( (array) _get_cron_array() as $hooks ) {
			$n += isset( $hooks['perfsearch_job_cleanup_daily'] ) ? count( $hooks['perfsearch_job_cleanup_daily'] ) : 0;
		}
		return $n;
	}

	public function test_activation_schedules_one_daily_event() {
		Lifecycle::activate();
		Lifecycle::activate();
		$this->assertSame( 1, $this->daily_events() );
	}

	public function test_a_dropped_log_table_still_cleans_words_and_sets_log_missing() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'log' ) );
		$wpdb->insert(
			Tables::name( 'terms' ),
			array(
				'term'      => 'abc',
				'len'       => 3,
				'doc_count' => 0,
			)
		);
		$this->run_job();
		$state = State::get();
		$this->assertSame( 0, $this->rows( 'terms' ) );
		$this->assertTrue( $state['log_missing'] );
		$this->assertSame( 'ready', $state['index'] );
	}

	public function test_a_dropped_pairs_table_stops_the_index() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'pairs' ) );
		$this->run_job();
		$state = State::get();
		$this->assertSame( 'stopped', $state['index'] );
		$this->assertSame( 'table_missing', $state['stopped_by'] );
	}

	public function test_a_dropped_rules_table_sets_rules_missing_and_goes_on() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'rules' ) );
		$wpdb->insert(
			Tables::name( 'terms' ),
			array(
				'term'      => 'abc',
				'len'       => 3,
				'doc_count' => 0,
			)
		);
		$this->run_job();
		$state = State::get();
		$this->assertSame( 0, $this->rows( 'terms' ) );
		$this->assertTrue( $state['rules_missing'] );
		$this->assertSame( 'ready', $state['index'] );
	}
}
