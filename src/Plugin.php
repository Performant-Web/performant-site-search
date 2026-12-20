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
		Jobs\IndexJob::register();

		// Sites without tables pay nothing (SPEC F2): the option is autoloaded, so the autoload cache answers and no row is read.
		if ( isset( wp_load_alloptions()['perfsearch_db_version'] ) ) {
			add_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
			Watcher::register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-search', Cli::class );
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfsearch_loaded' );
	}
}
