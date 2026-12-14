<?php
/**
 * Tests for the setup fee that sets PayPal's first charge.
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
	 * PayPal's first charge (setup fee plus first cycle) equals the order total,
	 * while the recurring price stays the plan's own price.
	 */
	class PaypalSetupFeeTest extends TestCase {

		/**
		 * Order totals and plans, with the setup fee each needs.
		 *
		 * @return array<string, array{0: float, 1: float, 2: bool, 3: int, 4: float|null}>
		 */
		public static function cases(): array {
			return [
				// Total, plan price, trial, decimals, setup fee.
				'plain subscription'                  => [ 10.00, 10.00, false, 2, 0.00 ],
				'signup fee'                          => [ 15.00, 10.00, false, 2, 5.00 ],
				'shipping and tax'                    => [ 17.60, 11.00, false, 2, 6.60 ],
				'signup fee, shipping and tax'        => [ 23.10, 11.00, false, 2, 12.10 ],
				'trial, nothing due today'            => [ 0.00, 10.00, true, 2, 0.00 ],
				'trial with signup fee'               => [ 5.00, 10.00, true, 2, 5.00 ],
				'trial with signup fee and shipping'  => [ 10.50, 10.00, true, 2, 10.50 ],
				'regular products on the order'       => [ 30.00, 10.00, false, 2, 20.00 ],
				'coupon offset by shipping'           => [ 12.00, 10.00, false, 2, 2.00 ],
				'coupon on the first payment'         => [ 7.00, 10.00, false, 2, null ],
				'full first-payment discount'         => [ 0.00, 10.00, false, 2, null ],
				'coupon with a trial'                 => [ 2.00, 10.00, true, 2, 2.00 ],
				'binary rounding'                     => [ 10.30, 10.10, false, 2, 0.20 ],
				'total with sub-cent residue'         => [ 15.004, 10.00, false, 2, 5.00 ],
				'zero-decimal currency'               => [ 1650.00, 1100.00, false, 0, 550.00 ],
				'zero-decimal currency, rounded tax'  => [ 1210.00, 1100.40, false, 0, 110.00 ],
			];
		}

		/**
		 * The setup fee brings PayPal's first charge to the order total.
		 *
		 * @dataProvider cases
		 *
		 * @param float      $total     Order total.
		 * @param float      $price     Plan price, tax included.
		 * @param bool       $trial     Whether the plan starts with a trial.
		 * @param int        $decimals  Currency decimals on PayPal.
		 * @param float|null $expected  Expected setup fee.
		 */
		public function test_setup_fee( float $total, float $price, bool $trial, int $decimals, ?float $expected ): void {
			$setup_fee = Paypal::calculate_setup_fee( $total, $price, $trial, $decimals );

			if ( null === $expected ) {
				$this->assertNull( $setup_fee );
				return;
			}

			$this->assertSame( number_format( $expected, $decimals, '.', '' ), number_format( $setup_fee, $decimals, '.', '' ) );

			// PayPal's first charge, as it adds the two amounts it is sent.
			$first_cycle  = $trial ? 0.0 : round( $price, $decimals );
			$first_charge = round( $setup_fee + $first_cycle, $decimals );
			$this->assertSame( number_format( round( $total, $decimals ), $decimals, '.', '' ), number_format( $first_charge, $decimals, '.', '' ) );
		}

		/**
		 * A setup fee is never negative, and never "-0".
		 */
		public function test_setup_fee_is_never_negative(): void {
			$this->assertNull( Paypal::calculate_setup_fee( 9.99, 10.00, false ) );
			$this->assertSame( '0.00', number_format( Paypal::calculate_setup_fee( 9.996, 10.00, false ), 2, '.', '' ) );
		}

		/**
		 * PayPal takes no decimals in HUF, JPY and TWD, and two elsewhere.
		 */
		public function test_currency_decimals(): void {
			$this->assertSame( 0, Paypal::get_paypal_currency_decimals( 'JPY' ) );
			$this->assertSame( 0, Paypal::get_paypal_currency_decimals( 'huf' ) );
			$this->assertSame( 0, Paypal::get_paypal_currency_decimals( 'TWD' ) );
			$this->assertSame( 2, Paypal::get_paypal_currency_decimals( 'USD' ) );
			$this->assertSame( 2, Paypal::get_paypal_currency_decimals( 'EUR' ) );
		}

		/**
		 * Amounts sent to PayPal carry no decimals in HUF, JPY and TWD.
		 */
		public function test_format_paypal_amount(): void {
			$this->assertSame( '1100', Paypal::format_paypal_amount( 1100.0, 'JPY' ) );
			$this->assertSame( '1101', Paypal::format_paypal_amount( 1100.5, 'JPY' ) );
			$this->assertSame( '2500', Paypal::format_paypal_amount( 2500.0, 'HUF' ) );
			$this->assertSame( '300', Paypal::format_paypal_amount( 299.6, 'TWD' ) );
			$this->assertSame( '10.00', Paypal::format_paypal_amount( 10.0, 'USD' ) );
			$this->assertSame( '10.31', Paypal::format_paypal_amount( 10.305, 'EUR' ) );
			$this->assertSame( '0.00', Paypal::format_paypal_amount( -0.001, 'USD' ) );
			$this->assertSame( '0', Paypal::format_paypal_amount( -0.4, 'JPY' ) );
		}
	}
}
