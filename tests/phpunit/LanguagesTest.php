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
}
