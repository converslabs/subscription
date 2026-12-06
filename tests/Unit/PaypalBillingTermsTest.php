<?php
/**
 * Tests for the cycle count PayPal bills a classic product for.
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

	if ( ! function_exists( 'wc_get_price_including_tax' ) ) {
		function wc_get_price_including_tax( $product, $args = [] ) {
			return (float) $product->get_price();
		}
	}
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Illuminate\Gateways\Paypal\Paypal;

	/**
	 * PayPal bills a split payment for its count and a recurring product for its
	 * billing length, so PayPal never charges past the end of either.
	 */
	class PaypalBillingTermsTest extends TestCase {

		/**
		 * The total cycles PayPal would bill for a classic product with this meta.
		 *
		 * @param array $meta Product meta.
		 *
		 * @return int
		 */
		private function total_cycles( array $meta ): int {
			$product = new \WC_Product(
				20,
				'',
				[
					'regular_price' => '10',
					'meta'          => $meta + [ '_subscrpt_timing_option' => 'months' ],
				]
			);

			$gateway = ( new \ReflectionClass( Paypal::class ) )->newInstanceWithoutConstructor();
			$terms   = new \ReflectionMethod( Paypal::class, 'get_billing_terms' );
			if ( PHP_VERSION_ID < 80100 ) {
				$terms->setAccessible( true );
			}

			return $terms->invoke( $gateway, $product, null )['total_cycles'];
		}

		/**
		 * A split payment bills its payment count.
		 */
		public function test_split_payment_bills_its_count(): void {
			$this->assertSame(
				3,
				$this->total_cycles(
					[
						'_subscrpt_payment_type'   => 'split_payment',
						'_subscrpt_max_no_payment' => '3',
					]
				)
			);
		}

		/**
		 * A recurring product with a billing length bills that many cycles.
		 */
		public function test_recurring_product_bills_its_billing_length(): void {
			$this->assertSame(
				6,
				$this->total_cycles(
					[
						'_subscrpt_payment_type'   => 'recurring',
						'_subscrpt_max_no_payment' => '0',
						'_subscrpt_billing_length' => '6',
					]
				)
			);
		}

		/**
		 * A recurring product with neither bills until cancelled.
		 */
		public function test_recurring_product_without_length_is_unlimited(): void {
			$this->assertSame( 0, $this->total_cycles( [ '_subscrpt_payment_type' => 'recurring' ] ) );
		}
	}
}
