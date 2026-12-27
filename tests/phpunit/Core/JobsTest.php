<?php
/**
 * Covers Jobs, the background job runner (CORE C5).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests\Core;

// phpcs:disable WordPress.DB

use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Jobs;
use WP_UnitTestCase;

/**
 * Each test pins one acceptance row of the Jobs issue.
 */
class JobsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Jobs::use_runner( 'wp-cron' );
		delete_option( Events::OPTION );
		delete_option( Jobs::OPTION );
		delete_option( 'perfsearch_joblock_x' );
		Jobs::unschedule_all();
	}

	public function tear_down() {
		Jobs::unschedule_all();
		Jobs::use_runner( 'wp-cron' );
		parent::tear_down();
	}

	public function test_returning_true_schedules_one_more_run() {
		$answers = array( true, true, false );
		$calls   = 0;
		Jobs::register(
			'x',
			array(
				'callback' => function () use ( &$answers, &$calls ) {
					++$calls;
					return array_shift( $answers );
				},
			)
		);
		Jobs::start( 'x' );
		$this->run_as_cron( 'x' );
		$this->assertNotFalse( wp_next_scheduled( 'perfsearch_job_x' ) );
		$this->run_as_cron( 'x' );
		$this->assertCount( 1, _get_cron_array()[ wp_next_scheduled( 'perfsearch_job_x' ) ]['perfsearch_job_x'] );
		$this->run_as_cron( 'x' );
		$this->assertSame( 3, $calls );
		$this->assertFalse( wp_next_scheduled( 'perfsearch_job_x' ) );
	}

	/**
	 * What WP-Cron does: the pending event is removed before its hook fires.
	 *
	 * @param string $name Job name.
	 */
	private function run_as_cron( string $name ): void {
		wp_unschedule_hook( 'perfsearch_job_' . $name );
		do_action( 'perfsearch_job_' . $name );
	}

	public function test_last_error_is_this_jobs_message_even_if_another_failure_is_logged_first() {
		update_option( Events::OPTION, array(), false );
		Jobs::register(
			'x',
			array(
				'callback' => function () {
					throw new \RuntimeException( "Duplicate entry 'sourdough'" );
				},
			)
		);
		$other = static function ( $value ) {
			$value[] = array(
				'time'    => time(),
				'kind'    => 'failure',
				'type'    => 'search',
				'message' => 'another request',
				'data'    => array(),
			);
			return $value;
		};
		add_filter( 'pre_update_option_' . Events::OPTION, $other );
		do_action( 'perfsearch_job_x' );
		remove_filter( 'pre_update_option_' . Events::OPTION, $other );
		$this->assertSame( "Duplicate entry '…'", Jobs::status( 'x' )['last_error']['text'] );
	}

	public function test_scheduling_rules() {
		Jobs::register( 'x', array( 'callback' => '__return_false' ) );
		$this->assertTrue( Jobs::start( 'x' ) );
		$this->assertFalse( Jobs::start( 'x' ) );
		$this->assertCount( 1, _get_cron_array()[ wp_next_scheduled( 'perfsearch_job_x' ) ]['perfsearch_job_x'] );
		Jobs::cancel( 'x' );
		$this->assertFalse( wp_next_scheduled( 'perfsearch_job_x' ) );

		Jobs::start_in( 'x', 30 );
		$this->assertEqualsWithDelta( time() + 30, wp_next_scheduled( 'perfsearch_job_x' ), 2 );

		$this->assertTrue( Jobs::daily( 'x' ) );
		$this->assertFalse( Jobs::daily( 'x' ) );
		$this->assertSame( 'daily', wp_get_schedule( 'perfsearch_job_x_daily' ) );
		$this->assertSame( Jobs::status( 'x' )['scheduled'], wp_next_scheduled( 'perfsearch_job_x' ) );

		Jobs::unschedule_all();
		$this->assertFalse( wp_next_scheduled( 'perfsearch_job_x' ) );
		$this->assertFalse( wp_next_scheduled( 'perfsearch_job_x_daily' ) );
	}

	public function test_deadline_is_20_seconds_ahead() {
		$deadline = 0;
		Jobs::register(
			'x',
			array(
				'callback' => function ( $d ) use ( &$deadline ) {
					$deadline = $d;
					return false;
				},
			)
		);
		do_action( 'perfsearch_job_x' );
		$this->assertEqualsWithDelta( microtime( true ) + 20, $deadline, 1 );
	}

	public function test_lock() {
		$calls = 0;
		Jobs::register(
			'x',
			array(
				'callback' => function () use ( &$calls ) {
					++$calls;
					return false;
				},
			)
		);
		add_option( 'perfsearch_joblock_x', time(), '', false );
		do_action( 'perfsearch_job_x' );
		$this->assertSame( 0, $calls );
		$this->assertTrue( Jobs::status( 'x' )['running'] );

		update_option( 'perfsearch_joblock_x', time() - 81, false );
		do_action( 'perfsearch_job_x' );
		$this->assertSame( 1, $calls );
		$this->assertFalse( get_option( 'perfsearch_joblock_x' ) );
	}

	public function test_throwing_callback_is_recorded_and_not_rescheduled() {
		Jobs::register(
			'x',
			array(
				'callback' => function () {
					throw new \RuntimeException( 'boom' );
				},
			)
		);
		do_action( 'perfsearch_job_x' );
		$this->assertFalse( get_option( 'perfsearch_joblock_x' ) );
		$this->assertCount( 1, Events::recent( 10, 'failure' ) );
		$this->assertSame( 'job', Events::recent( 1, 'failure' )[0]['type'] );
		$this->assertSame( 'boom', Jobs::status( 'x' )['last_error']['text'] );
		$this->assertFalse( wp_next_scheduled( 'perfsearch_job_x' ) );
	}
	/**
	 * With no runner named, the loaded one is chosen; the tear_down puts WP-Cron back.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_with_no_runner_named_the_loaded_one_is_chosen() {
		$this->load_action_scheduler();
		Jobs::use_runner( null );
		Jobs::register( 'x', array( 'callback' => '__return_false' ) );
		Jobs::start( 'x' );
		$this->assertNotFalse( as_next_scheduled_action( 'perfsearch_job_x', array(), 'perfsearch' ) );
	}

	/**
	 * Runs in its own process, as Action Scheduler is loaded only for it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_action_scheduler() {
		$this->load_action_scheduler();
		Jobs::use_runner( 'action-scheduler' );
		Jobs::register( 'x', array( 'callback' => '__return_false' ) );
		$this->assertTrue( Jobs::start( 'x' ) );
		$this->assertFalse( Jobs::start( 'x' ) );
		$query = array(
			'group'  => 'perfsearch',
			'status' => 'pending',
		);
		$this->assertCount( 1, as_get_scheduled_actions( $query, 'ids' ) );
		Jobs::unschedule_all();
		$this->assertCount( 0, as_get_scheduled_actions( $query, 'ids' ) );
	}

	/**
	 * Runs in its own process, as Action Scheduler is loaded only for it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unschedule_all_leaves_no_action_scheduler_group_of_ours() {
		global $wpdb;
		$this->load_action_scheduler();
		Jobs::use_runner( 'action-scheduler' );
		Jobs::register( 'x', array( 'callback' => '__return_false' ) );
		$this->assertTrue( Jobs::start( 'x' ) );
		$groups = $wpdb->prefix . 'actionscheduler_groups';
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$groups} WHERE slug = %s", Jobs::GROUP ) ) );

		Jobs::unschedule_all();

		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$groups} WHERE slug = %s", Jobs::GROUP ) ) );
	}

	/**
	 * Another process may delete a row between our query and our delete; Action Scheduler throws, uninstall goes on.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unschedule_all_goes_on_when_one_delete_throws() {
		$this->load_action_scheduler();
		Jobs::use_runner( 'action-scheduler' );
		$store = \ActionScheduler::store();
		$ids   = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = as_schedule_single_action( time() + 3600, 'perfsearch_job_x', array( $i ), Jobs::GROUP );
			$store->mark_complete( $ids[ $i ] );
		}
		// After the first delete, "another process" removes the other rows: our next delete_action() throws.
		global $wpdb;
		add_action(
			'action_scheduler_deleted_action',
			static function ( $deleted ) use ( $wpdb, $ids ) {
				$others = array_diff( $ids, array( (int) $deleted ) );
				$wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id IN (" . implode( ',', array_map( 'intval', $others ) ) . ')' );
			}
		);

		Jobs::unschedule_all();

		$this->assertSame( array(), $this->our_actions() );
		$this->assertSame( 0, $this->our_group_count() );
	}

	/**
	 * A run in progress keeps its row and our group (the docblock of Jobs::forget_group).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unschedule_all_keeps_the_in_progress_row_and_its_group() {
		$this->load_action_scheduler();
		Jobs::use_runner( 'action-scheduler' );
		Jobs::register( 'x', array( 'callback' => '__return_false' ) );
		$store = \ActionScheduler::store();
		$ids   = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$ids[] = as_schedule_single_action( time() + 3600, 'perfsearch_job_x', array( $i ), Jobs::GROUP );
		}
		$store->mark_complete( $ids[0] );
		$store->cancel_action( $ids[1] );
		$store->mark_failure( $ids[2] );
		$store->log_execution( $ids[3] );

		Jobs::unschedule_all();

		$this->assertSame( array( $ids[3] => 'in-progress' ), $this->our_actions() );
		$this->assertSame( 1, $this->our_group_count() );
	}

	/**
	 * Nothing in progress: the rows and our group go.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unschedule_all_removes_our_rows_and_group_when_nothing_is_in_progress() {
		$this->load_action_scheduler();
		Jobs::use_runner( 'action-scheduler' );
		Jobs::register( 'x', array( 'callback' => '__return_false' ) );
		$store = \ActionScheduler::store();
		$id    = as_schedule_single_action( time() + 3600, 'perfsearch_job_x', array(), Jobs::GROUP );
		$store->log_execution( $id );
		$store->mark_complete( $id );

		Jobs::unschedule_all();

		$this->assertSame( array(), $this->our_actions() );
		$this->assertSame( 0, $this->our_group_count() );
	}

	/**
	 * Loads Action Scheduler (the dev image's plugin) for a test run in its own process, so the other tests keep WP-Cron.
	 */
	private function load_action_scheduler(): void {
		$file = WP_PLUGIN_DIR . '/action-scheduler/action-scheduler.php';
		if ( ! file_exists( $file ) ) {
			$this->fail( 'Action Scheduler is not installed at ' . $file );
		}
		require_once $file;
		\ActionScheduler_Versions::initialize_latest_version();
		\ActionScheduler::init( $file );
		// The table store, as a migrated site has it: the hybrid store ignores a row that is already gone, so it never throws.
		$instance = new \ReflectionProperty( \ActionScheduler_Store::class, 'store' );
		$instance->setAccessible( true );
		$instance->setValue( null, new \ActionScheduler_DBStore() );
		\ActionScheduler::store()->init();
		\ActionScheduler::logger()->init();
		\ActionScheduler::runner()->init();
		do_action( 'action_scheduler_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		( new \ActionScheduler_StoreSchema() )->register_tables( true );
		( new \ActionScheduler_LoggerSchema() )->register_tables( true );
	}

	/**
	 * Our Action Scheduler rows as action_id => status.
	 *
	 * @return array<int, string>
	 */
	private function our_actions(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.action_id, a.status FROM {$wpdb->prefix}actionscheduler_actions a INNER JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id WHERE g.slug = %s",
				Jobs::GROUP
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['action_id'] ] = $row['status'];
		}
		return $out;
	}

	/**
	 * How many Action Scheduler groups carry our slug.
	 */
	private function our_group_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = %s", Jobs::GROUP ) );
	}
}
