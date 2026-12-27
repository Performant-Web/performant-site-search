<?php
/**
 * Covers Renderer (SPEC §8 F11).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB

use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Jobs\BuildJob;
use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\Renderer;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_Block_Type_Registry;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class RendererTest extends WP_UnitTestCase {

	/**
	 * Draws made by the counting shortcode.
	 *
	 * @var int
	 */
	private $counter = 0;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		Lock::clear();
		Events::clear();
		delete_option( State::OPTION );
		update_option( 'perfsearch_db_version', 1 );
		add_shortcode( 'perf_lab_note', static fn() => 'Saffron note' );
		add_shortcode( 'perf_lab_members', static fn() => is_user_logged_in() ? 'Garnet' : '' );
		add_shortcode( 'perf_lab_http', static fn() => is_wp_error( wp_remote_get( 'https://example.org/' ) ) ? 'refused' : 'sent' );
		add_shortcode(
			'perf_lab_boom',
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);
		add_shortcode(
			'perf_lab_count',
			function () {
				++$this->counter;
				return 'counted';
			}
		);
		add_shortcode( 'perf_lab_big', static fn() => str_repeat( 'é', 60000 ) );
	}

	public function tear_down() {
		foreach ( array( 'perf_lab_note', 'perf_lab_members', 'perf_lab_http', 'perf_lab_boom', 'perf_lab_count', 'perf_lab_big' ) as $tag ) {
			remove_shortcode( $tag );
		}
		if ( WP_Block_Type_Registry::get_instance()->is_registered( 'perf-test/dyn' ) ) {
			unregister_block_type( 'perf-test/dyn' );
		}
		Lock::clear();
		Tables::drop_all();
		delete_option( 'perfsearch_db_version' );
		parent::tear_down();
	}

	private function listed( array $tags ): void {
		update_option( 'perfsearch_settings', array_merge( Settings::defaults(), array( 'render' => $tags ) ) );
	}

	private function post( string $content ): \WP_Post {
		return get_post( self::factory()->post->create( array( 'post_content' => $content ) ) );
	}

	private function content( \WP_Post $post ): string {
		return Extractor::fields( $post, array() )['content'];
	}

	public function test_nothing_is_drawn_without_a_list_or_a_window() {
		$post = $this->post( 'a [perf_lab_note] b' );
		$this->assertStringNotContainsString( 'Saffron', $this->content( $post ) );
		$this->listed( array( 'perf_lab_note' ) );
		$this->assertStringNotContainsString( 'Saffron', $this->content( $post ) );
		Renderer::begin( microtime( true ) + 20 );
		$this->assertStringContainsString( 'Saffron', $this->content( $post ) );
		Renderer::end();
	}

	public function test_the_user_is_none_and_requests_are_refused_inside_and_restored_after() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$this->listed( array( 'perf_lab_members', 'perf_lab_http', 'perf_lab_note', 'unregistered_tag' ) );
		$post = $this->post( '[perf_lab_members]x[/perf_lab_members] [perf_lab_http] [unregistered_tag]' );
		Renderer::begin( microtime( true ) + 20 );
		$text = $this->content( $post );
		Renderer::end();
		$this->assertStringNotContainsString( 'Garnet', $text );
		$this->assertStringContainsString( 'refused', $text );
		$this->assertSame( $admin, get_current_user_id() );
		$this->assertFalse( has_filter( 'pre_http_request', array( Renderer::class, 'refuse_http' ) ) );
	}

	public function test_a_throwing_draw_is_skipped_and_recorded_once() {
		$this->listed( array( 'perf_lab_boom', 'perf_lab_note' ) );
		$id = self::factory()->post->create( array( 'post_content' => 'start [perf_lab_boom] [perf_lab_boom] [perf_lab_note]' ) );
		State::request_build();
		$state  = State::get();
		$token  = Lock::take( 'build' );
		$result = 'more';
		for ( $i = 0; $i < 10 && 'more' === $result; $i++ ) {
			$result = BuildJob::batch( $token, $state['build_id'], microtime( true ) + 20 );
		}
		Lock::free( $token );
		$this->assertCount( 1, Events::recent( 20, 'failure' ) );
		$this->assertSame( 'ready', State::get()['index'] );
		$this->assertNotNull( get_post( $id ) );
	}

	public function test_at_most_20_draws_a_post() {
		$this->listed( array( 'perf_lab_count' ) );
		$post = $this->post( str_repeat( '[perf_lab_count] ', 25 ) );
		Renderer::begin( microtime( true ) + 20 );
		$this->content( $post );
		Renderer::end();
		$this->assertSame( 20, $this->counter );
		$this->counter = 0;
		$this->content( $post );
		$this->assertSame( 0, $this->counter );
	}

	public function test_no_draws_after_the_deadline() {
		$this->listed( array( 'perf_lab_count' ) );
		$post = $this->post( '[perf_lab_count]' );
		Renderer::begin( microtime( true ) - 1 );
		$this->content( $post );
		Renderer::end();
		$this->assertSame( 0, $this->counter );
	}

	private function register_dynamic_block(): void {
		register_block_type( 'perf-test/dyn', array( 'render_callback' => static fn() => '<p>Garnet block</p>' ) );
	}

	public function test_a_listed_dynamic_block_is_drawn_at_any_depth() {
		$this->register_dynamic_block();
		$this->listed( array( 'perf-test/dyn' ) );
		$post = $this->post(
			'<!-- wp:perf-test/dyn /-->'
			. '<!-- wp:group --><div class="wp-block-group"><!-- wp:perf-test/dyn /--></div><!-- /wp:group -->'
		);
		Renderer::begin( microtime( true ) + 20 );
		$text = $this->content( $post );
		Renderer::end();
		$this->assertSame( 2, substr_count( $text, 'Garnet block' ) );
	}

	public function test_a_listed_static_block_and_an_unregistered_name_add_nothing() {
		$this->listed( array( 'core/paragraph', 'perf-test/missing' ) );
		$post = $this->post(
			'<!-- wp:paragraph --><p>Static line</p><!-- /wp:paragraph --><!-- wp:perf-test/missing /-->'
		);
		Renderer::begin( microtime( true ) + 20 );
		$text = $this->content( $post );
		Renderer::end();
		$this->assertSame( 1, substr_count( $text, 'Static line' ) );
	}

	public function test_a_draw_is_cut_at_exactly_50000_characters() {
		$this->listed( array( 'perf_lab_big' ) );
		$post = $this->post( '[perf_lab_big]' );
		Renderer::begin( microtime( true ) + 20 );
		$text = Renderer::text( $post );
		Renderer::end();
		$this->assertSame( 50000, mb_strlen( $text, 'UTF-8' ) );
	}

	public function test_a_draw_that_asks_for_a_page_sends_nothing_and_the_post_is_still_indexed() {
		$sent = 0;
		add_action(
			'http_api_debug',
			static function () use ( &$sent ) {
				++$sent;
			}
		);
		$this->listed( array( 'perf_lab_http' ) );
		$id = self::factory()->post->create( array( 'post_content' => '[perf_lab_http]' ) );
		State::request_build();
		$state  = State::get();
		$token  = Lock::take( 'build' );
		$result = 'more';
		for ( $i = 0; $i < 10 && 'more' === $result; $i++ ) {
			$result = BuildJob::batch( $token, $state['build_id'], microtime( true ) + 20 );
		}
		Lock::free( $token );
		$this->assertSame( 0, $sent, 'No request may leave the site while indexing.' );
		$this->assertSame( 'ready', State::get()['index'] );
		$this->assertContains( $id, $this->docs() );
		$this->assertCount( 0, Events::recent( 20, 'failure' ) );
	}

	/**
	 * Post ids in the docs table.
	 *
	 * @return int[]
	 */
	private function docs(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( 'SELECT post_id FROM ' . Tables::name( 'docs' ) ) );
	}
}
