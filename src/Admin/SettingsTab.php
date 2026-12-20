<?php
/**
 * The Settings tab: Search in, counts and keeping data (SPEC §8 F5, F6).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Admin;

use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Extractor;

/**
 * An ordinary form post to admin-post.php, so it works without JavaScript. Part of the Screen's tabs.
 */
final class SettingsTab {

	const LOG_HELP = 'Only the words and a count per day are kept: nothing about who searched.';

	/**
	 * Prints the tab.
	 *
	 * @param array<string, mixed> $result What the last post left: saved, built, error, confirm and posted.
	 */
	public static function render( array $result ): void {
		$settings = Settings::get();
		$posted   = isset( $result['posted'] ) && is_array( $result['posted'] ) ? $result['posted'] : null;
		$ticked   = $posted ? $posted['post_types'] : Extractor::indexed_types();
		$log      = $posted ? $posted['log'] : ! empty( $settings['log'] );
		$keep     = $posted ? $posted['keep_data'] : Settings::keep_data();
		$error    = isset( $result['error'] ) ? (string) $result['error'] : '';

		if ( ! empty( $result['saved'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Settings saved.', 'performant-site-search' );
			if ( ! empty( $result['built'] ) ) {
				echo ' ' . esc_html__( 'The index is being rebuilt.', 'performant-site-search' );
			}
			echo '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="perfsearch_settings"><input type="hidden" name="tab" value="settings">';
		wp_nonce_field( 'perfsearch_settings' );
		self::types( $ticked, $error );
		self::checkbox( 'log', __( 'Count what visitors search for', 'performant-site-search' ), $log, self::LOG_HELP );
		self::checkbox( 'keep_data', __( 'Keep settings and search counts when the plugin is deleted', 'performant-site-search' ), $keep, '' );
		self::buttons( ! empty( $result['confirm'] ) );
		echo '</form>';
	}

	/**
	 * The "Search in" fieldset, with the error above it when there is one.
	 *
	 * @param string[] $ticked Ticked slugs.
	 * @param string   $error  The refusal, or an empty string.
	 */
	private static function types( array $ticked, string $error ): void {
		$attrs = $error ? ' aria-invalid="true" aria-describedby="perfsearch-types-error"' : '';
		if ( $error ) {
			echo '<p id="perfsearch-types-error" class="notice notice-error inline" role="alert">' . esc_html( $error ) . '</p>';
		}
		echo '<fieldset' . $attrs . '><legend><strong>' . esc_html__( 'Search in', 'performant-site-search' ) . '</strong></legend>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attributes.
		foreach ( Extractor::eligible_types() as $slug ) {
			$object = get_post_type_object( $slug );
			$name   = $object ? $object->labels->name : $slug;
			$id     = 'perfsearch-type-' . $slug;
			printf(
				'<p><label for="%1$s"><input type="checkbox" id="%1$s" name="post_types[]" value="%2$s"%3$s> %4$s (%2$s)</label></p>',
				esc_attr( $id ),
				esc_attr( $slug ),
				checked( in_array( $slug, $ticked, true ), true, false ),
				esc_html( $name )
			);
		}
		echo '</fieldset>';
	}

	/**
	 * One tick box.
	 *
	 * @param string $name    Field name.
	 * @param string $label   Label text.
	 * @param bool   $checked Whether it is ticked.
	 * @param string $help    A sentence under it, or an empty string.
	 */
	private static function checkbox( string $name, string $label, bool $checked, string $help ): void {
		$id = 'perfsearch-' . $name;
		printf(
			'<p><label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s> %4$s</label>',
			esc_attr( $id ),
			esc_attr( $name ),
			checked( $checked, true, false ),
			esc_html( $label )
		);
		if ( $help ) {
			echo '<br><span class="description">' . esc_html( $help ) . '</span>';
		}
		echo '</p>';
	}

	/**
	 * The save button, or the confirmation line with its two buttons.
	 *
	 * @param bool $confirm Whether the change needs confirming.
	 */
	private static function buttons( bool $confirm ): void {
		if ( ! $confirm ) {
			printf( '<p><button type="submit" class="button button-primary">%s</button></p>', esc_html__( 'Save', 'performant-site-search' ) );
			return;
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Saving will rebuild the index. WordPress\'s own search answers until the build finishes.', 'performant-site-search' ) . '</p></div>';
		echo '<p><button type="submit" class="button button-primary" name="confirm" value="1">' . esc_html__( 'Save and rebuild', 'performant-site-search' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( Screen::url( 'settings' ) ) . '">' . esc_html__( 'Cancel', 'performant-site-search' ) . '</a></p>';
	}
}
