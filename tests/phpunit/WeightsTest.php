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
}
