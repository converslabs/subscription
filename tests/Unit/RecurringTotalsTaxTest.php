<?php
/**
 * Tests for the recurring amount shown when prices are entered with or without tax.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	if ( ! function_exists( 'wc_prices_include_tax' ) ) {
		function wc_prices_include_tax() {
			return ! empty( $GLOBALS['wc_prices_include_tax'] );
		}
	}

	if ( ! class_exists( 'WC_Coupon' ) ) {
		class WC_Coupon {
			/**
			 * Coupon code.
			 *
			 * @var string
			 */
			public $code;

			/**
			 * Keep the code.
			 *
			 * @param string $code Coupon code.
			 */
			public function __construct( $code = '' ) {
				$this->code = $code;
			}
		}
	}
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Illuminate\Helper;

	/**
	 * A subscription to 2 × $460 with a 10% GST rate.
	 *
	 * With prices entered including tax, `_subscrpt_price` holds 460 and the order item
	 * holds the tax-exclusive subtotal 836.36 plus 83.64 tax. With prices entered
	 * excluding tax, the item holds 920 plus 92 tax.
	 */
	class RecurringTotalsTaxTest extends TestCase {

		/**
		 * Each test uses its own subscription and item IDs, because the discount lookup
		 * is memoized per request.
		 *
		 * @var int
		 */
		private static $next_id = 7000;

		/**
		 * No relation rows: every renewal is the second order.
		 */
		protected function setUp(): void {
			$GLOBALS['wc_orders']                                        = [];
			$GLOBALS['wp_filter_returns']['subscrpt_coupon_is_recurring'] = true;
			$GLOBALS['wpdb']                                             = new class() {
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
				 * @param mixed  ...$args Arguments.
				 *
				 * @return string
				 */
				public function prepare( $query, ...$args ) {
					return $query;
				}

				/**
				 * No relation rows.
				 *
				 * @param string $query Query.
				 *
				 * @return array
				 */
				public function get_results( $query ) {
					return [];
				}
			};
		}

		/**
		 * Drop the stubs this test set.
		 */
		protected function tearDown(): void {
			unset( $GLOBALS['wpdb'], $GLOBALS['wc_prices_include_tax'], $GLOBALS['wp_filter_returns']['subscrpt_coupon_is_recurring'] );
			$GLOBALS['wc_orders'] = [];
		}

		/**
		 * A tax-inclusive price is not taxed again.
		 */
		public function test_inclusive_price_is_not_taxed_twice(): void {
			$GLOBALS['wc_prices_include_tax'] = true;

			$totals = $this->totals( 460, 836.363636, 83.64, null );

			$this->assertEqualsWithDelta( 920.00, $totals['total'], 0.01 );
			$this->assertEqualsWithDelta( 83.64, $totals['tax'], 0.01 );
		}

		/**
		 * A recurring coupon on a tax-inclusive price keeps the discount the order got.
		 */
		public function test_inclusive_recurring_discount_is_not_inflated(): void {
			$GLOBALS['wc_prices_include_tax'] = true;

			$totals = $this->totals( 460, 836.363636, 83.64, 83.64 );

			$this->assertEqualsWithDelta( 83.64, $totals['discount'], 0.01 );
			$this->assertEqualsWithDelta( 828.00, $totals['total'], 0.01 );
		}

		/**
		 * A changed tax-inclusive price still rebases the discount.
		 */
		public function test_inclusive_recurring_discount_follows_a_new_price(): void {
			$GLOBALS['wc_prices_include_tax'] = true;

			// Now 2 × $550 inc. GST, which is $1,000 before tax.
			$totals = $this->totals( 550, 836.363636, 83.64, 83.64 );

			$this->assertEqualsWithDelta( 100.00, $totals['discount'], 0.01 );
			$this->assertEqualsWithDelta( 990.00, $totals['total'], 0.01 );
		}

		/**
		 * A tax-exclusive store shows what it showed before.
		 */
		public function test_exclusive_recurring_discount_is_unchanged(): void {
			$GLOBALS['wc_prices_include_tax'] = false;

			$totals = $this->totals( 460, 920, 92, 92 );

			$this->assertEqualsWithDelta( 92.00, $totals['discount'], 0.01 );
			$this->assertEqualsWithDelta( 910.80, $totals['total'], 0.01 );
		}

		/**
		 * Build a subscription of quantity 2 and return its display totals.
		 *
		 * @param float      $price        `_subscrpt_price`.
		 * @param float      $subtotal     Order item subtotal.
		 * @param float      $subtotal_tax Order item subtotal tax.
		 * @param float|null $discount     Recurring coupon discount, excluding tax, or null for none.
		 *
		 * @return array
		 */
		private function totals( $price, $subtotal, $subtotal_tax, $discount ): array {
			$subscription_id = ++self::$next_id;
			$order_id        = ++self::$next_id;
			$item_id         = ++self::$next_id;

			$GLOBALS['wp_post_meta'][ $subscription_id ] = [ '_subscrpt_price' => $price ];

			$item = new class( $item_id, $order_id, $subtotal, $subtotal_tax ) {
				/**
				 * Item fields.
				 *
				 * @var array
				 */
				private $data;

				/**
				 * Keep the fields.
				 *
				 * @param int   $id           Item ID.
				 * @param int   $order_id     Order ID.
				 * @param float $subtotal     Subtotal.
				 * @param float $subtotal_tax Subtotal tax.
				 */
				public function __construct( $id, $order_id, $subtotal, $subtotal_tax ) {
					$this->data = compact( 'id', 'order_id', 'subtotal', 'subtotal_tax' );
				}

				/**
				 * Item ID.
				 *
				 * @return int
				 */
				public function get_id() {
					return $this->data['id'];
				}

				/**
				 * Order ID.
				 *
				 * @return int
				 */
				public function get_order_id() {
					return $this->data['order_id'];
				}

				/**
				 * Quantity.
				 *
				 * @return int
				 */
				public function get_quantity() {
					return 2;
				}

				/**
				 * Subtotal.
				 *
				 * @return float
				 */
				public function get_subtotal() {
					return $this->data['subtotal'];
				}

				/**
				 * Subtotal tax.
				 *
				 * @return float
				 */
				public function get_subtotal_tax() {
					return $this->data['subtotal_tax'];
				}
			};

			$coupon_lines = [];
			if ( null !== $discount ) {
				$coupon_lines[] = new class( $discount ) {
					/**
					 * Discount, excluding tax.
					 *
					 * @var float
					 */
					private $discount;

					/**
					 * Keep the discount.
					 *
					 * @param float $discount Discount.
					 */
					public function __construct( $discount ) {
						$this->discount = $discount;
					}

					/**
					 * Coupon code.
					 *
					 * @return string
					 */
					public function get_code() {
						return 'tenoff';
					}

					/**
					 * Discount, excluding tax.
					 *
					 * @return float
					 */
					public function get_discount() {
						return $this->discount;
					}
				};
			}

			$GLOBALS['wc_orders'][ $order_id ] = new class( $coupon_lines ) {
				/**
				 * Coupon lines.
				 *
				 * @var array
				 */
				private $coupon_lines;

				/**
				 * Keep the coupon lines.
				 *
				 * @param array $coupon_lines Coupon lines.
				 */
				public function __construct( array $coupon_lines ) {
					$this->coupon_lines = $coupon_lines;
				}

				/**
				 * Coupon lines only.
				 *
				 * @param string $type Item type.
				 *
				 * @return array
				 */
				public function get_items( $type = 'line_item' ) {
					return 'coupon' === $type ? $this->coupon_lines : [];
				}
			};

			return Helper::get_subscription_display_totals( $subscription_id, $item );
		}
	}
}
