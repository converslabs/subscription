<?php
/**
 * One-time repair of renewals saved without a billing interval.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Illuminate;

/**
 * Class RenewalIntervalRepair
 *
 * The "updated" renewal price mode used to save an empty interval on the renewal
 * item of a subscription whose product has none of its own. Later renewals copy
 * that item, and paying one stored an empty next payment date, which the cron
 * reads as due on every run.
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

		$intervals = array();
		foreach ( self::get_damaged_items() as $row ) {
			$interval = self::repair_item( (int) $row->subscription_id, (int) $row->order_item_id );
			if ( $interval ) {
				$intervals[ (int) $row->subscription_id ] = $interval;
			}
		}

		foreach ( $intervals as $subscription_id => $interval ) {
			self::repair_next_date( $subscription_id, $interval );
			subscrpt_write_log( "Subscription #{$subscription_id}: restored the billing interval missing from its renewal orders." );
		}

		update_option( self::OPTION, time() );
	}

	/**
	 * Get the subscription order items saved with an empty interval type.
	 *
	 * @return array Rows with subscription_id and order_item_id.
	 */
	private static function get_damaged_items(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time repair; no core API covers it.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.subscription_id, r.order_item_id FROM %i r INNER JOIN %i m ON m.order_item_id = r.order_item_id AND m.meta_key = %s WHERE m.meta_value LIKE %s',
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
	 * Give a running subscription without a next payment date the one its last paid order set.
	 *
	 * @param int   $subscription_id Subscription ID.
	 * @param array $interval        Restored interval: time and type.
	 *
	 * @return void
	 */
	private static function repair_next_date( int $subscription_id, array $interval ) {
		if (
			! in_array( get_post_status( $subscription_id ), array( 'active', 'pe_cancelled' ), true )
			|| (int) get_post_meta( $subscription_id, '_subscrpt_next_date', true ) > 0
		) {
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

		if ( $next_date ) {
			update_post_meta( $subscription_id, '_subscrpt_next_date', $next_date );
		}
	}
}
