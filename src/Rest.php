<?php
/**
 * The REST routes the settings screen calls (SPEC §9 REST, F1, F6).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use Performant\SiteSearch\Core\Rest as Routes;
use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Jobs\BuildJob;
use Performant\SiteSearch\Jobs\IndexJob;
use Performant\SiteSearch\Jobs\Lock;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Static methods only. Every route goes through Core\Rest::route(), so none is public (SPEC §13).
 */
final class Rest {

	/** Characters of the test query kept before tokenizing. */
	const MAX_QUERY = 1000;

	/** Result rows the test returns. */
	const TEST_ROWS = 20;

	/**
	 * Adds the routes when the REST API starts.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public static function routes(): void {
		Routes::route(
			'/status',
			array(
				'methods'  => WP_REST_Server::READABLE,
				'callback' => array( self::class, 'status' ),
			)
		);
		Routes::route(
			'/build',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'build' ),
			)
		);
		Routes::route(
			'/update',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'update' ),
			)
		);
		Routes::route(
			'/jobs/cancel',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'cancel' ),
			)
		);
		Routes::route(
			'/settings',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'settings' ),
				'args'     => array(
					'post_types'          => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'log'                 => array( 'type' => 'boolean' ),
					'log_offer_dismissed' => array( 'type' => 'boolean' ),
					'keep_data'           => array( 'type' => 'boolean' ),
				),
			)
		);
		Routes::route(
			'/ranking',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'ranking' ),
			)
		);
		Routes::route(
			'/rules',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'rules' ),
			)
		);
		Routes::route(
			'/log/clear',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'clear_log' ),
			)
		);
		Routes::route(
			'/test',
			array(
				'methods'  => WP_REST_Server::READABLE,
				'callback' => array( self::class, 'test' ),
				'args'     => array(
					'q' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * GET /status: the state, counters, build progress, the running job and the status header.
	 */
	public static function status(): WP_REST_Response {
		$state = State::get();
		$lock  = Lock::current();
		$queue = Queue::stats();
		return new WP_REST_Response(
			array(
				'index'       => (string) $state['index'],
				'stopped_by'  => (string) $state['stopped_by'],
				'docs'        => (int) $state['docs'],
				'terms'       => (int) $state['terms'],
				'queue'       => is_wp_error( $queue ) ? null : array(
					'count'      => $queue['count'],
					'oldest_age' => null === $queue['oldest'] ? null : max( 0, time() - $queue['oldest'] ),
				),
				'build_done'  => (int) $state['build_done'],
				'build_total' => (int) $state['build_total'],
				'job'         => null !== $lock ? (string) $lock['holder'] : null,
				'header'      => Status::header(),
			),
			200
		);
	}

	/**
	 * POST /build: asks for a build unless one is running and not stalled (SPEC F1).
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function build() {
		$state = State::get();
		if ( 'building' === $state['index'] && ! BuildJob::is_stalled( $state, Lock::current() ) ) {
			return Routes::error( 'perfsearch_busy', __( 'A build is already running.', 'performant-site-search' ), 409 );
		}
		$id = BuildJob::request();
		if ( is_wp_error( $id ) ) {
			return Routes::error( 'perfsearch_state', State::redact( $id->get_error_message() ), 500 );
		}
		return self::status();
	}

	/**
	 * POST /update: schedules the update job; it also restarts one stopped by failed batches (SPEC F2).
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update() {
		if ( 'building' === State::get()['index'] ) {
			return Routes::error( 'perfsearch_busy', __( 'A build is running.', 'performant-site-search' ), 409 );
		}
		IndexJob::request();
		return self::status();
	}

	/**
	 * POST /jobs/cancel: stops a build; any other state is left as it is.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel() {
		$result = State::write(
			static function ( array $state ) {
				if ( 'building' !== $state['index'] ) {
					return null;
				}
				return array(
					'index'      => 'stopped',
					'stopped_by' => 'cancel',
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			return Routes::error( 'perfsearch_state', State::redact( $result->get_error_message() ), 500 );
		}
		return self::status();
	}

	/**
	 * POST /settings: saves the given settings (SPEC F6).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function settings( WP_REST_Request $request ) {
		$input = array();
		foreach ( array( 'post_types', 'log', 'log_offer_dismissed', 'keep_data' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}
		$result = self::save_settings( $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /ranking: saves the given ranking weights (SPEC F9).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function ranking( WP_REST_Request $request ) {
		$input = array();
		foreach ( array( 'weights', 'type_weights', 'recency', 'comments', 'phrases', 'render', 'skip_meta' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}
		$result = self::save_ranking( $input );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /rules: saves the synonym groups and redirects given; a kind not given stays (SPEC F14, F15).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rules( WP_REST_Request $request ) {
		$input = array();
		foreach ( array( 'synonyms', 'redirects' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}
		$result = Rules::save( $input );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
	}

	/**
	 * Saves ranking settings: what is given replaces what is stored. A change to comments, render or skip_meta
	 * starts (or restarts) a build; weights alone start nothing (SPEC F9, F10, F11, F17).
	 *
	 * @param array<string, mixed> $input Any of weights (merged over the stored ones), type_weights, recency, comments, render, skip_meta.
	 * @return array<string, mixed>|WP_Error The saved values and build_started.
	 */
	public static function save_ranking( array $input ) {
		$current = Weights::get();
		if ( isset( $input['weights'] ) && is_array( $input['weights'] ) ) {
			$input['weights'] = array_merge( $current['weights'], $input['weights'] );
		}
		$clean = Weights::validate( array_merge( $current, array_diff_key( $input, array_flip( array( 'comments', 'phrases', 'render', 'skip_meta' ) ) ) ) );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$names = Weights::validate_names( $input );
		if ( is_wp_error( $names ) ) {
			return $names;
		}
		$rebuild = Weights::names_changed( $names );
		Settings::update( $clean + $names );
		if ( isset( $names['phrases'] ) && ! $names['phrases'] ) {
			Pairs::clear();
		}
		$started = false;
		if ( $rebuild ) {
			$id = BuildJob::request();
			if ( is_wp_error( $id ) ) {
				return Routes::error( 'perfsearch_state', State::redact( $id->get_error_message() ), 500 );
			}
			$started = true;
		}
		$saved = Settings::get();
		return Weights::get() + array(
			'comments'      => (bool) $saved['comments'],
			'phrases'       => (bool) $saved['phrases'],
			'render'        => $saved['render'],
			'skip_meta'     => $saved['skip_meta'],
			'build_started' => $started,
		);
	}

