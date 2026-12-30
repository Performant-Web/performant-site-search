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
	 * Tests-only override of bbpress_active().
	 *
	 * @var bool|null
	 */
	private static $bbpress = null;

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
	 * Whether bbPress is active: its main class is loaded (no file is read).
	 */
	public static function bbpress_active(): bool {
		return self::$bbpress ?? class_exists( 'bbPress', false );
	}

	/**
	 * Overrides the bbPress check; null restores it (tests).
	 *
	 * @param bool|null $active Forced answer, or null.
	 */
	public static function force_bbpress( ?bool $active ): void {
		self::$bbpress = $active;
		self::$types   = array();
	}

	/**
	 * Statuses that count as published for a post of a checked or parent type. Always contains publish; the
	 * filter may add statuses but never an unpublished, private or protected one (SPEC §8 F18, §6.4).
	 *
	 * @return string[]
	 */
	public static function public_statuses(): array {
		if ( isset( self::$types['statuses'] ) ) {
			return self::$types['statuses'];
		}
		$defaults = array( 'publish' );
		if ( self::bbpress_active() ) {
			$defaults[] = 'closed';
		}
		$filtered = apply_filters( 'perfsearch_public_statuses', $defaults );
		self::clean( 'statuses', is_array( $filtered ) ? $filtered : $defaults );
		$never    = array( 'draft', 'pending', 'future', 'private', 'trash', 'auto-draft', 'inherit' );
		$statuses = array( 'publish' );
		foreach ( self::$types['statuses'] as $status ) {
			$object = get_post_status_object( $status );
			if ( in_array( $status, $never, true ) || ( $object && ( $object->private || $object->protected ) ) ) {
				continue;
			}
			$statuses[] = $status;
		}
		self::$types['statuses'] = array_values( array_unique( $statuses ) );
		return self::$types['statuses'];
	}

	/**
	 * Whether a post of a checked or parent type has a public status.
	 *
	 * @param string $type   Post type.
	 * @param string $status Post status.
	 */
	public static function status_is_public( string $type, string $status ): bool {
		$special = in_array( $type, self::checked_types(), true ) || in_array( $type, self::parent_types(), true );
		return $special ? in_array( $status, self::public_statuses(), true ) : 'publish' === $status;
	}

	/**
	 * Forgets the cached lists and the bbPress override (tests).
	 */
	public static function reset(): void {
		self::$types   = array();
		self::$bbpress = null;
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
			if ( ! $parent instanceof WP_Post || ! in_array( $parent->post_status, self::public_statuses(), true ) || '' !== $parent->post_password ) {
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
