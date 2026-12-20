<?php
/**
 * Covers Typos::trigrams (SPEC §8 F4).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

use Performant\SiteSearch\Typos;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class TyposTest extends WP_UnitTestCase {

	public function test_bread() {
		$this->assertSame( array( '$br', 'bre', 'rea', 'ead', 'ad$' ), Typos::trigrams( 'bread' ) );
	}

	public function test_characters_not_bytes() {
		$grams = Typos::trigrams( 'café' );
		$this->assertCount( 4, $grams );
		$this->assertSame( 'fé$', end( $grams ) );
	}

	public function test_long_word_and_repeats() {
		$this->assertLessThanOrEqual( 40, count( Typos::trigrams( str_repeat( 'ab', 20 ) ) ) );
		$this->assertSame( array( '$aa', 'aaa', 'aa$' ), Typos::trigrams( 'aaaa' ) );
	}
}
