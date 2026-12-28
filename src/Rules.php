<?php
/**
 * The owner's synonym groups and search redirects: validation, storage and reads (SPEC §8 F14, F15).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

// The rules table is our own and read by exact key; the reads are one statement each (SPEC §10).
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

use Performant\SiteSearch\Core\Rest as Routes;
use Performant\SiteSearch\Core\Settings;
use WP_Error;

/**
 * Rows of the `rules` table: kind 1 a redirect, kind 2 a synonym word, kind 3 a group as the owner wrote it
 * (only the Rules tab reads kind 3). Saving never indexes and never starts a build.
 */
final class Rules {

	const REDIRECT = 1;
	const SYNONYM  = 2;
	const GROUP    = 3;

	const MAX_GROUPS    = 100;
	const MAX_WORDS     = 10;
	const MAX_SYN_ROWS  = 1000;
	const MAX_REDIRECTS = 50;
	const MAX_KEY       = 100;
	const MAX_VALUE     = 2048;

	/**
	 * Whether this request has already marked rules_missing, so a page that reads twice writes once.
	 *
	 * @var bool
	 */
	private static bool $read_failure_marked = false;

	/**
	 * Forgets that a read failed in this request (tests).
	 */
	public static function reset(): void {
		self::$read_failure_marked = false;
	}

	/**
	 * Validates and saves; a kind that is not given stays as it is. Nothing is written when anything is refused.
	 *
	 * @param array<string, mixed> $input Optional `synonyms` and `redirects`, each a list of lines.
	 * @return array<string, mixed>|WP_Error The saved lines.
	 */
	public static function save( array $input ) {
		$rows = array();
		if ( array_key_exists( 'synonyms', $input ) ) {
			$built = self::build_synonyms( self::lines( $input['synonyms'] ) );
			if ( is_wp_error( $built ) ) {
				return $built;
			}
			$rows[ self::SYNONYM ] = $built;
		}
		if ( array_key_exists( 'redirects', $input ) ) {
			$built = self::build_redirects( self::lines( $input['redirects'] ) );
			if ( is_wp_error( $built ) ) {
				return $built;
			}
			$rows[ self::REDIRECT ] = $built;
		}
		if ( $rows ) {
			$error = self::write( $rows );
			if ( is_wp_error( $error ) ) {
				return $error;
			}
			$flags = array();
			foreach ( $rows as $kind => $list ) {
				$flags[ self::SYNONYM === $kind ? 'synonyms' : 'redirects' ] = (bool) $list;
			}
			Settings::update( $flags );
		}
		return array(
			'synonyms'  => self::groups(),
			'redirects' => self::redirect_list(),
		);
	}

	/**
	 * The saved synonym groups, one line each, in order.
	 *
	 * @return string[]
	 */
	public static function groups(): array {
		return self::column( self::GROUP, 'rule_value' );
	}

