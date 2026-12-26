<?php
/**
 * Covers Ranker: BM25 scores, order, all words or any word, types and limit (SPEC §8 F4).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Ranker;
use Performant\SiteSearch\Tables;
use Performant\SiteSearch\Weights;
use WP_Error;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/search-v2/create.php';

/**
 * Tests for the class of the same name.
 */
class RankerTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
	}

	public function tear_down() {
		Tables::drop_all();
		parent::tear_down();
	}

	private function index( string $title, string $content = '', string $type = 'post' ): int {
		global $wpdb;
		$post    = self::factory()->post->create_and_get(
			array( 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => '', 'post_type' => $type )
		);
		$indexer = new Indexer( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'terms' ) ), Extractor::skip_terms() );
		$indexer->index( $post );
		return $post->ID;
	}

	/**
	 * The match entry for a dictionary word.
	 *
	 * @param string $word   The word.
	 * @param float  $weight Its weight.
	 * @param bool   $whole  Whether it is the whole word.
	 */
	private function match( string $word, float $weight = 1.0, bool $whole = true ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT term_id, doc_count FROM ' . Tables::name( 'terms' ) . ' WHERE term = %s', $word ), ARRAY_A );
		return array( (int) $row['term_id'] => array( 'weight' => $weight, 'whole' => $whole, 'doc_count' => (int) $row['doc_count'] ) );
	}

	private function stats(): array {
		global $wpdb;
		$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) );
		$t = (int) $wpdb->get_var( 'SELECT SUM(len) FROM ' . Tables::name( 'docs' ) );
		return array( $n, $n ? $t / $n : 0.0 );
	}

	private function rank( array $matches, array $types = array( 'post' ), int $limit = 500 ) {
		list( $n, $avg ) = $this->stats();
		return Ranker::rank( $matches, $types, $n, $avg, $limit );
	}

	private function ids( $result ): array {
		return array_column( $result['rows'], 'id' );
	}

	public function test_score_is_bm25() {
		global $wpdb;
		$a      = $this->index( 'Winter soup', 'warm bowl' );
		$b      = $this->index( 'Other', 'a cold winter day with many more words in it' );
		$match  = $this->match( 'winter' );
		$result = $this->rank( array( $match ) );

		list( $n, $avg ) = $this->stats();

		$df      = (int) reset( $match )['doc_count'];
		$idf     = log( 1 + ( $n - $df + 0.5 ) / ( $df + 0.5 ) );
		$term_id = (int) key( $match );
		foreach ( $result['rows'] as $row ) {
			$p   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Tables::name( 'postings' ) . ' WHERE term_id = %d AND post_id = %d', $term_id, $row['id'] ), ARRAY_A );
			$len = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT len FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = %d', $row['id'] ) );
			$f   = 5 * $p['tf_title'] + 2 * $p['tf_excerpt'] + 2 * $p['tf_terms'] + $p['tf_content'];
			$exp = $idf * $f * 2.2 / ( $f + 1.2 * ( 0.25 + 0.75 * $len / $avg ) );
			$this->assertEqualsWithDelta( $exp, $row['score'], 1e-9 );
		}
		$this->assertSame( array( $a, $b ), $this->ids( $result ) );
	}

	public function test_identical_posts_higher_id_first() {
		$a = $this->index( 'Same words', 'same text' );
		$b = $this->index( 'Same words', 'same text' );
		$this->assertSame( array( $b, $a ), $this->ids( $this->rank( array( $this->match( 'same' ) ) ) ) );
	}

	public function test_all_words_then_any_word() {
		$both = $this->index( 'Apple pie', 'apple and pear' );
		$r    = $this->rank( array( $this->match( 'apple' ), $this->match( 'pear' ) ) );
		$this->assertSame( 'all', $r['mode'] );
		$this->assertSame( array( $both ), $this->ids( $r ) );

		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Tables::name( 'postings' ) . ' WHERE post_id = ' . (int) $both );
		// Whole-word apple in content only, at a low weight; pear only as a partial word, in the title and in content.
		// The title match scores above the apple post, so a score-before-whole order would put it first and fail.
		$whole_apple  = $this->index( 'Tart', 'apple' );
		$partial_pear = $this->index( 'Pear tart', 'y' );
		$content_pear = $this->index( 'Plain', 'pear' );
		$r            = $this->rank( array( $this->match( 'apple', 0.2 ), $this->match( 'pear', 1.0, false ) ) );
		$this->assertSame( 'any', $r['mode'] );
		$this->assertSame( array( $whole_apple, $partial_pear, $content_pear ), $this->ids( $r ) );
		$this->assertSame( array( 1, 0, 0 ), array_column( $r['rows'], 'whole' ) );
		$this->assertSame( array( 1, 1, 1 ), array_column( $r['rows'], 'matched' ) );
		// Fixture guard: a score-first order must differ from the expected one, or the order assertion proves nothing.
		$this->assertGreaterThan( $r['rows'][0]['score'], $r['rows'][1]['score'] );
	}

	public function test_whole_before_partial() {
		$partial = $this->index( 'Bakery', 'bakery' );
		$whole   = $this->index( 'Bake', 'bake' );
		$m       = $this->match( 'bake' ) + $this->match( 'bakery', 0.6, false );
		$r       = $this->rank( array( $m ) );
		$this->assertSame( array( $whole, $partial ), $this->ids( $r ) );
		$this->assertSame( array( 1, 0 ), array_column( $r['rows'], 'whole' ) );
	}

	public function test_post_types_applied_before_limit() {
		$this->index( 'Flour', 'flour' );
		$lab = $this->index( 'Flour', 'flour', 'lab_recipe' );
		$this->index( 'Flour', 'flour' );
		$r = $this->rank( array( $this->match( 'flour' ) ), array( 'lab_recipe' ), 1 );
		$this->assertSame( array( $lab ), $this->ids( $r ) );
	}

	public function test_limit() {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->index( 'Soup', 'soup' );
		}
		$this->assertCount( 3, $this->rank( array( $this->match( 'soup' ) ), array( 'post' ), 3 )['rows'] );
	}

	public function test_nothing_to_rank_runs_no_statement() {
		$this->index( 'Soup', 'soup' );
		$count = 0;
		$soup  = $this->match( 'soup' );
		add_filter(
			'query',
			function ( $sql ) use ( &$count ) {
				++$count;
				return $sql;
			}
		);
		$this->assertSame( array( 'mode' => 'any', 'rows' => array() ), Ranker::rank( array( array() ), array( 'post' ), 1, 5.0, 10 ) );
		$this->assertSame( array( 'mode' => 'any', 'rows' => array() ), Ranker::rank( array(), array( 'post' ), 1, 5.0, 10 ) );
		$this->assertSame( array( 'mode' => 'any', 'rows' => array() ), Ranker::rank( array( $soup ), array( 'post' ), 0, 0.0, 10 ) );
		$this->assertSame( 0, $count );
	}

	public function test_failure_is_an_error() {
		$this->expectOutputString( '' );
		$this->index( 'Soup', 'soup' );
		$match = $this->match( 'soup' );
		add_filter( 'query', fn( $sql ) => str_starts_with( $sql, 'SELECT r.post_id' ) ? 'SELECT FROM nowhere' : $sql );
		$this->assertInstanceOf( WP_Error::class, $this->rank( array( $match ) ) );
	}

	/**
	 * Indexes the v0.2 lab rows V11 (3 years old post), V12 (new post) and V13 (new page), which share a text.
	 *
	 * @return int[] The IDs of V11, V12 and V13.
	 */
	private function pepper(): array {
		$ids     = perfsearch_lab_create_fixture_v2();
		$indexer = new Indexer( 0, Extractor::skip_terms() );
		foreach ( array( 11, 12, 13 ) as $row ) {
			$indexer->index( get_post( $ids[ $row ] ) );
		}
		return array( $ids[11], $ids[12], $ids[13] );
	}

	/**
	 * SPEC F9 box 1 on the v0.2 lab: V4 and V5 both carry "leeks", V4 in its content and V5 in its title.
	 */
	public function test_field_weights_on_the_lab() {
		$ids     = perfsearch_lab_create_fixture_v2();
		$indexer = new Indexer( 0, Extractor::skip_terms() );
		$indexer->index( get_post( $ids[4] ) );
		$indexer->index( get_post( $ids[5] ) );
		$m = $this->match( 'leeks' );

		list( $n, $avg ) = $this->stats();

		$w = Weights::get();
		$this->assertSame( array( $ids[5], $ids[4] ), $this->ids( Ranker::rank( array( $m ), array( 'post' ), $n, $avg, 500, $w ) ) );
		$w['weights']['title']   = 1;
		$w['weights']['content'] = 5;
		$this->assertSame( array( $ids[4], $ids[5] ), $this->ids( Ranker::rank( array( $m ), array( 'post' ), $n, $avg, 500, $w ) ) );
		$w['weights']['title'] = 0;
		$this->assertSame( array( $ids[4] ), $this->ids( Ranker::rank( array( $m ), array( 'post' ), $n, $avg, 500, $w ) ) );
	}

	public function test_type_weight_and_recency() {
		list( $v11, $v12, $v13 ) = $this->pepper();

		list( $n, $avg ) = $this->stats();

		$m = $this->match( 'pepper' );

		$rank = function ( array $changes ) use ( $m, $n, $avg ) {
			$w = array_merge( Weights::get(), $changes );
			return Ranker::rank( array( $m ), array( 'post', 'page' ), $n, $avg, 500, $w );
		};
		$this->assertSame( array( $v13, $v12, $v11 ), $this->ids( $rank( array() ) ) );
		$this->assertSame( array( $v12, $v11, $v13 ), $this->ids( $rank( array( 'type_weights' => array( 'post' => 2.0 ) ) ) ) );
		$strong = $rank( array( 'recency' => 'strong' ) );
		$this->assertSame( array( $v13, $v12, $v11 ), $this->ids( $strong ) );
		$scores = array_column( $strong['rows'], 'score', 'id' );
		$this->assertGreaterThan( $scores[ $v11 ], $scores[ $v12 ] );
	}

	public function test_field_weights() {
		$a = $this->index( 'Leeks', 'soup' );
		$b = $this->index( 'Soup', 'leeks leeks leeks' );
		$m = $this->match( 'leeks' );

		list( $n, $avg ) = $this->stats();

		$w = \Performant\SiteSearch\Weights::get();
		$this->assertSame( $a, $this->ids( Ranker::rank( array( $m ), array( 'post' ), $n, $avg, 500, $w ) )[0] );
		$w['weights']['title'] = 0;
		$this->assertSame( array( $b ), $this->ids( Ranker::rank( array( $m ), array( 'post' ), $n, $avg, 500, $w ) ) );
	}
}
