<?php
/**
 * Covers Core\Settings (CORE C2, SPEC §9, §10).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

use Performant\SiteSearch\Core\Settings;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class SettingsTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( 'perfsearch_settings' );
		delete_option( 'perfsearch_keep_data' );
		delete_option( 'perfsearch_db_version' );
		parent::tear_down();
	}

	private function autoload( string $option ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) ); // phpcs:ignore WordPress.DB
	}

	public function test_defaults_run_no_query() {
		delete_option( 'perfsearch_settings' );
		Settings::get(); // The first read of a missing option may ask the database once; it is then remembered.
		$before = get_num_queries();
		$got    = Settings::get();
		$this->assertSame( $before, get_num_queries() );
		$this->assertSame(
			array(
				'post_types'          => null,
				'log'                 => false,
				'log_offer_dismissed' => false,
				'weights'             => array(
					'title'    => 5,
					'excerpt'  => 2,
					'terms'    => 2,
					'content'  => 1,
					'comments' => 1,
				),
				'comments'            => false,
				'phrases'             => true,
				'render'              => array(),
				'skip_meta'           => array(),
				'type_weights'        => array(),
				'recency'             => 'off',
				'synonyms'            => false,
				'redirects'           => false,
			),
			$got
		);
	}

	public function test_autoload_of_the_two_options() {
		Settings::update( array( 'log' => true, 'nope' => 1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		Settings::set_keep_data( true );
		$this->assertTrue( Settings::get()['log'] );
		$this->assertArrayNotHasKey( 'nope', Settings::get() );
		$this->assertTrue( Settings::keep_data() );
		$this->assertContains( $this->autoload( 'perfsearch_settings' ), array( 'on', 'yes', 'auto', 'auto-on' ) );
		$this->assertContains( $this->autoload( 'perfsearch_keep_data' ), array( 'off', 'no', 'auto-off' ) );
	}

	/**
	 * SPEC §10 (v0.2 autoload row) budgets 30 types with slugs of up to 12 characters. WordPress allows 20,
	 * but 30 twenty-character slugs plus their weights cannot fit under 2,000 bytes; keep the two in step.
	 */
	public function test_autoload_budget_with_thirty_types() {
		$slugs   = array();
		$weights = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$slug             = str_pad( 'type' . $i, 12, 'x' );
			$slugs[]          = $slug;
			$weights[ $slug ] = 9.9;
		}
		Settings::update(
			array(
				'post_types'   => $slugs,
				'type_weights' => $weights,
				'weights'      => array(
					'title'    => 20,
					'excerpt'  => 7,
					'terms'    => 3,
					'content'  => 4,
					'comments' => 9,
				),
				'recency'      => 'strong',
				'phrases'      => false,
			)
		);
		update_option( 'perfsearch_db_version', 1 );
		$bytes = strlen( maybe_serialize( get_option( 'perfsearch_settings' ) ) ) + strlen( maybe_serialize( get_option( 'perfsearch_db_version' ) ) );
		$this->assertLessThan( 2000, $bytes );
	}
}
