<?php
/**
 * Covers the search timing script's chooser, median and exit codes (SPEC §10).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

define( 'PERFSEARCH_TIMING_LIBRARY', true );
require_once dirname( __DIR__ ) . '/fixtures/search/create.php';
require_once dirname( __DIR__ ) . '/perf/search-timing.php';

/**
 * Tests for tests/perf/search-timing.php.
 */
class SearchTimingTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
	}

	public function tear_down() {
		Tables::drop_all();
		delete_option( State::OPTION );
		parent::tear_down();
	}

	private function build(): int {
		global $wpdb;
		$ids     = perfsearch_lab_create_fixture();
		$indexer = new Indexer( 0, Extractor::skip_terms() );
		for ( $row = 1; $row <= 12; $row++ ) {
			$indexer->index( get_post( $ids[ $row ] ) );
		}
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) );
	}

	public function test_median_of_fifty_is_the_mean_of_the_25th_and_26th() {
		$times = range( 50, 1 );
		$this->assertSame( 25.5, perfsearch_timing_median( $times ) );
		$this->assertSame( 7.0, perfsearch_timing_median( array( 9.0, 7.0, 1.0 ) ) );
	}

	public function test_chooser_returns_the_five_kinds() {
		$docs     = $this->build();
		$chosen   = perfsearch_timing_choose( $docs );
		$expected = array(
			'one_word'     => 'banana',
			'three_words'  => 'banana quick bananas',
			'typo'         => 'bananb',
			'partial_word' => 'bana',
			'common_word'  => 'more',
		);
		$this->assertSame( $expected, $chosen );
	}

	public function test_not_ready_exits_2() {
		$this->build();
		State::write( static fn( array $s ) => array_merge( $s, array( 'index' => 'building' ) ) );
		$run = perfsearch_timing_run();
		$this->assertSame( 2, $run[0] );
		$this->assertSame( "Index not ready\n", $run[2] );
	}

	public function test_ready_index_prints_json_and_exits_0() {
		$docs = $this->build();
		State::write( static fn( array $s ) => array_merge( $s, array( 'index' => 'ready', 'docs' => $docs, 'types' => array( 'post', 'page', 'lab_recipe' ) ) ) );
		$run = perfsearch_timing_run();
		$this->assertSame( 0, $run[0], $run[2] );
		$this->assertCount( 5, json_decode( $run[1], true )['searches'] );
	}
}
