<?php
/**
 * Plugin Name:       Performant Site Search
 * Description:       Better site search: results ranked by relevance and forgiving of typos, run entirely on your own site. No outside service, no account.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-site-search
 *
 * @package Performant\SiteSearch
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFSEARCH_VERSION', '0.1.0' );
define( 'PERFSEARCH_FILE', __FILE__ );
define( 'PERFSEARCH_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\SiteSearch\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\SiteSearch\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\SiteSearch\Autoloader::register( __DIR__ . '/src' );

add_action( 'plugins_loaded', array( Performant\SiteSearch\Plugin::class, 'boot' ) );

register_activation_hook( __FILE__, array( Performant\SiteSearch\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\SiteSearch\Lifecycle::class, 'deactivate' ) );
