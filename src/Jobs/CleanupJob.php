<?php
/**
 * The daily clean-up (SPEC §8 F2).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Jobs;

// Our own tables, bounded batches; values go through prepare().
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Jobs;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_Error;

/**
 * Deletes old search counts and unused dictionary words, and asks for a build when the indexed content types changed.
 */
final class CleanupJob {

	const COUNT_BATCH = 1000;
	const WORD_BATCH  = 500;
	const KEEP_DAYS   = 90;
	const RETRY_AFTER = 1800;

	/**
	 * Registers the job with CORE C5. Schedules nothing.
	 */
	public static function register(): void {
		Jobs::register(
			'cleanup',
			array(
				'callback'   => array( self::class, 'run' ),
				'time_limit' => 20,
			)
		);
	}

	/**
	 * The C5 callback.
	 *
	 * @param float $deadline Unix time with microseconds.
	 * @return bool Always false: the next daily run does the rest.
	 */
	public static function run( float $deadline ): bool {
		if ( false === get_option( 'perfsearch_db_version', false ) ) {
			return false;
		}
		$token = Lock::take( 'cleanup' );
		if ( null === $token ) {
			self::retry_today();
			return false;
		}
		try {
			self::tasks( $token, $deadline );
		} finally {
			Lock::free( $token );
		}
		IndexJob::wake();
		return false;
	}

	/**
	 * Runs the three tasks in order; stops at the first failure or when the build starts.
	 *
	 * @param string $token    The lock token.
	 * @param float  $deadline Unix time with microseconds.
	 */
	private static function tasks( string $token, float $deadline ): void {
		$gone = self::check_tables();
		if ( null === $gone ) {
			return;
		}
		$log_ok = ! in_array( 'log', $gone, true );
		if ( $log_ok && ! self::loop( $token, $deadline, array( self::class, 'count_batch' ) ) ) {
			return;
		}
		if ( ! self::loop( $token, $deadline, array( self::class, 'word_batch' ) ) ) {
			return;
		}
		if ( 'ready' === State::get()['index'] && Lock::heartbeat( $token ) ) {
			self::type_check();
		}
	}

	/**
	 * Repeats a batch until it has nothing left. False when the task must not go on.
	 *
	 * @param string   $token    The lock token.
	 * @param float    $deadline Unix time.
	 * @param callable $batch    Returns the number of rows handled, or a WP_Error.
	 * @return bool True when the task finished (or the deadline passed) and the next one may run.
	 */
	private static function loop( string $token, float $deadline, callable $batch ): bool {
		while ( microtime( true ) < $deadline ) {
			if ( ! Lock::heartbeat( $token ) || 'building' === State::get()['index'] ) {
				return false;
			}
			$done = $batch();
			if ( is_wp_error( $done ) ) {
				Events::failure( 'cleanup', $done->get_error_message() );
				self::note( $done->get_error_message() );
				return false;
			}
			if ( 0 === $done ) {
				return true;
			}
		}
		return true;
	}

