<?php
/**
 * The background job runner (CORE C5): Action Scheduler when present, otherwise WP-Cron.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Core;

/**
 * Knows nothing about search. One pending run per job, a time limit, a per-job lock, and an
 * uncaught error is recorded, never retried here (STANDARDS N8).
 */
final class Jobs {

	const OPTION      = 'perfsearch_jobs';
	const LOCK_PREFIX = 'perfsearch_joblock_';
	const HOOK_PREFIX = 'perfsearch_job_';
	const GROUP       = 'perfsearch';

	/** Seconds a run may take when the job does not say. */
	const DEFAULT_LIMIT = 20;

	/**
	 * Registered jobs.
	 *
	 * @var array<string, array{callback: callable, time_limit: int}>
	 */
	private static array $jobs = array();

	/**
	 * Forced runner, for tests.
	 *
	 * @var string|null
	 */
	private static ?string $forced = null;

	/**
	 * Registers a job: adds the action for its hook. Schedules nothing and runs no query.
	 *
	 * @param string               $name Job name, lowercase letters, digits and underscores.
	 * @param array<string, mixed> $args "callback" (called with the deadline, returns true when there is more work) and "time_limit".
	 */
	public static function register( string $name, array $args ): void {
		self::$jobs[ $name ] = array(
			'callback'   => $args['callback'],
			'time_limit' => max( 1, (int) ( $args['time_limit'] ?? self::DEFAULT_LIMIT ) ),
		);

		$run = static function () use ( $name ): void {
			self::run( $name );
		};
		remove_all_actions( self::hook( $name ) );
		remove_all_actions( self::hook( $name ) . '_daily' );
		add_action( self::hook( $name ), $run );
		add_action( self::hook( $name ) . '_daily', $run );
	}

	/**
	 * Schedules a run now unless one is pending.
	 *
	 * @param string $name Job name.
	 */
	public static function start( string $name ): bool {
		return self::start_in( $name, 0 );
	}

	/**
	 * Schedules a run in some seconds unless one is pending.
	 *
	 * @param string $name    Job name.
	 * @param int    $seconds Delay.
	 */
	public static function start_in( string $name, int $seconds ): bool {
		$hook = self::hook( $name );
		if ( self::pending( $hook ) ) {
			return false;
		}
		$when = time() + max( 0, $seconds );
		if ( self::uses_action_scheduler() ) {
			return 0 !== as_schedule_single_action( $when, $hook, array(), self::GROUP );
		}
		return true === wp_schedule_single_event( $when, $hook );
	}

	/**
	 * Schedules a run every 24 hours unless one exists.
	 *
	 * @param string $name     Job name.
	 * @param int    $first_in Seconds until the first run.
	 */
	public static function daily( string $name, int $first_in = HOUR_IN_SECONDS ): bool {
		$hook = self::hook( $name ) . '_daily';
		if ( self::pending( $hook ) ) {
			return false;
		}
		$when = time() + max( 0, $first_in );
		if ( self::uses_action_scheduler() ) {
			return 0 !== as_schedule_recurring_action( $when, DAY_IN_SECONDS, $hook, array(), self::GROUP );
		}
		return true === wp_schedule_event( $when, 'daily', $hook );
	}

	/**
	 * Removes every pending run of one job, from both runners.
	 *
	 * @param string $name Job name.
	 */
	public static function cancel( string $name ): void {
		$hook = self::hook( $name );
		self::clear_hooks( array( $hook, $hook . '_daily' ) );
	}

	/**
	 * Removes every pending run of every job of ours (deactivation, uninstall).
	 */
	public static function unschedule_all(): void {
		self::clear_hooks( null );
		self::forget_group();
	}

