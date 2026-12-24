<?php
/**
 * Times five fixed searches on a built index (SPEC §10, "A handled search").
 *
 * Run: wp eval-file tests/perf/search-timing.php, on a site whose index is ready.
 * Prints one JSON object; exits 0 when every median is under 100 ms, 1 when one is not, 2 when it cannot run.
 * Dev-only: tests/ is not in the release zip.
 *
 * @package Performant\SiteSearch
 */

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput, WordPress.NamingConventions.PrefixAllGlobals

use Performant\SiteSearch\Searcher;
use Performant\SiteSearch\State;
use Performant\SiteSearch\Tables;

const PERFSEARCH_TIMING_BUDGET_MS = 100;
const PERFSEARCH_TIMING_RUNS      = 50;

/**
 * Median of the timings: the mean of the two middle ones for an even count.
 *
 * @param float[] $times Any order.
 * @return float
 */
function perfsearch_timing_median( array $times ): float {
	sort( $times );
	$n = count( $times );
	return 1 === $n % 2 ? (float) $times[ intdiv( $n, 2 ) ] : ( $times[ $n / 2 - 1 ] + $times[ $n / 2 ] ) / 2;
}

/**
 * The five searches, chosen from the terms table so they stay fixed for a given index.
 *
 * @param int $docs Documents in the index.
 * @return array<string, string>|null Kind => text; null when fewer than three terms qualify.
 */
function perfsearch_timing_choose( int $docs ): ?array {
	global $wpdb;
	$table = Tables::name( 'terms' );
	$rows  = $wpdb->get_results( "SELECT term, doc_count FROM $table WHERE len BETWEEN 5 AND 12 AND doc_count > 0 ORDER BY doc_count DESC, term_id ASC LIMIT 5000", ARRAY_A );
	$words = array();
	foreach ( (array) $rows as $row ) {
		if ( (int) $row['doc_count'] * 10 <= $docs && preg_match( '/^\p{L}+$/u', $row['term'] ) ) {
			$words[] = $row['term'];
			if ( 3 === count( $words ) ) {
				break;
			}
		}
	}
	$common = $wpdb->get_var( "SELECT term FROM $table WHERE doc_count > 0 ORDER BY doc_count DESC, term_id ASC LIMIT 1" );
	if ( count( $words ) < 3 || null === $common ) {
		return null;
	}
	$last = mb_substr( $words[0], -1 );
	$next = 'z' === $last ? 'a' : mb_chr( mb_ord( $last ) + 1 );
	return array(
		'one_word'     => $words[0],
		'three_words'  => implode( ' ', $words ),
		'typo'         => mb_substr( $words[0], 0, -1 ) . $next,
		'partial_word' => mb_substr( $words[0], 0, 4 ),
		'common_word'  => $common,
	);
}

/**
 * Median in ms of one search over the timed runs, after one untimed warm-up.
 *
 * @param string               $text  The typed text.
 * @param array<string, mixed> $state The state.
 * @return array{0: float, 1: int|string} Median ms (one decimal); result count, or the error message.
 */
function perfsearch_timing_time( string $text, array $state ): array {
	$types = Searcher::covered_types( $state );
	$out   = Searcher::search( $text, $types, $state );
	$times = array();
	for ( $i = 0; $i < PERFSEARCH_TIMING_RUNS && ! is_wp_error( $out ); $i++ ) {
		$start   = hrtime( true );
		$out     = Searcher::search( $text, $types, $state );
		$times[] = ( hrtime( true ) - $start ) / 1e6;
	}
	if ( is_wp_error( $out ) ) {
		return array( 0.0, $out->get_error_message() );
	}
	return array( round( perfsearch_timing_median( $times ), 1 ), (int) $out['total'] );
}

/**
 * Runs the whole measurement.
 *
 * @return array{0: int, 1: string, 2: string} Exit code, stdout, stderr.
 */
function perfsearch_timing_run(): array {
	$state = State::get();
	if ( 'ready' !== $state['index'] ) {
		return array( 2, '', "Index not ready\n" );
	}
	$chosen = perfsearch_timing_choose( (int) $state['docs'] );
	if ( null === $chosen ) {
		return array( 2, '', "Not enough words to choose from\n" );
	}
	$searches = array();
	$slow     = array();
	foreach ( $chosen as $kind => $text ) {
		list( $median, $results ) = perfsearch_timing_time( $text, $state );
		if ( is_string( $results ) ) {
			return array( 2, '', $results . "\n" );
		}
		$searches[] = compact( 'kind', 'text', 'results' ) + array( 'median_ms' => $median );
		if ( $median >= PERFSEARCH_TIMING_BUDGET_MS ) {
			$slow[] = $kind;
		}
	}
	$json = wp_json_encode( array( 'docs' => (int) $state['docs'], 'searches' => $searches ) ) . "\n";
	return array( $slow ? 1 : 0, $json, $slow ? 'Over ' . PERFSEARCH_TIMING_BUDGET_MS . ' ms: ' . implode( ', ', $slow ) . "\n" : '' );
}

if ( ! defined( 'PERFSEARCH_TIMING_LIBRARY' ) ) {
	list( $code, $stdout, $stderr ) = perfsearch_timing_run();
	fwrite( STDOUT, $stdout );
	fwrite( STDERR, $stderr );
	exit( $code );
}
