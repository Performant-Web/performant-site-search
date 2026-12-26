<?php
/**
 * Tests for Pairs (SPEC §8 F8).
 *
 * @package Performant\SiteSearch
 */

use Performant\SiteSearch\Pairs;

/**
 * Pair hashes.
 *
 * @covers \Performant\SiteSearch\Pairs
 */
class PairsTest extends WP_UnitTestCase {

	public function test_hash_is_unsigned_crc32() {
		$this->assertSame( (int) sprintf( '%u', crc32( 'red fox' ) ), Pairs::hash( 'red', 'fox' ) );
		$this->assertGreaterThanOrEqual( 0, Pairs::hash( 'red', 'fox' ) );
	}

	public function test_phrase_has_k_minus_one_hashes_in_order() {
		$this->assertSame(
			array( Pairs::hash( 'red', 'fox' ), Pairs::hash( 'fox', 'scarf' ) ),
			Pairs::for_phrase( array( 'red', 'fox', 'scarf' ) )
		);
		$this->assertSame( array(), Pairs::for_phrase( array( 'red' ) ) );
	}

	public function test_no_pair_across_fields_and_only_kept_words() {
		$fields = array(
			'title'   => array( 'red', 'fox' ),
			'content' => array( 'blue', 'whale', 'red' ),
		);
		$this->assertSame(
			array( Pairs::hash( 'red', 'fox' ), Pairs::hash( 'blue', 'whale' ), Pairs::hash( 'whale', 'red' ) ),
			Pairs::for_fields( $fields, array( 'red', 'fox', 'blue', 'whale' ) )
		);
		$this->assertSame(
			array( Pairs::hash( 'red', 'fox' ) ),
			Pairs::for_fields( $fields, array( 'red', 'fox', 'blue' ) )
		);
	}

	public function test_keeps_the_first_3000_different_pairs() {
		$words = array();
		for ( $i = 0; $i < 3501; $i++ ) {
			$words[] = 'w' . $i;
		}
		$hashes = Pairs::for_fields( array( 'content' => $words ), $words );
		$this->assertCount( 3000, $hashes );
		$this->assertSame( Pairs::hash( 'w0', 'w1' ), $hashes[0] );
		$this->assertSame( Pairs::hash( 'w2999', 'w3000' ), $hashes[2999] );
	}
}
