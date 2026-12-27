<?php
/**
 * The background job that works the queue (SPEC §8 F2).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Jobs;

// The posts' term links, read in bounded batches; values go through prepare().
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

use Performant\SiteSearch\Ancestors;
use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Jobs;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Queue;
use Performant\SiteSearch\Renderer;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_Error;

/**
 * Works the queue oldest first, 100 rows or the deadline a batch. Never runs in the request that saves a post.
 */
final class IndexJob {

	const BATCH      = 100;
	const TERM_PAGE  = 500;
	const MAX_FAILED = 3;

	/**
	 * Registers the job with CORE C5. Schedules nothing.
	 */
	public static function register(): void {
		Jobs::register(
			'index',
			array(
				'callback'   => array( self::class, 'run' ),
				'time_limit' => 20,
			)
		);
	}

	/**
	 * Schedules a run.
	 */
	public static function request(): void {
		Jobs::start( 'index' );
	}

	/**
	 * Schedules a run when the index is ready and rows are waiting. Call it after freeing the lock.
	 */
	public static function wake(): void {
		if ( 'ready' !== State::get()['index'] ) {
			return;
		}
		$stats = Queue::stats();
		if ( ! is_wp_error( $stats ) && $stats['count'] > 0 ) {
			Jobs::start( 'index' );
		}
	}

	/**
	 * The C5 callback: batches back to back under our lock until one does not say "more" or time is up.
	 *
	 * @param float $deadline Unix time with microseconds.
	 * @return bool True when there is more to do now (always false: the wake-up schedules it).
	 */
	public static function run( float $deadline ): bool {
		if ( false === get_option( 'perfsearch_db_version', false ) ) {
			return false;
		}
		$token = Lock::take( 'index' );
		if ( null === $token ) {
			return false;
		}
		$result = 'ended';
		try {
			do {
				$result = self::batch( $token, $deadline );
			} while ( 'more' === $result && microtime( true ) < $deadline );
		} finally {
			Lock::free( $token );
		}
		if ( 'failed' !== $result ) {
			self::wake();
		}
		return false;
	}

	/**
	 * One batch.
	 *
	 * @param string $token    The lock token.
	 * @param float  $deadline Unix time with microseconds.
	 * @return string "more", "done", "failed" or "ended".
	 */
	public static function batch( string $token, float $deadline ): string {
		Renderer::begin( $deadline );
		try {
			return self::run_batch( $token, $deadline );
		} finally {
			Renderer::end();
		}
	}

	/**
	 * The batch inside the drawing window.
	 *
	 * @param string $token    The lock token.
	 * @param float  $deadline Unix time.
	 * @return string The result.
	 */
	private static function run_batch( string $token, float $deadline ): string {
		if ( ! Lock::heartbeat( $token ) ) {
			return 'ended';
		}
		$state = State::get();
		if ( 'stopped' === $state['index'] ) {
			Queue::clear();
			return 'ended';
		}
		if ( 'ready' !== $state['index'] ) {
			return 'ended';
		}
		$over = Queue::over_cap();
		if ( true === $over ) {
			BuildJob::request();
			return 'ended';
		}
		$rows = is_wp_error( $over ) ? $over : Queue::oldest( self::BATCH );
		if ( ! is_wp_error( $rows ) && ! $rows ) {
			return 'done';
		}
		$terms_full = false;
		$error      = is_wp_error( $rows ) ? $rows : self::work( $rows, new Indexer( (int) $state['terms'], (array) $state['skip_terms'] ), $deadline, $terms_full );
		$stats      = BuildJob::stats();
		if ( null === $error && null === $stats ) {
			$error = new WP_Error( 'perfsearch_db', 'The index could not be counted.' );
		}
		return null !== $error ? self::fail( $state, $error, (array) $stats ) : self::succeed( $stats, $terms_full );
	}

