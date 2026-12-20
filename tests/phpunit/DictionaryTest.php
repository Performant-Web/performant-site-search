<?php
/**
 * Covers Dictionary: whole-word and partial-word look-ups in terms (SPEC §8 F4, §9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Dictionary;
use Performant\SiteSearch\Tables;
use WP_Error;
use WP_UnitTestCase;

/**
 * Each test pins one acceptance row of the Dictionary issue (#31).
 */
class DictionaryTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// The test case turns CREATE/DROP TABLE into temporary-table statements, which SHOW TABLES does not list.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
	}

	public function tear_down() {
		Tables::drop_all();
		parent::tear_down();
	}

	private function store( string $term, int $doc_count ): int {
		global $wpdb;
		$wpdb->insert(
			Tables::name( 'terms' ),
			array(
				'term'      => $term,
				'len'       => mb_strlen( $term, 'UTF-8' ),
				'doc_count' => $doc_count,
			),
			array( '%s', '%d', '%d' )
		);
		return (int) $wpdb->insert_id;
	}

	private function queries(): int {
		global $wpdb;
		return (int) $wpdb->num_queries;
	}

	public function test_exact_returns_only_found_words_with_doc_count_above_zero() {
		$sourdough = $this->store( 'sourdough', 2 );
		$this->store( 'bread', 3 );
		$this->store( 'zero', 0 );

		$found = Dictionary::exact( array( 'sourdough', 'bred', 'zero' ) );

		$this->assertSame( array( 'sourdough' => array( 'term_id' => $sourdough, 'doc_count' => 2 ) ), $found );
	}

	public function test_exact_with_no_words_runs_no_statement() {
		$before = $this->queries();
		$this->assertSame( array(), Dictionary::exact( array() ) );
		$this->assertSame( $before, $this->queries() );
	}

	public function test_prefixes_returns_longer_words_only_not_the_word_itself_nor_inner_matches() {
		$bread     = $this->store( 'bread', 3 );
		$breakfast = $this->store( 'breakfast', 1 );
		$this->store( 'brea', 5 );
		$this->store( 'flatbread', 1 );

		$found = Dictionary::prefixes( array( 'brea' ) );

		$this->assertSame(
			array(
				'brea' => array(
					'bread'     => array( 'term_id' => $bread, 'doc_count' => 3 ),
					'breakfast' => array( 'term_id' => $breakfast, 'doc_count' => 1 ),
				),
			),
			$found
		);
	}

	public function test_prefixes_keeps_the_ten_most_common_in_binary_order_of_ties() {
		// 14 words starting with "sou": doc_count 2 for "soup" and "sousa"; doc_count 1 for "sou0" to "sou9", "sou_a" and "soul".
		foreach ( array( 'soup', 'sousa' ) as $word ) {
			$this->store( $word, 2 );
		}
		foreach ( array( 'sou0', 'sou1', 'sou2', 'sou3', 'sou4', 'sou5', 'sou6', 'sou7', 'sou8', 'sou9' ) as $word ) {
			$this->store( $word, 1 );
		}
		$this->store( 'sou_a', 1 );
		$this->store( 'soul', 1 );

		$found = Dictionary::prefixes( array( 'sou' ) )['sou'];

		$this->assertCount( 10, $found );
		$this->assertSame(
			array( 'soup', 'sousa', 'sou0', 'sou1', 'sou2', 'sou3', 'sou4', 'sou5', 'sou6', 'sou7' ),
			array_keys( $found )
		);
	}

	public function test_prefixes_ignores_short_words_and_runs_one_statement_for_all() {
		$this->store( 'sourdough', 2 );

		$before = $this->queries();
		$found  = Dictionary::prefixes( array( 'so', 'sourdoug' ) );

		$this->assertSame( 1, $this->queries() - $before );
		$this->assertSame(
			array( 'sourdoug' => array( 'sourdough' => array( 'term_id' => (int) $this->term_id( 'sourdough' ), 'doc_count' => 2 ) ) ),
			$found
		);
	}

	public function test_prefixes_with_no_long_enough_word_runs_no_statement() {
		$before = $this->queries();
		$this->assertSame( array(), Dictionary::prefixes( array( 'ab' ) ) );
		$this->assertSame( $before, $this->queries() );
	}

	public function test_prefixes_treats_like_wildcards_as_plain_characters() {
		$this->store( '50%off', 1 );
		$this->store( '50pct', 1 );
		$this->store( 'a_bc', 1 );
		$this->store( 'axbc', 1 );

		$percent    = Dictionary::prefixes( array( '50%' ) )['50%'];
		$underscore = Dictionary::prefixes( array( 'a_b' ) )['a_b'];

		$this->assertSame( array( '50%off' ), array_keys( $percent ) );
		$this->assertSame( array( 'a_bc' ), array_keys( $underscore ) );
	}

	public function test_a_failing_exact_statement_returns_the_database_error() {
		$fail = function () {
			return 'SELECT no_such_column_perfsearch FROM ' . Tables::name( 'terms' );
		};
		add_filter( 'query', $fail );
		$result = Dictionary::exact( array( 'bread' ) );
		remove_filter( 'query', $fail );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfsearch_db', $result->get_error_code() );
		$this->assertNotSame( '', $result->get_error_message() );
	}

	public function test_a_failing_prefixes_statement_returns_the_database_error() {
		$fail = function () {
			return 'SELECT no_such_column_perfsearch FROM ' . Tables::name( 'terms' );
		};
		add_filter( 'query', $fail );
		$result = Dictionary::prefixes( array( 'bread' ) );
		remove_filter( 'query', $fail );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfsearch_db', $result->get_error_code() );
	}

	private function term_id( string $term ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT term_id FROM ' . Tables::name( 'terms' ) . ' WHERE term = %s', $term ) );
	}
}
