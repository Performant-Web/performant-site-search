<?php
/**
 * Covers Tokenizer::words(), the F1 rules shared by post text and visitor queries (SPEC §8 F1).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

use Performant\SiteSearch\Tokenizer;
use WP_UnitTestCase;

/**
 * Each test pins one of the acceptance rows of the Tokenizer issue.
 */
class TokenizerTest extends WP_UnitTestCase {

	public function test_version_is_two() {
		$this->assertSame( 2, Tokenizer::VERSION );
	}

	public function test_spec_example_gives_the_listed_words_in_order() {
		$this->assertSame(
			array( 'cafe', 'cremes', 'mail', 'us', 'at', 'am' ),
			Tokenizer::words( 'Café-Crème\'s E-mail us at 9 AM' )
		);
	}

	public function test_entities_are_decoded_before_splitting() {
		$this->assertSame( array( 'rock', 'roll' ), Tokenizer::words( 'Rock&amp;Roll' ) );
		$this->assertSame( array( 'dont' ), Tokenizer::words( 'don&rsquo;t' ) );
	}

	public function test_curly_and_modifier_apostrophes_are_removed() {
		$this->assertSame( array( 'obrien' ), Tokenizer::words( "O\u{2019}Brien" ) );
		$this->assertSame( array( 'obrien' ), Tokenizer::words( "O\u{02BC}brien" ) );
	}

	public function test_cjk_and_thai_runs_become_overlapping_pairs() {
		$this->assertSame( array( '日本', '本語', 'の', 'パン' ), Tokenizer::words( '日本語のパン' ) );
		$this->assertSame( array( 'cafe', '日本' ), Tokenizer::words( 'Café-日本' ) );
		$this->assertSame( array( 'กา', 'าแ', 'แฟ' ), Tokenizer::words( 'กาแฟ' ) );
	}

	public function test_cyrillic_words_are_kept() {
		$this->assertSame( array( 'привет', 'мир' ), Tokenizer::words( 'Привет мир' ) );
	}

	public function test_case_and_accents_are_folded() {
		$this->assertSame( array( 'cafe' ), Tokenizer::words( 'CAFÉ' ) );
		$this->assertSame( array( 'cafe' ), Tokenizer::words( 'café' ) );
		$this->assertSame( array( 'aero' ), Tokenizer::words( 'Ærø' ) );
	}

	public function test_long_words_are_cut_to_forty_characters() {
		$this->assertSame(
			array( str_repeat( 'a', 40 ) ),
			Tokenizer::words( str_repeat( 'a', 60 ) )
		);
	}

	public function test_empty_and_one_character_or_punctuation_only_input_gives_no_words() {
		$this->assertSame( array(), Tokenizer::words( 'a' ) );
		$this->assertSame( array(), Tokenizer::words( '!!!' ) );
		$this->assertSame( array(), Tokenizer::words( '' ) );
	}

	public function test_digits_join_letters_into_one_word() {
		$this->assertSame( array( 'iphone15x' ), Tokenizer::words( 'iphone15x' ) );
	}

	public function test_repeated_words_are_kept_in_order() {
		$this->assertSame( array( 'bread', 'bread' ), Tokenizer::words( 'bread bread' ) );
	}

	public function test_invalid_utf8_loses_the_bad_bytes_without_a_warning() {
		$this->assertSame( array( 'caf', 'bar' ), Tokenizer::words( "caf\xE9 bar" ) );
	}
}
