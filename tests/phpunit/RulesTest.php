<?php
/**
 * Covers Rules and POST /rules (SPEC §8 F14, F15).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing, WordPress.NamingConventions.PrefixAllGlobals

use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Rules;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Tests for the class of the same name.
 */
class RulesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		delete_option( 'perfsearch_settings' );
		delete_option( State::OPTION );
		Rules::reset();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null;
		remove_all_filters( 'query' );
		Tables::drop_all();
		delete_option( 'perfsearch_settings' );
		delete_option( State::OPTION );
		parent::tear_down();
	}

	private function post( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/performant-search/v1/rules' );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	private function rows( int $kind ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT rule_key, rule_value FROM ' . Tables::name( 'rules' ) . ' WHERE kind = %d ORDER BY rule_key', $kind ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	private function refused( array $body, string $code, string $message, ?int $line ): void {
		$response = $this->post( $body );
		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( $code, $data['code'] );
		$this->assertSame( $message, $data['message'] );
		$this->assertSame( $line, $data['data']['line'] ?? null );
	}

	public function test_groups_become_rows_both_ways() {
		$response = $this->post( array( 'synonyms' => array( 'car, automobile', 'automobile, vehicle' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$rows = $this->rows( 2 );
		$this->assertSame( 'automobile', $rows['car']->rule_value );
		$this->assertSame( 'car vehicle', $rows['automobile']->rule_value );
		$this->assertSame( 'automobile', $rows['vehicle']->rule_value );
		$this->assertCount( 2, $this->rows( 3 ) );
		$this->assertTrue( Settings::get()['synonyms'] );
		$this->assertSame( array( 'car, automobile', 'automobile, vehicle' ), Rules::groups() );
		$this->assertSame( array( 'car, automobile', 'automobile, vehicle' ), $response->get_data()['synonyms'] );
	}

	public function test_bad_synonyms_change_nothing() {
		$this->post( array( 'synonyms' => array( 'car, automobile' ) ) );
		$this->refused( array( 'synonyms' => array( 'motor car, automobile' ) ), 'perfsearch_bad_synonym', 'A synonym is one word.', 1 );
		$this->refused( array( 'synonyms' => array( '', 'car' ) ), 'perfsearch_bad_synonym', 'A group is 2 to 10 words, and at most 100 groups.', 2 );
		$groups = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$groups[] = 'alpha' . chr( 97 + $i % 26 ) . chr( 97 + intdiv( $i, 26 ) ) . ', beta' . chr( 97 + $i % 26 ) . chr( 97 + intdiv( $i, 26 ) );
		}
		$this->refused( array( 'synonyms' => $groups ), 'perfsearch_bad_synonym', 'A group is 2 to 10 words, and at most 100 groups.', null );
		$this->assertSame( array( 'car, automobile' ), Rules::groups() );
		$this->assertSame( 'automobile', $this->rows( 2 )['car']->rule_value );
	}

	public function test_redirects_are_stored_by_tokenized_key() {
		$this->assertSame( 200, $this->post( array( 'redirects' => array( 'opening hours → /contact/' ) ) )->get_status() );
		$this->assertSame( array( 'opening hours' => '/contact/' ), Rules::redirects() );
		$this->post( array( 'redirects' => array( 'Opening  HOURS -> /contact/' ) ) );
		$this->assertSame( array( 'opening hours' => '/contact/' ), Rules::redirects() );
		$this->assertSame( '/contact/', Rules::redirect_for( 'opening hours' ) );
		$this->assertTrue( Settings::get()['redirects'] );
		$same = $this->post( array( 'redirects' => array( 'xx → ' . home_url( '/a/' ) ) ) );
		$this->assertSame( 200, $same->get_status() );
	}

	public function test_bad_redirects_change_nothing() {
		$this->post( array( 'redirects' => array( 'opening hours → /contact/' ) ) );
		$message = 'Use a page on this site.';
		$this->refused( array( 'redirects' => array( 'x → https://example.org/' ) ), 'perfsearch_bad_redirect', $message, 1 );
		$this->refused( array( 'redirects' => array( 'x → /?s=y' ) ), 'perfsearch_bad_redirect', $message, 1 );
		$this->refused( array( 'redirects' => array( 'x → //example.org/' ) ), 'perfsearch_bad_redirect', $message, 1 );
		$this->refused( array( 'redirects' => array( 'ab → /a/', 'AB → /b/' ) ), 'perfsearch_bad_redirect', $message, 2 );
		$lines = array();
		for ( $i = 0; $i < 51; $i++ ) {
			$lines[] = 'word' . chr( 97 + $i % 26 ) . chr( 97 + intdiv( $i, 26 ) ) . ' → /p/';
		}
		$this->refused( array( 'redirects' => $lines ), 'perfsearch_bad_redirect', $message, null );
		$this->assertSame( array( 'opening hours' => '/contact/' ), Rules::redirects() );
	}

	public function test_a_refused_kind_blocks_the_other() {
		$this->refused( array( 'synonyms' => array( 'car, automobile' ), 'redirects' => array( 'x → https://example.org/' ) ), 'perfsearch_bad_redirect', 'Use a page on this site.', 1 );
		$this->assertSame( array(), Rules::groups() );
	}

	public function test_empty_list_removes_one_kind_only() {
		$this->post( array( 'synonyms' => array( 'car, automobile' ), 'redirects' => array( 'hours → /contact/' ) ) );
		$this->assertSame( 200, $this->post( array( 'synonyms' => array() ) )->get_status() );
		$this->assertSame( array(), $this->rows( 2 ) );
		$this->assertSame( array(), $this->rows( 3 ) );
		$this->assertFalse( Settings::get()['synonyms'] );
		$this->assertTrue( Settings::get()['redirects'] );
		$this->assertSame( array( 'hours' => '/contact/' ), Rules::redirects() );
	}

	public function test_reads_run_no_query_without_rules() {
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->assertSame( array(), Rules::synonyms_for( array( 'car' ) ) );
		$this->assertNull( Rules::redirect_for( 'hours' ) );
		$this->assertSame( $before, $wpdb->num_queries );
		$this->post( array( 'synonyms' => array( 'car, automobile' ), 'redirects' => array( 'hours → /contact/' ) ) );
		$this->assertSame( array( 'car' => array( 'automobile' ) ), Rules::synonyms_for( array( 'car', 'zzz' ) ) );
	}

	public function test_a_redirect_read_with_the_table_dropped_is_quiet_and_sets_rules_missing() {
		global $wpdb;
		$this->post( array( 'redirects' => array( 'opening hours → /contact/' ) ) );
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'rules' ) );
		$shown = $wpdb->show_errors;
		$wpdb->show_errors();
		ob_start();
		$address = Rules::redirect_for( 'opening hours' );
		$printed = ob_get_clean();
		$wpdb->show_errors( $shown );
		$this->assertNull( $address );
		$this->assertSame( '', $printed );
		$this->assertTrue( State::get()['rules_missing'] );
	}

	public function test_a_redirect_read_with_the_table_present_keeps_the_flag_and_adds_no_statement() {
		global $wpdb;
		$this->post( array( 'redirects' => array( 'opening hours → /contact/' ) ) );
		$before = $wpdb->num_queries;
		$this->assertSame( '/contact/', Rules::redirect_for( 'opening hours' ) );
		$this->assertSame( $before + 1, $wpdb->num_queries );
		$this->assertFalse( State::get()['rules_missing'] );
	}

	public function test_a_missing_table_is_created_on_save() {
		Tables::drop_all();
		$this->assertSame( 200, $this->post( array( 'synonyms' => array( 'car, automobile' ) ) )->get_status() );
		$this->assertSame( array( 'car, automobile' ), Rules::groups() );
	}
}
