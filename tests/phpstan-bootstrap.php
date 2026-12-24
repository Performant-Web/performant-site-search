<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\SiteSearch
 */

namespace {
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
	/** @return array<int|string, mixed> */
	function as_get_scheduled_actions( array $args = array(), string $return_format = 'objects' ) {} // phpcs:ignore
}

if ( ! class_exists( 'ActionScheduler' ) ) {
	class ActionScheduler_Store { // phpcs:ignore
		/** @param string $action_id */
		public function delete_action( $action_id ) {} // phpcs:ignore
	}
	class ActionScheduler { // phpcs:ignore
		/** @return ActionScheduler_Store */
		public static function store() {} // phpcs:ignore
	}
}

// WP-CLI, present only inside wp.
if ( ! class_exists( 'WP_CLI' ) ) {
	class WP_CLI { // phpcs:ignore
		/** @param string $name @param mixed $callable */
		public static function add_command( $name, $callable, $args = array() ) {} // phpcs:ignore
		/** @param string $line */
		public static function line( $line = '' ) {} // phpcs:ignore
		/** @param string $message */
		public static function success( $message ) {} // phpcs:ignore
		/** @param string $message @param bool $exit */
		public static function error( $message, $exit = true ) {} // phpcs:ignore
		/** @param int $code */
		public static function halt( $code ) {} // phpcs:ignore
	}
}
}

namespace WP_CLI\Utils {

if ( ! function_exists( 'WP_CLI\Utils\make_progress_bar' ) ) {
	/** @return \cli\progress\Bar */
	function make_progress_bar( string $message, int $count ) {} // phpcs:ignore
}

if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
	/** @param array<int, array<string, mixed>> $items */
	function format_items( string $format, array $items, array $fields ): void {} // phpcs:ignore
}
}

namespace cli\progress {
	class Bar { // phpcs:ignore
		/** @return void */
		public function tick( int $increment = 1 ) {} // phpcs:ignore
		/** @return void */
		public function finish() {} // phpcs:ignore
	}
}
