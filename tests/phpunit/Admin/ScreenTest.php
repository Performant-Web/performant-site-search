<?php
/**
 * Covers Admin\Screen (SPEC §8 F6).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests\Admin;

// phpcs:disable WordPress.DB, WordPress.WP.GlobalVariablesOverride, WordPress.Security

use Performant\SiteSearch\Admin\Screen;
use Performant\SiteSearch\Core\Jobs;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Rules;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/e2e/fixtures/search-lab.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/search/create.php';

/**
 * The page drawn with output buffering on the lab fixture.
 */
class ScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		// Creating tables commits the test's transaction, so a build another test scheduled (and committed) can still be pending.
		Jobs::unschedule_all();
		update_option( 'perfsearch_db_version', '1' );
		delete_option( State::OPTION );
		$ids     = perfsearch_lab_create_fixture();
		$indexer = new Indexer( 0, Extractor::skip_terms() );
		for ( $row = 1; $row <= 12; $row++ ) {
			$indexer->index( get_post( $ids[ $row ] ) );
		}
		global $wpdb;
		$this->set_state(
			array(
				'index'    => 'ready',
				'docs'     => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) ),
				'types'    => Extractor::indexed_types(),
				'built_at' => time() - 100,
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'settings_page_performant-site-search' );
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		unset( $_GET['tab'], $_POST['_wpnonce'], $_REQUEST['_wpnonce'] );
		delete_option( 'perfsearch_settings' );
		Tables::drop_all();
		parent::tear_down();
	}

	private function set_state( array $changes ): void {
		State::write(
			static function () use ( $changes ) {
				return $changes;
			}
		);
	}

	private function visit(): string {
		Screen::visit();
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	public function test_menu_has_one_new_entry_for_an_administrator() {
		global $submenu;
		$submenu['options-general.php'] = array();
		Screen::menu();
		$this->assertCount( 1, $submenu['options-general.php'] );
		$this->assertSame( 'Site Search', $submenu['options-general.php'][0][0] );
	}

	public function test_a_subscriber_gets_no_entry() {
		global $submenu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$submenu['options-general.php'] = array();
		Screen::menu();
		$this->assertFalse( current_user_can( 'manage_options' ) );
		$this->assertEmpty( $submenu['options-general.php'] );
	}

	public function test_overview_shows_counts_tables_and_the_green_line() {
		$html = $this->visit();
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertMatchesRegularExpression( '/Posts indexed<\/th><td data-perfsearch-count="docs">12</', $html );
		foreach ( Tables::INDEX as $short ) {
			$this->assertStringContainsString( Tables::name( $short ), $html );
		}
		$this->assertStringContainsString( 'Posts waiting', $html );
	}

	/**
	 * A site that is set up is not set up again by a screen visit: no new build request, no queue row.
	 * (A single site without the option is set up on a visit; that is intended, SPEC §11.)
	 */
	public function test_a_set_up_site_is_not_set_up_again_on_a_visit() {
		$state = State::get();
		$docs  = $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'queue' ) );
		$this->visit();
		$this->visit();
		$after = State::get();
		$this->assertSame( $state['index'], $after['index'] );
		$this->assertSame( $state['build_id'], $after['build_id'] );
		$this->assertSame( $docs, $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'queue' ) ) );
		$this->assertFalse( wp_next_scheduled( 'perfsearch_job_build' ) );
	}

	public function test_the_rules_tab_is_drawn_and_listed_after_ranking() {
		$_GET['tab'] = 'rules';
		$html        = $this->visit();
		$this->assertStringContainsString( 'name="action" value="perfsearch_rules"', $html );
		$this->assertMatchesRegularExpression( '/Overview.*Searches.*Settings.*Ranking.*Rules/s', $html );
	}

	public function test_cancel_only_while_building() {
		$this->assertStringNotContainsString( 'data-perfsearch-action="cancel"', $this->visit() );
		$this->set_state(
			array(
				'index'              => 'building',
				'build_requested_at' => time(),
			)
		);
		$html = $this->visit();
		$this->assertStringContainsString( 'data-perfsearch-action="cancel"', $html );
		$this->assertStringContainsString( '<p hidden data-perfsearch-buttons>', $html );
	}

	public function test_script_loads_on_our_page_only_with_wp_api_fetch() {
		Screen::enqueue( 'index.php' );
		Screen::enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( 'perfsearch-admin', 'enqueued' ) );
		Screen::enqueue( 'settings_page_performant-site-search' );
		$this->assertTrue( wp_script_is( 'perfsearch-admin', 'enqueued' ) );
		$this->assertContains( 'wp-api-fetch', wp_scripts()->registered['perfsearch-admin']->deps );
		wp_dequeue_script( 'perfsearch-admin' );
	}

	public function test_script_is_at_most_5_kb_gzipped() {
		$script = (string) file_get_contents( dirname( __DIR__, 3 ) . '/assets/admin.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertLessThanOrEqual( 5120, strlen( gzencode( $script, 9 ) ) );
	}

	public function test_page_has_one_polite_live_region_and_the_test_form() {
		$html = $this->visit();
		$this->assertSame( 1, substr_count( $html, 'aria-live="polite"' ) );
		$this->assertStringContainsString( 'data-perfsearch-test', $html );
	}

	public function test_unknown_tab_is_the_overview() {
		$_GET['tab'] = 'nonsense';
		$this->assertSame( 'overview', Screen::current_tab() );
		$_GET['tab'] = 'settings';
		$this->assertSame( 'settings', Screen::current_tab() );
		$_GET['tab'] = 'rules';
		$this->assertSame( 'rules', Screen::current_tab() );
	}

	public function test_a_missing_index_table_is_created_and_stops_the_state() {
		\Performant\SiteSearch\Lab\Lab::drop( 'postings' );
		$html = $this->visit();
		$this->assertSame( array(), Tables::missing() );
		$state = State::get();
		$this->assertSame( 'stopped', $state['index'] );
		$this->assertSame( 'table_missing', $state['stopped_by'] );
		$this->assertStringContainsString( 'data-perfsearch-notice="table_missing"', $html );
		$this->assertStringContainsString( 'notice-error', $html );
	}

	public function test_a_missing_rules_table_shows_amber_once() {
		$this->set_state( array( 'rules_missing' => true ) );
		\Performant\SiteSearch\Lab\Lab::drop( 'rules' );
		$html = $this->visit();
		$this->assertSame( array(), Tables::missing() );
		$this->assertStringContainsString( 'data-perfsearch-notice="rules_missing"', $html );
		$this->assertSame( 'ready', State::get()['index'] );
		$this->assertFalse( State::get()['rules_missing'] );
		$this->assertStringNotContainsString( 'rules_missing', $this->visit() );
	}

	public function test_a_missing_log_shows_amber_once() {
		$this->set_state( array( 'log_missing' => true ) );
		\Performant\SiteSearch\Lab\Lab::drop( 'log' );
		$html = $this->visit();
		$this->assertStringContainsString( 'data-perfsearch-notice="log_missing"', $html );
		$this->assertSame( 'ready', State::get()['index'] );
		$this->assertFalse( State::get()['log_missing'] );
		$this->assertStringContainsString( 'notice-success', $this->visit() );
	}

	public function test_failing_creation_draws_the_first_red_line() {
		\Performant\SiteSearch\Lab\Lab::drop( 'queue' );
		add_filter(
			'query',
			static function ( $sql ) {
				return false !== stripos( $sql, 'CREATE TABLE' ) ? 'CREATE TABLE' : $sql;
			}
		);
		$html = $this->visit();
		$this->assertStringContainsString( 'data-perfsearch-notice="tables_failed"', $html );
		$this->assertStringContainsString( 'could not be created', $html );
	}

	public function test_overview_stays_within_the_query_budget() {
		$count = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$count ) {
				if ( false !== strpos( $sql, 'perfsearch' ) ) {
					++$count;
				}
				return $sql;
			}
		);
		$this->visit();
		$this->assertLessThanOrEqual( 12, $count );
	}

	/**
	 * SPEC §10 "any tab": the Rules tab counts with data in it, so one synonym group and one redirect are saved first.
	 */
	public function test_every_tab_has_the_diagnostics_textarea_within_the_budget() {
		Rules::save(
			array(
				'synonyms'  => array( 'car, automobile' ),
				'redirects' => array( 'opening hours → /contact/' ),
			)
		);
		foreach ( array( 'overview', 'searches', 'settings', 'ranking', 'rules' ) as $tab ) {
			$_GET['tab'] = $tab;
			$count       = 0;
			remove_all_filters( 'query' );
			add_filter(
				'query',
				static function ( $sql ) use ( &$count ) {
					if ( false !== strpos( $sql, 'perfsearch' ) ) {
						++$count;
					}
					return $sql;
				}
			);
			$html = $this->visit();
			$this->assertMatchesRegularExpression( '/<label for="perfsearch-diagnostics"[^>]*>Diagnostics<\/label><textarea id="perfsearch-diagnostics"[^>]* readonly>/', $html, $tab );
			$this->assertStringContainsString( 'data-perfsearch-action="copy-diagnostics"', $html );
			$this->assertLessThanOrEqual( 12, $count, $tab );
		}
	}

	private function post( array $post ): string {
		$_POST['_wpnonce']    = wp_create_nonce( 'perfsearch_settings' );
		$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
		Screen::process( $post );
		$_GET['tab'] = 'settings';
		return $this->visit();
	}

	private function without_pages(): array {
		return array( 'post_types' => array_values( array_diff( Extractor::eligible_types(), array( 'page' ) ) ) );
	}

	public function test_settings_tab_ticks_every_eligible_type() {
		$_GET['tab'] = 'settings';
		$html        = $this->visit();
		foreach ( Extractor::eligible_types() as $slug ) {
			$this->assertMatchesRegularExpression( '/value="' . $slug . '" checked/', $html );
		}
		$this->assertStringNotContainsString( 'value="attachment"', $html );
		$this->assertStringNotContainsString( 'value="lab_note"', $html );
		$this->assertStringContainsString( 'Search in', $html );
	}

	public function test_a_changed_search_in_asks_before_saving() {
		$html = $this->post( $this->without_pages() );
		$this->assertStringContainsString( 'Saving will rebuild the index.', $html );
		$this->assertStringContainsString( 'Save and rebuild', $html );
		$this->assertSame( Extractor::eligible_types(), Extractor::indexed_types() );
		$this->assertDoesNotMatchRegularExpression( '/value="page" checked/', $html );
	}

	public function test_confirming_saves_and_starts_a_build() {
		$html = $this->post( $this->without_pages() + array( 'confirm' => '1' ) );
		$this->assertNotContains( 'page', Extractor::indexed_types() );
		$this->assertSame( 'building', State::get()['index'] );
		$this->assertStringContainsString( 'Settings saved.', $html );
	}

	public function test_no_type_ticked_is_refused() {
		$html = $this->post( array( 'confirm' => '1' ) );
		$this->assertStringContainsString( 'Choose at least one content type to search.', $html );
		$this->assertStringContainsString( 'aria-invalid="true"', $html );
		$this->assertSame( Extractor::eligible_types(), Extractor::indexed_types() );
		$this->assertSame( 'ready', State::get()['index'] );
	}

	public function test_the_counts_offer_goes_after_either_answer() {
		$this->assertStringContainsString( 'Count searches', $this->visit() );
		$html = $this->post( array( 'offer' => 'dismiss' ) );
		$_GET = array();
		$this->assertStringNotContainsString( 'name="offer"', $this->visit() );
		$this->assertEmpty( \Performant\SiteSearch\Core\Settings::get()['log'] );
		delete_option( 'perfsearch_settings' );
		$this->post( array( 'offer' => 'count' ) );
		$_GET = array();
		$this->assertNotEmpty( \Performant\SiteSearch\Core\Settings::get()['log'] );
		$this->assertStringNotContainsString( 'name="offer"', $this->visit() );
	}

	public function test_a_bad_nonce_changes_nothing() {
		$_POST['_wpnonce']    = 'bad';
		$_REQUEST['_wpnonce'] = 'bad';
		$this->expectException( \WPDieException::class );
		try {
			Screen::process( $this->without_pages() + array( 'confirm' => '1' ) );
		} finally {
			$this->assertSame( Extractor::eligible_types(), Extractor::indexed_types() );
		}
	}

	public function test_a_subscriber_changes_nothing() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_POST['_wpnonce']    = wp_create_nonce( 'perfsearch_settings' );
		$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
		$this->expectException( \WPDieException::class );
		try {
			Screen::process( $this->without_pages() + array( 'confirm' => '1' ) );
		} finally {
			$this->assertSame( Extractor::eligible_types(), Extractor::indexed_types() );
		}
	}

	public function test_the_form_honours_the_capability_filter() {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		add_filter(
			'perfsearch_capability',
			static function () {
				return 'edit_others_posts';
			}
		);
		$_POST['_wpnonce']    = wp_create_nonce( 'perfsearch_settings' );
		$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
		try {
			Screen::process( array( 'offer' => 'count' ) );
		} finally {
			remove_all_filters( 'perfsearch_capability' );
		}
		$this->assertNotEmpty( \Performant\SiteSearch\Core\Settings::get()['log'] );
	}

	private function log_row( string $day, string $text, int $searches, int $zero = 0 ): void {
		global $wpdb;
		$wpdb->insert(
			Tables::name( 'log' ),
			array(
				'day'        => $day,
				'query_hash' => md5( $text ),
				'query'      => $text,
				'searches'   => $searches,
				'zero'       => $zero,
			)
		);
	}

	private function searches(): string {
		$_GET['tab'] = 'searches';
		return $this->visit();
	}

	public function test_searches_tab_states() {
		$html = $this->searches();
		$this->assertStringContainsString( 'Search counts are off. Switch them on to see what visitors look for and what they don&#039;t find.', $html );
		$this->assertStringContainsString( 'name="offer" value="count"', $html );

		$this->log_row( gmdate( 'Y-m-d' ), 'bred', 1, 1 );
		$html = $this->searches();
		$this->assertStringContainsString( 'Search counts are off. Nothing new is being counted.', $html );
		$this->assertStringContainsString( 'data-perfsearch-action="clear-log"', $html );

		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . Tables::name( 'log' ) );
		update_option( 'perfsearch_settings', array( 'log' => true ) );
		$this->assertStringContainsString( 'No searches counted yet.', $this->searches() );

		$this->set_state( array( 'index' => 'stopped' ) );
		$this->assertStringContainsString( 'Searches are only counted while this plugin&#039;s search is on.', $this->searches() );
	}

	public function test_searches_tab_lists_and_periods() {
		update_option( 'perfsearch_settings', array( 'log' => true ) );
		$today = gmdate( 'Y-m-d' );
		$this->log_row( $today, 'sourdough bread', 3 );
		$this->log_row( $today, 'bred', 1, 1 );
		$this->log_row( gmdate( 'Y-m-d', time() - 7 * DAY_IN_SECONDS ), 'old news', 2 );

		$html = $this->searches();
		$this->assertMatchesRegularExpression( '/Most searched.*sourdough bread.*bred.*Found nothing.*bred/s', $html );
		$this->assertStringContainsString( 'old news', $html );
		$this->assertStringContainsString( 'aria-current="page">Last 30 days', $html );

		$_GET['days'] = '7';
		$html         = $this->searches();
		unset( $_GET['days'] );
		$this->assertStringNotContainsString( 'old news', $html );
		$this->assertStringContainsString( 'aria-current="page">Last 7 days', $html );
	}
}
