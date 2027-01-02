<?php
/**
 * Covers QueryHook: F3 on the lab fixture.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Ancestors;
use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Jobs\BuildJob;
use Performant\SiteSearch\Plugin;
use Performant\SiteSearch\QueryHook;
use Performant\SiteSearch\Rules;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_Query;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/search/create.php';

/**
 * Tests for the class of the same name.
 */
class QueryHookTest extends WP_UnitTestCase {

	/**
	 * Row => post ID.
	 *
	 * @var array<int, int>
	 */
	private $ids = array();

	/**
	 * Statements seen on our tables.
	 *
	 * @var string[]
	 */
	private $ours = array();

	/**
	 * Products a test made. The Indexer commits, so tear_down deletes them.
	 *
	 * @var int[]
	 */
	private $products = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		update_option( 'perfsearch_db_version', 1 );
		// Counts start off in every test: a setting left in the object cache by counts_on() would leak.
		delete_option( 'perfsearch_settings' );
		$this->ids = perfsearch_lab_create_fixture();
		global $wpdb;
		$indexer = new Indexer( 0, Extractor::skip_terms() );
		for ( $row = 1; $row <= 13; $row++ ) {
			$indexer->index( get_post( $this->ids[ $row ] ) );
		}
		$this->set_state( array() );
		add_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		add_filter( 'query', array( $this, 'watch' ) );
		$this->ours = array();
		delete_option( 'perfsearch_log' );
		Rules::reset();
		unset( $wpdb );
	}

	public function tear_down() {
		Ancestors::force_bbpress( null );
		foreach ( array( 'forum', 'topic', 'reply' ) as $type ) {
			unregister_post_type( $type );
		}
		global $wp_post_statuses;
		unset( $wp_post_statuses['closed'] );
		remove_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		remove_filter( 'query', array( $this, 'watch' ) );
		if ( $this->products ) {
			foreach ( $this->products as $id ) {
				wp_delete_post( $id, true );
			}
			$this->products = array();
			$this->shop_theme( false );
		}
		Tables::drop_all();
		delete_option( 'perfsearch_db_version' );
		delete_option( 'perfsearch_settings' );
		delete_option( State::OPTION );
		parent::tear_down();
	}

	/**
	 * Records statements on our tables.
	 *
	 * @param string $sql The statement.
	 */
	public function watch( $sql ) {
		global $wpdb;
		if ( false !== strpos( $sql, $wpdb->prefix . 'perfsearch_' ) || false !== strpos( $sql, State::OPTION ) ) {
			$this->ours[] = $sql;
		}
		return $sql;
	}

	/**
	 * Writes a ready state with the changes.
	 *
	 * @param array<string, mixed> $changes Changes.
	 */
	private function set_state( array $changes ): void {
		global $wpdb;
		$state = array_merge(
			State::defaults(),
			array(
				'index'     => 'ready',
				'docs'      => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) ),
				'total_len' => (int) $wpdb->get_var( 'SELECT SUM(len) FROM ' . Tables::name( 'docs' ) ),
				'types'     => array( 'post', 'page', 'lab_recipe' ),
			),
			$changes
		);
		update_option( State::OPTION, $state );
		wp_cache_delete( State::OPTION, 'options' );
	}

	/**
	 * Rows of the main query's posts.
	 *
	 * @param string $url The URL.
	 * @return int[]
	 */
	private function rows( string $url ): array {
		$this->go_to( $url );
		global $wp_query;
		$flip = array_flip( $this->ids );
		return array_map( fn( $p ) => $flip[ $p->ID ] ?? $p->post_title, $wp_query->posts );
	}

	public function test_handled_search() {
		$this->ours = array();
		$this->assertSame( array( 1, 3 ), $this->rows( '/?s=sourdough' ) );
		global $wp_query;
		$this->assertStringNotContainsString( 'post_title LIKE', $wp_query->request );
		$this->assertLessThanOrEqual( 5, count( $this->ours ) );
	}

	public function test_typo_search_is_handled() {
		add_filter( 'perfsearch_handle_query', '__return_true' );
		$this->assertSame( array( 1, 3 ), $this->rows( '/?s=sourdouhg' ) );
		remove_filter( 'perfsearch_handle_query', '__return_true' );
	}

	public function test_post_type_and_tag() {
		$this->assertSame( array( 3, 7 ), $this->rows( '/?s=bakery&post_type=page' ) );
		$rows = $this->rows( '/?s=bread&tag=baking' );
		sort( $rows );
		$this->assertSame( array( 1, 2 ), $rows );
	}

	public function test_left_out_word_is_handled() {
		$this->assertSame( array( 6 ), $this->rows( '/?s=-bread+soup' ) );
	}

	public function test_not_handled() {
		$this->ours = array();
		$this->go_to( '/?s=!!!' );
		global $wp_query;
		$this->assertEmpty( $wp_query->get( 'post__in' ) );
		$this->assertNotSame( 'post__in', $wp_query->get( 'orderby' ) );
		$this->assertStringNotContainsString( 'perfsearch_', $wp_query->request );
		$this->go_to( '/?s=a' );
		$this->assertEmpty( $wp_query->get( 'post__in' ) );
		$this->assertNotSame( 'post__in', $wp_query->get( 'orderby' ) );
		$this->assertStringContainsString( 'LIKE', $wp_query->request );
		$this->assertCount( 0, array_filter( $this->ours, fn( $s ) => false !== strpos( $s, 'perfsearch_terms' ) ) );
	}

	public function test_draft_not_found() {
		$this->assertSame( array(), $this->rows( '/?s=starter' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array(), $this->rows( '/?s=starter' ) );
	}

	public function test_filter_false() {
		add_filter( 'perfsearch_handle_query', '__return_false' );
		$this->ours = array();
		$this->rows( '/?s=sourdough' );
		$this->assertCount( 0, $this->ours );
	}

	public function test_secondary_query_with_filter() {
		add_filter( 'perfsearch_handle_query', '__return_true' );
		$q   = new WP_Query( array( 's' => 'sourdough' ) );
		$ids = wp_list_pluck( $q->posts, 'ID' );
		$this->assertSame( array( $this->ids[1], $this->ids[3] ), array_map( 'intval', $ids ) );
		$q = new WP_Query( array( 's' => '-bread soup' ) );
		$this->assertStringNotContainsString( 'LIKE', $q->request );
		$q = new WP_Query( array( 's' => '-bread' ) );
		$this->assertStringContainsString( 'LIKE', $q->request );
		$q = new WP_Query( array( 's' => '-"red fox"' ) );
		$this->assertStringContainsString( 'LIKE', $q->request );
		$q = new WP_Query( array( 's' => '-fox' ) );
		$this->assertStringContainsString( 'LIKE', $q->request );
	}

	public function test_secondary_query_not_handled_by_default() {
		$q = new WP_Query( array( 's' => 'sourdough' ) );
		$this->assertStringContainsString( 'LIKE', $q->request );
	}

	/**
	 * Records every statement the request runs, not only ours.
	 *
	 * @param callable $run Runs the request.
	 * @return string[] The statements.
	 */
	private function statements_of( callable $run ): array {
		$sql = array();
		$all = function ( $statement ) use ( &$sql ) {
			$sql[] = $statement;
			return $statement;
		};
		add_filter( 'query', $all );
		$run();
		remove_filter( 'query', $all );
		return $sql;
	}

	public function test_admin_search_is_not_handled() {
		set_current_screen( 'edit-post' );
		$this->ours = array();
		global $wp_the_query;
		$sql = $this->statements_of( fn() => $wp_the_query->query( array( 's' => 'sourdough', 'post_type' => 'post' ) ) );
		set_current_screen( 'front' );
		$this->assertEmpty( $wp_the_query->get( 'post__in' ) );
		$this->assertNotEmpty( preg_grep( '/post_title LIKE/', $sql ) );
		$this->assertCount( 0, $this->ours );
	}

	public function test_rest_search_is_not_handled() {
		$this->ours = array();
		$request    = new \WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_param( 'search', 'sourdough' );
		$sql = $this->statements_of( fn() => rest_do_request( $request ) );
		$this->assertNotEmpty( preg_grep( '/post_title LIKE/', $sql ) );
		$this->assertCount( 0, $this->ours );
	}

	public function test_max_results() {
		add_filter( 'perfsearch_max_results', fn() => 1 );
		$this->assertSame( array( 11 ), $this->rows( '/?s=flour&post_type=lab_recipe' ) );
	}

	public function test_type_not_in_state() {
		register_post_type( 'lab_tip', array( 'public' => true ) );
		$tip = self::factory()->post->create( array( 'post_type' => 'lab_tip', 'post_title' => 'sourdough tip' ) );
		$this->go_to( '/?s=sourdough&post_type=lab_tip' );
		global $wp_query;
		$this->assertStringContainsString( 'LIKE', $wp_query->request );
		$this->assertCount( 1, $wp_query->posts );
		$this->assertSame( array( 1, 3 ), $this->rows( '/?s=sourdough' ) );
		// The DDL in set_up() commits, so the rollback won't remove it.
		wp_delete_post( $tip, true );
		unregister_post_type( 'lab_tip' );
	}

	public function test_not_ready_reads_state_only() {
		foreach ( array( 'building', 'stopped' ) as $index ) {
			$this->set_state( array( 'index' => $index ) );
			$this->ours = array();
			$this->rows( '/?s=sourdough' );
			$this->assertCount( 1, $this->ours, $index );
		}
	}

	public function test_existing_post_in() {
		add_action(
			'pre_get_posts',
			function ( $q ) {
				$q->set( 'post__in', array( $this->ids[3], $this->ids[7] ) );
			},
			50
		);
		$this->assertSame( array( 3 ), $this->rows( '/?s=sourdough' ) );
	}

	public function test_missing_table_falls_back() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'postings' ) );
		ob_start();
		$rows   = $this->sorted( $this->rows( '/?s=sourdough' ) );
		$output = ob_get_clean();
		$this->assertSame( array( 1, 3 ), $rows );
		$this->assertSame( '', $output, 'No database error text may be printed.' );
		global $wp_query;
		$this->assertStringContainsString( 'LIKE', $wp_query->request );
		$state = State::get();
		$this->assertSame( 'stopped', $state['index'] );
		$this->assertSame( 'table_missing', $state['stopped_by'] );
		$events = Events::recent( 10, 'failure' );
		$this->assertCount( 1, $events );
		$this->assertSame( 'search', $events[0]['type'] );
		$this->assertSame( 'postings', $events[0]['data']['object'] );
	}

	/**
	 * Sorted rows.
	 *
	 * @param int[] $rows Rows.
	 * @return int[]
	 */
	private function sorted( array $rows ): array {
		sort( $rows );
		return $rows;
	}

	/**
	 * Makes the ranking statement fail.
	 */
	private function break_ranking(): void {
		add_filter(
			'query',
			function ( $sql ) {
				return false !== strpos( $sql, 'perfsearch_postings' ) ? 'SELECT broken FROM nowhere_perfsearch' : $sql;
			}
		);
	}

	public function test_failure_with_pairs_dropped_stops_the_index() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'pairs' ) );
		$this->break_ranking();
		$this->assertSame( array( 1, 3 ), $this->sorted( $this->rows( '/?s=sourdough' ) ) );
		$state = State::get();
		$this->assertSame( 'stopped', $state['index'] );
		$this->assertSame( 'table_missing', $state['stopped_by'] );
	}

	/**
	 * Rows WordPress finds for a search with our hook off, as the same row numbers rows() returns.
	 *
	 * @param string $s The "s" to search.
	 * @return int[]
	 */
	private function plain_rows( string $s ): array {
		remove_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		$query = new WP_Query( array( 's' => $s ) );
		add_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		$flip = array_flip( $this->ids );
		return $this->sorted( array_map( fn( $p ) => $flip[ (int) $p->ID ] ?? 0, $query->posts ) );
	}

	public function test_phrase_search_budget() {
		$this->rows( '/?s=%22sourdough+bread%22' );
		$this->ours = array();
		$this->assertNotEmpty( $this->rows( '/?s=%22sourdough+bread%22' ) );
		$this->assertLessThanOrEqual( 5, count( $this->ours ) );
		global $wp_query;
		$this->assertStringNotContainsString( 'post_title LIKE', $wp_query->request );
		$this->assertStringNotContainsString( 'post_excerpt LIKE', $wp_query->request );
		$this->assertStringNotContainsString( 'post_content LIKE', $wp_query->request );
		$this->assertLessThanOrEqual( $this->unquoted_statements(), count( $this->ours ) );
	}

	public function test_phrase_search_budget_with_counts_on() {
		$this->counts_on();
		$this->rows( '/?s=%22sourdough+bread%22' );
		$this->ours = array();
		$this->assertNotEmpty( $this->rows( '/?s=%22sourdough+bread%22' ) );
		$this->assertLessThanOrEqual( 6, count( $this->ours ) );
		$this->assertLessThanOrEqual( $this->unquoted_statements(), count( $this->ours ) );
	}

	/**
	 * Statements on our tables for the same words unquoted (warm request first).
	 * A phrase skips the typo and prefix lookups, so it may not run more than this.
	 * Saves and restores the phrase run's count so the caller can still read it.
	 *
	 * @return int
	 */
	private function unquoted_statements(): int {
		$phrase = $this->ours;
		$this->rows( '/?s=sourdough+bread' );
		$this->ours = array();
		$this->rows( '/?s=sourdough+bread' );
		$plain      = count( $this->ours );
		$this->ours = $phrase;
		return $plain;
	}

	public function test_failure_with_pairs_dropped_on_a_phrase_falls_back_to_wordpress() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'pairs' ) );
		$this->break_ranking();
		$expected = $this->plain_rows( '"sourdough bread"' );
		$this->assertNotEmpty( $expected );
		$this->assertSame( $expected, $this->sorted( $this->rows( '/?s=%22sourdough+bread%22' ) ) );
		$state = State::get();
		$this->assertSame( 'stopped', $state['index'] );
		$this->assertSame( 'table_missing', $state['stopped_by'] );
	}

	public function test_phrase_and_plain_search_share_one_count_row() {
		$this->counts_on();
		$this->rows( '/?s=%22red+fox%22' );
		$this->rows( '/?s=red+fox' );
		$rows = $this->log_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'red fox', $rows[0]['query'] );
		$this->assertSame( 2, (int) $rows[0]['searches'] );
	}

	public function test_failure_with_rules_dropped_leaves_the_index_ready() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'rules' ) );
		$this->break_ranking();
		$this->assertSame( array( 1, 3 ), $this->sorted( $this->rows( '/?s=sourdough' ) ) );
		$state = State::get();
		$this->assertSame( 'ready', $state['index'] );
		$this->assertSame( 1, $state['search_failures'] );
	}

	public function test_synonym_search_with_rules_dropped_is_quiet_and_sets_rules_missing() {
		global $wpdb;
		// The PHP error log is redirected to a temp file, so the test can read what a failed read would write there.
		// phpcs:disable WordPress.PHP.IniSet.Risky, WordPress.WP.AlternativeFunctions
		Rules::save( array( 'synonyms' => array( 'zorb, sourdough' ) ) );
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'rules' ) );
		$log          = tempnam( get_temp_dir(), 'perfsearch-log' );
		$previous_log = ini_get( 'error_log' );
		ini_set( 'error_log', $log );
		$shown = $wpdb->show_errors;
		$wpdb->show_errors();
		ob_start();
		$rows    = $this->sorted( $this->rows( '/?s=sourdough' ) );
		$printed = ob_get_clean();
		$wpdb->show_errors( $shown );
		ini_set( 'error_log', $previous_log );
		$logged = (string) file_get_contents( $log );
		unlink( $log );
		// phpcs:enable WordPress.PHP.IniSet.Risky, WordPress.WP.AlternativeFunctions
		$this->assertSame( array( 1, 3 ), $rows );
		$this->assertStringNotContainsString( 'database error', $printed );
		$this->assertStringNotContainsString( 'sourdough', $logged );
		$state = State::get();
		$this->assertTrue( $state['rules_missing'] );
		$this->assertSame( 'ready', $state['index'] );
		$this->assertSame( 0, $state['search_failures'] );
	}

	public function test_repeated_failures_stop_at_five() {
		$logged = count( Events::recent( 100, 'failure' ) );
		$this->break_ranking();
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertSame( array( 1, 3 ), $this->sorted( $this->rows( '/?s=sourdough' ) ) );
			$state = State::get();
			if ( $i < 5 ) {
				$this->assertSame( 'ready', $state['index'] );
				$this->assertSame( $i, $state['search_failures'] );
			}
		}
		$this->assertSame( 'stopped', $state['index'] );
		$this->assertSame( 'search_failed', $state['stopped_by'] );
		$this->assertCount( $logged + 1, Events::recent( 100, 'failure' ) );
		$this->assertStringNotContainsString( 'sourdough', wp_json_encode( $state['last_error'] ) );
	}

	public function test_success_clears_failures() {
		$this->set_state( array( 'search_failures' => 3 ) );
		$this->assertSame( array( 1, 3 ), $this->rows( '/?s=sourdough' ) );
		$this->assertSame( 0, State::get()['search_failures'] );
		$before     = State::get();
		$this->ours = array();
		$this->rows( '/?s=sourdough' );
		$this->assertSame( $before, State::get() );
		$this->assertCount( 0, array_filter( $this->ours, fn( $s ) => 0 === stripos( $s, 'UPDATE' ) ) );
	}

	public function test_failure_while_building_keeps_state() {
		add_filter(
			'query',
			function ( $sql ) {
				if ( false !== strpos( $sql, 'perfsearch_postings' ) ) {
					update_option( State::OPTION, array_merge( State::defaults(), array( 'index' => 'building' ) ) );
					return 'SELECT broken FROM nowhere_perfsearch';
				}
				return $sql;
			}
		);
		$this->rows( '/?s=sourdough' );
		$this->assertSame( 'building', State::get()['index'] );
	}

	/**
	 * Runs Plugin::boot() again, as a new request would.
	 */
	private function boot_again(): void {
		$booted = perfsearch_accessible( new \ReflectionProperty( Plugin::class, 'booted' ) );
		$booted->setValue( null, false );
		Plugin::boot();
	}

	public function test_boot_hooks_the_query_only_when_db_version_is_autoloaded() {
		$hook = array( QueryHook::class, 'handle' );
		remove_action( 'pre_get_posts', $hook, 100 );
		update_option( 'perfsearch_db_version', 1 );
		$this->boot_again();
		$this->assertSame( 100, has_action( 'pre_get_posts', $hook ) );

		remove_action( 'pre_get_posts', $hook, 100 );
		delete_option( 'perfsearch_db_version' );
		$this->boot_again();
		$this->assertFalse( has_action( 'pre_get_posts', $hook ) );
	}

	public function test_no_db_version_no_statements() {
		delete_option( 'perfsearch_db_version' );
		$this->ours = array();
		$this->rows( '/?s=sourdough' );
		$this->assertCount( 0, $this->ours );
	}

	/**
	 * Builds the six WooCommerce products of SPEC §15.3 and the index over them.
	 *
	 * @return array<string, int> Name => product ID.
	 */
	private function make_products(): array {
		if ( ! function_exists( 'wc_get_product' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		// A shop theme: without one WooCommerce gives products no archive, so a product search is
		// a plain search and WooCommerce doesn't sort it by price.
		$this->shop_theme( true );
		$ids = array();
		foreach ( array(
			'Bread knife'  => array( '25', 'visible' ),
			'Chef knife'   => array( '40', 'visible' ),
			'Paring knife' => array( '12', 'visible' ),
			'Hidden knife' => array( '30', 'hidden' ),
			'Shop knife'   => array( '31', 'catalog' ),
			'Bread tin'    => array( '8', 'visible' ),
		) as $name => $data ) {
			$product = new \WC_Product_Simple();
			$product->set_name( $name );
			$product->set_status( 'publish' );
			$product->set_regular_price( $data[0] );
			$product->set_catalog_visibility( $data[1] );
			$product->save();
			$ids[ $name ]     = $product->get_id();
			$this->products[] = $product->get_id();
		}
		BuildJob::request();
		BuildJob::run( microtime( true ) + 60 );
		wp_cache_delete( State::OPTION, 'options' );
		$this->assertSame( 'ready', State::get()['index'] );
		return $ids;
	}

	/**
	 * Turns WooCommerce theme support on or off, and registers products again to match.
	 *
	 * @param bool $on Whether the theme supports WooCommerce.
	 */
	private function shop_theme( bool $on ): void {
		if ( $on ) {
			add_theme_support( 'woocommerce' );
		} else {
			remove_theme_support( 'woocommerce' );
		}
		unregister_post_type( 'product' );
		\WC_Post_Types::register_post_types();
	}

	/**
	 * Titles of the main query's posts.
	 *
	 * @param string $url The URL.
	 * @return string[]
	 */
	private function titles( string $url ): array {
		$this->go_to( $url );
		global $wp_query;
		return wp_list_pluck( $wp_query->posts, 'post_title' );
	}

	public function test_product_search_keeps_the_price_order() {
		$this->make_products();
		$this->assertSame( array( 'Paring knife', 'Bread knife', 'Chef knife' ), $this->titles( '/?s=knife&post_type=product&orderby=price' ) );
		global $wp_query;
		$this->assertStringNotContainsString( 'post_title LIKE', $wp_query->request );
		$this->assertStringNotContainsString( 'post_excerpt LIKE', $wp_query->request );
		$this->assertStringNotContainsString( 'post_content LIKE', $wp_query->request );
	}

	public function test_product_search_without_a_sort_is_in_our_order() {
		$this->make_products();
		$titles = $this->titles( '/?s=bread+knife&post_type=product' );
		$this->assertSame( 'Bread knife', $titles[0] );
		global $wp_query;
		$this->assertSame( 'post__in', $wp_query->get( 'orderby' ) );
	}

	public function test_administrator_product_search_hides_what_the_shop_hides() {
		$this->make_products();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$titles = $this->titles( '/?s=knife&post_type=product' );
		$this->assertNotContains( 'Hidden knife', $titles );
		$this->assertNotContains( 'Shop knife', $titles );
		$this->assertCount( 3, $titles );
	}

	private function counts_on(): void {
		update_option( 'perfsearch_settings', array( 'log' => true ) );
	}

	private function log_rows(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . Tables::name( 'log' ), ARRAY_A );
	}

	public function test_synonym_search_records_the_typed_word_and_reads_rules_once() {
		$this->counts_on();
		$rules = Tables::name( 'rules' );
		$count = function () use ( $rules ) {
			return count(
				array_filter(
					$this->ours,
					function ( $sql ) use ( $rules ) {
						return false !== strpos( $sql, $rules );
					}
				)
			);
		};
		$this->rows( '/?s=zorb' );
		$this->assertSame( 0, $count() );
		Rules::save( array( 'synonyms' => array( 'zorb, sourdough' ) ) );
		$this->ours = array();
		$this->assertSame( array( 1, 3 ), $this->rows( '/?s=zorb' ) );
		$this->assertSame( 1, $count() );
		$this->assertArrayHasKey( 'zorb', wp_list_pluck( $this->log_rows(), 'zero', 'query' ) );
	}

	public function test_counts_off_records_nothing() {
		$this->rows( '/?s=sourdough' );
		$this->assertSame( array(), $this->log_rows() );
	}

	public function test_counts_on_records_a_visitor_search() {
		$this->counts_on();
		$this->rows( '/?s=sourdough' );
		$this->rows( '/?s=bred' );
		$rows = wp_list_pluck( $this->log_rows(), 'zero', 'query' );
		$this->assertArrayHasKey( 'sourdough', $rows );
		$this->assertArrayHasKey( 'bred', $rows );
	}

	public function test_counts_skip_admins_pages_feeds_and_secondary_queries() {
		$this->counts_on();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$this->rows( '/?s=sourdough' );
		wp_set_current_user( 0 );
		$this->rows( '/?s=sourdough&paged=2' );
		$this->rows( '/?s=sourdough&feed=rss2' );
		add_filter( 'perfsearch_handle_query', '__return_true' );
		new WP_Query( array( 's' => 'sourdough' ) );
		remove_filter( 'perfsearch_handle_query', '__return_true' );
		$this->assertSame( array(), $this->log_rows() );
	}

	public function test_failing_counts_statement_keeps_results() {
		$this->counts_on();
		add_filter(
			'query',
			function ( $sql ) {
				return false !== strpos( $sql, 'INSERT INTO ' . Tables::name( 'log' ) ) ? 'SELECT nope FROM nowhere' : $sql;
			}
		);
		$this->assertSame( array( 1, 3 ), $this->rows( '/?s=sourdough' ) );
		global $wp_query;
		$this->assertNotSame( array( 0 ), $wp_query->get( 'post__in' ) );
		$state = State::get();
		$this->assertSame( 0, $state['search_failures'] );
		$this->assertSame( 'ready', $state['index'] );
	}

	/**
	 * Makes the counts statement fail.
	 */
	private function break_counts(): void {
		add_filter(
			'query',
			function ( $sql ) {
				return false !== strpos( $sql, 'INSERT INTO ' . Tables::name( 'log' ) ) ? 'SELECT nope FROM nowhere' : $sql;
			}
		);
	}

	public function test_failed_count_logs_one_event_an_hour() {
		$this->counts_on();
		$logged = count( Events::recent( 100, 'failure' ) );
		$this->break_counts();
		$this->assertSame( array( 1, 3 ), $this->sorted( $this->rows( '/?s=sourdough' ) ) );
		$events = Events::recent( 100, 'failure' );
		$this->assertCount( $logged + 1, $events );
		$this->assertContains( 'search', array_column( $events, 'type' ) );
		$this->assertSame( array( 1, 3 ), $this->sorted( $this->rows( '/?s=sourdough' ) ) );
		$this->assertCount( $logged + 1, Events::recent( 100, 'failure' ) );
		$this->set_state( array( 'search_logged_at' => time() - QueryHook::LOG_EVERY - 1 ) );
		$this->assertSame( array( 1, 3 ), $this->sorted( $this->rows( '/?s=sourdough' ) ) );
		$this->assertCount( $logged + 2, Events::recent( 100, 'failure' ) );
	}

	public function test_missing_log_table_pauses_counting() {
		$this->counts_on();
		$logged = count( Events::recent( 100, 'failure' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'log' ) );
		$this->assertSame( array( 1, 3 ), $this->rows( '/?s=sourdough' ) );
		$state = State::get();
		$this->assertTrue( $state['log_missing'] );
		$this->assertSame( 'ready', $state['index'] );
		$events = Events::recent( 100, 'failure' );
		$this->assertCount( $logged + 1, $events );
		$this->assertContains( 'search', array_column( $events, 'type' ) );
		$this->ours = array();
		$this->rows( '/?s=sourdough' );
		foreach ( $this->ours as $sql ) {
			$this->assertStringNotContainsString( 'INSERT INTO ' . Tables::name( 'log' ), $sql );
		}
	}

	public function test_query_budget_with_counts_on() {
		$this->counts_on();
		$this->rows( '/?s=sourdough' );
		$this->ours = array();
		$this->rows( '/?s=sourdough' );
		$this->assertLessThanOrEqual( 6, count( $this->ours ) );
	}

	public function test_query_budget_with_counts_off() {
		$this->rows( '/?s=sourdough' );
		$this->ours = array();
		$this->rows( '/?s=sourdough' );
		$this->assertLessThanOrEqual( 5, count( $this->ours ) );
	}

	/**
	 * SPEC §10 v0.2: non-default weights and newer-first still fit the budget, and the posts table is never scanned.
	 */
	public function test_query_budget_with_weights() {
		$this->counts_on();
		$this->save_weights();
		$this->rows( '/?s=sourdough' );
		$this->ours = array();
		$titles     = $this->rows( '/?s=sourdough' );
		$this->assertNotEmpty( $titles );
		$this->assertLessThanOrEqual( 6, count( $this->ours ) );
		$this->assertStringNotContainsString( 'post_title LIKE', $GLOBALS['wp_query']->request );
		$this->assertStringNotContainsString( 'post_excerpt LIKE', $GLOBALS['wp_query']->request );
		$this->assertStringNotContainsString( 'post_content LIKE', $GLOBALS['wp_query']->request );
	}

	public function test_query_budget_with_weights_and_counts_off() {
		$this->save_weights();
		$this->rows( '/?s=sourdough' );
		$this->ours = array();
		$this->assertNotEmpty( $this->rows( '/?s=sourdough' ) );
		$this->assertLessThanOrEqual( 5, count( $this->ours ) );
	}

	/**
	 * Saves non-default weights: title 1, content 5, page type weight 2 and recency strong.
	 */
	private function save_weights(): void {
		Settings::update(
			array(
				'weights'      => array(
					'title'   => 1,
					'content' => 5,
				),
				'type_weights' => array( 'page' => 2.0 ),
				'recency'      => 'strong',
			)
		);
	}

	public function test_language_limits_a_handled_search() {
		$lang    = fn( $l, $post ) => $this->ids[8] === $post->ID ? 'fr' : ( $this->ids[3] === $post->ID ? 'en' : '' );
		add_filter( 'perfsearch_post_language', $lang, 10, 2 );
		$indexer = new Indexer( 0, Extractor::skip_terms() );
		foreach ( array( 3, 4, 8 ) as $row ) {
			$indexer->index( get_post( $this->ids[ $row ] ) );
		}
		remove_filter( 'perfsearch_post_language', $lang, 10 );
		$this->set_state( array() );

		$this->ours = array();
		add_filter( 'perfsearch_query_language', $fr = static fn() => 'fr' );
		$this->assertSame( array( 8 ), $this->rows( '/?s=hours' ) );
		$this->assertLessThanOrEqual( 6, count( $this->ours ) );
		global $wp_query;
		$this->assertStringNotContainsString( 'post_title LIKE', $wp_query->request );
		$this->assertSame( array( 7, 12 ), $this->rows( '/?s=bakery' ) );
		$this->assertSame( array( 4 ), $this->rows( '/?s=tomatoes' ) );
		remove_filter( 'perfsearch_query_language', $fr );
		$this->assertSame( array( 3, 7, 12 ), $this->rows( '/?s=bakery' ) );
	}

	private function bbpress_topic(): int {
		foreach ( array( 'forum', 'topic', 'reply' ) as $type ) {
			register_post_type( $type, array( 'public' => true, 'exclude_from_search' => true ) );
		}
		register_post_status( 'closed', array( 'public' => true ) );
		Ancestors::force_bbpress( true );
		$forum = self::factory()->post->create( array( 'post_type' => 'forum' ) );
		$topic = self::factory()->post->create(
			array(
				'post_type'   => 'topic',
				'post_status' => 'closed',
				'post_parent' => $forum,
				'post_title'  => 'Zymurgy closed topic',
			)
		);
		( new Indexer( 0, Extractor::skip_terms() ) )->index( get_post( $topic ) );
		$this->set_state( array( 'types' => array( 'post', 'page', 'lab_recipe', 'topic', 'reply' ) ) );
		return $topic;
	}

	public function test_a_closed_topic_is_found_with_bbpress() {
		$topic = $this->bbpress_topic();
		$this->go_to( '/?s=zymurgy' );
		global $wp_query;
		$this->assertSame( array( $topic ), wp_list_pluck( $wp_query->posts, 'ID' ) );
	}

	public function test_without_bbpress_the_status_stays_publish() {
		$this->go_to( '/?s=sourdough' );
		global $wp_query;
		$this->assertSame( 'publish', $wp_query->get( 'post_status' ) );
	}
}
