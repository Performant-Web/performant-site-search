<?php
/**
 * The Overview tab: counts, index sizes and the build buttons (SPEC §8 F6).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Admin;

use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Queue;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;

/**
 * Prints the tab. The button group is `hidden` until assets/admin.js removes it.
 */
final class Overview {

	/**
	 * Prints the tab.
	 */
	public static function render(): void {
		$state = State::get();
		$queue = Queue::stats();
		$wait  = is_wp_error( $queue ) ? '—' : number_format_i18n( $queue['count'] );

		echo '<table class="widefat striped" style="max-width:32em"><tbody>';
		self::row( __( 'Posts indexed', 'performant-site-search' ), number_format_i18n( (int) $state['docs'] ) );
		self::row( __( 'Words in the dictionary', 'performant-site-search' ), number_format_i18n( (int) $state['terms'] ) );
		self::row( __( 'Posts waiting', 'performant-site-search' ), $wait );
		echo '</tbody></table>';

		self::sizes();
		self::offer();

		echo '<p hidden data-perfsearch-buttons>';
		printf( '<button type="button" class="button button-primary" data-perfsearch-action="build">%s</button> ', esc_html__( 'Build index', 'performant-site-search' ) );
		printf( '<button type="button" class="button" data-perfsearch-action="update">%s</button> ', esc_html__( 'Update now', 'performant-site-search' ) );
		if ( 'building' === $state['index'] ) {
			printf( '<button type="button" class="button" data-perfsearch-action="cancel">%s</button>', esc_html__( 'Cancel', 'performant-site-search' ) );
		}
		echo '</p><p class="description">' . esc_html__( 'WordPress\'s own search is used until it finishes.', 'performant-site-search' ) . '</p>';
	}

	/**
	 * The offer to count searches, until it is accepted or dismissed (SPEC F5).
	 */
	private static function offer(): void {
		$settings = Settings::get();
		if ( ! empty( $settings['log'] ) || ! empty( $settings['log_offer_dismissed'] ) ) {
			return;
		}
		echo '<div class="perfsearch-offer"><h2>' . esc_html__( 'Count what visitors search for?', 'performant-site-search' ) . '</h2><p>' . esc_html( SettingsTab::LOG_HELP ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="perfsearch_settings">';
		wp_nonce_field( 'perfsearch_settings' );
		printf( '<button type="submit" class="button button-primary" name="offer" value="count">%s</button> ', esc_html__( 'Count searches', 'performant-site-search' ) );
		printf( '<button type="submit" class="button" name="offer" value="dismiss">%s</button>', esc_html__( 'No thanks', 'performant-site-search' ) );
		echo '</form></div>';
	}

	/**
	 * Rows and megabytes of each index table.
	 */
	private static function sizes(): void {
		$sizes = Tables::sizes();
		echo '<h2>' . esc_html__( 'Index size', 'performant-site-search' ) . '</h2>';
		echo '<table class="widefat striped" style="max-width:32em"><thead><tr><th>' . esc_html__( 'Table', 'performant-site-search' ) . '</th><th>' . esc_html__( 'Rows', 'performant-site-search' ) . '</th><th>' . esc_html__( 'Size', 'performant-site-search' ) . '</th></tr></thead><tbody>';
		foreach ( Tables::INDEX as $short ) {
			$rows = '—';
			$size = '—';
			if ( isset( $sizes[ $short ] ) ) {
				$rows = number_format_i18n( $sizes[ $short ]['rows'] );
				/* translators: %s: size in megabytes. */
				$size = sprintf( __( '%s MB', 'performant-site-search' ), number_format_i18n( $sizes[ $short ]['bytes'] / MB_IN_BYTES, 1 ) );
			}
			echo '<tr><td><code>' . esc_html( Tables::name( $short ) ) . '</code></td><td>' . esc_html( $rows ) . '</td><td>' . esc_html( $size ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * One label and value row.
	 *
	 * @param string $label The label.
	 * @param string $value The value, already formatted.
	 */
	private static function row( string $label, string $value ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
	}
}
