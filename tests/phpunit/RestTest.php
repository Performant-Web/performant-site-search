<?php
/**
 * Covers Rest: the status, build, update, cancel and test routes (SPEC §9 REST, F1, F6).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing
// Resetting core's REST server makes rest_api_init run again for each test.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals

use Performant\SiteSearch\Cli;
use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Indexer;
use Performant\SiteSearch\Jobs\BuildJob;
use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\Searcher;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

require_once __DIR__ . '/../fixtures/search/create.php';
require_once __DIR__ . '/../fixtures/search-v2/create.php';

/**
 * Tests for the class of the same name.
 */
class RestTest extends WP_UnitTestCase {

	/**
	 * Lab row => post ID.
	 *
	 * @var array<int, int>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		$this->delete_posts();
		Lock::clear();
		Events::clear();
		delete_option( State::OPTION );
		delete_option( 'perfsearch_settings' );
		update_option( 'perfsearch_db_version', 1 );
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null;
		remove_all_filters( 'query' );
		remove_all_filters( 'perfsearch_capability' );
		Lock::clear();
		Tables::drop_all();
		$this->delete_posts();
		delete_option( State::OPTION );
		delete_option( 'perfsearch_settings' );
		delete_option( 'perfsearch_keep_data' );
		delete_option( 'perfsearch_db_version' );
		parent::tear_down();
	}

	private function delete_posts(): void {
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->posts} WHERE post_type IN ('post','page','attachment','lab_recipe','lab_note')" );
	}

	/**
	 * Creates the lab fixture and builds the index in this request.
	 */
	private function build_lab(): void {
		$this->ids = perfsearch_lab_create_fixture();
		( new Cli() )->run_build( function () {} );
		$this->assertSame( 'ready', State::get()['index'] );
	}

	private function request( string $method, string $route, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/performant-search/v1' . $route );
		$request->set_query_params( $query );
		return rest_do_request( $request );
	}

	private function set_state( array $changes ): void {
		State::write(
			function () use ( $changes ) {
				return $changes;
			}
		);
	}

	public function test_each_route_needs_the_capability() {
		$this->build_lab();
		$routes = array(
			array( 'GET', '/status', array() ),
			array( 'POST', '/update', array() ),
			array( 'POST', '/jobs/cancel', array() ),
			array( 'GET', '/test', array( 'q' => 'sourdough' ) ),
			array( 'POST', '/build', array() ),
			array( 'POST', '/settings', array() ),
			array( 'POST', '/log/clear', array() ),
			array( 'POST', '/ranking', array() ),
			array( 'POST', '/rules', array() ),
		);
		$admin  = get_current_user_id();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( $routes as $route ) {
			list( $method, $path, $query ) = $route;
			wp_set_current_user( 0 );
			$this->assertSame( 401, $this->request( $method, $path, $query )->get_status(), $path );
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
			$this->assertSame( 403, $this->request( $method, $path, $query )->get_status(), $path );
			wp_set_current_user( $editor );
			$this->assertSame( 403, $this->request( $method, $path, $query )->get_status(), $path );
			wp_set_current_user( $admin );
			$this->assertSame( 200, $this->request( $method, $path, $query )->get_status(), $path );
		}

		add_filter(
			'perfsearch_capability',
			function () {
				return 'edit_posts';
			}
		);
		wp_set_current_user( $editor );
		$this->assertSame( 200, $this->request( 'GET', '/status' )->get_status() );
	}

	public function test_status_on_the_built_lab() {
		$this->build_lab();
		$data = $this->request( 'GET', '/status' )->get_data();
		$this->assertSame( 'ready', $data['index'] );
		$this->assertSame( 12, $data['docs'] );
		$this->assertSame( 'green', $data['header']['colour'] );
		$this->assertSame( array( 'count' => 0, 'oldest_age' => null ), $data['queue'] );
		$this->assertNull( $data['job'] );
	}

