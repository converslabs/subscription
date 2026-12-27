<?php
/**
 * One-time repair of renewals saved with the wrong terms.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Illuminate;

/**
 * Class RenewalIntervalRepair
 *
 * The "updated" renewal price mode used to renew plan subscriptions on their
 * product's price and interval. Where the product has no interval, the renewal
 * item was saved with an empty one. Later renewals copy that item, and paying one
 * stored an empty next payment date, which the cron reads as due on every run.
 *
 * @package SpringDevs\Subscription\Illuminate
 */
class RenewalIntervalRepair {

	/**
	 * Option set once the repair has run.
	 *
	 * @var string
	 */
	const OPTION = 'subscrpt_renewal_interval_repaired';

	/**
	 * Run the repair, once per site.
	 *
	 * @return void
	 */
	public static function maybe_run() {
		if ( get_option( self::OPTION ) ) {
			return;
		}

		$repaired = array();
		foreach ( self::get_items_without_interval() as $row ) {
			$interval = self::repair_item( (int) $row->subscription_id, (int) $row->order_item_id );
			if ( $interval ) {
				self::repair_price( $row );
				$repaired[ (int) $row->subscription_id ] = $interval;
			}
		}

		foreach ( $repaired as $subscription_id => $interval ) {
			// Only a missing date is wrong here: a renewal without an interval never sets another one.
			if ( (int) get_post_meta( $subscription_id, '_subscrpt_next_date', true ) <= 0 ) {
				self::repair_next_date( $subscription_id, $interval );
			}
		}

		foreach ( self::get_items_on_product_interval() as $row ) {
			$subscription_id = (int) $row->subscription_id;
			$interval        = self::repair_item( $subscription_id, (int) $row->order_item_id );
			self::repair_price( $row );

			// An unpaid renewal has not moved the next payment date yet.
			$order = wc_get_order( (int) $row->order_id );
			if ( $order && $order->is_paid() ) {
				self::repair_next_date( $subscription_id, $interval );
			}
			$repaired[ $subscription_id ] = $interval;
		}

		foreach ( array_keys( $repaired ) as $subscription_id ) {
			subscrpt_write_log( "Subscription #{$subscription_id}: restored the billing interval on its renewal orders." );
		}

		update_option( self::OPTION, time() );
	}

