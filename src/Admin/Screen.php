<?php
/**
 * Settings → Site Search: the header, the tabs and the Overview tab (SPEC §8 F6, §9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Admin;

use Performant\SiteSearch\Core\Rest as CoreRest;
use Performant\SiteSearch\Core\Admin;
use Performant\SiteSearch\Core\Diagnostics;
use Performant\SiteSearch\Core\Settings;
use Performant\SiteSearch\Extractor;
use Performant\SiteSearch\Lifecycle;
use Performant\SiteSearch\Queue;
use Performant\SiteSearch\Rest;
use Performant\SiteSearch\Rules;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Status;
use Performant\SiteSearch\Tables;
use Performant\SiteSearch\Weights;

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
	 * Whether this visit created the rules table, so rules_missing is cleared after the header is drawn.
	 *
	 * @var bool
	 */
	private static bool $rules_created = false;

	/**
	 * Hooks the menu entry.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_perfsearch_settings', array( self::class, 'save' ) );
		add_action( 'admin_post_perfsearch_ranking', array( self::class, 'save_ranking' ) );
		add_action( 'admin_post_perfsearch_rules', array( self::class, 'save_rules' ) );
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

		Lifecycle::maybe_setup_site();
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
		self::$log_created   = in_array( 'log', $created, true );
		self::$rules_created = in_array( 'rules', $created, true );
		if ( array_diff( $created, Tables::OPTIONAL ) ) {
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
		return in_array( $tab, array( 'searches', 'settings', 'ranking', 'rules' ), true ) ? $tab : 'overview';
	}

	/**
	 * Prints the page.
	 */
	public static function render(): void {
		$tab   = self::current_tab();
		$sizes = Tables::sizes();
		echo '<div class="wrap"><h1>' . esc_html__( 'Site Search', 'performant-site-search' ) . '</h1>';
		$header = Status::header( self::$create_error );
		Admin::header(
			$header,
			array(
				'build'  => __( 'Build index', 'performant-site-search' ),
				'update' => __( 'Update now', 'performant-site-search' ),
				'cancel' => __( 'Cancel', 'performant-site-search' ),
			)
		);
		if ( self::$rules_created ) {
			self::$rules_created = false;
			State::write(
				static function ( array $state ) {
					return empty( $state['rules_missing'] ) ? null : array( 'rules_missing' => false );
				}
			);
		}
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
				'ranking'  => __( 'Ranking', 'performant-site-search' ),
				'rules'    => __( 'Rules', 'performant-site-search' ),
			),
			$tab
		);
		if ( 'overview' === $tab ) {
			self::overview( $sizes );
		} elseif ( 'settings' === $tab ) {
			SettingsTab::render( self::take_result() );
		} elseif ( 'ranking' === $tab ) {
			RankingTab::render( self::take_result() );
		} elseif ( 'rules' === $tab ) {
			RulesTab::render( self::take_result() );
		} else {
			SearchesTab::render();
		}
		self::diagnostics( $header, $sizes );
		echo '</div>';
	}

	/**
	 * The foot of every tab: the diagnostics text to select, and a copy button that assets/admin.js shows.
	 *
	 * @param array{colour: string, code: string, text: string, actions: string[]} $header The status line drawn above.
	 * @param array<string, array{rows: int, bytes: int}>                          $sizes  Tables::sizes().
	 */
	private static function diagnostics( array $header, array $sizes ): void {
		echo '<h2>' . esc_html__( 'Diagnostics', 'performant-site-search' ) . '</h2>';
		echo '<p><label for="perfsearch-diagnostics" class="screen-reader-text">' . esc_html__( 'Diagnostics', 'performant-site-search' ) . '</label>';
		echo '<textarea id="perfsearch-diagnostics" class="large-text code" rows="10" readonly>' . esc_textarea( Diagnostics::text( Status::diagnostics( $sizes ), $header ) ) . '</textarea></p>';
		printf( '<p hidden data-perfsearch-buttons><button type="button" class="button" data-perfsearch-action="copy-diagnostics">%s</button></p>', esc_html__( 'Copy diagnostics', 'performant-site-search' ) );
	}

	/**
	 * The page's address for a tab.
	 *
	 * @param string $tab overview, searches or settings.
	 */
	public static function url( string $tab ): string {
		$args = array( 'page' => self::SLUG );
		if ( 'overview' !== $tab ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( $args, admin_url( 'options-general.php' ) );
	}

	/**
	 * The form post: checks the capability and the nonce, saves, and goes back to the tab (SPEC §8 F6).
	 */
	public static function save(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- process() checks the nonce first thing.
		$post = wp_unslash( $_POST );
		$tab  = isset( $post['tab'] ) && in_array( $post['tab'], array( 'settings', 'searches' ), true ) ? $post['tab'] : 'overview';
		self::process( $post );
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}

	/**
	 * The Ranking tab's form post: saves or resets the weights, and goes back to the tab (SPEC §8 F9).
	 */
	public static function save_ranking(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- process_ranking() checks the nonce first thing.
		self::process_ranking( wp_unslash( $_POST ) );
		wp_safe_redirect( self::url( 'ranking' ) );
		exit;
	}

	/**
	 * The Rules tab's form post: saves both fields and goes back to the tab (SPEC §8 F14, F15).
	 */
	public static function save_rules(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- process_rules() checks the nonce first thing.
		self::process_rules( wp_unslash( $_POST ) );
		wp_safe_redirect( self::url( 'rules' ) );
		exit;
	}

	/**
	 * Checks the capability and nonce, saves the synonyms and redirects, and keeps the result for the next draw.
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 */
	public static function process_rules( array $post ): void {
		if ( ! current_user_can( CoreRest::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-site-search' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'perfsearch_rules' );
		$posted = array(
			'synonyms'  => (string) ( $post['synonyms'] ?? '' ),
			'redirects' => (string) ( $post['redirects'] ?? '' ),
		);
		$saved  = Rules::save(
			array(
				'synonyms'  => preg_split( '/\R/', $posted['synonyms'] ),
				'redirects' => preg_split( '/\R/', $posted['redirects'] ),
			)
		);
		if ( is_wp_error( $saved ) ) {
			$data   = (array) $saved->get_error_data();
			$result = array(
				'message' => $saved->get_error_message(),
				'field'   => $data['field'] ?? '',
				'line'    => $data['line'] ?? 0,
				'posted'  => $posted,
			);
		} else {
			$result = array( 'saved' => true );
		}
		set_transient( 'perfsearch_form_' . get_current_user_id(), $result, 300 );
	}

	/**
	 * Checks the capability and nonce, saves or resets, and keeps the result for the next draw of the tab.
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 */
	public static function process_ranking( array $post ): void {
		if ( ! current_user_can( CoreRest::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-site-search' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'perfsearch_ranking' );
		$result = array( 'saved' => true );
		if ( isset( $post['reset'] ) ) {
			Rest::reset_ranking();
		} else {
			$input = array(
				'weights'      => (array) ( $post['weights'] ?? array() ),
				'type_weights' => (array) ( $post['type_weights'] ?? array() ),
				'recency'      => $post['recency'] ?? 'off',
				'comments'     => ! empty( $post['comments'] ),
				'phrases'      => ! empty( $post['phrases'] ),
				'render'       => (string) ( $post['render'] ?? '' ),
				'skip_meta'    => (string) ( $post['skip_meta'] ?? '' ),
			);
			$names = Weights::validate_names( $input );
			if ( empty( $post['confirm'] ) && ! is_wp_error( $names ) && Weights::names_changed( $names ) && ! is_wp_error( Weights::validate( $input ) ) ) {
				$result = array(
					'confirm' => true,
					'posted'  => $input,
				);
			} else {
				$saved = Rest::save_ranking( $input );
				if ( is_wp_error( $saved ) ) {
					$data   = (array) $saved->get_error_data();
					$result = array(
						'code'   => $saved->get_error_code(),
						'field'  => $data['field'] ?? '',
						'line'   => $data['line'] ?? 0,
						'posted' => $input,
					);
				} elseif ( $saved['build_started'] ) {
					$result['built'] = true;
				}
			}
		}
		set_transient( 'perfsearch_form_' . get_current_user_id(), $result, 300 );
	}

	/**
	 * Does what a post asks and keeps the result for the next draw of the tab.
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 */
	public static function process( array $post ): void {
		if ( ! current_user_can( CoreRest::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-site-search' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'perfsearch_settings' );
		$result = array();
		if ( isset( $post['offer'] ) ) {
			$key    = 'count' === $post['offer'] ? 'log' : 'log_offer_dismissed';
			$saved  = Rest::save_settings( array( $key => true ) );
			$result = is_wp_error( $saved ) ? array( 'error' => $saved->get_error_message() ) : array();
		} else {
			$result = self::process_form( $post );
		}
		set_transient( 'perfsearch_form_' . get_current_user_id(), $result, 300 );
	}

	/**
	 * The Settings tab's own form.
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 * @return array<string, mixed> The outcome the tab draws.
	 */
	private static function process_form( array $post ): array {
		$ticked  = isset( $post['post_types'] ) ? array_map( 'strval', (array) $post['post_types'] ) : array();
		$posted  = array(
			'post_types' => $ticked,
			'log'        => ! empty( $post['log'] ),
			'keep_data'  => ! empty( $post['keep_data'] ),
		);
		$checked = Extractor::check_types( $ticked );
		if ( is_wp_error( $checked ) ) {
			return array(
				'error'  => $checked->get_error_message(),
				'posted' => $posted,
			);
		}
		sort( $ticked, SORT_STRING );
		if ( empty( $post['confirm'] ) && Extractor::indexed_types() !== $ticked ) {
			return array(
				'confirm' => true,
				'posted'  => $posted,
			);
		}
		$saved = Rest::save_settings( $posted );
		if ( is_wp_error( $saved ) ) {
			return array(
				'error'  => $saved->get_error_message(),
				'posted' => $posted,
			);
		}
		return array( 'saved' => true ) + ( $saved['build_started'] ? array( 'built' => true ) : array() );
	}

	/**
	 * What the last post left for this user, once.
	 *
	 * @return array<string, mixed>
	 */
	private static function take_result(): array {
		$key    = 'perfsearch_form_' . get_current_user_id();
		$result = get_transient( $key );
		delete_transient( $key );
		return is_array( $result ) ? $result : array();
	}

	/**
	 * Prints the Overview tab: counts, index sizes and the build buttons. The button group is `hidden` until assets/admin.js removes it.
	 *
	 * @param array<string, array{rows: int, bytes: int}> $sizes Tables::sizes(), read by the screen.
	 */
	private static function overview( array $sizes ): void {
		$state = State::get();
		$queue = Queue::stats();
		$wait  = is_wp_error( $queue ) ? '—' : number_format_i18n( $queue['count'] );

		echo '<table class="widefat striped"><tbody>';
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
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Table', 'performant-site-search' ) . '</th><th>' . esc_html__( 'Rows', 'performant-site-search' ) . '</th><th>' . esc_html__( 'Size', 'performant-site-search' ) . '</th></tr></thead><tbody>';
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
