<?php
/**
 * Which posts are indexed, and the four texts of a post (SPEC §8 F1, §9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use Performant\SiteSearch\Core\Settings;
use WP_Error;
use WP_Post;

/**
 * Static methods only; reads, writes nothing. The searchable-post rule is the first place where
 * "never reveal text a visitor may not read" (SPEC §6.4) is enforced.
 */
final class Extractor {

	const MAX_TERMS         = 50;
	const MAX_CONTENT_CHARS = 100000;
	const FIELD_KEYS        = array( 'title', 'excerpt', 'terms', 'content', 'comments' );

	/**
	 * Post types a visitor can search for, whatever the owner has ticked.
	 *
	 * @return string[] Slugs, sorted.
	 */
	public static function eligible_types(): array {
		$types = array();
		foreach ( get_post_types( array(), 'objects' ) as $slug => $type ) {
			if ( 'attachment' !== $slug && is_post_type_viewable( $type ) && ! $type->exclude_from_search ) {
				$types[] = (string) $slug;
			}
		}
		if ( Ancestors::bbpress_active() ) {
			foreach ( array( 'topic', 'reply' ) as $slug ) {
				$type = get_post_type_object( $slug );
				if ( $type && is_post_type_viewable( $type ) && ! in_array( $slug, $types, true ) ) {
					$types[] = $slug;
				}
			}
		}
		sort( $types, SORT_STRING );
		return $types;
	}

	/**
	 * Post types that are indexed: the ticked ones that are still eligible, or every eligible one.
	 *
	 * @return string[] Slugs, sorted.
	 */
	public static function indexed_types(): array {
		$eligible = self::eligible_types();
		$settings = get_option( 'perfsearch_settings', array() );
		if ( ! is_array( $settings ) || ! isset( $settings['post_types'] ) ) {
			return $eligible;
		}
		$types = array_values( array_intersect( $eligible, array_map( 'strval', (array) $settings['post_types'] ) ) );
		sort( $types, SORT_STRING );
		return $types;
	}

	/**
	 * Checks the ticked "Search in" types (SPEC §8 F6).
	 *
	 * @param array<int, mixed> $ticked Slugs.
	 * @return string[]|null|WP_Error Sorted slugs to store, or null when every eligible type is ticked.
	 */
	public static function check_types( array $ticked ) {
		$ticked = array_values( array_unique( array_map( 'strval', $ticked ) ) );
		sort( $ticked, SORT_STRING );
		if ( ! $ticked ) {
			return self::types_error( 'perfsearch_no_types', __( 'Choose at least one content type to search.', 'performant-site-search' ) );
		}
		$eligible = self::eligible_types();
		$bad      = array_values( array_diff( $ticked, $eligible ) );
		if ( $bad ) {
			/* translators: %s: a post type slug. */
			$message = sprintf( __( '%s is not a content type that can be searched.', 'performant-site-search' ), $bad[0] );
			return self::types_error( 'perfsearch_bad_type', $message );
		}
		if ( count( $ticked ) === count( $eligible ) ) {
			return null;
		}
		if ( count( $ticked ) > 30 ) {
			return self::types_error( 'perfsearch_too_many_types', __( 'Choose up to 30 content types, or all of them.', 'performant-site-search' ) );
		}
		return $ticked;
	}

