<?php
/**
 * Covers Admin\RulesTab and its form post (SPEC §8 F14, F15).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests\Admin;

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB, WordPress.WP.GlobalVariablesOverride, WordPress.Security, Generic.Formatting.MultipleStatementAlignment

use Performant\SiteSearch\Admin\Screen;
use Performant\SiteSearch\Rules;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

/**
 * The tab drawn with output buffering.
 */
class RulesTabTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		update_option( 'perfsearch_db_version', '1' );
		delete_option( 'perfsearch_settings' );
		State::write(
			static function () {
				return array( 'index' => 'ready' );
			}
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'settings_page_performant-site-search' );
		$_GET['tab'] = 'rules';
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		unset( $_GET['tab'], $_POST['_wpnonce'], $_REQUEST['_wpnonce'] );
		delete_option( 'perfsearch_settings' );
		Tables::drop_all();
		parent::tear_down();
	}

	private function visit(): string {
		Screen::visit();
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	private function post( array $post, string $nonce = 'perfsearch_rules' ): string {
		$_POST['_wpnonce']    = wp_create_nonce( $nonce );
		$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
		Screen::process_rules( $post );
		return $this->visit();
	}

	public function test_no_rules_draws_both_empty_lines() {
		$html = $this->visit();
		$this->assertStringContainsString( 'No synonyms yet.', $html );
		$this->assertStringContainsString( 'No redirects yet.', $html );
		$this->assertStringContainsString( 'Save changes', $html );
	}

	public function test_saved_rules_are_drawn_back() {
		$html = $this->post( array( 'synonyms' => 'car, automobile', 'redirects' => 'opening hours → /contact/' ) );
		$this->assertStringContainsString( 'Settings saved.', $html );
		$this->assertStringContainsString( 'car, automobile', $html );
		$this->assertStringContainsString( 'opening hours → /contact/', $html );
		$this->assertStringNotContainsString( 'No synonyms yet.', $html );
		$this->assertStringNotContainsString( 'No redirects yet.', $html );
	}

	public function test_a_bad_synonym_stores_nothing_and_keeps_the_text() {
		$html = $this->post( array( 'synonyms' => 'motor car, automobile', 'redirects' => '' ) );
		$this->assertStringContainsString( 'role="alert"', $html );
		$this->assertStringContainsString( 'A synonym is one word.', $html );
		$this->assertStringContainsString( 'Line 1', $html );
		$this->assertStringContainsString( 'motor car, automobile', $html );
		$this->assertStringContainsString( 'aria-invalid="true"', $html );
		$this->assertSame( array(), Rules::groups() );
	}

	public function test_a_foreign_redirect_marks_the_field() {
		$html = $this->post( array( 'synonyms' => '', 'redirects' => 'x → https://example.org/' ) );
		$this->assertStringContainsString( 'Use a page on this site.', $html );
		$this->assertMatchesRegularExpression( '/id="perfsearch-redirects"[^>]*aria-invalid="true"/', $html );
		$this->assertSame( array(), Rules::redirects() );
	}

	public function test_a_subscriber_or_a_bad_nonce_changes_nothing() {
		try {
			$this->post( array( 'synonyms' => 'car, automobile' ), 'other' );
			$this->fail( 'A bad nonce was not refused.' );
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		$this->assertSame( array(), Rules::groups() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		try {
			$this->post( array( 'synonyms' => 'car, automobile' ) );
			$this->fail( 'A subscriber was allowed.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertSame( array(), Rules::groups() );
	}
}