	/**
	 * Works the rows until the deadline; at least one is always worked.
	 *
	 * Shared with the build's catch-up.
	 *
	 * @param array<int, array<string, int>> $rows       Queue rows.
	 * @param Indexer                        $indexer    The indexer.
	 * @param float                          $deadline   Unix time.
	 * @param bool                           $terms_full Set when the dictionary is full.
	 * @return WP_Error|null
	 */
	public static function work( array $rows, Indexer $indexer, float $deadline, bool &$terms_full ): ?WP_Error {
		$post_ids = array();
		foreach ( $rows as $row ) {
			if ( Queue::POST === $row['kind'] ) {
				$post_ids[] = (int) $row['object_id'];
			}
		}
		Extractor::prime_meta( $post_ids );
		_prime_post_caches( $post_ids, false, false );
		Ancestors::prime( array_filter( array_map( 'get_post', $post_ids ) ) );
		foreach ( $rows as $n => $row ) {
			if ( $n > 0 && microtime( true ) >= $deadline ) {
				break;
			}
			if ( Queue::TERM === $row['kind'] ) {
				$done = self::work_term( $row );
			} elseif ( Queue::DESCENDANTS === $row['kind'] ) {
				$done = self::work_children( $row );
			} else {
				$done = self::work_post( $row['object_id'], $indexer, $terms_full );
			}
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		return null;
	}

	/**
	 * Indexes or removes one post, then drops its row.
	 *
	 * @param int     $post_id    Post ID.
	 * @param Indexer $indexer    The indexer.
	 * @param bool    $terms_full Set when the dictionary is full.
	 * @return true|WP_Error
	 */
	private static function work_post( int $post_id, Indexer $indexer, bool &$terms_full ) {
		$post = get_post( $post_id );
		if ( $post && Extractor::is_searchable( $post ) ) {
			$done = $indexer->index( $post );
			if ( ! is_wp_error( $done ) ) {
				$terms_full = $terms_full || $done['terms_full'];
			}
		} else {
			$done = $indexer->remove( $post_id );
		}
		return is_wp_error( $done ) ? $done : Queue::delete( Queue::POST, $post_id );
	}

	/**
	 * Turns the next page of a term's posts into post rows.
	 *
	 * @param array<string, int> $row The term row.
	 * @return true|WP_Error
	 */
	private static function work_term( array $row ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$ids      = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d AND object_id > %d ORDER BY object_id ASC LIMIT %d",
				$row['object_id'],
				$row['cursor_id'],
				self::TERM_PAGE
			)
		);
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		if ( '' !== $error ) {
			return new WP_Error( 'perfsearch_db', $error );
		}
		$ids   = array_map( 'intval', $ids );
		$added = Queue::add( Queue::POST, $ids );
		if ( is_wp_error( $added ) ) {
			return $added;
		}
		if ( count( $ids ) < self::TERM_PAGE ) {
			return Queue::delete( Queue::TERM, $row['object_id'] );
		}
		return Queue::advance( Queue::TERM, $row['object_id'], max( $ids ) );
	}

	/**
	 * Turns the next page of a parent's children into post rows, and into descendants rows when they are parents too (SPEC F18).
	 *
	 * @param array<string, int> $row The descendants row.
	 * @return true|WP_Error
	 */
	private static function work_children( array $row ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$children = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_type FROM {$wpdb->posts} WHERE post_parent = %d AND ID > %d ORDER BY ID ASC LIMIT %d",
				$row['object_id'],
				$row['cursor_id'],
				self::TERM_PAGE
			),
			ARRAY_A
		);
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		if ( '' !== $error ) {
			return new WP_Error( 'perfsearch_db', $error );
		}
		$ids     = array();
		$parents = array();
		foreach ( (array) $children as $child ) {
			$ids[] = (int) $child['ID'];
			if ( in_array( $child['post_type'], Ancestors::parent_types(), true ) ) {
				$parents[] = (int) $child['ID'];
			}
		}
		$added = Queue::add_many(
			array(
				Queue::POST        => $ids,
				Queue::DESCENDANTS => $parents,
			)
		);
		if ( is_wp_error( $added ) ) {
			return $added;
		}
		if ( count( $ids ) < self::TERM_PAGE ) {
			return Queue::delete( Queue::DESCENDANTS, $row['object_id'] );
		}
		return Queue::advance( Queue::DESCENDANTS, $row['object_id'], max( $ids ) );
	}

	/**
	 * A good batch.
	 *
	 * @param array<string, int> $stats      Row counts.
	 * @param bool               $terms_full Whether the dictionary filled up.
	 * @return string "more" or "ended".
	 */
	private static function succeed( array $stats, bool $terms_full ): string {
		$saved = self::put(
			array_merge(
				$stats,
				array(
					'failed_batches'  => 0,
					'last_indexed_at' => time(),
				)
			),
			$terms_full
		);
		return is_array( $saved ) ? 'more' : 'ended';
	}

	/**
	 * A failed batch: the rows stay; the failure rules of SPEC F2 apply.
	 *
	 * @param array<string, mixed> $state The state.
	 * @param WP_Error             $error What failed.
	 * @param array<string, int>   $stats Row counts, when they could be read.
	 * @return string "failed".
	 */
	private static function fail( array $state, WP_Error $error, array $stats ): string {
		$message = $error->get_error_message();
		$gone    = Tables::missing();
		$gone    = is_array( $gone ) ? array_values( array_diff( $gone, Tables::OPTIONAL ) ) : array();
		Events::failure(
			'index',
			$message,
			array(
				'object' => $gone[0] ?? '',
				'fix'    => 'Press Update now to try again.',
			)
		);
		$failed  = (int) $state['failed_batches'] + 1;
		$changes = array_merge(
			$stats,
			array(
				'last_error'     => State::error( $message ),
				'failed_batches' => $failed,
			)
		);
		if ( $gone ) {
			$changes['index']      = 'stopped';
			$changes['stopped_by'] = 'table_missing';
		}
		self::put( $changes, false );
		if ( ! $gone && $failed < self::MAX_FAILED ) {
			Jobs::start_in( 'index', BuildJob::RETRY_AFTER );
		}
		return 'failed';
	}

	/**
	 * Writes the state only while it is still ready (or a failure just stopped it).
	 *
	 * @param array<string, mixed> $changes    Keys to change.
	 * @param bool                 $terms_full Raise terms_full.
	 * @return array<string, mixed>|false|WP_Error
	 */
	private static function put( array $changes, bool $terms_full ) {
		return State::write(
			static function ( array $current ) use ( $changes, $terms_full ) {
				if ( 'ready' !== $current['index'] ) {
					return null;
				}
				if ( $terms_full ) {
					$changes['terms_full'] = true;
				}
				return $changes;
			}
		);
	}
}
