<?php
/**
 * Covers Events, the event log (CORE C6).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests\Core;

// phpcs:disable WordPress.DB

use Performant\SiteSearch\Core\Events;
use WP_UnitTestCase;

/**
 * Each test pins one acceptance row of the Event log issue.
 */
class EventsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Events::OPTION );
	}

	private function entry( int $time, string $type = 'x' ): array {
		return array(
			'time'    => $time,
			'kind'    => 'event',
			'type'    => $type,
			'message' => '',
			'data'    => array(),
		);
	}

	public function test_record_and_failure_are_stored() {
		$data = array(
			'posts'   => 12,
			'seconds' => 3,
		);
		Events::record( 'build', $data );
		$entry = Events::recent()[0];
		$this->assertSame( 'event', $entry['kind'] );
		$this->assertSame( 'build', $entry['type'] );
		$this->assertSame( $data, $entry['data'] );

		$ctx = array(
			'object' => 'postings',
			'fix'    => 'Build the index again.',
		);
		Events::failure( 'search', "Table 'wp_perfsearch_postings' doesn't exist", $ctx );
		$entry = Events::recent( 1 )[0];
		$this->assertSame( 'failure', $entry['kind'] );
		$this->assertSame( "Table '…' doesn't exist", $entry['message'] );
		$this->assertSame( 'postings', $entry['data']['object'] );
		$this->assertSame( 'Build the index again.', $entry['data']['fix'] );
	}

	public function test_failure_returns_the_message_it_stored() {
		$returned = Events::failure( 'search', "near 'x'" );
		$this->assertSame( "near '…'", $returned );
		$this->assertSame( $returned, Events::recent( 1 )[0]['message'] );
	}

	public function test_long_message_is_cut_to_300() {
		Events::failure( 'search', str_repeat( 'a', 400 ) );
		$this->assertSame( 300, mb_strlen( Events::recent( 1 )[0]['message'] ) );
	}

	public function test_cap_keeps_newest_1000() {
		$seed = array();
		for ( $i = 0; $i < 1004; $i++ ) {
			$seed[] = $this->entry( time() - 100, 'n' . $i );
		}
		update_option( Events::OPTION, $seed, false );
		Events::record( 'last' );
		$all = Events::recent( 5000 );
		$this->assertCount( 1000, $all );
		$this->assertSame( 'last', $all[0]['type'] );
		$this->assertSame( 'n1003', $all[1]['type'] );
		$this->assertSame( 'n5', end( $all )['type'] );
	}

	public function test_retention_is_30_days() {
		update_option( Events::OPTION, array( $this->entry( time() - 31 * DAY_IN_SECONDS, 'old' ), $this->entry( time() - 29 * DAY_IN_SECONDS, 'new' ) ), false );
		Events::record( 'now' );
		$types = array_column( Events::recent(), 'type' );
		$this->assertNotContains( 'old', $types );
		$this->assertContains( 'new', $types );
	}

	public function test_recent_limit_order_and_count_since() {
		update_option( Events::OPTION, array(), false );
		for ( $i = 0; $i < 25; $i++ ) {
			Events::failure( 'search', 'e' . $i );
		}
		Events::failure( 'batch', 'b' );
		$this->assertCount( 20, Events::recent( 20 ) );
		$this->assertSame( 'b', Events::recent( 1 )[0]['message'] );
		$this->assertSame( 25, Events::count_since( 'search', time() - HOUR_IN_SECONDS ) );
		$this->assertSame( 0, Events::count_since( 'search', time() + 10 ) );
	}

	public function test_option_is_not_autoloaded_and_uninstall_removes_it() {
		global $wpdb;
		Events::record( 'a' );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Events::OPTION ) );
		$this->assertContains( $autoload, array( 'no', 'off' ) );
		Events::uninstall();
		$this->assertFalse( get_option( Events::OPTION ) );
	}
}
