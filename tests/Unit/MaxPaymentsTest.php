<?php
/**
 * Tests for a subscription's split-payment count.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The payment count caps only split payments. A count left on a recurring
 * product, such as one saved while it was a split payment, must not end the
 * subscription after that many payments.
 */
class MaxPaymentsTest extends TestCase {

	/**
	 * A classic subscription to product 20, variation 21.
	 */
	protected function setUp(): void {
		$GLOBALS['wc_orders']    = [];
		$GLOBALS['wp_post_meta'] = [
			10 => [
				'_subscrpt_product_id'   => 20,
				'_subscrpt_variation_id' => 21,
			],
		];
	}

	/**
	 * Drop the database stub a test installed.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * A recurring variation with a leftover count has no limit.
	 */
	public function test_recurring_variation_with_count_has_no_limit(): void {
		$GLOBALS['wp_post_meta'][21] = [
			'_subscrpt_payment_type'   => 'recurring',
			'_subscrpt_max_no_payment' => '2',
		];

		$this->assertSame( '', subscrpt_get_max_payments( 10 ) );
		$this->assertFalse( subscrpt_is_max_payments_reached( 10 ) );
		$this->assertSame( 'unlimited', subscrpt_get_remaining_payments( 10 ) );
	}

	/**
	 * A recurring product with a leftover count has no limit.
	 */
	public function test_recurring_product_with_count_has_no_limit(): void {
		unset( $GLOBALS['wp_post_meta'][10]['_subscrpt_variation_id'] );
		$GLOBALS['wp_post_meta'][20] = [
			'_subscrpt_payment_type'   => 'recurring',
			'_subscrpt_max_no_payment' => '2',
		];

		$this->assertSame( '', subscrpt_get_max_payments( 10 ) );
	}

	/**
	 * A product with no payment type is recurring, so its count does not apply.
	 */
	public function test_missing_payment_type_has_no_limit(): void {
		$GLOBALS['wp_post_meta'][21] = [ '_subscrpt_max_no_payment' => '2' ];

		$this->assertSame( '', subscrpt_get_max_payments( 10 ) );
	}

	/**
	 * A split-payment variation keeps its count.
	 */
	public function test_split_payment_variation_keeps_count(): void {
		$GLOBALS['wp_post_meta'][21] = [
			'_subscrpt_payment_type'   => 'split_payment',
			'_subscrpt_max_no_payment' => '3',
		];

		$this->assertSame( '3', subscrpt_get_max_payments( 10 ) );
	}

	/**
	 * A variation saved as recurring stays recurring under a split-payment parent,
	 * and does not take the parent's count.
	 */
	public function test_recurring_variation_under_split_parent_has_no_limit(): void {
		$GLOBALS['wp_post_meta'][20] = [
			'_subscrpt_payment_type'   => 'split_payment',
			'_subscrpt_max_no_payment' => '3',
		];
		$GLOBALS['wp_post_meta'][21] = [
			'_subscrpt_payment_type'   => 'recurring',
			'_subscrpt_max_no_payment' => '0',
		];

		$this->assertSame( 'recurring', subscrpt_get_payment_type( 10 ) );
		$this->assertSame( '', subscrpt_get_max_payments( 10 ) );
		$this->assertFalse( subscrpt_is_max_payments_reached( 10 ) );
	}

	/**
	 * A variation with its own payment type reads only its own count, never the parent's.
	 */
	public function test_typed_variation_does_not_read_parent_count(): void {
		$GLOBALS['wp_post_meta'][20] = [
			'_subscrpt_payment_type'   => 'split_payment',
			'_subscrpt_max_no_payment' => '5',
		];
		$GLOBALS['wp_post_meta'][21] = [ '_subscrpt_payment_type' => 'split_payment' ];

		$this->assertSame( '', subscrpt_get_max_payments( 10 ) );
	}

	/**
	 * A variation with no payment type of its own still follows its parent.
	 */
	public function test_untyped_variation_follows_parent(): void {
		$GLOBALS['wp_post_meta'][20] = [
			'_subscrpt_payment_type'   => 'split_payment',
			'_subscrpt_max_no_payment' => '5',
		];

		$this->assertSame( 'split_payment', subscrpt_get_payment_type( 10 ) );
		$this->assertSame( '5', subscrpt_get_max_payments( 10 ) );
	}

