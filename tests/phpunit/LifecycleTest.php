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
use Performant\SiteSearch\QueryHook;
use Performant\SiteSearch\Watcher;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use Performant\SiteSearch\Tokenizer;
use WP_Query;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/search/create.php';

/**
 * Each test pins one acceptance row of the Lifecycle issue.
 */
class LifecycleTest extends WP_UnitTestCase {

	/** Matches SQL that names one of our tables, with or without the blog prefix. */
	private const OUR_TABLE_SQL = '/perfsearch_(terms|trigrams|postings|docs|queue|log)\b/';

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
		Jobs::use_runner( 'wp-cron' );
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
		$this->assertSame( (string) Lifecycle::DB_VERSION, get_option( 'perfsearch_db_version' ) );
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
		$this->assertSame( (string) Lifecycle::DB_VERSION, get_option( 'perfsearch_db_version' ) );
	}

	public function test_maybe_upgrade_runs_no_query_and_sets_nothing() {
		global $wpdb;
		update_option( 'perfsearch_db_version', (string) Lifecycle::DB_VERSION, true );
		$queries = $wpdb->num_queries;
		Lifecycle::maybe_upgrade();
		$this->assertSame( $queries, $wpdb->num_queries );

		delete_option( 'perfsearch_db_version' );
		Lifecycle::maybe_upgrade();
		$this->assertFalse( get_option( 'perfsearch_db_version' ) );
	}

	/** Turns the current Schema 2 tables into what v0.1 left behind. */
	private function make_v01_database(): void {
		global $wpdb;
		Lifecycle::activate();
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'pairs' ) );
		$wpdb->query( 'DROP TABLE ' . Tables::name( 'rules' ) );
		$wpdb->query( 'ALTER TABLE ' . Tables::name( 'docs' ) . ' DROP COLUMN posted, DROP COLUMN lang' );
		$wpdb->query( 'ALTER TABLE ' . Tables::name( 'postings' ) . ' DROP COLUMN tf_comments' );
		Jobs::unschedule_all();
		update_option( 'perfsearch_db_version', '1', true );
		State::write(
			static function () {
				return array(
					'index'     => 'ready',
					'tokenizer' => 1,
				);
			}
		);
	}

	private function columns( string $short ): array {
		global $wpdb;
		return $wpdb->get_col( 'SHOW COLUMNS FROM ' . Tables::name( $short ) );
	}

	public function test_migration_2_adds_schema_2_and_rebuilds() {
		$this->make_v01_database();
		$this->assertNotContains( 'lang', $this->columns( 'docs' ) );

		Lifecycle::maybe_upgrade();

		$this->assertSame( '2', get_option( 'perfsearch_db_version' ) );
		$this->assertSame( array(), Tables::missing() );
		$this->assertContains( 'posted', $this->columns( 'docs' ) );
		$this->assertContains( 'lang', $this->columns( 'docs' ) );
		$this->assertContains( 'tf_comments', $this->columns( 'postings' ) );
		$this->assertSame( 'building', State::get()['index'] );

		BuildJob::run( microtime( true ) + 60 );
		$state = State::get();
		$this->assertSame( 'ready', $state['index'] );
		$this->assertSame( Tokenizer::VERSION, $state['tokenizer'] );
	}

	/**
	 * Rows (lab fixture row numbers) of the main query's posts for a URL.
	 *
	 * @param array<int, int> $ids Row => post ID.
	 * @param string          $url The URL.
	 * @return array<int, int|string>
	 */
	private function rows( array $ids, string $url ): array {
		$this->go_to( $url );
		global $wp_query;
		$flip = array_flip( $ids );
		return array_map( fn( $p ) => $flip[ $p->ID ] ?? $p->post_title, $wp_query->posts );
	}

	/**
	 * A v0.1 database, upgraded and rebuilt, still answers the v0.1 searches (SPEC §12 v0.2).
	 */
	public function test_upgraded_v01_database_answers_the_v01_searches() {
		$ids = perfsearch_lab_create_fixture();
		$this->make_v01_database();
		Lifecycle::maybe_upgrade();
		// Self-check: while the rebuild is pending, a v0.1 index must not answer. WordPress's own search answers instead, and it has no typo matching.
		add_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		try {
			$this->assertNotSame( 'ready', State::get()['index'] );
			$this->assertSame( array(), $this->rows( $ids, '/?s=sourdouhg' ) );
		} finally {
			remove_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		}
		$tries = 0;
		do {
			BuildJob::run( microtime( true ) + 60 );
			++$tries;
		} while ( $tries < 20 && 'ready' !== State::get()['index'] );
		wp_cache_flush();
		$this->assertSame( 'ready', State::get()['index'] );

		add_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		try {
			$this->assertSame( array( 1, 3 ), $this->rows( $ids, '/?s=sourdough' ) );
			$this->assertSame( array( 1, 3 ), $this->rows( $ids, '/?s=sourdouhg' ) );
			$brea = $this->rows( $ids, '/?s=brea' );
			$this->assertEqualsCanonicalizing( array( 1, 2, 5 ), $brea );
			$this->assertNotContains( 11, $brea );
			$this->assertSame( array( 2 ), $this->rows( $ids, '/?s=bananna+bread' ) );
			$this->assertSame( array( 3, 7 ), $this->rows( $ids, '/?s=bakery&post_type=page' ) );
			$tagged = $this->rows( $ids, '/?s=bread&tag=baking' );
			$this->assertEqualsCanonicalizing( array( 1, 2 ), $tagged );
			$this->assertNotContains( 5, $tagged );
			$this->assertSame( array( 6 ), $this->rows( $ids, '/?s=-bread+soup' ) );
		} finally {
			remove_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
		}
	}

	/**
	 * Each site of a network upgrades on its own request, not on another site's.
	 *
	 * @group ms-required
	 */
	public function test_each_network_site_upgrades_on_its_own() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->temp_filters_off();
		$a = self::factory()->blog->create();
		$b = self::factory()->blog->create();
		try {
			foreach ( array( $a, $b ) as $site ) {
				switch_to_blog( $site );
				Tables::drop_all();
				$this->make_v01_database();
				wp_cache_flush();
				restore_current_blog();
			}

			switch_to_blog( $a );
			Lifecycle::maybe_upgrade();
			wp_cache_flush();
			$this->assertSame( '2', get_option( 'perfsearch_db_version' ) );
			$this->assertSame( array(), Tables::missing() );
			restore_current_blog();

			switch_to_blog( $b );
			$this->assertSame( '1', get_option( 'perfsearch_db_version' ) );
			$this->assertEqualsCanonicalizing( array( 'pairs', 'rules' ), Tables::missing() );
			$this->assertNotContains( 'lang', $this->columns( 'docs' ) );
			Lifecycle::maybe_upgrade();
			wp_cache_flush();
			$this->assertSame( '2', get_option( 'perfsearch_db_version' ) );
			$this->assertSame( array(), Tables::missing() );
			restore_current_blog();
		} finally {
			while ( ms_is_switched() ) {
				restore_current_blog();
			}
		}
	}

	public function test_migration_2_twice_is_harmless_and_requests_one_build() {
		global $wpdb;
		$this->make_v01_database();
		Lifecycle::maybe_upgrade();
		update_option( 'perfsearch_db_version', '1', true );
		$wpdb->last_error = '';
		Lifecycle::maybe_upgrade();
		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( '2', get_option( 'perfsearch_db_version' ) );
		$this->assertCount( 1, $this->pending( 'perfsearch_job_build' ) );
	}

	public function test_migration_2_failure_keeps_version_and_stops() {
		global $wpdb;
		$this->make_v01_database();
		add_filter(
			'query',
			static function ( $sql ) use ( $wpdb ) {
				return false !== strpos( $sql, 'ALTER TABLE ' . $wpdb->prefix . 'perfsearch_docs' ) ? 'ALTER TABLE ???' : $sql;
			}
		);
		Lifecycle::maybe_upgrade();
		$this->assertSame( '1', get_option( 'perfsearch_db_version' ) );
		$state = State::get();
		$this->assertSame( 'stopped', $state['index'] );
		$this->assertSame( 'table_missing', $state['stopped_by'] );
	}

	public function test_uninstall_without_keep_drops_all_eight() {
		Lifecycle::activate();
		Lifecycle::uninstall();
		$this->assertCount( 8, Tables::missing() );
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
		$this->assertSame( array( 'terms', 'trigrams', 'postings', 'docs', 'pairs', 'queue' ), Tables::missing() );
		$names = $this->ours();
		sort( $names );
		$this->assertSame( array( 'perfsearch_events', 'perfsearch_settings' ), $names );
	}

	/**
	 * With three sites set up and one never set up, nothing of ours is left on any of them.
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
		// A fourth site that was never set up.
		$ids[] = self::factory()->blog->create();
		Lifecycle::uninstall();
		foreach ( $ids as $id ) {
			switch_to_blog( $id );
			$this->assertCount( count( Tables::ALL ), Tables::missing() );
			$this->assertSame( array(), $this->ours() );
			restore_current_blog();
		}
		unset( $wpdb );
	}

	/**
	 * Makes the site hooks act as they do when the plugin is network-active.
	 */
	private function network_hooks(): void {
		add_action( 'wp_initialize_site', array( Lifecycle::class, 'site_added' ), 100 );
		add_action( 'wp_uninitialize_site', array( Lifecycle::class, 'site_removed' ) );
		$this->temp_filters_off();
	}

	private function temp_filters_off(): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * A new site gets six tables, the version and a build; a deleted one loses them, "Keep" or not.
	 *
	 * @group ms-required
	 */
	public function test_new_site_is_set_up_and_deleted_site_is_cleaned() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->network_hooks();
		$site = wp_insert_site( array( 'domain' => 'new.example.org', 'path' => '/', 'title' => 'New' ) );
		$this->assertIsInt( $site );
		switch_to_blog( $site );
		$this->assertSame( array(), Tables::missing() );
		$this->assertSame( (string) Lifecycle::DB_VERSION, get_option( 'perfsearch_db_version' ) );
		$this->assertSame( 'building', State::get()['index'] );
		update_option( Lifecycle::KEEP_OPTION, 1 );
		$this->assertNotEmpty( $this->ours() );
		$options_table = $GLOBALS['wpdb']->options;
		restore_current_blog();

		$main_docs = $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) );
		wp_delete_site( $site );
		$this->assertSame( $main_docs, $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( 'docs' ) ) );
		$prefix = $GLOBALS['wpdb']->get_blog_prefix( $site );
		$this->assertNull(
			$GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SHOW TABLES LIKE %s', $options_table ) ),
			"the deleted site's options table is gone"
		);
		foreach ( Tables::ALL as $short ) {
			$this->assertNull( $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SHOW TABLES LIKE %s', $prefix . 'perfsearch_' . $short ) ) );
		}
	}

	/**
	 * An older site does nothing until maybe_setup_site() runs there.
	 *
	 * @group ms-required
	 */
	public function test_older_site_is_set_up_on_first_use() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		// A site created before network activation: our hooks weren't there.
		remove_action( 'wp_initialize_site', array( Lifecycle::class, 'site_added' ), 100 );
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		// Table DDL commits, so a reused blog id can carry rows from an earlier test.
		Tables::drop_all();
		Jobs::unschedule_all();
		delete_option( 'perfsearch_db_version' );
		wp_cache_flush();
		$this->assertFalse( get_option( 'perfsearch_db_version', false ) );

		// The spy must be able to see our tables, or the check below proves nothing.
		$this->assertSame( 1, preg_match( self::OUR_TABLE_SQL, 'SELECT * FROM ' . Tables::name( 'docs' ) ), 'The spy pattern matches our docs table on this site.' );

		// Before set-up: a post save and a search touch none of our tables, and nothing is asked for.
		$seen = array();
		$spy  = static function ( $sql ) use ( &$seen ) {
			if ( preg_match( self::OUR_TABLE_SQL, $sql ) ) {
				$seen[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		try {
			Watcher::reset();
			self::factory()->post->create( array( 'post_title' => 'Older site post' ) );
			Watcher::flush();
			add_filter( 'perfsearch_handle_query', '__return_true' );
			$query = new WP_Query( array( 's' => 'older', 'fields' => 'ids' ) );
			QueryHook::handle( $query );
			remove_filter( 'perfsearch_handle_query', '__return_true' );
			$this->assertSame( array(), $seen );
			$this->assertEmpty( $query->get( 'post__in' ) );
			$this->assertCount( count( Tables::ALL ), Tables::missing() );
			$this->assertCount( 0, $this->pending( 'perfsearch_job_build' ) );

			Lifecycle::maybe_setup_site();
			$this->assertSame( array(), Tables::missing() );
			$this->assertSame( 'building', State::get()['index'] );

			// A second call is a no-op: the same build request and the same tables.
			$build_id = State::get()['build_id'];
			$pending  = $this->pending( 'perfsearch_job_build' );
			Lifecycle::maybe_setup_site();
			$this->assertSame( $build_id, State::get()['build_id'] );
			$this->assertSame( $pending, $this->pending( 'perfsearch_job_build' ) );
			$this->assertSame( array(), Tables::missing() );
		} finally {
			remove_filter( 'query', $spy );
			remove_filter( 'perfsearch_handle_query', '__return_true' );
			restore_current_blog();
		}
	}

	/**
	 * After its build runs, a new site answers a search from its own index.
	 *
	 * @group ms-required
	 */
	public function test_new_site_answers_a_search_from_its_own_index() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->network_hooks();
		$site = wp_insert_site( array( 'domain' => 'search.example.org', 'path' => '/', 'title' => 'Search' ) );
		$this->assertIsInt( $site );
		switch_to_blog( $site );
		try {
			$post_id = self::factory()->post->create( array( 'post_title' => 'Zanzibar clove harvest', 'post_content' => 'Zanzibar cloves.' ) );
			BuildJob::run( microtime( true ) + 30 );
			wp_cache_flush();
			$this->assertSame( 'ready', State::get()['index'] );
			add_filter( 'perfsearch_handle_query', '__return_true' );
			$query = new WP_Query( array( 's' => 'zanzibar', 'fields' => 'ids' ) );
			QueryHook::handle( $query );
			remove_filter( 'perfsearch_handle_query', '__return_true' );
			$from_docs = array_map( 'intval', $GLOBALS['wpdb']->get_col( 'SELECT post_id FROM ' . Tables::name( 'docs' ) ) );
			$this->assertContains( $post_id, $from_docs );
			$found = array_map( 'intval', $query->get( 'post__in' ) );
			$this->assertContains( $post_id, $found );
			$this->assertSame( array(), array_diff( $found, $from_docs ), 'Every hit comes from this site\'s own docs.' );
		} finally {
			remove_filter( 'perfsearch_handle_query', '__return_true' );
			restore_current_blog();
			wp_delete_site( $site );
		}
	}
}
