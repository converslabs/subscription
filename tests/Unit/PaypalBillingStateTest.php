<?php
/**
 * Tests that a subscription and its PayPal agreement stay in step.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}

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

	if ( ! class_exists( 'WC_Order' ) ) {
		/**
		 * An order, as much as the gateway reads.
		 */
		class WC_Order {}
	}

	if ( ! function_exists( 'get_post_status' ) ) {
		function get_post_status( $post_id ) {
			$post = $GLOBALS['wp_posts'][ (int) $post_id ] ?? null;
			return $post ? $post->post_status : false;
		}
	}

	if ( ! function_exists( 'wp_insert_comment' ) ) {
		function wp_insert_comment( $data ) {
			$GLOBALS['wp_comments'][] = $data;
			return count( $GLOBALS['wp_comments'] );
		}
	}

	if ( ! function_exists( 'update_comment_meta' ) ) {
		function update_comment_meta( $comment_id, $key, $value ) {
			return true;
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ) {
			return false;
		}
	}

	if ( ! function_exists( 'wp_remote_post' ) ) {
		function wp_remote_post( $url, $args = [] ) {
			if ( false !== strpos( $url, '/oauth2/token' ) ) {
				return [
					'code' => 200,
					'body' => '{"access_token":"token"}',
				];
			}

			$GLOBALS['paypal_calls'][] = basename( dirname( $url ) ) . ' ' . basename( $url );
			return [
				'code' => $GLOBALS['paypal_code'],
				'body' => '',
			];
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
		function wp_remote_retrieve_body( $response ) {
			return $response['body'] ?? '';
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
		function wp_remote_retrieve_response_code( $response ) {
			return $response['code'] ?? '';
		}
	}
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Illuminate\Gateways\Paypal\Paypal;
	use SpringDevs\Subscription\Illuminate\Order;

	/**
	 * Cancelling stops PayPal billing, a billed subscription is not expired, and a paid renewal moves the date once.
	 */
	class PaypalBillingStateTest extends TestCase {

		const SUB_ID    = 77;
		const AGREEMENT = 'I-AGREEMENT1';
		const STATUS    = '_wp_subs_paypal_live_paypal_subs_status';

		/**
		 * An active subscription, due an hour ago, on its first PayPal order.
		 */
		protected function setUp(): void {
			$GLOBALS['wp_post_meta'] = [
				self::SUB_ID => [
					'_subscrpt_order_id'  => 500,
					'_subscrpt_next_date' => time() - 3600,
				],
			];
			$GLOBALS['wc_orders']    = [ 500 => $this->order( 500, 'wp_subscription_paypal', self::AGREEMENT ) ];
			$GLOBALS['paypal_calls'] = [];
			$GLOBALS['paypal_code']  = 204;
			$GLOBALS['wp_comments']  = [];
			$GLOBALS['order_notes']  = [];
			$this->set_status( 'active' );

			$GLOBALS['wpdb'] = new class() {
				/**
				 * Table prefix.
				 *
				 * @var string
				 */
				public $prefix = 'wp_';

				/**
				 * Pass the arguments through.
				 *
				 * @param string $query Query.
				 * @param array  $args  Arguments.
				 *
				 * @return array
				 */
				public function prepare( $query, $args ) {
					return $args;
				}

				/**
				 * Every order belongs to the subscription, newest first.
				 *
				 * @return array
				 */
				public function get_results() {
					$ids = array_keys( $GLOBALS['wc_orders'] );
					rsort( $ids );
					return array_map(
						static function ( $id ) {
							return (object) [ 'order_id' => $id ];
						},
						$ids
					);
				}
			};
		}

		/**
		 * Set the subscription's status.
		 *
		 * @param string $status Post status.
		 */
		private function set_status( string $status ): void {
			$GLOBALS['wp_posts'][ self::SUB_ID ] = (object) [ 'post_status' => $status ];
		}

		/**
		 * An order.
		 *
		 * @param int    $id        Order id.
		 * @param string $method    Payment method.
		 * @param string $agreement PayPal subscription id on the order.
		 * @param string $status    Order status.
		 *
		 * @return \WC_Order
		 */
		private function order( int $id, string $method, string $agreement = '', string $status = 'completed' ) {
			$order = $this->getMockBuilder( \WC_Order::class )
				->disableOriginalConstructor()
				->addMethods( [ 'get_id', 'get_payment_method', 'get_meta', 'is_paid', 'add_order_note' ] )
				->getMock();
			$order->method( 'get_id' )->willReturn( $id );
			$order->method( 'get_payment_method' )->willReturn( $method );
			$order->method( 'is_paid' )->willReturn( in_array( $status, [ 'processing', 'completed' ], true ) );
			$order->method( 'add_order_note' )->willReturnCallback(
				static function ( $note ) {
					$GLOBALS['order_notes'][] = $note;
				}
			);
			$order->method( 'get_meta' )->willReturnCallback(
				static function ( $key ) use ( $agreement ) {
					return '_wp_subs_paypal_live_subscription_id' === $key ? $agreement : '';
				}
			);
			return $order;
		}

		/**
		 * The gateway, with PayPal reporting a status for the agreement.
		 *
		 * @param string $remote_status PayPal status.
		 *
		 * @return Paypal
		 */
		private function gateway( string $remote_status = 'ACTIVE' ): Paypal {
			$gateway = $this->getMockBuilder( Paypal::class )
				->disableOriginalConstructor()
				->onlyMethods( [ 'get_paypal_subscription' ] )
				->getMock();
			$gateway->method( 'get_paypal_subscription' )->willReturn( (object) [ 'status' => $remote_status ] );
			$gateway->id = 'wp_subscription_paypal';
			return $gateway;
		}

		/**
		 * PayPal status recorded on the subscription.
		 */
		private function recorded(): string {
			return (string) get_post_meta( self::SUB_ID, self::STATUS, true );
		}

		/**
		 * A due subscription PayPal bills is held, also when its status was never recorded.
		 */
		public function test_holds_a_billed_subscription(): void {
			$this->assertFalse( $this->gateway()->maybe_hold_expiry( true, self::SUB_ID ) );

			update_post_meta( self::SUB_ID, self::STATUS, 'active' );
			$this->assertFalse( $this->gateway()->maybe_hold_expiry( true, self::SUB_ID ) );
		}

		/**
		 * It is not held once PayPal stopped, after the grace, or without an agreement.
		 */
		public function test_does_not_hold_what_paypal_does_not_bill(): void {
			foreach ( [ 'suspended', 'cancelled', 'expired' ] as $status ) {
				update_post_meta( self::SUB_ID, self::STATUS, $status );
				$this->assertTrue( $this->gateway()->maybe_hold_expiry( true, self::SUB_ID ), $status );
			}

			update_post_meta( self::SUB_ID, self::STATUS, 'active' );
			update_post_meta( self::SUB_ID, '_subscrpt_next_date', time() - 4 * DAY_IN_SECONDS );
			$this->assertTrue( $this->gateway()->maybe_hold_expiry( true, self::SUB_ID ) );

			update_post_meta( self::SUB_ID, '_subscrpt_next_date', time() - 3600 );
			$GLOBALS['wc_orders'][500] = $this->order( 500, 'stripe' );
			$this->assertTrue( $this->gateway()->maybe_hold_expiry( true, self::SUB_ID ) );
		}

		/**
		 * Cancelling reaches PayPal when the current renewal order has no payment method.
		 */
		public function test_cancels_through_an_older_order(): void {
			$GLOBALS['wc_orders'][501] = $this->order( 501, '' );
			update_post_meta( self::SUB_ID, '_subscrpt_order_id', 501 );

			$this->gateway()->handle_subscription_cancellation( self::SUB_ID );

			$this->assertSame( [ self::AGREEMENT . ' cancel' ], $GLOBALS['paypal_calls'] );
			$this->assertSame( 'cancelled', $this->recorded() );
		}

		/**
		 * A customer who has since paid with another gateway is left alone.
		 */
		public function test_ignores_the_agreement_after_a_move_to_another_gateway(): void {
			$GLOBALS['wc_orders'][501] = $this->order( 501, 'stripe' );
			update_post_meta( self::SUB_ID, '_subscrpt_order_id', 501 );

			$this->gateway()->handle_subscription_cancellation( self::SUB_ID );

			$this->assertSame( [], $GLOBALS['paypal_calls'] );
		}

		/**
		 * An agreement from an abandoned checkout does not hide the one that bills.
		 */
		public function test_prefers_the_agreement_of_a_paid_order(): void {
			$GLOBALS['wc_orders'][501] = $this->order( 501, 'wp_subscription_paypal', 'I-ABANDONED', 'pending' );
			update_post_meta( self::SUB_ID, '_subscrpt_order_id', 501 );

			$this->gateway()->handle_subscription_cancellation( self::SUB_ID );

			$this->assertSame( [ self::AGREEMENT . ' cancel' ], $GLOBALS['paypal_calls'] );
		}

		/**
		 * A call PayPal did not confirm is not recorded as done, and the store is told.
		 */
		public function test_unconfirmed_cancellation_is_not_recorded(): void {
			$GLOBALS['paypal_code'] = 503;

			$this->gateway()->handle_subscription_cancellation( self::SUB_ID );

			$this->assertSame( '', $this->recorded() );
			$this->assertStringContainsString( self::AGREEMENT, $GLOBALS['wp_comments'][0]['comment_content'] );
			$this->assertCount( 1, $GLOBALS['order_notes'] );
		}

		/**
		 * A pending cancellation pauses billing once.
		 */
		public function test_pending_cancellation_suspends_once(): void {
			$this->set_status( 'pe_cancelled' );

			$this->gateway()->suspend_on_pending_cancellation( self::SUB_ID );
			$this->gateway()->suspend_on_pending_cancellation( self::SUB_ID );

			$this->assertSame( [ self::AGREEMENT . ' suspend' ], $GLOBALS['paypal_calls'] );
			$this->assertSame( 'suspended', $this->recorded() );
		}

		/**
		 * A cancellation that became final at once is not suspended after it.
		 */
		public function test_final_cancellation_is_not_suspended(): void {
			$this->set_status( 'cancelled' );

			$this->gateway()->suspend_on_pending_cancellation( self::SUB_ID );

			$this->assertSame( [], $GLOBALS['paypal_calls'] );
		}

		/**
		 * Resuming starts a suspended agreement again, whatever was recorded.
		 */
		public function test_resume_activates_a_suspended_agreement(): void {
			$this->gateway( 'SUSPENDED' )->activate_on_resume( self::SUB_ID );

			$this->assertSame( [ self::AGREEMENT . ' activate' ], $GLOBALS['paypal_calls'] );
			$this->assertSame( 'active', $this->recorded() );
		}

		/**
		 * An agreement PayPal ended cannot be restarted, so the store is told.
		 */
		public function test_resume_reports_an_ended_agreement(): void {
			$this->gateway( 'CANCELLED' )->activate_on_resume( self::SUB_ID );

			$this->assertSame( [], $GLOBALS['paypal_calls'] );
			$this->assertSame( 'cancelled', $this->recorded() );
			$this->assertCount( 1, $GLOBALS['wp_comments'] );
		}

		/**
		 * How often an order moves the date of a subscription that is already active.
		 *
		 * @param object $order  Order.
		 * @param string $type   Relation type.
		 * @param string $target Status the order gives the subscription.
		 *
		 * @return int
		 */
		private function date_moves( $order, string $type = 'renew', string $target = 'active' ): int {
			$handler = $this->getMockBuilder( Order::class )
				->disableOriginalConstructor()
				->onlyMethods( [ 'generate_dates_for_subscription' ] )
				->getMock();

			$moves = 0;
			$handler->method( 'generate_dates_for_subscription' )->willReturnCallback(
				static function ( $subscription_id ) use ( &$moves, $order ) {
					++$moves;
					update_post_meta( $subscription_id, '_subscrpt_next_date_set_by_order', $order->get_id() );
				}
			);

			$renew = new \ReflectionMethod( Order::class, 'renew_active_subscription' );
			$renew->setAccessible( true );
			$history = (object) [
				'subscription_id' => self::SUB_ID,
				'type'            => $type,
			];
			$renew->invoke( $handler, $order, $history, $target );
			$renew->invoke( $handler, $order, $history, $target );

			return $moves;
		}

		/**
		 * A paid renewal moves the date once, however often its status changes.
		 */
		public function test_paid_renewal_moves_the_date_once(): void {
			$this->assertSame( 1, $this->date_moves( $GLOBALS['wc_orders'][500] ) );
		}

		/**
		 * Nothing else moves it.
		 */
		public function test_other_orders_do_not_move_the_date(): void {
			$this->assertSame( 0, $this->date_moves( $this->order( 499, 'stripe' ) ), 'older order' );
			$this->assertSame( 0, $this->date_moves( $this->order( 500, 'stripe', '', 'pending' ) ), 'unpaid order' );
			$this->assertSame( 0, $this->date_moves( $GLOBALS['wc_orders'][500], 'new' ), 'first order' );
			$this->assertSame( 0, $this->date_moves( $GLOBALS['wc_orders'][500], 'renew', 'pending' ), 'not activating' );
		}
	}
}
