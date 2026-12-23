<?php
/**
 * Covers Core\Diagnostics: the pasted block and the Site Health section (CORE C8, SPEC §8 F6).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests\Core;

// phpcs:disable WordPress.DB

use Performant\SiteSearch\Core\Diagnostics;
use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Status;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

/**
 * The block holds no search text, dictionary word, address or URL beyond the home host.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		delete_option( State::OPTION );
		Events::clear();
	}

	public function tear_down() {
		Tables::drop_all();
		Events::clear();
		parent::tear_down();
	}

	private function state( array $changes ): void {
		State::write(
			static function () use ( $changes ) {
				return $changes;
			}
		);
	}

	public function test_text_holds_no_search_text_word_address_or_url() {
		global $wpdb;
		$this->state(
			array(
				'index'      => 'ready',
				'types'      => Extractor::indexed_types(),
				'skip_terms' => array( 'banana' ),
				'built_at'   => time() - 100,
			)
		);
		$wpdb->insert(
			Tables::name( 'terms' ),
			array(
				'term' => 'banana',
			)
		);
		$wpdb->insert(
			Tables::name( 'log' ),
			array(
				'day'        => gmdate( 'Y-m-d' ),
				'query_hash' => md5( 'sourdough bread' ),
				'query'      => 'sourdough bread',
				'searches'   => 2,
			)
		);
		update_option( 'perfsearch_settings', array( 'log' => true ) );

		$text = Diagnostics::text( Status::diagnostics() );

		foreach ( array( 'sourdough', 'bread', 'banana', '@' ) as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, $text );
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		preg_match_all( '#https?://\S+#', $text, $urls );
		$this->assertSame( array( 'http://' . $host ), array_unique( $urls[0] ) );
		$this->assertStringContainsString( 'WordPress: ' . get_bloginfo( 'version' ), $text );
		$this->assertStringContainsString( 'PHP: ' . PHP_VERSION, $text );
		$this->assertStringContainsString( wp_get_theme()->get( 'Name' ), $text );
	}

	public function test_site_health_section_matches_the_product_lines() {
		$this->state( array( 'index' => 'ready' ) );
		$product = Status::diagnostics();
		$info    = Diagnostics::site_health( array(), $product );
		$this->assertSame( 'ready', $info['performant-site-search']['fields']['index-state']['value'] );
		$this->assertSame( $product['Index state'], $info['performant-site-search']['fields']['index-state']['value'] );
	}

	public function test_the_filter_is_hooked() {
		Diagnostics::register();
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own hook.
		$this->assertArrayHasKey( 'performant-site-search', $info );
	}

	public function test_problems_hold_the_red_line() {
		$this->state(
			array(
				'index'      => 'stopped',
				'stopped_by' => 'table_missing',
			)
		);
		$text = Diagnostics::text( Status::diagnostics() );
		$this->assertMatchesRegularExpression( '/Problems:\n  table_missing: /', $text );
	}

	public function test_events_are_listed_newest_first() {
		Events::record( 'first_event' );
		Events::failure( 'search', 'second failure' );
		$text = Diagnostics::text( array() );
		$this->assertLessThan( strpos( $text, 'first_event' ), strpos( $text, 'search: second failure' ) );
	}
}
