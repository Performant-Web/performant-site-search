<?php
/**
 * Covers Tables: creation, the missing-table check, emptying, sizes and failure (SPEC §9, F1, F3).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

/**
 * Each test pins one acceptance row of the Tables issue.
 */
class TablesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// The test case turns CREATE/DROP TABLE into temporary-table statements, which SHOW TABLES does not list.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
	}

	public function tear_down() {
		Tables::drop_all();
		parent::tear_down();
	}

	private function create_sql( string $short ): string {
		global $wpdb;
		return $wpdb->get_row( 'SHOW CREATE TABLE `' . Tables::name( $short ) . '`', ARRAY_N )[1];
	}

	public function test_ensure_creates_all_eight_then_nothing() {
		$this->assertSame( Tables::ALL, Tables::ensure() );
		$this->assertSame( array(), Tables::missing() );
		$this->assertSame( array(), Tables::ensure() );
	}

	public function test_upgrade_is_idempotent_on_a_current_schema() {
		Tables::ensure();
		$this->assertTrue( Tables::upgrade() );
		$this->assertTrue( Tables::upgrade() );
		$this->assertSame( array(), Tables::missing() );
	}

	public function test_names_use_the_site_prefix() {
		global $wpdb;
		$this->assertSame( $wpdb->prefix . 'perfsearch_docs', Tables::name( 'docs' ) );
	}

	public function test_schema_matches_spec() {
		Tables::ensure();
		$terms = $this->create_sql( 'terms' );
		$this->assertMatchesRegularExpression( '/`term` varchar\(40\).*COLLATE utf8mb4_bin NOT NULL/', $terms );
		$this->assertMatchesRegularExpression( '/PRIMARY KEY \(`term_id`\)/', $terms );
		$this->assertMatchesRegularExpression( '/UNIQUE KEY `term` \(`term`\)/', $terms );
		$trigrams = $this->create_sql( 'trigrams' );
		$this->assertMatchesRegularExpression( '/`gram` char\(3\).*COLLATE utf8mb4_bin NOT NULL/', $trigrams );
		$this->assertStringContainsString( 'PRIMARY KEY (`gram`,`term_id`)', $trigrams );
		$postings = $this->create_sql( 'postings' );
		$this->assertStringContainsString( 'PRIMARY KEY (`term_id`,`post_id`)', $postings );
		$this->assertStringContainsString( 'KEY `post_id` (`post_id`)', $postings );
		$this->assertStringContainsString( '`tf_content` smallint', $postings );
		$this->assertStringContainsString( 'PRIMARY KEY (`post_id`)', $this->create_sql( 'docs' ) );
		$queue = $this->create_sql( 'queue' );
		$this->assertStringContainsString( 'PRIMARY KEY (`kind`,`object_id`)', $queue );
		$this->assertStringContainsString( 'KEY `queued` (`queued`)', $queue );
		$this->assertStringContainsString( 'PRIMARY KEY (`day`,`query_hash`)', $this->create_sql( 'log' ) );
	}

	public function test_schema_two_columns_and_new_tables() {
		global $wpdb;
		Tables::ensure();
		$this->assertCount( 8, Tables::ALL );
		$cols = static function ( string $short ) use ( $wpdb ) {
			return array_column( $wpdb->get_results( 'DESCRIBE `' . Tables::name( $short ) . '`', ARRAY_A ), null, 'Field' );
		};
		$docs = $cols( 'docs' );
		$this->assertSame( 'date', $docs['posted']['Type'] );
		$this->assertSame( '1970-01-01', $docs['posted']['Default'] );
		$this->assertSame( 'NO', $docs['posted']['Null'] );
		$this->assertSame( '', $docs['lang']['Default'] );
		$this->assertSame( 'varchar(20)', $docs['lang']['Type'] );
		$comments = $cols( 'postings' )['tf_comments'];
		$this->assertStringStartsWith( 'tinyint', $comments['Type'] );
		$this->assertSame( '0', $comments['Default'] );
		$pairs = $this->create_sql( 'pairs' );
		$this->assertStringContainsString( 'PRIMARY KEY (`pair`,`post_id`)', $pairs );
		$this->assertStringContainsString( 'KEY `post_id` (`post_id`)', $pairs );
		$rules = $this->create_sql( 'rules' );
		$this->assertStringContainsString( 'PRIMARY KEY (`kind`,`rule_key`)', $rules );
		$this->assertMatchesRegularExpression( '/`rule_key` varchar\(100\).*COLLATE utf8mb4_bin NOT NULL/', $rules );
		$this->assertStringContainsString( '`rule_value` varchar(2048)', $rules );
	}

	public function test_missing_names_dropped_pairs_and_rules() {
		global $wpdb;
		Tables::ensure();
		$wpdb->query( 'DROP TABLE `' . Tables::name( 'pairs' ) . '`' );
		$wpdb->query( 'DROP TABLE `' . Tables::name( 'rules' ) . '`' );
		$this->assertSame( array( 'pairs', 'rules' ), Tables::missing() );
	}

	public function test_empty_index_empties_pairs_and_keeps_rules() {
		global $wpdb;
		Tables::ensure();
		$wpdb->insert( Tables::name( 'pairs' ), array( 'pair' => 1, 'post_id' => 1 ) );
		$wpdb->insert( Tables::name( 'rules' ), array( 'kind' => 1, 'rule_key' => 'a', 'rule_value' => 'b' ) );
		$this->assertTrue( Tables::empty_index() );
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Tables::name( 'pairs' ) . '`' ) );
		$this->assertSame( '1', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Tables::name( 'rules' ) . '`' ) );
	}

	public function test_terms_are_case_sensitive() {
		global $wpdb;
		Tables::ensure();
		$t = Tables::name( 'terms' );
		$wpdb->insert( $t, array( 'term' => 'Cafe', 'len' => 4, 'doc_count' => 1 ) );
		$wpdb->insert( $t, array( 'term' => 'cafe', 'len' => 4, 'doc_count' => 1 ) );
		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( '2', (string) $wpdb->get_var( "SELECT COUNT(*) FROM `$t`" ) );
	}

	public function test_missing_reports_a_dropped_table_in_one_query() {
		global $wpdb;
		Tables::ensure();
		$wpdb->query( 'DROP TABLE `' . Tables::name( 'postings' ) . '`' );
		$before = $wpdb->num_queries;
		$this->assertSame( array( 'postings' ), Tables::missing() );
		$this->assertSame( 1, $wpdb->num_queries - $before );
	}

	public function test_empty_index_keeps_the_log() {
		global $wpdb;
		Tables::ensure();
		$wpdb->insert( Tables::name( 'docs' ), array( 'post_id' => 1, 'post_type' => 'post', 'len' => 1, 'indexed' => '2026-01-01 00:00:00' ) );
		$wpdb->insert( Tables::name( 'queue' ), array( 'kind' => 1, 'object_id' => 1, 'queued' => '2026-01-01 00:00:00' ) );
		$wpdb->insert( Tables::name( 'log' ), array( 'day' => '2026-01-01', 'query_hash' => md5( 'a' ), 'query' => 'a', 'searches' => 1 ) );
		$this->assertTrue( Tables::empty_index() );
		foreach ( array( 'terms', 'trigrams', 'postings', 'docs', 'queue' ) as $short ) {
			$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Tables::name( $short ) . '`' ), $short );
		}
		$this->assertSame( '1', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Tables::name( 'log' ) . '`' ) );
	}

	public function test_sizes_then_drop_all() {
		Tables::ensure();
		$sizes = Tables::sizes();
		$this->assertEqualsCanonicalizing( Tables::ALL, array_keys( $sizes ) );
		foreach ( $sizes as $size ) {
			$this->assertIsInt( $size['rows'] );
			$this->assertGreaterThan( 0, $size['bytes'] );
		}
		Tables::drop_all();
		$this->assertSame( Tables::ALL, Tables::missing() );
		$this->assertSame( array(), Tables::sizes() );
	}

	public function test_failed_creation_returns_the_database_error_and_prints_nothing() {
		$break = static function ( $sql ) {
			return false !== strpos( $sql, 'CREATE TABLE' ) && false !== strpos( $sql, 'perfsearch_docs' )
				? 'CREATE TABLE BROKEN ((' : $sql;
		};
		add_filter( 'query', $break );
		ob_start();
		$result = Tables::ensure();
		$out    = ob_get_clean();
		remove_filter( 'query', $break );

		$this->assertWPError( $result );
		$this->assertSame( 'perfsearch_tables', $result->get_error_code() );
		$this->assertStringContainsString( 'SQL syntax', $result->get_error_message() );
		$this->assertSame( '', $out );
	}
}
