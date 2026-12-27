<?php
/**
 * Covers Searcher: F4 steps 1 to 5 on the lab fixture, with swapped letters and typos.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Rules;
use Performant\SiteSearch\Searcher;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/search/create.php';

/**
 * Tests for the class of the same name.
 */
class SearcherTest extends WP_UnitTestCase {

	/**
	 * Row => post ID.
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
		$this->ids = perfsearch_lab_create_fixture();
		global $wpdb;
		$indexer = new Indexer( 0, Extractor::skip_terms() );
		for ( $row = 1; $row <= 12; $row++ ) {
			$indexer->index( get_post( $this->ids[ $row ] ) );
		}
		$this->state = array(
			'docs'      => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) ),
			'total_len' => (int) $wpdb->get_var( 'SELECT SUM(len) FROM ' . Tables::name( 'docs' ) ),
			'types'     => array( 'post', 'page', 'lab_recipe' ),
		);
	}

	public function tear_down() {
		Tables::drop_all();
		parent::tear_down();
	}

	/**
	 * Searches the three covered types.
	 *
	 * @param string $text The text.
	 */
	private function search( string $text ) {
		return Searcher::search( $text, array( 'post', 'page', 'lab_recipe' ), $this->state );
	}

	/**
	 * Row numbers of the result, in order.
	 *
	 * @param string $text The text.
	 */
	private function rows( string $text ): array {
		$result = $this->search( $text );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$flip = array_flip( $this->ids );
		return array_map(
			function ( $r ) use ( $flip ) {
				return $flip[ $r['id'] ];
			},
			$result['rows']
		);
	}

	public function test_whole_and_partial_word() {
		$this->assertSame( array( 1, 3 ), $this->rows( 'sourdough' ) );
		$this->assertSame( array( 1, 3 ), $this->rows( 'sourdoug' ) );
	}

	public function test_typo_finds_nothing_and_short_prefix() {
		$this->assertSame( array(), $this->rows( 'bred' ) );
		$rows = $this->rows( 'brea' );
		sort( $rows );
		$this->assertSame( array( 1, 2, 5 ), $rows );
	}

	public function test_swapped_missing_and_partial_letters() {
		foreach ( array( 'sourdouhg', 'sordough', 'sourdoug' ) as $text ) {
			$this->assertSame( array( 1, 3 ), $this->rows( $text ), $text );
		}
		$result = $this->search( 'sourdouhg' );
		$this->assertSame( 'all', $result['mode'] );
		$this->assertSame(
			array(
				'term'      => 'sourdough',
				'kind'      => 'swapped',
				'doc_count' => 2,
				'weight'    => 0.4,
			),
			$result['matches']['sourdouhg'][0]
		);
	}

