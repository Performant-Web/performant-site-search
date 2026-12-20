<?php
/**
 * Covers Core\Admin (CORE C3).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests\Core;

// phpcs:disable WordPress.WP.GlobalVariablesOverride

use Performant\SiteSearch\Core\Admin;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class AdminTest extends WP_UnitTestCase {

	private function line( string $colour, array $actions = array() ): array {
		return array(
			'colour'  => $colour,
			'code'    => 'x',
			'text'    => 'A <b>line</b>',
			'actions' => $actions,
		);
	}

	public function test_header_colours_map_to_notice_classes() {
		$classes = array(
			'red'   => 'notice-error',
			'amber' => 'notice-warning',
			'green' => 'notice-success',
		);
		foreach ( $classes as $colour => $class ) {
			ob_start();
			Admin::header( $this->line( $colour ) );
			$html = ob_get_clean();
			$this->assertStringContainsString( $class, $html );
			$this->assertStringNotContainsString( 'is-dismissible', $html );
			$this->assertStringContainsString( 'data-perfsearch-notice="x"', $html );
		}
	}

	public function test_header_escapes_text_and_hides_buttons() {
		ob_start();
		Admin::header( $this->line( 'amber', array( 'build' ) ), array( 'build' => 'Build index' ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'A &lt;b&gt;line&lt;/b&gt;', $html );
		$this->assertStringContainsString( '<p hidden', $html );
		$this->assertStringContainsString( 'data-perfsearch-action="build">Build index', $html );
	}

	public function test_tabs_mark_the_current_one() {
		ob_start();
		Admin::tabs(
			array(
				'overview' => 'Overview',
				'settings' => 'Settings',
			),
			'settings'
		);
		$html = ob_get_clean();
		$this->assertStringContainsString( 'nav-tab-wrapper', $html );
		$this->assertSame( 1, substr_count( $html, 'nav-tab-active' ) );
		$this->assertMatchesRegularExpression( '/nav-tab nav-tab-active">Settings/', $html );
	}

	public function test_page_adds_one_entry_for_an_administrator_only() {
		global $submenu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$submenu['options-general.php'] = array();
		$hook                           = Admin::page( 'probe-page', 'Probe', '__return_true' );
		$this->assertNotEmpty( $hook );
		$this->assertCount( 1, $submenu['options-general.php'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( user_can( get_current_user_id(), \Performant\SiteSearch\Core\Rest::capability() ) );
		$this->assertEmpty( Admin::page( 'probe-two', 'Probe', '__return_true' ) );
	}
}
