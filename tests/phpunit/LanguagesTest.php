<?php
/**
 * Covers Languages: the cleaning of a language code (SPEC §8 F16).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

use Performant\SiteSearch\Languages;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class LanguagesTest extends WP_UnitTestCase {

	public function test_clean_keeps_good_codes() {
		foreach ( array( 'fr', 'pt-br', 'zh_hans', str_repeat( 'a', 20 ) ) as $code ) {
			$this->assertSame( $code, Languages::clean( $code ) );
		}
	}

	public function test_clean_empties_the_rest() {
		foreach ( array( 'FR', str_repeat( 'a', 21 ), str_repeat( 'a', 25 ), 'fr!', "fr\n", '', null, array( 'fr' ), 5 ) as $code ) {
			$this->assertSame( '', Languages::clean( $code ) );
		}
	}

	public function test_a_site_callback_after_polylang_wins() {
		Languages::register();
		add_filter( 'perfsearch_post_language', static fn() => 'de', 10, 2 );
		$post = self::factory()->post->create_and_get();
		$this->assertSame( 'de', Languages::for_post( $post ) );
	}

	public function test_without_polylang_no_language_is_given() {
		if ( function_exists( 'pll_get_post_language' ) ) {
			$this->markTestSkipped( 'Polylang is active; this case needs it inactive.' );
		}
		Languages::register();
		$post = self::factory()->post->create_and_get();
		$this->assertSame( '', Languages::for_post( $post ) );
	}

	public function test_polylang_gives_the_post_language() {
		if ( ! function_exists( 'pll_set_post_language' ) ) {
			$this->markTestSkipped( 'Polylang is not active.' );
		}
		Languages::register();
		$post = self::factory()->post->create_and_get();
		pll_set_post_language( $post->ID, 'fr' );
		$this->assertSame( 'fr', Languages::for_post( get_post( $post->ID ) ) );
	}

	public function test_polylang_post_without_a_language_is_eligible() {
		if ( ! function_exists( 'pll_set_post_language' ) ) {
			$this->markTestSkipped( 'Polylang is not active.' );
		}
		Languages::register();
		$post = self::factory()->post->create_and_get();
		wp_set_object_terms( $post->ID, array(), 'language' );
		$this->assertSame( '', Languages::polylang_post_language( '', $post ) );
	}
}
