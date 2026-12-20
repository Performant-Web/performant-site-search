<?php
/**
 * The search fixture (SPEC §12): the 17 lab posts, by row number.
 *
 * Run it with `wp eval-file`, which prints the map of row number to post ID as JSON, or load it in
 * PHPUnit and call perfsearch_lab_create_fixture(). tests/ never ships (.distignore).
 *
 * @package Performant\SiteSearch
 */

if ( ! function_exists( 'perfsearch_lab_create_fixture' ) ) {

	/**
	 * Deletes every post, page and attachment, then creates the 17 rows in order.
	 *
	 * @return array<int, int> Row number => post ID.
	 */
	function perfsearch_lab_create_fixture(): array {
		foreach ( array( 'lab_recipe', 'lab_note' ) as $type ) {
			if ( ! post_type_exists( $type ) ) {
				register_post_type(
					$type,
					array(
						'public'              => true,
						'exclude_from_search' => 'lab_note' === $type,
					)
				);
			}
		}
		$old = get_posts(
			array(
				'post_type'        => array( 'post', 'page', 'attachment', 'lab_recipe', 'lab_note' ),
				'post_status'      => array_values( get_post_stati() ),
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		foreach ( $old as $id ) {
			wp_delete_post( (int) $id, true );
		}

		$ids = array();
		foreach ( perfsearch_lab_rows() as $row => $data ) {
			$post = array(
				'post_type'    => $data[0],
				'post_status'  => $data[1],
				'post_title'   => $data[2],
				'post_content' => $data[3] . ' More on the blog.',
			);
			if ( 14 === $row ) {
				$post['post_password'] = 'lab';
			}
			if ( '' !== $data[4] ) {
				$post['tags_input'] = array( $data[4] );
			}
			$ids[ $row ] = (int) wp_insert_post( $post );
		}
		wp_trash_post( $ids[17] );
		return $ids;
	}

	/**
	 * The table of SPEC §12: type, status, title, content, tag.
	 *
	 * @return array<int, array{0: string, 1: string, 2: string, 3: string, 4: string}>
	 */
	function perfsearch_lab_rows(): array {
		return array(
			1  => array( 'post', 'publish', 'Sourdough bread for beginners', 'A slow recipe for sourdough bread with flour, water and salt.', 'Baking' ),
			2  => array( 'post', 'publish', 'Banana bread', 'A quick recipe with ripe bananas.', 'Baking' ),
			3  => array( 'page', 'publish', 'About the bakery', 'We bake sourdough every morning.', '' ),
			4  => array( 'post', 'publish', 'Gardening in spring', 'Plant tomatoes after the last frost.', '' ),
			5  => array( 'post', 'publish', 'Tomato soup', 'A recipe for soup, with bread on the side.', '' ),
			6  => array( 'post', 'publish', 'Winter soup', 'Carrots, leeks and potatoes.', '' ),
			7  => array( 'page', 'publish', 'Contact', 'Call the bakery or write to us.', '' ),
			8  => array( 'post', 'publish', 'Café opening hours', 'The café opens at eight.', '' ),
			9  => array( 'post', 'publish', 'Compost for beginners', 'Leaves, peelings and patience.', '' ),
			10 => array( 'post', 'publish', 'Autumn planting', 'Garlic and onions go in before winter.', '' ),
			11 => array( 'lab_recipe', 'publish', 'Flatbread', 'Flour, water, salt and a hot pan.', '' ),
			12 => array( 'post', 'publish', 'Newsletter', 'Every month, news from the bakery and the garden.', '' ),
			13 => array( 'post', 'draft', 'Secret sourdough starter', 'Feed the starter daily.', '' ),
			14 => array( 'post', 'publish', 'Sourdough for members', 'Members only.', '' ),
			15 => array( 'post', 'private', 'Sourdough staff rota', 'Who bakes when.', '' ),
			16 => array( 'lab_note', 'publish', 'Sourdough notes', 'Notes.', '' ),
			17 => array( 'post', 'publish', 'Old sourdough post', 'Gone.', '' ),
		);
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	echo wp_json_encode( perfsearch_lab_create_fixture() ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput
}
