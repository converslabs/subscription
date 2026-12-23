<?php
/**
 * Tests for what the "updated" renewal price mode does to plan subscriptions.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SpringDevs\Subscription\Illuminate\AutoRenewal;

/**
 * "Updated" mode renews a classic subscription at its product's current price
 * and interval. A plan subscription keeps the terms of its plan.
 */
class UpdatedRenewalPlanTest extends TestCase {

	private const SNAPSHOT_ARGS = [
		'name'     => 'Coffee',
		'subtotal' => 70.0,
		'total'    => 70.0,
	];

	private const SNAPSHOT_META = [
		'time'  => 2,
		'type'  => 'months',
		'trial' => null,
	];

	/**
	 * Order item 5 belongs to subscription 10, in "updated" mode.
	 */
	protected function setUp(): void {
		$GLOBALS['wp_hooks_registry'] = [];
		$GLOBALS['wp_options']        = [ 'subscrpt_renewal_price' => 'updated' ];
		$GLOBALS['wp_post_meta']      = [ 10 => [] ];
		$GLOBALS['wpdb']              = new class() {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $prefix = 'wp_';

			/**
			 * Keep the arguments; get_row() reads the order item ID from them.
			 *
			 * @param string $query Query.
			 * @param array  $args  Arguments.
			 */
			public function prepare( $query, $args ) {
				return $args;
			}

			/**
			 * The relation row of order item 5.
			 *
			 * @param array $args Arguments kept by prepare().
			 */
			public function get_row( $args ) {
				return 5 === $args[1] ? (object) [ 'subscription_id' => '10' ] : null;
			}
		};

		new AutoRenewal();
	}

	/**
	 * Drop the fixtures.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		$GLOBALS['wp_hooks_registry'] = [];
		$GLOBALS['wp_options']        = [];
		$GLOBALS['wp_post_meta']      = [];
	}

	/**
	 * A product now priced at 99.
	 *
	 * @param array $meta Product meta.
	 */
	private function product( array $meta = [] ) {
		return new class( $meta ) {
			/**
			 * Product meta.
			 *
			 * @var array
			 */
			private $meta;

			/**
			 * Set the meta.
			 *
			 * @param array $meta Product meta.
			 */
			public function __construct( $meta ) {
				$this->meta = $meta;
			}

			/**
			 * A simple product.
			 *
			 * @param string $type Type.
			 */
			public function is_type( $type ) {
				return 'simple' === $type;
			}

			/**
			 * Product name.
			 */
			public function get_name() {
				return 'Coffee, renamed';
			}

			/**
			 * Current price.
			 */
			public function get_price() {
				return 99;
			}

			/**
			 * Product meta.
			 *
			 * @param string $key Key.
			 */
			public function get_meta( $key ) {
				return $this->meta[ $key ] ?? '';
			}
		};
	}

	/**
	 * Order item, quantity 2.
	 *
	 * @param int $id Order item ID.
	 */
	private function order_item( int $id = 5 ) {
		return new class( $id ) {
			/**
			 * Order item ID.
			 *
			 * @var int
			 */
			private $id;

			/**
			 * Set the ID.
			 *
			 * @param int $id Order item ID.
			 */
			public function __construct( $id ) {
				$this->id = $id;
			}

			/**
			 * Order item ID.
			 */
			public function get_id() {
				return $this->id;
			}

			/**
			 * Quantity.
			 */
			public function get_quantity() {
				return 2;
			}
		};
	}

	/**
	 * A plan subscription keeps the price and interval it was sold on.
	 */
	public function test_plan_subscription_keeps_its_terms(): void {
		$GLOBALS['wp_post_meta'][10]['_subscrpt_plan_id'] = 3;

		$this->assertSame( self::SNAPSHOT_ARGS, apply_filters( 'subscrpt_renewal_product_args', self::SNAPSHOT_ARGS, $this->product(), $this->order_item() ) );
		$this->assertSame( self::SNAPSHOT_META, apply_filters( 'subscrpt_renewal_item_meta', self::SNAPSHOT_META, $this->product(), $this->order_item() ) );
	}

	/**
	 * A classic subscription still follows its product.
	 */
	public function test_classic_subscription_follows_the_product(): void {
		$product = $this->product(
			[
				'_subscrpt_timing_per'    => '3',
				'_subscrpt_timing_option' => 'weeks',
			]
		);

		$args = apply_filters( 'subscrpt_renewal_product_args', self::SNAPSHOT_ARGS, $product, $this->order_item() );
		$meta = apply_filters( 'subscrpt_renewal_item_meta', self::SNAPSHOT_META, $product, $this->order_item() );

		$this->assertSame( 198, $args['total'] );
		$this->assertSame( 198, $args['subtotal'] );
		$this->assertSame( '3', $meta['time'] );
		$this->assertSame( 'weeks', $meta['type'] );
	}

	/**
	 * An item no subscription is linked to is treated as classic.
	 */
	public function test_unlinked_item_follows_the_product(): void {
		$args = apply_filters( 'subscrpt_renewal_product_args', self::SNAPSHOT_ARGS, $this->product(), $this->order_item( 6 ) );

		$this->assertSame( 198, $args['total'] );
	}
}