	/**
	 * A split payment still reaches its cap once its last instalment is paid.
	 */
	public function test_split_payment_reaches_its_cap(): void {
		$GLOBALS['wp_post_meta'][21] = [
			'_subscrpt_payment_type'   => 'split_payment',
			'_subscrpt_max_no_payment' => '3',
		];

		// Completion already recorded: this checks the cap, not the status change.
		$GLOBALS['wp_post_meta'][10]['_subscrpt_split_payment_completed_fired'] = true;

		$this->pay( 2 );
		$this->assertFalse( subscrpt_is_max_payments_reached( 10 ) );
		$this->assertSame( 1, subscrpt_get_remaining_payments( 10 ) );

		$this->pay( 3 );
		$this->assertTrue( subscrpt_is_max_payments_reached( 10 ) );
		$this->assertSame( 0, subscrpt_get_remaining_payments( 10 ) );
	}

	/**
	 * A recurring product with a billing length ends after that many payments,
	 * whatever split-payment count is left beside it.
	 */
	public function test_recurring_product_ends_after_billing_length(): void {
		unset( $GLOBALS['wp_post_meta'][10]['_subscrpt_variation_id'] );
		$GLOBALS['wp_post_meta'][20] = [
			'_subscrpt_payment_type'   => 'recurring',
			'_subscrpt_max_no_payment' => '2',
			'_subscrpt_billing_length' => '4',
		];
		$GLOBALS['wp_post_meta'][10]['_subscrpt_split_payment_completed_fired'] = true;

		$this->assertSame( '4', subscrpt_get_billing_length( 10 ) );
		$this->assertSame( '4', subscrpt_get_max_payments( 10 ) );

		$this->pay( 3 );
		$this->assertFalse( subscrpt_is_max_payments_reached( 10 ) );

		$this->pay( 4 );
		$this->assertTrue( subscrpt_is_max_payments_reached( 10 ) );
	}

	/**
	 * An untyped variation follows its parent's billing length.
	 */
	public function test_untyped_variation_follows_parent_billing_length(): void {
		$GLOBALS['wp_post_meta'][20] = [
			'_subscrpt_payment_type'   => 'recurring',
			'_subscrpt_billing_length' => '6',
		];

		$this->assertSame( '6', subscrpt_get_max_payments( 10 ) );
	}

	/**
	 * A typed variation does not take its parent's billing length.
	 */
	public function test_typed_variation_does_not_read_parent_billing_length(): void {
		$GLOBALS['wp_post_meta'][20] = [
			'_subscrpt_payment_type'   => 'recurring',
			'_subscrpt_billing_length' => '6',
		];
		$GLOBALS['wp_post_meta'][21] = [ '_subscrpt_payment_type' => 'recurring' ];

		$this->assertSame( '', subscrpt_get_max_payments( 10 ) );
	}

	/**
	 * A split payment ends after its payment count, not a billing length.
	 */
	public function test_split_payment_ignores_billing_length(): void {
		$GLOBALS['wp_post_meta'][21] = [
			'_subscrpt_payment_type'   => 'split_payment',
			'_subscrpt_max_no_payment' => '3',
			'_subscrpt_billing_length' => '9',
		];

		$this->assertSame( '3', subscrpt_get_max_payments( 10 ) );
	}

	/**
	 * Record paid orders against subscription 10: the first is the sign-up, the rest renewals.
	 *
	 * @param int $count Paid orders.
	 */
	private function pay( int $count ): void {
		$GLOBALS['wc_orders'] = [];
		$relations            = [];

		for ( $i = 1; $i <= $count; $i++ ) {
			$GLOBALS['wc_orders'][ 100 + $i ] = new class() {
				/**
				 * Paid.
				 *
				 * @return bool
				 */
				public function is_paid() {
					return true;
				}

				/**
				 * Order status.
				 *
				 * @return string
				 */
				public function get_status() {
					return 'completed';
				}
			};

			$relations[] = (object) [
				'subscription_id' => 10,
				'order_id'        => 100 + $i,
				'type'            => 1 === $i ? 'new' : 'renew',
			];
		}

		$GLOBALS['wpdb'] = new class( $relations ) {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $prefix = 'wp_';

			/**
			 * Relation rows.
			 *
			 * @var array
			 */
			private $relations;

			/**
			 * Keep the relation rows.
			 *
			 * @param array $relations Relation rows.
			 */
			public function __construct( array $relations ) {
				$this->relations = $relations;
			}

			/**
			 * Pass the query through.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Arguments.
			 *
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				return $query;
			}

			/**
			 * Every relation row of subscription 10.
			 *
			 * @param string $query Query.
			 *
			 * @return array
			 */
			public function get_results( $query ) {
				return $this->relations;
			}
		};
	}

	/**
	 * A split-payment plan subscription keeps the count stored on it.
	 */
	public function test_split_payment_plan_keeps_count(): void {
		$GLOBALS['wp_post_meta'][10] += [
			'_subscrpt_plan_id'        => 5,
			'_subscrpt_payment_type'   => 'split_payment',
			'_subscrpt_max_no_payment' => '4',
		];

		$this->assertSame( '4', subscrpt_get_max_payments( 10 ) );
	}
}
