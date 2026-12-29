<?php
/**
 * Covers Indexer: indexing, removing, caps and rollback (SPEC §8 F1, §10).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Pairs;
use Performant\SiteSearch\Searcher;
use Performant\SiteSearch\Tables;
use Performant\SiteSearch\Tokenizer;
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

	public function test_posted_is_the_gmt_date() {
		global $wpdb;
		$post = $this->post( 'Dated', 'Some text', array( 'post_date' => '2020-03-04 10:00:00', 'post_date_gmt' => '2020-03-04 10:00:00' ) );
		$this->indexer()->index( $post );
		$this->assertSame( '2020-03-04', $wpdb->get_var( $wpdb->prepare( 'SELECT posted FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = %d', $post->ID ) ) );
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

	/**
	 * Counts the statements of a re-index of a post already in the index, the case the SPEC §10 budget is about.
	 * Measured at 10 for a re-index: 1 in make_room() (the post is already in docs, so it returns there),
	 * then 9 in the transaction: START TRANSACTION, the old postings SELECT, DELETE, the doc_count UPDATE of
	 * the old words, the words SELECT (no new words, so no INSERT IGNORE), the postings INSERT (one chunk of
	 * 300 words), the doc_count UPDATE of the new words, the docs REPLACE and COMMIT. A post new to the index
	 * adds 2 in make_room() (the docs lookup and the COUNT/MIN). With the pairs DELETE and INSERT it is 12 (SPEC §10 v0.2); the ceiling is 14.
	 * The count is taken after the Indexer is built, so the test's own COUNT of the dictionary is not in it.
	 */
	public function test_reindex_statement_budget() {
		$words = array();
		for ( $i = 0; $i < 300; $i++ ) {
			$words[] = 'word' . $i . 'q';
		}
		$post = $this->post( 'Many', implode( ' ', $words ) );
		$this->indexer()->index( $post );
		$indexer  = $this->indexer();
		$count    = 0;
		$count_it = function ( $sql ) use ( &$count ) {
			if ( false !== strpos( $sql, 'perfsearch_' ) || 0 === strpos( $sql, 'START TRANSACTION' ) || 0 === strpos( $sql, 'COMMIT' ) ) {
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $count_it );
		$indexer->index( $post );
		remove_filter( 'query', $count_it );
		$this->assertLessThanOrEqual( 14, $count );
	}

	public function test_pairs_are_stored_and_removed() {
		$post = $this->post( 'Red fox', 'A red fox crossed the road.' );
		$this->indexer()->index( $post );
		$this->assertSame( 1, $this->rowcount( 'pairs', 'post_id = ' . $post->ID . ' AND pair = ' . Pairs::hash( 'red', 'fox' ) ) );
		$this->assertTrue( $this->indexer()->remove( $post->ID ) );
		$this->assertSame( 0, $this->rowcount( 'pairs', 'post_id = ' . $post->ID ) );
	}

	public function test_phrases_off_writes_no_pairs_and_clearing_keeps_postings() {
		$kept = $this->post( 'Red fox', 'A red fox crossed the road.' );
		$this->indexer()->index( $kept );
		$this->assertSame( 1, $this->rowcount( 'pairs', 'post_id = ' . $kept->ID . ' AND pair = ' . Pairs::hash( 'red', 'fox' ) ) );
		$docs     = $this->rowcount( 'docs' );
		$postings = $this->rowcount( 'postings' );
		Settings::update( array( 'phrases' => false ) );
		try {
			Pairs::clear();
			$this->assertSame( 0, $this->rowcount( 'pairs' ) );
			$this->assertSame( $docs, $this->rowcount( 'docs' ) );
			$this->assertSame( $postings, $this->rowcount( 'postings' ) );
			$other = $this->post( 'Blue fox', 'A blue fox crossed the road.' );
			$this->indexer()->index( $other );
			$this->assertSame( 0, $this->rowcount( 'pairs' ) );
		} finally {
			Settings::update( array( 'phrases' => true ) );
		}
	}

	public function test_pairs_are_capped_at_3000() {
		$words = array();
		for ( $i = 0; $i < 1800; $i++ ) {
			$words[] = 'w' . $i . 'x';
		}
		// 1,800 different words in a row: 1,799 pairs; repeat shifted by one for 3,500 different pairs.
		$text = implode( ' ', $words ) . ' ' . implode( ' ', array_reverse( $words ) );
		$post = $this->post( 'Many', $text );
		$this->indexer()->index( $post );
		$this->assertSame( 3000, $this->rowcount( 'pairs', 'post_id = ' . $post->ID ) );
	}

	public function test_evicted_post_loses_its_pairs() {
		$b = $this->post( 'Beta fox' );
		$c = $this->post( 'Gamma fox' );
		add_filter( 'perfsearch_max_posts', fn() => 1 );
		$this->indexer()->index( $b );
		$this->indexer()->index( $c );
		$this->assertSame( 0, $this->rowcount( 'pairs', 'post_id = ' . $b->ID ) );
		$this->assertSame( 1, $this->rowcount( 'pairs', 'post_id = ' . $c->ID ) );
	}

	public function test_failed_pairs_insert_keeps_earlier_pairs() {
		$post = $this->post( 'Red fox' );
		$this->indexer()->index( $post );
		wp_update_post( array( 'ID' => $post->ID, 'post_title' => 'Blue whale' ) );
		$fail = fn( $sql ) => 0 === strpos( $sql, 'INSERT INTO ' . Tables::name( 'pairs' ) ) ? 'INSERT INTO nowhere_at_all VALUES (1)' : $sql;
		add_filter( 'query', $fail );
		ob_start();
		$result = $this->indexer()->index( get_post( $post->ID ) );
		ob_get_clean();
		remove_filter( 'query', $fail );
		$this->assertWPError( $result );
		$this->assertSame( 1, $this->rowcount( 'pairs', 'post_id = ' . $post->ID . ' AND pair = ' . Pairs::hash( 'red', 'fox' ) ) );
		$this->assertSame( 0, $this->rowcount( 'pairs', 'post_id = ' . $post->ID . ' AND pair = ' . Pairs::hash( 'blue', 'whale' ) ) );
	}

	public function test_post_cap() {
		$a = $this->post( 'Alpha' );
		$b = $this->post( 'Beta' );
		$c = $this->post( 'Gamma' );
		$d = $this->post( 'Delta' );
		add_filter( 'perfsearch_max_posts', fn() => 2 );
		$this->indexer()->index( $b );
		$this->indexer()->index( $c );
		$this->assertSame( 2, $this->rowcount( 'docs' ) );
		$result = $this->indexer()->index( $a );
		$this->assertFalse( $result['indexed'] );
		$this->assertSame( 0, $this->rowcount( 'docs', 'post_id = ' . $a->ID ) );
		$this->assertSame( 1, $this->rowcount( 'docs', 'post_id = ' . $b->ID ) );
		$this->assertSame( 1, $this->rowcount( 'docs', 'post_id = ' . $c->ID ) );
		$this->assertSame( 2, $this->rowcount( 'docs' ) );
		$this->assertTrue( $this->indexer()->index( $d )['indexed'] );
		$this->assertSame( 0, $this->rowcount( 'docs', 'post_id = ' . $b->ID ) );
		$this->assertSame( 0, $this->rowcount( 'postings', 'post_id = ' . $b->ID ) );
		$this->assertSame( 1, $this->rowcount( 'docs', 'post_id = ' . $c->ID ) );
		$this->assertSame( 1, $this->rowcount( 'docs', 'post_id = ' . $d->ID ) );
		$this->assertSame( 2, $this->rowcount( 'docs' ) );
	}

	public function test_term_cap() {
		global $wpdb;
		$this->indexer()->index( $this->post( 'Alpha' ) );
		$before = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'terms' ) );
		add_filter( 'perfsearch_max_terms', fn() => $before + 2 );
		// Title order: zebra and yak fit; xylo, quill and vole are left out.
		$post   = $this->post( 'Zebra yak xylo quill vole' );
		$result = $this->indexer()->index( $post );
		$this->assertTrue( $result['indexed'] );
		$this->assertTrue( $result['terms_full'] );
		$this->assertSame( $before + 2, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'terms' ) ) );
		$this->assertNotNull( $this->term( 'zebra' ) );
		$this->assertNotNull( $this->term( 'yak' ) );
		$this->assertNull( $this->term( 'xylo' ) );
		$this->assertNull( $this->term( 'quill' ) );
		$this->assertNull( $this->term( 'vole' ) );
		$this->assertSame( 2, $this->rowcount( 'postings', 'post_id = ' . $post->ID ) );
		$this->assertSame(
			0,
			$this->rowcount( 'postings', 'post_id = ' . $post->ID . ' AND term_id NOT IN (SELECT term_id FROM ' . Tables::name( 'terms' ) . ')' )
		);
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
		// WordPress refuses to create a post with no title, content or excerpt, so empty the row afterwards.
		$post = $this->post( 'Temporary', 'Temporary text' );
		$wpdb->update( $wpdb->posts, array( 'post_title' => '', 'post_content' => '' ), array( 'ID' => $post->ID ) );
		clean_post_cache( $post->ID );
		$post = get_post( $post->ID );
		$this->assertSame( '', $post->post_title . $post->post_content . $post->post_excerpt );
		$this->assertTrue( $this->indexer()->index( $post )['indexed'] );
		$this->assertSame( 1, $this->rowcount( 'docs', 'post_id = ' . $post->ID ) );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT len FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = ' . $post->ID ) );
		$this->assertSame( 0, $this->rowcount( 'postings', 'post_id = ' . $post->ID ) );
	}

	/**
	 * Depends on Tokenizer::MIN_LENGTH: one-letter words are dropped, so this post has no words. If the minimum
	 * changes, the assertion below fails and this test needs a new one-letter example.
	 */
	public function test_one_letter_words_are_dropped_by_minimum_length() {
		global $wpdb;
		$this->assertLessThan( Tokenizer::MIN_LENGTH, mb_strlen( 'a', 'UTF-8' ) );
		$post = $this->post( 'a', 'b' );
		$this->assertTrue( $this->indexer()->index( $post )['indexed'] );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT len FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = ' . $post->ID ) );
		$this->assertSame( 0, $this->rowcount( 'postings', 'post_id = ' . $post->ID ) );
	}

	public function test_post_language_is_stored() {
		global $wpdb;
		$post = $this->post( 'Bonjour', 'Un texte' );
		$lang = static fn() => 'fr';
		add_filter( 'perfsearch_post_language', $lang );
		$this->indexer()->index( $post );
		$this->assertSame( 'fr', $wpdb->get_var( 'SELECT lang FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = ' . $post->ID ) );
		remove_filter( 'perfsearch_post_language', $lang );
		$long = static fn() => str_repeat( 'a', 25 );
		add_filter( 'perfsearch_post_language', $long );
		$this->indexer()->index( $post );
		$this->assertSame( 'x', $wpdb->get_var( 'SELECT CONCAT( \'x\', lang ) FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = ' . $post->ID ) );
		remove_filter( 'perfsearch_post_language', $long );
		$this->indexer()->index( $post );
		$this->assertSame( 'x', $wpdb->get_var( 'SELECT CONCAT( \'x\', lang ) FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = ' . $post->ID ) );
	}

	public function test_comment_words_go_to_tf_comments_with_length_one() {
		global $wpdb;
		update_option( 'perfsearch_settings', array( 'comments' => true ) );
		$post = $this->post( 'Plain' );
		self::factory()->comment->create( array( 'comment_post_ID' => $post->ID, 'comment_content' => 'quokka quokka wombat' ) );
		$this->indexer()->index( $post );
		$tf = (int) $wpdb->get_var( 'SELECT p.tf_comments FROM ' . Tables::name( 'postings' ) . ' p JOIN ' . Tables::name( 'terms' ) . " t ON t.term_id = p.term_id WHERE t.term = 'quokka'" );
		$this->assertSame( 2, $tf );
		$this->assertSame( 8, (int) $wpdb->get_var( 'SELECT len FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = ' . (int) $post->ID ) );
	}

	/**
	 * SPEC §12 v0.2 edge case: a post whose only text is an approved comment. It is indexed through the
	 * comments field only when the setting is on; with it off, the post has no words and no postings.
	 */
	public function test_comment_only_post_is_indexed_through_comments_only_when_on() {
		global $wpdb;
		$post = $this->post( 'Temporary', 'Temporary text' );
		$wpdb->update( $wpdb->posts, array( 'post_title' => '', 'post_content' => '' ), array( 'ID' => $post->ID ) );
		clean_post_cache( $post->ID );
		$post = get_post( $post->ID );
		self::factory()->comment->create( array( 'comment_post_ID' => $post->ID, 'comment_content' => 'Marjoram tips', 'comment_approved' => 1 ) );

		update_option( 'perfsearch_settings', array( 'comments' => false ) );
		$this->assertTrue( $this->indexer()->index( $post )['indexed'] );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT len FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = ' . $post->ID ) );
		$this->assertSame( 0, $this->rowcount( 'postings', 'post_id = ' . $post->ID ) );
		$this->assertSame( array(), $this->found_ids( 'marjoram' ) );

		update_option( 'perfsearch_settings', array( 'comments' => true ) );
		$this->assertTrue( $this->indexer()->index( $post )['indexed'] );
		$this->assertSame( array( $post->ID ), $this->found_ids( 'marjoram' ) );
		$tf = $wpdb->get_row( 'SELECT p.tf_title, p.tf_excerpt, p.tf_terms, p.tf_content, p.tf_comments FROM ' . Tables::name( 'postings' ) . ' p JOIN ' . Tables::name( 'terms' ) . " t ON t.term_id = p.term_id WHERE t.term = 'marjoram' AND p.post_id = " . $post->ID, ARRAY_A );
		$this->assertSame( array( '0', '0', '0', '0', '1' ), array_values( $tf ) );
	}

	/**
	 * Post IDs the Searcher finds for a text, over the covered types.
	 *
	 * @param string $text The text.
	 * @return int[]
	 */
	private function found_ids( string $text ): array {
		global $wpdb;
		$state  = array(
			'docs'      => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) ),
			'total_len' => (int) $wpdb->get_var( 'SELECT SUM(len) FROM ' . Tables::name( 'docs' ) ),
			'types'     => array( 'post' ),
		);
		$result = Searcher::search( $text, array( 'post' ), $state );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return array_map( fn( $r ) => (int) $r['id'], $result['rows'] );
	}
}
