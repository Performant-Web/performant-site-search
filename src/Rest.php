<?php
/**
 * The REST routes the settings screen calls (SPEC §9 REST, F1, F6).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use Performant\SiteSearch\Core\Rest as Routes;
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
	 * GET /test: runs a search the way the search page would, without counting it (SPEC F6 "Test a search").
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function test( WP_REST_Request $request ) {
		$text = mb_substr( (string) $request->get_param( 'q' ), 0, self::MAX_QUERY );
		if ( ! Tokenizer::words( $text ) ) {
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
				'words'   => $result['words'],
				'dropped' => $result['dropped'],
				'matches' => $result['matches'],
				'mode'    => $result['mode'],
				'total'   => $result['total'],
				'rows'    => self::rows( $result['rows'] ),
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
				'id'    => $id,
				'title' => wp_strip_all_tags( get_the_title( $id ) ),
				'type'  => (string) get_post_type( $id ),
				'score' => round( (float) $row['score'], 3 ),
			);
		}
		return $out;
	}
}
