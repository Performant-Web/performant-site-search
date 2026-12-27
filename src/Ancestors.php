<?php
/**
 * The parent-chain rule for topics and replies (SPEC §8 F18).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use WP_Post;

/**
 * A post of a checked type is visible only if each parent up its chain (at most 5) is published with no
 * password. A missing parent, or a longer chain, fails closed (SPEC §6.4). Reads nothing for other types.
 */
final class Ancestors {

	const MAX_LEVELS = 5;

	/**
	 * Cached filter results for this request.
	 *
	 * @var array<string, string[]>
	 */
	private static $types = array();

	/**
	 * Types whose posts need the chain check.
	 *
	 * @return string[]
	 */
	public static function checked_types(): array {
		return self::$types['checked'] ?? self::clean( 'checked', apply_filters( 'perfsearch_ancestor_types', array( 'topic', 'reply' ) ) );
	}

	/**
	 * Types whose status can hide the posts below them.
	 *
	 * @return string[]
	 */
	public static function parent_types(): array {
		return self::$types['parents'] ?? self::clean( 'parents', apply_filters( 'perfsearch_parent_types', array( 'forum', 'topic' ) ) );
	}

	/**
	 * Forgets the cached lists (tests).
	 */
	public static function reset(): void {
		self::$types = array();
	}

	/**
	 * Whether every parent of the post is public. True, with no reads, for an unchecked type.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function visible( WP_Post $post ): bool {
		if ( ! in_array( $post->post_type, self::checked_types(), true ) ) {
			return true;
		}
		$parent_id = (int) $post->post_parent;
		for ( $level = 0; $parent_id > 0; ++$level ) {
			if ( $level >= self::MAX_LEVELS ) {
				return false;
			}
			$parent = get_post( $parent_id );
			if ( ! $parent instanceof WP_Post || 'publish' !== $parent->post_status || '' !== $parent->post_password ) {
				return false;
			}
			$parent_id = (int) $parent->post_parent;
		}
		return true;
	}

	/**
	 * Loads the parent chains of a batch, one statement per level, none without a checked post.
	 *
	 * @param WP_Post[] $posts The batch.
	 */
	public static function prime( array $posts ): void {
		$checked = self::checked_types();
		$ids     = array();
		foreach ( $posts as $post ) {
			if ( $post->post_parent > 0 && in_array( $post->post_type, $checked, true ) ) {
				$ids[ (int) $post->post_parent ] = true;
			}
		}
		for ( $level = 0; $ids && $level < self::MAX_LEVELS; ++$level ) {
			$ids = array_keys( $ids );
			_prime_post_caches( $ids, false, false );
			$next = array();
			foreach ( $ids as $id ) {
				$parent = get_post( $id );
				if ( $parent && $parent->post_parent > 0 ) {
					$next[ (int) $parent->post_parent ] = true;
				}
			}
			$ids = $next;
		}
	}

	/**
	 * Cleans a filtered list into slugs and keeps it for the request.
	 *
	 * @param string $key   Cache key.
	 * @param mixed  $value What the filter returned.
	 * @return string[]
	 */
	private static function clean( string $key, $value ): array {
		$slugs = array();
		foreach ( is_array( $value ) ? $value : array() as $slug ) {
			$slug = is_string( $slug ) ? sanitize_key( $slug ) : '';
			if ( '' !== $slug ) {
				$slugs[] = $slug;
			}
		}
		self::$types[ $key ] = array_values( array_unique( $slugs ) );
		return self::$types[ $key ];
	}
}
