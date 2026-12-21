<?php
/**
 * Tests for which renewals free's Stripe gateway charges.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A renewal is charged through WooCommerce Stripe only when its parent order was
 * paid through WooCommerce Stripe. Other gateways store `_stripe_customer_id` too
 * (WooPayments, gateway id `woocommerce_payments`), and their renewals must be
 * left to them.
 *
 * The scenarios run in tests/Support/stripe-renewal-gateway.php, in a process of
 * its own: loading the gateway declares WooCommerce Stripe's class, which
 * StripeRenewalCloneTest needs absent.
 */
class StripeRenewalGatewayTest extends TestCase {

	/**
	 * One scenario's result, running the script once for the whole class.
	 *
	 * @param string $name Scenario.
	 *
	 * @return array
	 */
	private static function scenario( string $name ): array {
		static $results = null;

		if ( null === $results ) {
			$script  = dirname( __DIR__ ) . '/Support/stripe-renewal-gateway.php';
			$output  = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' 2>&1' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
			$results = json_decode( (string) $output, true );
			self::assertIsArray( $results, 'stripe-renewal-gateway.php printed: ' . $output );
		}

		self::assertArrayHasKey( $name, $results );

		return $results[ $name ];
	}

	/**
	 * A WooPayments order carrying `_stripe_customer_id` is not charged or copied.
	 */
	public function test_woopayments_renewal_is_left_alone(): void {
		$result = self::scenario( 'woopayments' );

		$this->assertFalse( $result['charged'], 'a WooPayments renewal was charged through WooCommerce Stripe' );
		$this->assertSame( [], $result['written'], 'Stripe ids were copied onto a WooPayments renewal' );
		$this->assertNull( $result['flag'], 'auto renewal was switched on for a WooPayments subscription' );
	}

	/**
	 * Cloning a WooPayments order on its own, as pro's early renewal does, does not
	 * copy its `_stripe_customer_id` either.
	 */
	public function test_woopayments_order_is_not_cloned(): void {
		$this->assertSame( [], self::scenario( 'woopayments' )['cloned'], 'Stripe ids were cloned onto a WooPayments renewal' );
	}

	/**
	 * Cloning a WooCommerce Stripe order on its own copies its ids.
	 */
	public function test_stripe_sepa_debit_order_is_cloned(): void {
		$this->assertSame(
			[
				'_stripe_customer_id' => 'cus_1',
				'_stripe_source_id'   => 'pm_1',
			],
			self::scenario( 'stripe_sepa_debit' )['cloned']
		);
	}

	/**
	 * A WooCommerce Stripe method outside the supported list is still Stripe.
	 */
	public function test_stripe_sepa_debit_renewal_is_charged(): void {
		$result = self::scenario( 'stripe_sepa_debit' );

		$this->assertTrue( $result['charged'] );
		$this->assertSame(
			[
				'_stripe_customer_id' => 'cus_1',
				'_stripe_source_id'   => 'pm_1',
			],
			$result['written']
		);
		$this->assertSame( 'stripe_sepa_debit', $result['method'] );
	}

	/**
	 * A `stripe_*` method without Stripe ids is not charged.
	 */
	public function test_stripe_method_without_ids_is_not_charged(): void {
		$this->assertFalse( self::scenario( 'stripe_prefix_no_meta' )['charged'] );
	}

	/**
	 * A one-time Stripe method cannot be charged off-session, so its renewal is
	 * left for the customer to pay, and no ids are copied to it.
	 */
	public function test_one_time_stripe_method_is_not_charged(): void {
		$result = self::scenario( 'one_time_method' );

		$this->assertFalse( $result['charged'] );
		$this->assertSame( [], $result['written'] );
	}

	/**
	 * The customer turning auto renewal off keeps the renewal uncharged.
	 */
	public function test_flag_off_is_not_charged(): void {
		$result = self::scenario( 'flag_off' );

		$this->assertFalse( $result['charged'] );
		$this->assertSame( '0', $result['flag'] );
	}

	/**
	 * A flag never written follows automatic renewal, and the renewal is charged.
	 */
	public function test_missing_flag_with_automatic_renewal_is_charged(): void {
		$this->assertTrue( self::scenario( 'missing_flag_auto' )['charged'] );
	}

	/**
	 * A flag never written follows manual renewal, and the renewal is not charged.
	 */
	public function test_missing_flag_with_manual_renewal_is_not_charged(): void {
		$this->assertFalse( self::scenario( 'missing_flag_manual' )['charged'] );
	}

	/**
	 * A saved card the customer made default is charged instead of the card on
	 * the last paid order.
	 */
	public function test_renewal_charges_the_default_saved_card(): void {
		$result = self::scenario( 'default_card' );

		$this->assertTrue( $result['charged'] );
		$this->assertSame( 'pm_2', $result['written']['_stripe_source_id'] );
		$this->assertSame( 'cus_1', $result['written']['_stripe_customer_id'] );
		$this->assertSame( 'stripe', $result['method'] );
	}

	/**
	 * A default card Stripe does not show on the order's customer is never
	 * charged: the renewal keeps the order's own card.
	 *
	 * @dataProvider kept_source_scenarios
	 *
	 * @param string $name Scenario.
	 */
	public function test_renewal_keeps_the_order_card( string $name ): void {
		$result = self::scenario( $name );

		$this->assertTrue( $result['charged'] );
		$this->assertSame( 'pm_1', $result['written']['_stripe_source_id'] );
	}

	/**
	 * Scenarios where the order's own card stays.
	 *
	 * @return array
	 */
	public static function kept_source_scenarios(): array {
		return [
			'default card on another Stripe customer' => [ 'default_card_other_customer' ],
			'default card no longer on Stripe'        => [ 'default_card_detached' ],
			'default token for another gateway'       => [ 'default_other_gateway' ],
			'default is already the order card'       => [ 'default_is_order_card' ],
			'no default card'                         => [ 'no_default_card' ],
		];
	}

	/**
	 * Stripe is asked only when there is another default card to check.
	 */
	public function test_stripe_is_asked_only_for_a_different_card(): void {
		$this->assertSame( [ 'payment_methods/pm_2' ], self::scenario( 'default_card' )['stripe_calls'] );
		$this->assertSame( [], self::scenario( 'default_is_order_card' )['stripe_calls'] );
		$this->assertSame( [], self::scenario( 'default_other_gateway' )['stripe_calls'] );
	}
}
