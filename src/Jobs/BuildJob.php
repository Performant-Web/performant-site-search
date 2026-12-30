<?php
/**
 * The background build of the index (SPEC §8 F1 "Asking for a build", "The build").
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Jobs;

// Our own tables and the posts table, read in bounded batches; names come from Tables::name(), values go through prepare().
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

use Performant\SiteSearch\Ancestors;
use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Jobs;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Queue;
use Performant\SiteSearch\Renderer;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use Performant\SiteSearch\Tokenizer;
use WP_Error;

/**
 * Empties the index and walks every published post, highest ID first, 100 posts or the deadline a batch.
 * Every state write names this build's ID, so a cancelled or replaced build changes nothing.
 */
final class BuildJob {

	const BATCH       = 100;
	const MAX_FAILED  = 3;
	const RETRY_AFTER = 30;
	const STALL_AFTER = 600;

	/**
	 * Registers the job with CORE C5. Schedules nothing.
	 */
	public static function register(): void {
		Jobs::register(
			'build',
			array(
				'callback'   => array( self::class, 'run' ),
				'time_limit' => 20,
			)
		);
	}

	/**
	 * Asks for a build and schedules it.
	 *
	 * @return string|WP_Error The new build ID.
	 */
	public static function request() {
		$id = State::request_build();
		if ( ! is_wp_error( $id ) ) {
			Jobs::start( 'build' );
		}
		return $id;
	}

	/**
	 * The C5 callback: batches back to back under our lock until one does not say "more" or time is up.
	 *
	 * @param float $deadline Unix time with microseconds.
	 * @return bool True when there is more to do now.
	 */
	public static function run( float $deadline ): bool {
		if ( false === get_option( 'perfsearch_db_version', false ) ) {
			return false;
		}
		$token = Lock::take( 'build' );
		if ( null === $token ) {
			Jobs::start_in( 'build', self::RETRY_AFTER );
			return false;
		}
		$result = 'ended';
		try {
			$build_id = (string) State::get()['build_id'];
			do {
				$result = self::batch( $token, $build_id, $deadline );
			} while ( 'more' === $result && microtime( true ) < $deadline );
		} finally {
			Lock::free( $token );
		}
		IndexJob::wake();
		if ( 'failed' === $result && 'building' === State::get()['index'] ) {
			Jobs::start_in( 'build', self::RETRY_AFTER );
		}
		return 'more' === $result;
	}

	/**
	 * One batch.
	 *
	 * @param string $token    The lock token.
	 * @param string $build_id The build this run belongs to.
	 * @param float  $deadline Unix time with microseconds.
	 * @return string "more", "done", "failed" or "ended".
	 */
	public static function batch( string $token, string $build_id, float $deadline ): string {
		Renderer::begin( $deadline );
		try {
			return self::run_batch( $token, $build_id, $deadline );
		} finally {
			Renderer::end();
		}
	}

	/**
	 * The batch inside the drawing window.
	 *
	 * @param string $token    The lock token.
	 * @param string $build_id The build.
	 * @param float  $deadline Unix time.
	 * @return string The result.
	 */
	private static function run_batch( string $token, string $build_id, float $deadline ): string {
		if ( ! Lock::heartbeat( $token ) ) {
			return 'ended';
		}
		$state = State::get();
		if ( 'building' !== $state['index'] || $state['build_id'] !== $build_id ) {
			return 'ended';
		}
		$error = null;
		$setup = null === $state['build_cursor'] && null === $state['walk_ended_at'];
		if ( ! $setup ) {
			$over = Queue::over_cap();
			if ( true === $over ) {
				self::request();
				return 'ended';
			}
			$error = is_wp_error( $over ) ? $over : null;
		}
		$walk = array(
			'examined'   => 0,
			'lowest'     => null,
			'ended'      => false,
			'terms_full' => (bool) $state['terms_full'],
		);
		if ( $setup ) {
			$error = self::setup( $build_id );
			$state = State::get();
		}
		if ( null === $error && null !== $state['walk_ended_at'] ) {
			return self::catch_up( $state, $build_id, $deadline );
		}
		if ( null === $error ) {
			$error = self::walk( $state, $walk, $deadline );
		}
		$stats = self::stats();
		if ( null === $error && null === $stats ) {
			$error = new WP_Error( 'perfsearch_db', 'The index could not be counted.' );
		}
		if ( null !== $error ) {
			return self::fail( $state, $build_id, $error, (array) $stats );
		}
		return self::succeed( $state, $build_id, $walk, $stats );
	}

	/**
	 * Whether a build has stopped making progress (SPEC F1 "A stalled build").
	 *
	 * @param array<string, mixed>      $state The state.
	 * @param array<string, mixed>|null $lock  Lock::current().
	 */
	public static function is_stalled( array $state, ?array $lock ): bool {
		if ( 'building' !== $state['index'] ) {
			return false;
		}
		$since = null !== $lock ? (int) $lock['heartbeat'] : (int) $state['build_requested_at'];
		return time() - $since > self::STALL_AFTER;
	}

