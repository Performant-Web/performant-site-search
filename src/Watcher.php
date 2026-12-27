<?php
/**
 * Notes the posts and terms WordPress says changed and queues them at shutdown (SPEC §8 F2).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Jobs\IndexJob;
use WP_Error;
use WP_Post;

/**
 * Nothing is indexed in the request that saves a post: IDs are kept in memory and written once at shutdown.
 */
final class Watcher {

	/** Seconds between two queue failures in the event log. */
	const FAILURE_EVERY = 3600;

	/** Meta keys that change what a WooCommerce product is searched by (SPEC F13). */
	const PRODUCT_META = array( '_sku', '_product_attributes' );

	/**
	 * Post IDs seen this request, as keys.
	 *
	 * @var array<int, true>
	 */
	private static array $posts = array();

	/**
	 * Term-taxonomy IDs seen this request, as keys.
	 *
	 * @var array<int, true>
	 */
	private static array $terms = array();

	/**
	 * Parent post IDs whose descendants must be checked, as keys.
	 *
	 * @var array<int, true>
	 */
	private static array $parents = array();

	/**
	 * Whether the shutdown callback is added.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Adds the hooks.
	 */
	public static function register(): void {
		add_action( 'wp_after_insert_post', array( self::class, 'post_saved' ), 10, 1 );
		add_action( 'transition_post_status', array( self::class, 'post_transitioned' ), 10, 3 );
		add_action( 'post_updated', array( self::class, 'post_updated' ), 10, 3 );
		add_action( 'deleted_post', array( self::class, 'post_deleted' ), 10, 2 );
		add_action( 'set_object_terms', array( self::class, 'object_changed' ), 10, 1 );
		add_action( 'deleted_term_relationships', array( self::class, 'object_changed' ), 10, 1 );
		add_action( 'perfsearch_queue_post', array( self::class, 'queue_post' ), 10, 1 );
		add_action( 'wp_insert_comment', array( self::class, 'comment_changed' ), 10, 2 );
		add_action( 'edit_comment', array( self::class, 'comment_changed' ), 10, 2 );
		add_action( 'transition_comment_status', array( self::class, 'comment_transitioned' ), 10, 3 );
		add_action( 'deleted_comment', array( self::class, 'comment_changed' ), 10, 2 );
		add_action( 'edited_term', array( self::class, 'term_edited' ), 10, 3 );
		add_action( 'added_post_meta', array( self::class, 'meta_changed' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'meta_changed' ), 10, 3 );
		add_action( 'deleted_post_meta', array( self::class, 'meta_changed' ), 10, 3 );
		// WooCommerce's hook names, which this plugin does not own. Without WooCommerce they never fire (SPEC F13).
		foreach ( array( 'woocommerce_update_product', 'woocommerce_new_product', 'woocommerce_update_product_variation', 'woocommerce_new_product_variation', 'woocommerce_delete_product_variation', 'woocommerce_trash_product_variation' ) as $hook ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			add_action( $hook, array( self::class, 'product_hook' ), 10, 1 );
		}
	}

	/**
	 * Hooks: WooCommerce's product and variation save, create, delete and trash actions (SPEC F13). The first argument
	 * is the product or variation ID; a variation queues its parent through post_id_changed().
	 *
	 * @param int $post_id Product or variation ID.
	 */
	public static function product_hook( $post_id ): void {
		self::post_id_changed( (int) $post_id );
	}

	/**
	 * Hooks: added_post_meta, updated_post_meta, deleted_post_meta. A listed field can take a post out of the index
	 * even when the post is not saved (SPEC F17). A SKU or attribute change on a product or variation queues it the
	 * same way, for writes that bypass the data store (SPEC F13). Other keys cost nothing beyond the list checks.
	 *
	 * @param int|string $meta_id  Meta row ID.
	 * @param int        $post_id  Post ID.
	 * @param string     $meta_key Meta key.
	 */
	public static function meta_changed( $meta_id, $post_id, $meta_key ): void {
		unset( $meta_id );
		$key = (string) $meta_key;
		if ( in_array( $key, Extractor::skip_meta(), true ) || ( in_array( $key, self::PRODUCT_META, true ) && self::is_product_row( (int) $post_id ) ) ) {
			self::post_id_changed( (int) $post_id );
		}
	}

	/**
	 * Whether a post is a WooCommerce product or variation. Checked only for the keys in PRODUCT_META.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function is_product_row( int $post_id ): bool {
		return in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true );
	}

	/**
	 * Forgets everything noted (tests).
	 */
	public static function reset(): void {
		self::$posts   = array();
		self::$terms   = array();
		self::$parents = array();
		self::$hooked  = false;
		remove_action( 'shutdown', array( self::class, 'flush' ), 5 );
	}

	/**
	 * Hook: wp_after_insert_post.
	 *
	 * @param int|WP_Post $post Post or ID.
	 */
	public static function post_saved( $post ): void {
		self::post_id_changed( is_object( $post ) ? $post->ID : (int) $post );
	}

	/**
	 * Hook: transition_post_status.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       The post.
	 */
	public static function post_transitioned( $new_status, $old_status, $post ): void {
		if ( $new_status !== $old_status ) {
			self::remember_parent( $post );
		}
		self::post_saved( $post );
	}

	/**
	 * Hook: post_updated. Also notes a post whose type before the update was indexed.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   After.
	 * @param WP_Post $before  Before.
	 */
	public static function post_updated( $post_id, $after, $before ): void {
		if ( $after->post_password !== $before->post_password || (int) $after->post_parent !== (int) $before->post_parent ) {
			self::remember_parent( $after );
		}
		if ( in_array( $before->post_type, Extractor::indexed_types(), true ) ) {
			self::remember_post( (int) $post_id );
			return;
		}
		self::post_id_changed( (int) $post_id );
	}

