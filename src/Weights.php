<?php
/**
 * Reads and validates the ranking weights and gives the recency factor (SPEC §8 F9).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch;

use Performant\SiteSearch\Core\Settings;
use WP_Error;

/**
 * Static methods only; the weights live in the settings option.
 */
final class Weights {

	const FIELDS = array(
		'title'    => 5,
		'excerpt'  => 2,
		'terms'    => 2,
		'content'  => 1,
		'comments' => 1,
	);

	const MAX_NAMES = 20;

	const RECENCY = array(
		'off'    => 0.0,
		'mild'   => 0.25,
		'strong' => 0.5,
	);

	/**
	 * The stored weights, with defaults for anything absent or invalid.
	 *
	 * @return array{weights: array<string,int>, type_weights: array<string,float>, recency: string}
	 */
	public static function get(): array {
		$stored  = Settings::get();
		$weights = self::FIELDS;
		foreach ( (array) $stored['weights'] as $key => $value ) {
			if ( isset( self::FIELDS[ $key ] ) && self::is_whole( $value ) && $value >= 0 && $value <= 20 ) {
				$weights[ $key ] = (int) $value;
			}
		}
		$types = array();
		foreach ( (array) $stored['type_weights'] as $slug => $value ) {
			if ( is_numeric( $value ) && self::is_tenth( (float) $value ) && 1.0 !== (float) $value ) {
				$types[ (string) $slug ] = (float) $value;
			}
		}
		$recency = is_string( $stored['recency'] ) && isset( self::RECENCY[ $stored['recency'] ] ) ? $stored['recency'] : 'off';
		return array(
			'weights'      => $weights,
			'type_weights' => $types,
			'recency'      => $recency,
		);
	}

	/**
	 * Checks submitted weights.
	 *
	 * @param array<string, mixed> $input weights, type_weights and recency (each optional).
	 * @return array<string, mixed>|WP_Error The clean values, or a 400 error whose data names the field.
	 */
	public static function validate( array $input ) {
		$weights = self::FIELDS;
		foreach ( (array) ( $input['weights'] ?? array() ) as $key => $value ) {
			if ( ! isset( self::FIELDS[ $key ] ) || ! self::is_whole( $value ) || $value < 0 || $value > 20 ) {
				return self::bad( 'perfsearch_bad_weight', 'weights[' . $key . ']', 'A field weight is a whole number from 0 to 20.' );
			}
			$weights[ $key ] = (int) $value;
		}
		if ( ! array_sum( $weights ) ) {
			return self::bad( 'perfsearch_no_weight', 'weights', 'Give at least one field a weight above 0.' );
		}
		$types   = array();
		$indexed = Extractor::indexed_types();
		foreach ( (array) ( $input['type_weights'] ?? array() ) as $slug => $value ) {
			$field = 'type_weights[' . $slug . ']';
			if ( ! in_array( (string) $slug, $indexed, true ) ) {
				return self::bad( 'perfsearch_bad_type', $field, 'That post type is not indexed.' );
			}
			if ( ! is_numeric( $value ) || (float) $value < 0.1 || (float) $value > 10 || ! self::is_tenth( (float) $value ) ) {
				return self::bad( 'perfsearch_bad_weight', $field, 'A post type weight is from 0.1 to 10 in steps of 0.1.' );
			}
			if ( 1.0 !== (float) $value ) {
				$types[ (string) $slug ] = (float) $value;
			}
		}
		$recency = $input['recency'] ?? 'off';
		if ( ! is_string( $recency ) || ! isset( self::RECENCY[ $recency ] ) ) {
			return self::bad( 'perfsearch_bad_weight', 'recency', 'Newer posts first is Off, Mild or Strong.' );
		}
		return array(
			'weights'      => $weights,
			'type_weights' => $types,
			'recency'      => $recency,
		);
	}

