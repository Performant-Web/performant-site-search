<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\SiteSearch
 */

define( 'WP_UNINSTALL_PLUGIN', 'performant-site-search/performant-site-search.php' );

// Action Scheduler's functions, present only when WooCommerce (or the plugin) is loaded.
if ( ! function_exists( 'as_schedule_single_action' ) ) {
	/** @return int */
	function as_schedule_single_action( int $timestamp, string $hook, array $args = array(), string $group = '' ) {} // phpcs:ignore
	/** @return int */
	function as_schedule_recurring_action( int $timestamp, int $interval, string $hook, array $args = array(), string $group = '' ) {} // phpcs:ignore
	/** @return int|bool|null */
	function as_next_scheduled_action( string $hook, $args = null, string $group = '' ) {} // phpcs:ignore
	/** @return void */
	function as_unschedule_all_actions( string $hook = '', array $args = array(), string $group = '' ) {} // phpcs:ignore
}
