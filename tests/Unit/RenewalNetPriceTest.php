<?php
/**
 * Tests for the tax taken out of a tax-inclusive renewal price.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SpringDevs\Subscription\Illuminate\Helper;

/**
 * The store is in a 21% zone and sells at 10.00 with tax included. Separate
 * processes, as the WooCommerce doubles here differ from other tests' ones.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class RenewalNetPriceTest extends TestCase {

	/**
	 * Load the WooCommerce doubles.
	 */
	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/renewal-tax-doubles.php';

		$GLOBALS['wc_prices_include_tax'] = true;
	}

	/**
	 * Return a value from `woocommerce_adjust_non_base_location_prices`.
	 *
	 * @param bool $adjust Whether prices move with the customer's tax rate.
	 */
	private function adjust_prices( bool $adjust ): void {
		add_filter(
			'woocommerce_adjust_non_base_location_prices',
			static function () use ( $adjust ) {
				return $adjust;
			}
		);
	}

	/**
	 * WooCommerce's default keeps the net price: the store's rate comes out in every zone.
	 */
	public function test_default_takes_out_the_store_rate(): void {
		$order = new \WC_Order( [ 'shipping_postcode' => '35001' ] );

		$this->assertEqualsWithDelta( 8.264463, Helper::get_renewal_net_price( 10, false, $order ), 0.000001 );
	}

	/**
	 * A store that keeps the price with tax takes out the rate the renewal is taxed at.
	 */
	public function test_fixed_price_takes_out_the_renewal_rate(): void {
		$this->adjust_prices( false );

		$this->assertEqualsWithDelta( 10.0, Helper::get_renewal_net_price( 10, false, new \WC_Order( [ 'shipping_postcode' => '35001' ] ) ), 0.000001 );
		$this->assertEqualsWithDelta( 8.264463, Helper::get_renewal_net_price( 10, false, new \WC_Order( [ 'shipping_postcode' => '28001' ] ) ), 0.000001 );
	}

	/**
	 * Without an order there is no other location to use than the store's.
	 */
	public function test_fixed_price_without_an_order_uses_the_store_rate(): void {
		$this->adjust_prices( false );

		$this->assertEqualsWithDelta( 8.264463, Helper::get_renewal_net_price( 10, false, false ), 0.000001 );
	}

	/**
	 * An untaxed product, or a price entered without tax, has nothing to take out.
	 */
	public function test_price_without_tax_is_left_alone(): void {
		$untaxed = new class() {
			/**
			 * Not taxed.
			 */
			public function is_taxable() {
				return false;
			}
		};
		$this->assertSame( 10.0, Helper::get_renewal_net_price( 10, $untaxed, false ) );

		$GLOBALS['wc_prices_include_tax'] = false;
		$this->assertSame( 10.0, Helper::get_renewal_net_price( 10, false, false ) );
	}
}
