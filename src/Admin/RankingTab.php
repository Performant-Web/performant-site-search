<?php
/**
 * The Ranking tab: field weights, post type weights and newer posts first (SPEC §8 F9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Admin;

use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Weights;

/**
 * An ordinary form post to admin-post.php, so it works without JavaScript. Part of the Screen's tabs.
 */
final class RankingTab {

	const ERROR_ID = 'perfsearch-ranking-error';

	/**
	 * Prints the tab.
	 *
	 * @param array<string, mixed> $result What the last post left: saved, or code, field and posted.
	 */
	public static function render( array $result ): void {
		$stored = Weights::get();
		$posted = isset( $result['posted'] ) && is_array( $result['posted'] ) ? $result['posted'] : null;
		$values = $posted ? $posted : $stored;
		$field  = isset( $result['field'] ) ? (string) $result['field'] : '';

		if ( ! empty( $result['saved'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Settings saved.', 'performant-site-search' ) . '</p></div>';
		}
		if ( ! empty( $result['code'] ) ) {
			echo '<p id="' . esc_attr( self::ERROR_ID ) . '" class="notice notice-error inline" role="alert">' . esc_html( self::message( (string) $result['code'] ) ) . '</p>';
		}
		if ( ! $posted && self::is_default() ) {
			echo '<p>' . esc_html__( 'These are the default weights.', 'performant-site-search' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="perfsearch_ranking"><input type="hidden" name="tab" value="ranking">';
		wp_nonce_field( 'perfsearch_ranking' );
		self::fields( (array) ( $values['weights'] ?? array() ) + $stored['weights'], $field );
		self::types( (array) ( $values['type_weights'] ?? array() ), $field );
		self::recency( (string) ( $values['recency'] ?? 'off' ) );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save changes', 'performant-site-search' ) . '</button> ';
		echo '<button type="submit" class="button" name="reset" value="1" formnovalidate>' . esc_html__( 'Reset to defaults', 'performant-site-search' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * Whether nothing is stored for the three ranking keys.
	 */
	private static function is_default(): bool {
		$stored = get_option( Settings::OPTION, array() );
		return ! is_array( $stored ) || ! array_intersect_key( $stored, array_flip( array( 'weights', 'type_weights', 'recency' ) ) );
	}

	/**
	 * The words for an error code.
	 *
	 * @param string $code Error code from Weights::validate().
	 */
	private static function message( string $code ): string {
		switch ( $code ) {
			case 'perfsearch_no_weight':
				return __( 'Give at least one field a weight above 0.', 'performant-site-search' );
			case 'perfsearch_bad_type':
				return __( 'That content type is not searched.', 'performant-site-search' );
			default:
				return __( 'Use a number in the allowed range.', 'performant-site-search' );
		}
	}

	/**
	 * Attributes that tie an input to the error.
	 *
	 * @param string $field   The refused field's name.
	 * @param string $name    This input's name.
	 * @param bool   $is_weight Whether this is one of the five field weights.
	 */
	private static function invalid( string $field, string $name, bool $is_weight ): string {
		if ( '' === $field || ( $field !== $name && ! ( $is_weight && 'weights' === $field ) ) ) {
			return '';
		}
		return ' aria-invalid="true" aria-describedby="' . self::ERROR_ID . '"';
	}

	/**
	 * The "Field weights" fieldset.
	 *
	 * @param array<string, mixed> $weights Values to show.
	 * @param string               $field   The refused field, or an empty string.
	 */
	private static function fields( array $weights, string $field ): void {
		$labels = array(
			'title'    => __( 'Title', 'performant-site-search' ),
			'excerpt'  => __( 'Excerpt', 'performant-site-search' ),
			'terms'    => __( 'Tags and categories', 'performant-site-search' ),
			'content'  => __( 'Content', 'performant-site-search' ),
			'comments' => __( 'Comments', 'performant-site-search' ),
		);
		echo '<fieldset><legend><strong>' . esc_html__( 'Field weights', 'performant-site-search' ) . '</strong></legend>';
		foreach ( $labels as $key => $label ) {
			$name = 'weights[' . $key . ']';
			printf(
				'<p><label for="perfsearch-w-%1$s">%2$s</label> <input type="number" id="perfsearch-w-%1$s" name="%3$s" value="%4$s" min="0" max="20" step="1" class="small-text"%5$s></p>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_attr( $name ),
				esc_attr( (string) ( $weights[ $key ] ?? '' ) ),
				self::invalid( $field, $name, true ) // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attributes.
			);
		}
		echo '</fieldset>';
	}

	/**
	 * The "Post type weights" fieldset: one input per indexed type.
	 *
	 * @param array<string, mixed> $values Values to show, by slug.
	 * @param string               $field  The refused field, or an empty string.
	 */
	private static function types( array $values, string $field ): void {
		echo '<fieldset><legend><strong>' . esc_html__( 'Post type weights', 'performant-site-search' ) . '</strong></legend>';
		$slugs = array_unique( array_merge( Extractor::indexed_types(), array_map( 'strval', array_keys( $values ) ) ) );
		foreach ( $slugs as $slug ) {
			$object = get_post_type_object( $slug );
			$name   = 'type_weights[' . $slug . ']';
			printf(
				'<p><label for="perfsearch-tw-%1$s">%2$s (%1$s)</label> <input type="number" id="perfsearch-tw-%1$s" name="%3$s" value="%4$s" min="0.1" max="10" step="0.1" class="small-text"%5$s></p>',
				esc_attr( $slug ),
				esc_html( $object ? $object->labels->name : $slug ),
				esc_attr( $name ),
				esc_attr( (string) ( $values[ $slug ] ?? 1 ) ),
				self::invalid( $field, $name, false ) // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attributes.
			);
		}
		echo '</fieldset>';
	}

	/**
	 * The "Newer posts first" radio buttons.
	 *
	 * @param string $current off, mild or strong.
	 */
	private static function recency( string $current ): void {
		$choices = array(
			'off'    => __( 'Off', 'performant-site-search' ),
			'mild'   => __( 'Mild', 'performant-site-search' ),
			'strong' => __( 'Strong', 'performant-site-search' ),
		);
		echo '<fieldset><legend><strong>' . esc_html__( 'Newer posts first', 'performant-site-search' ) . '</strong></legend><p>';
		foreach ( $choices as $value => $label ) {
			printf(
				'<label><input type="radio" name="recency" value="%1$s"%2$s> %3$s</label> ',
				esc_attr( $value ),
				checked( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</p></fieldset>';
	}
}
