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

		// Before the db_version check below: an upgrade may change what that check finds.
		Lifecycle::maybe_upgrade();

		Jobs\BuildJob::register();
		Jobs\IndexJob::register();
		Jobs\CleanupJob::register();
		// Outside the db_version check: a site whose tables failed can still ask for a build.
		Rest::register();
		Languages::register();
		add_action( 'admin_init', array( Lifecycle::class, 'add_privacy_text' ) );
		if ( is_admin() ) {
			Admin\Screen::register();
			Core\Diagnostics::register();
		}

		// Sites without tables pay nothing (SPEC F2): the option is autoloaded, so the autoload cache answers and no row is read.
		if ( isset( wp_load_alloptions()['perfsearch_db_version'] ) ) {
			add_action( 'pre_get_posts', array( QueryHook::class, 'handle' ), 100 );
			add_action( 'template_redirect', array( Redirector::class, 'maybe_redirect' ), 1 );
			Watcher::register();
		}

		if ( is_multisite() ) {
			if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( is_plugin_active_for_network( plugin_basename( PERFSEARCH_FILE ) ) ) {
				add_action( 'wp_initialize_site', array( Lifecycle::class, 'site_added' ), 100 );
				add_action( 'wp_uninitialize_site', array( Lifecycle::class, 'site_removed' ) );
			}
		}

		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-search', Cli::class );
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfsearch_loaded' );
	}

	/**
	 * Tells WooCommerce the plugin works with high-performance order storage and the cart and checkout blocks (CORE C1).
	 */
	public static function declare_woocommerce(): void {
		if ( ! class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			return;
		}
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( $feature, PERFSEARCH_FILE, true );
		}
	}
}
