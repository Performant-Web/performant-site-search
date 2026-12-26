<?php
/**
 * The plugin's eight tables: names, creation, emptying, sizes and the missing-table check (SPEC §9, F1, F3, F6).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

// Schema work on our own tables: table names come from our constants and the site prefix, and nothing here is worth caching.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange

use WP_Error;

/**
 * Static methods only. Every one runs with database errors suppressed (nothing reaches the page or
 * debug.log) and hands the caller a WP_Error or the documented empty value instead.
 */
final class Tables {

	/** The four tables that make up the index. */
	const INDEX = array( 'terms', 'trigrams', 'postings', 'docs', 'pairs' );

	/** Every table of ours, in the order missing() reports them. */
	const ALL = array( 'terms', 'trigrams', 'postings', 'docs', 'pairs', 'queue', 'log', 'rules' );

	/** The tables search can do without: a missing one never stops search, a job or a build. */
	const OPTIONAL = array( 'log', 'rules' );

	/**
	 * Full table name for a short name, per site.
	 *
	 * @param string $short One of self::ALL.
	 * @return string
	 */
	public static function name( string $short ): string {
		global $wpdb;
		return $wpdb->prefix . 'perfsearch_' . $short;
	}

	/**
	 * Creates any of the eight tables that is missing, then checks they all exist. Never drops or alters one.
	 *
	 * @return string[]|WP_Error Short names created ([] when all existed), or the database's error.
	 */
	public static function ensure() {
		$before = self::missing();
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		if ( ! $before ) {
			return array();
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$previous = $wpdb->suppress_errors( true );
		$error    = '';
		$schemas  = self::schemas( $wpdb->get_charset_collate() );
		foreach ( $before as $short ) {
			dbDelta( $schemas[ $short ] );
			if ( '' === $error && '' !== $wpdb->last_error ) {
				$error = $wpdb->last_error;
			}
		}
		$wpdb->suppress_errors( $previous );

		$after = self::missing();
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		if ( $after ) {
			if ( '' === $error ) {
				/* translators: %s: table name. */
				$error = sprintf( 'Table %s could not be created.', self::name( $after[0] ) );
			}
			return new WP_Error( 'perfsearch_tables', $error );
		}
		return $before;
	}

	/**
	 * Brings a Schema 1 database to Schema 2: dbDelta adds the missing columns to `docs` and
	 * `postings`, then the missing tables are created. Idempotent; never drops anything.
	 *
	 * @return true|WP_Error
	 */
	public static function upgrade() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$previous = $wpdb->suppress_errors( true );
		$schemas  = self::schemas( $wpdb->get_charset_collate() );
		$error    = '';
		foreach ( array( 'docs', 'postings' ) as $short ) {
			dbDelta( $schemas[ $short ] );
			if ( '' === $error && '' !== $wpdb->last_error ) {
				$error = $wpdb->last_error;
			}
		}
		$wpdb->suppress_errors( $previous );
		if ( '' !== $error ) {
			return new WP_Error( 'perfsearch_tables', $error );
		}

		$created = self::ensure();
		return is_wp_error( $created ) ? $created : true;
	}

