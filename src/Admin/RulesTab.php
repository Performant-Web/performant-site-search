<?php
/**
 * The Rules tab: synonym groups and search redirects (SPEC §8 F14, F15).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Admin;

use Performant\SiteSearch\Rules;

/**
 * An ordinary form post to admin-post.php, so it works without JavaScript. Part of the Screen's tabs.
 */
final class RulesTab {

	/**
	 * Prints the tab.
	 *
	 * @param array<string, mixed> $result What the last post left: saved, or message, field, line and posted.
	 */
	public static function render( array $result ): void {
		$posted = isset( $result['posted'] ) && is_array( $result['posted'] ) ? $result['posted'] : null;
		$field  = isset( $result['field'] ) ? (string) $result['field'] : '';
		$line   = (int) ( $result['line'] ?? 0 );

		if ( ! empty( $result['saved'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Settings saved.', 'performant-site-search' ) . '</p></div>';
		}
		if ( ! empty( $result['message'] ) ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( (string) $result['message'] ) . '</p></div>';
		}

		$lists     = Rules::listed();
		$groups    = $lists['groups'];
		$redirects = array();
		foreach ( $lists['redirects'] as $words => $address ) {
			$redirects[] = $words . ' → ' . $address;
		}
		$values = array(
			'synonyms'  => $posted ? (string) ( $posted['synonyms'] ?? '' ) : implode( "\n", $groups ),
			'redirects' => $posted ? (string) ( $posted['redirects'] ?? '' ) : implode( "\n", $redirects ),
		);

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="perfsearch_rules"><input type="hidden" name="tab" value="rules">';
		wp_nonce_field( 'perfsearch_rules' );
		self::area(
			'synonyms',
			__( 'Synonyms', 'performant-site-search' ),
			__( 'One group a line, words separated by commas: car, automobile, vehicle.', 'performant-site-search' ),
			__( 'No synonyms yet.', 'performant-site-search' ),
			$values['synonyms'],
			! $groups,
			'synonyms' === $field ? $line : null,
			(string) ( $result['message'] ?? '' )
		);
		self::area(
			'redirects',
			__( 'Redirects', 'performant-site-search' ),
			__( 'One a line: search words → address. Use Test a search to see the results of a word that has a redirect.', 'performant-site-search' ),
			__( 'No redirects yet.', 'performant-site-search' ),
			$values['redirects'],
			! $redirects,
			'redirects' === $field ? $line : null,
			(string) ( $result['message'] ?? '' )
		);
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save changes', 'performant-site-search' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * One labelled textarea with its help, its empty line and, when it was refused, the line that says why.
	 *
	 * @param string   $key       synonyms or redirects.
	 * @param string   $label     The label.
	 * @param string   $help      The help text.
	 * @param string   $none_text The line shown when no rule of the kind is stored.
	 * @param string   $value     The text to show.
	 * @param bool     $none      Whether no rule of the kind is stored.
	 * @param int|null $line      The refused line (0 for the field as a whole), or null when this field is fine.
	 * @param string   $message   The error's message, for the line.
	 */
	private static function area( string $key, string $label, string $help, string $none_text, string $value, bool $none, ?int $line, string $message = '' ): void {
		$error_id = 'perfsearch-' . $key . '-error';
		$bad      = null !== $line ? ' aria-invalid="true" aria-describedby="' . $error_id . '"' : '';
		printf(
			'<p><label for="perfsearch-%1$s"><strong>%2$s</strong></label><br><textarea id="perfsearch-%1$s" name="%1$s" rows="6" cols="40" class="large-text code"%4$s>%3$s</textarea><br><span class="description">%5$s</span></p>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_textarea( $value ),
			$bad, // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attributes.
			esc_html( $help )
		);
		if ( null !== $line ) {
			$text = $line > 0
				/* translators: %d: line number. */
				? sprintf( __( 'Line %1$d: %2$s', 'performant-site-search' ), $line, $message )
				: $message;
			echo '<p id="' . esc_attr( $error_id ) . '" class="description">' . esc_html( $text ) . '</p>';
		}
		if ( $none ) {
			echo '<p class="description">' . esc_html( $none_text ) . '</p>';
		}
	}
}
