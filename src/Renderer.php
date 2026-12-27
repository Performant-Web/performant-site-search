<?php
/**
 * Draws the shortcodes and dynamic blocks the owner listed, while indexing (SPEC §8 F11).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Settings;
use Throwable;
use WP_Block_Type_Registry;
use WP_Error;
use WP_Post;

/**
 * Draws only inside a window a job batch opens with begin() and closes with end(): logged out, with
 * outside HTTP requests refused (Must never 1 and 7). Outside the window nothing is drawn.
 */
final class Renderer {

	const MAX_DRAWS = 20;
	const MAX_CHARS = 50000;

	/**
	 * How many batches have the window open.
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * The batch's deadline, Unix time with microseconds.
	 *
	 * @var float
	 */
	private static $deadline = 0.0;

	/**
	 * The user to put back at end().
	 *
	 * @var int
	 */
	private static $user = 0;

	/**
	 * Draws made for the post being worked.
	 *
	 * @var int
	 */
	private static $draws = 0;

	/**
	 * Whether the post being worked already has its failure recorded.
	 *
	 * @var bool
	 */
	private static $failed = false;

	/**
	 * Opens the drawing window: no user, no outside requests.
	 *
	 * @param float $deadline Unix time with microseconds, after which nothing more is drawn.
	 */
	public static function begin( float $deadline ): void {
		if ( 0 === self::$depth ) {
			self::$user     = get_current_user_id();
			self::$deadline = $deadline;
			wp_set_current_user( 0 );
			add_filter( 'pre_http_request', array( self::class, 'refuse_http' ), PHP_INT_MAX );
		}
		++self::$depth;
	}

	/**
	 * Closes the window and puts the user back.
	 */
	public static function end(): void {
		if ( self::$depth < 1 ) {
			return;
		}
		--self::$depth;
		if ( 0 === self::$depth ) {
			remove_filter( 'pre_http_request', array( self::class, 'refuse_http' ), PHP_INT_MAX );
			wp_set_current_user( self::$user );
		}
	}

	/**
	 * Whether posts are drawn now: a window is open and the list is not empty.
	 */
	public static function active(): bool {
		return self::$depth > 0 && array() !== self::listed();
	}

	/**
	 * Refuses every outside request.
	 *
	 * @param mixed $pre Unused.
	 * @return WP_Error
	 */
	public static function refuse_http( $pre = false ) {
		unset( $pre );
		return new WP_Error( 'perfsearch_render_http', 'Requests are refused while indexing.' );
	}

	/**
	 * The text of a post with the listed shortcodes and blocks drawn, not yet cut.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function text( WP_Post $post ): string {
		self::$draws  = 0;
		self::$failed = false;
		$listed       = self::listed();
		$tags         = array_values( array_filter( $listed, 'shortcode_exists' ) );
		$content      = $post->post_content;
		if ( $tags ) {
			$content = (string) preg_replace_callback(
				'/' . get_shortcode_regex( $tags ) . '/',
				static fn( array $found ): string => self::shortcode( $found, $post ),
				$content
			);
		}
		$text   = wp_strip_all_tags( strip_shortcodes( $content ) );
		$parsed = parse_blocks( $post->post_content );
		foreach ( self::blocks( $parsed, $listed, $post ) as $drawn ) {
			$text .= "\n" . $drawn;
		}
		return $text;
	}

	/**
	 * The stored list of tags and block names.
	 *
	 * @return string[]
	 */
	private static function listed(): array {
		return array_values( array_map( 'strval', (array) Settings::get()['render'] ) );
	}

	/**
	 * One shortcode use found by the regex.
	 *
	 * @param string[] $found Regex groups.
	 * @param WP_Post  $post  The post.
	 */
	private static function shortcode( array $found, WP_Post $post ): string {
		if ( '[' === $found[1] && ']' === $found[6] ) {
			return $found[0]; // An escaped use: left as stored, as v0.1 does.
		}
		// The regex always gives seven groups.
		// Only this use is drawn: do_shortcode() would also run the unlisted tags nested in it.
		// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found
		$draw = static fn(): string => (string) do_shortcode_tag( $found ); // @phpstan-ignore argument.type
		return self::draw( $draw, $post );
	}

	/**
	 * Draws each listed dynamic block, at any depth, in document order.
	 *
	 * @param array<int|string, mixed> $blocks Parsed blocks.
	 * @param string[]                 $listed The list.
	 * @param WP_Post                  $post   The post.
	 * @return string[]
	 */
	private static function blocks( array $blocks, array $listed, WP_Post $post ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			if ( '' !== $name && in_array( $name, $listed, true ) && self::is_dynamic( $name ) ) {
				$text = self::draw( static fn(): string => (string) render_block( $block ), $post );
				if ( '' !== trim( $text ) ) {
					$out[] = $text;
				}
				continue;
			}
			$out = array_merge( $out, self::blocks( (array) ( $block['innerBlocks'] ?? array() ), $listed, $post ) );
		}
		return $out;
	}

	/**
	 * Whether the name is a registered dynamic block.
	 *
	 * @param string $name Block name.
	 */
	private static function is_dynamic( string $name ): bool {
		$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );
		return null !== $type && $type->is_dynamic();
	}

	/**
	 * Runs one draw within the limits; a failed or refused draw gives an empty string.
	 *
	 * @param callable $draw Returns the drawn markup.
	 * @param WP_Post  $post The post.
	 */
	private static function draw( callable $draw, WP_Post $post ): string {
		if ( self::$draws >= self::MAX_DRAWS || microtime( true ) >= self::$deadline ) {
			return '';
		}
		++self::$draws;
		$level = ob_get_level();
		ob_start();
		try {
			$html = $draw();
		} catch ( Throwable $e ) {
			self::record( $e, $post );
			$html = '';
		}
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		return mb_substr( wp_strip_all_tags( $html ), 0, self::MAX_CHARS, 'UTF-8' );
	}

	/**
	 * Records a failed draw, once a post.
	 *
	 * @param Throwable $e    What was thrown.
	 * @param WP_Post   $post The post.
	 */
	private static function record( Throwable $e, WP_Post $post ): void {
		if ( self::$failed ) {
			return;
		}
		self::$failed = true;
		Events::failure( 'render', $e->getMessage(), array( 'object' => (string) $post->ID ) );
	}
}
