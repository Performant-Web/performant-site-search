<?php
/**
 * Covers Indexer: indexing, removing, caps and rollback (SPEC §8 F1, §10).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class IndexerTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// START TRANSACTION commits the test case's own transaction, so use real tables.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
	}

	public function tear_down() {
		Tables::drop_all();
		parent::tear_down();
	}

	private function post( string $title, string $content = '', array $extra = array() ) {
		return self::factory()->post->create_and_get(
			array_merge( array( 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => '' ), $extra )
		);
	}

	private function indexer(): Indexer {
		global $wpdb;
		return new Indexer( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'terms' ) ), Extractor::skip_terms() );
	}

	private function term( string $word ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Tables::name( 'terms' ) . ' WHERE term = %s', $word ), ARRAY_A );
	}

	private function rowcount( string $short, string $where = '1=1' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( $short ) . " WHERE $where" );
	}

	public function test_lab_post_one() {
		global $wpdb;
		$post = $this->post( 'Sourdough bread for beginners', 'A slow recipe for sourdough bread with flour, water and salt. More on the blog.' );
		wp_set_object_terms( $post->ID, array( 'Baking' ), 'post_tag' );
		$result = ( new Indexer( 0, array( (int) get_option( 'default_category' ) ) ) )->index( $post );
		$this->assertSame( array( 'indexed' => true, 'terms_full' => false ), $result );
		$p   = Tables::name( 'postings' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $p WHERE term_id = %d", $this->term( 'sourdough' )['term_id'] ), ARRAY_A );
		$this->assertSame( array( '1', '0', '0', '1' ), array( $row['tf_title'], $row['tf_excerpt'], $row['tf_terms'], $row['tf_content'] ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $p WHERE term_id = %d", $this->term( 'baking' )['term_id'] ), ARRAY_A );
		$this->assertSame( array( '0', '0', '1', '0' ), array( $row['tf_title'], $row['tf_excerpt'], $row['tf_terms'], $row['tf_content'] ) );
		$this->assertSame( '36', $wpdb->get_var( 'SELECT len FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = ' . $post->ID ) );
	}

	public function test_word_cap() {
		$words = array();
		for ( $i = 0; $i < 3500; $i++ ) {
			$words[] = 'w' . $i . 'x';
		}
		$post = $this->post( 'Big', implode( ' ', $words ) );
		$this->indexer()->index( $post );
		$this->assertSame( 3000, $this->rowcount( 'postings' ) );
	}

	public function test_reindex_and_remove() {
		$post = $this->post( 'Winter soup' );
		$this->indexer()->index( $post );
		$this->assertSame( '1', $this->term( 'soup' )['doc_count'] );
		wp_update_post( array( 'ID' => $post->ID, 'post_title' => 'Winter stew' ) );
		$this->indexer()->index( get_post( $post->ID ) );
		$this->assertSame( '0', $this->term( 'soup' )['doc_count'] );
		$this->assertSame( '1', $this->term( 'stew' )['doc_count'] );
		$this->assertSame( '1', $this->term( 'winter' )['doc_count'] );
		$this->assertTrue( $this->indexer()->remove( $post->ID ) );
		$this->assertSame( 0, $this->rowcount( 'docs' ) );
		$this->assertSame( 0, $this->rowcount( 'postings' ) );
		$this->assertSame( '0', $this->term( 'stew' )['doc_count'] );
		$this->assertSame( '0', $this->term( 'winter' )['doc_count'] );
	}

	public function test_trigrams_for_long_words_only() {
		$this->indexer()->index( $this->post( 'Bread pan' ) );
		$this->assertSame( 5, $this->rowcount( 'trigrams', 'term_id = ' . $this->term( 'bread' )['term_id'] ) );
		$this->assertSame( 0, $this->rowcount( 'trigrams', 'term_id = ' . $this->term( 'pan' )['term_id'] ) );
	}

	public function test_reindex_statement_budget() {
		$words = array();
		for ( $i = 0; $i < 300; $i++ ) {
			$words[] = 'word' . $i . 'q';
		}
		$post = $this->post( 'Many', implode( ' ', $words ) );
		$this->indexer()->index( $post );
		$count    = 0;
		$count_it = function ( $sql ) use ( &$count ) {
			if ( false !== strpos( $sql, 'perfsearch_' ) || 0 === strpos( $sql, 'START TRANSACTION' ) || 0 === strpos( $sql, 'COMMIT' ) ) {
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $count_it );
		$this->indexer()->index( $post );
		remove_filter( 'query', $count_it );
		$this->assertLessThanOrEqual( 12, $count );
	}

	public function test_post_cap() {
		$a = $this->post( 'Alpha' );
		$b = $this->post( 'Beta' );
		$c = $this->post( 'Gamma' );
		$d = $this->post( 'Delta' );
		add_filter( 'perfsearch_max_posts', fn() => 2 );
		$this->indexer()->index( $b );
		$this->indexer()->index( $c );
		$result = $this->indexer()->index( $a );
		$this->assertFalse( $result['indexed'] );
		$this->assertSame( 0, $this->rowcount( 'docs', 'post_id = ' . $a->ID ) );
		$this->assertTrue( $this->indexer()->index( $d )['indexed'] );
		$this->assertSame( 0, $this->rowcount( 'docs', 'post_id = ' . $b->ID ) );
		$this->assertSame( 0, $this->rowcount( 'postings', 'post_id = ' . $b->ID ) );
		$this->assertSame( 1, $this->rowcount( 'docs', 'post_id = ' . $d->ID ) );
	}

	public function test_term_cap() {
		$this->indexer()->index( $this->post( 'Alpha' ) );
		global $wpdb;
		$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'terms' ) );
		add_filter( 'perfsearch_max_terms', fn() => $n );
		$post   = $this->post( 'Alpha zebra' );
		$result = $this->indexer()->index( $post );
		$this->assertTrue( $result['terms_full'] );
		$this->assertTrue( $result['indexed'] );
		$this->assertNull( $this->term( 'zebra' ) );
		$this->assertSame( 1, $this->rowcount( 'postings', 'post_id = ' . $post->ID ) );
	}

	public function test_failure_rolls_back() {
		$post = $this->post( 'Winter soup' );
		$this->indexer()->index( $post );
		$before = $this->term( 'soup' );
		wp_update_post( array( 'ID' => $post->ID, 'post_title' => 'Winter stew' ) );
		$fail = fn( $sql ) => 0 === strpos( $sql, 'INSERT INTO ' . Tables::name( 'postings' ) ) ? 'INSERT INTO nowhere_at_all VALUES (1)' : $sql;
		add_filter( 'query', $fail );
		ob_start();
		$result = $this->indexer()->index( get_post( $post->ID ) );
		$this->assertSame( '', ob_get_clean() );
		remove_filter( 'query', $fail );
		$this->assertWPError( $result );
		$this->assertSame( $before, $this->term( 'soup' ) );
		$this->assertNull( $this->term( 'stew' ) );
		$this->assertSame( 2, $this->rowcount( 'postings', 'post_id = ' . $post->ID ) );
	}

	public function test_empty_post() {
		global $wpdb;
		$post = $this->post( 'a', 'b' );
		$this->assertTrue( $this->indexer()->index( $post )['indexed'] );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT len FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = ' . $post->ID ) );
		$this->assertSame( 0, $this->rowcount( 'postings' ) );
	}
}
