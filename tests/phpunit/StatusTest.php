<?php
/**
 * Covers Status: the status header's lines, colours and actions (SPEC §8 F6, §12).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB

use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\Queue;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Status;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

/**
 * One test per row of SPEC F6's table, plus the order of the rows.
 */
class StatusTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::drop_all();
		Tables::ensure();
		Lock::clear();
		delete_option( State::OPTION );
	}

	public function tear_down() {
		remove_all_filters( 'perfsearch_max_posts' );
		remove_all_filters( 'perfsearch_max_terms' );
		Lock::clear();
		Tables::drop_all();
		parent::tear_down();
	}

	private function set_state( array $changes ): void {
		State::write(
			static function () use ( $changes ) {
				return $changes;
			}
		);
	}

	private function ready( array $changes = array() ): void {
		$this->set_state(
			array_merge(
				array(
					'index'    => 'ready',
					'types'    => Extractor::indexed_types(),
					'built_at' => time() - 100,
				),
				$changes
			)
		);
	}

	private function assert_line( array $header, string $colour, string $code, string $text, array $actions = array() ): void {
		$this->assertSame( $colour, $header['colour'] );
		$this->assertSame( $code, $header['code'] );
		$this->assertSame( $text, $header['text'] );
		$this->assertSame( $actions, $header['actions'] );
	}

	public function test_tables_could_not_be_created() {
		$this->ready();
		$this->assert_line( Status::header( 'Boom' ), 'red', 'tables_failed', "The plugin's tables could not be created: Boom. WordPress's own search is in use." );
	}

	public function test_an_unreadable_queue_says_the_tables_are_broken() {
		$this->ready();
		Tables::drop_all();
		$header = Status::header();
		$this->assertSame( 'tables_failed', $header['code'] );
		$this->assertSame( 'red', $header['colour'] );
	}

	public function test_table_missing() {
		$this->set_state(
			array(
				'index'      => 'stopped',
				'stopped_by' => 'table_missing',
			)
		);
		$this->assert_line( Status::header(), 'red', 'table_missing', "One of the plugin's tables was missing, so WordPress's own search is in use. Build the index again to restore it.", array( 'build' ) );
	}

	public function test_search_failed() {
		$this->set_state(
			array(
				'index'      => 'stopped',
				'stopped_by' => 'search_failed',
				'last_error' => State::error( 'Oops' ),
			)
		);
		$this->assert_line( Status::header(), 'red', 'search_failed', "Searches stopped after 5 database errors in a row: Oops. WordPress's own search is in use.", array( 'build' ) );
	}

	public function test_build_failed() {
		$this->set_state(
			array(
				'index'      => 'stopped',
				'stopped_by' => 'build_failed',
				'last_error' => State::error( 'Bad insert' ),
			)
		);
		$this->assert_line( Status::header(), 'red', 'build_failed', "The index could not be built: Bad insert. WordPress's own search is in use.", array( 'build' ) );
	}

	public function test_cancel() {
		$this->set_state(
			array(
				'index'      => 'stopped',
				'stopped_by' => 'cancel',
			)
		);
		$this->assert_line( Status::header(), 'amber', 'cancel', "The index is not built, so WordPress's own search is in use.", array( 'build' ) );
	}

	public function test_stalled_without_a_lock_counts_from_the_request() {
		$this->set_state(
			array(
				'index'              => 'building',
				'build_requested_at' => time() - 11 * 60 - 5,
			)
		);
		$header = Status::header();
		$this->assertSame( 'stalled', $header['code'] );
		$this->assertSame( 'amber', $header['colour'] );
		$this->assertStringContainsString( 'The build has not moved for 11 minutes.', $header['text'] );
		$this->assertSame( array( 'build', 'cancel' ), $header['actions'] );
	}

	public function test_building() {
		$this->set_state(
			array(
				'index'              => 'building',
				'build_requested_at' => time() - 30,
				'build_done'         => 1200,
				'build_total'        => 5000,
			)
		);
		$this->assert_line( Status::header(), 'amber', 'building', "Building the index: 1,200 of 5,000 posts. WordPress's own search is in use until it finishes.", array( 'cancel' ) );
	}

	public function test_update_failing() {
		$this->ready(
			array(
				'failed_batches' => 3,
				'last_error'     => State::error( 'Disk' ),
			)
		);
		$this->assert_line( Status::header(), 'amber', 'update_failing', 'Changed posts are not reaching the index: Disk.', array( 'update' ) );
	}

	public function test_queue_waiting() {
		$this->ready();
		Queue::add( Queue::POST, array( 5, 6 ) );
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Tables::name( 'queue' ) . ' SET queued = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 61 MINUTE)' );
		$this->assert_line( Status::header(), 'amber', 'queue_waiting', '2 changed posts have been waiting over an hour. Background tasks may not be running on this site.', array( 'update' ) );
	}

	public function test_index_full() {
		add_filter(
			'perfsearch_max_posts',
			static function () {
				return 10;
			}
		);
		$this->ready( array( 'docs' => 10 ) );
		$this->assert_line( Status::header(), 'amber', 'index_full', "The index holds the 10 newest posts. Older posts can't be found by search. Raise the cap with the perfsearch_max_posts filter." );
	}

	public function test_search_failures() {
		$this->ready(
			array(
				'search_failures' => 2,
				'last_error'      => State::error( 'Err' ),
			)
		);
		$this->assert_line( Status::header(), 'amber', 'search_failures', "2 searches failed and were answered by WordPress's own search: Err." );
	}

	public function test_log_missing() {
		$this->ready( array( 'log_missing' => true ) );
		$this->assert_line( Status::header(), 'amber', 'log_missing', 'The search counts table was missing, so counting paused. It has been created again; earlier counts are lost. Search was not affected.' );
	}

	public function test_rules_missing() {
		$this->ready( array( 'rules_missing' => true ) );
		$this->assert_line( Status::header(), 'amber', 'rules_missing', 'The synonyms and redirects table was missing, so they paused. It has been created again; the earlier ones are lost. Search was not affected.' );
		$this->ready(
			array(
				'rules_missing' => true,
				'log_missing'   => true,
			)
		);
		$this->assertSame( 'log_missing', Status::header()['code'] );
	}

	public function test_diagnostics_rules_table_line() {
		$this->ready( array( 'rules_missing' => true ) );
		$this->assertSame( 'yes', Status::diagnostics()['Rules table missing'] );
		$this->ready( array( 'rules_missing' => false ) );
		$this->assertSame( 'no', Status::diagnostics()['Rules table missing'] );
	}

	public function test_terms_full() {
		$this->ready( array( 'terms_full' => true ) );
		$this->assert_line( Status::header(), 'amber', 'terms_full', 'The dictionary is full at 500,000 words, so new words are not being added. Raise the cap with the perfsearch_max_terms filter, then press Build index.', array( 'build' ) );
	}

	public function test_types_changed() {
		$this->ready( array( 'types' => array( 'nothing' ) ) );
		$this->assert_line( Status::header(), 'amber', 'types_changed', 'The content types to search have changed. The index is rebuilt overnight; press Build index to do it now.', array( 'build' ) );
	}

	public function test_on_with_no_posts() {
		$built = time() - 100;
		$this->ready(
			array(
				'docs'     => 0,
				'built_at' => $built,
			)
		);
		$time = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $built );
		$this->assert_line( Status::header(), 'green', 'on', "Search is on. 0 posts indexed. Last updated $time." );
	}

	public function test_the_later_of_built_and_indexed_is_shown() {
		$later = time() - 10;
		$this->ready(
			array(
				'docs'            => 3,
				'last_indexed_at' => $later,
			)
		);
		$time = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $later );
		$this->assertStringContainsString( "Last updated $time.", Status::header()['text'] );
	}

	public function test_the_higher_row_wins() {
		$this->ready(
			array(
				'search_failures' => 2,
				'terms_full'      => true,
			)
		);
		$this->assertSame( 'search_failures', Status::header()['code'] );
	}

	public function test_header_runs_three_statements_at_most() {
		// The settings option is autoloaded once saved; Extractor reads it from the options cache.
		update_option( 'perfsearch_settings', array() );
		$this->ready( array( 'docs' => 4 ) );
		Status::header();
		$seen = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$seen ) {
				$seen[] = $sql;
				return $sql;
			}
		);
		Status::header();
		$this->assertLessThanOrEqual( 3, count( $seen ), implode( "\n", $seen ) );
	}

	public function test_diagnostics_lists_state_sizes_queue_settings_and_caps() {
		$this->ready(
			array(
				'docs'       => 12,
				'last_error' => State::error( 'boom' ),
			)
		);
		$lines = Status::diagnostics();
		$this->assertSame( 'ready', $lines['Index state'] );
		$this->assertSame( '12', $lines['Posts indexed'] );
		foreach ( Tables::ALL as $short ) {
			$this->assertArrayHasKey( 'Table ' . $short, $lines );
		}
		$this->assertSame( '0 rows', $lines['Queue'] );
		$this->assertSame( 'all', $lines['Search in'] );
		$this->assertSame( array( '50000', '500000', '500', '500' ), array( $lines['Cap, posts'], $lines['Cap, words'], $lines['Cap, results'], $lines['Cap, log texts a day'] ) );
		$this->assertStringContainsString( 'boom', $lines['Last error'] );
	}

	public function test_diagnostics_marks_a_missing_table() {
		Tables::drop_all();
		$this->assertSame( 'missing', Status::diagnostics()['Table postings'] );
	}
}
