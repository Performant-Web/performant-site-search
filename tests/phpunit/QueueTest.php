<?php
/**
 * Covers Queue: the reads and writes on the queue table (SPEC §8 F2, §9, §10).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Queue;
use Performant\SiteSearch\Tables;
use WP_Error;
use WP_UnitTestCase;

/**
 * Each test pins one acceptance row of the Queue issue (#53).
 */
class QueueTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// The test case turns CREATE/DROP TABLE into temporary-table statements, which SHOW TABLES does not list.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
	}

	public function tear_down() {
		Tables::drop_all();
		parent::tear_down();
	}

	private function utc( string $when ): int {
		return (int) strtotime( $when . ' UTC' );
	}

	private function insert_row( int $kind, int $object_id, string $queued, int $cursor_id = 0 ): void {
		global $wpdb;
		$wpdb->insert(
			Tables::name( 'queue' ),
			array(
				'kind'      => $kind,
				'object_id' => $object_id,
				'cursor_id' => $cursor_id,
				'queued'    => $queued,
			),
			array( '%d', '%d', '%d', '%s' )
		);
	}

	private function row_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'queue' ) );
	}

	private function drop_queue(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'queue' ) );
	}

	public function test_add_600_posts_runs_exactly_two_statements() {
		$statements = 0;
		$counter    = function ( $sql ) use ( &$statements ) {
			if ( false !== strpos( $sql, 'perfsearch_queue' ) ) {
				++$statements;
			}
			return $sql;
		};
		add_filter( 'query', $counter );

		$ids    = range( 1, 600 );
		$result = Queue::add( Queue::POST, $ids );

		remove_filter( 'query', $counter );
		$this->assertSame( 600, $result );
		$this->assertSame( 2, $statements );
		$this->assertSame( 600, $this->row_count() );
	}

	public function test_adding_the_same_post_twice_keeps_one_row_with_its_first_time() {
		Queue::add( Queue::POST, array( 7 ) );
		global $wpdb;
		$first = $wpdb->get_var( 'SELECT queued FROM ' . Tables::name( 'queue' ) . ' WHERE object_id = 7' );

		sleep( 1 );
		$second = Queue::add( Queue::POST, array( 7 ) );

		$this->assertSame( 0, $second );
		$this->assertSame( 1, $this->row_count() );
		$this->assertSame(
			$first,
			$wpdb->get_var( 'SELECT queued FROM ' . Tables::name( 'queue' ) . ' WHERE object_id = 7' )
		);
	}

	public function test_add_removes_duplicate_ids_in_the_input() {
		$this->assertSame( 2, Queue::add( Queue::POST, array( 3, 3, 4, 4, 4 ) ) );
		$this->assertSame( 2, $this->row_count() );
	}

	public function test_add_with_no_ids_runs_no_statement() {
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->assertSame( 0, Queue::add( Queue::POST, array() ) );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_oldest_returns_the_oldest_rows_first() {
		$this->insert_row( Queue::POST, 1, '2026-03-01 10:00:00' );
		$this->insert_row( Queue::POST, 2, '2026-01-01 10:00:00' );
		$this->insert_row( Queue::TERM, 3, '2026-02-01 10:00:00', 42 );

		$rows = Queue::oldest( 2 );

		$this->assertSame(
			array(
				array( 'kind' => Queue::POST, 'object_id' => 2, 'cursor_id' => 0, 'queued' => $this->utc( '2026-01-01 10:00:00' ) ),
				array( 'kind' => Queue::TERM, 'object_id' => 3, 'cursor_id' => 42, 'queued' => $this->utc( '2026-02-01 10:00:00' ) ),
			),
			$rows
		);
	}

	public function test_oldest_with_until_leaves_out_rows_queued_after_it() {
		$this->insert_row( Queue::POST, 1, '2026-01-01 10:00:00' );
		$this->insert_row( Queue::POST, 2, '2026-06-01 10:00:00' );

		$rows = Queue::oldest( 10, $this->utc( '2026-02-01 00:00:00' ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( 1, $rows[0]['object_id'] );
	}

	public function test_oldest_breaks_ties_by_kind_then_object_id() {
		$this->insert_row( Queue::TERM, 1, '2026-01-01 10:00:00' );
		$this->insert_row( Queue::POST, 9, '2026-01-01 10:00:00' );
		$this->insert_row( Queue::POST, 2, '2026-01-01 10:00:00' );

		$ids = array_map(
			static function ( $row ) {
				return array( $row['kind'], $row['object_id'] );
			},
			Queue::oldest( 10 )
		);

		$this->assertSame( array( array( 1, 2 ), array( 1, 9 ), array( 2, 1 ) ), $ids );
	}

	public function test_advance_moves_a_term_row_cursor() {
		$this->insert_row( Queue::TERM, 5, '2026-01-01 10:00:00' );

		$this->assertTrue( Queue::advance( 5, 500 ) );

		$rows = Queue::oldest( 1 );
		$this->assertSame( 500, $rows[0]['cursor_id'] );
	}

	public function test_delete_removes_one_row() {
		$this->insert_row( Queue::POST, 1, '2026-01-01 10:00:00' );
		$this->insert_row( Queue::POST, 2, '2026-01-01 10:00:00' );

		$this->assertTrue( Queue::delete( Queue::POST, 1 ) );

		$this->assertSame( 1, $this->row_count() );
		$this->assertSame( 2, Queue::oldest( 1 )[0]['object_id'] );
	}

	public function test_clear_empties_the_table() {
		$this->insert_row( Queue::POST, 1, '2026-01-01 10:00:00' );
		$this->insert_row( Queue::TERM, 2, '2026-01-01 10:00:00' );

		$this->assertTrue( Queue::clear() );

		$this->assertSame( 0, $this->row_count() );
	}

	public function test_stats_on_an_empty_table() {
		$this->assertSame(
			array( 'count' => 0, 'oldest' => null ),
			Queue::stats()
		);
	}

	public function test_stats_counts_rows_and_gives_the_oldest_time() {
		$this->insert_row( Queue::POST, 1, '2026-03-01 10:00:00' );
		$this->insert_row( Queue::POST, 2, '2026-01-05 08:30:00' );

		$this->assertSame(
			array( 'count' => 2, 'oldest' => $this->utc( '2026-01-05 08:30:00' ) ),
			Queue::stats()
		);
	}

	public function test_over_cap_is_false_at_20000_rows_and_true_at_20001() {
		$this->assertSame( 20000, Queue::CAP );

		Queue::add( Queue::POST, range( 1, 20000 ) );
		$this->assertFalse( Queue::over_cap() );

		Queue::add( Queue::POST, array( 20001 ) );
		$this->assertTrue( Queue::over_cap() );
	}

	public function test_every_method_returns_wp_error_and_prints_nothing_without_the_table() {
		$this->drop_queue();
		$this->expectOutputString( '' );

		$this->assertInstanceOf( WP_Error::class, Queue::add( Queue::POST, array( 1 ) ) );
		$this->assertInstanceOf( WP_Error::class, Queue::oldest( 1 ) );
		$this->assertInstanceOf( WP_Error::class, Queue::delete( Queue::POST, 1 ) );
		$this->assertInstanceOf( WP_Error::class, Queue::advance( 1, 1 ) );
		$this->assertInstanceOf( WP_Error::class, Queue::clear() );
		$this->assertInstanceOf( WP_Error::class, Queue::stats() );
		$this->assertInstanceOf( WP_Error::class, Queue::over_cap() );
	}
}
