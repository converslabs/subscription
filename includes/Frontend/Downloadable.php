<?php
/**
 * Restricts downloadable files of subscription products to active subscriptions.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Frontend;

use SpringDevs\Subscription\Illuminate\Helper;

/**
 * Downloadable class
 * control Download feature - woocommerce
 */
class Downloadable {

	/**
	 * Initialize the class.
	 */
	public function __construct() {
		add_filter( 'woocommerce_customer_get_downloadable_products', array( $this, 'check_download_items' ), 10, 1 );
		add_filter( 'woocommerce_order_get_downloadable_items', array( $this, 'check_download_items' ), 10, 1 );
		add_action( 'woocommerce_download_product', array( $this, 'block_inactive_download' ), 10, 6 );
	}

	/**
	 * Statuses whose subscription no longer grants its downloads.
	 *
	 * @return string[]
	 */
	private static function inactive_statuses(): array {
		return array( 'expired', 'cancelled', 'pending' );
	}

	/**
	 * Remove downloads whose product has an expired, cancelled or pending subscription.
	 *
	 * @param array $downloads Downloadable items.
	 * @return array
	 */
	public function check_download_items( $downloads ) {
		foreach ( $downloads as $key => $download ) {
			$unactive_items = Helper::subscription_exists( $download['product_id'], self::inactive_statuses() );

			if ( $unactive_items ) {
				unset( $downloads[ $key ] );
			}
		}
		return $downloads;
	}

	/**
	 * Apply the same subscription status check to the download request itself.
	 *
	 * The check runs on the order the link belongs to, so it also covers guest
	 * links that carry no logged-in user.
	 *
	 * @param string $email       Customer email.
	 * @param string $order_key   Order key.
	 * @param int    $product_id  Product or variation ID being downloaded.
	 * @param int    $user_id     Customer user ID.
	 * @param string $download_id Download ID.
	 * @param int    $order_id    Order ID.
	 *
	 * @return void
	 */
	public function block_inactive_download( $email, $order_key, $product_id, $user_id, $download_id, $order_id ) {
		$product_id = (int) $product_id;

		foreach ( (array) Helper::get_subscriptions_from_order( (int) $order_id ) as $history ) {
			$subscription_id = (int) $history->subscription_id;
			$linked_products = array(
				(int) get_post_meta( $subscription_id, '_subscrpt_product_id', true ),
				(int) get_post_meta( $subscription_id, '_subscrpt_variation_id', true ),
			);

			if ( ! in_array( $product_id, $linked_products, true ) ) {
				continue;
			}

			if ( in_array( get_post_status( $subscription_id ), self::inactive_statuses(), true ) ) {
				wp_die(
					esc_html__( 'This download is no longer available because the subscription has ended.', 'subscription' ),
					esc_html__( 'Download unavailable', 'subscription' ),
					array( 'response' => 403 )
				);
			}
		}
	}
}
