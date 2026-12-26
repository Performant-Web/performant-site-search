<?php
/**
 * WP-CLI commands (SPEC §8 F7).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

// Our own tables, read with fixed statements; names come from Tables::name().
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

use Performant\SiteSearch\Core\Jobs;
use Performant\SiteSearch\Jobs\BuildJob;
use Performant\SiteSearch\Jobs\IndexJob;
use Performant\SiteSearch\Jobs\Lock;
use WP_Error;

/**
 * Search index status and builds from the shell.
 *
 * Each command is a thin wrapper over a public method that takes an output callable and returns the exit code
 * (0 finished, 1 stopped on an error, 2 a value we refuse), so PHPUnit can run the logic without WP-CLI.
 */
final class Cli {

	/** Seconds to wait for the job lock before handing the build to the background. */
	const LOCK_WAIT = 60;

	/** Formats `search` prints. */
	const SEARCH_FORMATS = array( 'table', 'json', 'csv', 'ids' );

	/** Columns of a search row, in order (SPEC F7). */
	const SEARCH_FIELDS = array( 'rank', 'id', 'type', 'score', 'matched', 'whole', 'title' );

	/**
	 * Shows the index state, counters and size.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table (default) or json.
	 *
	 * @param array<int, string>   $args  Positional arguments.
	 * @param array<string, mixed> $assoc Named arguments.
	 */
	public function status( $args = array(), $assoc = array() ): void {
		unset( $args );
		$lines   = array();
		$collect = static function ( string $line ) use ( &$lines ): void {
			$lines[] = $line;
		};
		$code    = $this->run_status( (string) ( $assoc['format'] ?? 'table' ), $collect );
		$this->report( $code, $lines, 0 === $code ? 'lines' : 'message' );
	}

	/**
	 * Builds the index now, in this process.
	 *
	 * @param array<int, string>   $args  Positional arguments.
	 * @param array<string, mixed> $assoc Named arguments.
	 */
	public function build( $args = array(), $assoc = array() ): void {
		unset( $args, $assoc );
		$lines    = array();
		$bar      = null;
		$last     = 0;
		$progress = static function ( int $done, int $total ) use ( &$bar, &$last ): void {
			$bar ??= \WP_CLI\Utils\make_progress_bar( 'Indexing posts', max( 1, $total ) );
			for ( ; $last < $done; $last++ ) {
				$bar->tick();
			}
		};
		$code     = $this->run_build(
			static function ( string $line ) use ( &$lines ): void {
				$lines[] = $line;
			},
			$progress
		);
		if ( null !== $bar ) {
			$bar->finish();
		}
		$this->report( $code, $lines, 'message' );
	}

	/**
	 * Works the queue of changed posts to the end, in this process.
	 *
	 * @param array<int, string>   $args  Positional arguments.
	 * @param array<string, mixed> $assoc Named arguments.
	 */
	public function update( $args = array(), $assoc = array() ): void {
		unset( $args, $assoc );
		$lines = array();
		$code  = $this->run_update(
			static function ( string $line ) use ( &$lines ): void {
				$lines[] = $line;
			}
		);
		$this->report( $code, $lines, 'message' );
	}

	/**
	 * Finds the posts the site's search finds, for the text given.
	 *
	 * ## OPTIONS
	 *
	 * <text>
	 * : What to search for.
	 *
	 * [--limit=<limit>]
	 * : Most results to show, 1 to 500. Default 20.
	 *
	 * [--format=<format>]
	 * : table (default), json, csv or ids.
	 *
	 * @param array<int, string>   $args  Positional arguments: the text.
	 * @param array<string, mixed> $assoc Named arguments.
	 */
	public function search( $args = array(), $assoc = array() ): void {
		$lines = array();
		$code  = $this->run_search(
			implode( ' ', array_map( 'strval', $args ) ),
			(string) ( $assoc['limit'] ?? '20' ),
			(string) ( $assoc['format'] ?? 'table' ),
			static function ( string $line ) use ( &$lines ): void {
				$lines[] = $line;
			},
			array( self::class, 'show_rows' )
		);
		$this->report( $code, $lines, 0 === $code ? 'lines' : 'message' );
	}

