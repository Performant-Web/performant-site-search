<?php
/**
 * Covers SearchLog: F5 counts.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB

use Performant\SiteSearch\SearchLog;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class SearchLogTest extends WP_UnitTestCase {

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

	private function rows(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . Tables::name( 'log' ) . ' ORDER BY query', ARRAY_A );
	}

	private function insert( string $day, string $text, int $searches, int $zero = 0 ): void {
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

	public function test_enabled_follows_the_setting() {
		$this->assertFalse( SearchLog::enabled() );
		update_option( 'perfsearch_settings', array( 'log' => true ) );
		$this->assertTrue( SearchLog::enabled() );
	}

	public function test_words_are_folded_into_one_row() {
		SearchLog::record( 'Sourdough bread', false );
		SearchLog::record( 'Sourdough bread', false );
		SearchLog::record( 'sourdough  BREAD', false );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'sourdough bread', $rows[0]['query'] );
		$this->assertSame( '3', $rows[0]['searches'] );
		$this->assertSame( '0', $rows[0]['zero'] );
		$this->assertSame( gmdate( 'Y-m-d' ), $rows[0]['day'] );
	}

	public function test_zero_is_counted_and_listed() {
		SearchLog::record( 'bred', true );
		$rows = $this->rows();
		$this->assertSame( '1', $rows[0]['searches'] );
		$this->assertSame( '1', $rows[0]['zero'] );
		$top = SearchLog::top( 30, 'zero' );
		$this->assertSame( 'bred', $top[0]['query'] );
		$this->assertSame( 1, $top[0]['count'] );
	}

	public function test_texts_not_recorded() {
		$this->assertNull( SearchLog::recorded_text( 'jane@example.com' ) );
		$this->assertNull( SearchLog::recorded_text( 'call 416 555 0199' ) );
		$this->assertNull( SearchLog::recorded_text( '٤١٦ ٥٥٥ ٠١٩٩' ) );
		$long = implode( ' ', array( str_repeat( 'a', 40 ), str_repeat( 'b', 40 ), 'cccccccccccccccccccc' ) );
		$this->assertSame( 102, mb_strlen( $long ) );
		$this->assertNull( SearchLog::recorded_text( $long ) );
		$this->assertNull( SearchLog::recorded_text( str_repeat( 'a', 40 ) . ' ' . str_repeat( 'b', 40 ) . ' ' . str_repeat( 'c', 15 ) . 'æææ' ) );
		$this->assertNull( SearchLog::recorded_text( 'a' ) );
		foreach ( array( 'jane@example.com', 'call 416 555 0199', $long ) as $text ) {
			SearchLog::record( $text, false );
		}
		$this->assertSame( array(), $this->rows() );
	}

	public function test_first_eight_different_words() {
		$this->assertSame( 'aa bb cc dd ee ff gg hh', SearchLog::recorded_text( 'aa bb aa cc dd ee ff gg hh ii' ) );
	}

	public function test_daily_cap() {
		add_filter( 'perfsearch_log_daily_cap', fn() => 3 );
		foreach ( array( 'aaa', 'bbb', 'ccc', 'ddd', 'bbb' ) as $text ) {
			SearchLog::record( $text, false );
		}
		$rows = $this->rows();
		$this->assertSame( array( 'aaa', 'bbb', 'ccc' ), array_column( $rows, 'query' ) );
		$this->assertSame( '2', $rows[1]['searches'] );
	}

	public function test_columns() {
		global $wpdb;
		$cols = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Tables::name( 'log' ) );
		$this->assertSame( array( 'day', 'query_hash', 'query', 'searches', 'zero' ), $cols );
	}

	public function test_clear() {
		SearchLog::record( 'sourdough', false );
		$this->assertNull( SearchLog::clear() );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_top_window_and_ties() {
		$this->insert( gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS ), 'inside', 2 );
		$this->insert( gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ), 'outside', 9 );
		$this->insert( gmdate( 'Y-m-d' ), 'beta', 1 );
		$this->insert( gmdate( 'Y-m-d' ), 'alpha', 1 );
		$top = SearchLog::top( 30, 'searches' );
		$this->assertSame( array( 'inside', 'alpha', 'beta' ), array_column( $top, 'query' ) );
		$this->assertSame( 2, $top[0]['count'] );
		$this->assertCount( 4, SearchLog::top( 90, 'searches' ) );
		$this->assertCount( 3, SearchLog::top( 5, 'searches' ) );
	}

	public function test_record_reports_a_missing_table() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'log' ) );
		$this->assertWPError( SearchLog::record( 'sourdough', false ) );
		$this->assertWPError( SearchLog::top( 30, 'searches' ) );
	}

	public function test_privacy_text_is_registered() {
		if ( ! class_exists( 'WP_Privacy_Policy_Content' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's hook.
		$this->assertNotFalse( has_action( 'admin_init', array( \Performant\SiteSearch\Lifecycle::class, 'add_privacy_text' ) ) );
		// WordPress accepts the text only in the admin once admin_init has run; running the whole hook would call home.
		$had_admin_init = isset( $GLOBALS['wp_actions']['admin_init'] );
		$was_admin_init = $GLOBALS['wp_actions']['admin_init'] ?? null;
		$was_screen     = $GLOBALS['current_screen'] ?? null;
		try {
			set_current_screen( 'dashboard' );
			$GLOBALS['wp_actions']['admin_init'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			\Performant\SiteSearch\Lifecycle::add_privacy_text();
			$found = array_column( \WP_Privacy_Policy_Content::get_suggested_policy_text(), 'plugin_name' );
			$this->assertContains( 'Performant Site Search', $found );
		} finally {
			if ( $had_admin_init ) {
				$GLOBALS['wp_actions']['admin_init'] = $was_admin_init; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			} else {
				unset( $GLOBALS['wp_actions']['admin_init'] );
			}
			$GLOBALS['current_screen'] = $was_screen; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}
}
