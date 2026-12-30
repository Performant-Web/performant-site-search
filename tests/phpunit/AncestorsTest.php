<?php
/**
 * Covers Ancestors (SPEC §8 F18).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

use Performant\SiteSearch\Ancestors;
use Performant\SiteSearch\Extractor;
use WP_UnitTestCase;

/**
 * One test per acceptance row of the Ancestors issue.
 */
class AncestorsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		foreach ( array( 'lab_forum', 'lab_topic', 'lab_reply' ) as $type ) {
			register_post_type( $type, array( 'public' => true ) );
		}
		add_filter( 'perfsearch_ancestor_types', array( $this, 'checked' ) );
		add_filter( 'perfsearch_parent_types', array( $this, 'parents' ) );
		Ancestors::reset();
	}

	public function tear_down() {
		remove_all_filters( 'perfsearch_public_statuses' );
		$this->unbbpress();
		remove_filter( 'perfsearch_ancestor_types', array( $this, 'checked' ) );
		remove_filter( 'perfsearch_parent_types', array( $this, 'parents' ) );
		Ancestors::reset();
		foreach ( array( 'lab_forum', 'lab_topic', 'lab_reply' ) as $type ) {
			unregister_post_type( $type );
		}
		parent::tear_down();
	}

	public function checked() {
		return array( 'lab_topic', 'lab_reply' );
	}

	public function parents() {
		return array( 'lab_forum', 'lab_topic' );
	}

	private function make( string $type, int $parent_id = 0, array $args = array() ): \WP_Post {
		$id = self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => $type,
					'post_status' => 'publish',
					'post_parent' => $parent_id,
				),
				$args
			)
		);
		return get_post( $id );
	}

	public function test_private_forum_hides_topic_and_reply() {
		$forum = $this->make( 'lab_forum', 0, array( 'post_status' => 'private' ) );
		$topic = $this->make( 'lab_topic', $forum->ID );
		$reply = $this->make( 'lab_reply', $topic->ID );
		$this->assertFalse( Extractor::is_searchable( $topic ) );
		$this->assertFalse( Extractor::is_searchable( $reply ) );
		wp_update_post(
			array(
				'ID'          => $forum->ID,
				'post_status' => 'publish',
			)
		);
		$this->assertTrue( Extractor::is_searchable( get_post( $topic->ID ) ) );
		$this->assertTrue( Extractor::is_searchable( get_post( $reply->ID ) ) );
	}

	public function test_password_topic_hides_reply() {
		$forum = $this->make( 'lab_forum' );
		$topic = $this->make( 'lab_topic', $forum->ID, array( 'post_password' => 'x' ) );
		$reply = $this->make( 'lab_reply', $topic->ID );
		$this->assertFalse( Extractor::is_searchable( $reply ) );
	}

	public function test_missing_parent_and_chain_length() {
		$topic = $this->make( 'lab_topic' );
		$reply = $this->make( 'lab_reply', $topic->ID );
		wp_delete_post( $topic->ID, true );
		$this->assertFalse( Ancestors::visible( get_post( $reply->ID ) ) );

		$parent = 0;
		for ( $i = 0; $i < 5; $i++ ) {
			$parent = $this->make( 'lab_forum', $parent )->ID;
		}
		$this->assertTrue( Ancestors::visible( $this->make( 'lab_reply', $parent ) ) );
		$parent = $this->make( 'lab_forum', $parent )->ID;
		$this->assertFalse( Ancestors::visible( $this->make( 'lab_reply', $parent ) ) );
	}

	public function test_unchecked_types_read_nothing() {
		$post = $this->make( 'post' );
		$page = $this->make( 'page' );
		$this->assertTrue( Extractor::is_searchable( $post ) );
		$this->assertTrue( Extractor::is_searchable( $page ) );
		global $wpdb;
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$this->assertTrue( Ancestors::visible( $post ) );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_prime_costs_one_statement_per_level() {
		$forum   = $this->make( 'lab_forum' );
		$replies = array();
		for ( $t = 0; $t < 10; $t++ ) {
			$topic = $this->make( 'lab_topic', $forum->ID );
			for ( $r = 0; $r < 10; $r++ ) {
				$replies[] = $this->make( 'lab_reply', $topic->ID );
			}
		}
		wp_cache_flush();
		global $wpdb;
		$before = $wpdb->num_queries;
		Ancestors::prime( $replies );
		$this->assertLessThanOrEqual( 2, $wpdb->num_queries - $before );
		$before = $wpdb->num_queries;
		foreach ( $replies as $reply ) {
			$this->assertTrue( Ancestors::visible( $reply ) );
		}
		$this->assertSame( $before, $wpdb->num_queries );
	}

	/**
	 * Registers bbPress's types and its closed and hidden statuses, and forces bbPress on.
	 */
	private function bbpress(): void {
		foreach ( array( 'forum', 'topic', 'reply' ) as $type ) {
			register_post_type(
				$type,
				array(
					'public'              => true,
					'exclude_from_search' => true,
				)
			);
		}
		register_post_status( 'closed', array( 'public' => true ) );
		register_post_status(
			'hidden',
			array(
				'public'  => false,
				'private' => true,
			)
		);
		Ancestors::force_bbpress( true );
	}

	private function unbbpress(): void {
		Ancestors::force_bbpress( null );
		foreach ( array( 'forum', 'topic', 'reply' ) as $type ) {
			unregister_post_type( $type );
		}
		global $wp_post_statuses;
		unset( $wp_post_statuses['closed'], $wp_post_statuses['hidden'] );
	}

	public function test_closed_topic_is_a_public_parent_with_bbpress() {
		remove_filter( 'perfsearch_ancestor_types', array( $this, 'checked' ) );
		remove_filter( 'perfsearch_parent_types', array( $this, 'parents' ) );
		$this->bbpress();
		$forum = $this->make( 'forum' );
		$topic = $this->make( 'topic', $forum->ID, array( 'post_status' => 'closed' ) );
		$reply = $this->make( 'reply', $topic->ID );
		$this->assertTrue( Ancestors::visible( $reply ) );
		Ancestors::force_bbpress( false );
		$this->assertFalse( Ancestors::visible( $reply ) );
	}

	public function test_public_statuses_never_admit_private_ones() {
		$this->bbpress();
		add_filter(
			'perfsearch_public_statuses',
			static function () {
				return array( 'private', 'hidden', 'closed', 'draft' );
			}
		);
		$this->assertSame( array( 'publish', 'closed' ), Ancestors::public_statuses() );
	}

	public function test_public_statuses_non_array_gives_the_defaults() {
		$this->bbpress();
		add_filter( 'perfsearch_public_statuses', '__return_false' );
		$this->assertSame( array( 'publish', 'closed' ), Ancestors::public_statuses() );
		Ancestors::force_bbpress( false );
		$this->assertSame( array( 'publish' ), Ancestors::public_statuses() );
	}
}
