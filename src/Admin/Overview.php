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
	 *
	 * @param array<string, array{rows: int, bytes: int}> $sizes Tables::sizes(), read by the screen.
	 */
	public static function render( array $sizes ): void {
		$state = State::get();
		$queue = Queue::stats();
		$wait  = is_wp_error( $queue ) ? '—' : number_format_i18n( $queue['count'] );

		echo '<table class="widefat striped" style="max-width:32em"><tbody>';
		self::row( __( 'Posts indexed', 'performant-site-search' ), number_format_i18n( (int) $state['docs'] ), 'docs' );
		self::row( __( 'Words in the dictionary', 'performant-site-search' ), number_format_i18n( (int) $state['terms'] ), 'terms' );
		self::row( __( 'Posts waiting', 'performant-site-search' ), $wait, 'queue' );
		echo '</tbody></table>';

		self::sizes( $sizes );
		self::offer();
		self::test_form();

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
	 * "Test a search": drawn here, hidden until assets/admin.js can run it, filled by the script.
	 */
	private static function test_form(): void {
		echo '<h2>' . esc_html__( 'Test a search', 'performant-site-search' ) . '</h2>';
		echo '<form hidden data-perfsearch-test><p>';
		echo '<label for="perfsearch-test-q" class="screen-reader-text">' . esc_html__( 'Test a search', 'performant-site-search' ) . '</label>';
		echo '<input type="text" id="perfsearch-test-q" class="regular-text" /> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Test', 'performant-site-search' ) . '</button></p>';
		echo '<div data-perfsearch-test-result></div></form>';
	}

	/**
	 * Rows and megabytes of each index table.
	 *
	 * @param array<string, array{rows: int, bytes: int}> $sizes Tables::sizes().
	 */
	private static function sizes( array $sizes ): void {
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
	 * @param string $key   The count's name, for assets/admin.js.
	 */
	private static function row( string $label, string $value, string $key = '' ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td data-perfsearch-count="' . esc_attr( $key ) . '">' . esc_html( $value ) . '</td></tr>';
	}
}
