<?php
/**
 * Tests for the subscription status shown in order emails.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	if ( ! function_exists( 'get_post_status' ) ) {
		function get_post_status( $post_id ) {
			$post = $GLOBALS['wp_posts'][ (int) $post_id ] ?? null;
			return $post ? $post->post_status : false;
		}
	}
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Illuminate\Email;

	/**
	 * A renewal's email is sent while its subscription is still expired.
	 */
	class RenewalEmailStatusTest extends TestCase {

		/**
		 * Subscription 10, whose latest order is 200.
		 */
		protected function setUp(): void {
			$GLOBALS['wp_post_meta'] = [ 10 => [ '_subscrpt_order_id' => 200 ] ];
		}

		/**
		 * Drop the fixtures.
		 */
		protected function tearDown(): void {
			$GLOBALS['wp_post_meta'] = [];
			unset( $GLOBALS['wp_posts'][10], $GLOBALS['wc_orders'][200], $GLOBALS['wpdb'] );
		}

		/**
		 * Status shown for an order's relation to subscription 10.
		 *
		 * @param string $status   Current subscription status.
		 * @param bool   $paid     Whether the order is paid.
		 * @param string $type     Relation type.
		 * @param int    $order_id Order id.
		 * @param string $method   Payment method of the processing order.
		 *
		 * @return string
		 */
		private function shown( string $status, bool $paid = true, string $type = 'renew', int $order_id = 200, string $method = 'stripe' ): string {
			$GLOBALS['wp_posts'][10] = (object) [ 'post_status' => $status ];

			$order = new class( $order_id, $paid, $method ) {
				/**
				 * Order id.
				 *
				 * @var int
				 */
				private $id;

				/**
				 * Whether the order is paid.
				 *
				 * @var bool
				 */
				private $paid;

				/**
				 * Payment method.
				 *
				 * @var string
				 */
				private $method;

				/**
				 * Remember the order's state.
				 *
				 * @param int    $id     Order id.
				 * @param bool   $paid   Whether it is paid.
				 * @param string $method Payment method.
				 */
				public function __construct( $id, $paid, $method ) {
					$this->id     = $id;
					$this->paid   = $paid;
					$this->method = $method;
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
				 * Whether the order is paid.
				 *
				 * @return bool
				 */
				public function is_paid() {
					return $this->paid;
				}

				/**
				 * Order status.
				 *
				 * @return string
				 */
				public function get_status() {
					return $this->paid ? 'processing' : 'pending';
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
			};

			return Email::get_display_status(
				$order,
				(object) [
					'subscription_id' => 10,
					'type'            => $type,
				]
			);
		}

		/**
		 * The reported case.
		 */
		public function test_paid_renewal_shows_active(): void {
			$this->assertSame( 'active', $this->shown( 'expired' ) );
			$this->assertSame( 'active', $this->shown( 'pending' ) );
		}

		/**
		 * Nothing was paid, so nothing was renewed.
		 */
		public function test_unpaid_renewal_keeps_the_real_status(): void {
			$this->assertSame( 'expired', $this->shown( 'expired', false ) );
		}

		/**
		 * An offline renewal still processing leaves its subscription as it was.
		 */
		public function test_offline_renewal_in_processing_keeps_the_real_status(): void {
			$this->assertSame( 'pending', $this->shown( 'pending', true, 'renew', 200, 'cod' ) );
			$this->assertSame( 'expired', $this->shown( 'expired', true, 'renew', 200, 'cod' ) );
			$this->assertSame( 'active', $this->shown( 'expired', true, 'renew', 200, 'bacs' ) );
		}

		/**
		 * A cancelled subscription is never announced as active.
		 */
		public function test_cancelled_subscription_stays_cancelled(): void {
			$this->assertSame( 'cancelled', $this->shown( 'cancelled' ) );
			$this->assertSame( 'pe_cancelled', $this->shown( 'pe_cancelled' ) );
		}

		/**
		 * First orders are unchanged.
		 */
		public function test_first_order_keeps_the_real_status(): void {
			$this->assertSame( 'pending', $this->shown( 'pending', true, 'new' ) );
		}

		/**
		 * Resending an old renewal's email reports the subscription as it is now.
		 */
		public function test_old_renewals_keep_the_real_status(): void {
			$this->assertSame( 'expired', $this->shown( 'expired', true, 'renew', 150 ) );

			$GLOBALS['wp_post_meta'][10]['_subscrpt_next_date_set_by_order'] = 200;
			$this->assertSame( 'expired', $this->shown( 'expired' ) );
		}

		/**
		 * An early renewal counts only while its order is the one waiting.
		 */
		public function test_early_renewal(): void {
			$this->assertSame( 'expired', $this->shown( 'expired', true, 'early-renew', 300 ) );

			$GLOBALS['wp_post_meta'][10]['_order_waiting_early_renew_subscrpt_meta'] = [ 'order_id' => 300 ];
			$this->assertSame( 'active', $this->shown( 'expired', true, 'early-renew', 300 ) );
		}

		/**
		 * The last installment completes the plan; an earlier one renews it.
		 */
		public function test_final_split_installment_shows_completed(): void {
			$GLOBALS['wp_post_meta'][10] += [
				'_subscrpt_product_id'     => 20,
				'_subscrpt_plan_id'         => 5,
				'_subscrpt_payment_type'    => 'split_payment',
				'_subscrpt_max_no_payment'  => '1',
			];

			$GLOBALS['wc_orders'][200] = new class() {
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
			$GLOBALS['wpdb']           = new class() {
				/**
				 * Table prefix.
				 *
				 * @var string
				 */
				public $prefix = 'wp_';

				/**
				 * Pass the query through.
				 *
				 * @param string $query Query.
				 *
				 * @return string
				 */
				public function prepare( $query ) {
					return $query;
				}

				/**
				 * One paid renewal.
				 *
				 * @return array
				 */
				public function get_results() {
					return [
						(object) [
							'order_id' => 200,
							'type'     => 'renew',
						],
					];
				}
			};

			$this->assertSame( 'completed', $this->shown( 'expired' ) );

			$GLOBALS['wp_post_meta'][10]['_subscrpt_max_no_payment'] = '3';
			$this->assertSame( 'active', $this->shown( 'expired' ) );
		}
	}
}