	/**
	 * Short names of the tables that do not exist, from one query.
	 *
	 * @return string[]|WP_Error In self::ALL order, or the database's error.
	 */
	public static function missing() {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$found    = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::like() ) );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );

		if ( '' !== $error ) {
			return new WP_Error( 'perfsearch_tables', $error );
		}
		$found = array_map( 'strtolower', $found );
		$gone  = array();
		foreach ( self::ALL as $short ) {
			if ( ! in_array( strtolower( self::name( $short ) ), $found, true ) ) {
				$gone[] = $short;
			}
		}
		return $gone;
	}

	/**
	 * Empties the index tables and the queue, never the search counts. Stops at the first error.
	 *
	 * @return true|WP_Error
	 */
	public static function empty_index() {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$result   = true;
		foreach ( array_merge( self::INDEX, array( 'queue' ) ) as $short ) {
			if ( false === $wpdb->query( 'TRUNCATE TABLE `' . self::name( $short ) . '`' ) ) {
				$result = new WP_Error( 'perfsearch_tables', $wpdb->last_error );
				break;
			}
		}
		$wpdb->suppress_errors( $previous );
		return $result;
	}

	/**
	 * Drops all eight tables (uninstall).
	 */
	public static function drop_all(): void {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		foreach ( self::ALL as $short ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . self::name( $short ) . '`' );
		}
		$wpdb->suppress_errors( $previous );
	}

	/**
	 * Row estimates and bytes from the database's own statistics, in one query.
	 *
	 * @return array<string,array{rows:int,bytes:int}> By short name; a missing table is absent; [] on error.
	 */
	public static function sizes(): array {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', self::like() ), ARRAY_A );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );

		if ( '' !== $error || ! is_array( $rows ) ) {
			return array();
		}
		$by_name = array();
		foreach ( self::ALL as $short ) {
			$by_name[ strtolower( self::name( $short ) ) ] = $short;
		}
		$sizes = array();
		foreach ( $rows as $row ) {
			$short = $by_name[ strtolower( $row['Name'] ) ] ?? null;
			if ( null !== $short ) {
				$sizes[ $short ] = array(
					'rows'  => (int) $row['Rows'],
					'bytes' => (int) $row['Data_length'] + (int) $row['Index_length'],
				);
			}
		}
		return $sizes;
	}

	/**
	 * LIKE pattern matching every table that could be ours on this site.
	 */
	private static function like(): string {
		global $wpdb;
		return $wpdb->esc_like( $wpdb->prefix . 'perfsearch_' ) . '%';
	}

	/**
	 * The CREATE TABLE statements of SPEC §9, in dbDelta's format.
	 *
	 * @param string $charset The site's charset and collation clause.
	 * @return array<string,string> By short name.
	 */
	private static function schemas( string $charset ): array {
		$sql = array(
			'terms'    => 'term_id int(10) unsigned NOT NULL AUTO_INCREMENT,
term varchar(40) COLLATE utf8mb4_bin NOT NULL,
len tinyint(3) unsigned NOT NULL,
doc_count int(10) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (term_id),
UNIQUE KEY term (term)',
			'trigrams' => 'gram char(3) COLLATE utf8mb4_bin NOT NULL,
term_id int(10) unsigned NOT NULL,
PRIMARY KEY  (gram,term_id)',
			'postings' => 'term_id int(10) unsigned NOT NULL,
post_id bigint(20) unsigned NOT NULL,
tf_title tinyint(3) unsigned NOT NULL DEFAULT 0,
tf_excerpt tinyint(3) unsigned NOT NULL DEFAULT 0,
tf_terms tinyint(3) unsigned NOT NULL DEFAULT 0,
tf_content smallint(5) unsigned NOT NULL DEFAULT 0,
tf_comments tinyint(3) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (term_id,post_id),
KEY post_id (post_id)',
			'docs'     => 'post_id bigint(20) unsigned NOT NULL,
post_type varchar(20) NOT NULL,
len int(10) unsigned NOT NULL,
indexed datetime NOT NULL,
posted date NOT NULL DEFAULT \'1970-01-01\',
lang varchar(20) NOT NULL DEFAULT \'\',
PRIMARY KEY  (post_id)',
			'pairs'    => 'pair int(10) unsigned NOT NULL,
post_id bigint(20) unsigned NOT NULL,
PRIMARY KEY  (pair,post_id),
KEY post_id (post_id)',
			'queue'    => 'kind tinyint(3) unsigned NOT NULL,
object_id bigint(20) unsigned NOT NULL,
cursor_id bigint(20) unsigned NOT NULL DEFAULT 0,
queued datetime NOT NULL,
PRIMARY KEY  (kind,object_id),
KEY queued (queued)',
			'log'      => 'day date NOT NULL,
query_hash char(32) NOT NULL,
query varchar(100) NOT NULL,
searches int(10) unsigned NOT NULL DEFAULT 0,
zero int(10) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (day,query_hash)',
			'rules'    => 'kind tinyint(3) unsigned NOT NULL,
rule_key varchar(100) COLLATE utf8mb4_bin NOT NULL,
rule_value varchar(2048) NOT NULL DEFAULT \'\',
PRIMARY KEY  (kind,rule_key)',
		);
		foreach ( $sql as $short => $body ) {
			$sql[ $short ] = 'CREATE TABLE ' . self::name( $short ) . " (\n" . $body . "\n) $charset;";
		}
		return $sql;
	}
}
