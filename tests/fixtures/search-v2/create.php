<?php
/**
 * The v0.2 search fixture (SPEC §12): the 14 lab posts V1 to V14, by row number.
 *
 * Run it with `wp eval-file`, which prints the map of row number to post ID as JSON, or load it in
 * PHPUnit and call perfsearch_lab_create_fixture_v2(). Never load it with the v0.1 fixture.
 * tests/ never ships (.distignore).
 *
 * @package Performant\SiteSearch
 */

if ( ! function_exists( 'perfsearch_lab_create_fixture_v2' ) ) {

	/**
	 * Deletes every post, page and attachment, then creates the 14 rows in order.
	 *
	 * @return array<int, int> Row number => post ID.
	 */
	function perfsearch_lab_create_fixture_v2(): array {
		$types = array( 'post', 'page', 'attachment', 'lab_recipe', 'lab_note', 'lab_forum', 'lab_topic', 'lab_reply' );
		$old   = get_posts(
			array(
				'post_type'        => $types,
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
		foreach ( perfsearch_lab_rows_v2() as $row => $data ) {
			$post = array(
				'post_type'    => $data[0],
				'post_status'  => 'publish',
				'post_title'   => $data[1],
				'post_content' => $data[2] . ' More on the blog.',
			);
			if ( 11 === $row || 12 === $row || 13 === $row ) {
				$when                   = 11 === $row ? strtotime( '-3 years' ) : time();
				$post['post_date']      = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $when ) );
				$post['post_date_gmt']  = gmdate( 'Y-m-d H:i:s', $when );
			}
			$ids[ $row ] = (int) wp_insert_post( $post );
		}
		update_post_meta( $ids[10], 'lab_members_only', '1' );
		perfsearch_lab_add_comments_v2( $ids[7] );
		return $ids;
	}

	/**
	 * The comments of V7: one approved, a pending, a spam, a trashed and a pingback.
	 *
	 * @param int $post_id V7's ID.
	 */
	function perfsearch_lab_add_comments_v2( int $post_id ): void {
		$comments = array(
			array( 'Delicious with saffron', '1', 'comment' ),
			array( 'Pending note', '0', 'comment' ),
			array( 'Spam note', 'spam', 'comment' ),
			array( 'Trashed note', 'trash', 'comment' ),
			array( 'Pingback note', '1', 'pingback' ),
		);
		foreach ( $comments as $c ) {
			wp_insert_comment(
				array(
					'comment_post_ID'      => $post_id,
					'comment_content'      => $c[0],
					'comment_approved'     => $c[1],
					'comment_type'         => $c[2],
					'comment_author'       => 'Zed',
					'comment_author_email' => 'zed@example.com',
				)
			);
		}
	}

	/**
	 * The table of SPEC §12 (v0.2): type, title, content.
	 *
	 * @return array<int, array{0: string, 1: string, 2: string}>
	 */
	function perfsearch_lab_rows_v2(): array {
		return array(
			1  => array( 'post', 'Red fox', 'A red fox crossed the road.' ),
			2  => array( 'post', 'Fox red', 'A fox with a red scarf.' ),
			3  => array( 'post', 'Hound', 'The old hound sleeps by the fire.' ),
			4  => array( 'post', 'Garden notes', 'Plant leeks in spring. Leeks like rich soil.' ),
			5  => array( 'post', 'Leeks', 'A short note.' ),
			6  => array( 'page', 'Opening hours', 'We open at nine.' ),
			7  => array( 'post', 'Quail eggs', 'Boil for four minutes.' ),
			8  => array( 'post', 'Shortcode post', '[perf_lab_note] [perf_lab_members]x[/perf_lab_members] [perf_lab_http] [perf_lab_boom]' ),
			9  => array( 'post', '日本語のパン', '毎朝パンを焼きます。' ),
			10 => array( 'post', 'Pantry', 'Quince jam.' ),
			11 => array( 'post', 'Pepper notes', 'Pepper, salt and oil.' ),
			12 => array( 'post', 'Pepper notes', 'Pepper, salt and oil.' ),
			13 => array( 'page', 'Pepper notes', 'Pepper, salt and oil.' ),
			14 => array( 'post', 'Automobile care', 'Wash the automobile.' ),
		);
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	echo wp_json_encode( perfsearch_lab_create_fixture_v2() ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput
}
