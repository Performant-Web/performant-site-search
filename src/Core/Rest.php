<?php
/**
 * CORE C4: REST routes that always check the capability, and errors in one shape.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Core;

use WP_Error;

/**
 * Static methods only. Cookie requests also need the REST nonce, which WordPress checks before permit() runs.
 */
final class Rest {

	const NAMESPACE = 'performant-search/v1';

	/**
	 * The capability every route needs.
	 */
	public static function capability(): string {
		return (string) apply_filters( 'perfsearch_capability', 'manage_options' );
	}

	/**
	 * Registers a route. The permission callback is always permit(), so no route exists without the check.
	 *
	 * @param non-falsy-string     $path Route path, starting with a slash.
	 * @param array<string, mixed> $args register_rest_route() arguments for one endpoint.
	 */
	public static function route( string $path, array $args ): void {
		$args['permission_callback'] = array( self::class, 'permit' );
		register_rest_route( self::NAMESPACE, $path, $args );
	}

	/**
	 * True for a user with the capability; 401 when logged out, 403 otherwise.
	 *
	 * @return true|WP_Error
	 */
	public static function permit() {
		if ( current_user_can( self::capability() ) ) {
			return true;
		}
		$status = is_user_logged_in() ? 403 : 401;
		return self::error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'performant-site-search' ), $status );
	}

	/**
	 * An error in the C4 shape: code, message and data.status.
	 *
	 * @param string $code    Machine-readable code.
	 * @param string $message Plain text for a person.
	 * @param int    $status  HTTP status.
	 */
	public static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