	/**
	 * Hook: deleted_post. The row is already gone, so the type comes from the post core passes.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    The deleted post.
	 */
	public static function post_deleted( $post_id, $post = null ): void {
		if ( ! $post instanceof WP_Post ) {
			self::post_id_changed( $post_id );
			return;
		}
		self::remember_parent( $post );
		if ( in_array( $post->post_type, Extractor::indexed_types(), true ) ) {
			self::remember_post( (int) $post_id );
		} elseif ( 'product_variation' === $post->post_type ) {
			self::post_id_changed( (int) $post->post_parent );
		}
	}

	/**
	 * Notes a post when its type is indexed. A product variation is not searched itself, so it notes its parent (SPEC F13).
	 *
	 * @param int $post_id Post ID.
	 */
	public static function post_id_changed( $post_id ): void {
		$type = get_post_type( (int) $post_id );
		if ( ! $type ) {
			return;
		}
		if ( in_array( $type, Extractor::indexed_types(), true ) ) {
			self::remember_post( (int) $post_id );
		} elseif ( 'product_variation' === $type ) {
			self::post_id_changed( (int) get_post_field( 'post_parent', (int) $post_id ) );
		}
	}

	/**
	 * Hook: set_object_terms, deleted_term_relationships. Ignores objects that are not posts.
	 *
	 * @param int $object_id Object ID.
	 */
	public static function object_changed( $object_id ): void {
		self::post_id_changed( $object_id );
	}

	/**
	 * Action perfsearch_queue_post: asks for a post to be indexed again, exactly as a save does.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function queue_post( $post_id ): void {
		if ( (int) $post_id > 0 ) {
			self::post_id_changed( (int) $post_id );
		}
	}

	/**
	 * Hooks: wp_insert_comment, edit_comment, deleted_comment. Notes the comment's post when comments are searched.
	 *
	 * The edit_comment hook passes the update's data array, not a WP_Comment, so only an object is used as one.
	 *
	 * @param int|string                            $comment_id Comment ID.
	 * @param \WP_Comment|array<string, mixed>|null $comment    The comment or the update's data, when core passes one.
	 */
	public static function comment_changed( $comment_id, $comment = null ): void {
		if ( ! Extractor::comments_on() ) {
			return;
		}
		if ( ! $comment instanceof \WP_Comment ) {
			$comment = get_comment( (int) $comment_id );
		}
		if ( $comment ) {
			self::post_id_changed( (int) $comment->comment_post_ID );
		}
	}

	/**
	 * Hook: transition_comment_status.
	 *
	 * @param string      $new_status New status.
	 * @param string      $old_status Old status.
	 * @param \WP_Comment $comment    The comment.
	 */
	public static function comment_transitioned( $new_status, $old_status, $comment ): void {
		unset( $new_status, $old_status );
		self::comment_changed( (int) $comment->comment_ID, $comment );
	}

	/**
	 * Hook: edited_term.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term-taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function term_edited( $term_id, $tt_id, $taxonomy ): void {
		unset( $term_id );
		if ( in_array( $taxonomy, Extractor::indexed_taxonomies(), true ) ) {
			self::$terms[ (int) $tt_id ] = true;
			self::hook();
		}
	}

	/**
	 * Writes what was noted: the only thing a save costs us.
	 */
	public static function flush(): void {
		$batches = array(
			Queue::POST        => array_keys( self::$posts ),
			Queue::TERM        => array_keys( self::$terms ),
			Queue::DESCENDANTS => array_keys( self::$parents ),
		);
		self::reset();
		$error = Queue::add_many( $batches );
		if ( is_wp_error( $error ) ) {
			self::fail( $error );
			return;
		}
		IndexJob::request();
	}

	/**
	 * Notes a post of a parent type: what is below it must be checked again (SPEC F18).
	 *
	 * @param WP_Post $post The post.
	 */
	private static function remember_parent( WP_Post $post ): void {
		if ( in_array( $post->post_type, Ancestors::parent_types(), true ) ) {
			self::$parents[ (int) $post->ID ] = true;
			self::hook();
		}
	}

	/**
	 * Notes one post ID.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function remember_post( int $post_id ): void {
		self::$posts[ $post_id ] = true;
		self::hook();
	}

	/**
	 * Adds the shutdown callback the first time something is noted.
	 */
	private static function hook(): void {
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( self::class, 'flush' ), 5 );
		}
	}

	/**
	 * The queue write failed: log at most once an hour, and stop the index if a table is gone.
	 *
	 * @param WP_Error $error The database error.
	 */
	private static function fail( WP_Error $error ): void {
		$message = $error->get_error_message();
		$logged  = Events::count_since( 'queue', time() - self::FAILURE_EVERY ) > 0;
		if ( ! $logged ) {
			Events::failure( 'queue', $message, array( 'fix' => 'Build the index again to restore it.' ) );
		}
		$missing = Tables::missing();
		$gone    = is_array( $missing ) ? array_intersect( $missing, array_merge( Tables::INDEX, array( 'queue' ) ) ) : array();
		State::write(
			static function ( array $current ) use ( $gone, $message ) {
				if ( 'ready' !== $current['index'] ) {
					return null;
				}
				$change = array( 'last_error' => State::error( $message ) );
				if ( $gone ) {
					$change['index']      = 'stopped';
					$change['stopped_by'] = 'table_missing';
				}
				return $change;
			}
		);
	}
}
