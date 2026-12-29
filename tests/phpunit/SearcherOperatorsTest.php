<?php
/**
 * Covers Searcher with phrases, required and left-out words and OR (SPEC F8) on the v0.2 lab.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Searcher;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB

require_once dirname( __DIR__ ) . '/fixtures/search-v2/create.php';

/**
 * Rows are V numbers of the v0.2 fixture.
 */
class SearcherOperatorsTest extends WP_UnitTestCase {

	/**
	 * Row number => post ID.
	 *
	 * @var array<int, int>
	 */
	private $ids = array();

	/**
	 * The state a build would have written.
	 *
	 * @var array<string, mixed>
	 */
	private $state = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		$this->ids = perfsearch_lab_create_fixture_v2();
		global $wpdb;
		$indexer = new Indexer( 0, Extractor::skip_terms() );
		foreach ( array( 1, 2, 3, 4, 5, 6, 7, 9 ) as $row ) {
			$indexer->index( get_post( $this->ids[ $row ] ) );
		}
		$this->state = array(
			'docs'      => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) ),
			'total_len' => (int) $wpdb->get_var( 'SELECT SUM(len) FROM ' . Tables::name( 'docs' ) ),
			'types'     => array( 'post', 'page' ),
		);
	}

	public function tear_down() {
		Tables::drop_all();
		parent::tear_down();
	}

	/**
	 * Row numbers found, in order.
	 *
	 * @param string $text The text.
	 * @return int[]
	 */
	private function rows( string $text ): array {
		$result = Searcher::search( $text, array( 'post', 'page' ), $this->state );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$flip = array_flip( $this->ids );
		return array_map(
			function ( $r ) use ( $flip ) {
				return $flip[ $r['id'] ];
			},
			$result['rows']
		);
	}

	public function test_phrases() {
		$this->assertSame( array( 1 ), $this->rows( '"red fox"' ) );
		$this->assertSame( array( 2 ), $this->rows( '"fox red"' ) );
		$this->assertSame( array( 1 ), $this->rows( "\u{201C}red fox\u{201D}" ) );
		$this->assertSame( array( 2 ), $this->rows( 'red fox scarf' ) );
		$this->assertSame( $this->rows( 'red' ), $this->rows( '"red"' ) );
	}

	public function test_phrases_off_search_the_plain_words_and_keep_operators() {
		Settings::update( array( 'phrases' => false ) );
		try {
			$this->assertSame( $this->rows( 'fox red' ), $this->rows( '"fox red"' ) );
			$this->assertSame( array( 1, 2 ), $this->sorted( '"fox red"' ) );
			$this->assertSame( array( 1, 2 ), $this->sorted( '+red hound' ) );
			$this->assertSame( array( 1 ), $this->rows( '-scarf fox' ) );
		} finally {
			Settings::update( array( 'phrases' => true ) );
		}
		$this->assertSame( array( 2 ), $this->rows( '"fox red"' ) );
	}

	private function sorted( string $text ): array {
		$rows = $this->rows( $text );
		sort( $rows );
		return $rows;
	}

	public function test_or_lists_all_words_first() {
		$this->assertSame( array( 2, 1 ), $this->rows( 'red fox OR scarf' ) );
	}

	public function test_required_and_left_out() {
		$rows = $this->rows( '+red hound' );
		sort( $rows );
		$this->assertSame( array( 1, 2 ), $rows );
		$this->assertSame( array( 1 ), $this->rows( '-scarf fox' ) );
		$this->assertSame( array(), $this->rows( 'red -fox' ) );
		$this->assertSame( $this->rows( 'red fox' ), $this->rows( 'red fox -zzzzqx' ) );
	}

	public function test_phrase_with_unknown_word_finds_nothing() {
		$this->assertSame( array(), $this->rows( '"red zzzzqx"' ) );
	}

	public function test_japanese_pairs_find_v9() {
		$this->assertSame( array( 9 ), $this->rows( '日本語' ) );
		$this->assertSame( array( 9 ), $this->rows( 'パン' ) );
		$this->assertSame( array(), $this->rows( '語日' ) );
	}
}
