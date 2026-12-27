<?php
/**
 * Sends the site's own search page to an address when the typed words match a redirect (SPEC §8 F15).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use WP_Query;

/**
 * Hooked on template_redirect at priority 1. QueryHook asks target() first so a redirected search is neither answered nor counted.
 */
final class Redirector {

	/** Longest key, as saved. */
	const MAX_KEY = 100;

	/**
	 * Answers already given in this request, key => address or null.
	 *
	 * @var array<string, string|null>
	 */
	private static $known = array();

	/**
	 * The template_redirect callback.
	 */
	public static function maybe_redirect(): void {
		global $wp_query;
		if ( ! $wp_query instanceof WP_Query ) {
			return;
		}
		$url = self::target( $wp_query );
		// If another plugin's wp_redirect filter makes this return false, the search goes on: the visitor gets the empty page of post__in => [0]. That is their filter's choice, and target() cannot know of it in advance.
		if ( null === $url || ! wp_safe_redirect( $url, 302 ) ) {
			return;
		}
		exit;
	}

	/**
	 * The address this query goes to, or null: not the site's own search page, page 2, or no matching redirect.
	 *
	 * @param WP_Query $query The query.
	 */
	public static function target( WP_Query $query ): ?string {
		if ( ! $query->is_main_query() || is_admin() || ! $query->is_search() || $query->is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return null;
		}
		if ( (int) $query->get( 'paged' ) > 1 ) {
			return null;
		}
		$text = $query->get( 's' );
		if ( ! is_string( $text ) ) {
			return null;
		}
		$key = implode( ' ', Tokenizer::words( wp_unslash( $text ) ) );
		if ( '' === $key || strlen( $key ) > self::MAX_KEY ) {
			return null;
		}
		if ( ! array_key_exists( $key, self::$known ) ) {
			self::$known[ $key ] = self::address( Rules::redirect_for( $key ) );
		}
		return self::$known[ $key ];
	}

	/**
	 * Forgets the answers given so far (tests, and a request that changes the rules).
	 */
	public static function reset(): void {
		self::$known = array();
	}

	/**
	 * A stored path becomes an address on this site. An address that no longer validates is no redirect:
	 * wp_safe_redirect() would send it to the admin screen instead.
	 *
	 * @param string|null $stored The stored value.
	 */
	private static function address( ?string $stored ): ?string {
		if ( null === $stored || '' === $stored ) {
			return null;
		}
		$url = '/' === $stored[0] ? home_url( $stored ) : $stored;
		return '' === wp_validate_redirect( $url, '' ) ? null : $url;
	}
}
