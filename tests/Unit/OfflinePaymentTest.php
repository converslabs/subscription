<?php
/**
 * Tests for orders whose offline payment is still to be confirmed.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SpringDevs\Subscription\Illuminate\Helper;
use SpringDevs\Subscription\Illuminate\Order;

/**
 * An offline order that is processing waits for its payment; a completed one does not.
 */
class OfflinePaymentTest extends TestCase {

	/**
	 * Start with no hooks, orders or relations.
	 */
	protected function setUp(): void {
		$GLOBALS['wp_filter_returns'] = [];
		$GLOBALS['applied_filters']   = [];
		$GLOBALS['wc_orders']         = [];
	}

	/**
	 * Leave no filter behind for other tests.
	 */
	protected function tearDown(): void {
		$GLOBALS['wp_filter_returns'] = [];
	}

	/**
	 * An order with a status, payment method and total.
	 *
	 * @param string $status Order status.
	 * @param string $method Payment method.
	 * @param string $total  Order total.
	 *
	 * @return object
	 */
	private function order( string $status, string $method, string $total = '10.00' ) {
		return new class( $status, $method, $total ) {
			/**
			 * Status, payment method and total.
			 *
			 * @var string[]
			 */
			private $data;

			/**
			 * Remember the order's data.
			 *
			 * @param string ...$data Status, payment method and total.
			 */
			public function __construct( string ...$data ) {
				$this->data = $data;
			}

			/**
			 * Order status.
			 *
			 * @return string
			 */
			public function get_status() {
				return $this->data[0];
			}

			/**
			 * Payment method.
			 *
			 * @return string
			 */
			public function get_payment_method() {
				return $this->data[1];
			}

			/**
			 * Order total.
			 *
			 * @return string
			 */
			public function get_total() {
				return $this->data[2];
			}
		};
	}

	/**
	 * The subscription status an order's status maps to, before the filter.
	 *
	 * @param object $order Order.
	 *
	 * @return string
	 */
	private function mapped_status( $order ): string {
		$GLOBALS['wc_orders'][7] = $order;
		$GLOBALS['wpdb']         = new class() {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $prefix = 'wp_';

			/**
			 * No query is run.
			 *
			 * @param string $query Query.
			 *
			 * @return string
			 */
			public function prepare( $query ) {
				return $query;
			}

			/**
			 * No subscriptions are linked; only the mapping is under test.
			 *
			 * @return array
			 */
			public function get_results() {
				return [];
			}
		};

		( new ReflectionClass( Order::class ) )->newInstanceWithoutConstructor()->order_status_changed( 7 );

		return end( $GLOBALS['applied_filters']['subscript_order_status_to_post_status'] )[0];
	}

	/**
	 * Cash on delivery is processing from checkout, before it is paid.
	 */
	public function test_processing_cod_order_is_pending(): void {
		$this->assertSame( 'pending', $this->mapped_status( $this->order( 'processing', 'cod' ) ) );
	}

	/**
	 * Bank transfer and cheque wait on hold; a store moves them to processing once paid.
	 */
	public function test_bank_transfer_and_cheque_activate_when_processing(): void {
		foreach ( [ 'bacs', 'cheque' ] as $method ) {
			$this->assertSame( 'pending', $this->mapped_status( $this->order( 'on-hold', $method ) ), $method );
			$this->assertSame( 'active', $this->mapped_status( $this->order( 'processing', $method ) ), $method );
		}
	}

	/**
	 * Completing the order activates.
	 */
	public function test_completed_offline_order_is_active(): void {
		$this->assertSame( 'active', $this->mapped_status( $this->order( 'completed', 'cod' ) ) );
	}

	/**
	 * A gateway order is paid when it is processing.
	 */
	public function test_processing_gateway_order_is_active(): void {
		foreach ( [ 'stripe', 'wp_subscription_paypal', '' ] as $method ) {
			$this->assertSame( 'active', $this->mapped_status( $this->order( 'processing', $method ) ), $method );
		}
	}

	/**
	 * Nothing to pay, nothing to wait for.
	 */
	public function test_free_order_is_active(): void {
		$this->assertSame( 'active', $this->mapped_status( $this->order( 'processing', 'cod', '0.00' ) ) );
	}

	/**
	 * A store can change which methods wait.
	 */
	public function test_methods_are_filterable(): void {
		$GLOBALS['wp_filter_returns']['subscrpt_offline_payment_methods'] = [ 'invoice' ];

		$this->assertTrue( Helper::is_awaiting_offline_payment( $this->order( 'processing', 'invoice' ) ) );
		$this->assertFalse( Helper::is_awaiting_offline_payment( $this->order( 'processing', 'cod' ) ) );
	}
}
