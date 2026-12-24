<?php
/**
 * The Searches tab: most searched, found nothing, and Clear counts (SPEC §8 F5).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Admin;

use Performant\SiteSearch\SearchLog;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;
use WP_Error;

// A read of our own table for "is there any row": one statement, nothing worth caching.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * Server-drawn; only the Clear counts button needs assets/admin.js. Part of the Screen's tabs.
 */
final class SearchesTab {

	/**
	 * Prints the tab.
	 */
	public static function render(): void {
		$days    = self::days();
		$enabled = SearchLog::enabled();
		$has     = self::has_rows();

		if ( is_wp_error( $has ) ) {
			self::read_error( $has );
			return;
		}
		if ( ! $enabled && ! $has ) {
			self::off_offer();
			return;
		}
		if ( 'ready' !== State::get()['index'] ) {
			echo '<p>' . esc_html__( 'Searches are only counted while this plugin\'s search is on.', 'performant-site-search' ) . '</p>';
		}
		if ( ! $enabled ) {
			echo '<p>' . esc_html__( 'Search counts are off. Nothing new is being counted.', 'performant-site-search' ) . '</p>';
		}
		if ( ! $has ) {
			echo '<p>' . esc_html__( 'No searches counted yet.', 'performant-site-search' ) . '</p>';
			return;
		}
		self::periods( $days );
		$searched = SearchLog::top( $days, 'searches' );
		$nothing  = SearchLog::top( $days, 'zero' );
		if ( is_wp_error( $searched ) || is_wp_error( $nothing ) ) {
			self::read_error( is_wp_error( $searched ) ? $searched : $nothing );
		} else {
			self::list_table( __( 'Most searched', 'performant-site-search' ), __( 'Searches', 'performant-site-search' ), $searched );
			self::list_table( __( 'Found nothing', 'performant-site-search' ), __( 'Times', 'performant-site-search' ), $nothing );
		}
		printf( '<p hidden data-perfsearch-buttons><button type="button" class="button" data-perfsearch-action="clear-log">%s</button></p>', esc_html__( 'Clear counts', 'performant-site-search' ) );
	}

	/**
	 * The period asked for: 7, 30 or 90; anything else is 30.
	 */
	public static function days(): int {
		// A read-only choice among three fixed values, so no nonce applies.
		$days = isset( $_GET['days'] ) ? (int) $_GET['days'] : 30; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		return in_array( $days, array( 7, 90 ), true ) ? $days : 30;
	}

	/**
	 * Whether the table holds any row, whatever the period.
	 *
	 * @return bool|WP_Error
	 */
	private static function has_rows() {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$found    = $wpdb->get_var( 'SELECT 1 FROM ' . Tables::name( 'log' ) . ' LIMIT 1' );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		if ( '' !== $error ) {
			return new WP_Error( 'perfsearch_db', $error );
		}
		return null !== $found;
	}

	/**
	 * Counts off and nothing to show: the sentence and the switch.
	 */
	private static function off_offer(): void {
		echo '<p>' . esc_html__( 'Search counts are off. Switch them on to see what visitors look for and what they don\'t find.', 'performant-site-search' ) . ' ' . esc_html( SettingsTab::LOG_HELP ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="perfsearch_settings"><input type="hidden" name="tab" value="searches">';
		wp_nonce_field( 'perfsearch_settings' );
		printf( '<button type="submit" class="button button-primary" name="offer" value="count">%s</button>', esc_html__( 'Count searches', 'performant-site-search' ) );
		echo '</form>';
	}

	/**
	 * The notice in place of the lists.
	 *
	 * @param WP_Error $error The read's error.
	 */
	private static function read_error( WP_Error $error ): void {
		/* translators: %s: the database error. */
		$text = sprintf( __( 'The search counts could not be read: %s.', 'performant-site-search' ), State::redact( $error->get_error_message() ) );
		echo '<div class="notice notice-error inline"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * The links for the three periods.
	 *
	 * @param int $current The period drawn.
	 */
	private static function periods( int $current ): void {
		$labels = array(
			7  => __( 'Last 7 days', 'performant-site-search' ),
			30 => __( 'Last 30 days', 'performant-site-search' ),
			90 => __( 'Last 90 days', 'performant-site-search' ),
		);
		$links  = array();
		foreach ( $labels as $days => $label ) {
			$url     = add_query_arg( 'days', $days, Screen::url( 'searches' ) );
			$links[] = '<a href="' . esc_url( $url ) . '"' . ( $days === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '<p>' . implode( ' | ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- each link is escaped above.
	}

	/**
	 * One list.
	 *
	 * @param string                                       $title  The heading.
	 * @param string                                       $column The count column's name.
	 * @param array<int, array{query: string, count: int}> $rows   SearchLog::top().
	 */
	private static function list_table( string $title, string $column, array $rows ): void {
		echo '<h2>' . esc_html( $title ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'None in this period.', 'performant-site-search' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Search', 'performant-site-search' ) . '</th><th>' . esc_html( $column ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( $row['query'] ) . '</td><td>' . esc_html( number_format_i18n( $row['count'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
