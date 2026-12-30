<?php
/**
 * Answers the site's own search page from the index (SPEC §8 F3), and falls back to WordPress when it can't.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use Performant\SiteSearch\Core\Events;
use WP_Error;
use WP_Query;

/**
 * Hooked on pre_get_posts at priority 100. A query without "s" costs one comparison and nothing else.
 */
final class QueryHook {

	/** Seconds between two search failures in the event log. */
	const LOG_EVERY = 3600;

	/** Failed searches in a row that stop the index. */
	const MAX_FAILURES = 5;

	/** Tables whose absence stops the index. */
	const ESSENTIAL = array( 'terms', 'trigrams', 'postings', 'docs', 'pairs', 'queue' );

	/**
	 * The pre_get_posts callback.
	 *
	 * @param WP_Query $query The query.
	 */
	public static function handle( WP_Query $query ): void {
		$text = $query->get( 's' );
		if ( ! is_string( $text ) || '' === $text || ! isset( wp_load_alloptions()['perfsearch_db_version'] ) ) {
			return;
		}
		// The request's "s" arrives slashed; a quote typed for a phrase must reach the parser as a quote.
		$text = wp_unslash( $text );
		// F15: a redirected search is not searched, not counted and reads no index table.
		if ( null !== Redirector::target( $query ) ) {
			self::apply( $query, array(), null );
			return;
		}
		if ( ! self::wanted( $query, $text ) ) {
			return;
		}
		$state = State::get();
		$types = self::types_to_search( $query, $state );
		if ( 'ready' !== $state['index'] || null === $types ) {
			return;
		}

		$result = Searcher::search( $text, $types, $state, Languages::for_query( $query ) );
		if ( is_wp_error( $result ) ) {
			self::record_failure( $result, $state );
			return;
		}
		if ( $state['search_failures'] > 0 ) {
			self::clear_failures();
		}
		self::apply( $query, array_map( 'intval', wp_list_pluck( $result['rows'], 'id' ) ), $types );
		self::count_search( $query, $text, $state, 0 === $result['total'] );
	}

	/**
	 * F5: adds a handled search of the site's own search page to today's counts, when counts are on.
	 *
	 * @param WP_Query             $query The query.
	 * @param string               $text  Its "s".
	 * @param array<string, mixed> $state The state that was read.
	 * @param bool                 $zero  Whether we found nothing.
	 */
	private static function count_search( WP_Query $query, string $text, array $state, bool $zero ): void {
		if ( ! $query->is_main_query() || is_admin() || ! $query->is_search() || ! empty( $state['log_missing'] ) || ! SearchLog::enabled() ) {
			return;
		}
		if ( (int) $query->get( 'paged' ) > 1 || $query->is_feed() || current_user_can( Core\Rest::capability() ) ) {
			return;
		}
		$error = SearchLog::record( $text, $zero );
		if ( $error ) {
			self::record_count_failure( $error );
		}
	}

	/**
	 * The counts statement failed: the visitor keeps our results; the state and event log learn of it (SPEC F3).
	 *
	 * @param WP_Error $error The database's error.
	 */
	private static function record_count_failure( WP_Error $error ): void {
		$missing   = Tables::missing();
		$missing   = is_array( $missing ) ? $missing : array();
		$message   = $error->get_error_message();
		$essential = array_values( array_intersect( self::ESSENTIAL, $missing ) );
		$log_event = false;

		$saved = State::write(
			static function ( array $current ) use ( $missing, $essential, $message, &$log_event ) {
				if ( 'ready' !== $current['index'] ) {
					return null;
				}
				$change = array( 'last_error' => State::error( $message ) );
				$last   = (int) $current['search_logged_at'];
				if ( ! $last || time() - $last >= self::LOG_EVERY ) {
					$change['search_logged_at'] = time();
					$log_event                  = true;
				}
				if ( $essential ) {
					return $change + array(
						'index'      => 'stopped',
						'stopped_by' => 'table_missing',
					);
				}
				if ( in_array( 'log', $missing, true ) ) {
					$change['log_missing'] = true;
				}
				return $change;
			}
		);

		if ( $log_event && is_array( $saved ) ) {
			Events::failure( 'search', $message, array( 'fix' => 'Search counts are paused until the counts table is back.' ) );
		}
	}

	/**
	 * F3 steps 1 to 3: the site's search, the filter, and text we can answer.
	 *
	 * @param WP_Query $query The query.
	 * @param string   $text  Its "s".
	 */
	private static function wanted( WP_Query $query, string $text ): bool {
		$default = $query->is_main_query() && ! is_admin() && $query->is_search();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- our prefix is perfsearch_.
		if ( ! apply_filters( 'perfsearch_handle_query', $default, $query ) ) {
			return false;
		}
		if ( $query->get( 'exact' ) || $query->get( 'sentence' ) ) {
			return false;
		}
		return array() !== QueryParser::parse( $text )['words'];
	}

