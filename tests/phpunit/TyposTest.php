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

	public function test_distance_counts_characters() {
		$this->assertSame( 1, Typos::distance( 'sordough', 'sourdough' ) );
		$this->assertSame( 2, Typos::distance( 'bananna', 'bananas' ) );
		$this->assertSame( 1, Typos::distance( 'café', 'cafe' ) );
		$this->assertSame( 1, Typos::distance( 'привт', 'привет' ) );
		$this->assertSame( 0, Typos::distance( 'abc', 'abc' ) );
		$this->assertSame( 2, Typos::distance( 'sourdouhg', 'sourdough' ) );
	}

	public function test_distance_stops_early_above_max() {
		$this->assertSame( 3, Typos::distance( 'abcdefgh', 'zyxwvuts', 2 ) );
		$this->assertSame( 2, Typos::distance( 'bananna', 'bananas', 2 ) );
	}

	public function test_swaps_exchange_neighbours_after_the_first_letter() {
		$this->assertSame( array( 'berad', 'braed', 'breda' ), Typos::swaps( 'bread' ) );
	}

	public function test_swaps_leave_out_no_op_and_short_words() {
		$this->assertSame( array( 'lteter', 'letetr', 'lettre' ), Typos::swaps( 'letter' ) );
		$this->assertSame( array(), Typos::swaps( 'ab' ) );
		$this->assertSame( array( 'acb' ), Typos::swaps( 'abc' ) );
	}
}
