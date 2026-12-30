<?php
/**
 * Covers Admin\RankingTab and the form post (SPEC §8 F9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests\Admin;

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB, WordPress.WP.GlobalVariablesOverride, WordPress.Security, Generic.Formatting.MultipleStatementAlignment

use Performant\SiteSearch\Admin\Screen;
use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

/**
 * The tab drawn with output buffering.
 */
class RankingTabTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		update_option( 'perfsearch_db_version', '1' );
		delete_option( 'perfsearch_settings' );
		State::write(
			static function () {
				return array( 'index' => 'ready' );
			}
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'settings_page_performant-site-search' );
		$_GET['tab'] = 'ranking';
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		unset( $_GET['tab'], $_POST['_wpnonce'], $_REQUEST['_wpnonce'] );
		delete_option( 'perfsearch_settings' );
		Tables::drop_all();
		parent::tear_down();
	}

	private function visit(): string {
		Screen::visit();
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	private function post( array $post, string $nonce = 'perfsearch_ranking' ): string {
		$_POST['_wpnonce']    = wp_create_nonce( $nonce );
		$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
		Screen::process_ranking( $post );
		return $this->visit();
	}

	private function form( array $changes = array() ): array {
		return array_replace_recursive(
			array(
				'weights'      => array( 'title' => '5', 'excerpt' => '2', 'terms' => '2', 'content' => '1', 'comments' => '1' ),
				'type_weights' => array(),
				'recency'      => 'off',
				'phrases'      => '1',
			),
			$changes
		);
	}

	public function test_fresh_site_shows_the_defaults() {
		$html = $this->visit();
		$this->assertStringContainsString( 'These are the default weights.', $html );
		foreach ( array( 'title' => 5, 'excerpt' => 2, 'terms' => 2, 'content' => 1, 'comments' => 1 ) as $key => $value ) {
			$this->assertStringContainsString( 'name="weights[' . $key . ']" value="' . $value . '"', $html );
		}
		$this->assertMatchesRegularExpression( '/value="off" checked/', $html );
	}

	public function test_all_zero_is_refused_and_changes_nothing() {
		$before = get_option( 'perfsearch_settings' );
		$html   = $this->post( $this->form( array( 'weights' => array_fill_keys( array( 'title', 'excerpt', 'terms', 'content', 'comments' ), '0' ) ) ) );
		$this->assertStringContainsString( 'Give at least one field a weight above 0.', $html );
		$this->assertStringContainsString( 'aria-invalid="true"', $html );
		$this->assertSame( $before, get_option( 'perfsearch_settings' ) );
		$this->assertSame( 'ready', State::get()['index'] );
	}

	public function test_a_type_weight_of_eleven_marks_that_input() {
		$html = $this->post( $this->form( array( 'type_weights' => array( 'post' => '11' ) ) ) );
		$this->assertStringContainsString( 'Use a number in the allowed range.', $html );
		$this->assertMatchesRegularExpression( '/name="type_weights\[post\]" value="11"[^>]*aria-invalid="true" aria-describedby="perfsearch-ranking-error"/', $html );
		$this->assertArrayNotHasKey( 'type_weights', (array) get_option( 'perfsearch_settings', array() ) );
	}

	public function test_a_valid_post_stores_only_changed_type_weights() {
		$html = $this->post( $this->form( array( 'type_weights' => array( 'post' => '2.5', 'page' => '1' ), 'recency' => 'strong' ) ) );
		$this->assertStringContainsString( 'Settings saved.', $html );
		$this->assertSame( array( 'post' => 2.5 ), Settings::get()['type_weights'] );
		$this->assertSame( 'strong', Settings::get()['recency'] );
		$this->assertSame( 'ready', State::get()['index'] );
	}

	public function test_reset_removes_the_three_keys() {
		$this->post( $this->form( array( 'type_weights' => array( 'post' => '2.5' ), 'recency' => 'mild' ) ) );
		$html = $this->post( array( 'reset' => '1' ) );
		$stored = (array) get_option( 'perfsearch_settings' );
		$this->assertArrayNotHasKey( 'weights', $stored );
		$this->assertArrayNotHasKey( 'type_weights', $stored );
		$this->assertArrayNotHasKey( 'recency', $stored );
		$this->assertStringContainsString( 'These are the default weights.', $html );
	}

	public function test_the_tab_runs_twelve_queries_or_fewer() {
		$count = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$count ) {
				if ( false !== strpos( $sql, 'perfsearch' ) ) {
					++$count;
				}
				return $sql;
			}
		);
		$this->visit();
		$this->assertLessThanOrEqual( 12, $count );
	}

	public function test_a_changed_list_needs_confirming_then_builds() {
		$form = $this->form( array( 'render' => "gallery\naudio" ) );
		$html = $this->post( $form );
		$this->assertStringContainsString( 'Saving will rebuild the index.', $html );
		$this->assertStringContainsString( 'Save and rebuild', $html );
		$this->assertSame( array(), Settings::get()['render'] );
		$this->assertSame( 'ready', State::get()['index'] );

		$this->post( $form + array( 'confirm' => '1' ) );
		$this->assertSame( array( 'audio', 'gallery' ), Settings::get()['render'] );
		$this->assertSame( 'building', State::get()['index'] );
	}

	public function test_comments_checkbox_and_refused_names_are_marked() {
		$this->assertStringContainsString( 'name="comments" value="1"', $this->visit() );
		$html = $this->post( $this->form( array( 'skip_meta' => 'bad name!' ) ) );
		$this->assertStringContainsString( 'A custom field name is letters', $html );
		$this->assertMatchesRegularExpression( '/<textarea[^>]*name="skip_meta"[^>]*aria-invalid="true"/', $html );
		$this->assertSame( array(), Settings::get()['skip_meta'] );
	}

	public function test_phrases_is_ticked_by_default() {
		$this->assertMatchesRegularExpression( '/name="phrases" value="1" checked/', $this->visit() );
	}

	public function test_unticking_phrases_saves_without_a_build_and_ticking_asks_first() {
		$form = $this->form();
		unset( $form['phrases'] );
		$this->post( $form );
		$this->assertFalse( Settings::get()['phrases'] );
		$this->assertSame( 'ready', State::get()['index'] );

		$html = $this->post( $this->form() );
		$this->assertStringContainsString( 'Save and rebuild', $html );
		$this->assertFalse( Settings::get()['phrases'] );
		$this->post( $this->form( array( 'confirm' => '1' ) ) );
		$this->assertTrue( Settings::get()['phrases'] );
		$this->assertSame( 'building', State::get()['index'] );
	}

	/**
	 * Posts and asserts the request stopped in wp_die. Only WPDieException counts,
	 * so a request that fails for some other reason still fails the test.
	 *
	 * @param array  $post  The form fields.
	 * @param string $nonce The nonce action to sign with.
	 */
	private function assert_refused( array $post, string $nonce = 'perfsearch_ranking' ): void {
		$refused = false;
		try {
			$this->post( $post, $nonce );
		} catch ( \WPDieException $e ) {
			$refused = true;
		}
		$this->assertTrue( $refused, 'The request should stop in wp_die.' );
	}

	public function test_a_bad_nonce_or_a_subscriber_leaves_phrases_on() {
		$form = $this->form();
		unset( $form['phrases'] );
		$this->assert_refused( $form, 'wrong' );
		$this->assertTrue( Settings::get()['phrases'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assert_refused( $form );
		$this->assertTrue( Settings::get()['phrases'] );
	}

	public function test_a_bad_nonce_or_a_subscriber_leaves_recency_off() {
		$form = $this->form( array( 'recency' => 'mild' ) );
		$this->assert_refused( $form, 'wrong' );
		$this->assertSame( 'off', Settings::get()['recency'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assert_refused( $form );
		$this->assertSame( 'off', Settings::get()['recency'] );
	}

	public function test_reset_leaves_the_index_settings_alone() {
		Settings::update( array( 'comments' => true, 'render' => array( 'a' ), 'skip_meta' => array( 'k' ) ) );
		$this->post( array( 'reset' => '1' ) );
		$settings = Settings::get();
		$this->assertTrue( $settings['comments'] );
		$this->assertSame( array( 'a' ), $settings['render'] );
		$this->assertSame( array( 'k' ), $settings['skip_meta'] );
		$this->assertSame( 'ready', State::get()['index'] );
	}
}
