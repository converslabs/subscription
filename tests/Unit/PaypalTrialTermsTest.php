<?php
/**
 * Tests for reading the trial a checkout recorded for PayPal.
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
	 * The PayPal plan follows the trial checkout gave this customer.
	 */
	class PaypalTrialTermsTest extends TestCase {

		/**
		 * Stored trials parse into a length and unit.
		 */
		public function test_parse_trial(): void {
			$this->assertSame( [ 7, 'days' ], Paypal::parse_trial( '7 days' ) );
			$this->assertSame( [ 1, 'month' ], Paypal::parse_trial( '1 Month' ) );
			$this->assertSame( [ 2, 'weeks' ], Paypal::parse_trial( ' 2 weeks' ) );
			$this->assertSame( [ 0, 'days' ], Paypal::parse_trial( null ) );
			$this->assertSame( [ 0, 'days' ], Paypal::parse_trial( '' ) );
			$this->assertSame( [ 0, 'days' ], Paypal::parse_trial( '0 days' ) );
			$this->assertSame( [ 0, 'days' ], Paypal::parse_trial( [ '7 days' ] ) );
		}

		/**
		 * A customer given a trial at checkout gets it on PayPal.
		 */
		public function test_recorded_trial(): void {
			$this->assertSame(
				[ 7, 'days' ],
				Paypal::parse_recorded_trial(
					[
						'time' => 1,
						'type' => 'months',
						'trial' => '7 days',
					]
				)
			);
		}

		/**
		 * A customer who had a trial before is recorded without one, and gets none on PayPal.
		 */
		public function test_recorded_no_trial(): void {
			$this->assertSame(
				[ 0, 'days' ],
				Paypal::parse_recorded_trial(
					[
						'time' => 1,
						'type' => 'months',
						'trial' => null,
					]
				)
			);
		}

		/**
		 * Items without a record fall back to the product's own trial.
		 */
		public function test_nothing_recorded(): void {
			$this->assertNull( Paypal::parse_recorded_trial( '' ) );
			$this->assertNull(
				Paypal::parse_recorded_trial(
					[
						'time' => 1,
						'type' => 'months',
					]
				)
			);
		}
	}
}
