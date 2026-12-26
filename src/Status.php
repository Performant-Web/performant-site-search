<?php
/**
 * The status header: the first matching line of SPEC F6's table (SPEC §8 F6, §9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Jobs\BuildJob;
use Performant\SiteSearch\Jobs\Lock;

/**
 * Static and read-only: three statements at most (state, lock, queue). Every string is plain text; the caller escapes.
 */
final class Status {

	/** A queue row older than this many seconds is "waiting over an hour". */
	const QUEUE_LATE = 3600;

	/** Update batches that must have failed in a row for the "not reaching the index" line. */
	const FAILED_BATCHES = 3;

	/**
	 * The one line that applies.
	 *
	 * @param string|null $create_error The database error from the screen's table creation, if it failed.
	 * @return array{colour: string, code: string, text: string, actions: string[]}
	 */
	public static function header( ?string $create_error = null ): array {
		$state = State::get();
		$lock  = Lock::current();
		$queue = Queue::stats();

		if ( null !== $create_error || is_wp_error( $queue ) ) {
			$error = null !== $create_error ? $create_error : $queue->get_error_message();
			return self::line( 'red', 'tables_failed', self::tables_failed_text( $error ) );
		}

		$rows = array_merge(
			self::stopped_or_building( $state, $lock ),
			self::ready_rows( $state, $queue ),
			self::flag_rows( $state )
		);
		foreach ( $rows as $row ) {
			return $row;
		}
		return self::green( $state );
	}

	/**
	 * The product's lines for Copy diagnostics and Site Health: label to value (SPEC §8 F6). No search text, no counts row, no dictionary word.
	 *
	 * @param array<string, array{rows: int, bytes: int}>|null $sizes Tables::sizes() when the caller has read it already.
	 * @return array<string, string>
	 */
	public static function diagnostics( ?array $sizes = null ): array {
		$state = State::get();
		$lines = array(
			'Index state'     => (string) $state['index'] . ( '' !== (string) $state['stopped_by'] ? ' (stopped by ' . $state['stopped_by'] . ')' : '' ),
			'Posts indexed'   => (string) (int) $state['docs'],
			'Words'           => (string) (int) $state['terms'],
			'Total length'    => (string) (int) $state['total_len'],
			'Built at (UTC)'  => self::utc( $state['built_at'] ),
			'Last indexed at' => self::utc( $state['last_indexed_at'] ),
		);
		$sizes = $sizes ?? Tables::sizes();
		foreach ( Tables::ALL as $short ) {
			$lines[ 'Table ' . $short ] = isset( $sizes[ $short ] )
				? sprintf( '%d rows, %s MB', $sizes[ $short ]['rows'], number_format( $sizes[ $short ]['bytes'] / MB_IN_BYTES, 1, '.', '' ) )
				: 'missing';
		}
		$lines = array_merge( $lines, self::queue_and_settings( $state ) );
		return $lines;
	}

	/**
	 * The queue, settings, caps and flags lines.
	 *
	 * @param array<string, mixed> $state The state.
	 * @return array<string, string>
	 */
	private static function queue_and_settings( array $state ): array {
		$queue    = Queue::stats();
		$settings = Settings::get();
		$waiting  = 'unreadable';
		if ( ! is_wp_error( $queue ) ) {
			$waiting = sprintf( '%d rows', $queue['count'] );
			if ( null !== $queue['oldest'] ) {
				$waiting .= sprintf( ', oldest %d minutes', (int) floor( ( time() - $queue['oldest'] ) / 60 ) );
			}
		}
		return array(
			'Queue'                => $waiting,
			'Search in'            => null === $settings['post_types'] ? 'all' : implode( ', ', array_map( 'strval', (array) $settings['post_types'] ) ),
			'Count searches'       => $settings['log'] ? 'on' : 'off',
			'Keep data'            => Settings::keep_data() ? 'on' : 'off',
			'Cap, posts'           => (string) (int) apply_filters( 'perfsearch_max_posts', 50000 ),
			'Cap, words'           => (string) (int) apply_filters( 'perfsearch_max_terms', 500000 ),
			'Cap, results'         => (string) (int) apply_filters( 'perfsearch_max_results', 500 ),
			'Cap, log texts a day' => (string) (int) apply_filters( 'perfsearch_log_daily_cap', 500 ),
			'Dictionary full'      => $state['terms_full'] ? 'yes' : 'no',
			'Counts table missing' => $state['log_missing'] ? 'yes' : 'no',
			'Rules table missing'  => $state['rules_missing'] ? 'yes' : 'no',
			'Failed searches'      => (string) (int) $state['search_failures'],
			'Last error'           => self::last_error( $state ),
			'Stored types'         => implode( ', ', array_map( 'strval', (array) $state['types'] ) ),
			'Skipped words'        => (string) count( (array) $state['skip_terms'] ),
		);
	}

