<?php
/**
 * Activation, migrations, deactivation and uninstall (CORE C12, SPEC §14).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

// Uninstall drops our own tables and deletes our own option rows by prefix; nothing here is cached or worth preparing.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange

use Performant\SiteSearch\Core\Events;
use Performant\SiteSearch\Core\Jobs;
use Performant\SiteSearch\Jobs\BuildJob;
use Performant\SiteSearch\Jobs\Lock;

/**
 * Static methods only. Makes no HTTP request and shows no notice.
 */
final class Lifecycle {

	/** The schema version this code expects; v0.1 is version 1, v0.2 is version 2. */
	const DB_VERSION = 2;

	const VERSION_OPTION = 'perfsearch_db_version';
	const KEEP_OPTION    = 'perfsearch_keep_data';

	/** Sites handled per query when uninstalling a network. */
	const SITES_PER_PAGE = 100;

	/**
	 * Sets up the current site. On a network-wide activation the others are set up when a site is
	 * created or first used (SPEC §11).
	 */
	public static function activate(): void {
		self::setup_site();
	}

	/**
	 * Creates the tables, records the schema version and asks for a build, on the current site.
	 *
	 * @return bool False when the tables could not be created (the failure path has run).
	 */
	public static function setup_site(): bool {
		$result = Tables::ensure();
		if ( is_wp_error( $result ) ) {
			self::fail_activation( $result->get_error_message() );
			return false;
		}
		update_option( self::VERSION_OPTION, (string) self::DB_VERSION, true );
		Jobs::daily( 'cleanup' );
		BuildJob::request();
		return true;
	}

	/**
	 * Sets up the current site when it has never been set up (a site that existed before network
	 * activation). Reads only the autoloaded option once the site is set up.
	 */
	public static function maybe_setup_site(): void {
		if ( false !== get_option( self::VERSION_OPTION, false ) ) {
			return;
		}
		self::setup_site();
	}

	/**
	 * A new site of a network gets its tables and a build (wp_initialize_site, after WordPress's own set-up).
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function site_added( $site ): void {
		self::on_site( $site, array( self::class, 'setup_site' ) );
	}

	/**
	 * A deleted site loses its tables and options; "Keep" doesn't apply to a site that is going away.
	 *
	 * @param \WP_Site $site The site being deleted.
	 */
	public static function site_removed( $site ): void {
		self::on_site(
			$site,
			static function (): void {
				self::uninstall_site( true );
			}
		);
	}

	/**
	 * Runs a callback inside a site; nothing escapes, so WordPress's own site creation or deletion goes on.
	 *
	 * @param \WP_Site $site     The site.
	 * @param callable $callback What to run there.
	 */
	private static function on_site( $site, callable $callback ): void {
		switch_to_blog( (int) $site->blog_id );
		try {
			$callback();
		} catch ( \Throwable $e ) {
			Events::failure( 'lifecycle', $e->getMessage() );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Runs the migrations above the stored version. Reads only the autoloaded option.
	 */
	public static function maybe_upgrade(): void {
		$stored = get_option( self::VERSION_OPTION, null );
		if ( null === $stored || false === $stored || (int) $stored >= self::DB_VERSION ) {
			return;
		}
		foreach ( self::migrations() as $version => $migrate ) {
			if ( $version > (int) $stored ) {
				$result = $migrate();
				if ( is_wp_error( $result ) ) {
					// Leave the version where it was so the next request tries again.
					self::fail_activation( $result->get_error_message() );
					return;
				}
			}
		}
		update_option( self::VERSION_OPTION, (string) self::DB_VERSION, true );
	}

	/**
	 * Registers the privacy-policy text (CORE C13): what the search counts keep.
	 */
	public static function add_privacy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Performant Site Search',
			wp_kses_post(
				'<p>' . __( "When search counts are switched on in Settings → Site Search, this site keeps the words typed into its search box and how many times each was searched, per day, for 90 days. It keeps no IP address, user, cookie, session or time of day, so a count can't be tied to a person. A search that looks like an email address or a phone number is not kept. Search counts are off unless the site's owner switches them on.", 'performant-site-search' ) . '</p>'
			)
		);
	}

	/**
	 * Stops the jobs and frees the lock. Tables and options stay, so WordPress's own search answers again at once.
	 */
	public static function deactivate(): void {
		Jobs::unschedule_all();
		Lock::clear();
	}

	/**
	 * Removes everything of ours, on every site of a network.
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			self::uninstall_site();
			return;
		}
		$offset = 0;
		$more   = true;
		while ( $more ) {
			$ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => self::SITES_PER_PAGE,
					'offset' => $offset,
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				self::uninstall_site();
				restore_current_blog();
			}
			$offset += self::SITES_PER_PAGE;
			$more    = count( $ids ) === self::SITES_PER_PAGE;
		}
	}

	/**
	 * Migrations by the version they produce. Each is idempotent (CORE C12) and returns true or a WP_Error.
	 *
	 * @return array<int, callable>
	 */
	private static function migrations(): array {
		return array(
			// Schema 2: new columns and tables, then a build. Only a build writes the state's tokenizer.
			2 => static function () {
				$result = Tables::upgrade();
				if ( ! is_wp_error( $result ) ) {
					BuildJob::request();
				}
				return $result;
			},
		);
	}

	/**
	 * The index could not be set up: stay stopped, say why, ask for no build.
	 *
	 * @param string $error The database's error.
	 */
	private static function fail_activation( string $error ): void {
		State::write(
			static function () use ( $error ) {
				return array(
					'index'      => 'stopped',
					'stopped_by' => 'table_missing',
					'last_error' => State::error( $error ),
				);
			}
		);
		Events::failure(
			'lifecycle',
			$error,
			array( 'fix' => 'Check that the database user may create tables, then open Settings → Site Search.' )
		);
	}

	/**
	 * Uninstall for the current site. A failed DROP is ignored so the rest still goes.
	 *
	 * @param bool $force Remove everything whatever "Keep" says (the site itself is being deleted).
	 */
	private static function uninstall_site( bool $force = false ): void {
		global $wpdb;
		$keep = ! $force && (bool) get_option( self::KEEP_OPTION );

		Jobs::unschedule_all();

		$previous = $wpdb->suppress_errors( true );
		foreach ( Tables::ALL as $short ) {
			if ( $keep && in_array( $short, Tables::OPTIONAL, true ) ) {
				continue;
			}
			$wpdb->query( 'DROP TABLE IF EXISTS `' . Tables::name( $short ) . '`' );
		}
		$wpdb->suppress_errors( $previous );

		$names = array( State::OPTION, self::VERSION_OPTION, Lock::OPTION, self::KEEP_OPTION, Jobs::OPTION );
		$like  = $wpdb->esc_like( Jobs::LOCK_PREFIX ) . '%';
		$names = array_merge( $names, (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ) );
		if ( ! $keep ) {
			$names[] = 'perfsearch_settings';
		}
		foreach ( $names as $name ) {
			delete_option( $name );
		}
		if ( ! $keep ) {
			Events::uninstall();
		}
	}
}
