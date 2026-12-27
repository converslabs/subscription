<?php
/**
 * Renewal order adjustments and grace period handling.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Illuminate;

/**
 * Class AutoRenewal
 *
 * @package SpringDevs\Subscription\Illuminate
 */
class AutoRenewal {

	/**
	 * Initialize the class
	 */
	public function __construct() {
		add_action( 'subscrpt_subscription_expired', array( $this, 'after_subscription_expired' ) );
		add_filter( 'subscrpt_renewal_item_meta', array( $this, 'filter_renewal_item_meta' ), 10, 3 );
		add_filter( 'subscrpt_renewal_product_args', array( $this, 'filter_renewal_product_args' ), 10, 3 );

		// Grace period hooks.
		add_action( 'subscrpt_subscription_expired', [ $this, 'maybe_trigger_grace_start_hook' ] );
		add_action( 'subscrpt_scheduled_grace_end', [ $this, 'trigger_grace_end_hook' ] );

		// Clear grace period on subscription re-activation.
		add_action( 'subscrpt_subscription_activated', [ $this, 'clear_grace_period_schedules' ] );
	}

	/**
	 * Filter renewal product args.
	 *
	 * @param array                  $product_args product args.
	 * @param \WC_Product            $product Product Object.
	 * @param \WC_Order_Item_Product $order_item Order Item Object.
	 *
	 * @return array
	 */
	public function filter_renewal_product_args( $product_args, $product, $order_item ) {
		if ( 'updated' !== get_option( 'subscrpt_renewal_price', 'subscribed' ) ) {
			return $product_args;
		}

		if ( ! $product ) {
			if ( ! is_admin() && WC()->session ) {
				wc_add_notice( __( 'Subscription early renewal order creation failed due to product deletion !', 'subscription' ), 'error' );
			}
			return false;
		}

		// A plan subscription renews at the plan price it was sold at, which the args already hold.
		if ( $this->is_plan_order_item( $order_item ) ) {
			return $product_args;
		}

		if ( $product->is_type( 'variable' ) ) {
			$product = wc_get_product( $product->get_meta( '_subscrpt_convertation_default_variation_for_renewal', true ) );
			if ( ! $product ) {
				if ( ! is_admin() && WC()->session ) {
					wc_add_notice( __( 'Subscription early renewal order creation failed due to product deletion !', 'subscription' ), 'error' );
				}
				return false;
			}
		}

		$price = (float) $product->get_price();

		// Remove included tax, as the renewal callers do; WC_Order adds it back on the line total.
		if ( wc_prices_include_tax() && $product->is_taxable() ) {
			$tax_rates = \WC_Tax::get_rates( $product->get_tax_class() );
			$price    -= array_sum( \WC_Tax::calc_inclusive_tax( $price, $tax_rates ) );
		}

		$product_args = array(
			'name'     => $product->get_name(),
			'subtotal' => $price * $order_item->get_quantity(),
			'total'    => $price * $order_item->get_quantity(),
		);

		return $product_args;
	}

	/**
	 * Filter renewal item's meta.
	 *
	 * @param array                       $item_meta Item meta.
	 * @param \WC_Product                 $product Product Object.
	 * @param \WC_Order_Item_Product|null $order_item Order Item Object.
	 *
	 * @return array
	 */
	public function filter_renewal_item_meta( $item_meta, $product, $order_item = null ) {
		if ( 'updated' !== get_option( 'subscrpt_renewal_price', 'subscribed' ) || ! $product ) {
			return $item_meta;
		}

		// A plan subscription keeps the plan's interval; its product has none of its own.
		if ( $this->is_plan_order_item( $order_item ) ) {
			return $item_meta;
		}

		if ( $product->is_type( 'variable' ) ) {
			$product = wc_get_product( $product->get_meta( '_subscrpt_convertation_default_variation_for_renewal', true ) );
			if ( ! $product ) {
				return $item_meta;
			}
		}

		$timing_per    = $product->get_meta( '_subscrpt_timing_per' );
		$timing_option = $product->get_meta( '_subscrpt_timing_option' );

		// The product no longer has an interval, e.g. it now sells through plans: keep the one the subscription renews on.
		if ( empty( $timing_option ) ) {
			return $item_meta;
		}

		return array(
			'time'  => empty( $timing_per ) ? 1 : $timing_per,
			'type'  => $timing_option,
			'trial' => null,
		);
	}

