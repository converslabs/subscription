<?php
/**
 * Tests for counting the payments made on a subscription.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Only orders that were paid count as installments.
 */
class PaymentCountTest extends TestCase {

	/**
	 * Subscription id used throughout.
	 */
	const SUB_ID = 10;

	/**
	 * Start with no orders and no relations.
	 */
	protected function setUp(): void {
		$GLOBALS['wc_orders'] = [];

		$GLOBALS['wpdb'] = new class() {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $prefix = 'wp_';

			/**
			 * Relation rows by subscription id.
			 *
			 * @var array
			 */
			public $relations = [];

			/**
			 * Keep the arguments, so get_results() can read the subscription id.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Arguments.
			 *
			 * @return array
			 */
			public function prepare( $query, ...$args ) {
				return $args;
			}

			/**
			 * The relation rows of the subscription in the prepared arguments.
			 *
			 * @param array $prepared Prepared arguments: table, subscription id.
			 *
			 * @return array
			 */
			public function get_results( $prepared ) {
				return $this->relations[ (int) $prepared[1] ] ?? [];
			}
		};
	}

	/**
	 * Add an order in a status and link it to the subscription.
	 *
	 * @param int    $order_id Order id.
	 * @param string $status   Order status.
	 * @param string $type     Relation type.
	 * @param string $method   Payment method.
	 */
	private function order( int $order_id, string $status, string $type = 'renew', string $method = 'stripe' ): void {
		$GLOBALS['wc_orders'][ $order_id ] = new class( $status, $method ) {
			/**
			 * Order status.
			 *
			 * @var string
			 */
			private $status;

			/**
			 * Payment method.
			 *
			 * @var string
			 */
			private $method;

			/**
			 * Remember the status and payment method.
			 *
			 * @param string $status Order status.
			 * @param string $method Payment method.
			 */
			public function __construct( string $status, string $method ) {
				$this->status = $status;
				$this->method = $method;
			}

			/**
			 * Payment method.
			 *
			 * @return string
			 */
			public function get_payment_method() {
				return $this->method;
			}

			/**
			 * Order total.
			 *
			 * @return string
			 */
			public function get_total() {
				return '10.00';
			}

			/**
			 * WooCommerce's default paid statuses.
			 *
			 * @return bool
			 */
			public function is_paid() {
				return in_array( $this->status, [ 'processing', 'completed' ], true );
			}

			/**
			 * Order status.
			 *
			 * @return string
			 */
			public function get_status() {
				return $this->status;
			}
		};

		$GLOBALS['wpdb']->relations[ self::SUB_ID ][] = (object) [
			'subscription_id' => self::SUB_ID,
			'order_id'        => $order_id,
			'type'            => $type,
		];
	}

	/**
	 * An order still awaiting payment is not an installment.
	 */
	public function test_on_hold_order_is_not_counted(): void {
		$this->order( 1, 'completed', 'new' );
		$this->order( 2, 'on-hold' );

		$this->assertSame( 1, subscrpt_count_payments_made( self::SUB_ID ) );
		$this->assertSame( 1, subscrpt_count_all_payment_attempts( self::SUB_ID )['successful'] );
	}

	/**
	 * Paid orders of every payment type count.
	 */
	public function test_paid_orders_are_counted(): void {
		$this->order( 1, 'completed', 'new' );
		$this->order( 2, 'processing', 'renew' );
		$this->order( 3, 'completed', 'early-renew' );

		$this->assertSame( 3, subscrpt_count_payments_made( self::SUB_ID ) );
	}

	/**
	 * An offline order counts once it is completed, not while it is processing.
	 */
	public function test_offline_order_counts_once_completed(): void {
		$this->order( 1, 'completed', 'new', 'cod' );
		$this->order( 2, 'processing', 'renew', 'cod' );

		$this->assertSame( 1, subscrpt_count_payments_made( self::SUB_ID ) );
		$this->assertSame( 1, subscrpt_count_all_payment_attempts( self::SUB_ID )['total'] );
	}

	/**
	 * Failed and cancelled orders are attempts, not payments.
	 */
	public function test_failed_orders_are_attempts_only(): void {
		$this->order( 1, 'completed', 'new' );
		$this->order( 2, 'failed' );
		$this->order( 3, 'cancelled' );
		$this->order( 4, 'on-hold' );

		$this->assertSame(
			[
				'successful' => 1,
				'failed'     => 2,
			],
			array_intersect_key( subscrpt_count_all_payment_attempts( self::SUB_ID ), array_flip( [ 'successful', 'failed' ] ) )
		);
	}
}
