<?php
/**
 * Covers Lifecycle: activation, migration check, deactivation and uninstall (SPEC §14, CORE C12).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

// phpcs:disable WordPress.DB, WordPress.Arrays.ArrayDeclarationSpacing

use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Jobs;
use Performant\SiteSearch\Jobs\BuildJob;
use Performant\SiteSearch\Jobs\Lock;
use Performant\SiteSearch\Lifecycle;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_UnitTestCase;

/**
 * Each test pins one acceptance row of the Lifecycle issue.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Jobs::use_runner( 'wp-cron' );
		BuildJob::register();
		$this->wipe();
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		$this->wipe();
		Jobs::use_runner( null );
		parent::tear_down();
	}

	private function wipe(): void {
		global $wpdb;
		Jobs::unschedule_all();
		Tables::drop_all();
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'perfsearch\\_%'" );
		wp_cache_flush();
	}

	private function ours(): array {
		global $wpdb;
		return $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'perfsearch\\_%'" );
	}

	public function test_activate_sets_everything_up_and_asks_for_a_build() {
		global $wp_filter;
		$before = isset( $wp_filter['admin_notices'] ) ? count( $wp_filter['admin_notices']->callbacks ) : 0;
		ob_start();
		Lifecycle::activate();
		$this->assertSame( '', ob_get_clean() );
		$after = isset( $wp_filter['admin_notices'] ) ? count( $wp_filter['admin_notices']->callbacks ) : 0;
		$this->assertSame( $before, $after );

		$this->assertSame( array(), Tables::missing() );
		$this->assertSame( '1', get_option( 'perfsearch_db_version' ) );
		$autoload = $GLOBALS['wpdb']->get_var( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'perfsearch_db_version'" );
		$this->assertContains( $autoload, array( 'yes', 'on', 'auto-on', 'auto' ) );
		$state = State::get();
		$this->assertSame( 'building', $state['index'] );
		$this->assertNotEmpty( $state['build_id'] );
		$this->assertCount( 1, $this->pending( 'perfsearch_job_build' ) );
	}

	private function pending( string $hook ): array {
		$found = array();
		foreach ( (array) _get_cron_array() as $events ) {
			if ( isset( $events[ $hook ] ) ) {
				$found[] = $events[ $hook ];
			}
		}
		return $found;
	}

	public function test_activate_failure_stays_stopped_and_asks_for_nothing() {
		global $wpdb;
		add_filter(
			'query',
			static function ( $sql ) use ( $wpdb ) {
				return false !== strpos( $sql, 'CREATE TABLE ' . $wpdb->prefix . 'perfsearch_docs' ) ? 'CREATE TABLE ???' : $sql;
			}
		);
		Lifecycle::activate();
		$this->assertFalse( get_option( 'perfsearch_db_version' ) );
		$state = State::get();
		$this->assertSame( 'stopped', $state['index'] );
		$this->assertSame( 'table_missing', $state['stopped_by'] );
		$this->assertNotEmpty( $state['last_error']['text'] );
		$failures = Events::recent( 20, 'failure' );
		$this->assertCount( 1, $failures );
		$this->assertSame( 'lifecycle', $failures[0]['source'] ?? 'lifecycle' );
		$this->assertCount( 0, $this->pending( 'perfsearch_job_build' ) );
	}

	public function test_deactivate_stops_jobs_and_keeps_data() {
		Lifecycle::activate();
		Lock::take( 'build' );
		Lifecycle::deactivate();
		$this->assertCount( 0, $this->pending( 'perfsearch_job_build' ) );
		$this->assertNull( Lock::current() );
		$this->assertSame( array(), Tables::missing() );
		$this->assertNotFalse( get_option( State::OPTION ) );
		$this->assertSame( '1', get_option( 'perfsearch_db_version' ) );
	}

	public function test_maybe_upgrade_runs_no_query_and_sets_nothing() {
		global $wpdb;
		update_option( 'perfsearch_db_version', '1', true );
		$queries = $wpdb->num_queries;
		Lifecycle::maybe_upgrade();
		$this->assertSame( $queries, $wpdb->num_queries );

		delete_option( 'perfsearch_db_version' );
		Lifecycle::maybe_upgrade();
		$this->assertFalse( get_option( 'perfsearch_db_version' ) );
	}

	public function test_uninstall_removes_everything() {
		Lifecycle::activate();
		update_option( 'perfsearch_settings', array( 'a' => 1 ) );
		update_option( 'perfsearch_joblock_build', 1 );
		Events::record( 'x' );
		Lifecycle::uninstall();
		$this->assertCount( count( Tables::ALL ), Tables::missing() );
		$this->assertSame( array(), $this->ours() );
		$this->assertCount( 0, $this->pending( 'perfsearch_job_build' ) );
	}

	public function test_uninstall_keeps_settings_log_and_events_when_asked() {
		Lifecycle::activate();
		update_option( 'perfsearch_settings', array( 'a' => 1 ) );
		update_option( 'perfsearch_keep_data', 1 );
		Events::record( 'x' );
		Lifecycle::uninstall();
		$this->assertSame( array( 'terms', 'trigrams', 'postings', 'docs', 'queue' ), Tables::missing() );
		$names = $this->ours();
		sort( $names );
		$this->assertSame( array( 'perfsearch_events', 'perfsearch_settings' ), $names );
	}

	/**
	 * With three sites set up, nothing of ours is left on any of them.
	 *
	 * @group ms-required
	 */
	public function test_uninstall_cleans_every_site_of_a_network() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		$ids = array_merge( array( get_current_blog_id() ), self::factory()->blog->create_many( 2 ) );
		foreach ( $ids as $id ) {
			switch_to_blog( $id );
			Tables::ensure();
			update_option( 'perfsearch_db_version', '1' );
			update_option( 'perfsearch_settings', array() );
			restore_current_blog();
		}
		Lifecycle::uninstall();
		foreach ( $ids as $id ) {
			switch_to_blog( $id );
			$this->assertCount( count( Tables::ALL ), Tables::missing() );
			$this->assertSame( array(), $this->ours() );
			restore_current_blog();
		}
		unset( $wpdb );
	}
}