	public function test_build_while_a_build_runs_is_busy() {
		State::request_build();
		Lock::take( 'build' );
		$response = $this->request( 'POST', '/build' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfsearch_busy', $response->get_data()['code'] );
	}

	public function test_build_over_a_stalled_build_starts_a_new_one() {
		$old = State::request_build();
		$this->set_state( array( 'build_requested_at' => time() - 11 * MINUTE_IN_SECONDS ) );
		$response = $this->request( 'POST', '/build' );
		$this->assertSame( 200, $response->get_status() );
		$state = State::get();
		$this->assertSame( 'building', $state['index'] );
		$this->assertNotSame( $old, $state['build_id'] );
		$this->assertSame( 'building', $response->get_data()['index'] );
	}

	public function test_cancel_during_a_build() {
		$id    = State::request_build();
		$token = Lock::take( 'build' );
		$this->assertSame( 200, $this->request( 'POST', '/jobs/cancel' )->get_status() );
		$state = State::get();
		$this->assertSame( array( 'stopped', 'cancel' ), array( $state['index'], $state['stopped_by'] ) );
		$this->assertSame( 'ended', BuildJob::batch( $token, $id, microtime( true ) + 20 ) );
	}

	public function test_cancel_when_ready_leaves_it_ready() {
		$this->set_state( array( 'index' => 'ready' ) );
		$this->assertSame( 200, $this->request( 'POST', '/jobs/cancel' )->get_status() );
		$this->assertSame( 'ready', State::get()['index'] );
	}

	public function test_update() {
		State::request_build();
		$response = $this->request( 'POST', '/update' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfsearch_busy', $response->get_data()['code'] );

		$this->set_state( array( 'index' => 'ready' ) );
		$this->assertSame( 200, $this->request( 'POST', '/update' )->get_status() );
	}

	public function test_settings_search_in_starts_a_build() {
		$this->build_lab();
		$old      = State::get()['build_id'];
		$response = $this->request( 'POST', '/settings', array( 'post_types' => array( 'post', 'lab_recipe' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['build_started'] );
		$this->assertSame( array( 'lab_recipe', 'post' ), $response->get_data()['settings']['post_types'] );
		$this->assertSame( 'building', State::get()['index'] );
		$this->assertNotSame( $old, State::get()['build_id'] );
		while ( BuildJob::run( microtime( true ) + 20 ) ) {
			continue;
		}
		$state  = State::get();
		$result = Searcher::search( 'sourdough', Searcher::covered_types( $state ), $state );
		$this->assertSame( array( $this->ids[1] ), wp_list_pluck( $result['rows'], 'id' ) );
		$this->assertSame( 10, $state['docs'] );
	}

	public function test_settings_refused_changes_nothing() {
		$this->build_lab();
		$id       = State::get()['build_id'];
		$response = $this->request( 'POST', '/settings', array( 'post_types' => array() ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfsearch_no_types', $response->get_data()['code'] );
		$this->assertSame( 'post_types', $response->get_data()['data']['field'] );
		$this->assertNull( Settings::get()['post_types'] );
		$this->assertSame( 'ready', State::get()['index'] );
		$this->assertSame( $id, State::get()['build_id'] );
	}

	public function test_settings_log_alone() {
		$this->build_lab();
		$response = $this->request( 'POST', '/settings', array( 'log' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['settings']['log'] );
		$this->assertFalse( $data['build_started'] );
		$this->assertSame( 'ready', State::get()['index'] );
	}

	public function test_search_on_the_built_lab() {
		$this->build_lab();
		$response = $this->request( 'GET', '/test', array( 'q' => 'sourdouhg' ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'sourdough', $data['matches']['sourdouhg'][0]['term'] );
		$this->assertSame( 'swapped', $data['matches']['sourdouhg'][0]['kind'] );
		$this->assertSame( 2, $data['matches']['sourdouhg'][0]['doc_count'] );
		$this->assertSame( 'all', $data['mode'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( $this->ids[1], $this->ids[3] ), wp_list_pluck( $data['rows'], 'id' ) );
		$this->assertSame( array( 'post', 'page' ), wp_list_pluck( $data['rows'], 'type' ) );
		$this->assertSame( get_the_title( $this->ids[1] ), $data['rows'][0]['title'] );
	}

	public function test_search_reports_operators() {
		$this->build_lab();
		$response = $this->request( 'GET', '/test', array( 'q' => '+sourdough -zzzzqx "sourdough bread"' ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( 'sourdough' ), $data['required'] );
		$this->assertSame( array( 'zzzzqx' ), $data['excluded'] );
		$this->assertSame( array( 'sourdough bread' ), $data['phrases'] );
	}

	/**
	 * Indexes V1 to V7 of the v0.2 lab and writes the state a build would.
	 */
	private function build_lab_v2(): void {
		$this->ids = perfsearch_lab_create_fixture_v2();
		$indexer   = new Indexer( 0, Extractor::skip_terms() );
		foreach ( array( 1, 2, 3, 4, 5, 6, 7 ) as $row ) {
			$indexer->index( get_post( $this->ids[ $row ] ) );
		}
		global $wpdb;
		State::write(
			fn() => array(
				'index'     => 'ready',
				'docs'      => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) ),
				'total_len' => (int) $wpdb->get_var( 'SELECT SUM(len) FROM ' . Tables::name( 'docs' ) ),
				'types'     => array( 'post', 'page' ),
			)
		);
	}

	public function test_search_reports_operators_on_the_v2_lab() {
		$this->build_lab_v2();
		$response = $this->request( 'GET', '/test', array( 'q' => '+red -scarf "red fox"' ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( 'red' ), $data['required'] );
		$this->assertSame( array( 'scarf' ), $data['excluded'] );
		$this->assertSame( array( 'red fox' ), $data['phrases'] );
	}

	public function test_search_without_a_word() {
		$this->build_lab();
		$response = $this->request( 'GET', '/test', array( 'q' => '!!!' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfsearch_no_words', $response->get_data()['code'] );
	}

	public function test_search_while_building() {
		State::request_build();
		$response = $this->request( 'GET', '/test', array( 'q' => 'sourdough' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfsearch_not_ready', $response->get_data()['code'] );
	}

	public function test_search_failure_is_not_counted() {
		$this->build_lab();
		add_filter(
			'query',
			function ( $sql ) {
				return false !== strpos( $sql, 'SUM(r.s)' ) ? 'SELEC broken' : $sql;
			}
		);
		$response = $this->request( 'GET', '/test', array( 'q' => 'sourdough' ) );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'perfsearch_search_failed', $response->get_data()['code'] );
		$this->assertStringStartsWith( 'The search failed: ', $response->get_data()['message'] );
		$this->assertSame( 0, State::get()['search_failures'] );
	}

	public function test_log_clear_empties_the_table() {
		global $wpdb;
		$wpdb->insert(
			Tables::name( 'log' ),
			array(
				'day'        => gmdate( 'Y-m-d' ),
				'query_hash' => md5( 'bred' ),
				'query'      => 'bred',
				'searches'   => 1,
				'zero'       => 1,
			)
		);
		$response = $this->request( 'POST', '/log/clear' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'cleared' => true ), $response->get_data() );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'log' ) ) );
	}

	private function post_ranking( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/performant-search/v1/ranking' );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	public function test_ranking_refusals() {
		$this->build_lab();
		$cases = array(
			array( array( 'weights' => array( 'title' => 0, 'excerpt' => 0, 'terms' => 0, 'content' => 0, 'comments' => 0 ) ), 'perfsearch_no_weight' ), // phpcs:ignore WordPress.Arrays
			array( array( 'weights' => array( 'title' => 21 ) ), 'perfsearch_bad_weight' ),
			array( array( 'type_weights' => array( 'post' => 11 ) ), 'perfsearch_bad_weight' ),
			array( array( 'type_weights' => array( 'nope' => 2 ) ), 'perfsearch_bad_type' ),
		);
		foreach ( $cases as $case ) {
			$response = $this->post_ranking( $case[0] );
			$this->assertSame( 400, $response->get_status(), $case[1] );
			$this->assertSame( $case[1], $response->get_data()['code'] );
		}
		$this->assertArrayNotHasKey( 'weights', (array) get_option( 'perfsearch_settings', array() ) );
	}

	public function test_ranking_saves_without_touching_the_index() {
		$this->build_lab();
		global $wpdb;
		$count    = static function () use ( $wpdb ) {
			return array(
				$wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) ),
				$wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'postings' ) ),
			);
		};
		$before   = $count();
		$response = $this->post_ranking(
			array(
				'weights'      => array( 'title' => 1, 'content' => 5 ), // phpcs:ignore WordPress.Arrays
				'type_weights' => array( 'post' => 2.5, 'page' => 1 ), // phpcs:ignore WordPress.Arrays
				'recency'      => 'mild',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 1, $data['weights']['title'] );
		$this->assertSame( 2, $data['weights']['excerpt'] );
		$this->assertSame( array( 'post' => 2.5 ), $data['type_weights'] );
		$this->assertSame( 'mild', $data['recency'] );
		$this->assertSame( $before, $count() );
		$this->assertSame( 'ready', State::get()['index'] );
	}

	public function test_ranking_comments_and_names_start_a_build_only_when_changed() {
		$this->build_lab();
		$response = $this->post_ranking( array( 'weights' => array( 'title' => 3 ) ) );
		$this->assertFalse( $response->get_data()['build_started'] );
		$this->assertSame( 'ready', State::get()['index'] );

		$response = $this->post_ranking( array( 'comments' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['comments'] );
		$this->assertTrue( $response->get_data()['build_started'] );
		$this->assertSame( 'building', State::get()['index'] );

		State::write(
			static function () {
				return array( 'index' => 'ready' );
			}
		);
		$this->assertFalse( $this->post_ranking( array( 'comments' => true ) )->get_data()['build_started'] );
		$this->assertSame( 'ready', State::get()['index'] );

		$response = $this->post_ranking( array( 'render' => array( 'b', 'a', 'a' ), 'skip_meta' => array( 'x_y' ) ) );
		$this->assertSame( array( 'a', 'b' ), $response->get_data()['render'] );
		$this->assertSame( array( 'x_y' ), $response->get_data()['skip_meta'] );
		$this->assertTrue( $response->get_data()['build_started'] );
	}

	public function test_ranking_refused_names_store_nothing() {
		$this->build_lab();
		$response = $this->post_ranking( array( 'weights' => array( 'title' => 3 ), 'skip_meta' => array( 'bad name!' ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfsearch_bad_meta_key', $response->get_data()['code'] );
		$this->assertSame( array(), (array) get_option( 'perfsearch_settings', array() ) );
		$this->assertSame( 'ready', State::get()['index'] );
	}

	/**
	 * Intended: the values are saved first, the build request may fail after, and the owner presses Rebuild (SPEC F1).
	 */
	public function test_ranking_build_failure_keeps_the_values_and_returns_500() {
		$this->build_lab();
		$fail = static function ( $query ) {
			return false !== strpos( $query, 'UPDATE' ) && false !== strpos( $query, 'perfsearch_state' ) ? 'SELECT 1 FROM DUAL WHERE 1 = 0' : $query;
		};
		add_filter( 'query', $fail );
		$response = $this->post_ranking( array( 'skip_meta' => array( 'x_y' ) ) );
		remove_filter( 'query', $fail );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'perfsearch_state', $response->get_data()['code'] );
		$this->assertSame( array( 'x_y' ), Settings::get()['skip_meta'] );
	}
}
