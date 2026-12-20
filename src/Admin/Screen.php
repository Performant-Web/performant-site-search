<?php
/**
 * Settings → Site Search: the header, the tabs and the Overview tab (SPEC §8 F6, §9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Admin;

use Performant\SiteSearch\Core\Admin;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Status;
use Performant\SiteSearch\Tables;

/**
 * Rendered by the server. The buttons are hidden until assets/admin.js shows them, so none appears that cannot work.
 */
final class Screen {

	const SLUG = 'performant-site-search';

	/**
	 * The database error from this visit's table creation, redacted.
	 *
	 * @var string|null
	 */
	private static ?string $create_error = null;

	/**
	 * Whether this visit created the log table, so log_missing is cleared after the header is drawn.
	 *
	 * @var bool
	 */
	private static bool $log_created = false;

	/**
	 * Hooks the menu entry.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Adds the page, and the table check that runs before it is drawn.
	 */
	public static function menu(): void {
		$hook = Admin::page( self::SLUG, __( 'Site Search', 'performant-site-search' ), array( self::class, 'render' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'visit' ) );
		}
	}

	/**
	 * Loads assets/admin.js on our page only.
	 *
	 * @param string $hook The admin page's hook suffix.
	 */
	public static function enqueue( $hook ): void {
		if ( 'settings_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_script( 'perfsearch-admin', plugins_url( 'assets/admin.js', PERFSEARCH_FILE ), array( 'wp-api-fetch' ), PERFSEARCH_VERSION, true );
	}

	/**
	 * On each visit, before drawing: creates a missing table and records what that means for the state.
	 */
	public static function visit(): void {
		self::$create_error = null;
		self::$log_created  = false;

		$missing = Tables::missing();
		if ( is_wp_error( $missing ) ) {
			self::$create_error = State::redact( $missing->get_error_message() );
			return;
		}
		if ( ! $missing ) {
			return;
		}
		$created = Tables::ensure();
		if ( is_wp_error( $created ) ) {
			self::$create_error = State::redact( $created->get_error_message() );
			return;
		}
		self::$log_created = in_array( 'log', $created, true );
		if ( array_diff( $created, array( 'log' ) ) ) {
			State::write(
				static function ( array $state ) {
					if ( 'ready' !== $state['index'] ) {
						return null;
					}
					return array(
						'index'      => 'stopped',
						'stopped_by' => 'table_missing',
					);
				}
			);
		}
	}

	/**
	 * The tab asked for; anything unknown is the Overview.
	 */
	public static function current_tab(): string {
		// A read-only choice among three fixed values, so no nonce applies.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return in_array( $tab, array( 'searches', 'settings' ), true ) ? $tab : 'overview';
	}

	/**
	 * Prints the page.
	 */
	public static function render(): void {
		$tab = self::current_tab();
		echo '<div class="wrap"><h1>' . esc_html__( 'Site Search', 'performant-site-search' ) . '</h1>';
		Admin::header(
			Status::header( self::$create_error ),
			array(
				'build'  => __( 'Build index', 'performant-site-search' ),
				'update' => __( 'Update now', 'performant-site-search' ),
				'cancel' => __( 'Cancel', 'performant-site-search' ),
			)
		);
		if ( self::$log_created ) {
			self::$log_created = false;
			State::write(
				static function ( array $state ) {
					return empty( $state['log_missing'] ) ? null : array( 'log_missing' => false );
				}
			);
		}
		echo '<div role="status" aria-live="polite" class="screen-reader-text" data-perfsearch-live></div>';
		Admin::tabs(
			array(
				'overview' => __( 'Overview', 'performant-site-search' ),
				'searches' => __( 'Searches', 'performant-site-search' ),
				'settings' => __( 'Settings', 'performant-site-search' ),
			),
			$tab
		);
		if ( 'overview' === $tab ) {
			Overview::render();
		} else {
			echo '<p>' . esc_html__( 'This tab is not ready yet.', 'performant-site-search' ) . '</p>';
		}
		echo '</div>';
	}
}
