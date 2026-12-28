<?php
/**
 * Test-only site-search lab (SPEC §12). tests/ never ships (.distignore).
 *
 * tests/e2e/utils/lab.ts copies this file into the tests site's wp-content/mu-plugins and removes it
 * afterwards. It makes no request. It registers the lab's two post types and, driven by
 * `wp perfsearch-lab`, forces the failures the F1 to F3 criteria name. Settings live in the option
 * `perfsearch_lab`; `off` deletes it, so nothing is left behind.
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Jobs {
	// Product code calls time() unqualified, so PHP picks this one first in these namespaces.

	/**
	 * The time our code reads, moved forward by the lab's clock offset.
	 */
	function time(): int {
		return \time() + (int) ( $GLOBALS['perfsearch_lab_offset'] ?? 0 );
	}
}

namespace Performant\SiteSearch\Core {

	/**
	 * The time our code reads, moved forward by the lab's clock offset.
	 */
	function time(): int {
		return \time() + (int) ( $GLOBALS['perfsearch_lab_offset'] ?? 0 );
	}
}

namespace Performant\SiteSearch {

	/**
	 * The time our code reads, moved forward by the lab's clock offset.
	 */
	function time(): int {
		return \time() + (int) ( $GLOBALS['perfsearch_lab_offset'] ?? 0 );
	}
}

namespace Performant\SiteSearch\Lab {

	use Performant\SiteSearch\Tables;

	/**
	 * The lab's switches. Static methods only, so PHPUnit can drive them without WP-CLI.
	 */
	final class Lab {

		const OPTION = 'perfsearch_lab';

		/** The statement every failing one is replaced with: the table doesn't exist. */
		const FAILING = 'SELECT * FROM %sperfsearch_lab_missing';

		/** Registers the hooks and reads the clock offset once. */
		public static function boot(): void {
			add_action( 'init', array( self::class, 'register_post_types' ) );
			self::register_shortcodes();
			add_filter( 'query', array( self::class, 'filter_query' ), 0 );
			add_filter( 'perfsearch_ancestor_types', array( self::class, 'ancestor_types' ) );
			add_filter( 'perfsearch_parent_types', array( self::class, 'parent_types' ) );
			self::load_offset();
		}

		/** The lab's two post types (SPEC §12). */
		public static function register_post_types(): void {
			self::register_forum_types();
			register_post_type( 'lab_recipe', array( 'public' => true, 'label' => 'Lab recipes' ) );
			register_post_type(
				'lab_note',
				array(
					'public'              => true,
					'exclude_from_search' => true,
					'label'               => 'Lab notes',
				)
			);
		}

		/** The v0.2 lab's post types, as the F18 filters (not WordPress's flags) are to decide. */
		public static function register_forum_types(): void {
			foreach ( array( 'lab_forum', 'lab_topic', 'lab_reply' ) as $type ) {
				register_post_type(
					$type,
					array(
						'public'       => true,
						'hierarchical' => 'lab_forum' === $type,
						'label'        => $type,
					)
				);
			}
		}

		/**
		 * The F18 `perfsearch_ancestor_types` filter: the lab's topics and replies while `forum_types` is on.
		 *
		 * @param mixed $types The types so far.
		 * @return mixed
		 */
		public static function ancestor_types( $types ) {
			return empty( self::settings()['forum_types'] ) ? $types : array( 'lab_topic', 'lab_reply' );
		}

		/**
		 * The F18 `perfsearch_parent_types` filter: the lab's forums and topics while `forum_types` is on.
		 *
		 * @param mixed $types The types so far.
		 * @return mixed
		 */
		public static function parent_types( $types ) {
			return empty( self::settings()['forum_types'] ) ? $types : array( 'lab_forum', 'lab_topic' );
		}

