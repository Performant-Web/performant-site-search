<?php
/**
 * CORE C8: the plain-text diagnostics block and the Site Health → Info section.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Core;

use Performant\SiteSearch\Status;

/**
 * Static methods only. Nothing personal: no user, no search text, no full URL, no path.
 */
final class Diagnostics {

	/**
	 * Hooks the Site Health section.
	 */
	public static function register(): void {
		add_filter(
			'debug_information',
			static function ( $info ) {
				return self::site_health( (array) $info, Status::diagnostics() );
			}
		);
	}

	/**
	 * The block to paste into a support request.
	 *
	 * @param array<string, string>                                                     $product The product's lines, label to value.
	 * @param array{colour: string, code: string, text: string, actions: string[]}|null $header  The status line already read this request, to save its queries.
	 */
	public static function text( array $product, ?array $header = null ): string {
		$lines   = array( 'Performant Site Search ' . ( defined( 'PERFSEARCH_VERSION' ) ? PERFSEARCH_VERSION : '' ) );
		$lines   = array_merge( $lines, self::environment() );
		$lines[] = 'Job runner: ' . self::runner();
		foreach ( $product as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		$header  = $header ?? Status::header();
		$lines[] = '';
		$lines[] = 'Problems:';
		$lines[] = 'green' === $header['colour'] ? '  none' : '  ' . $header['code'] . ': ' . $header['text'];
		$lines[] = '';
		$lines[] = 'Last events (newest first, UTC):';
		foreach ( Events::recent( 20 ) as $entry ) {
			$lines[] = '  ' . gmdate( 'Y-m-d H:i:s', $entry['time'] ) . ' ' . $entry['type'] . ( '' === $entry['message'] ? '' : ': ' . $entry['message'] );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Adds our section to Site Health → Info.
	 *
	 * @param array<string, mixed>  $info    The debug information.
	 * @param array<string, string> $product The product's lines.
	 * @return array<string, mixed>
	 */
	public static function site_health( array $info, array $product ): array {
		$fields = array();
		foreach ( $product as $label => $value ) {
			$fields[ sanitize_title( $label ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$info['performant-site-search'] = array(
			'label'  => __( 'Performant Site Search', 'performant-site-search' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * WordPress, PHP, database, web server, home address (scheme and host), theme and plugins.
	 *
	 * @return string[]
	 */
	private static function environment(): array {
		global $wpdb, $wp_version;
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$home   = wp_parse_url( home_url() );
		$theme  = wp_get_theme();
		$lines  = array(
			'WordPress: ' . $wp_version,
			'Multisite: ' . ( is_multisite() ? 'yes' : 'no' ),
			'PHP: ' . PHP_VERSION,
			'Database: ' . $wpdb->db_server_info(),
			'Web server: ' . ( '' !== $server ? $server : 'unknown' ),
			'Home: ' . ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ),
			'Theme: ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			'Active plugins:',
		);
		$active = (array) get_option( 'active_plugins', array() );
		foreach ( $active as $file ) {
			$fields  = array(
				'Name'    => 'Plugin Name',
				'Version' => 'Version',
			);
			$data    = get_file_data( WP_PLUGIN_DIR . '/' . $file, $fields );
			$lines[] = '  ' . ( '' !== $data['Name'] ? $data['Name'] : $file ) . ' ' . $data['Version'];
		}
		return $lines;
	}

	/**
	 * Action Scheduler or WP-Cron, and whether WP-Cron is switched off.
	 */
	private static function runner(): string {
		$name = function_exists( 'as_schedule_single_action' ) ? 'Action Scheduler' : 'WP-Cron';
		return $name . ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? ' (DISABLE_WP_CRON is set)' : '' );
	}
}