	/**
	 * Indexes one more post and refreshes the counters.
	 *
	 * @param string $content The post content.
	 * @return int The post ID.
	 */
	private function add_post( string $content ): int {
		global $wpdb;
		$id      = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Edge case',
				'post_content' => $content,
			)
		);
		$indexer = new Indexer( 0, Extractor::skip_terms() );
		$indexer->index( get_post( $id ) );
		$this->state['docs']      = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) );
		$this->state['total_len'] = (int) $wpdb->get_var( 'SELECT SUM(len) FROM ' . Tables::name( 'docs' ) );
		return $id;
	}

	/**
	 * Indexes a post with a title and no body.
	 *
	 * @param string $title The title.
	 */
	private function add_titled( string $title ): int {
		$id = $this->add_post( '' );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => $title,
			)
		);
		( new Indexer( 0, Extractor::skip_terms() ) )->index( get_post( $id ) );
		return $id;
	}

	private function group( array $lines ): void {
		$saved = Rules::save( array( 'synonyms' => $lines ) );
		$this->assertIsArray( $saved );
	}

	private function ids_of( string $text ): array {
		$result = $this->search( $text );
		$this->assertIsArray( $result );
		return wp_list_pluck( $result['rows'], 'id' );
	}

	public function test_synonym_finds_post_and_is_described() {
		$id = $this->add_titled( 'Quuxa repair' );
		$this->assertSame( array(), $this->ids_of( 'zorb' ) );
		$this->group( array( 'zorb, quuxa' ) );
		$this->assertContains( $id, $this->ids_of( 'zorb' ) );
		$result = $this->search( 'zorb' );
		$match  = $result['matches']['zorb'][0];
		$this->assertSame( 'quuxa', $match['term'] );
		$this->assertSame( 'synonym', $match['kind'] );
		$this->assertSame( 1, (int) $match['doc_count'] );
	}

	public function test_synonyms_do_not_chain() {
		$this->add_titled( 'Quuxb hire' );
		$this->group( array( 'zorb, quuxa', 'quuxa, quuxb' ) );
		$this->assertSame( array(), $this->ids_of( 'zorb' ) );
	}

	public function test_required_phrase_and_left_out_words_use_no_synonym() {
		$id = $this->add_titled( 'Quuxa repair' );
		$this->group( array( 'zorb, quuxa' ) );
		$this->assertSame( array(), $this->ids_of( '+zorb' ) );
		$this->assertSame( array(), $this->ids_of( '"zorb repair"' ) );
		$this->assertContains( $id, $this->ids_of( 'repair -zorb' ) );
	}

	public function test_synonym_not_in_dictionary_is_ignored() {
		$this->group( array( 'zorb, zzzunknown' ) );
		$result = $this->search( 'zorb' );
		$this->assertSame( array(), $result['rows'] );
		$this->assertSame( array(), $result['matches']['zorb'] );
	}

	public function test_whole_word_ranks_above_synonym() {
		$synonym = $this->add_titled( 'Quuxa' );
		$whole   = $this->add_titled( 'Zorb' );
		$this->group( array( 'zorb, quuxa' ) );
		$this->assertSame( array( $whole, $synonym ), array_slice( $this->ids_of( 'zorb' ), 0, 2 ) );
	}

	public function test_sixty_character_word_is_cut_to_forty_and_still_matches() {
		global $wpdb;
		$word = str_repeat( 'qwertyuiop', 6 );
		$id   = $this->add_post( 'Before ' . $word . ' after' );
		$cut  = substr( $word, 0, 40 );
		$this->assertSame( 60, strlen( $word ) );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Tables::name( 'terms' ) . ' WHERE term = %s', $cut ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Tables::name( 'terms' ) . ' WHERE term = %s', $word ) ) );
		$result = $this->search( $word );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( array( $id ), wp_list_pluck( $result['rows'], 'id' ) );
	}

	public function test_cyrillic_typo_finds_the_post() {
		global $wpdb;
		$id    = $this->add_post( 'Привет мир' );
		$terms = $wpdb->get_col( 'SELECT term FROM ' . Tables::name( 'terms' ) . " WHERE term IN ( 'привет', 'мир' ) ORDER BY term" );
		$this->assertSame( array( 'мир', 'привет' ), $terms );
		$result = $this->search( 'привт' );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( array( $id ), wp_list_pluck( $result['rows'], 'id' ) );
		$kinds = array();
		foreach ( $result['matches']['привт'] as $match ) {
			$kinds[ $match['term'] ] = $match['kind'];
		}
		$this->assertSame( 'typo1', $kinds['привет'] ?? null );
	}

	public function test_typo_in_one_of_two_words() {
		$this->assertSame( array( 2 ), $this->rows( 'bananna bread' ) );
	}

	public function test_digit_words_get_no_typo_look_up() {
		$queries = array();
		$count   = function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $count );
		$this->search( 'iphone15x' );
		remove_filter( 'query', $count );
		foreach ( $queries as $q ) {
			$this->assertStringNotContainsString( Tables::name( 'trigrams' ), $q );
			$this->assertStringNotContainsString( 'iphone51x', $q );
		}
	}

	public function test_typo_failure_is_an_error() {
		$break = function ( $sql ) {
			return false !== strpos( $sql, Tables::name( 'trigrams' ) ) ? 'SELEC broken' : $sql;
		};
		add_filter( 'query', $break );
		$result = $this->search( 'sourdouhg' );
		remove_filter( 'query', $break );
		$this->assertWPError( $result );
		$this->assertSame( 'perfsearch_search_failed', $result->get_error_code() );
	}

	public function test_ranking() {
		$this->assertSame( array( 5, 4 ), $this->rows( 'tomato' ) );
		$this->assertSame( array( 6, 10 ), $this->rows( 'winter' ) );
	}

	public function test_any_mode() {
		$result = $this->search( 'sourdough tomatoes' );
		$this->assertSame( 'any', $result['mode'] );
		$rows = $this->rows( 'sourdough tomatoes' );
		sort( $rows );
		$this->assertSame( array( 1, 3, 4 ), $rows );
	}

	public function test_unmatched_word_counts_as_missing() {
		$result = $this->search( 'sourdough zzzz' );
		$this->assertSame( 'any', $result['mode'] );
		$this->assertSame( array( 1, 3 ), $this->rows( 'sourdough zzzz' ) );
		$this->assertSame( array(), $result['matches']['zzzz'] );
	}

	public function test_unmatched_word_with_two_matched_words_keeps_any_mode() {
		$result = $this->search( 'bread sourdough zzzz' );
		$this->assertSame( 'any', $result['mode'] );
		$rows = $this->rows( 'bread sourdough zzzz' );
		$this->assertSame( 1, $rows[0] );
		$rest = array_slice( $rows, 1 );
		sort( $rest );
		$this->assertSame( array( 2, 3, 5 ), $rest );
		$this->assertNotContains( 11, $rows );
	}

	public function test_only_unmatched_words_find_nothing_and_skip_ranking() {
		$queries = array();
		$count   = function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $count );
		$result = $this->search( 'zzzz' );
		remove_filter( 'query', $count );
		$this->assertSame( array(), $result['rows'] );
		$this->assertSame( 0, $result['total'] );
		$ranking = array_filter(
			$queries,
			function ( $q ) {
				return false !== strpos( $q, 'SUM(r.s)' );
			}
		);
		$this->assertCount( 0, $ranking );
	}

	public function test_common_words() {
		$result = $this->search( 'the sourdough' );
		$this->assertSame( array( 'the' ), $result['dropped'] );
		$this->assertSame( array( 1, 3 ), $this->rows( 'the sourdough' ) );
		$this->assertCount( 12, $this->search( 'the' )['rows'] );
	}

	public function test_accents_and_other_words() {
		foreach ( array( 'cafe', 'café', 'CAFÉ' ) as $text ) {
			$this->assertSame( array( 8 ), $this->rows( $text ) );
		}
		$baking = $this->rows( 'baking' );
		sort( $baking );
		$this->assertSame( array( 1, 2 ), $baking );
		$this->assertSame( array( 11 ), $this->rows( 'flatbread' ) );
	}

	public function test_first_eight_words() {
		$result = $this->search( 'one two three four five six seven eight nine ten' );
		$this->assertSame( array( 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight' ), $result['words'] );
	}

	public function test_results_filter() {
		$filter = function ( $ids ) {
			$ids   = array_reverse( $ids );
			$ids[] = 999999;
			return $ids;
		};
		add_filter( 'perfsearch_results', $filter );
		$result = $this->search( 'sourdough' );
		remove_filter( 'perfsearch_results', $filter );
		$this->assertSame( array( $this->ids[3], $this->ids[1] ), wp_list_pluck( $result['rows'], 'id' ) );
		$this->assertSame( 2, $result['total'] );
	}

	public function test_failure_is_an_error() {
		$break = function ( $sql ) {
			return false !== strpos( $sql, 'SUM(r.s)' ) ? 'SELEC broken' : $sql;
		};
		add_filter( 'query', $break );
		$result = $this->search( 'sourdough' );
		remove_filter( 'query', $break );
		$this->assertWPError( $result );
		$this->assertSame( 'perfsearch_search_failed', $result->get_error_code() );
	}

	public function test_statement_counts() {
		global $wpdb;
		$queries = array();
		$count   = function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $count );
		$this->search( 'sourdough' );
		$posts_table = $wpdb->posts;
		$ours        = array_filter(
			$queries,
			function ( $q ) {
				return false !== strpos( $q, Tables::name( 'terms' ) ) || false !== strpos( $q, Tables::name( 'postings' ) );
			}
		);
		$on_posts    = array_filter(
			$queries,
			function ( $q ) use ( $posts_table ) {
				return false !== strpos( $q, $posts_table );
			}
		);
		$this->assertCount( 4, $ours );
		$this->assertCount( 0, $on_posts );

		$queries             = array();
		$this->state['docs'] = 0;
		$this->search( 'sourdough' );
		remove_filter( 'query', $count );
		$this->assertCount( 0, $queries );
	}
}
