<?php
/**
 * Tests that a plan is only sold while the product offers it.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	if ( ! function_exists( 'is_admin' ) ) {
		function is_admin() {
			return false;
		}
	}
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Frontend\PlanCheckout;
	use SpringDevs\Subscription\Illuminate\Plans\PlanRepository;

	/**
	 * Turning off a product's "Enable subscription" toggle keeps its plan rows.
	 * Product 50 is connected to plan 7 at a 50% discount; the tests switch the
	 * toggle off and check that no step of the plan checkout still uses the plan.
	 */
	class PlanOfferedGateTest extends TestCase {

		/**
		 * Product 50 is connected to plan 7: $100, 50% off.
		 */
		protected function setUp(): void {
			$_REQUEST                     = [];
			$GLOBALS['wp_post_meta']      = [];
			$GLOBALS['wp_filter_returns'] = [];
			$GLOBALS['wp_object_cache']   = [
				PlanRepository::CACHE_GROUP => [
					'product_50' => [
						[
							'plan_group_id'     => 1,
							'group_type'        => 2,
							'group_title'       => 'Monthly',
							'group_data'        => [],
							'plan_id'           => 7,
							'plan_title'        => 'Plan 7',
							'billing_interval'  => 3,
							'billing_frequency' => 1,
							'vid'               => 0,
							'relation_data'     => [
								'regular_price'  => '100',
								'discount_type'  => 'percentage',
								'discount_value' => '50',
							],
							'plan_data'         => [],
							'free_trial'        => 0,
							'signup_fee'        => 0,
						],
					],
				],
			];
		}

		/**
		 * Leave no request behind.
		 */
		protected function tearDown(): void {
			$_REQUEST                   = [];
			$GLOBALS['wp_object_cache'] = [];
		}

		/**
		 * Turn the product's subscription toggle off, as saving the product does.
		 */
		private function switch_off(): void {
			$GLOBALS['wp_post_meta'][50]['_subscrpt_enabled'] = '';
		}

		/**
		 * A cart line product that records the price it is given.
		 */
		private function line_product() {
			return new class() {
				/**
				 * Price set on the line, or null when none was set.
				 *
				 * @var float|null
				 */
				public $price = null;

				/**
				 * Record the price.
				 *
				 * @param float $price Price.
				 */
				public function set_price( $price ) {
					$this->price = $price;
				}
			};
		}

		/**
		 * A cart holding one plan line for product 50.
		 *
		 * @param object $product Line product.
		 */
		private function cart_with( $product ) {
			return new class( $product ) {
				/**
				 * Cart lines.
				 *
				 * @var array
				 */
				private $items;

				/**
				 * Build the cart.
				 *
				 * @param object $product Line product.
				 */
				public function __construct( $product ) {
					$this->items = [
						'k' => [
							'product_id'          => 50,
							'subscrpt_plan_id'    => 7,
							'subscrpt_plan_price' => 50.0,
							'data'                => $product,
						],
					];
				}

				/**
				 * Cart lines.
				 */
				public function get_cart() {
					return $this->items;
				}
			};
		}

		public function test_the_plan_is_sold_while_the_product_offers_it() {
			$_REQUEST['subscrpt_plan_id'] = '7';

			$item = ( new PlanCheckout() )->add_plan_to_cart( [], 50 );

			$this->assertSame( 7, $item['subscrpt_plan_id'] ?? null );
			$this->assertSame( 50.0, $item['subscrpt_plan_price'] ?? null );
			$this->assertTrue( PlanCheckout::is_offered( 50 ) );
		}

		public function test_a_named_plan_is_ignored_once_the_product_stops_offering_it() {
			$this->switch_off();
			$_REQUEST['subscrpt_plan_id'] = '7';

			$this->assertSame( [ 'keep' => 1 ], ( new PlanCheckout() )->add_plan_to_cart( [ 'keep' => 1 ], 50 ) );
			$this->assertSame( 0, PlanCheckout::resolve_request_plan_id( 50 ) );
			$this->assertFalse( PlanCheckout::is_offered( 50 ) );
		}

		public function test_a_bare_add_to_cart_gets_no_plan_once_the_product_stops_offering_it() {
			$this->switch_off();

			$this->assertSame( [], ( new PlanCheckout() )->add_plan_to_cart( [], 50 ) );
			$this->assertSame( 0, PlanCheckout::resolve_request_plan_id( 50 ) );
		}

		public function test_a_cart_line_keeps_the_plan_price_while_the_plan_is_offered() {
			$product = $this->line_product();

			( new PlanCheckout() )->set_cart_item_price( $this->cart_with( $product ) );

			$this->assertSame( 50.0, $product->price );
		}

		public function test_a_cart_line_loses_the_plan_price_once_the_plan_is_switched_off() {
			$this->switch_off();
			$product = $this->line_product();

			( new PlanCheckout() )->set_cart_item_price( $this->cart_with( $product ) );

			$this->assertNull( $product->price );
		}

		public function test_no_subscription_is_created_from_a_plan_the_product_no_longer_offers() {
			$this->switch_off();

			$order_item = new class() {
				/**
				 * Meta asked for, in order.
				 *
				 * @var string[]
				 */
				public $asked = [];

				/**
				 * Order item meta.
				 *
				 * @param string $key Meta key.
				 */
				public function get_meta( $key ) {
					$this->asked[] = $key;
					return '_subscrpt_plan_id' === $key ? 7 : '';
				}
			};
			$product    = new class() {
				/**
				 * Simple product: no parent.
				 */
				public function get_parent_id() {
					return 0;
				}

				/**
				 * Product id.
				 */
				public function get_id() {
					return 50;
				}
			};

			( new PlanCheckout() )->create_plan_subscription( $order_item, $product, 'active' );

			// It stopped after reading the plan id, before the plan terms.
			$this->assertSame( [ '_subscrpt_plan_id' ], $order_item->asked );
		}
	}
}