	/**
	 * Puts the ranking weights back to their defaults by removing them from the stored settings.
	 */
	public static function reset_ranking(): void {
		Settings::remove( array( 'weights', 'type_weights', 'recency' ) );
	}

	/**
	 * The one save path: validates everything first, writes, and starts a build when the indexed types changed.
	 *
	 * @param array<string, mixed> $input Any of post_types, log, log_offer_dismissed, keep_data.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save_settings( array $input ) {
		$changes = array();
		if ( array_key_exists( 'post_types', $input ) ) {
			$types = Extractor::check_types( (array) $input['post_types'] );
			if ( is_wp_error( $types ) ) {
				$types->add_data( array_merge( (array) $types->get_error_data(), array( 'field' => 'post_types' ) ) );
				return $types;
			}
			$changes['post_types'] = $types;
		}
		foreach ( array( 'log', 'log_offer_dismissed' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$changes[ $key ] = (bool) $input[ $key ];
			}
		}
		$before = Extractor::indexed_types();
		Settings::update( $changes );
		if ( isset( $input['keep_data'] ) ) {
			Settings::set_keep_data( (bool) $input['keep_data'] );
		}
		$started = false;
		if ( Extractor::indexed_types() !== $before ) {
			$id = BuildJob::request();
			if ( is_wp_error( $id ) ) {
				return Routes::error( 'perfsearch_state', State::redact( $id->get_error_message() ), 500 );
			}
			$started = true;
		}
		$saved = Settings::get();
		return array(
			'settings'      => array(
				'post_types'          => $saved['post_types'],
				'log'                 => (bool) $saved['log'],
				'log_offer_dismissed' => (bool) $saved['log_offer_dismissed'],
			),
			'keep_data'     => Settings::keep_data(),
			'build_started' => $started,
		);
	}

	/**
	 * POST /log/clear: empties the search counts (SPEC F5).
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function clear_log() {
		$error = SearchLog::clear();
		if ( is_wp_error( $error ) ) {
			return Routes::error( 'perfsearch_db', State::redact( $error->get_error_message() ), 500 );
		}
		return new WP_REST_Response( array( 'cleared' => true ), 200 );
	}

	/**
	 * GET /test: runs a search the way the search page would, without counting it (SPEC F6 "Test a search").
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function test( WP_REST_Request $request ) {
		$text = mb_substr( (string) $request->get_param( 'q' ), 0, self::MAX_QUERY );
		if ( ! QueryParser::parse( $text )['words'] ) {
			return Routes::error( 'perfsearch_no_words', __( 'Type at least one word of two letters or more.', 'performant-site-search' ), 400 );
		}
		$state = State::get();
		if ( 'ready' !== $state['index'] ) {
			return Routes::error( 'perfsearch_not_ready', __( 'The index isn\'t ready, so there is nothing to test yet.', 'performant-site-search' ), 409 );
		}
		$result = Searcher::search( $text, Searcher::covered_types( $state ), $state );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: the database error. */
			$message = sprintf( __( 'The search failed: %s.', 'performant-site-search' ), State::redact( $result->get_error_message() ) );
			return Routes::error( 'perfsearch_search_failed', $message, 500 );
		}
		return new WP_REST_Response(
			array(
				'words'       => $result['words'],
				'dropped'     => $result['dropped'],
				'required'    => $result['required'],
				'excluded'    => $result['excluded'],
				'phrases_off' => ! Pairs::enabled(),
				'phrases'     => array_map(
					static function ( $words ) {
						return implode( ' ', $words );
					},
					$result['phrases']
				),
				'matches'     => $result['matches'],
				'mode'        => $result['mode'],
				'total'       => $result['total'],
				'rows'        => self::rows( $result['rows'] ),
			),
			200
		);
	}

	/**
	 * The first rows, with their title and type.
	 *
	 * @param array<int, array<string, mixed>> $rows Searcher rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( array $rows ): array {
		$out = array();
		foreach ( array_slice( $rows, 0, self::TEST_ROWS ) as $row ) {
			$id    = (int) $row['id'];
			$out[] = array(
				'id'      => $id,
				'title'   => wp_strip_all_tags( get_the_title( $id ) ),
				'type'    => (string) get_post_type( $id ),
				'score'   => round( (float) $row['score'], 3 ),
				'matched' => (int) $row['matched'],
				'whole'   => (int) $row['whole'],
			);
		}
		return $out;
	}
}
