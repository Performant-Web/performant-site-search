<?php
/**
 * Covers Watcher (SPEC §8 F2, §12).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Jobs;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Jobs\IndexJob;
use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\Queue;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use Performant\SiteSearch\Watcher;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/search/create.php';

/**
 * Tests for the class of the same name.
 */
class WatcherTest extends WP_UnitTestCase {

	/**
	 * Row => post ID.
	 *
	 * @var array<int, int>
	 */
	private $ids = array();

	/**
	 * Statements on our tables.
	 *
	 * @var string[]
	 */
	private $sql = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		Lock::clear();
		Events::clear();
		update_option( 'perfsearch_db_version', 1 );
		delete_option( State::OPTION );
		$this->ids = perfsearch_lab_create_fixture();
		$indexer   = new Indexer( 0, Extractor::skip_terms() );
		foreach ( $this->ids as $id ) {
			$post = get_post( $id );
			if ( Extractor::is_searchable( $post ) ) {
				$indexer->index( $post );
			}
		}
		State::write(
			static function () {
				return array( 'index' => 'ready' );
			}
		);
		Watcher::reset();
		Queue::clear();
		Watcher::register();
		add_filter(
			'query',
			function ( $query ) {
				if ( false !== strpos( $query, Tables::name( 'queue' ) ) || false !== strpos( $query, Tables::name( 'docs' ) ) || false !== strpos( $query, Tables::name( 'postings' ) ) ) {
					$this->sql[] = $query;
				}
				return $query;
			}
		);
	}

	public function tear_down() {
		Watcher::reset();
		Tables::drop_all();
		parent::tear_down();
	}

	/**
	 * Runs our shutdown callback, as WordPress would, without the core ones that touch output buffers.
	 */
	private function shutdown(): void {
		if ( has_action( 'shutdown', array( Watcher::class, 'flush' ) ) ) {
			Watcher::flush();
		}
	}

	private function queued(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( 'SELECT object_id FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 1 ORDER BY object_id' ) );
	}

	public function test_title_edit_is_one_queue_statement() {
		wp_update_post(
			array(
				'ID'         => $this->ids[6],
				'post_title' => 'New title',
			)
		);
		$this->sql = array();
		$this->shutdown();
		$this->assertCount( 1, $this->sql );
		$this->assertStringContainsString( 'INSERT IGNORE', $this->sql[0] );
		$this->assertSame( array( $this->ids[6] ), $this->queued() );
		$this->assertNotNull( Jobs::status( 'index' )['scheduled'] );
	}

	public function test_post_saved_twice_is_one_row() {
		wp_update_post( array( 'ID' => $this->ids[6], 'post_title' => 'One' ) );
		wp_update_post( array( 'ID' => $this->ids[6], 'post_title' => 'Two' ) );
		$this->shutdown();
		$this->assertSame( array( $this->ids[6] ), $this->queued() );
	}

	public function test_600_posts_two_statements() {
		$ids       = self::factory()->post->create_many( 600 );
		$this->sql = array();
		$this->shutdown();
		$this->assertCount( 2, $this->sql );
		$this->assertCount( 600, array_intersect( $ids, $this->queued() ) );
	}

	public function test_trash_delete_draft_password_each_queue() {
		wp_trash_post( $this->ids[1] );
		wp_update_post( array( 'ID' => $this->ids[2], 'post_status' => 'draft' ) );
		wp_update_post( array( 'ID' => $this->ids[3], 'post_password' => 'x' ) );
		wp_delete_post( $this->ids[4], true );
		$this->shutdown();
		$queued = $this->queued();
		foreach ( array( 1, 2, 3, 4 ) as $row ) {
			$this->assertContains( $this->ids[ $row ], $queued );
		}
	}

	public function test_type_moved_from_indexed_queues_and_unindexed_does_not() {
		wp_update_post( array( 'ID' => $this->ids[11], 'post_type' => 'lab_note' ) );
		$this->shutdown();
		$this->assertContains( $this->ids[11], $this->queued() );
	}

	public function test_non_indexed_type_save_is_not_queued() {
		update_option( 'perfsearch_settings', array( 'post_types' => array( 'post' ) ) );
		Watcher::reset();
		wp_update_post( array( 'ID' => $this->ids[16], 'post_title' => 'Note' ) );
		$this->shutdown();
		$this->assertNotContains( $this->ids[16], $this->queued() );
	}

	public function test_term_rename_queues_one_term_row() {
		global $wpdb;
		$term = get_term_by( 'name', 'Baking', 'post_tag' );
		wp_update_term( $term->term_id, 'post_tag', array( 'name' => 'Baking!' ) );
		$this->shutdown();
		$rows = $wpdb->get_col( 'SELECT object_id FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 2' );
		$this->assertSame( array( (int) $term->term_taxonomy_id ), array_map( 'intval', $rows ) );
	}

	public function test_post_format_term_is_ignored() {
		global $wpdb;
		$term = get_term_by( 'slug', 'post-format-aside', 'post_format' );
		if ( ! $term ) {
			$term = (object) wp_insert_term( 'post-format-aside', 'post_format' );
		}
		wp_update_term( $term->term_id, 'post_format', array( 'description' => 'x' ) );
		$this->shutdown();
		$this->assertSame( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'queue' ) ) );
	}

	public function test_nothing_saved_adds_no_shutdown_callback() {
		$this->assertFalse( has_action( 'shutdown', array( Watcher::class, 'flush' ) ) );
	}

	public function test_dropped_queue_stops_index_and_logs_once_an_hour() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'queue' ) );
		wp_update_post( array( 'ID' => $this->ids[6], 'post_title' => 'A' ) );
		$this->shutdown();
		$state = State::get();
		$this->assertSame( 'stopped', $state['index'] );
		$this->assertSame( 'table_missing', $state['stopped_by'] );
		$this->assertSame( 1, Events::count_since( 'queue', time() - 3600 ) );
		wp_update_post( array( 'ID' => $this->ids[6], 'post_title' => 'B' ) );
		$this->shutdown();
		$this->assertSame( 1, Events::count_since( 'queue', time() - 3600 ) );
	}
}
