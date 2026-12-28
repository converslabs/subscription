<?php
/**
 * WooCommerce doubles for RenewalNetPriceTest: a store in a 21% zone, where postcode 35001 is taxed at 0%.
 *
 * @package SpringDevs\Subscription
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting -- Test doubles.

function wc_prices_include_tax() {
	return $GLOBALS['wc_prices_include_tax'];
}

class WC_Tax {
	public static function get_base_tax_rates( $tax_class = '' ) {
		return self::find_rates( [ 'postcode' => '28001' ] );
	}

	public static function find_rates( $args ) {
		return [ 1 => [ 'rate' => '35001' === $args['postcode'] ? 0 : 21 ] ];
	}

	public static function calc_inclusive_tax( $price, $rates ) {
		return [ 1 => $price - $price / ( 1 + $rates[1]['rate'] / 100 ) ];
	}
}

/**
 * Holds whatever is set on it; anything else reads as filled in, so no address counts as missing.
 */
class WC_Order {
	private $data;

	public function __construct( $data = [] ) {
		$this->data = $data;
	}

	public function __call( $name, $args ) {
		$key = substr( $name, 4 );
		if ( 0 === strpos( $name, 'set_' ) ) {
			$this->data[ $key ] = $args[0];
			return null;
		}
		return $this->data[ $key ] ?? 'x';
	}

	public function get_taxable_location() {
		return [
			'country'  => 'ES',
			'state'    => '',
			'postcode' => $this->data['shipping_postcode'],
			'city'     => '',
		];
	}
}

class WC_Customer {
	public function __call( $name, $args ) {
		return '';
	}
}
