<?php
/**
 * The event log (CORE C6): what happened and what failed, kept 30 days, at most 1,000 entries.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Core;

/**
 * Static methods only. Never throws, never prints: a failed write is dropped, as there is nowhere further to log.
 */
final class Events {

	const OPTION = 'perfsearch_events';

	/** Seconds an entry is kept. */
	const KEEP_SECONDS = 30 * DAY_IN_SECONDS;

	/** Most entries kept. */
	const CAP = 1000;

	/**
	 * Records a normal event, such as a finished build.
	 *
	 * @param string               $type Short name of the event.
	 * @param array<string, mixed> $data Details; never a visitor's text.
	 */
	public static function record( string $type, array $data = array() ): void {
		self::add( 'event', $type, '', $data );
	}

	/**
	 * Records a failure. The message is redacted here so no caller can store a visitor's words (SPEC §13).
	 *
	 * @param string               $source  Where it failed, e.g. "search" or "batch".
	 * @param string               $message The error text.
	 * @param array<string, mixed> $context Optional "object" and "fix" strings.
	 * @return string The redacted message as stored, so a caller need not read the log back.
	 */
	public static function failure( string $source, string $message, array $context = array() ): string {
		$data = array();
		foreach ( array( 'object', 'fix' ) as $key ) {
			if ( isset( $context[ $key ] ) && is_string( $context[ $key ] ) ) {
				$data[ $key ] = $context[ $key ];
			}
		}
		$redacted = self::redact( $message );
		self::add( 'failure', $source, $redacted, $data );
		return $redacted;
	}

	/**
	 * Newest first, by entry time then insertion order.
	 *
	 * @param int         $limit Most entries to return.
	 * @param string|null $kind  "event" or "failure" to filter, or null for both.
	 * @return array<int, array<string, mixed>>
	 */
	public static function recent( int $limit = 20, ?string $kind = null ): array {
		$entries = array_reverse( self::sorted( self::read() ) );
		if ( null !== $kind ) {
			$entries = array_values(
				array_filter(
					$entries,
					static fn( $entry ) => $entry['kind'] === $kind
				)
			);
		}
		return array_slice( $entries, 0, max( 0, $limit ) );
	}

	/**
	 * How many failures of one source were recorded since a time.
	 *
	 * @param string $source Failure source.
	 * @param int    $since  UTC timestamp.
	 */
	public static function count_since( string $source, int $since ): int {
		$count = 0;
		foreach ( self::read() as $entry ) {
			if ( 'failure' === $entry['kind'] && $entry['type'] === $source && $entry['time'] >= $since ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Empties the log.
	 */
	public static function clear(): void {
		self::save( array() );
	}

	/**
	 * Removes the log (uninstall, unless the site keeps its data).
	 */
	public static function uninstall(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Same rule as State::redact(): text between quotes may be content. Cut to 300 characters.
	 *
	 * @param string $text Raw text.
	 */
	private static function redact( string $text ): string {
		$text = (string) preg_replace( array( "/'[^']*'/s", '/"[^"]*"/s', '/`[^`]*`/s' ), "'…'", $text );
		return mb_substr( $text, 0, 300 );
	}

	/**
	 * Appends one entry, then applies retention and the cap.
	 *
	 * @param string               $kind    "event" or "failure".
	 * @param string               $type    Type or source.
	 * @param string               $message Already redacted.
	 * @param array<string, mixed> $data    Details.
	 */
	private static function add( string $kind, string $type, string $message, array $data ): void {
		$entries   = self::read();
		$entries[] = array(
			'time'    => time(),
			'kind'    => $kind,
			'type'    => $type,
			'message' => $message,
			'data'    => $data,
		);
		$cutoff    = time() - self::KEEP_SECONDS;
		$entries   = array_values(
			array_filter(
				$entries,
				static fn( $entry ) => $entry['time'] >= $cutoff
			)
		);
		$entries   = self::sorted( $entries );
		self::save( array_slice( $entries, -self::CAP ) );
	}

	/**
	 * Oldest first; equal times keep insertion order.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries in insertion order.
	 * @return array<int, array<string, mixed>>
	 */
	private static function sorted( array $entries ): array {
		$indexed = array();
		foreach ( array_values( $entries ) as $i => $entry ) {
			$indexed[] = array( $i, $entry );
		}
		usort(
			$indexed,
			static fn( $a, $b ) => array( $a[1]['time'], $a[0] ) <=> array( $b[1]['time'], $b[0] )
		);
		return array_column( $indexed, 1 );
	}

	/**
	 * Reads the stored entries, dropping anything malformed.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function read(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		return array_values(
			array_filter(
				$stored,
				static fn( $e ) => is_array( $e ) && isset( $e['time'], $e['kind'], $e['type'] ) && is_int( $e['time'] )
			)
		);
	}

	/**
	 * Writes the entries, never autoloaded.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries to store.
	 */
	private static function save( array $entries ): void {
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, $entries, '', false );
			return;
		}
		update_option( self::OPTION, $entries, false );
	}
}
