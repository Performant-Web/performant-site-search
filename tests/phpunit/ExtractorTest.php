<?php
/**
 * Covers Extractor (SPEC §8 F1, §12 posts 13 to 17).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Ancestors;
use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Renderer;
use WP_UnitTestCase;

/**
 * One test per acceptance row of the Extractor issue.
 */
class ExtractorTest extends WP_UnitTestCase {

	/**
	 * Whether a product test registered the WooCommerce-shaped types itself.
	 *
	 * @var bool
	 */
	private $registered_products = false;

	public function set_up() {
		parent::set_up();
		register_post_type( 'lab_recipe', array( 'public' => true ) );
		register_post_type(
			'lab_note',
			array(
				'public'              => true,
				'exclude_from_search' => true,
			)
		);
	}

	/**
	 * The shape WooCommerce gives products, so the product rule runs without WooCommerce.
	 * Only the product tests call this: the other tests count the eligible types.
	 */
	private function register_product_types() {
		if ( post_type_exists( 'product' ) ) {
			return;
		}
		$this->registered_products = true;
		register_post_type( 'product', array( 'public' => true ) );
		register_taxonomy( 'product_visibility', 'product', array( 'public' => false ) );
		register_taxonomy(
			'product_cat',
			'product',
			array(
				'public'       => true,
				'hierarchical' => true,
			)
		);
		register_taxonomy( 'product_tag', 'product', array( 'public' => true ) );
	}

	public function tear_down() {
		if ( $this->registered_products ) {
			unregister_taxonomy( 'product_visibility' );
			unregister_taxonomy( 'product_cat' );
			unregister_taxonomy( 'product_tag' );
			unregister_post_type( 'product' );
			$this->registered_products = false;
		}
		Ancestors::force_bbpress( null );
		foreach ( array( 'forum', 'topic', 'reply' ) as $type ) {
			unregister_post_type( $type );
		}
		global $wp_post_statuses;
		unset( $wp_post_statuses['closed'] );
		unregister_post_type( 'lab_recipe' );
		unregister_post_type( 'lab_note' );
		remove_all_filters( 'perfsearch_index_post' );
		remove_all_filters( 'perfsearch_post_fields' );
		remove_shortcode( 'gallery' );
		delete_option( 'perfsearch_settings' );
		parent::tear_down();
	}

	public function test_types_without_a_setting() {
		$this->assertSame( array( 'lab_recipe', 'page', 'post' ), Extractor::eligible_types() );
		$this->assertSame( array( 'lab_recipe', 'page', 'post' ), Extractor::indexed_types() );
	}

	public function test_check_types() {
		$this->assertSame( 'perfsearch_no_types', Extractor::check_types( array() )->get_error_code() );
		$this->assertSame( 'perfsearch_bad_type', Extractor::check_types( array( 'post', 'nope' ) )->get_error_code() );
		$this->assertNull( Extractor::check_types( array( 'post', 'page', 'lab_recipe' ) ) );
		$this->assertSame( array( 'page', 'post' ), Extractor::check_types( array( 'page', 'post', 'post' ) ) );
	}

	public function test_check_types_limit() {
		$slugs = array();
		for ( $i = 0; $i < 29; $i++ ) {
			register_post_type( 'lab_x' . $i, array( 'public' => true ) );
			$slugs[] = 'lab_x' . $i;
		}
		$eligible = Extractor::eligible_types();
		$this->assertCount( 32, $eligible );
		$result = Extractor::check_types( array_slice( $eligible, 0, 31 ) );
		$this->assertSame( 'perfsearch_too_many_types', $result->get_error_code() );
		$this->assertNull( Extractor::check_types( $eligible ) );
		foreach ( $slugs as $slug ) {
			unregister_post_type( $slug );
		}
	}

	public function test_stored_types_drop_the_ones_that_are_gone() {
		update_option( 'perfsearch_settings', array( 'post_types' => array( 'post', 'gone' ) ) );
		$this->assertSame( array( 'post' ), Extractor::indexed_types() );
		update_option( 'perfsearch_settings', array( 'post_types' => array( 'gone' ) ) );
		$this->assertSame( array(), Extractor::indexed_types() );
	}

