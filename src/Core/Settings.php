<?php
/**
 * CORE C2: the stored settings, read with defaults and written through one path.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Core;

/**
 * Static methods only. One autoloaded array (the deliberate exception of SPEC §9) and one value kept off autoload.
 */
final class Settings {

	const OPTION      = 'perfsearch_settings';
	const KEEP_OPTION = 'perfsearch_keep_data';

	/**
	 * The defaults; post_types null means every eligible type.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'post_types'          => null,
			'log'                 => false,
			'log_offer_dismissed' => false,
			'weights'             => array(
				'title'    => 5,
				'excerpt'  => 2,
				'terms'    => 2,
				'content'  => 1,
				'comments' => 1,
			),
			'comments'            => false,
			'phrases'             => true,
			'render'              => array(),
			'skip_meta'           => array(),
			'type_weights'        => array(),
			'recency'             => 'off',
			'synonyms'            => false,
			'redirects'           => false,
		);
	}

	/**
	 * The settings over the defaults. Reads the autoloaded option, so it runs no query.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$stored   = get_option( self::OPTION, array() );
		$defaults = self::defaults();
		return is_array( $stored ) ? array_merge( $defaults, array_intersect_key( $stored, $defaults ) ) : $defaults;
	}

	/**
	 * Changes the given keys; unknown keys are dropped.
	 *
	 * @param array<string, mixed> $changes New values.
	 * @return bool True when the stored value is now the merged one.
	 */
	public static function update( array $changes ): bool {
		$new = array_merge( self::get(), array_intersect_key( $changes, self::defaults() ) );
		if ( self::get() === $new && false !== get_option( self::OPTION, false ) ) {
			return true;
		}
		// Only what differs from the default is stored, so the autoloaded value stays small (SPEC §10).
		$defaults = self::defaults();
		$stored   = array_filter(
			$new,
			static function ( $value, $key ) use ( $defaults ) {
				return $value !== $defaults[ $key ];
			},
			ARRAY_FILTER_USE_BOTH
		);
		return update_option( self::OPTION, $stored, true );
	}

	/**
	 * Removes keys from the stored option, so their defaults apply and the autoloaded value stays small.
	 *
	 * @param string[] $keys Setting names.
	 */
	public static function remove( array $keys ): bool {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return true;
		}
		$new = array_diff_key( $stored, array_flip( $keys ) );
		return $new === $stored ? true : update_option( self::OPTION, $new, true );
	}

	/**
	 * Whether settings and counts are kept when the plugin is deleted.
	 */
	public static function keep_data(): bool {
		return (bool) get_option( self::KEEP_OPTION, false );
	}

	/**
	 * Sets whether data is kept on delete (option not autoloaded).
	 *
	 * @param bool $keep Keep it.
	 */
	public static function set_keep_data( bool $keep ): bool {
		if ( self::keep_data() === $keep && false !== get_option( self::KEEP_OPTION, false ) ) {
			return true;
		}
		return update_option( self::KEEP_OPTION, $keep, false );
	}
}
