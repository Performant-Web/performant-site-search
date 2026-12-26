<?php
/**
 * The index state in the perfsearch_state option: guarded reads and compare-and-swap writes (SPEC §8, §9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

// One option row read and swapped directly so that no cache or concurrent writer can hand us a stale array.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

use WP_Error;

/**
 * Static methods only. Never saves an array it read earlier: write() re-reads, compares and swaps.
 */
final class State {

	const OPTION = 'perfsearch_state';

	/** Attempts write() makes before it reports a conflict. */
	const ATTEMPTS = 3;

	/**
	 * Every key with its starting value. A missing option reads as stopped, so nothing answers from the index.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'index'              => 'stopped',
			'stopped_by'         => '',
			'docs'               => 0,
			'total_len'          => 0,
			'terms'              => 0,
			'build_total'        => 0,
			'build_done'         => 0,
			'failed_batches'     => 0,
			'search_failures'    => 0,
			'terms_full'         => false,
			'log_missing'        => false,
			'rules_missing'      => false,
			'types'              => array(),
			'skip_terms'         => array(),
			'tokenizer'          => 0,
			'build_id'           => null,
			'build_cursor'       => null,
			'walk_ended_at'      => null,
			'build_requested_at' => null,
			'built_at'           => null,
			'last_indexed_at'    => null,
			'search_logged_at'   => null,
			'last_error'         => null,
		);
	}

	/**
	 * Reads the state straight from the options table (one query, never the object cache).
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$raw = self::read_raw();
		return is_string( $raw ) ? self::decode( $raw ) : self::from_missing_or_error( $raw );
	}

	/**
	 * Changes the state without ever saving an array read earlier.
	 *
	 * @param callable $change Receives a fresh read; returns the keys to change, or null to write nothing.
	 * @return array<string, mixed>|false|WP_Error The array as saved; false when $change returned null; a conflict error.
	 */
	public static function write( callable $change ) {
		for ( $attempt = 0; $attempt < self::ATTEMPTS; $attempt++ ) {
			$raw     = self::read_raw();
			$current = is_string( $raw ) ? self::decode( $raw ) : self::from_missing_or_error( $raw );
			$changes = $change( $current );
			if ( null === $changes ) {
				return false;
			}
			$merged = array_merge( $current, $changes );
			// Nothing to change: MySQL reports changed rows, so an UPDATE of the same value would look like a lost race.
			if ( is_string( $raw ) && maybe_serialize( $merged ) === $raw ) {
				return $merged;
			}
			if ( self::swap( $raw, $merged ) ) {
				wp_cache_delete( self::OPTION, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				return $merged;
			}
		}
		return new WP_Error( 'perfsearch_state_conflict', 'The index state changed too often while saving it.' );
	}

	/**
	 * SPEC F1 "Asking for a build": the one write every caller shares.
	 *
	 * @return string|WP_Error The new build id.
	 */
	public static function request_build() {
		$id     = wp_generate_uuid4();
		$result = self::write(
			static function () use ( $id ) {
				return array(
					'index'              => 'building',
					'build_id'           => $id,
					'build_requested_at' => time(),
					'stopped_by'         => '',
					'last_error'         => null,
					'failed_batches'     => 0,
					'search_failures'    => 0,
					'build_cursor'       => null,
					'build_done'         => 0,
					'walk_ended_at'      => null,
				);
			}
		);
		return is_wp_error( $result ) ? $result : $id;
	}

	/**
	 * SPEC §13: text between quotes may be content, so it never reaches last_error. Cut to 300 characters.
	 *
	 * @param string $error Raw error text.
	 * @return string
	 */
	public static function redact( string $error ): string {
		$error = (string) preg_replace( array( "/'[^']*'/s", '/"[^"]*"/s', '/`[^`]*`/s' ), "'…'", $error );
		return mb_substr( $error, 0, 300 );
	}

	/**
	 * The last_error value for a caller to store.
	 *
	 * @param string $text Raw error text.
	 * @return array<string, mixed>
	 */
	public static function error( string $text ): array {
		return array(
			'text' => self::redact( $text ),
			'time' => time(),
		);
	}

	/**
	 * The stored string, null when there is no row, false when the query failed.
	 *
	 * @return string|null|false
	 */
	private static function read_raw() {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$raw      = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		$failed   = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		return $failed ? false : $raw;
	}

	/**
	 * Unserializes the stored value over the defaults.
	 *
	 * @param string $raw The stored string.
	 * @return array<string, mixed>
	 */
	private static function decode( string $raw ): array {
		$value = maybe_unserialize( $raw );
		return array_merge( self::defaults(), is_array( $value ) ? $value : array() );
	}

	/**
	 * A missing row or a failed read: stopped, never ready.
	 *
	 * @param string|null|false $raw What read_raw() returned.
	 * @return array<string, mixed>
	 */
	private static function from_missing_or_error( $raw ): array {
		unset( $raw );
		return self::defaults();
	}

	/**
	 * Stores $next only if the row still holds exactly $raw (null: still absent).
	 *
	 * @param string|null|false    $raw  What the read saw.
	 * @param array<string, mixed> $next The array to save.
	 * @return bool
	 */
	private static function swap( $raw, array $next ): bool {
		global $wpdb;
		if ( false === $raw ) {
			return false;
		}
		$previous = $wpdb->suppress_errors( true );
		if ( null === $raw ) {
			// A plain INSERT: add_option() would overwrite a rival's row (INSERT … ON DUPLICATE KEY UPDATE).
			$done = $wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => self::OPTION,
					'option_value' => maybe_serialize( $next ),
					'autoload'     => 'off',
				)
			);
		} else {
			$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s", maybe_serialize( $next ), self::OPTION, $raw ) );
			$done = is_int( $rows ) && $rows > 0;
		}
		$wpdb->suppress_errors( $previous );
		return (bool) $done;
	}
}