	/**
	 * The first batch: empties the index and stores what this build is made of.
	 *
	 * @param string $build_id Build ID.
	 * @return WP_Error|null
	 */
	private static function setup( string $build_id ): ?WP_Error {
		global $wpdb;
		$steps = Tables::ensure();
		if ( ! is_wp_error( $steps ) ) {
			$steps = Tables::empty_index();
		}
		if ( is_wp_error( $steps ) ) {
			return $steps;
		}
		$types = Extractor::indexed_types();
		$total = 0;
		if ( $types ) {
			$marks    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$statuses = Ancestors::public_statuses();
			$smarks   = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
			$sql      = "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ($marks) AND post_status IN ($smarks) AND post_password = ''";
			$total    = (int) $wpdb->get_var( $wpdb->prepare( $sql, array_merge( $types, $statuses ) ) );
		}
		$saved = self::put(
			$build_id,
			array(
				'skip_terms'  => Extractor::skip_terms(),
				'types'       => $types,
				'build_total' => $total,
				'tokenizer'   => Tokenizer::VERSION,
				'terms_full'  => false,
				'docs'        => 0,
				'total_len'   => 0,
				'terms'       => 0,
			)
		);
		return is_array( $saved ) ? null : new WP_Error( 'perfsearch_state', 'The build could not start.' );
	}

	/**
	 * Indexes the next posts until the deadline, filling $walk.
	 *
	 * @param array<string, mixed> $state The state.
	 * @param array<string, mixed> $walk  Receives examined, lowest, ended and terms_full.
	 * @param float                $deadline Unix time.
	 * @return WP_Error|null
	 */
	private static function walk( array $state, array &$walk, float $deadline ): ?WP_Error {
		if ( (int) $state['docs'] >= (int) apply_filters( 'perfsearch_max_posts', 50000 ) ) {
			$walk['ended'] = true;
			return null;
		}
		$ids = self::next_ids( (array) $state['types'], $state['build_cursor'] );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		if ( ! $ids ) {
			$walk['ended'] = true;
			return null;
		}
		$indexer = new Indexer( (int) $state['terms'], (array) $state['skip_terms'] );
		Extractor::prime_meta( $ids );
		_prime_post_caches( $ids, false, false );
		Ancestors::prime( array_filter( array_map( 'get_post', $ids ) ) );
		foreach ( $ids as $id ) {
			if ( $walk['examined'] > 0 && microtime( true ) >= $deadline ) {
				break;
			}
			$post = get_post( $id );
			if ( $post && Extractor::is_searchable( $post ) ) {
				$done = $indexer->index( $post );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				$walk['terms_full'] = $walk['terms_full'] || $done['terms_full'];
			}
			++$walk['examined'];
			$walk['lowest'] = $id;
		}
		return null;
	}

	/**
	 * The next IDs below the cursor.
	 *
	 * @param string[] $types  Indexed post types.
	 * @param int|null $cursor Lowest ID done so far.
	 * @return int[]|WP_Error
	 */
	private static function next_ids( array $types, $cursor ) {
		global $wpdb;
		if ( ! $types ) {
			return array();
		}
		$marks    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$statuses = Ancestors::public_statuses();
		$smarks   = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$args     = array_merge( $types, $statuses );
		$below    = '';
		if ( null !== $cursor ) {
			$below  = 'AND ID < %d';
			$args[] = (int) $cursor;
		}
		$args[]   = self::BATCH;
		$previous = $wpdb->suppress_errors( true );
		$ids      = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($marks) AND post_status IN ($smarks) AND post_password = '' $below ORDER BY ID DESC LIMIT %d", $args ) );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		return '' !== $error ? new WP_Error( 'perfsearch_db', $error ) : array_map( 'intval', $ids );
	}

	/**
	 * Row counts of the index, from one statement.
	 *
	 * @return array{docs:int,total_len:int,terms:int}|null Null when the query failed.
	 */
	public static function stats(): ?array {
		global $wpdb;
		$docs     = Tables::name( 'docs' );
		$previous = $wpdb->suppress_errors( true );
		$row      = $wpdb->get_row( 'SELECT COUNT(*) AS n, COALESCE(SUM(len), 0) AS l, (SELECT COUNT(*) FROM ' . Tables::name( 'terms' ) . " ) AS t FROM $docs", ARRAY_A );
		$failed   = '' !== $wpdb->last_error || ! is_array( $row );
		$wpdb->suppress_errors( $previous );
		if ( $failed ) {
			return null;
		}
		return array(
			'docs'      => (int) $row['n'],
			'total_len' => (int) $row['l'],
			'terms'     => (int) $row['t'],
		);
	}

	/**
	 * A good batch: moves the cursor, then finishes when the walk is over.
	 *
	 * @param array<string, mixed> $state    The state.
	 * @param string               $build_id Build ID.
	 * @param array<string, mixed> $walk     What the walk did.
	 * @param array<string, int>   $stats    Row counts.
	 * @return string "more", "done" or "ended".
	 */
	private static function succeed( array $state, string $build_id, array $walk, array $stats ): string {
		$changes = array_merge(
			$stats,
			array(
				'failed_batches' => 0,
				'terms_full'     => $walk['terms_full'],
				'build_done'     => (int) $state['build_done'] + $walk['examined'],
				'build_cursor'   => $walk['lowest'] ?? $state['build_cursor'],
			)
		);
		if ( $walk['ended'] ) {
			$changes['walk_ended_at'] = time();
		}
		$saved = self::put( $build_id, $changes );
		if ( is_wp_error( $saved ) ) {
			return self::fail( $state, $build_id, $saved, array() );
		}
		if ( ! is_array( $saved ) ) {
			return 'ended';
		}
		return 'more';
	}

