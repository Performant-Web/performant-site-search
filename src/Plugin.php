<?php
/**
 * Plugin entry point.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Jobs\BuildJob::register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-search', Cli::class );
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfsearch_loaded' );
	}
}
