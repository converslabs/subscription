<?php
/**
 * Tests for converting a recurring price to its monthly equivalent.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SpringDevs\Subscription\Illuminate\Stats;

/**
 * Stats::normalize_mrr() reads a period in the singular and in the plural.
 */
class StatsMrrTest extends TestCase {

	/**
	 * Every period in both forms, longer intervals and the fallbacks.
	 *
	 * @return array<string, array{float, string, int, float}>
	 */
	public static function prices(): array {
		return [
			'day'            => [ 35, 'day', 1, 1050 ],
			'days'           => [ 35, 'days', 1, 1050 ],
			'week'           => [ 70, 'week', 1, 300 ],
			'weeks'          => [ 70, 'weeks', 1, 300 ],
			'month'          => [ 1000, 'month', 1, 1000 ],
			'months'         => [ 1000, 'months', 1, 1000 ],
			'every 3 months' => [ 30, 'months', 3, 10 ],
			'year'           => [ 12000, 'year', 1, 1000 ],
			'years'          => [ 12000, 'years', 1, 1000 ],
			'every 2 years'  => [ 240, 'years', 2, 10 ],
			'unknown period' => [ 10, '', 1, 10 ],
			'zero interval'  => [ 10, 'months', 0, 0 ],
		];
	}

	/**
	 * The monthly equivalent for each period.
	 *
	 * @dataProvider prices
	 *
	 * @param float  $amount   Recurring price.
	 * @param string $period   Billing period.
	 * @param int    $interval Billing interval.
	 * @param float  $expected Monthly equivalent.
	 */
	public function test_normalize_mrr( $amount, $period, $interval, $expected ): void {
		$this->assertEqualsWithDelta( $expected, Stats::normalize_mrr( $amount, $period, $interval ), 0.001 );
	}
}
