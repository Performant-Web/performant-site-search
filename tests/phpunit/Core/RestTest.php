<?php
/**
 * Covers Core\Rest (CORE C4).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests\Core;

// Resetting core's REST server makes rest_api_init run again for each test.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals

use Performant\SiteSearch\Core\Rest;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class RestTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
		add_action( 'rest_api_init', array( $this, 'add_route' ) );
	}

	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null;
		remove_action( 'rest_api_init', array( $this, 'add_route' ) );
		remove_all_filters( 'perfsearch_capability' );
		parent::tear_down();
	}

	/**
	 * A route that tries to make itself public.
	 */
	public function add_route(): void {
		Rest::route(
			'/probe',
			array(
				'methods'             => 'GET',
				'callback'            => '__return_true',
				'permission_callback' => '__return_true',
			)
		);
	}

	private function status(): int {
		return rest_do_request( new WP_REST_Request( 'GET', '/performant-search/v1/probe' ) )->get_status();
	}

	public function test_capability_defaults_to_manage_options_and_filters() {
		$this->assertSame( 'manage_options', Rest::capability() );
		add_filter(
			'perfsearch_capability',
			function () {
				return 'edit_posts';
			}
		);
		$this->assertSame( 'edit_posts', Rest::capability() );
	}

	public function test_route_always_checks_the_capability() {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $this->status() );
	}

	public function test_error_shape() {
		$error = Rest::error( 'perfsearch_busy', 'Busy.', 409 );
		$this->assertSame( 'perfsearch_busy', $error->get_error_code() );
		$this->assertSame( 'Busy.', $error->get_error_message() );
		$this->assertSame( array( 'status' => 409 ), $error->get_error_data() );
	}
}
