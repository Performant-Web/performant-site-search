<?php
/**
 * Uninstall: drops our tables and deletes our options and jobs, keeping settings, counts and the event log
 * only when "Keep settings and search counts" is on (SPEC §14).
 *
 * @package Performant\SiteSearch
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\SiteSearch\Autoloader::register( __DIR__ . '/src' );

Performant\SiteSearch\Lifecycle::uninstall();
