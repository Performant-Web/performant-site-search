<?php
/**
 * Covers State: guarded reads, compare-and-swap writes, build requests, redaction (SPEC §8, §12).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB

use Performant\SiteSearch\State;
use WP_UnitTestCase;

/**
 * Each test pins one acceptance row of the State issue.
 */
class StateTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( State::OPTION );
	}

	public function test_missing_option_reads_stopped_and_first_write_is_not_autoloaded() {
		global $wpdb;
		$this->assertSame( State::defaults(), State::get() );
		$this->assertSame( 'stopped', State::get()['index'] );
		State::write( static fn() => array( 'docs' => 1 ) );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", State::OPTION ) );
		$this->assertSame( 'off', $autoload );
	}

	public function test_a_write_that_changes_nothing_returns_the_array_without_an_update() {
		State::write( static fn() => array( 'index' => 'stopped' ) );
		$updates = 0;
		$count   = static function ( $query ) use ( &$updates ) {
			if ( false !== stripos( $query, 'UPDATE' ) && false !== strpos( $query, State::OPTION ) ) {
				++$updates;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$calls = 0;
		$saved = State::write(
			static function () use ( &$calls ) {
				++$calls;
				return array( 'index' => 'stopped' );
			}
		);
		remove_filter( 'query', $count );
		$this->assertIsArray( $saved );
		$this->assertSame( 'stopped', $saved['index'] );
		$this->assertSame( 1, $calls );
		$this->assertSame( 0, $updates );
	}

	public function test_writing_the_same_counters_twice_never_conflicts() {
		$counters = array(
			'docs'      => 12,
			'total_len' => 400,
			'terms'     => 90,
		);
		$first    = State::write( static fn() => $counters );
		$second   = State::write( static fn() => $counters );
		$this->assertIsArray( $first );
		$this->assertIsArray( $second );
		$this->assertSame( 90, State::get()['terms'] );
	}

	public function test_two_writers_on_a_missing_row_both_land() {
		global $wpdb;
		$rival_done = false;
		$rival      = function ( $query ) use ( &$rival_done, $wpdb ) {
			if ( ! $rival_done && false !== stripos( $query, 'INSERT' ) && false !== strpos( $query, State::OPTION ) ) {
				$rival_done = true;
				$stored     = maybe_serialize( array_merge( State::defaults(), array( 'search_failures' => 1 ) ) );
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", State::OPTION, $stored ) );
			}
			return $query;
		};
		add_filter( 'query', $rival );
		$saved = State::write( static fn() => array( 'docs' => 7 ) );
		remove_filter( 'query', $rival );
		$this->assertTrue( $rival_done );
		$this->assertIsArray( $saved );
		$this->assertSame( 1, State::get()['search_failures'] );
		$this->assertSame( 7, State::get()['docs'] );
	}

	public function test_a_concurrent_write_to_another_key_survives() {
		State::write( static fn() => array( 'docs' => 0 ) );
		$calls = 0;
		$saved = State::write(
			static function () use ( &$calls ) {
				++$calls;
				if ( 1 === $calls ) {
					State::write( static fn() => array( 'search_failures' => 1 ) );
				}
				return array( 'docs' => 5 );
			}
		);
		$this->assertSame( 2, $calls );
		$this->assertSame( 5, $saved['docs'] );
		$this->assertSame( 1, State::get()['search_failures'] );
		$this->assertSame( 5, State::get()['docs'] );
	}

	public function test_guards_leave_the_index_alone() {
		State::write( static fn() => array( 'index' => 'stopped' ) );
		$result = State::write( static fn( $s ) => 'building' === $s['index'] ? array( 'index' => 'ready' ) : null );
		$this->assertFalse( $result );
		$this->assertSame( 'stopped', State::get()['index'] );

		State::write( static fn() => array( 'index' => 'building' ) );
		$result = State::write( static fn( $s ) => 'ready' === $s['index'] ? array( 'index' => 'stopped' ) : null );
		$this->assertFalse( $result );
		$this->assertSame( 'building', State::get()['index'] );
	}

	public function test_conflict_after_three_attempts() {
		global $wpdb;
		State::write( static fn() => array( 'docs' => 0 ) );
		$calls  = 0;
		$result = State::write(
			function () use ( &$calls, $wpdb ) {
				++$calls;
				$value = maybe_serialize( array_merge( State::defaults(), array( 'docs' => 100 + $calls ) ) );
				$wpdb->update( $wpdb->options, array( 'option_value' => $value ), array( 'option_name' => State::OPTION ) );
				return array( 'docs' => 1 );
			}
		);
		$this->assertWPError( $result );
		$this->assertSame( 'perfsearch_state_conflict', $result->get_error_code() );
		$this->assertSame( 3, $calls );
	}

	public function test_request_build_resets_and_refreshes_the_cache() {
		$seed = array(
			'index'          => 'ready',
			'build_id'       => 'old',
			'failed_batches' => 4,
			'stopped_by'     => 'x',
			'build_done'     => 9,
			'last_error'     => State::error( 'x' ),
		);
		State::write( static fn() => $seed );
		$id = State::request_build();
		$this->assertIsString( $id );
		$this->assertNotSame( 'old', $id );
		$state = get_option( State::OPTION );
		$this->assertSame( 'building', $state['index'] );
		$this->assertSame( $id, $state['build_id'] );
		$this->assertSame( 0, $state['failed_batches'] );
		$this->assertSame( 0, $state['build_done'] );
		$this->assertSame( '', $state['stopped_by'] );
		$this->assertNull( $state['last_error'] );
	}

	public function test_redact() {
		$this->assertSame(
			"Duplicate entry '…' for key '…' near '…'",
			State::redact( "Duplicate entry 'sourdough-12' for key \"PRIMARY\" near `x`" )
		);
		$this->assertSame( 300, mb_strlen( State::redact( str_repeat( 'a', 400 ) ) ) );
	}

	public function test_get_runs_one_query() {
		State::write( static fn() => array( 'docs' => 1 ) );
		global $wpdb;
		$before = $wpdb->num_queries;
		State::get();
		$this->assertSame( 1, $wpdb->num_queries - $before );
	}
}
