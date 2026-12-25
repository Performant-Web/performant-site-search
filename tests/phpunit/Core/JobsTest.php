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
	 */
	public function test_with_no_runner_named_the_loaded_one_is_chosen() {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded.' );
		}
		Jobs::use_runner( null );
		Jobs::register( 'x', array( 'callback' => '__return_false' ) );
		Jobs::start( 'x' );
		$this->assertNotFalse( as_next_scheduled_action( 'perfsearch_job_x', array(), 'perfsearch' ) );
	}

	public function test_action_scheduler() {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			$this->markTestSkipped( 'Action Scheduler (WooCommerce) is not loaded.' );
		}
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

	public function test_unschedule_all_leaves_no_action_scheduler_group_of_ours() {
		global $wpdb;
		if ( ! function_exists( 'as_schedule_single_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			$this->markTestSkipped( 'Action Scheduler (WooCommerce) is not loaded.' );
		}
		Jobs::use_runner( 'action-scheduler' );
		Jobs::register( 'x', array( 'callback' => '__return_false' ) );
		$this->assertTrue( Jobs::start( 'x' ) );
		$groups = $wpdb->prefix . 'actionscheduler_groups';
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$groups} WHERE slug = %s", Jobs::GROUP ) ) );

		Jobs::unschedule_all();

		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$groups} WHERE slug = %s", Jobs::GROUP ) ) );
	}

	/**
	 * A run in progress keeps its row and our group (the docblock of Jobs::forget_group).
	 */
	public function test_unschedule_all_keeps_the_in_progress_row_and_its_group() {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			$this->markTestSkipped( 'Action Scheduler (WooCommerce) is not loaded.' );
		}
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

	public function test_unschedule_all_removes_our_rows_and_group_when_nothing_is_in_progress() {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			$this->markTestSkipped( 'Action Scheduler (WooCommerce) is not loaded.' );
		}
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