	/**
	 * One catch-up batch: works the queue rows queued up to the end of the walk (SPEC F1 "The catch-up").
	 * Finishes the build when none is left. Progress counters do not move.
	 *
	 * @param array<string, mixed> $state    The state.
	 * @param string               $build_id Build ID.
	 * @param float                $deadline Unix time.
	 * @return string "more", "done", "failed" or "ended".
	 */
	private static function catch_up( array $state, string $build_id, float $deadline ): string {
		$rows = Queue::oldest( self::BATCH, (int) $state['walk_ended_at'] );
		if ( ! is_wp_error( $rows ) && ! $rows ) {
			return self::finish( $build_id, $state );
		}
		$terms_full = (bool) $state['terms_full'];
		$error      = is_wp_error( $rows ) ? $rows : null;
		if ( ! is_wp_error( $rows ) ) {
			$indexer = new Indexer( (int) $state['terms'], (array) $state['skip_terms'] );
			$error   = IndexJob::work( $rows, $indexer, $deadline, $terms_full );
		}
		$stats = self::stats();
		if ( null === $error && null === $stats ) {
			$error = new WP_Error( 'perfsearch_db', 'The index could not be counted.' );
		}
		if ( null !== $error ) {
			return self::fail( $state, $build_id, $error, (array) $stats );
		}
		$saved = self::put(
			$build_id,
			array_merge(
				$stats,
				array(
					'failed_batches' => 0,
					'terms_full'     => $terms_full,
				)
			)
		);
		if ( is_wp_error( $saved ) ) {
			return self::fail( $state, $build_id, $saved, array() );
		}
		return is_array( $saved ) ? 'more' : 'ended';
	}

	/**
	 * The build is complete: ready, recorded, announced.
	 *
	 * @param string               $build_id Build ID.
	 * @param array<string, mixed> $saved    The state as last saved.
	 * @return string "done" or "ended".
	 */
	private static function finish( string $build_id, array $saved ): string {
		$result = self::put(
			$build_id,
			array(
				'index'      => 'ready',
				'built_at'   => time(),
				'stopped_by' => '',
			)
		);
		if ( ! is_array( $result ) ) {
			return 'ended';
		}
		Events::record(
			'build',
			array(
				'posts'   => (int) $saved['docs'],
				'seconds' => max( 0, time() - (int) $saved['build_requested_at'] ),
			)
		);
		/**
		 * Fires when a build has finished and the index is ready.
		 *
		 * @param int $posts Posts in the index.
		 */
		do_action( 'perfsearch_index_built', (int) $saved['docs'] );
		return 'done';
	}

	/**
	 * A failed batch: nothing moves the cursor; the failure rules of SPEC F1 apply.
	 *
	 * @param array<string, mixed> $state    The state.
	 * @param string               $build_id Build ID.
	 * @param WP_Error             $error    What failed.
	 * @param array<string, int>   $stats    Row counts, when they could be read.
	 * @return string "failed".
	 */
	private static function fail( array $state, string $build_id, WP_Error $error, array $stats ): string {
		$message = $error->get_error_message();
		$gone    = Tables::missing();
		$gone    = is_array( $gone ) ? array_values( array_diff( $gone, Tables::OPTIONAL ) ) : array();
		Events::failure(
			'build',
			$message,
			array(
				'object' => $gone[0] ?? '',
				'fix'    => 'Press Build index to start again.',
			)
		);
		$failed  = (int) $state['failed_batches'] + 1;
		$changes = array_merge( $stats, array( 'last_error' => State::error( $message ) ) );
		if ( $gone ) {
			$changes = array_merge(
				$changes,
				array(
					'index'      => 'stopped',
					'stopped_by' => 'table_missing',
				)
			);
		} elseif ( $failed >= self::MAX_FAILED ) {
			$changes = array_merge(
				$changes,
				array(
					'index'          => 'stopped',
					'stopped_by'     => 'build_failed',
					'failed_batches' => $failed,
				)
			);
		} else {
			$changes['failed_batches'] = $failed;
		}
		self::put( $build_id, $changes );
		return 'failed';
	}

	/**
	 * Writes the state only while it is still this build's (SPEC §8 "Writing the state").
	 *
	 * @param string               $build_id Build ID.
	 * @param array<string, mixed> $changes  Keys to change.
	 * @return array<string, mixed>|false|WP_Error
	 */
	private static function put( string $build_id, array $changes ) {
		return State::write(
			static function ( array $current ) use ( $build_id, $changes ) {
				return 'building' === $current['index'] && $current['build_id'] === $build_id ? $changes : null;
			}
		);
	}
}