	/**
	 * Deletes up to a batch of count rows older than the keep window.
	 *
	 * @return int|WP_Error Rows deleted.
	 */
	public static function count_batch() {
		global $wpdb;
		$cutoff   = gmdate( 'Y-m-d', time() - ( self::KEEP_DAYS - 1 ) * DAY_IN_SECONDS );
		$previous = $wpdb->suppress_errors( true );
		$deleted  = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Tables::name( 'log' ) . ' WHERE day < %s LIMIT %d', $cutoff, self::COUNT_BATCH ) );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		return false === $deleted ? new WP_Error( 'perfsearch_db', $error ) : (int) $deleted;
	}

	/**
	 * Deletes up to a batch of unused words with their trigrams.
	 *
	 * @return int|WP_Error Words deleted.
	 */
	public static function word_batch() {
		global $wpdb;
		$terms    = Tables::name( 'terms' );
		$previous = $wpdb->suppress_errors( true );
		$ids      = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$terms} WHERE doc_count = 0 ORDER BY term_id ASC LIMIT %d", self::WORD_BATCH ) ) );
		$deleted  = 0;
		if ( $ids ) {
			$list  = implode( ',', $ids );
			$grams = $wpdb->query( 'DELETE FROM ' . Tables::name( 'trigrams' ) . " WHERE term_id IN ({$list})" );
			if ( false !== $grams ) {
				$deleted = $wpdb->query( "DELETE FROM {$terms} WHERE term_id IN ({$list}) AND doc_count = 0" );
			}
		}
		$error = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		if ( '' !== $error || false === $deleted ) {
			return new WP_Error( 'perfsearch_db', $error );
		}
		if ( $deleted > 0 ) {
			self::lower_terms( (int) $deleted );
		}
		return (int) $deleted;
	}

	/**
	 * Asks for a build when the indexed types or the skipped terms differ from the last build's.
	 */
	private static function type_check(): void {
		$state = State::get();
		$types = (array) $state['types'];
		sort( $types, SORT_STRING );
		if ( Extractor::indexed_types() !== $types || Extractor::skip_terms() !== array_map( 'intval', (array) $state['skip_terms'] ) ) {
			BuildJob::request();
		}
	}

	/**
	 * Tables that are missing. Index tables or the queue gone stops a ready index; a missing log sets log_missing.
	 *
	 * @return string[]|null The missing tables, or null when the run must end.
	 */
	private static function check_tables(): ?array {
		$gone = Tables::missing();
		if ( is_wp_error( $gone ) ) {
			Events::failure( 'cleanup', $gone->get_error_message() );
			self::note( $gone->get_error_message() );
			return null;
		}
		$other = array_values( array_diff( $gone, Tables::OPTIONAL ) );
		State::write(
			static function ( array $current ) use ( $gone, $other ) {
				$changes = array();
				if ( $other && 'ready' === $current['index'] ) {
					$changes = array(
						'index'      => 'stopped',
						'stopped_by' => 'table_missing',
					);
				}
				if ( in_array( 'log', $gone, true ) && ! $current['log_missing'] ) {
					$changes['log_missing'] = true;
				}
				if ( in_array( 'rules', $gone, true ) && ! $current['rules_missing'] ) {
					$changes['rules_missing'] = true;
				}
				return $changes ? $changes : null;
			}
		);
		if ( $other ) {
			Events::failure( 'cleanup', 'An index table is missing: ' . $other[0], array( 'object' => $other[0] ) );
			return null;
		}
		return $gone;
	}

	/**
	 * Lowers the state's word count, guarded: only while the index is ready.
	 *
	 * @param int $deleted Words removed.
	 */
	private static function lower_terms( int $deleted ): void {
		State::write(
			static function ( array $current ) use ( $deleted ) {
				return 'ready' === $current['index'] ? array( 'terms' => max( 0, (int) $current['terms'] - $deleted ) ) : null;
			}
		);
	}

	/**
	 * Records the failure in the state's last_error.
	 *
	 * @param string $message The error.
	 */
	private static function note( string $message ): void {
		State::write(
			static function () use ( $message ) {
				return array( 'last_error' => State::error( $message ) );
			}
		);
	}

	/**
	 * The lock is held: try again in 30 minutes unless that is after midnight UTC.
	 */
	private static function retry_today(): void {
		if ( null !== self::retry_time( time() ) ) {
			Jobs::start_in( 'cleanup', self::RETRY_AFTER );
		}
	}

	/**
	 * The Unix time of the next retry, or null when it would fall after midnight UTC.
	 *
	 * Takes the time as an argument so the rule can be tested with a fixed clock.
	 *
	 * @param int $now Unix time.
	 * @return int|null
	 */
	public static function retry_time( int $now ): ?int {
		$next_midnight = ( (int) floor( $now / DAY_IN_SECONDS ) + 1 ) * DAY_IN_SECONDS;
		$retry         = $now + self::RETRY_AFTER;
		return $retry < $next_midnight ? $retry : null;
	}
}
