<?php
/**
 * Tests for the billing schedule sent to PayPal.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		/**
		 * The parent gateway, as much as the PayPal gateway reads without its constructor.
		 */
		class WC_Payment_Gateway {

			/**
			 * Gateway id.
			 *
			 * @var string
			 */
			public $id = '';
		}
	}
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Illuminate\Gateways\Paypal\Paypal;

	/**
	 * PayPal charges the order total today, the trial checkout gave, and renewals
	 * after recurring coupons.
	 */
	class PaypalBillingScheduleTest extends TestCase {

		/**
		 * Orders, with the schedule and the cycle overrides each needs.
		 *
		 * Arguments: total, plan price, recurring price, discounted renewals, trial,
		 * max payments, decimals, expected setup fee, free first cycle, intro cycle,
		 * regular cycle, plan cycle count, expected overrides (sequence => [cycles, price]).
		 *
		 * @return array
		 */
		public static function cases(): array {
			return [
				'plain'                                  => [ 10.0, 10.0, 10.0, -1, false, 0, 2, 0.0, '', null, [ 10.0, 0 ], 0, [] ],
				'signup fee'                             => [ 15.0, 10.0, 10.0, -1, false, 0, 2, 5.0, '', null, [ 10.0, 0 ], 0, [] ],
				'shipping and tax'                       => [ 16.5, 11.0, 11.0, -1, false, 0, 2, 5.5, '', null, [ 11.0, 0 ], 0, [] ],
				'trial'                                  => [ 0.0, 10.0, 10.0, -1, true, 0, 2, 0.0, 'trial', null, [ 10.0, 0 ], 0, [] ],
				'trial, signup fee and shipping'         => [ 10.5, 10.0, 10.0, -1, true, 0, 2, 10.5, 'trial', null, [ 10.0, 0 ], 0, [] ],
				'first-payment coupon'                   => [ 7.0, 10.0, 10.0, -1, false, 0, 2, 7.0, 'period', null, [ 10.0, 0 ], 0, [] ],
				'full first-payment discount'            => [ 0.0, 10.0, 10.0, -1, false, 0, 2, 0.0, 'period', null, [ 10.0, 0 ], 0, [] ],
				'first-payment coupon offset by shipping' => [ 12.0, 10.0, 10.0, -1, false, 0, 2, 2.0, '', null, [ 10.0, 0 ], 0, [] ],
				'recurring coupon'                       => [ 8.0, 10.0, 8.0, -1, false, 0, 2, 0.0, '', null, [ 8.0, 0 ], 0, [ 1 => [ 0, '8.00' ] ] ],
				'recurring coupon for 3 payments'        => [ 8.0, 10.0, 8.0, 2, false, 0, 2, 0.0, '', [ 8.0, 3 ], [ 10.0, 0 ], 0, [ 1 => [ 3, '8.00' ] ] ],
				'recurring coupon for 3 payments, trial' => [ 0.0, 10.0, 8.0, 2, true, 0, 2, 0.0, 'trial', [ 8.0, 2 ], [ 10.0, 0 ], 0, [ 2 => [ 2, '8.00' ] ] ],
				'one-time and recurring coupon'          => [ 5.0, 10.0, 8.0, -1, false, 0, 2, 5.0, 'period', null, [ 8.0, 0 ], 0, [ 2 => [ 0, '8.00' ] ] ],
				'six payments'                           => [ 10.0, 10.0, 10.0, -1, false, 6, 2, 0.0, '', null, [ 10.0, 6 ], 6, [] ],
				'six payments, trial'                    => [ 0.0, 10.0, 10.0, -1, true, 6, 2, 0.0, 'trial', null, [ 10.0, 6 ], 6, [] ],
				'six payments, first-payment coupon'     => [ 7.0, 10.0, 10.0, -1, false, 6, 2, 7.0, 'period', null, [ 10.0, 5 ], 6, [ 2 => [ 5, '10.00' ] ] ],
				'six payments, coupon for 3 payments'    => [
					8.0,
					10.0,
					8.0,
					2,
					false,
					6,
					2,
					0.0,
					'',
					[ 8.0, 3 ],
					[ 10.0, 3 ],
					6,
					[
						1 => [ 3, '8.00' ],
						2 => [ 3, '10.00' ],
					],
				],
				'coupon covering every payment'          => [ 8.0, 10.0, 8.0, 5, false, 3, 2, 0.0, '', null, [ 8.0, 3 ], 3, [ 1 => [ 3, '8.00' ] ] ],
				'zero-decimal currency'                  => [ 1650.0, 1100.0, 1100.0, -1, false, 0, 0, 550.0, '', null, [ 1100.0, 0 ], 0, [] ],
			];
		}

		/**
		 * The schedule charges the order total today and the right amounts after.
		 *
		 * @dataProvider cases
		 *
		 * @param float      $total      Order total.
		 * @param float      $price      Plan price.
		 * @param float      $recurring  Price after recurring coupons.
		 * @param int        $renewals   Discounted renewals, -1 for all.
		 * @param bool       $trial      Whether a trial was given.
		 * @param int        $max        Max payments.
		 * @param int        $decimals   Currency decimals.
		 * @param float      $setup_fee  Expected setup fee.
		 * @param string     $free_first Expected free first cycle.
		 * @param array|null $intro      Expected intro [price, cycles].
		 * @param array      $regular    Expected regular [price, cycles].
		 * @param int        $plan_cycles Plan's regular cycle count.
		 * @param array      $overrides  Expected overrides, sequence => [cycles, price].
		 */
		public function test_schedule( float $total, float $price, float $recurring, int $renewals, bool $trial, int $max, int $decimals, float $setup_fee, string $free_first, ?array $intro, array $regular, int $plan_cycles, array $overrides ): void {
			$schedule = Paypal::build_billing_schedule( $total, $price, $recurring, $renewals, $trial, $max, $decimals );

			$this->assertNotNull( $schedule );
			$this->assertSame( $setup_fee, $schedule['setup_fee'] );
			$this->assertSame( $free_first, $schedule['free_first'] );
			$this->assertSame(
				$intro,
				null === $schedule['intro'] ? null : [ $schedule['intro']['price'], $schedule['intro']['cycles'] ]
			);
			$this->assertSame( $regular, [ $schedule['regular']['price'], $schedule['regular']['cycles'] ] );

			// The first charge is the order total: the setup fee, plus the first cycle when it is priced.
			$first_cycle = '' === $schedule['free_first'] ? ( $schedule['intro'] ? $schedule['intro']['price'] : $schedule['regular']['price'] ) : 0.0;
			$this->assertSame( round( $total, $decimals ), round( $schedule['setup_fee'] + $first_cycle, $decimals ) );

			$currency = 0 === $decimals ? 'JPY' : 'USD';
			$actual   = [];
			foreach ( Paypal::build_cycle_overrides( $schedule, $price, $plan_cycles, $currency ) as $override ) {
				$this->assertSame( $currency, $override['pricing_scheme']['fixed_price']['currency_code'] );
				$actual[ $override['sequence'] ] = [ $override['total_cycles'], $override['pricing_scheme']['fixed_price']['value'] ];
			}
			$this->assertSame( $overrides, $actual );
		}

		/**
		 * A single payment cannot follow a free first period: PayPal reads 0 cycles as no end.
		 */
		public function test_single_payment_below_first_cycle(): void {
			$this->assertNull( Paypal::build_billing_schedule( 7.0, 10.0, 10.0, -1, false, 1 ) );
			$this->assertNotNull( Paypal::build_billing_schedule( 10.0, 10.0, 10.0, -1, false, 1 ) );
		}

		/**
		 * A setup fee is never negative.
		 */
		public function test_setup_fee_never_negative(): void {
			foreach ( [ 0.0, 0.01, 7.0, 9.99, 10.0, 25.0 ] as $total ) {
				foreach ( [ true, false ] as $trial ) {
					$schedule = Paypal::build_billing_schedule( $total, 10.0, 8.0, 2, $trial, 0 );
					$this->assertGreaterThanOrEqual( 0.0, $schedule['setup_fee'] );
				}
			}
		}

		/**
		 * Plans list a free first cycle, then a discounted one, then the regular one.
		 */
		public function test_cycle_layout(): void {
			$this->assertSame( [ 'regular' ], Paypal::get_cycle_layout( '', false ) );
			$this->assertSame( [ 'free', 'regular' ], Paypal::get_cycle_layout( 'trial', false ) );
			$this->assertSame( [ 'free', 'regular' ], Paypal::get_cycle_layout( 'period', false ) );
			$this->assertSame( [ 'intro', 'regular' ], Paypal::get_cycle_layout( '', true ) );
			$this->assertSame( [ 'free', 'intro', 'regular' ], Paypal::get_cycle_layout( 'trial', true ) );
		}

		/**
		 * Recurring coupons reduce the recurring price as a one-line renewal order would.
		 */
		public function test_apply_recurring_discounts(): void {
			$this->assertSame( 10.0, Paypal::apply_recurring_discounts( 10.0, [] ) );
			$this->assertSame(
				8.0,
				Paypal::apply_recurring_discounts(
					10.0,
					[
						[
							'type' => 'percent',
							'amount' => 20,
						],
					]
				)
			);
			$this->assertSame(
				7.0,
				Paypal::apply_recurring_discounts(
					10.0,
					[
						[
							'type' => 'fixed_cart',
							'amount' => 3,
						],
					]
				)
			);
			$this->assertSame(
				7.5,
				Paypal::apply_recurring_discounts(
					10.0,
					[
						[
							'type' => 'fixed_product',
							'amount' => 2.5,
						],
					]
				)
			);
			$this->assertSame(
				0.0,
				Paypal::apply_recurring_discounts(
					10.0,
					[
						[
							'type' => 'percent',
							'amount' => 150,
						],
					]
				)
			);
			$this->assertSame(
				0.0,
				Paypal::apply_recurring_discounts(
					10.0,
					[
						[
							'type'   => 'percent',
							'amount' => 50,
						],
						[
							'type'   => 'fixed_cart',
							'amount' => 6,
						],
					]
				)
			);
			$this->assertSame(
				10.0,
				Paypal::apply_recurring_discounts(
					10.0,
					[
						[
							'type' => 'unknown',
							'amount' => 5,
						],
					]
				)
			);
		}
	}
}