	public function test_only_a_published_open_post_is_searchable() {
		$this->assertTrue( Extractor::is_searchable( self::factory()->post->create_and_get() ) );
		foreach ( array( 'draft', 'pending', 'private', 'trash' ) as $status ) {
			$post = self::factory()->post->create_and_get( array( 'post_status' => $status ) );
			$this->assertFalse( Extractor::is_searchable( $post ), $status );
		}
		$future = self::factory()->post->create_and_get(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->assertFalse( Extractor::is_searchable( $future ), 'future' );
		$locked = self::factory()->post->create_and_get( array( 'post_password' => 'secret' ) );
		$this->assertFalse( Extractor::is_searchable( $locked ) );
		$note = self::factory()->post->create_and_get( array( 'post_type' => 'lab_note' ) );
		$this->assertFalse( Extractor::is_searchable( $note ) );
	}

	public function test_the_filter_refuses_but_never_admits() {
		add_filter( 'perfsearch_index_post', '__return_false' );
		$this->assertFalse( Extractor::is_searchable( self::factory()->post->create_and_get() ) );
		remove_all_filters( 'perfsearch_index_post' );
		add_filter( 'perfsearch_index_post', '__return_true' );
		$draft = self::factory()->post->create_and_get( array( 'post_status' => 'draft' ) );
		$this->assertFalse( Extractor::is_searchable( $draft ) );
	}

	public function test_terms_leave_out_defaults_formats_and_cap_at_fifty() {
		$id = self::factory()->post->create( array( 'post_category' => array( (int) get_option( 'default_category' ) ) ) );
		wp_set_post_tags( $id, array( 'Baking' ) );
		set_post_format( $id, 'aside' );
		$fields = Extractor::fields( get_post( $id ), Extractor::skip_terms() );
		$this->assertSame( 'Baking', $fields['terms'] );

		$many = self::factory()->post->create();
		$tags = array();
		for ( $i = 1; $i <= 60; $i++ ) {
			$tags[] = sprintf( 'tag%02d', $i );
		}
		wp_set_post_tags( $many, $tags );
		$lines = explode( "\n", Extractor::fields( get_post( $many ), Extractor::skip_terms() )['terms'] );
		$this->assertCount( 50, $lines );
		$this->assertSame( 'tag01', $lines[0] );
		$this->assertSame( 'tag50', $lines[49] );
	}

	public function test_content_loses_shortcodes_and_tags_and_is_cut() {
		add_shortcode( 'gallery', '__return_empty_string' );
		$post = self::factory()->post->create_and_get( array( 'post_content' => '[gallery ids="1"]<p>Fresh <strong>bread</strong></p>' ) );
		$this->assertSame( 'Fresh bread', trim( Extractor::fields( $post, array() )['content'] ) );

		$long = self::factory()->post->create_and_get( array( 'post_content' => str_repeat( 'é', 150000 ) ) );
		$this->assertSame( 100000, mb_strlen( Extractor::fields( $long, array() )['content'], 'UTF-8' ) );
	}

	public function test_with_an_empty_list_the_content_is_v01_and_the_renderer_is_not_entered() {
		update_option( 'perfsearch_settings', array_merge( Settings::defaults(), array( 'render' => array() ) ) );
		add_shortcode( 'perf_extract_draw', static fn() => 'Drawn' );
		$post = self::factory()->post->create_and_get( array( 'post_content' => '[perf_extract_draw]<p>Fresh <strong>bread</strong></p>' ) );
		Renderer::begin( microtime( true ) + 20 );
		$active  = Renderer::active();
		$content = Extractor::fields( $post, array() )['content'];
		Renderer::end();
		remove_shortcode( 'perf_extract_draw' );
		$this->assertFalse( $active );
		$this->assertSame( 'Fresh bread', trim( $content ) );
	}

	public function test_the_fields_filter_is_normalized() {
		add_filter(
			'perfsearch_post_fields',
			static function ( $fields ) {
				$fields['content'] .= ' custom text';
				unset( $fields['excerpt'] );
				$fields['extra'] = 'x';
				return $fields;
			}
		);
		$post   = self::factory()->post->create_and_get( array( 'post_excerpt' => 'Short' ) );
		$fields = Extractor::fields( $post, array() );
		$this->assertSame( array( 'title', 'excerpt', 'terms', 'content', 'comments' ), array_keys( $fields ) );
		$this->assertStringContainsString( 'custom text', $fields['content'] );
		$this->assertSame( '', $fields['excerpt'] );
	}

	public function test_a_product_hidden_from_search_is_not_searchable() {
		$this->register_product_types();
		wp_insert_term( 'exclude-from-search', 'product_visibility' );
		$hidden = self::factory()->post->create(
			array(
				'post_type'   => 'product',
				'post_status' => 'publish',
			)
		);
		wp_set_object_terms( $hidden, 'exclude-from-search', 'product_visibility' );
		$this->assertFalse( Extractor::is_searchable( get_post( $hidden ) ) );

		$shown = self::factory()->post->create_and_get(
			array(
				'post_type'   => 'product',
				'post_status' => 'publish',
			)
		);
		$this->assertTrue( Extractor::is_searchable( $shown ) );
	}

	public function test_a_product_lists_its_category_and_tag_in_terms() {
		$this->register_product_types();
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'product',
				'post_status' => 'publish',
			)
		);
		wp_set_object_terms( $id, 'Bread', 'product_cat' );
		wp_set_object_terms( $id, 'Sourdough', 'product_tag' );
		$fields = Extractor::fields( get_post( $id ), Extractor::skip_terms() );
		$this->assertSame( "Bread\nSourdough", $fields['terms'] );
	}

	public function test_product_visibility_with_woocommerce() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$make = static function ( string $visibility ) {
			$product = new \WC_Product_Simple();
			$product->set_name( 'Loaf' );
			$product->set_status( 'publish' );
			$product->set_catalog_visibility( $visibility );
			$product->save();
			return get_post( $product->get_id() );
		};
		$this->assertTrue( Extractor::is_searchable( $make( 'visible' ) ) );
		$this->assertTrue( Extractor::is_searchable( $make( 'search' ) ) );
		$this->assertFalse( Extractor::is_searchable( $make( 'catalog' ) ) );
		$this->assertFalse( Extractor::is_searchable( $make( 'hidden' ) ) );
		$this->assertContains( (int) get_option( 'default_product_cat' ), Extractor::skip_terms() );
	}

	public function test_indexed_taxonomies_lists_public_ones_only() {
		register_taxonomy( 'pa_color', 'post', array( 'public' => true ) );
		$list = \Performant\SiteSearch\Extractor::indexed_taxonomies();
		$this->assertContains( 'category', $list );
		$this->assertContains( 'post_tag', $list );
		$this->assertNotContains( 'post_format', $list );
		$this->assertNotContains( 'pa_color', $list );
	}

	public function test_comments_field_is_empty_when_off_and_never_read_for_unsearchable_posts() {
		$draft  = self::factory()->post->create_and_get( array( 'post_status' => 'draft' ) );
		$public = self::factory()->post->create_and_get();
		self::factory()->comment->create( array( 'comment_post_ID' => $public->ID, 'comment_content' => 'Delicious' ) );
		$this->assertSame( '', Extractor::fields( $public, array() )['comments'] );
		update_option( 'perfsearch_settings', array( 'comments' => true ) );
		$this->assertSame( 'Delicious', Extractor::fields( $public, array() )['comments'] );
		$queries = 0;
		$count   = static function ( $clauses ) use ( &$queries ) {
			++$queries;
			return $clauses;
		};
		add_filter( 'comments_clauses', $count );
		$this->assertSame( '', Extractor::fields( $draft, array() )['comments'] );
		remove_filter( 'comments_clauses', $count );
		$this->assertSame( 0, $queries );
	}

	public function test_a_listed_field_with_a_value_leaves_the_post_out_and_every_row_counts() {
		$post = self::factory()->post->create_and_get();
		Settings::update( array( 'skip_meta' => array( 'lab_members_only' ) ) );
		add_post_meta( $post->ID, 'lab_members_only', '', false );
		$this->assertTrue( Extractor::is_searchable( $post ) );
		add_post_meta( $post->ID, 'lab_members_only', '1', false );
		$this->assertFalse( Extractor::is_searchable( $post ) );
	}

	public function test_a_field_set_to_zero_counts_as_set_and_an_unlisted_one_does_not() {
		$post = self::factory()->post->create_and_get();
		Settings::update( array( 'skip_meta' => array( 'lab_members_only' ) ) );
		update_post_meta( $post->ID, 'other_key', '1' );
		$this->assertTrue( Extractor::is_searchable( $post ) );
		update_post_meta( $post->ID, 'lab_members_only', '0' );
		$this->assertFalse( Extractor::is_searchable( $post ) );
	}

	public function test_a_batch_reads_the_listed_fields_in_one_query() {
		global $wpdb;
		Settings::update( array( 'skip_meta' => array( 'a_key', 'b_key' ) ) );
		$ids = self::factory()->post->create_many( 100 );
		foreach ( $ids as $id ) {
			clean_post_cache( $id );
		}
		$posts = array_map( 'get_post', $ids );
		$meta  = 0;
		$count = static function ( $query ) use ( &$meta, $wpdb ) {
			if ( false !== strpos( $query, $wpdb->postmeta ) ) {
				++$meta;
			}
			return $query;
		};
		add_filter( 'query', $count );
		Extractor::prime_meta( $ids );
		foreach ( $posts as $post ) {
			Extractor::is_searchable( $post );
		}
		remove_filter( 'query', $count );
		$this->assertSame( 1, $meta );
	}

	private function product_with_sku( string $title, string $sku ) {
		$id = self::factory()->post->create( array( 'post_type' => 'product', 'post_title' => $title ) );
		update_post_meta( $id, '_sku', $sku );
		return get_post( $id );
	}

	private function add_variation( int $product_id, string $sku, int $order = 0, string $status = 'publish' ) {
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'product_variation',
				'post_parent' => $product_id,
				'post_status' => $status,
				'menu_order'  => $order,
			)
		);
		update_post_meta( $id, '_sku', $sku );
		return $id;
	}

	public function test_product_sku_is_added_to_the_title_text() {
		$this->register_product_types();
		register_post_type( 'product_variation', array( 'public' => false ) );
		$product = $this->product_with_sku( 'Bread knife', ' BK-100 ' );
		$text    = Extractor::product_text( $product )['title'];
		$this->assertSame( 'Bread knife BK-100', $text );
		$this->assertSame( array( 'bread', 'knife', 'bk', '100' ), \Performant\SiteSearch\Tokenizer::words( $text ) );
		$this->assertSame( 'Bread knife', $product->post_title );
		unregister_post_type( 'product_variation' );
	}

	public function test_variation_skus_are_added_once_and_private_ones_are_not() {
		$this->register_product_types();
		register_post_type( 'product_variation', array( 'public' => false ) );
		$product = $this->product_with_sku( 'Knife', 'BK-1' );
		$this->add_variation( $product->ID, 'BK-200' );
		$this->add_variation( $product->ID, '' );
		$this->add_variation( $product->ID, 'BK-200' );
		$this->add_variation( $product->ID, 'BK-1' );
		$this->add_variation( $product->ID, 'BK-300', 0, 'private' );
		$text = Extractor::product_text( $product )['title'];
		$this->assertSame( 1, substr_count( $text, 'BK-200' ) );
		$this->assertSame( 'Knife BK-1 BK-200', $text );
		$this->assertStringNotContainsString( 'BK-300', $text );
		unregister_post_type( 'product_variation' );
	}

	public function test_only_the_first_50_variations_by_menu_order_then_id_are_added() {
		$this->register_product_types();
		register_post_type( 'product_variation', array( 'public' => false ) );
		$product = $this->product_with_sku( 'Knife', '' );
		for ( $i = 1; $i <= 55; $i++ ) {
			$this->add_variation( $product->ID, sprintf( 'V-%02d', $i ), 100 - $i );
		}
		$words = explode( ' ', Extractor::product_text( $product )['title'] );
		array_shift( $words );
		$this->assertCount( 50, $words );
		$this->assertContains( 'V-55', $words );
		$this->assertContains( 'V-06', $words );
		$this->assertNotContains( 'V-05', $words );
		$this->assertSame( 'V-55', $words[0] );
		unregister_post_type( 'product_variation' );
	}

	public function test_attribute_terms_and_custom_values_join_the_terms_within_the_cap() {
		$this->register_product_types();
		register_taxonomy( 'pa_material', 'product', array( 'public' => true ) );
		$product = $this->product_with_sku( 'Knife', '' );
		wp_set_object_terms( $product->ID, array( 'Stainless' ), 'pa_material' );
		update_post_meta(
			$product->ID,
			'_product_attributes',
			array(
				'pa_material' => array( 'name' => 'pa_material', 'is_taxonomy' => 1, 'value' => '' ),
				'colour'      => array( 'name' => 'Colour', 'is_taxonomy' => 0, 'value' => 'Red | Blue |' ),
				'gone'        => array( 'name' => 'pa_gone', 'is_taxonomy' => 1, 'value' => '' ),
			)
		);
		$this->assertSame( array( 'Stainless', 'Red', 'Blue' ), Extractor::product_text( $product )['terms'] );
		$this->assertSame( array( 'Stainless' ), Extractor::product_text( $product, 1 )['terms'] );
		$this->assertSame( array(), Extractor::product_text( $product, 0 )['terms'] );
		update_post_meta( $product->ID, '_product_attributes', 'junk' );
		$this->assertSame( array(), Extractor::product_text( $product )['terms'] );
		unregister_taxonomy( 'pa_material' );
	}

	public function test_a_hidden_product_gives_no_fields_and_a_post_is_unchanged() {
		$this->register_product_types();
		$product = $this->product_with_sku( 'Knife', 'BK-9' );
		wp_set_object_terms( $product->ID, array( 'exclude-from-search' ), 'product_visibility' );
		$this->assertFalse( Extractor::is_searchable( $product ) );
		$post = self::factory()->post->create_and_get( array( 'post_title' => 'Plain' ) );
		$this->assertSame( 'Plain', Extractor::fields( $post, array() )['title'] );
	}

	private function bbpress( bool $active ): void {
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
		Ancestors::force_bbpress( $active );
	}

	public function test_bbpress_types_are_eligible_only_when_active() {
		$this->bbpress( true );
		$types = Extractor::eligible_types();
		$this->assertContains( 'topic', $types );
		$this->assertContains( 'reply', $types );
		$this->assertNotContains( 'forum', $types );
		Ancestors::force_bbpress( false );
		$types = Extractor::eligible_types();
		$this->assertSame( array(), array_intersect( $types, array( 'forum', 'topic', 'reply' ) ) );
	}

	public function test_a_closed_topic_is_searchable_with_bbpress_but_a_closed_post_is_not() {
		$this->bbpress( true );
		$forum = self::factory()->post->create( array( 'post_type' => 'forum' ) );
		$topic = self::factory()->post->create_and_get(
			array(
				'post_type'   => 'topic',
				'post_status' => 'closed',
				'post_parent' => $forum,
			)
		);
		$this->assertTrue( Extractor::is_searchable( $topic ) );
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'closed' ) );
		$this->assertFalse( Extractor::is_searchable( $post ) );
		Ancestors::force_bbpress( false );
		$this->assertFalse( Extractor::is_searchable( $post ) );
	}
}