	/**
	 * Cleans the three settings that change what the index holds: comments, render and skip_meta (SPEC F10, F11, F17).
	 *
	 * Only the keys given come back. Lists arrive as an array or as text with one name per line.
	 *
	 * @param array<string, mixed> $input Any of comments, render, skip_meta.
	 * @return array<string, mixed>|WP_Error The clean values, or a 400 error naming the field.
	 */
	public static function validate_names( array $input ) {
		$clean = array();
		if ( array_key_exists( 'comments', $input ) ) {
			$clean['comments'] = (bool) $input['comments'];
		}
		if ( array_key_exists( 'phrases', $input ) ) {
			$clean['phrases'] = (bool) $input['phrases'];
		}
		foreach ( array( 'render', 'skip_meta' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$names = self::names( $input[ $key ] );
			if ( count( $names ) > self::MAX_NAMES ) {
				return self::bad( 'perfsearch_too_many_names', $key, 'List at most 20 names.' );
			}
			if ( 'skip_meta' === $key ) {
				foreach ( $names as $line => $name ) {
					if ( ! preg_match( '/^[A-Za-z0-9_-]{1,60}$/', $name ) ) {
						$error = self::bad( 'perfsearch_bad_meta_key', $key, 'A custom field name is letters, digits, _ and -, up to 60 characters.' );
						$error->add_data(
							array_merge(
								(array) $error->get_error_data(),
								array( 'line' => $line + 1 )
							)
						);
						return $error;
					}
				}
			}
			$names = array_values( array_unique( $names ) );
			sort( $names, SORT_STRING );
			$clean[ $key ] = $names;
		}
		return $clean;
	}

	/**
	 * Whether cleaned values differ from what is stored.
	 *
	 * @param array<string, mixed> $clean Output of validate_names().
	 */
	public static function names_changed( array $clean ): bool {
		$stored = Settings::get();
		foreach ( $clean as $key => $value ) {
			// Turning phrase search off empties `pairs` at once; only turning it on needs a build (SPEC F8).
			if ( 'phrases' === $key && ! $value ) {
				continue;
			}
			if ( $stored[ $key ] !== $value ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Trimmed, non-empty names in order, keyed by their 0-based posted line (blank lines keep their place, as in Rules::lines()).
	 *
	 * @param mixed $value Text or array.
	 * @return array<int, string>
	 */
	private static function names( $value ): array {
		$lines = is_array( $value ) ? array_values( $value ) : preg_split( '/\R/', (string) $value );
		$out   = array();
		foreach ( (array) $lines as $position => $line ) {
			$name = is_scalar( $line ) ? trim( sanitize_text_field( (string) $line ) ) : '';
			if ( '' !== $name ) {
				$out[ $position ] = $name;
			}
		}
		return $out;
	}

	/**
	 * The multiplier for a post's age: 1 + m × 2^(−age ÷ 365).
	 *
	 * @param float  $age_days Days since the post date; below 0 counts as 0.
	 * @param string $recency  off, mild or strong.
	 */
	public static function recency_factor( float $age_days, string $recency ): float {
		$m = self::RECENCY[ $recency ] ?? 0.0;
		return 1 + $m * pow( 2, -max( 0.0, $age_days ) / 365 );
	}

	/**
	 * Whether the value is a whole number (an int, or a float or numeric string with no fraction).
	 *
	 * @param mixed $value Value.
	 */
	private static function is_whole( $value ): bool {
		return is_numeric( $value ) && floor( (float) $value ) === (float) $value;
	}

	/**
	 * Whether the number is a multiple of 0.1.
	 *
	 * @param float $value Number.
	 */
	private static function is_tenth( float $value ): bool {
		return $value >= 0.1 && $value <= 10 && abs( $value * 10 - round( $value * 10 ) ) < 1e-9;
	}

	/**
	 * A 400 error naming the field.
	 *
	 * @param string $code    Error code.
	 * @param string $field   Field name for the tab.
	 * @param string $message Text.
	 */
	private static function bad( string $code, string $field, string $message ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