	/**
	 * The types to answer for, or null when the query asks for one the index doesn't hold.
	 *
	 * @param WP_Query             $query The query.
	 * @param array<string, mixed> $state The state.
	 * @return string[]|null
	 */
	private static function types_to_search( WP_Query $query, array $state ): ?array {
		$asked = array_values( array_filter( array_map( 'strval', (array) $query->get( 'post_type' ) ), static fn( string $t ): bool => '' !== $t ) );
		if ( ! $asked || in_array( 'any', $asked, true ) ) {
			return Searcher::covered_types( $state );
		}
		$stored = array_map( 'strval', (array) $state['types'] );
		foreach ( $asked as $type ) {
			if ( ! in_array( $type, Extractor::indexed_types(), true ) || ! in_array( $type, $stored, true ) ) {
				return null;
			}
		}
		return $asked;
	}

	/**
	 * Gives WordPress the ranked IDs and takes its LIKE search away for this query only.
	 *
	 * @param WP_Query      $query The query.
	 * @param int[]         $ids   Ranked post IDs.
	 * @param string[]|null $types Types searched; null leaves the query's own.
	 */
	private static function apply( WP_Query $query, array $ids, ?array $types ): void {
		$existing = array_map( 'intval', (array) $query->get( 'post__in' ) );
		if ( $existing ) {
			$ids = array_values( array_intersect( $ids, $existing ) );
		}
		$excluded = array_map( 'intval', (array) $query->get( 'post__not_in' ) );
		if ( $excluded ) {
			$ids = array_values( array_diff( $ids, $excluded ) );
			$query->set( 'post__not_in', array() );
		}
		$query->set( 'post__in', $ids ? $ids : array( 0 ) );

		$orderby = $query->get( 'orderby' );
		if ( empty( $orderby ) || 'relevance' === $orderby ) {
			$query->set( 'orderby', 'post__in' );
		}
		if ( null === $query->get( 'has_password' ) || '' === $query->get( 'has_password' ) ) {
			$query->set( 'has_password', false );
		}
		if ( empty( $query->get( 'post_status' ) ) ) {
			$statuses = Ancestors::public_statuses();
			$query->set( 'post_status', 1 === count( $statuses ) ? $statuses[0] : $statuses );
		}
		// "any" drops exclude_from_search types, such as bbPress's topics and replies, which are indexed.
		$asked = array_filter( array_map( 'strval', (array) $query->get( 'post_type' ) ) );
		if ( null !== $types && ( ! $asked || in_array( 'any', $asked, true ) ) ) {
			$query->set( 'post_type', $types );
		}
		$query->set( 'ignore_sticky_posts', true );

		add_filter(
			'posts_search',
			static function ( $search, $q ) use ( $query ) {
				return $q === $query ? '' : $search;
			},
			10,
			2
		);
	}

	/**
	 * The failure path: WordPress answers this visitor, and the state and event log learn of it (SPEC F3, F6).
	 *
	 * @param WP_Error             $error The search error.
	 * @param array<string, mixed> $state The state that was read.
	 */
	private static function record_failure( WP_Error $error, array $state ): void {
		unset( $state );
		$missing   = Tables::missing();
		$missing   = is_array( $missing ) ? array_values( array_intersect( self::ESSENTIAL, $missing ) ) : array();
		$message   = $error->get_error_message();
		$log_event = false;

		$saved = State::write(
			static function ( array $current ) use ( $missing, $message, &$log_event ) {
				if ( 'ready' !== $current['index'] ) {
					return null;
				}
				$change = array( 'last_error' => State::error( $message ) );
				$last   = (int) $current['search_logged_at'];
				if ( ! $last || time() - $last >= self::LOG_EVERY ) {
					$change['search_logged_at'] = time();
					$log_event                  = true;
				}
				if ( $missing ) {
					return $change + array(
						'index'      => 'stopped',
						'stopped_by' => 'table_missing',
					);
				}
				$count                     = (int) $current['search_failures'] + 1;
				$change['search_failures'] = $count;
				if ( $count >= self::MAX_FAILURES ) {
					$change['index']      = 'stopped';
					$change['stopped_by'] = 'search_failed';
				}
				return $change;
			}
		);

		if ( $log_event && is_array( $saved ) ) {
			$context = array( 'fix' => 'Build the index again to restore it.' );
			if ( $missing ) {
				$context['object'] = $missing[0];
			}
			Events::failure( 'search', $message, $context );
		}
	}

	/**
	 * A search worked after failures: the count starts again (only while ready).
	 */
	private static function clear_failures(): void {
		State::write(
			static function ( array $current ) {
				if ( 'ready' !== $current['index'] || (int) $current['search_failures'] < 1 ) {
					return null;
				}
				return array( 'search_failures' => 0 );
			}
		);
	}
}
