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
	}

	public function tear_down() {
		foreach ( array( 'perf_lab_note', 'perf_lab_members', 'perf_lab_http', 'perf_lab_boom', 'perf_lab_count' ) as $tag ) {
			remove_shortcode( $tag );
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
}