	/**
	 * A 400 for the "Search in" field.
	 *
	 * @param string $code    Error code.
	 * @param string $message Plain text.
	 */
	private static function types_error( string $code, string $message ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status' => 400,
				'field'  => 'post_types',
			)
		);
	}

	/**
	 * Public taxonomies of the indexed post types that the terms field reads (not post_format or pa_*).
	 *
	 * @return string[] Slugs, sorted.
	 */
	public static function indexed_taxonomies(): array {
		$found = array();
		foreach ( self::indexed_types() as $type ) {
			foreach ( get_object_taxonomies( $type, 'objects' ) as $slug => $taxonomy ) {
				if ( $taxonomy->public && 'post_format' !== $slug && 0 !== strpos( (string) $slug, 'pa_' ) ) {
					$found[] = (string) $slug;
				}
			}
		}
		$found = array_values( array_unique( $found ) );
		sort( $found, SORT_STRING );
		return $found;
	}

	/**
	 * Whether the post may be in the index. The filter can refuse a post, never admit one.
	 *
	 * @param WP_Post $post The post.
	 * @return bool
	 */
	public static function is_searchable( WP_Post $post ): bool {
		if ( ! in_array( $post->post_type, self::indexed_types(), true )
			|| ! Ancestors::status_is_public( $post->post_type, $post->post_status )
			|| '' !== $post->post_password ) {
			return false;
		}
		// WooCommerce stores "Shop only" and "Hidden" as this term (WC_Product_Data_Store_CPT, SPEC §15).
		if ( 'product' === $post->post_type && has_term( 'exclude-from-search', 'product_visibility', $post ) ) {
			return false;
		}
		if ( self::has_skipped_meta( $post ) ) {
			return false;
		}
		if ( ! Ancestors::visible( $post ) ) {
			return false;
		}
		return (bool) apply_filters( 'perfsearch_index_post', true, $post );
	}

	/**
	 * The custom field names that take a post out of the index when set (SPEC F17).
	 *
	 * @return string[]
	 */
	public static function skip_meta(): array {
		return array_values( array_map( 'strval', (array) Settings::get()['skip_meta'] ) );
	}

	/**
	 * Whether a listed field holds a stored value other than an empty string. Every row of the key counts.
	 *
	 * @param WP_Post $post The post.
	 */
	private static function has_skipped_meta( WP_Post $post ): bool {
		foreach ( self::skip_meta() as $name ) {
			$values = get_post_meta( $post->ID, $name, false );
			foreach ( is_array( $values ) ? $values : array() as $value ) {
				if ( '' !== $value ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Loads the listed fields of a batch of posts in one query, so the searchable rule adds none per post.
	 *
	 * @param int[] $ids Post IDs.
	 */
	public static function prime_meta( array $ids ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( $ids && self::skip_meta() ) {
			update_meta_cache( 'post', $ids );
		}
	}

	/**
	 * Term IDs left out of the "terms" field: the default categories everyone has.
	 *
	 * @return int[] Sorted ascending.
	 */
	public static function skip_terms(): array {
		$ids = array();
		foreach ( array( 'default_category', 'default_product_cat' ) as $option ) {
			$id = (int) get_option( $option, 0 );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * The five field texts of a post.
	 *
	 * @param WP_Post $post       The post.
	 * @param int[]   $skip_terms From skip_terms().
	 * @return array{title:string,excerpt:string,terms:string,content:string,comments:string}
	 */
	public static function fields( WP_Post $post, array $skip_terms ): array {
		$content = Renderer::active() ? Renderer::text( $post ) : wp_strip_all_tags( strip_shortcodes( $post->post_content ) );
		$title   = $post->post_title;
		$terms   = self::terms_text( $post, $skip_terms );
		if ( 'product' === $post->post_type && class_exists( 'WooCommerce' ) ) {
			$terms_list = '' === $terms ? array() : explode( "\n", $terms );
			$product    = self::product_text( $post, self::MAX_TERMS - count( $terms_list ) );
			$title      = $product['title'];
			$terms      = implode( "\n", array_merge( $terms_list, $product['terms'] ) );
		}
		$fields = array(
			'title'    => $title,
			'excerpt'  => $post->post_excerpt,
			'terms'    => $terms,
			'content'  => mb_substr( $content, 0, self::MAX_CONTENT_CHARS, 'UTF-8' ),
			'comments' => self::comments_on() && self::is_searchable( $post ) ? CommentText::for_post( $post ) : '',
		);

		$filtered = apply_filters( 'perfsearch_post_fields', $fields, $post );
		$filtered = is_array( $filtered ) ? $filtered : array();
		$result   = array();
		foreach ( self::FIELD_KEYS as $key ) {
			$value          = $filtered[ $key ] ?? '';
			$result[ $key ] = is_scalar( $value ) ? (string) $value : '';
		}
		return $result;
	}

	/**
	 * Whether the owner searches comments (off by default).
	 */
	public static function comments_on(): bool {
		return (bool) Settings::get()['comments'];
	}

	/**
	 * Names of the post's public terms, one per line.
	 *
	 * @param WP_Post $post       The post.
	 * @param int[]   $skip_terms Term IDs to leave out.
	 * @return string
	 */
	private static function terms_text( WP_Post $post, array $skip_terms ): string {
		$taxonomies = array_values( array_intersect( self::indexed_taxonomies(), get_object_taxonomies( $post->post_type ) ) );
		if ( ! $taxonomies ) {
			return '';
		}
		$terms = wp_get_object_terms( $post->ID, $taxonomies );
		if ( ! is_array( $terms ) ) {
			return '';
		}
		$rows = array();
		foreach ( $terms as $term ) {
			if ( ! in_array( (int) $term->term_id, $skip_terms, true ) ) {
				$rows[ (int) $term->term_id ] = (string) $term->name;
			}
		}
		uksort(
			$rows,
			static function ( $a, $b ) use ( $rows ) {
				$by_name = strcmp( $rows[ $a ], $rows[ $b ] );
				return 0 !== $by_name ? $by_name : $a <=> $b;
			}
		);
		return implode( "\n", array_slice( array_values( $rows ), 0, self::MAX_TERMS ) );
	}

	/**
	 * A product's SKUs for the title text and its attribute values for the terms (SPEC §8 F13).
	 * Reads stored data, not WooCommerce objects, so a variation never borrows the parent's SKU.
	 *
	 * @param WP_Post $product The product.
	 * @param int     $room    How many attribute values still fit in the terms cap.
	 * @return array{title:string,terms:string[]}
	 */
	public static function product_text( WP_Post $product, int $room = self::MAX_TERMS ): array {
		$skus = array( trim( (string) get_post_meta( $product->ID, '_sku', true ) ) );
		$ids  = get_posts(
			array(
				'post_type'      => 'product_variation',
				'post_parent'    => $product->ID,
				'post_status'    => 'publish',
				'orderby'        => array(
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				),
				'posts_per_page' => self::MAX_TERMS,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		if ( $ids ) {
			update_meta_cache( 'post', $ids );
			foreach ( $ids as $id ) {
				$skus[] = trim( (string) get_post_meta( (int) $id, '_sku', true ) );
			}
		}
		$skus = array_values( array_unique( array_filter( $skus, static fn( $sku ) => '' !== $sku ) ) );
		return array(
			'title' => implode( ' ', array_merge( array( $product->post_title ), $skus ) ),
			'terms' => array_slice( self::attribute_values( $product ), 0, max( 0, $room ) ),
		);
	}

	/**
	 * Attribute values in the order of the product's attribute list.
	 *
	 * @param WP_Post $product The product.
	 * @return string[]
	 */
	private static function attribute_values( WP_Post $product ): array {
		$attributes = get_post_meta( $product->ID, '_product_attributes', true );
		$values     = array();
		foreach ( is_array( $attributes ) ? $attributes : array() as $attribute ) {
			if ( ! is_array( $attribute ) ) {
				continue;
			}
			if ( ! empty( $attribute['is_taxonomy'] ) ) {
				$taxonomy = (string) ( $attribute['name'] ?? '' );
				$names    = taxonomy_exists( $taxonomy ) ? wp_get_object_terms( $product->ID, $taxonomy, array( 'fields' => 'names' ) ) : array();
				$values   = array_merge( $values, is_array( $names ) ? array_map( 'strval', $names ) : array() );
				continue;
			}
			$text = html_entity_decode( (string) ( $attribute['value'] ?? '' ), ENT_QUOTES );
			foreach ( explode( '|', $text ) as $value ) {
				if ( '' !== trim( $value ) ) {
					$values[] = trim( $value );
				}
			}
		}
		return $values;
	}
}
