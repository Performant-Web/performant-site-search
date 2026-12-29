<?php
/**
 * A post's language and a search's language, by filter (SPEC §8 F16).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use WP_Post;
use WP_Query;

/**
 * No setting and no screen: a developer or a bridge plugin answers the two filters.
 * Polylang's own functions answer them by default; a site's callback at a later priority still wins.
 */
final class Languages {

	/**
	 * Adds the Polylang defaults at priority 5, before a site's own callbacks (priority 10).
	 */
	public static function register(): void {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- our prefix is perfsearch_.
		add_filter( 'perfsearch_post_language', array( self::class, 'polylang_post_language' ), 5, 2 );
		add_filter( 'perfsearch_query_language', array( self::class, 'polylang_query_language' ), 5, 1 );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals
	}

	/**
	 * Polylang's slug for a post, when Polylang is active and the post has a language.
	 *
	 * @param string  $language The code so far.
	 * @param WP_Post $post     The post.
	 */
	public static function polylang_post_language( $language, WP_Post $post ): string {
		if ( ! function_exists( 'pll_get_post_language' ) ) {
			return $language;
		}
		$code = pll_get_post_language( $post->ID, 'slug' );
		return is_string( $code ) && '' !== $code ? $code : $language;
	}

	/**
	 * Polylang's slug for the current language, when Polylang is active and has one set.
	 *
	 * @param string $language The code so far.
	 */
	public static function polylang_query_language( $language ): string {
		if ( ! function_exists( 'pll_current_language' ) ) {
			return $language;
		}
		$code = pll_current_language( 'slug' );
		return is_string( $code ) && '' !== $code ? $code : $language;
	}

	/**
	 * A short code (lower case letters, digits, "-" and "_", up to 20), or an empty string.
	 *
	 * @param mixed $code Whatever a filter returned.
	 */
	public static function clean( $code ): string {
		return is_string( $code ) && 1 === preg_match( '/^[a-z0-9_-]{1,20}$/D', $code ) ? $code : '';
	}

	/**
	 * The language stored with a post when it is indexed.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function for_post( WP_Post $post ): string {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- our prefix is perfsearch_.
		return self::clean( apply_filters( 'perfsearch_post_language', '', $post ) );
	}

	/**
	 * The language of a handled search; empty means every post is eligible.
	 *
	 * @param WP_Query $query The query.
	 */
	public static function for_query( WP_Query $query ): string {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- our prefix is perfsearch_.
		return self::clean( apply_filters( 'perfsearch_query_language', '', $query ) );
	}
}