		/** The v0.2 lab's shortcodes. */
		public static function register_shortcodes(): void {
			add_shortcode( 'perf_lab_note', static fn() => 'Saffron note' );
			add_shortcode( 'perf_lab_members', static fn() => is_user_logged_in() ? 'Garnet' : '' );
			add_shortcode(
				'perf_lab_http',
				static function () {
					wp_remote_get( 'https://example.org/' );
					return 'Http note';
				}
			);
			add_shortcode(
				'perf_lab_boom',
				static function () {
					throw new \RuntimeException( 'perf_lab_boom' );
				}
			);
		}

		/**
		 * The stored switches.
		 *
		 * @return array<string, mixed>
		 */
		public static function settings(): array {
			$value = get_option( self::OPTION, array() );
			return is_array( $value ) ? $value : array();
		}

		/**
		 * Sets one switch.
		 *
		 * @param string $key   fail, fatal_after, heartbeats, clock or forum_types.
		 * @param mixed  $value The new value.
		 */
		public static function set( string $key, $value ): void {
			$settings         = self::settings();
			$settings[ $key ] = $value;
			update_option( self::OPTION, $settings, true );
			self::load_offset();
		}

		/** Clears every switch and deletes the option. */
		public static function off(): void {
			delete_option( self::OPTION );
			self::load_offset();
		}

		/** Reads the clock offset into the global the time() functions use. */
		public static function load_offset(): void {
			$GLOBALS['perfsearch_lab_offset'] = (int) ( self::settings()['clock'] ?? 0 );
		}

		/**
		 * Drops one of our tables at once.
		 *
		 * @param string $short One of Tables::ALL.
		 */
		public static function drop( string $short ): void {
			global $wpdb;
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Tables::name( $short ) ); // phpcs:ignore WordPress.DB
		}

		/**
		 * The `query` filter: fails matching statements of ours; counts heartbeats and ends the request.
		 *
		 * @param string $sql The statement.
		 * @return string
		 */
		public static function filter_query( $sql ) {
			global $wpdb;
			static $busy = false;
			if ( $busy || ! is_string( $sql ) ) {
				return $sql; // Reading the option runs a query of its own: don't filter that one.
			}
			$busy     = true;
			$settings = self::settings();
			$busy     = false;
			if ( ! $settings ) {
				return $sql;
			}
			if ( isset( $settings['fatal_after'] ) && self::is_heartbeat( $sql ) ) {
				$busy = true;
				self::count_heartbeat( $settings );
				$busy = false;
			}
			$pattern = (string) ( $settings['fail'] ?? '' );
			if ( '' !== $pattern && str_contains( $sql, $wpdb->prefix . 'perfsearch_' )
				&& 1 === preg_match( '~' . str_replace( '~', '\~', $pattern ) . '~i', $sql ) ) {
				return sprintf( self::FAILING, $wpdb->prefix );
			}
			return $sql;
		}

		/**
		 * Whether a statement is an UPDATE of the job lock's option.
		 *
		 * @param string $sql The statement.
		 */
		private static function is_heartbeat( string $sql ): bool {
			return 1 === preg_match( "/^\s*UPDATE\s+\S+\s+SET\s+option_value\s*=.*option_name\s*=\s*'perfsearch_lock'/is", $sql );
		}

		/**
		 * Counts one heartbeat. The one that would start batch n + 1 ends the request with no clean-up.
		 *
		 * @param array<string, mixed> $settings The stored switches.
		 */
		private static function count_heartbeat( array $settings ): void {
			$count = (int) ( $settings['heartbeats'] ?? 0 ) + 1;
			if ( $count > (int) $settings['fatal_after'] ) {
				exit( 255 ); // No finally runs and the lock stays held, as after a fatal error.
			}
			$settings['heartbeats'] = $count;
			update_option( self::OPTION, $settings, true );
		}
	}

	// PHPUnit loads this file to call Lab directly and adds the filter only inside LabTest.
	if ( ! class_exists( '\WP_UnitTestCase' ) ) {
		Lab::boot();
	}
}

namespace Performant\SiteSearch\Lab {

