<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\SiteSearch
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfsearch_like  = '%' . $wpdb->esc_like( 'perfsearch' ) . '%';
$perfsearch_found = array();
$perfsearch_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfsearch_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfsearch_found[] = $where . ':' . $name;
	}
};

$perfsearch_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfsearch_sites as $perfsearch_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfsearch_site );
	}
	$perfsearch_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfsearch_like ) );
	$perfsearch_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfsearch_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfsearch_hooks ) {
		foreach ( array_keys( (array) $perfsearch_hooks ) as $perfsearch_hook ) {
			if ( false !== strpos( (string) $perfsearch_hook, 'perfsearch' ) ) {
				$perfsearch_found[] = 'cron:' . $perfsearch_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfsearch_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfsearch' ) . '%' ) );
	$perfsearch_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfsearch_groups ) ) ) ) {
		$perfsearch_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfsearch_groups} WHERE slug LIKE %s", $perfsearch_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfsearch_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfsearch_like ) );
}
$perfsearch_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfsearch_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfsearch*' ) as $perfsearch_path ) {
	$perfsearch_found[] = 'uploads:' . basename( (string) $perfsearch_path );
}

$perfsearch_found = array_values( array_unique( $perfsearch_found ) );
sort( $perfsearch_found );
echo wp_json_encode( $perfsearch_found );