	/**
	 * Get the subscription order items saved with an empty interval type.
	 *
	 * @return array Order relation rows.
	 */
	private static function get_items_without_interval(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time repair; no core API covers it.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.subscription_id, r.order_id, r.order_item_id, r.type FROM %i r INNER JOIN %i m ON m.order_item_id = r.order_item_id AND m.meta_key = %s WHERE m.meta_value LIKE %s',
				array(
					$wpdb->prefix . 'subscrpt_order_relation',
					$wpdb->prefix . 'woocommerce_order_itemmeta',
					'_subscrpt_meta',
					'%' . $wpdb->esc_like( 's:4:"type";s:0:"";' ) . '%',
				)
			)
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Get the plan subscriptions' latest renewal items that carry the product's interval instead of the plan's.
	 *
	 * Only the latest item matters: it is the one the next renewal copies.
	 *
	 * @return array Order relation rows.
	 */
	private static function get_items_on_product_interval(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time repair; no core API covers it.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.subscription_id, r.order_id, r.order_item_id, r.type FROM %i r INNER JOIN %i p ON p.post_id = r.subscription_id AND p.meta_key = '_subscrpt_plan_id' INNER JOIN %i i ON i.post_id = r.subscription_id AND i.meta_key = '_subscrpt_order_item_id' AND i.meta_value = r.order_item_id WHERE r.type IN ( 'renew', 'early-renew' )",
				array(
					$wpdb->prefix . 'subscrpt_order_relation',
					$wpdb->postmeta,
					$wpdb->postmeta,
				)
			)
		);

		return array_filter( is_array( $rows ) ? $rows : array(), array( __CLASS__, 'is_on_product_interval' ) );
	}

	/**
	 * Whether a renewal item carries its product's interval, and the subscription another one.
	 *
	 * @param object $row Order relation row.
	 *
	 * @return bool
	 */
	private static function is_on_product_interval( $row ): bool {
		$item_meta = wc_get_order_item_meta( (int) $row->order_item_id, '_subscrpt_meta', true );
		$option    = get_post_meta( (int) $row->subscription_id, '_subscrpt_timing_option', true );
		$per       = max( 1, (int) get_post_meta( (int) $row->subscription_id, '_subscrpt_timing_per', true ) );
		if ( ! is_array( $item_meta ) || empty( $item_meta['type'] ) || empty( $option ) ) {
			return false;
		}

		$item_per  = max( 1, (int) ( $item_meta['time'] ?? 1 ) );
		$item_type = Helper::get_typos( 1, $item_meta['type'] );
		if ( Helper::get_typos( 1, $option ) === $item_type && $per === $item_per ) {
			return false;
		}

		$order   = wc_get_order( (int) $row->order_id );
		$item    = $order ? $order->get_item( (int) $row->order_item_id ) : null;
		$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;

		return $product
			&& Helper::get_typos( 1, (string) $product->get_meta( '_subscrpt_timing_option' ) ) === $item_type
			&& max( 1, (int) $product->get_meta( '_subscrpt_timing_per' ) ) === $item_per;
	}

	/**
	 * Correct a plan renewal made at its product's price.
	 *
	 * An unpaid order gets the plan's price. A paid one is left as it is, with a
	 * note on the subscription, since a refund is the store's decision.
	 *
	 * @param object $row Order relation row.
	 *
	 * @return void
	 */
	private static function repair_price( $row ) {
		$subscription_id = (int) $row->subscription_id;
		$order           = wc_get_order( (int) $row->order_id );
		$item            = $order ? $order->get_item( (int) $row->order_item_id ) : null;
		if (
			! $item instanceof \WC_Order_Item_Product
			|| ! in_array( $row->type, array( 'renew', 'early-renew' ), true )
			|| ! get_post_meta( $subscription_id, '_subscrpt_plan_id', true )
		) {
			return;
		}

		$price   = (float) get_post_meta( $subscription_id, '_subscrpt_price', true );
		$product = $item->get_product();
		if ( wc_prices_include_tax() && ( ! $product || $product->is_taxable() ) ) {
			$tax_rates = \WC_Tax::get_rates( $product ? $product->get_tax_class() : '' );
			$price    -= array_sum( \WC_Tax::calc_inclusive_tax( $price, $tax_rates ) );
		}

		$expected = $price * $item->get_quantity();
		$actual   = (float) $item->get_subtotal();
		if ( abs( $expected - $actual ) < 0.01 ) {
			return;
		}

		// A discount was worked out from the wrong price, so an order with one is left to the store.
		$has_discount = abs( $actual - (float) $item->get_total() ) >= 0.01 || $order->get_coupon_codes();
		if ( $order->needs_payment() && ! $has_discount ) {
			$item->set_subtotal( $expected );
			$item->set_total( $expected );
			$item->save();
			$order->calculate_totals();
			$order->add_order_note( __( 'The subscription line was corrected to the plan price. It had been created at the product price.', 'subscription' ) );
			return;
		}

		if ( ! $order->is_paid() && ! $order->needs_payment() ) {
			return;
		}

		$currency   = array( 'currency' => $order->get_currency() );
		$comment_id = wp_insert_comment(
			array(
				'comment_author'  => 'Subscription for WooCommerce',
				'comment_content' => sprintf(
					/* translators: 1: order ID, 2: order line amount, 3: plan amount. */
					__( 'Renewal order #%1$d may have used the product price instead of the plan price: its line is %2$s before tax, and the plan comes to %3$s. Please check whether it needs a correction or a refund.', 'subscription' ),
					$order->get_id(),
					html_entity_decode( wp_strip_all_tags( wc_price( $actual, $currency ) ) ),
					html_entity_decode( wp_strip_all_tags( wc_price( $expected, $currency ) ) )
				),
				'comment_post_ID' => $subscription_id,
				'comment_type'    => 'order_note',
			)
		);
		update_comment_meta( $comment_id, '_subscrpt_activity', 'Renewal Price' );
		update_comment_meta( $comment_id, '_subscrpt_activity_type', 'renewal_price' );
	}

	/**
	 * Put the subscription's own interval back on an order item.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @param int $order_item_id   Order item ID.
	 *
	 * @return array The restored item meta; empty when there is nothing to restore from.
	 */
	private static function repair_item( int $subscription_id, int $order_item_id ): array {
		$item_meta     = wc_get_order_item_meta( $order_item_id, '_subscrpt_meta', true );
		$timing_option = get_post_meta( $subscription_id, '_subscrpt_timing_option', true );

		if ( ! is_array( $item_meta ) || empty( $timing_option ) ) {
			return array();
		}

		// Classic subscriptions may not store the count; the item kept it.
		$timing_per        = (int) get_post_meta( $subscription_id, '_subscrpt_timing_per', true );
		$item_meta['time'] = $timing_per > 0 ? $timing_per : max( 1, (int) ( $item_meta['time'] ?? 1 ) );
		$item_meta['type'] = $timing_option;
		wc_update_order_item_meta( $order_item_id, '_subscrpt_meta', $item_meta );

		return $item_meta;
	}

	/**
	 * Set a running subscription's next payment date from its last paid order.
	 *
	 * The date only ever moves later, so the repair never brings a charge forward.
	 *
	 * @param int   $subscription_id Subscription ID.
	 * @param array $interval        Restored interval: time and type.
	 *
	 * @return void
	 */
	private static function repair_next_date( int $subscription_id, array $interval ) {
		if ( ! in_array( get_post_status( $subscription_id ), array( 'active', 'pe_cancelled' ), true ) ) {
			return;
		}

		$paid_at = 0;
		foreach ( Helper::get_related_orders( $subscription_id ) as $row ) {
			$order = wc_get_order( (int) $row->order_id );
			if ( $order && $order->is_paid() ) {
				$date    = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
				$paid_at = $date ? $date->getTimestamp() : 0;
				break;
			}
		}

		$type      = Helper::get_typos( $interval['time'], $interval['type'] );
		$next_date = sdevs_wp_strtotime( $interval['time'] . ' ' . $type, $paid_at > 0 ? $paid_at : time() );

		if ( $next_date && $next_date > (int) get_post_meta( $subscription_id, '_subscrpt_next_date', true ) ) {
			update_post_meta( $subscription_id, '_subscrpt_next_date', $next_date );
		}
	}
}