	/**
	 * A UTC timestamp as text, "never" when unset.
	 *
	 * @param mixed $time Timestamp or null.
	 */
	private static function utc( $time ): string {
		return $time ? gmdate( 'Y-m-d H:i:s', (int) $time ) : 'never';
	}

	/**
	 * The stored last error with its time, "none" when there is none.
	 *
	 * @param array<string, mixed> $state The state.
	 */
	private static function last_error( array $state ): string {
		$text = self::error_text( $state );
		if ( '' === $text ) {
			return 'none';
		}
		$time = is_array( $state['last_error'] ) && isset( $state['last_error']['time'] ) ? self::utc( $state['last_error']['time'] ) . ' UTC: ' : '';
		return $time . $text;
	}

	/**
	 * Candidate lines in table order, from the red table row down to the building line.
	 *
	 * @param array<string, mixed>      $state The state.
	 * @param array<string, mixed>|null $lock  Lock::current().
	 * @return array<int, array{colour: string, code: string, text: string, actions: string[]}>
	 */
	private static function stopped_or_building( array $state, ?array $lock ): array {
		$error = self::error_text( $state );
		if ( 'stopped' === $state['index'] ) {
			$by = (string) $state['stopped_by'];
			if ( 'table_missing' === $by ) {
				return array( self::line( 'red', 'table_missing', __( 'One of the plugin\'s tables was missing, so WordPress\'s own search is in use. Build the index again to restore it.', 'performant-site-search' ), array( 'build' ) ) );
			}
			if ( 'search_failed' === $by ) {
				/* translators: %s: the last database error. */
				return array( self::line( 'red', 'search_failed', sprintf( __( 'Searches stopped after 5 database errors in a row: %s. WordPress\'s own search is in use.', 'performant-site-search' ), $error ), array( 'build' ) ) );
			}
			if ( 'build_failed' === $by ) {
				/* translators: %s: the last database error. */
				return array( self::line( 'red', 'build_failed', sprintf( __( 'The index could not be built: %s. WordPress\'s own search is in use.', 'performant-site-search' ), $error ), array( 'build' ) ) );
			}
			return array( self::line( 'amber', 'cancel', __( 'The index is not built, so WordPress\'s own search is in use.', 'performant-site-search' ), array( 'build' ) ) );
		}
		if ( 'building' !== $state['index'] ) {
			return array();
		}
		if ( BuildJob::is_stalled( $state, $lock ) ) {
			$since   = null !== $lock ? (int) $lock['heartbeat'] : (int) $state['build_requested_at'];
			$minutes = (int) floor( ( time() - $since ) / 60 );
			/* translators: %s: whole minutes since the build last moved. */
			$text = _n( 'The build has not moved for %s minute. Background tasks may not be running on this site, or the last batch stopped without finishing. WordPress\'s own search is in use.', 'The build has not moved for %s minutes. Background tasks may not be running on this site, or the last batch stopped without finishing. WordPress\'s own search is in use.', $minutes, 'performant-site-search' );
			return array( self::line( 'amber', 'stalled', sprintf( $text, number_format_i18n( $minutes ) ), array( 'build', 'cancel' ) ) );
		}
		/* translators: 1: posts done, 2: posts in total. */
		$text = __( 'Building the index: %1$s of %2$s posts. WordPress\'s own search is in use until it finishes.', 'performant-site-search' );
		return array( self::line( 'amber', 'building', sprintf( $text, number_format_i18n( (int) $state['build_done'] ), number_format_i18n( (int) $state['build_total'] ) ), array( 'cancel' ) ) );
	}

	/**
	 * The amber lines that need the state `ready`.
	 *
	 * @param array<string, mixed>                $state The state.
	 * @param array{count: int, oldest: int|null} $queue Queue::stats().
	 * @return array<int, array{colour: string, code: string, text: string, actions: string[]}>
	 */
	private static function ready_rows( array $state, array $queue ): array {
		if ( 'ready' !== $state['index'] ) {
			return array();
		}
		$rows = array();
		if ( (int) $state['failed_batches'] >= self::FAILED_BATCHES ) {
			/* translators: %s: the last database error. */
			$rows[] = self::line( 'amber', 'update_failing', sprintf( __( 'Changed posts are not reaching the index: %s.', 'performant-site-search' ), self::error_text( $state ) ), array( 'update' ) );
		}
		if ( null !== $queue['oldest'] && time() - $queue['oldest'] > self::QUEUE_LATE ) {
			/* translators: %s: how many changed posts are waiting. */
			$text   = _n( '%s changed post has been waiting over an hour. Background tasks may not be running on this site.', '%s changed posts have been waiting over an hour. Background tasks may not be running on this site.', $queue['count'], 'performant-site-search' );
			$rows[] = self::line( 'amber', 'queue_waiting', sprintf( $text, number_format_i18n( $queue['count'] ) ), array( 'update' ) );
		}
		$cap = (int) apply_filters( 'perfsearch_max_posts', 50000 );
		if ( (int) $state['docs'] >= $cap ) {
			/* translators: 1: the cap on posts in the index. */
			$text   = __( 'The index holds the %1$s newest posts. Older posts can\'t be found by search. Raise the cap with the perfsearch_max_posts filter.', 'performant-site-search' );
			$rows[] = self::line( 'amber', 'index_full', sprintf( $text, number_format_i18n( $cap ) ) );
		}
		if ( (int) $state['search_failures'] > 0 ) {
			$n = (int) $state['search_failures'];
			/* translators: 1: number of failed searches, 2: the last database error. */
			$text   = _n( '%1$s search failed and was answered by WordPress\'s own search: %2$s.', '%1$s searches failed and were answered by WordPress\'s own search: %2$s.', $n, 'performant-site-search' );
			$rows[] = self::line( 'amber', 'search_failures', sprintf( $text, number_format_i18n( $n ), self::error_text( $state ) ) );
		}
		return $rows;
	}

