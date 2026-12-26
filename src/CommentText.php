<?php
/**
 * The text of a post's approved comments, for the comments field (SPEC §8 F10).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use WP_Post;

/**
 * Static methods only. Reads comment_content and nothing else: never a name, an email, an address or a link.
 */
final class CommentText {

	const MAX_COMMENTS = 100;
	const MAX_CHARS    = 20000;

	/**
	 * Approved comments, oldest first, one per line, cut to 20,000 characters.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public static function for_post( WP_Post $post ): string {
		$comments = get_comments(
			array(
				'post_id'                   => (int) $post->ID,
				'status'                    => 'approve',
				// The empty type is a comment written before WordPress 5.5.
				'type__in'                  => array( 'comment', '' ),
				'orderby'                   => array(
					'comment_date_gmt' => 'ASC',
					'comment_ID'       => 'ASC',
				),
				'number'                    => self::MAX_COMMENTS,
				'no_found_rows'             => true,
				'update_comment_meta_cache' => false,
			)
		);
		$lines    = array();
		foreach ( (array) $comments as $comment ) {
			$lines[] = wp_strip_all_tags( (string) $comment->comment_content );
		}
		return mb_substr( implode( "\n", $lines ), 0, self::MAX_CHARS, 'UTF-8' );
	}
}
