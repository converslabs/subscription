<?php
/**
 * Tests for the stored free-trial length shown in the site's language.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SpringDevs\Subscription\Illuminate\Helper;

/**
 * Helper::trial_phrase().
 */
class TrialPhraseTest extends TestCase {

	/**
	 * Start every test in English.
	 */
	protected function setUp(): void {
		$GLOBALS['test_translations'] = [];
	}

	/**
	 * Back to English for the tests that follow.
	 */
	protected function tearDown(): void {
		$GLOBALS['test_translations'] = [];
	}

	/**
	 * Stored values as the cart, plan checkout and product trial write them.
	 *
	 * @return array<string, array{mixed, string}>
	 */
	public static function stored(): array {
		return [
			'plural unit'      => [ '30 days', '30 days' ],
			'singular unit'    => [ '30 day', '30 days' ],
			'one week'         => [ '1 week', '1 week' ],
			'two months'       => [ '2 months', '2 months' ],
			'one year'         => [ '1 years', '1 year' ],
			'capitalised unit' => [ '14 Days', '14 days' ],
			'unknown unit'     => [ '3 fortnights', '3 fortnights' ],
			'free text'        => [ 'two weeks', 'two weeks' ],
			'empty'            => [ null, '' ],
		];
	}

	/**
	 * English reads the count and unit, whatever the stored unit's number.
	 *
	 * @dataProvider stored
	 *
	 * @param mixed  $trial    Stored trial.
	 * @param string $expected Phrase.
	 */
	public function test_english( $trial, string $expected ) {
		$this->assertSame( $expected, Helper::trial_phrase( $trial ) );
	}

	/**
	 * A German site reads German, never the stored English key.
	 */
	public function test_german() {
		$GLOBALS['test_translations'] = [
			'%s day'  => [ '%s Tag', '%s Tage' ],
			'%s week' => [ '%s Woche', '%s Wochen' ],
		];

		$this->assertSame( '30 Tage', Helper::trial_phrase( '30 day' ) );
		$this->assertSame( '1 Woche', Helper::trial_phrase( '1 weeks' ) );
	}
}
