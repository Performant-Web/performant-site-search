<?php
/**
 * Covers Redirector (SPEC §8 F15).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.NamingConventions.PrefixAllGlobals

use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\QueryHook;
use Performant\SiteSearch\Redirector;
use Performant\SiteSearch\Rules;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_Query;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class RedirectorTest extends WP_UnitTestCase {

	/**
	 * Address given to wp_safe_redirect, status.
	 *
	 * @var array{0: string, 1: int}|null
	 */
	private $sent;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		update_option( 'perfsearch_db_version', 1 );
		delete_option( 'perfsearch_settings' );
		Redirector::reset();
		$this->sent = null;
		Rules::save( array( 'redirects' => array( 'opening hours → /contact/' ) ) );
		add_filter(
			'wp_redirect',
			function ( $location, $status ) {
				$this->sent = array( $location, $status );
				return false;
			},
			10,
			2
		);
	}

	public function tear_down() {
		remove_all_filters( 'wp_redirect' );
		set_current_screen( 'front' );
		Redirector::reset();
		Tables::drop_all();
		delete_option( 'perfsearch_db_version' );
		delete_option( 'perfsearch_settings' );
		parent::tear_down();
	}

	private function main( string $url ): WP_Query {
		$this->go_to( $url );
		return $GLOBALS['wp_query'];
	}

	public function test_a_matching_search_goes_to_the_address() {
		$query = $this->main( '/?s=Opening++HOURS' );
		$this->assertSame( home_url( '/contact/' ), Redirector::target( $query ) );
		Redirector::maybe_redirect();
		$this->assertSame( array( home_url( '/contact/' ), 302 ), $this->sent );
	}

	public function test_a_partial_match_goes_nowhere() {
		$this->assertNull( Redirector::target( $this->main( '/?s=opening' ) ) );
		Redirector::maybe_redirect();
		$this->assertNull( $this->sent );
	}

	public function test_page_two_admin_feed_and_secondary_queries_are_not_redirected() {
		$this->assertNull( Redirector::target( $this->main( '/?s=opening+hours&paged=2' ) ) );
		$this->assertNull( Redirector::target( $this->main( '/?s=opening+hours&feed=rss2' ) ) );
		$query = $this->main( '/?s=opening+hours' );
		set_current_screen( 'edit-post' );
		$this->assertNull( Redirector::target( $query ) );
		set_current_screen( 'front' );
		$this->assertNull( Redirector::target( new WP_Query( array( 's' => 'opening hours' ) ) ) );
	}

	public function test_an_administrator_is_redirected_too() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( home_url( '/contact/' ), Redirector::target( $this->main( '/?s=opening+hours' ) ) );
	}

	public function test_no_rule_reads_no_rules_table() {
		delete_option( 'perfsearch_settings' );
		Redirector::reset();
		wp_cache_flush();
		$seen = array();
		add_filter(
			'query',
			function ( $sql ) use ( &$seen ) {
				$seen[] = $sql;
				return $sql;
			}
		);
		$this->assertNull( Redirector::target( $this->main( '/?s=opening+hours' ) ) );
		$this->assertEmpty( preg_grep( '/perfsearch_rules/', $seen ) );
	}

	public function test_a_dropped_rules_table_is_no_redirect() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'rules' ) );
		$wpdb->suppress_errors( true );
		$this->assertNull( Redirector::target( $this->main( '/?s=opening+hours' ) ) );
		$wpdb->suppress_errors( false );
	}

	public function test_a_redirected_search_is_not_searched() {
		add_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		$seen = array();
		add_filter(
			'query',
			function ( $sql ) use ( &$seen ) {
				$seen[] = $sql;
				return $sql;
			}
		);
		$query = $this->main( '/?s=opening+hours' );
		remove_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		$this->assertSame( array( 0 ), $query->get( 'post__in' ) );
		$this->assertEmpty( preg_grep( '/perfsearch_(docs|postings|terms|trigrams|pairs|log)/', $seen ) );
		$this->assertEmpty( preg_grep( '/post_title LIKE/', $seen ) );
	}

	/**
	 * REST_REQUEST cannot be undefined, so this runs alone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_rest_search_is_not_redirected() {
		define( 'REST_REQUEST', true );
		$this->assertNull( Redirector::target( $this->main( '/?s=opening+hours' ) ) );
	}

	public function test_counts_on_a_redirected_search_add_no_row_and_an_unredirected_one_adds_one() {
		Settings::update( array( 'log' => true ) );
		State::write( fn() => array( 'index' => 'ready' ) );
		add_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		$this->main( '/?s=opening+hours' );
		$this->assertSame( 0, $this->log_rows() );
		$this->main( '/?s=gardening' );
		remove_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		$this->assertSame( 1, $this->log_rows() );
	}

	/**
	 * SPEC §10 v0.2: a redirected search costs one query of ours, the rules read, and then the redirect.
	 */
	public function test_a_redirected_search_reads_the_rules_once() {
		Redirector::reset();
		wp_cache_flush();
		$seen = array();
		add_filter(
			'query',
			function ( $sql ) use ( &$seen ) {
				$seen[] = $sql;
				return $sql;
			}
		);
		$target = Redirector::target( $this->main( '/?s=opening+hours' ) );
		$ours   = preg_grep( '/perfsearch_/', $seen );
		$this->assertSame( home_url( '/contact/' ), $target );
		$this->assertCount( 1, $ours );
		$this->assertStringContainsString( 'perfsearch_rules', reset( $ours ) );
	}

	public function test_a_redirect_happens_while_the_index_is_building() {
		State::write( fn() => array( 'index' => 'building' ) );
		$this->assertSame( home_url( '/contact/' ), Redirector::target( $this->main( '/?s=opening+hours' ) ) );
		Redirector::maybe_redirect();
		$this->assertSame( array( home_url( '/contact/' ), 302 ), $this->sent );
	}

	public function test_a_stored_address_on_a_host_that_no_longer_validates_is_no_redirect() {
		global $wpdb;
		// Written straight into the table, as after the site moved domain; Rules::save() would refuse it.
		$wpdb->update(
			Tables::name( 'rules' ),
			array( 'rule_value' => 'https://old-host.example/contact/' ),
			array(
				'kind'     => 1,
				'rule_key' => 'opening hours',
			)
		);
		$this->assertNull( Redirector::target( $this->main( '/?s=opening+hours' ) ) );
		Redirector::maybe_redirect();
		$this->assertNull( $this->sent );
	}

	/**
	 * SPEC §12 v0.2 edge case: a key that is a common word. Redirects are keyed on the typed words, so F4's
	 * common-word step (which only drops words from a search's results) does not stop the redirect.
	 */
	public function test_a_redirect_key_that_is_a_common_word_still_redirects() {
		global $wpdb;
		Rules::save( array( 'redirects' => array( 'the → /contact/' ) ) );
		Redirector::reset();
		$indexer = new Indexer( 0, Extractor::skip_terms() );
		for ( $i = 0; $i < 3; $i++ ) {
			$indexer->index(
				self::factory()->post->create_and_get(
					array(
						'post_title'   => 'Note ' . $i,
						'post_content' => 'the garden note',
					)
				)
			);
		}
		$indexer->index(
			self::factory()->post->create_and_get(
				array(
					'post_title'   => 'Other',
					'post_content' => 'a bakery note',
				)
			)
		);
		$docs = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) );
		$the  = (int) $wpdb->get_var( 'SELECT doc_count FROM ' . Tables::name( 'terms' ) . " WHERE term = 'the'" );
		$this->assertGreaterThan( $docs / 2, $the, 'the premise: "the" is common' );

		$this->assertSame( home_url( '/contact/' ), Redirector::target( $this->main( '/?s=the' ) ) );
		$this->assertNull( Redirector::target( $this->main( '/?s=the+bakery' ) ) );
	}

	private function log_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'log' ) );
	}
}
