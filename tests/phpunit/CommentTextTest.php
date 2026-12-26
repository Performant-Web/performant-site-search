<?php
/**
 * Covers CommentText (SPEC §8 F10, §12).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\CommentText;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class CommentTextTest extends WP_UnitTestCase {

	private function add( int $post_id, string $text, array $extra = array() ): int {
		return self::factory()->comment->create(
			array_merge(
				array(
					'comment_post_ID'  => $post_id,
					'comment_content'  => $text,
					'comment_approved' => '1',
				),
				$extra
			)
		);
	}

	public function test_only_approved_comments_without_personal_data() {
		$post = self::factory()->post->create_and_get();
		$this->add( $post->ID, 'Delicious <b>bread</b>', array( 'comment_author' => 'Zed', 'comment_author_email' => 'zed@example.com', 'comment_author_url' => 'http://zed.example.com' ) );
		$this->add( $post->ID, 'pendingword', array( 'comment_approved' => '0' ) );
		$this->add( $post->ID, 'spamword', array( 'comment_approved' => 'spam' ) );
		$this->add( $post->ID, 'trashword', array( 'comment_approved' => 'trash' ) );
		$this->add( $post->ID, 'pingword', array( 'comment_type' => 'pingback' ) );
		$this->assertSame( 'Delicious bread', CommentText::for_post( $post ) );
	}

	public function test_first_hundred_oldest_first() {
		$post = self::factory()->post->create_and_get();
		for ( $i = 1; $i <= 101; $i++ ) {
			$this->add( $post->ID, 'word' . $i, array( 'comment_date_gmt' => gmdate( 'Y-m-d H:i:s', 1700000000 + $i ), 'comment_date' => gmdate( 'Y-m-d H:i:s', 1700000000 + $i ) ) );
		}
		$lines = explode( "\n", CommentText::for_post( $post ) );
		$this->assertCount( 100, $lines );
		$this->assertSame( 'word1', $lines[0] );
		$this->assertNotContains( 'word101', $lines );
	}

	public function test_cut_at_20000_characters() {
		$post = self::factory()->post->create_and_get();
		$this->add( $post->ID, str_repeat( 'a', 30000 ) );
		$this->assertSame( 20000, mb_strlen( CommentText::for_post( $post ) ) );
	}
}
