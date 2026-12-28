<?php
/**
 * Covers the site-search lab and the search fixture (SPEC §12).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\Lab\Lab;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/e2e/fixtures/search-lab.php';
require_once dirname( __DIR__ ) . '/fixtures/search/create.php';
require_once dirname( __DIR__ ) . '/fixtures/search-v2/create.php';

/**
 * Tests for the lab and the fixture.
 */
class LabTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		Lock::clear();
		Lab::off();
		add_filter( 'query', array( Lab::class, 'filter_query' ), 0 );
	}

	public function tear_down() {
		Lab::off();
		remove_filter( 'query', array( Lab::class, 'filter_query' ), 0 );
		Lock::clear();
		parent::tear_down();
	}

	public function test_fixture_creates_exactly_the_17_rows() {
		$ids = perfsearch_lab_create_fixture();
		$this->assertSame( range( 1, 17 ), array_keys( $ids ) );
		$sorted = $ids;
		sort( $sorted );
		$this->assertSame( array_values( $ids ), $sorted );
		$this->assertCount( 17, array_unique( $ids ) );

		$all = get_posts(
			array(
				'post_type'        => array( 'post', 'page', 'attachment', 'lab_recipe', 'lab_note' ),
				'post_status'      => array_values( get_post_stati() ),
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		$this->assertCount( 17, $all );

		foreach ( range( 1, 12 ) as $row ) {
			$this->assertSame( 'publish', get_post_status( $ids[ $row ] ), "row $row" );
			$this->assertSame( '', get_post( $ids[ $row ] )->post_password, "row $row" );
		}
		$this->assertSame( 'draft', get_post_status( $ids[13] ) );
		$this->assertSame( 'lab', get_post( $ids[14] )->post_password );
		$this->assertSame( 'private', get_post_status( $ids[15] ) );
		$this->assertSame( 'lab_note', get_post_type( $ids[16] ) );
		$this->assertSame( 'trash', get_post_status( $ids[17] ) );
		$this->assertSame( 'lab_recipe', get_post_type( $ids[11] ) );

		$default = array( (int) get_option( 'default_category' ) );
		foreach ( $ids as $row => $id ) {
			$this->assertStringEndsWith( 'More on the blog.', get_post( $id )->post_content, "row $row" );
			if ( 'post' === get_post_type( $id ) ) {
				$this->assertSame( $default, wp_get_post_categories( $id ), "row $row" );
			}
			$tags = wp_get_post_tags( $id, array( 'fields' => 'names' ) );
			$this->assertSame( in_array( $row, array( 1, 2 ), true ) ? array( 'Baking' ) : array(), $tags, "row $row" );
		}
	}

	public function test_fail_pattern_hits_only_matching_statements_of_ours() {
		global $wpdb;
		$postings = Tables::name( 'postings' );
		$terms    = Tables::name( 'terms' );
		Lab::set( 'fail', 'INSERT INTO \S*perfsearch_postings' );

		$wpdb->suppress_errors( true );
		$this->assertFalse( $wpdb->query( "INSERT INTO $postings (term_id, post_id) VALUES (1, 1)" ) );
		$this->assertNotSame( '', $wpdb->last_error );
		$wpdb->suppress_errors( false );

		$this->assertSame( 1, $wpdb->query( "INSERT INTO $terms (term, len) VALUES ('bread', 5)" ) );
		$wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
		$this->assertSame( '', $wpdb->last_error );

		Lab::off();
		$this->assertSame( 1, $wpdb->query( "INSERT INTO $postings (term_id, post_id) VALUES (1, 1)" ) );
	}

	public function test_drop_removes_one_table() {
		Lab::drop( 'postings' );
		$this->assertSame( array( 'postings' ), Tables::missing() );
	}

	public function test_clock_offset_expires_a_fresh_lock() {
		$this->assertNotNull( Lock::take( 'build' ) );
		$this->assertNull( Lock::take( 'other' ), 'offset 0' );
		Lab::set( 'clock', 360 );
		$this->assertNotNull( Lock::take( 'other' ), 'offset 360' );
	}

	public function test_fatal_after_counts_heartbeat_updates() {
		global $wpdb;
		Lab::set( 'fatal_after', 3 );
		$token = Lock::take( 'build' );
		$this->assertNotNull( $token );
		$this->assertTrue( Lock::heartbeat( $token ) );
		$this->assertTrue( Lock::heartbeat( $token ) );
		$this->assertSame( 2, Lab::settings()['heartbeats'] );
		$this->assertSame( 3, Lab::settings()['fatal_after'] );
		unset( $wpdb );
	}

	public function test_no_option_changes_no_statement() {
		$sql = 'SELECT * FROM ' . Tables::name( 'postings' ) . ' WHERE 1 = 1';
		$this->assertSame( $sql, Lab::filter_query( $sql ) );
		$this->assertFalse( get_option( Lab::OPTION ) );
	}

	public function test_v2_fixture_creates_the_14_rows() {
		Lab::register_forum_types();
		$ids = perfsearch_lab_create_fixture_v2();
		$this->assertSame( range( 1, 14 ), array_keys( $ids ) );
		$sorted = $ids;
		sort( $sorted );
		$this->assertSame( array_values( $ids ), $sorted );

		$all = get_posts(
			array(
				'post_type'        => 'any',
				'post_status'      => array_values( get_post_stati() ),
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		$this->assertCount( 14, $all );
		$this->assertSame( 'page', get_post_type( $ids[13] ) );
		$this->assertSame( '1', get_post_meta( $ids[10], 'lab_members_only', true ) );

		$approved = get_comments( array( 'post_id' => $ids[7], 'status' => 'approve', 'type' => 'comment' ) );
		$this->assertCount( 1, $approved );
		$this->assertSame( 'Delicious with saffron', $approved[0]->comment_content );
		global $wpdb;
		$this->assertSame( '5', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID = %d", $ids[7] ) ) );

		$expected = gmdate( 'Y-m-d', strtotime( '-3 years' ) );
		$this->assertSame( $expected, substr( get_post( $ids[11] )->post_date_gmt, 0, 10 ) );
		$this->assertSame( gmdate( 'Y-m-d' ), substr( get_post( $ids[12] )->post_date_gmt, 0, 10 ) );
		$this->assertSame( gmdate( 'Y-m-d' ), substr( get_post( $ids[13] )->post_date_gmt, 0, 10 ) );
		foreach ( $ids as $row => $id ) {
			$this->assertStringEndsWith( 'More on the blog.', get_post( $id )->post_content, "row $row" );
		}
	}

	public function test_v2_shortcodes_and_types() {
		Lab::register_shortcodes();
		Lab::register_forum_types();
		wp_set_current_user( 0 );
		$this->assertSame( 'Saffron note', do_shortcode( '[perf_lab_note]' ) );
		$this->assertSame( '', do_shortcode( '[perf_lab_members]x[/perf_lab_members]' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'Garnet', do_shortcode( '[perf_lab_members]x[/perf_lab_members]' ) );
		$this->expectException( \RuntimeException::class );
		do_shortcode( '[perf_lab_boom]' );
	}

	public function test_v2_forum_types_are_registered() {
		Lab::register_forum_types();
		foreach ( array( 'lab_forum', 'lab_topic', 'lab_reply' ) as $type ) {
			$this->assertTrue( post_type_exists( $type ), $type );
		}
		$this->assertTrue( is_post_type_hierarchical( 'lab_forum' ) );
		$this->assertFalse( is_post_type_hierarchical( 'lab_topic' ) );
	}

	public function test_forum_types_switch_names_the_lab_types_until_off() {
		$this->assertSame( array( 'topic', 'reply' ), Lab::ancestor_types( array( 'topic', 'reply' ) ) );
		$this->assertSame( array( 'forum', 'topic' ), Lab::parent_types( array( 'forum', 'topic' ) ) );
		Lab::set( 'forum_types', true );
		$this->assertSame( array( 'lab_topic', 'lab_reply' ), Lab::ancestor_types( array( 'topic', 'reply' ) ) );
		$this->assertSame( array( 'lab_forum', 'lab_topic' ), Lab::parent_types( array( 'forum', 'topic' ) ) );
		Lab::off();
		$this->assertSame( array( 'topic', 'reply' ), Lab::ancestor_types( array( 'topic', 'reply' ) ) );
	}
}
