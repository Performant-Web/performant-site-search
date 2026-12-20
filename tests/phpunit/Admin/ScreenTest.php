<?php
/**
 * Covers Admin\Screen and Admin\Overview (SPEC §8 F6).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests\Admin;

// phpcs:disable WordPress.DB, WordPress.WP.GlobalVariablesOverride

use Performant\SiteSearch\Admin\Screen;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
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
		unset( $_GET['tab'] );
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
}