	/**
	 * Deletes our finished, failed and cancelled Action Scheduler rows and our group, which it never removes itself,
	 * so nothing with our prefix stays after uninstall (QUALITY §3.1). A run still in progress keeps its row and the group.
	 */
	private static function forget_group(): void {
		global $wpdb;
		if ( ! self::action_scheduler_loaded() ) {
			return;
		}
		// One status per query: without a status Action Scheduler matches every row, in-progress ones included.
		// The values are ActionScheduler_Store::STATUS_COMPLETE, STATUS_FAILED and STATUS_CANCELED.
		foreach ( array( 'complete', 'failed', 'canceled' ) as $status ) {
			self::delete_group_actions_with_status( $status );
		}
		// Direct query: Action Scheduler has no call to remove a group.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = %s AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}actionscheduler_actions a WHERE a.group_id = {$wpdb->prefix}actionscheduler_groups.group_id)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::GROUP
			)
		);
	}

	/**
	 * Deletes up to 100 batches of 100 of our actions with one status.
	 *
	 * @param string $status Action Scheduler status.
	 */
	private static function delete_group_actions_with_status( string $status ): void {
		$query = array(
			'group'    => self::GROUP,
			'status'   => $status,
			'per_page' => 100,
		);
		$store = \ActionScheduler::store();
		for ( $batches = 0; $batches < 100; $batches++ ) {
			$ids = as_get_scheduled_actions( $query, 'ids' );
			if ( ! $ids ) {
				return;
			}
			foreach ( $ids as $id ) {
				try {
					$store->delete_action( (string) $id );
				} catch ( \InvalidArgumentException $e ) {
					// Another process already deleted this row: a failed delete is ignored, uninstall goes on.
					continue;
				}
			}
		}
	}

	/**
	 * What the screen and diagnostics show about a job.
	 *
	 * @param string $name Job name.
	 * @return array{scheduled: ?int, running: bool, runner: string, last_run: ?int, last_error: ?array{text: string, time: int}}
	 */
	public static function status( string $name ): array {
		$hook      = self::hook( $name );
		$times     = array();
		$scheduled = self::next_run( $hook );
		if ( null !== $scheduled ) {
			$times[] = $scheduled;
		}
		$daily = self::next_run( $hook . '_daily' );
		if ( null !== $daily ) {
			$times[] = $daily;
		}
		$stored = self::stored();
		$limit  = self::$jobs[ $name ]['time_limit'] ?? self::DEFAULT_LIMIT;
		return array(
			'scheduled'  => $times ? min( $times ) : null,
			'running'    => self::lock_is_fresh( $name, $limit ),
			'runner'     => self::uses_action_scheduler() ? 'action-scheduler' : 'wp-cron',
			'last_run'   => $stored[ $name ]['last_run'] ?? null,
			'last_error' => $stored[ $name ]['last_error'] ?? null,
		);
	}

	/**
	 * Forces a runner, or null to choose by what is loaded.
	 *
	 * @internal For tests.
	 * @param string|null $runner "action-scheduler", "wp-cron" or null.
	 */
	public static function use_runner( ?string $runner ): void {
		self::$forced = $runner;
	}

	/**
	 * Runs one job under its lock.
	 *
	 * @param string $name Job name.
	 */
	private static function run( string $name ): void {
		$job = self::$jobs[ $name ] ?? null;
		if ( null === $job || ! self::take_lock( $name, $job['time_limit'] ) ) {
			return;
		}
		$more = false;
		try {
			$more = (bool) call_user_func( $job['callback'], microtime( true ) + $job['time_limit'] );
		} catch ( \Throwable $e ) {
			self::record_error( $name, $e->getMessage() );
		} finally {
			delete_option( self::LOCK_PREFIX . $name );
			self::remember( $name, 'last_run', time() );
		}
		if ( $more ) {
			self::start( $name );
		}
	}

	/**
	 * Takes the per-job lock; an older one than limit + 60 seconds is a crashed run and is replaced.
	 *
	 * @param string $name  Job name.
	 * @param int    $limit Time limit.
	 */
	private static function take_lock( string $name, int $limit ): bool {
		$key = self::LOCK_PREFIX . $name;
		if ( add_option( $key, time(), '', false ) ) {
			return true;
		}
		if ( self::lock_is_fresh( $name, $limit ) ) {
			return false;
		}
		delete_option( $key );
		return add_option( $key, time(), '', false );
	}

	/**
	 * Whether a run younger than limit + 60 seconds holds the lock.
	 *
	 * @param string $name  Job name.
	 * @param int    $limit Time limit.
	 */
	private static function lock_is_fresh( string $name, int $limit ): bool {
		wp_cache_delete( self::LOCK_PREFIX . $name, 'options' );
		$taken = get_option( self::LOCK_PREFIX . $name, false );
		return false !== $taken && ( time() - (int) $taken ) < $limit + 60;
	}

	/**
	 * Records an uncaught error in the event log and the job's progress.
	 *
	 * @param string $name    Job name.
	 * @param string $message Error text.
	 */
	private static function record_error( string $name, string $message ): void {
		$text = Events::failure( 'job', $message, array( 'object' => $name ) );
		self::remember(
			$name,
			'last_error',
			array(
				'text' => $text,
				'time' => time(),
			)
		);
	}

	/**
	 * Stores one progress value of a job.
	 *
	 * @param string $name  Job name.
	 * @param string $key   "last_run" or "last_error".
	 * @param mixed  $value Value.
	 */
	private static function remember( string $name, string $key, $value ): void {
		$all                  = self::stored();
		$all[ $name ][ $key ] = $value;
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, $all, '', false );
			return;
		}
		update_option( self::OPTION, $all, false );
	}

	/**
	 * The stored progress of every job.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Whether a run of the hook is pending.
	 *
	 * @param string $hook Hook name.
	 */
	private static function pending( string $hook ): bool {
		return null !== self::next_run( $hook );
	}

	/**
	 * Timestamp of the hook's next run on the chosen runner.
	 *
	 * @param string $hook Hook name.
	 */
	private static function next_run( string $hook ): ?int {
		if ( self::uses_action_scheduler() ) {
			$next = as_next_scheduled_action( $hook, null, self::GROUP );
			return is_int( $next ) ? $next : ( true === $next ? time() : null );
		}
		$next = wp_next_scheduled( $hook );
		return false === $next ? null : (int) $next;
	}

	/**
	 * Removes pending runs from both runners.
	 *
	 * @param string[]|null $hooks Hooks to clear; null for every hook of ours.
	 */
	private static function clear_hooks( ?array $hooks ): void {
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				$ours = null === $hooks ? str_starts_with( (string) $hook, self::HOOK_PREFIX ) : in_array( $hook, $hooks, true );
				if ( $ours ) {
					wp_unschedule_hook( (string) $hook );
				}
			}
		}
		if ( ! self::action_scheduler_loaded() ) {
			return;
		}
		foreach ( $hooks ?? array( '' ) as $hook ) {
			as_unschedule_all_actions( $hook, array(), self::GROUP );
		}
	}

	/**
	 * Whether runs go to Action Scheduler.
	 */
	private static function uses_action_scheduler(): bool {
		if ( null !== self::$forced ) {
			return 'action-scheduler' === self::$forced && self::action_scheduler_loaded();
		}
		return self::action_scheduler_loaded();
	}

	/**
	 * Action Scheduler's functions exist and it has started.
	 */
	private static function action_scheduler_loaded(): bool {
		return function_exists( 'as_schedule_single_action' ) && did_action( 'action_scheduler_init' ) > 0;
	}

	/**
	 * The hook name of a job.
	 *
	 * @param string $name Job name.
	 */
	private static function hook( string $name ): string {
		return self::HOOK_PREFIX . $name;
	}
}