	/**
	 * The amber lines under the `ready` ones: the counts table, the dictionary cap, changed types.
	 *
	 * @param array<string, mixed> $state The state.
	 * @return array<int, array{colour: string, code: string, text: string, actions: string[]}>
	 */
	private static function flag_rows( array $state ): array {
		$rows = array();
		if ( ! empty( $state['log_missing'] ) ) {
			$rows[] = self::line( 'amber', 'log_missing', __( 'The search counts table was missing, so counting paused. It has been created again; earlier counts are lost. Search was not affected.', 'performant-site-search' ) );
		}
		if ( ! empty( $state['rules_missing'] ) ) {
			$rows[] = self::line( 'amber', 'rules_missing', __( 'The synonyms and redirects table was missing, so they paused. It has been created again; the earlier ones are lost. Search was not affected.', 'performant-site-search' ) );
		}
		if ( ! empty( $state['terms_full'] ) ) {
			$cap = (int) apply_filters( 'perfsearch_max_terms', 500000 );
			/* translators: %s: the cap on words in the dictionary. */
			$text   = __( 'The dictionary is full at %s words, so new words are not being added. Raise the cap with the perfsearch_max_terms filter, then press Build index.', 'performant-site-search' );
			$rows[] = self::line( 'amber', 'terms_full', sprintf( $text, number_format_i18n( $cap ) ), array( 'build' ) );
		}
		if ( 'ready' === $state['index'] && self::types_changed( $state ) ) {
			$rows[] = self::line( 'amber', 'types_changed', __( 'The content types to search have changed. The index is rebuilt overnight; press Build index to do it now.', 'performant-site-search' ), array( 'build' ) );
		}
		return $rows;
	}

	/**
	 * Whether the indexed post types differ from the ones the index was built with.
	 *
	 * @param array<string, mixed> $state The state.
	 */
	private static function types_changed( array $state ): bool {
		$stored = array_map( 'strval', (array) $state['types'] );
		sort( $stored, SORT_STRING );
		return Extractor::indexed_types() !== $stored;
	}

	/**
	 * The green line; only the state `ready` reaches it.
	 *
	 * @param array<string, mixed> $state The state.
	 * @return array{colour: string, code: string, text: string, actions: string[]}
	 */
	private static function green( array $state ): array {
		$latest = max( (int) $state['built_at'], (int) $state['last_indexed_at'] );
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$time   = (string) wp_date( $format, $latest );
		$n      = (int) $state['docs'];
		/* translators: 1: posts indexed, 2: date and time of the last update. */
		$text = _n( 'Search is on. %1$s post indexed. Last updated %2$s.', 'Search is on. %1$s posts indexed. Last updated %2$s.', $n, 'performant-site-search' );
		return self::line( 'green', 'on', sprintf( $text, number_format_i18n( $n ), $time ) );
	}

	/**
	 * The first red line's text.
	 *
	 * @param string $error The database error.
	 */
	private static function tables_failed_text( string $error ): string {
		/* translators: %s: the database error. */
		return sprintf( __( 'The plugin\'s tables could not be created: %s. WordPress\'s own search is in use.', 'performant-site-search' ), $error );
	}

	/**
	 * The stored, already redacted last error text.
	 *
	 * @param array<string, mixed> $state The state.
	 */
	private static function error_text( array $state ): string {
		$error = $state['last_error'];
		if ( is_array( $error ) ) {
			return (string) ( $error['text'] ?? '' );
		}
		return (string) $error;
	}

	/**
	 * One header line.
	 *
	 * @param string   $colour  red, amber or green.
	 * @param string   $code    Stable key of the row.
	 * @param string   $text    Plain text.
	 * @param string[] $actions build, cancel, update.
	 * @return array{colour: string, code: string, text: string, actions: string[]}
	 */
	private static function line( string $colour, string $code, string $text, array $actions = array() ): array {
		return array(
			'colour'  => $colour,
			'code'    => $code,
			'text'    => $text,
			'actions' => $actions,
		);
	}
}
