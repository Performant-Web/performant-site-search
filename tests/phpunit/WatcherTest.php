<?php
/**
 * Covers Watcher (SPEC §8 F2, §12).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook names, fired to stand in for it.

use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Jobs;
use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Jobs\IndexJob;
use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\Plugin;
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
		delete_option( 'perfsearch_settings' );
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

	/**
	 * Core's cache can hold a deleted post to the end of the delete or not; make it not, as an object cache that evicts does.
	 */
	private function evict_on_delete(): void {
		add_action(
			'deleted_post',
			static function ( $post_id ) {
				clean_post_cache( $post_id );
			},
			1
		);
	}

	private function queued(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( 'SELECT object_id FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 1 ORDER BY object_id' ) );
	}

	private function with_forum_types(): void {
		foreach ( array( 'lab_forum', 'lab_topic' ) as $type ) {
			register_post_type( $type, array( 'public' => true ) );
		}
		add_filter(
			'perfsearch_parent_types',
			static function () {
				return array( 'lab_forum', 'lab_topic' );
			}
		);
		add_filter(
			'perfsearch_ancestor_types',
			static function () {
				return array( 'lab_topic' );
			}
		);
		\Performant\SiteSearch\Ancestors::reset();
	}

	private function kind3(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT object_id, cursor_id FROM ' . Tables::name( 'queue' ) . ' WHERE kind = 3', ARRAY_A );
	}

	/**
	 * F18, SPEC §12: a forum whose status changes twice before the queue is worked is one kind 3 row, at cursor 0.
	 */
	public function test_forum_status_changed_twice_is_one_descendants_row_in_one_statement() {
		$this->with_forum_types();
		$forum = self::factory()->post->create( array( 'post_type' => 'lab_forum' ) );
		$this->shutdown();
		wp_update_post( array( 'ID' => $forum, 'post_status' => 'private' ) );
		wp_update_post( array( 'ID' => $forum, 'post_status' => 'publish' ) );
		$this->sql = array();
		$this->shutdown();
		$this->assertCount( 1, $this->sql );
		$this->assertSame( array( array( 'object_id' => (string) $forum, 'cursor_id' => '0' ) ), $this->kind3() );
		$this->assertContains( $forum, $this->queued() );

		// A first pass got halfway; a second change in a later request sends it back to the start.
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Tables::name( 'queue' ) . ' SET cursor_id = 77 WHERE kind = 3' );
		wp_update_post( array( 'ID' => $forum, 'post_status' => 'private' ) );
		$this->sql = array();
		$this->shutdown();
		$this->assertCount( 1, $this->sql );
		$this->assertSame( array( array( 'object_id' => (string) $forum, 'cursor_id' => '0' ) ), $this->kind3() );
	}

	public function test_forum_password_and_parent_change_and_delete_queue_descendants() {
		$this->with_forum_types();
		$a = self::factory()->post->create( array( 'post_type' => 'lab_forum' ) );
		$b = self::factory()->post->create( array( 'post_type' => 'lab_forum' ) );
		$c = self::factory()->post->create( array( 'post_type' => 'lab_forum' ) );
		$this->shutdown();
		Queue::clear();
		wp_update_post( array( 'ID' => $a, 'post_password' => 'x' ) );
		wp_update_post( array( 'ID' => $b, 'post_parent' => $a ) );
		wp_delete_post( $c, true );
		$this->shutdown();
		$ids = array_map( 'intval', array_column( $this->kind3(), 'object_id' ) );
		sort( $ids );
		$this->assertSame( array( $a, $b, $c ), $ids );
	}

	public function test_a_post_status_change_adds_no_descendants_row() {
		$this->with_forum_types();
		wp_update_post( array( 'ID' => $this->ids[6], 'post_status' => 'draft' ) );
		$this->shutdown();
		$this->assertSame( array(), $this->kind3() );
		$this->assertContains( $this->ids[6], $this->queued() );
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
		$this->assertCount( 600, $this->queued() );
		$this->assertSame( 500, substr_count( $this->sql[0], '(1, ' ) );
		$this->assertSame( 100, substr_count( $this->sql[1], '(1, ' ) );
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

	public function test_type_moved_from_indexed_queues() {
		wp_update_post( array( 'ID' => $this->ids[11], 'post_type' => 'lab_note' ) );
		$this->shutdown();
		$this->assertContains( $this->ids[11], $this->queued() );
	}

	public function test_termless_page_deleted_from_cold_cache_is_queued() {
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		Watcher::reset();
		$this->evict_on_delete();
		wp_delete_post( $id, true );
		$this->shutdown();
		$this->assertContains( $id, $this->queued() );
	}

	public function test_deleted_unindexed_type_is_not_queued() {
		$id = self::factory()->post->create( array( 'post_type' => 'lab_note', 'post_status' => 'publish' ) );
		Watcher::reset();
		$this->evict_on_delete();
		wp_delete_post( $id, true );
		$this->shutdown();
		$this->assertNotContains( $id, $this->queued() );
	}

	public function test_deleted_page_leaves_no_rows_after_index_job() {
		global $wpdb;
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Zebrafinch baking', 'post_content' => 'Zebrafinch baking' ) );
		( new Indexer( 0, Extractor::skip_terms() ) )->index( get_post( $id ) );
		$terms  = Tables::name( 'terms' );
		$ids    = $wpdb->get_col( $wpdb->prepare( 'SELECT term_id FROM ' . Tables::name( 'postings' ) . ' WHERE post_id = %d', $id ) );
		$before = $wpdb->get_results( 'SELECT term_id, doc_count FROM ' . $terms . ' WHERE term_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')', OBJECT_K );
		$this->assertNotEmpty( $ids );
		Watcher::reset();
		$this->evict_on_delete();
		wp_delete_post( $id, true );
		$this->shutdown();
		IndexJob::run( microtime( true ) + 20 );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = %d', $id ) ) );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Tables::name( 'postings' ) . ' WHERE post_id = %d', $id ) ) );
		$after = $wpdb->get_results( 'SELECT term_id, doc_count FROM ' . $terms . ' WHERE term_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')', OBJECT_K );
		foreach ( $before as $term_id => $row ) {
			$this->assertSame( (int) $row->doc_count - 1, (int) $after[ $term_id ]->doc_count );
		}
	}

	public function test_db_version_unset_adds_no_hooks_and_no_statements() {
		foreach ( array( 'wp_after_insert_post', 'transition_post_status', 'post_updated', 'deleted_post', 'set_object_terms', 'deleted_term_relationships', 'edited_term' ) as $hook ) {
			remove_all_actions( $hook );
		}
		delete_option( 'perfsearch_db_version' );
		wp_cache_delete( 'alloptions', 'options' );
		$booted = new \ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		$booted->setValue( null, false );
		Plugin::boot();
		$this->sql = array();
		wp_update_post( array( 'ID' => $this->ids[6], 'post_title' => 'Cold' ) );
		$this->assertFalse( has_action( 'shutdown', array( Watcher::class, 'flush' ) ) );
		$this->assertSame( array(), $this->sql );
	}

	public function test_non_public_taxonomy_term_edit_is_not_queued() {
		register_taxonomy( 'lab_private', 'post', array( 'public' => false ) );
		$term = self::factory()->term->create( array( 'taxonomy' => 'lab_private' ) );
		Watcher::reset();
		wp_update_term( $term, 'lab_private', array( 'name' => 'Renamed' ) );
		$this->shutdown();
		$this->assertSame( array(), $this->queued() );
		$this->assertFalse( has_action( 'shutdown', array( Watcher::class, 'flush' ) ) );
		unregister_taxonomy( 'lab_private' );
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

	/**
	 * Creates a post and indexes it, so the tests start from an indexed post with an empty queue.
	 */
	private function indexed_post(): int {
		$id = self::factory()->post->create( array( 'post_title' => 'Zebrafinch baking', 'post_content' => 'Zebrafinch baking' ) );
		( new Indexer( 0, Extractor::skip_terms() ) )->index( get_post( $id ) );
		Watcher::reset();
		Queue::clear();
		return $id;
	}

	private function docs_of( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) . ' WHERE post_id = %d', $id ) );
	}

	public function test_a_listed_field_set_without_a_save_takes_the_post_out() {
		$id = $this->indexed_post();
		Settings::update( array( 'skip_meta' => array( 'lab_members_only' ) ) );
		$this->sql = array();
		update_post_meta( $id, 'lab_members_only', '1' );
		$this->shutdown();
		$this->assertCount( 1, $this->sql );
		$this->assertSame( array( $id ), $this->queued() );
		IndexJob::run( microtime( true ) + 20 );
		$this->assertSame( '0', $this->docs_of( $id ) );
	}

	public function test_deleting_the_listed_field_puts_the_post_back() {
		$id = $this->indexed_post();
		Settings::update( array( 'skip_meta' => array( 'lab_members_only' ) ) );
		update_post_meta( $id, 'lab_members_only', '1' );
		$this->shutdown();
		IndexJob::run( microtime( true ) + 20 );
		$this->assertSame( '0', $this->docs_of( $id ) );
		Watcher::reset();
		Queue::clear();
		delete_post_meta( $id, 'lab_members_only' );
		$this->shutdown();
		IndexJob::run( microtime( true ) + 20 );
		$this->assertSame( '1', $this->docs_of( $id ) );
	}

	public function test_a_meta_change_of_an_unlisted_key_queues_nothing() {
		Settings::update( array( 'skip_meta' => array( 'lab_members_only' ) ) );
		$id = $this->indexed_post();
		update_post_meta( $id, 'some_other_key', '1' );
		$this->shutdown();
		$this->assertSame( array(), $this->queued() );
	}

	public function test_queue_post_action_is_one_queue_statement() {
		do_action( 'perfsearch_queue_post', $this->ids[6] );
		do_action( 'perfsearch_queue_post', 0 );
		$this->sql = array();
		$this->shutdown();
		$this->assertCount( 1, $this->sql );
		$this->assertStringContainsString( Tables::name( 'queue' ), $this->sql[0] );
		$this->assertSame( array( $this->ids[6] ), $this->queued() );
	}

	private function comment( int $post_id, string $text, string $approved = '1' ): int {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_content'  => $text,
				'comment_approved' => $approved,
			)
		);
	}

	private function found( string $word ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Tables::name( 'postings' ) . ' p JOIN ' . Tables::name( 'terms' ) . ' t ON t.term_id = p.term_id WHERE t.term = %s',
				$word
			)
		);
	}

	public function test_comment_approved_then_trashed_follows_the_index() {
		update_option( 'perfsearch_settings', array( 'comments' => true ) );
		$post = $this->ids[6];
		$id   = $this->comment( $post, 'Marvelous quokka', '0' );
		$this->shutdown();
		Queue::clear();
		$this->sql = array();
		wp_set_comment_status( $id, 'approve' );
		$this->shutdown();
		IndexJob::run( microtime( true ) + 20 );
		$this->assertSame( 1, $this->found( 'quokka' ) );
		wp_trash_comment( $id );
		$this->shutdown();
		IndexJob::run( microtime( true ) + 20 );
		$this->assertSame( 0, $this->found( 'quokka' ) );
	}

	public function test_saving_a_comment_is_one_statement_on_the_queue() {
		update_option( 'perfsearch_settings', array( 'comments' => true ) );
		$this->sql = array();
		$this->comment( $this->ids[6], 'Another remark' );
		$this->assertSame( array(), $this->sql );
		$this->shutdown();
		$this->assertCount( 1, $this->sql );
		$this->assertStringContainsString( Tables::name( 'queue' ), $this->sql[0] );
	}

	public function test_comment_with_setting_off_runs_nothing() {
		$this->sql = array();
		$this->comment( $this->ids[6], 'Another remark' );
		$this->shutdown();
		$this->assertSame( array(), $this->sql );
	}

	public function test_comment_edit_reindexes_the_post_without_a_warning() {
		update_option( 'perfsearch_settings', array( 'comments' => true ) );
		$id = $this->comment( $this->ids[6], 'Marvelous quokka' );
		Queue::clear();
		Watcher::reset();
		// A PHP warning raised by the update fails this test: WP_UnitTestCase turns it into an error.
		wp_update_comment( array( 'comment_ID' => $id, 'comment_content' => 'Shy pangolin' ) );
		$this->shutdown();
		$this->assertContains( $this->ids[6], $this->queued() );
		IndexJob::run( microtime( true ) + 20 );
		$this->assertSame( 1, $this->found( 'pangolin' ) );
		$this->assertSame( 0, $this->found( 'quokka' ) );
	}

	public function test_deleted_comment_leaves_the_index() {
		update_option( 'perfsearch_settings', array( 'comments' => true ) );
		$id = $this->comment( $this->ids[6], 'Brave narwhal' );
		$this->shutdown();
		IndexJob::run( microtime( true ) + 20 );
		$this->assertSame( 1, $this->found( 'narwhal' ) );
		Queue::clear();
		Watcher::reset();
		wp_delete_comment( $id, true );
		$this->shutdown();
		IndexJob::run( microtime( true ) + 20 );
		$this->assertSame( 0, $this->found( 'narwhal' ) );
	}

	/**
	 * Registers stand-ins for WooCommerce's product types, so the tests run without WooCommerce (SPEC F13).
	 */
	private function product_types(): void {
		if ( ! post_type_exists( 'product' ) ) {
			register_post_type( 'product', array( 'public' => true ) );
		}
		if ( ! post_type_exists( 'product_variation' ) ) {
			register_post_type( 'product_variation', array( 'public' => false ) );
		}
	}

	/**
	 * A product with one variation, with the queue cleared and the watcher reset after they are made.
	 *
	 * @return int[] Product ID, variation ID.
	 */
	private function product_with_variation(): array {
		$this->product_types();
		$product   = self::factory()->post->create( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Oak table' ) );
		$variation = self::factory()->post->create( array( 'post_type' => 'product_variation', 'post_status' => 'publish', 'post_parent' => $product ) );
		Watcher::reset();
		Queue::clear();
		return array( $product, $variation );
	}

	public function test_variation_update_hook_queues_parent_once() {
		list( $product, $variation ) = $this->product_with_variation();
		do_action( 'woocommerce_update_product_variation', $variation );
		$this->shutdown();
		$this->assertSame( array( $product ), $this->queued() );
	}

	public function test_product_update_hook_queues_product() {
		list( $product ) = $this->product_with_variation();
		do_action( 'woocommerce_update_product', $product );
		$this->shutdown();
		$this->assertSame( array( $product ), $this->queued() );
	}

	public function test_variation_sku_meta_without_a_save_queues_parent() {
		list( $product, $variation ) = $this->product_with_variation();
		update_post_meta( $variation, '_sku', 'BK-201' );
		$this->shutdown();
		$this->assertSame( array( $product ), $this->queued() );
	}

	public function test_product_attributes_meta_queues_product() {
		list( $product ) = $this->product_with_variation();
		update_post_meta( $product, '_product_attributes', array( 'pa_colour' => array( 'value' => 'Red' ) ) );
		$this->shutdown();
		$this->assertSame( array( $product ), $this->queued() );
	}

	public function test_trashed_variation_queues_parent() {
		list( $product, $variation ) = $this->product_with_variation();
		wp_trash_post( $variation );
		$this->shutdown();
		$this->assertSame( array( $product ), $this->queued() );
	}

	public function test_deleted_variation_queues_parent() {
		list( $product, $variation ) = $this->product_with_variation();
		$this->evict_on_delete();
		wp_delete_post( $variation, true );
		$this->shutdown();
		$this->assertSame( array( $product ), $this->queued() );
	}

	public function test_product_save_with_variation_hooks_and_sku_is_one_statement() {
		list( $product, $variation ) = $this->product_with_variation();
		do_action( 'woocommerce_update_product', $product );
		do_action( 'woocommerce_update_product_variation', $variation );
		do_action( 'woocommerce_new_product_variation', $variation );
		update_post_meta( $variation, '_sku', 'BK-202' );
		$this->sql = array();
		$this->shutdown();
		$this->assertCount( 1, $this->sql );
		$this->assertSame( array( $product ), $this->queued() );
	}

	public function test_sku_meta_on_a_post_queues_nothing() {
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		Watcher::reset();
		Queue::clear();
		update_post_meta( $post, '_sku', 'NOT-A-PRODUCT' );
		$this->shutdown();
		$this->assertSame( array(), $this->queued() );
	}

	public function test_attribute_term_change_queues_product() {
		list( $product ) = $this->product_with_variation();
		register_taxonomy( 'pa_colour', 'product', array( 'public' => true ) );
		wp_set_object_terms( $product, 'Red', 'pa_colour' );
		$this->shutdown();
		$this->assertSame( array( $product ), $this->queued() );
		unregister_taxonomy( 'pa_colour' );
	}
}
