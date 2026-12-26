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
 */
final class Languages {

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