	/**
	 * Prints search rows in the format asked for.
	 *
	 * @param array<int, array<string, mixed>> $rows   Rows as run_search() made them.
	 * @param string                           $format One of SEARCH_FORMATS.
	 */
	public static function show_rows( array $rows, string $format ): void {
		if ( 'ids' === $format ) {
			if ( $rows ) {
				\WP_CLI::line( implode( ' ', array_column( $rows, 'id' ) ) );
			}
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, self::SEARCH_FIELDS );
	}

	/**
	 * The search logic (SPEC F7 "search"): exit 2 for a value we refuse, 1 for a search that stopped.
	 *
	 * @param string   $text   What to search for.
	 * @param string   $limit  Most results, 1 to 500.
	 * @param string   $format One of SEARCH_FORMATS.
	 * @param callable $out    Receives a message line.
	 * @param callable $show   Receives the rows and the format, when the search ran.
	 * @return int Exit code.
	 */
	public function run_search( string $text, string $limit, string $format, callable $out, callable $show ): int {
		Lifecycle::maybe_setup_site();
		$count = filter_var(
			$limit,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => 500,
				),
			)
		);
		if ( false === $count ) {
			$out( '--limit must be a number from 1 to 500.' );
			return 2;
		}
		if ( ! in_array( $format, self::SEARCH_FORMATS, true ) ) {
			$out( "Unknown format: $format. Use table, json, csv or ids." );
			return 2;
		}
		if ( ! QueryParser::parse( $text )['words'] ) {
			$out( 'Type at least one word of two letters or more.' );
			return 2;
		}
		$state = State::get();
		if ( 'ready' !== $state['index'] ) {
			$out( "The index isn't ready" );
			return 1;
		}
		$result = Searcher::search( $text, Searcher::covered_types( $state ), $state );
		if ( is_wp_error( $result ) ) {
			$out( 'The search failed: ' . State::redact( $result->get_error_message() ) . '.' );
			return 1;
		}
		$show( $this->search_rows( array_slice( $result['rows'], 0, $count ) ), $format );
		return 0;
	}

	/**
	 * Rows as the output shows them: rank from 1, score with 3 decimals, and a title with no tags or control characters.
	 *
	 * @param array<int, array<string, mixed>> $rows Searcher rows.
	 * @return array<int, array<string, mixed>>
	 */
	private function search_rows( array $rows ): array {
		$out = array();
		foreach ( array_values( $rows ) as $position => $row ) {
			$id    = (int) $row['id'];
			$out[] = array(
				'rank'    => $position + 1,
				'id'      => $id,
				'type'    => (string) get_post_type( $id ),
				'score'   => number_format( (float) $row['score'], 3, '.', '' ),
				'matched' => (int) $row['matched'],
				'whole'   => (int) $row['whole'],
				'title'   => (string) preg_replace( '/\p{Cc}/u', '', wp_strip_all_tags( (string) get_post_field( 'post_title', $id ) ) ),
			);
		}
		return $out;
	}

	/**
	 * The status logic.
	 *
	 * @param string   $format table or json.
	 * @param callable $out    Receives each output line.
	 * @return int Exit code.
	 */
	public function run_status( string $format, callable $out ): int {
		Lifecycle::maybe_setup_site();
		if ( ! in_array( $format, array( 'table', 'json' ), true ) ) {
			$out( "Unknown format: $format. Use table or json." );
			return 2;
		}
		$fields = $this->status_fields();
		if ( is_wp_error( $fields ) ) {
			$out( $fields->get_error_message() );
			return 1;
		}
		if ( 'json' === $format ) {
			$out( (string) wp_json_encode( $fields ) );
			return 0;
		}
		$out( 'field' . "\t" . 'value' );
		foreach ( $fields as $name => $value ) {
			$out( $name . "\t" . ( null === $value ? '' : (string) $value ) );
		}
		return 0;
	}

	/**
	 * The build logic (SPEC F7 "build").
	 *
	 * @param callable      $out       Receives each output line.
	 * @param callable|null $progress  Called after each batch with the posts done and the total.
	 * @param int           $lock_wait Seconds to wait for the job lock.
	 * @return int Exit code.
	 */
	public function run_build( callable $out, ?callable $progress = null, int $lock_wait = self::LOCK_WAIT ): int {
		Lifecycle::maybe_setup_site();
		$state = State::get();
		if ( 'building' === $state['index'] && ! BuildJob::is_stalled( $state, Lock::current() ) ) {
			$out( 'A build is already running' );
			return 1;
		}
		$build_id = State::request_build();
		if ( is_wp_error( $build_id ) ) {
			$out( $build_id->get_error_message() );
			return 1;
		}
		$token = $this->take_lock( $lock_wait );
		if ( null === $token ) {
			Jobs::start( 'build' );
			$out( $this->background_message() );
			return 1;
		}
		register_shutdown_function( array( Lock::class, 'free' ), $token );
		try {
			return $this->batches( $token, $build_id, $out, $progress );
		} finally {
			Lock::free( $token );
			IndexJob::wake();
		}
	}

	/**
	 * The update logic (SPEC F7 "update"): no waiting for the lock, one failed batch ends it.
	 *
	 * @param callable $out Receives each output line.
	 * @return int Exit code.
	 */
	public function run_update( callable $out ): int {
		Lifecycle::maybe_setup_site();
		if ( 'ready' !== State::get()['index'] ) {
			$out( "The index isn't ready" );
			return 1;
		}
		$token = Lock::take( 'cli-update' );
		if ( null === $token ) {
			$out( 'Another job of ours is running' );
			return 1;
		}
		register_shutdown_function( array( Lock::class, 'free' ), $token );
		try {
			do {
				$result = IndexJob::batch( $token, microtime( true ) + 20 );
			} while ( 'more' === $result );
			$state = State::get();
			if ( 'done' === $result ) {
				$out( 'The queue is empty. ' . (int) $state['docs'] . ' posts indexed.' );
				return 0;
			}
			$out( $this->update_stopped( $result, $state ) );
			return 1;
		} finally {
			Lock::free( $token );
			IndexJob::wake();
		}
	}

	/**
	 * Why an update stopped before the queue was empty.
	 *
	 * @param string               $result "failed" or "ended".
	 * @param array<string, mixed> $state  The state, re-read.
	 */
	private function update_stopped( string $result, array $state ): string {
		if ( 'failed' === $result ) {
			$text = is_array( $state['last_error'] ) ? State::redact( (string) $state['last_error']['text'] ) : 'unknown error';
			return "The update failed: $text.";
		}
		return 'ready' !== $state['index'] ? "The index isn't ready" : 'Another job of ours is running';
	}

	/**
	 * Runs batches back to back until the build ends.
	 *
	 * @param string        $token    Lock token.
	 * @param string        $build_id Build ID.
	 * @param callable      $out      Output.
	 * @param callable|null $progress Progress callable.
	 */
	private function batches( string $token, string $build_id, callable $out, ?callable $progress ): int {
		while ( true ) {
			$result = BuildJob::batch( $token, $build_id, microtime( true ) + 20 );
			$state  = State::get();
			if ( $progress && 'ended' !== $result ) {
				$progress( (int) $state['build_done'], (int) $state['build_total'] );
			}
			if ( 'done' === $result ) {
				$out( 'Search is on. ' . (int) $state['docs'] . ' posts indexed.' );
				return 0;
			}
			if ( 'ended' === $result ) {
				return $this->ended( $state, $build_id, $out );
			}
			if ( 'failed' === $result && 'building' !== $state['index'] ) {
				$out( $this->stopped_message( $state ) );
				return 1;
			}
		}
	}

	/**
	 * Why a build ended without finishing.
	 *
	 * @param array<string, mixed> $state    The state, re-read.
	 * @param string               $build_id Our build.
	 * @param callable             $out      Output.
	 */
	private function ended( array $state, string $build_id, callable $out ): int {
		if ( 'building' === $state['index'] && $state['build_id'] === $build_id ) {
			Jobs::start( 'build' );
			$out( $this->background_message() );
			return 1;
		}
		$out( 'building' === $state['index'] ? 'A newer build replaced this one' : 'The build was cancelled' );
		return 1;
	}

	/**
	 * Tries the job lock every 2 seconds for up to $wait seconds.
	 *
	 * @param int $wait Seconds.
	 */
	private function take_lock( int $wait ): ?string {
		$until = time() + $wait;
		while ( true ) {
			$token = Lock::take( 'cli-build' );
			if ( null !== $token || time() >= $until ) {
				return $token;
			}
			sleep( 2 );
		}
	}

	/**
	 * The message for a build handed to the background.
	 */
	private function background_message(): string {
		return 'Another job of ours is still running; the build will continue in the background';
	}

	/**
	 * The F6 red line for a stopped build.
	 *
	 * @param array<string, mixed> $state The state.
	 */
	private function stopped_message( array $state ): string {
		if ( 'table_missing' === $state['stopped_by'] ) {
			return "One of the plugin's tables was missing, so WordPress's own search is in use. Build the index again to restore it.";
		}
		$text = is_array( $state['last_error'] ) ? (string) $state['last_error']['text'] : '';
		return "The index could not be built: $text.";
	}

	/**
	 * The nine status fields, in order.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function status_fields() {
		global $wpdb;
		$state    = State::get();
		$previous = $wpdb->suppress_errors( true );
		$queue    = $wpdb->get_row( 'SELECT COUNT(*) AS n, MIN(queued) AS oldest FROM ' . Tables::name( 'queue' ), ARRAY_A );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		if ( '' !== $error || ! is_array( $queue ) ) {
			return new WP_Error( 'perfsearch_db', State::redact( '' !== $error ? $error : 'The queue could not be read.' ) );
		}
		$settings = get_option( 'perfsearch_settings', array() );
		$bytes    = array_sum( array_column( Tables::sizes(), 'bytes' ) );
		return array(
			'state'         => $state['index'],
			'posts'         => (int) $state['docs'],
			'words'         => (int) $state['terms'],
			'queue'         => (int) $queue['n'],
			'oldest_queued' => null === $queue['oldest'] ? null : $this->iso( (int) strtotime( $queue['oldest'] . ' UTC' ) ),
			'built_at'      => $state['built_at'] ? $this->iso( (int) $state['built_at'] ) : null,
			'last_error'    => is_array( $state['last_error'] ) ? State::redact( (string) $state['last_error']['text'] ) : null,
			'counts'        => is_array( $settings ) && ! empty( $settings['log'] ) ? 'on' : 'off',
			'size_mb'       => round( $bytes / 1048576, 2 ),
		);
	}

	/**
	 * A UTC ISO 8601 time.
	 *
	 * @param int $time Unix time.
	 */
	private function iso( int $time ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * Prints the output and maps the exit code: 0 success, 1 error, 2 error and halt(2).
	 *
	 * @param int           $code  Exit code.
	 * @param array<string> $lines Output lines.
	 * @param string        $mode  "lines": print all; "message": the last line is the result.
	 */
	private function report( int $code, array $lines, string $mode ): void {
		$last = 'message' === $mode ? (string) array_pop( $lines ) : '';
		foreach ( $lines as $line ) {
			\WP_CLI::line( $line );
		}
		if ( 1 === $code ) {
			\WP_CLI::error( $last );
		} elseif ( 2 === $code ) {
			\WP_CLI::error( $last, false );
			\WP_CLI::halt( 2 );
		} elseif ( '' !== $last ) {
			\WP_CLI::success( $last );
		}
	}
}
