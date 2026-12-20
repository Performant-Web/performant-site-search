<?php
/**
 * CORE C3: the admin screen's shell: the menu entry, the status box and the tab bar.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Core;

/**
 * Static methods only. Everything printed is escaped here; callers pass plain text.
 */
final class Admin {

	/** Status colours to WordPress notice classes. */
	const NOTICE_CLASS = array(
		'red'   => 'notice-error',
		'amber' => 'notice-warning',
		'green' => 'notice-success',
	);

	/**
	 * Adds the one Settings submenu entry, for users with the plugin's capability.
	 *
	 * @param non-falsy-string $slug   Page slug.
	 * @param string           $title  Menu and page title.
	 * @param callable         $render Prints the page.
	 * @return string|false The page's hook suffix, or false when the user may not see it.
	 */
	public static function page( string $slug, string $title, callable $render ) {
		return add_options_page( $title, $title, Rest::capability(), $slug, $render );
	}

	/**
	 * Prints a status line as a notice box inside our page, never dismissible.
	 *
	 * @param array{colour: string, code: string, text: string, actions: string[]} $line   A Status::header() line.
	 * @param array<string, string>                                                $labels Button label by action.
	 */
	public static function header( array $line, array $labels = array() ): void {
		$class = self::NOTICE_CLASS[ $line['colour'] ] ?? 'notice-warning';
		printf(
			'<div class="notice %1$s inline" data-perfsearch-notice="%2$s"><p>%3$s</p>',
			esc_attr( $class ),
			esc_attr( $line['code'] ),
			esc_html( $line['text'] )
		);
		if ( $line['actions'] ) {
			echo '<p hidden data-perfsearch-actions>';
			foreach ( $line['actions'] as $action ) {
				printf(
					'<button type="button" class="button" data-perfsearch-action="%1$s">%2$s</button> ',
					esc_attr( $action ),
					esc_html( $labels[ $action ] ?? ucfirst( $action ) )
				);
			}
			echo '</p>';
		}
		echo '</div>';
	}

	/**
	 * Prints the tab bar.
	 *
	 * @param array<string, string> $tabs    Label by tab key.
	 * @param string                $current The key of the tab shown.
	 */
	public static function tabs( array $tabs, string $current ): void {
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			$url = add_query_arg(
				array(
					'page' => 'performant-site-search',
					'tab'  => $key,
				),
				admin_url( 'options-general.php' )
			);
			printf(
				'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
				esc_url( $url ),
				$key === $current ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}
}