	/**
	 * Whether an order item belongs to a subscription sold on a plan.
	 *
	 * Asks the subscription, not the item: only the first order's item carries
	 * `_subscrpt_plan_id`, renewal items do not.
	 *
	 * @param \WC_Order_Item_Product|null $order_item Order Item Object.
	 *
	 * @return bool
	 */
	private function is_plan_order_item( $order_item ): bool {
		if ( ! $order_item ) {
			return false;
		}

		$relation = Helper::get_subscription_from_order_item_id( $order_item->get_id() );

		return $relation && get_post_meta( (int) $relation->subscription_id, '_subscrpt_plan_id', true );
	}

	/**
	 * After Expired Subscription.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function after_subscription_expired( $subscription_id ) {
		// A recurring subscription whose billing length is paid has run its term:
		// it ends here, which is not a failed renewal.
		if ( subscrpt_is_billing_length_reached( $subscription_id ) ) {
			self::note_billing_length_ended( $subscription_id );
			return;
		}

		// Check if maximum payment limit has been reached
		if ( subscrpt_is_max_payments_reached( $subscription_id ) ) {
			Helper::record_renewal_failure( $subscription_id, __( 'The subscription reached its maximum number of payments, so it was not renewed.', 'subscription' ) );
			return;
		}

		if ( subscrpt_is_auto_renew_enabled() ) {
			// Change subscription status to pending if it was a trial subscription.
			$trial = get_post_meta( $subscription_id, '_subscrpt_trial', true );
			if ( ! empty( $trial ) ) {
				Action::status( 'pending', $subscription_id );
			}

			// Create renewal order.
			Helper::create_renewal_order( $subscription_id );
		}
	}

	/**
	 * Note on a subscription that it ended because its billing length is paid.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	private static function note_billing_length_ended( $subscription_id ) {
		$comment_id = wp_insert_comment(
			array(
				'comment_author'  => 'Subscription for WooCommerce',
				'comment_content' => sprintf(
					/* translators: %d: number of payments in the billing length. */
					__( 'Subscription ended after its billing length of %d payments. It will not renew.', 'subscription' ),
					(int) subscrpt_get_billing_length( $subscription_id )
				),
				'comment_post_ID' => $subscription_id,
				'comment_type'    => 'order_note',
			)
		);
		update_comment_meta( $comment_id, '_subscrpt_activity', 'Billing Length Reached' );
		update_comment_meta( $comment_id, '_subscrpt_activity_type', 'billing_length_reached' );
	}

	/**
	 * Maybe run grace period hook.
	 *
	 * A subscription that expired at the end of its billing length owes nothing,
	 * so it gets no grace period.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function maybe_trigger_grace_start_hook( $subscription_id ) {
		if ( subscrpt_is_billing_length_reached( $subscription_id ) ) {
			return;
		}

		$default_grace_period = get_option( 'subscrpt_default_payment_grace_period', '7' );
		if ( (int) $default_grace_period <= 0 ) {
			return;
		}

		$subscription_data  = Helper::get_subscription_data( $subscription_id );
		$next_datetime      = ! empty( $subscription_data['next_date'] ) ? strtotime( $subscription_data['next_date'] ) : 0;
		$grace_end_datetime = $next_datetime + ( (int) $default_grace_period * DAY_IN_SECONDS );

		// If grace period already ended.
		if ( time() >= $grace_end_datetime ) {
			return;
		}

		// Grace period started.
		do_action( 'subscrpt_grace_period_started', $subscription_id );

		subscrpt_write_log( "Subscription #{$subscription_id} grace period started." );

		// Set hook to run when grace period ends.
		$hook = 'subscrpt_scheduled_grace_end';
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_unschedule_action( $hook, [ 'subscription_id' => $subscription_id ] );
			as_schedule_single_action( $grace_end_datetime, $hook, [ 'subscription_id' => $subscription_id ], 'WPSubscription' );
		} else {
			wp_clear_scheduled_hook( $hook, [ $subscription_id ] );
			wp_schedule_single_event( $grace_end_datetime, $hook, [ $subscription_id ] );
		}
	}

	/**
	 * Trigger grace end hook.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function trigger_grace_end_hook( $subscription_id ) {
		subscrpt_write_log( "Subscription #{$subscription_id} grace period ended." );

		// Grace period ended.
		do_action( 'subscrpt_grace_period_ended', $subscription_id );
	}

	/**
	 * Clear grace period schedules.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function clear_grace_period_schedules( $subscription_id ) {
		$hook = 'subscrpt_scheduled_grace_end';
		if ( function_exists( 'as_unschedule_action' ) ) {
			as_unschedule_action( $hook, [ 'subscription_id' => $subscription_id ] );
		}
		wp_clear_scheduled_hook( $hook, [ $subscription_id ] );
	}
}