	/**
	 * The saved redirects, key => address.
	 *
	 * @return array<string, string>
	 */
	public static function redirects(): array {
		global $wpdb;
		$found = $wpdb->get_results( $wpdb->prepare( 'SELECT rule_key, rule_value FROM ' . Tables::name( 'rules' ) . ' WHERE kind = %d ORDER BY rule_key', self::REDIRECT ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out   = array();
		foreach ( (array) $found as $row ) {
			$out[ (string) $row['rule_key'] ] = (string) $row['rule_value'];
		}
		return $out;
	}

	/**
	 * The Rules tab's two lists in one statement: the synonym groups in order, and the redirects, key => address.
	 * One read, so the tab stays within the screen's query budget (SPEC §10).
	 *
	 * @return array{groups: string[], redirects: array<string, string>}
	 */
	public static function listed(): array {
		global $wpdb;
		$found = $wpdb->get_results( $wpdb->prepare( 'SELECT kind, rule_key, rule_value FROM ' . Tables::name( 'rules' ) . ' WHERE kind IN ( %d, %d ) ORDER BY kind, rule_key', self::GROUP, self::REDIRECT ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out   = array(
			'groups'    => array(),
			'redirects' => array(),
		);
		foreach ( (array) $found as $row ) {
			if ( self::GROUP === (int) $row['kind'] ) {
				$out['groups'][] = (string) $row['rule_value'];
			} else {
				$out['redirects'][ (string) $row['rule_key'] ] = (string) $row['rule_value'];
			}
		}
		return $out;
	}

	/**
	 * For each given word, the other words of its groups. One statement; none when no synonym exists.
	 *
	 * @param string[] $words Tokenized query words.
	 * @return array<string, string[]>
	 */
	public static function synonyms_for( array $words ): array {
		$settings = Settings::get();
		if ( empty( $settings['synonyms'] ) || ! $words ) {
			return array();
		}
		global $wpdb;
		$holders  = implode( ', ', array_fill( 0, count( $words ), '%s' ) );
		$previous = $wpdb->suppress_errors( true );
		$found    = $wpdb->get_results( $wpdb->prepare( 'SELECT rule_key, rule_value FROM ' . Tables::name( 'rules' ) . ' WHERE kind = %d AND rule_key IN ( ' . $holders . ' )', array_merge( array( self::SYNONYM ), array_values( $words ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$failed   = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		if ( $failed ) {
			self::read_failed();
			return array();
		}
		$out = array();
		foreach ( (array) $found as $row ) {
			$out[ (string) $row['rule_key'] ] = explode( ' ', (string) $row['rule_value'] );
		}
		return $out;
	}

	/**
	 * The address a search with these words goes to, or null. One statement; none when no redirect exists.
	 *
	 * @param string $key The tokenized words joined by single spaces.
	 */
	public static function redirect_for( string $key ): ?string {
		$settings = Settings::get();
		if ( empty( $settings['redirects'] ) || '' === $key ) {
			return null;
		}
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$found    = $wpdb->get_var( $wpdb->prepare( 'SELECT rule_value FROM ' . Tables::name( 'rules' ) . ' WHERE kind = %d AND rule_key = %s', self::REDIRECT, $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$failed   = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		if ( $failed ) {
			self::read_failed();
			return null;
		}
		return null === $found ? null : (string) $found;
	}

	/**
	 * A failed read of the rules table: search goes on without them. The table's absence is shown in the
	 * header (SPEC §8 Schema 2, handled like the counts table); the search text is never logged.
	 */
	private static function read_failed(): void {
		if ( self::$read_failure_marked ) {
			return;
		}
		self::$read_failure_marked = true;
		$gone                      = Tables::missing();
		if ( ! is_array( $gone ) || ! in_array( 'rules', $gone, true ) ) {
			return;
		}
		State::write(
			static function ( array $current ) {
				return empty( $current['rules_missing'] ) ? array( 'rules_missing' => true ) : null;
			}
		);
	}

	/**
	 * One column of a kind's rows, in key order.
	 *
	 * @param int    $kind   Row kind.
	 * @param string $column Column name.
	 * @return string[]
	 */
	private static function column( int $kind, string $column ): array {
		global $wpdb;
		$sql = 'SELECT ' . ( 'rule_key' === $column ? 'rule_key' : 'rule_value' ) . ' FROM ' . Tables::name( 'rules' ) . ' WHERE kind = %d ORDER BY rule_key';
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $kind ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * The response shape for the redirects.
	 *
	 * @return array<int, array{words: string, address: string}>
	 */
	private static function redirect_list(): array {
		$out = array();
		foreach ( self::redirects() as $words => $address ) {
			$out[] = array(
				'words'   => $words,
				'address' => $address,
			);
		}
		return $out;
	}

	/**
	 * The posted lines as strings, keeping their 1-based positions; blank lines are dropped later.
	 *
	 * @param mixed $value Posted value.
	 * @return array<int, string> Position => line.
	 */
	private static function lines( $value ): array {
		$out = array();
		foreach ( array_values( (array) $value ) as $i => $line ) {
			$line = is_scalar( $line ) ? trim( (string) $line ) : '';
			if ( '' !== $line ) {
				$out[ $i + 1 ] = $line;
			}
		}
		return $out;
	}

	/**
	 * A 400 for a rule.
	 *
	 * @param string   $code    Error code.
	 * @param string   $message Message.
	 * @param string   $field   synonyms or redirects.
	 * @param int|null $line    1-based posted line, if one.
	 */
	private static function refuse( string $code, string $message, string $field, ?int $line = null ): WP_Error {
		$error = Routes::error( $code, $message, 400 );
		$data  = array(
			'status' => 400,
			'field'  => $field,
		);
		if ( null !== $line ) {
			$data['line'] = $line;
		}
		$error->add_data( $data );
		return $error;
	}

	/**
	 * Rows (kind 2 and 3) for the posted synonym lines.
	 *
	 * @param array<int, string> $lines Position => line.
	 * @return array<int, array{0:int,1:string,2:string}>|WP_Error
	 */
	private static function build_synonyms( array $lines ) {
		$group_msg = __( 'A group is 2 to 10 words, and at most 100 groups.', 'performant-site-search' );
		if ( count( $lines ) > self::MAX_GROUPS ) {
			return self::refuse( 'perfsearch_bad_synonym', $group_msg, 'synonyms' );
		}
		$others = array();
		$rows   = array();
		$number = 0;
		foreach ( $lines as $position => $line ) {
			$words = array();
			foreach ( explode( ',', $line ) as $entry ) {
				$tokens = Tokenizer::words( $entry );
				if ( 1 !== count( $tokens ) ) {
					return self::refuse( 'perfsearch_bad_synonym', __( 'A synonym is one word.', 'performant-site-search' ), 'synonyms', $position );
				}
				$words[ $tokens[0] ] = true;
			}
			$words = array_keys( $words );
			if ( count( $words ) < 2 || count( $words ) > self::MAX_WORDS ) {
				return self::refuse( 'perfsearch_bad_synonym', $group_msg, 'synonyms', $position );
			}
			foreach ( $words as $word ) {
				$others[ (string) $word ] = array_merge( $others[ (string) $word ] ?? array(), array_diff( $words, array( $word ) ) );
			}
			$rows[] = array( self::GROUP, sprintf( '%03d', ++$number ), implode( ', ', $words ) );
		}
		if ( count( $others ) > self::MAX_SYN_ROWS ) {
			return self::refuse( 'perfsearch_bad_synonym', $group_msg, 'synonyms' );
		}
		foreach ( $others as $word => $list ) {
			$list = array_values( array_unique( array_map( 'strval', $list ) ) );
			sort( $list, SORT_STRING );
			$value = implode( ' ', $list );
			if ( strlen( $value ) > self::MAX_VALUE ) {
				return self::refuse( 'perfsearch_bad_synonym', $group_msg, 'synonyms' );
			}
			$rows[] = array( self::SYNONYM, (string) $word, $value );
		}
		return $rows;
	}

	/**
	 * Rows (kind 1) for the posted redirect lines.
	 *
	 * @param array<int, string> $lines Position => line.
	 * @return array<int, array{0:int,1:string,2:string}>|WP_Error
	 */
	private static function build_redirects( array $lines ) {
		$message = __( 'Use a page on this site.', 'performant-site-search' );
		if ( count( $lines ) > self::MAX_REDIRECTS ) {
			return self::refuse( 'perfsearch_bad_redirect', $message, 'redirects' );
		}
		$rows = array();
		$seen = array();
		foreach ( $lines as $position => $line ) {
			$parts = preg_split( '/→|->/u', $line, 2 );
			$parts = false === $parts ? array( $line ) : $parts;
			$key   = implode( ' ', Tokenizer::words( (string) $parts[0] ) );
			$to    = isset( $parts[1] ) ? self::address( $parts[1] ) : null;
			if ( '' === $key || strlen( $key ) > self::MAX_KEY || null === $to || isset( $seen[ $key ] ) ) {
				return self::refuse( 'perfsearch_bad_redirect', $message, 'redirects', $position );
			}
			$seen[ $key ] = true;
			$rows[]       = array( self::REDIRECT, $key, $to );
		}
		return $rows;
	}

	/**
	 * The address when it is a path or a page of this site that is not a search; otherwise null.
	 *
	 * @param string $raw The text right of the arrow.
	 */
	private static function address( string $raw ): ?string {
		$address = esc_url_raw( trim( $raw ) );
		if ( '' === $address || strlen( $address ) > self::MAX_VALUE ) {
			return null;
		}
		$parts = wp_parse_url( $address );
		if ( ! is_array( $parts ) ) {
			return null;
		}
		if ( isset( $parts['scheme'] ) || isset( $parts['host'] ) ) {
			$home = wp_parse_url( home_url(), PHP_URL_HOST );
			$ok   = in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true )
				&& is_string( $home ) && isset( $parts['host'] ) && 0 === strcasecmp( $parts['host'], $home );
			if ( ! $ok ) {
				return null;
			}
		} elseif ( 0 !== strpos( $address, '/' ) ) {
			return null;
		}
		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			if ( array_key_exists( 's', $query ) ) {
				return null;
			}
		}
		return $address;
	}

	/**
	 * Replaces the rows of the given kinds in one transaction.
	 *
	 * @param array<int, array<int, array{0:int,1:string,2:string}>> $rows Kind => rows (a synonym list includes its kind 3 rows).
	 * @return true|WP_Error
	 */
	private static function write( array $rows ) {
		$ensured = Tables::ensure();
		if ( is_wp_error( $ensured ) ) {
			return Routes::error( 'perfsearch_table_missing', State::redact( $ensured->get_error_message() ), 500 );
		}
		global $wpdb;
		$table    = Tables::name( 'rules' );
		$previous = $wpdb->suppress_errors( true );
		$wpdb->query( 'START TRANSACTION' );
		$ok = true;
		foreach ( $rows as $kind => $list ) {
			$kinds = self::SYNONYM === $kind ? array( self::SYNONYM, self::GROUP ) : array( $kind );
			$ok    = $ok && false !== $wpdb->query( 'DELETE FROM ' . $table . ' WHERE kind IN ( ' . implode( ', ', array_map( 'intval', $kinds ) ) . ' )' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( $list as $row ) {
				$ok = $ok && false !== $wpdb->insert( $table, array( 'kind' => $row[0], 'rule_key' => $row[1], 'rule_value' => $row[2] ), array( '%d', '%s', '%s' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			}
		}
		$error = $wpdb->last_error;
		$end   = $ok ? 'COMMIT' : 'ROLLBACK';
		$wpdb->query( $end );
		$wpdb->suppress_errors( $previous );
		return $ok ? true : Routes::error( 'perfsearch_table_missing', State::redact( '' !== $error ? $error : 'The rules could not be saved.' ), 500 );
	}
}
