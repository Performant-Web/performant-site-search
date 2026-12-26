<?php
/**
 * Covers QueryParser::parse() on fixed inputs (SPEC §8 F8).
 *
 * @package Performant\SiteSearch
 */

namespace Performant\SiteSearch\Tests;

use Performant\SiteSearch\QueryParser;
use WP_UnitTestCase;

/**
 * Whole return values, so a changed rule shows at once.
 */
class QueryParserTest extends WP_UnitTestCase {

	private function expected( array $over ): array {
		return array_merge(
			array(
				'words'    => array(),
				'required' => array(),
				'excluded' => array(),
				'phrases'  => array(),
				'any'      => false,
			),
			$over
		);
	}

	public function test_fixed_inputs() {
		$cases = array(
			'"red fox"'               => array(
				'words'   => array( 'red', 'fox' ),
				'phrases' => array( array( 'red', 'fox' ) ),
			),
			"\u{201C}red fox\u{201D}" => array(
				'words'   => array( 'red', 'fox' ),
				'phrases' => array( array( 'red', 'fox' ) ),
			),
			'"red'                    => array( 'words' => array( 'red' ) ),
			'"red"'                   => array( 'words' => array( 'red' ) ),
			'red fox OR scarf'        => array(
				'words' => array( 'red', 'fox', 'scarf' ),
				'any'   => true,
			),
			'OR red'                  => array( 'words' => array( 'or', 'red' ) ),
			'red OR'                  => array( 'words' => array( 'red', 'or' ) ),
			'red or fox'              => array( 'words' => array( 'red', 'or', 'fox' ) ),
			'+red hound'              => array(
				'words'    => array( 'red', 'hound' ),
				'required' => array( 'red' ),
			),
			'-scarf fox'              => array(
				'words'    => array( 'fox' ),
				'excluded' => array( 'scarf' ),
			),
			'-fox'                    => array( 'excluded' => array( 'fox' ) ),
			'-"red fox"'              => array(),
			'e-mail'                  => array( 'words' => array( 'mail' ) ),
			'c++'                     => array(),
			'don"t'                   => array( 'words' => array( 'don' ) ),
			'+red -red'               => array( 'excluded' => array( 'red' ) ),
			'a-b -- - --xx'           => array( 'words' => array( 'xx' ) ),
			'-a1 -b2 -c3 -d4 -e5'     => array( 'excluded' => array( 'a1', 'b2', 'c3', 'd4' ) ),
		);
		foreach ( $cases as $input => $over ) {
			$this->assertSame( $this->expected( $over ), QueryParser::parse( (string) $input ), $input );
		}
	}

	public function test_sign_applies_to_each_word_of_an_item() {
		$this->assertSame(
			$this->expected(
				array(
					'words'    => array( 'mail' ),
					'required' => array( 'mail' ),
				)
			),
			QueryParser::parse( '+e-mail' )
		);
		$this->assertSame( array( 'one', 'two' ), QueryParser::parse( '-one-two' )['excluded'] );
	}

	public function test_long_phrase_keeps_eight_words() {
		$r = QueryParser::parse( '"aa bb cc dd ee ff gg hh ii jj"' );
		$this->assertSame( array( 'aa', 'bb', 'cc', 'dd', 'ee', 'ff', 'gg', 'hh' ), $r['words'] );
		$this->assertSame( array( $r['words'] ), $r['phrases'] );
	}

	public function test_fourth_phrase_is_plain() {
		$r = QueryParser::parse( '"aa bb" "cc dd" "ee ff" "gg hh"' );
		$this->assertSame( array( array( 'aa', 'bb' ), array( 'cc', 'dd' ), array( 'ee', 'ff' ) ), $r['phrases'] );
		$this->assertSame( array( 'aa', 'bb', 'cc', 'dd', 'ee', 'ff', 'gg', 'hh' ), $r['words'] );
	}

	public function test_five_excluded_words_keep_four() {
		$r = QueryParser::parse( '-aa -bb -cc -dd -ee fox' );
		$this->assertSame( array( 'aa', 'bb', 'cc', 'dd' ), $r['excluded'] );
		$this->assertSame( array( 'fox' ), $r['words'] );
	}
}
