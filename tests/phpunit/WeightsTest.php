<?php
/**
 * Covers Weights: the recency factor and validation (SPEC §8 F9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

use Performant\SiteSearch\Weights;
use WP_Error;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class WeightsTest extends WP_UnitTestCase {

	public function test_recency_factor() {
		$this->assertEqualsWithDelta( 1.25, Weights::recency_factor( 0, 'mild' ), 1e-9 );
		$this->assertEqualsWithDelta( 1.5, Weights::recency_factor( 0, 'strong' ), 1e-9 );
		$this->assertEqualsWithDelta( 1.125, Weights::recency_factor( 365, 'mild' ), 1e-9 );
		$this->assertEqualsWithDelta( 1.25, Weights::recency_factor( 365, 'strong' ), 1e-9 );
		$this->assertEqualsWithDelta( 1.0, Weights::recency_factor( 100, 'off' ), 1e-9 );
		$this->assertEqualsWithDelta( 1.25, Weights::recency_factor( -5, 'mild' ), 1e-9 );
	}

	public function test_defaults_are_valid() {
		$this->assertSame( Weights::get(), Weights::validate( Weights::get() ) );
	}

	public function test_refusals() {
		$zero = Weights::validate( array( 'weights' => array_fill_keys( array_keys( Weights::FIELDS ), 0 ) ) );
		$this->assertSame( 'perfsearch_no_weight', $zero->get_error_code() );
		foreach ( array( 21, 1.5 ) as $bad ) {
			$e = Weights::validate( array( 'weights' => array( 'title' => $bad ) ) );
			$this->assertSame( 'perfsearch_bad_weight', $e->get_error_code() );
			$this->assertSame( 'weights[title]', $e->get_error_data()['field'] );
		}
		foreach ( array( 11, 0.05, 1.25 ) as $bad ) {
			$e = Weights::validate( array( 'type_weights' => array( 'post' => $bad ) ) );
			$this->assertSame( 'perfsearch_bad_weight', $e->get_error_code() );
		}
		$this->assertSame( 'perfsearch_bad_type', Weights::validate( array( 'type_weights' => array( 'nope' => 2 ) ) )->get_error_code() );
		$this->assertInstanceOf( WP_Error::class, Weights::validate( array( 'recency' => 'wild' ) ) );
	}

	public function test_names_are_cleaned_and_sorted() {
		$clean = Weights::validate_names(
			array(
				'render'    => "gallery\n\n  audio \ngallery\n",
				'skip_meta' => array( 'b_key', 'a-key', 'b_key' ),
				'comments'  => '1',
			)
		);
		$this->assertSame( array( 'audio', 'gallery' ), $clean['render'] );
		$this->assertSame( array( 'a-key', 'b_key' ), $clean['skip_meta'] );
		$this->assertTrue( $clean['comments'] );
	}

	public function test_too_many_names_are_refused() {
		foreach ( array( 'render', 'skip_meta' ) as $key ) {
			$e = Weights::validate_names( array( $key => implode( "\n", array_map( static fn( $i ) => 'n' . $i, range( 1, 21 ) ) ) ) );
			$this->assertSame( 'perfsearch_too_many_names', $e->get_error_code() );
			$this->assertSame( $key, $e->get_error_data()['field'] );
		}
		$this->assertIsArray( Weights::validate_names( array( 'render' => implode( "\n", range( 1, 20 ) ) ) ) );
	}

	public function test_bad_meta_keys_are_refused_with_the_line() {
		$e = Weights::validate_names( array( 'skip_meta' => 'bad name!' ) );
		$this->assertSame( 'perfsearch_bad_meta_key', $e->get_error_code() );
		$this->assertSame( 1, $e->get_error_data()['line'] );
		$e = Weights::validate_names( array( 'skip_meta' => "ok\n" . str_repeat( 'a', 61 ) ) );
		$this->assertSame( 2, $e->get_error_data()['line'] );
		$e = Weights::validate_names( array( 'skip_meta' => array( 'ok_key', '', 'bad name!' ) ) );
		$this->assertSame( 3, $e->get_error_data()['line'] );
		$this->assertIsArray( Weights::validate_names( array( 'skip_meta' => str_repeat( 'a', 60 ) ) ) );
		$this->assertIsArray( Weights::validate_names( array( 'render' => 'any thing!' ) ) );
	}
}
