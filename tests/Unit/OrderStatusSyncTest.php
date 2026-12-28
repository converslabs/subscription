<?php
/**
 * Tests for which order status changes reach the subscription.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SpringDevs\Subscription\Illuminate\Order;

/**
 * A failed renewal, or an unpaid order the subscription moved on from, keeps the subscription's status.
 */
class OrderStatusSyncTest extends TestCase {

	/**
	 * Subscription id used throughout, renewing from order 500.
	 */
	const SUB_ID = 51;

	/**
	 * The subscription's current order is 500.
	 */
	protected function setUp(): void {
		$GLOBALS['wp_post_meta'] = [];
		update_post_meta( self::SUB_ID, '_subscrpt_order_id', '500' );
	}

	/**
	 * Whether an order in a status leaves the subscription alone.
	 *
	 * @param int    $order_id Order id.
	 * @param string $status   Order status.
	 * @param string $type     Relation type.
	 * @param string $method   Payment method.
	 *
	 * @return bool
	 */
	private function keeps( $order_id, $status, $type, $method = 'stripe' ) {
		$order = new class( $order_id, $status, $method ) {
			/**
			 * Order id.
			 *
			 * @var int
			 */
			private $id;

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
			 * Set the id, status and payment method.
			 *
			 * @param int    $id     Order id.
			 * @param string $status Order status.
			 * @param string $method Payment method.
			 */
			public function __construct( $id, $status, $method ) {
				$this->id     = $id;
				$this->status = $status;
				$this->method = $method;
			}

			/**
			 * Order status.
			 *
			 * @return string
			 */
			public function get_status() {
				return $this->status;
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
			 * Order id.
			 *
			 * @return int
			 */
			public function get_id() {
				return $this->id;
			}

			/**
			 * Whether the order is in one of the statuses.
			 *
			 * @param string|string[] $status Status or statuses.
			 *
			 * @return bool
			 */
			public function has_status( $status ) {
				return in_array( $this->status, (array) $status, true );
			}
		};

		$class  = new ReflectionClass( Order::class );
		$method = $class->getMethod( 'keeps_subscription_status' );

		return $method->invoke(
			$class->newInstanceWithoutConstructor(),
			$order,
			(object) [
				'subscription_id' => self::SUB_ID,
				'type'            => $type,
			]
		);
	}

	/**
	 * A failed renewal is a missed payment, not a cancellation.
	 */
	public function test_failed_renewal_keeps_the_status(): void {
		$this->assertTrue( $this->keeps( 500, 'failed', 'renew' ) );
	}

	/**
	 * A cash on delivery renewal changes nothing until it is completed.
	 */
	public function test_unpaid_offline_renewal_keeps_the_status(): void {
		$this->assertTrue( $this->keeps( 500, 'processing', 'renew', 'cod' ) );
		$this->assertFalse( $this->keeps( 500, 'completed', 'renew', 'cod' ) );
		$this->assertFalse( $this->keeps( 500, 'processing', 'renew', 'bacs' ) );
		$this->assertFalse( $this->keeps( 500, 'processing', 'new', 'cod' ) );
	}

	/**
	 * A first order that fails still ends its subscription.
	 */
	public function test_failed_first_order_does_not(): void {
		$this->assertFalse( $this->keeps( 500, 'failed', 'new' ) );
	}

	/**
	 * Cancelling the current renewal order still cancels.
	 */
	public function test_cancelled_current_order_does_not(): void {
		$this->assertFalse( $this->keeps( 500, 'cancelled', 'renew' ) );
	}

	/**
	 * An older unpaid order says nothing about the subscription.
	 */
	public function test_older_unpaid_order_keeps_the_status(): void {
		foreach ( [ 'pending', 'on-hold', 'failed', 'cancelled' ] as $status ) {
			$this->assertTrue( $this->keeps( 499, $status, 'renew' ), $status );
		}
	}

	/**
	 * Paying or refunding an older order still reaches the subscription.
	 */
	public function test_older_paid_or_refunded_order_does_not(): void {
		foreach ( [ 'processing', 'completed', 'refunded' ] as $status ) {
			$this->assertFalse( $this->keeps( 499, $status, 'renew' ), $status );
		}
	}

	/**
	 * Without a recorded current order, every order counts.
	 */
	public function test_missing_current_order_does_not(): void {
		$GLOBALS['wp_post_meta'] = [];

		$this->assertFalse( $this->keeps( 499, 'cancelled', 'renew' ) );
	}
}
