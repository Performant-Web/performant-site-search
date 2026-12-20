<?php
/**
 * The plugin's job lock: one job of ours runs at a time (SPEC §8 F1).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Jobs;

// The option row is read and swapped with $wpdb so that no object cache can hide a rival's write.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

/**
 * Static methods only. Every change is a compare-and-swap on the exact stored value, so a lock that
 * someone else has already changed is never written over.
 */
final class Lock {

	const OPTION = 'perfsearch_lock';

	/** Seconds after the last heartbeat when a lock counts as expired (15 times the longest batch). */
	const EXPIRES = 300;

	/**
	 * Takes the lock for $holder if it is free or expired.
	 *
	 * @param string $holder Name of the job taking it (for the status line and the logs).
	 * @return string|null The token to heartbeat and free with; null when another live holder has it.
	 */
	public static function take( string $holder ): ?string {
		$raw = self::read_raw();
		if ( false === $raw ) {
			return null;
		}
		$token = wp_generate_uuid4();
		$lock  = array(
			'holder'    => $holder,
			'token'     => $token,
			'heartbeat' => time(),
		);
		if ( null === $raw ) {
			$won = self::add( $lock );
		} else {
			$won = self::is_expired( $raw ) && 1 === self::update( $raw, $lock );
		}
		return $won ? $token : null;
	}

	/**
	 * Writes a new heartbeat, but only while the lock still holds $token.
	 *
	 * @param string $token The token from take().
	 * @return bool False when the token is gone: the holder must end at once, without writing anything else.
	 */
	public static function heartbeat( string $token ): bool {
		if ( '' === $token ) {
			return false;
		}
		$raw = self::read_raw();
		if ( ! is_string( $raw ) || self::decode( $raw )['token'] !== $token ) {
			return false;
		}
		$lock = array_merge( self::decode( $raw ), array( 'heartbeat' => time() ) );
		// An UPDATE that changes nothing reports no rows, so the row is checked again instead.
		return false !== self::update( $raw, $lock ) && self::holds( $token );
	}

	/**
	 * Deletes the lock, but only if it still holds $token.
	 *
	 * @param string $token The token from take().
	 */
	public static function free( string $token ): void {
		if ( '' === $token ) {
			return;
		}
		$raw = self::read_raw();
		if ( is_string( $raw ) && self::decode( $raw )['token'] === $token ) {
			self::delete_row( $raw );
		}
	}

	/**
	 * The stored lock, read straight from the database; null when no lock is held.
	 *
	 * @return array{holder: string, token: string, heartbeat: int}|null
	 */
	public static function current(): ?array {
		$raw = self::read_raw();
		return is_string( $raw ) ? self::decode( $raw ) : null;
	}

	/**
	 * Deletes the lock whatever its token. Used when the plugin is deactivated (SPEC §14).
	 */
	public static function clear(): void {
		self::delete_row( null );
	}

	/**
	 * The stored string, null when there is no row, false when the query failed.
	 *
	 * @return string|null|false
	 */
	private static function read_raw() {
		global $wpdb;
		return self::quietly(
			static function () use ( $wpdb ) {
				$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
				return '' !== $wpdb->last_error ? false : $raw;
			}
		);
	}

	/**
	 * Inserts a lock where no row exists. A plain INSERT fails on the unique option_name key, so two takers
	 * can't both win. add_option() is not used: it runs INSERT ... ON DUPLICATE KEY UPDATE, so it upserts and
	 * could overwrite a rival's lock.
	 *
	 * @param array<string, mixed> $lock The lock to store.
	 * @return bool
	 */
	private static function add( array $lock ): bool {
		global $wpdb;
		return 1 === self::quietly(
			static fn() => $wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => self::OPTION,
					'option_value' => maybe_serialize( $lock ),
					'autoload'     => 'no',
				),
				array( '%s', '%s', '%s' )
			)
		);
	}

	/**
	 * Replaces the stored value only if it is still exactly $raw.
	 *
	 * @param string               $raw  The value the caller read.
	 * @param array<string, mixed> $lock The lock to store.
	 * @return int|false Rows changed; false on a database error.
	 */
	private static function update( string $raw, array $lock ) {
		global $wpdb;
		return self::quietly(
			static function () use ( $wpdb, $raw, $lock ) {
				$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s", maybe_serialize( $lock ), self::OPTION, $raw ) );
				return is_int( $rows ) ? $rows : false;
			}
		);
	}

	/**
	 * Deletes the row, or only while it still holds the value $raw when one is given.
	 *
	 * @param string|null $raw The value the row must still hold, or null for any value.
	 */
	private static function delete_row( ?string $raw ): void {
		global $wpdb;
		self::quietly(
			static function () use ( $wpdb, $raw ) {
				if ( null === $raw ) {
					return $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
				}
				return $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = %s", self::OPTION, $raw ) );
			}
		);
	}

	/**
	 * Whether the lock stored as $raw still holds $token.
	 *
	 * @param string $token The token to look for.
	 */
	private static function holds( string $token ): bool {
		$raw = self::read_raw();
		return is_string( $raw ) && self::decode( $raw )['token'] === $token;
	}

	/**
	 * Whether the stored lock's heartbeat is older than EXPIRES. A value that cannot be read counts as expired.
	 *
	 * @param string $raw The stored string.
	 */
	private static function is_expired( string $raw ): bool {
		return time() - self::decode( $raw )['heartbeat'] > self::EXPIRES;
	}

	/**
	 * Unserializes the stored value, with defaults for anything missing or unreadable (heartbeat 0: expired).
	 *
	 * @param string $raw The stored string.
	 * @return array{holder: string, token: string, heartbeat: int}
	 */
	private static function decode( string $raw ): array {
		$value = maybe_unserialize( $raw );
		$value = is_array( $value ) ? $value : array();
		return array(
			'holder'    => (string) ( $value['holder'] ?? '' ),
			'token'     => (string) ( $value['token'] ?? '' ),
			'heartbeat' => (int) ( $value['heartbeat'] ?? 0 ),
		);
	}

	/**
	 * Runs one query with database errors suppressed, then drops the cached option so the next read sees the row.
	 *
	 * @param callable $query The query to run.
	 * @return mixed What $query returned.
	 */
	private static function quietly( callable $query ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$result   = $query();
		$wpdb->suppress_errors( $previous );
		self::forget_cache();
		return $result;
	}

	/**
	 * Drops the cached row and the "not found" marker for it.
	 */
	private static function forget_cache(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