	use Performant\SiteSearch\Tables; // A `use` holds only for its own namespace block.

	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		\WP_CLI::add_command( 'perfsearch-lab', Command::class );
	}

	/**
	 * Drives the site-search lab.
	 */
	final class Command {

		/**
		 * Makes every statement of ours that matches the pattern fail.
		 *
		 * @param array<int, string> $args Pattern (PCRE, case-insensitive).
		 */
		public function fail( array $args ): void {
			if ( false === @preg_match( '~' . str_replace( '~', '\~', $args[0] ) . '~i', '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				\WP_CLI::error( 'Not a valid pattern.' );
			}
			Lab::set( 'fail', $args[0] );
			\WP_CLI::success( 'Failing statements that match ' . $args[0] );
		}

		/**
		 * Drops one of our tables.
		 *
		 * @param array<int, string> $args Short table name.
		 */
		public function drop( array $args ): void {
			if ( ! in_array( $args[0], Tables::ALL, true ) ) {
				\WP_CLI::error( 'Unknown table. One of: ' . implode( ', ', Tables::ALL ) );
			}
			Lab::drop( $args[0] );
			\WP_CLI::success( 'Dropped ' . $args[0] );
		}

		/**
		 * Ends a job's request with a fatal error after n batches.
		 *
		 * @subcommand fatal-after
		 * @param array<int, string> $args Number of batches.
		 */
		public function fatal_after( array $args ): void {
			Lab::set( 'fatal_after', $this->number( $args[0] ) );
			Lab::set( 'heartbeats', 0 );
			\WP_CLI::success( 'Fatal after ' . $args[0] . ' batches.' );
		}

		/**
		 * Moves the time our code reads forward.
		 *
		 * @param array<int, string> $args Seconds.
		 */
		public function clock( array $args ): void {
			Lab::set( 'clock', $this->number( $args[0] ) );
			\WP_CLI::success( 'Clock moved ' . $args[0] . ' seconds.' );
		}

		/**
		 * Sets a post's date (post_date and post_date_gmt).
		 *
		 * @param array<int, string> $args Post ID, then a date as Y-m-d.
		 */
		public function date( array $args ): void {
			$day  = $args[1] ?? '';
			$time = ctype_digit( $args[0] ?? '' ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ? strtotime( $day . ' 12:00:00 UTC' ) : false;
			if ( false === $time ) {
				\WP_CLI::error( 'Expected a post ID and a date as Y-m-d.' );
			}
			$gmt    = gmdate( 'Y-m-d', $time ) . ' 12:00:00';
			$result = wp_update_post(
				array(
					'ID'            => (int) $args[0],
					'post_date'     => get_date_from_gmt( $gmt ),
					'post_date_gmt' => $gmt,
				),
				true
			);
			if ( is_wp_error( $result ) || 0 === $result ) {
				\WP_CLI::error( 'Could not date that post.' );
			}
			\WP_CLI::success( 'Dated post ' . $args[0] . ' ' . $args[1] . '.' );
		}

		/**
		 * Makes the F18 filters name the lab's forum types (on) or leaves them alone (off).
		 *
		 * @subcommand forum-types
		 * @param array<int, string> $args on or off.
		 */
		public function forum_types( array $args ): void {
			if ( ! in_array( $args[0] ?? '', array( 'on', 'off' ), true ) ) {
				\WP_CLI::error( 'Expected on or off.' );
			}
			Lab::set( 'forum_types', 'on' === $args[0] );
			\WP_CLI::success( 'Forum types ' . $args[0] . '.' );
		}

		/** Clears every switch. */
		public function off(): void {
			Lab::off();
			\WP_CLI::success( 'Lab switches cleared.' );
		}

		/**
		 * A whole number of zero or more, or exit 1.
		 *
		 * @param string $value What was typed.
		 */
		private function number( string $value ): int {
			if ( ! ctype_digit( $value ) ) {
				\WP_CLI::error( 'Expected a whole number of zero or more.' );
			}
			return (int) $value;
		}
	}
}
