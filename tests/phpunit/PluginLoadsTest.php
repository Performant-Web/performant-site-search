<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

use Performant\SiteSearch\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFSEARCH_VERSION' ) );
		$this->assertTrue( defined( 'PERFSEARCH_FILE' ) );
		$this->assertTrue( defined( 'PERFSEARCH_DIR' ) );
		$this->assertFileExists( PERFSEARCH_FILE );
	}

	public function test_version_constant_matches_the_header_and_the_readme() {
		$data = get_plugin_data( PERFSEARCH_FILE, false, false );
		$this->assertSame( $data['Version'], PERFSEARCH_VERSION );
		$this->assertStringContainsString( 'Stable tag: ' . PERFSEARCH_VERSION . "\n", (string) file_get_contents( PERFSEARCH_DIR . '/readme.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfsearch_loaded' ) );
	}
}
