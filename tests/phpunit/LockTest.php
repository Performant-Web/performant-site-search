<?php
/**
 * Covers Lock, the plugin's job lock (SPEC §8 F1, §12 "F1 lock and stall").
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB

use Performant\SiteSearch\Jobs\Lock;
use WP_UnitTestCase;

/**
 * Each test pins one acceptance row of the job lock issue.
 */
class LockTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lock::clear();
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		Lock::clear();
		parent::tear_down();
	}

	/**
	 * Writes a lock row as another holder would have left it.
	 *
	 * @param string $holder    Holder name.
	 * @param string $token     Token the holder was given.
	 * @param int    $heartbeat Unix time of the last heartbeat.
	 */
	private function seed( string $holder, string $token, int $heartbeat ): void {
		$lock = array(
			'holder'    => $holder,
			'token'     => $token,
			'heartbeat' => $heartbeat,
		);
		add_option( Lock::OPTION, $lock, '', false );
	}

	public function test_a_free_lock_is_taken_and_a_second_take_fails() {
		global $wpdb;
		$token = Lock::take( 'build' );
		$this->assertIsString( $token );
		$this->assertNotSame( '', $token );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Lock::OPTION ) );
		$this->assertContains( $autoload, array( 'no', 'off' ) );
		$this->assertNull( Lock::take( 'index' ) );
		$this->assertSame( 'build', Lock::current()['holder'] );
	}

	public function test_two_takers_at_the_same_moment_only_one_wins() {
		// Taker B creates the row after taker A has read "no lock" and before A's insert runs.
		$done = false;
		add_filter(
			'query',
			function ( $sql ) use ( &$done ) {
				if ( ! $done && str_contains( $sql, 'INSERT' ) && str_contains( $sql, Lock::OPTION ) ) {
					$done = true;
					$this->seed( 'taker-b', 'token-b', time() );
				}
				return $sql;
			}
		);
		$this->assertNull( Lock::take( 'taker-a' ) );
		$this->assertSame( 'taker-b', Lock::current()['holder'] );
	}

	public function test_an_expired_lock_is_replaced_and_the_old_holder_is_shut_out() {
		$this->seed( 'old', 'old-token', time() - 360 );
		$new = Lock::take( 'new' );
		$this->assertIsString( $new );
		$this->assertFalse( Lock::heartbeat( 'old-token' ) );
		Lock::free( 'old-token' );
		$this->assertSame( $new, Lock::current()['token'] );
	}

	public function test_of_two_takers_who_read_the_same_expired_lock_only_one_wins() {
		$this->seed( 'old', 'old-token', time() - 360 );
		// Taker B takes the expired lock after taker A has read it and before A's UPDATE runs.
		$done = false;
		$b    = null;
		add_filter(
			'query',
			function ( $sql ) use ( &$done, &$b ) {
				if ( ! $done && str_contains( $sql, 'UPDATE' ) && str_contains( $sql, Lock::OPTION ) ) {
					$done = true;
					$b    = Lock::take( 'taker-b' );
				}
				return $sql;
			}
		);
		$this->assertNull( Lock::take( 'taker-a' ) );
		$this->assertIsString( $b );
		$this->assertSame( $b, Lock::current()['token'] );
	}

	public function test_a_lock_four_minutes_old_is_respected_and_heartbeat_moves_it() {
		$this->seed( 'build', 'token-1', time() - 240 );
		$this->assertNull( Lock::take( 'index' ) );
		$this->assertTrue( Lock::heartbeat( 'token-1' ) );
		$this->assertGreaterThanOrEqual( time() - 1, Lock::current()['heartbeat'] );
	}

	public function test_heartbeat_with_a_wrong_token_is_refused_and_changes_nothing() {
		$this->seed( 'build', 'token-1', time() - 240 );
		$before = Lock::current();
		$this->assertFalse( Lock::heartbeat( 'someone-else' ) );
		$this->assertSame( $before, Lock::current() );
	}

	public function test_free_with_the_right_token_removes_the_lock() {
		$token = Lock::take( 'build' );
		Lock::free( 'someone-else' );
		$this->assertNotNull( Lock::current() );
		Lock::free( $token );
		$this->assertNull( Lock::current() );
	}

	public function test_clear_removes_the_lock_whatever_the_token() {
		$this->seed( 'build', 'token-1', time() );
		Lock::clear();
		$this->assertNull( Lock::current() );
	}

	public function test_an_empty_token_never_holds_a_corrupt_lock() {
		// A row that does not unserialize decodes to token '', so an empty token must not match it.
		add_option( Lock::OPTION, 'not-a-serialized-lock', '', false );
		$this->assertFalse( Lock::heartbeat( '' ) );
		Lock::free( '' );
		$this->assertSame( 'not-a-serialized-lock', $this->raw_lock() );
	}

	/**
	 * The stored option value, exactly as it is in the database.
	 */
	private function raw_lock(): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Lock::OPTION ) );
	}

	public function test_a_database_error_in_take_returns_null() {
		add_filter(
			'query',
			static function ( $sql ) {
				return str_contains( $sql, Lock::OPTION ) && str_contains( $sql, 'SELECT' ) ? 'SELECT * FROM perfsearch_no_such_table' : $sql;
			}
		);
		$this->assertNull( Lock::take( 'build' ) );
	}
}
