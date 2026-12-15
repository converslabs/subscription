<?php
/**
 * Tests for the cart lines that belong to WooCommerce Subscriptions.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SpringDevs\Subscription\Frontend\Cart;

/**
 * Cart::is_wc_subscriptions_item(), which keeps check_cart_items() off
 * WooCommerce Subscriptions products while a migration is under way.
 */
class CartWcsItemTest extends TestCase {

	/**
	 * Product types and whether WooCommerce Subscriptions owns them.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function types(): array {
		return [
			'simple subscription'    => [ 'subscription', true ],
			'variable subscription'  => [ 'variable-subscription', true ],
			'subscription variation' => [ 'subscription_variation', true ],
			'simple product'         => [ 'simple', false ],
			'variable product'       => [ 'variable', false ],
			'variation'              => [ 'variation', false ],
		];
	}

	/**
	 * Only WooCommerce Subscriptions product types are its lines.
	 *
	 * @dataProvider types
	 *
	 * @param string $type  Product type.
	 * @param bool   $owned Whether WooCommerce Subscriptions owns it.
	 */
	public function test_owns_only_its_product_types( string $type, bool $owned ): void {
		$line = [ 'data' => new \WC_Product( 13, 'Plan', [ 'type' => $type ] ) ];

		$this->assertSame( $owned, Cart::is_wc_subscriptions_item( $line ) );
	}

	/** A line without a product is not one. */
	public function test_line_without_a_product_is_not_one(): void {
		$this->assertFalse( Cart::is_wc_subscriptions_item( [] ) );
	}
}
