<?php
/**
 * Registers the plugin emails with WooCommerce.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Illuminate;

use SpringDevs\Subscription\Illuminate\Emails\CancellationAdmin;
use SpringDevs\Subscription\Illuminate\Emails\SavedAdmin;
use SpringDevs\Subscription\Illuminate\Emails\StatusChangedAdmin;
use SpringDevs\Subscription\Illuminate\Emails\SubscriptionCancelled;
use SpringDevs\Subscription\Illuminate\Emails\SubscriptionStockPaused;
use SpringDevs\Subscription\Illuminate\Emails\SubscriptionExpired;

/**
 * Class Email
 *
 * @package SpringDevs\Subscription\Illuminate
 */
class Email {

	/**
	 * The constructor method.
	 */
	public function __construct() {
		add_action( 'woocommerce_email_after_order_table', array( $this, 'add_subscription_table' ) );
		add_filter( 'woocommerce_email_classes', array( $this, 'register_emails' ) );

		add_action( 'subscrpt_subscription_expired', array( $this, 'schedule_expired_email' ) );
		add_action( 'subscrpt_send_delayed_expired_email', array( $this, 'send_expired_email' ), 10, 1 );
		add_action( 'subscrpt_subscription_activated', array( $this, 'cancel_pending_expired_email' ) );

		add_action( 'subscrpt_status_changed_admin_email', array( 'WC_Emails', 'send_transactional_email' ), 10, 3 );
		add_action( 'subscrpt_subscription_expired_email', array( 'WC_Emails', 'send_transactional_email' ), 10, 3 );
	}

	/**
	 * Schedule the "subscription expired" email to fire after a short delay.
	 *
	 * @param int $subscription_id Subscription id.
	 * @return void
	 */
	public function schedule_expired_email( int $subscription_id ) {
		$delay_seconds = (int) apply_filters( 'subscrpt_expired_email_delay', HOUR_IN_SECONDS );

		// Zero delay: send immediately.
		if ( $delay_seconds <= 0 ) {
			$this->send_expired_email( $subscription_id );
			return;
		}

		$hook           = 'subscrpt_send_delayed_expired_email';
		$args           = array( $subscription_id );
		$scheduled_time = time() + $delay_seconds;

		// Existing queue check.
		$existing = wp_next_scheduled( $hook, $args );
		if ( $existing ) {
			wp_unschedule_event( $existing, $hook, $args );
		}

		wp_schedule_single_event( $scheduled_time, $hook, $args );
	}

	/**
	 * Fire the delayed "subscription expired" email.
	 *
	 * @param int $subscription_id Subscription id.
	 * @return void
	 */
	public function send_expired_email( int $subscription_id ) {
		if ( 'expired' !== get_post_status( $subscription_id ) ) {
			return;
		}

		WC()->mailer();
		do_action( 'subscrpt_subscription_expired_email_notification', $subscription_id );
	}

	/**
	 * Cancel any pending delayed "subscription expired" email.
	 *
	 * @param int $subscription_id Subscription id.
	 * @return void
	 */
	public function cancel_pending_expired_email( int $subscription_id ) {
		$hook = 'subscrpt_send_delayed_expired_email';
		$args = array( $subscription_id );

		if ( function_exists( 'as_unschedule_action' ) ) {
			as_unschedule_action( $hook, $args );
		}
		wp_clear_scheduled_hook( $hook, $args );
	}

	/**
	 * Register emails.
	 *
	 * @param array $emails Email classes.
	 *
	 * @return array
	 */
	public function register_emails( array $emails ): array {
		$emails['subscrpt_status_changed_admin_email']      = new StatusChangedAdmin();
		$emails['subscrpt_subscription_expired_email']      = new SubscriptionExpired();
		$emails['subscrpt_subscription_cancelled_email']    = new SubscriptionCancelled();
		$emails['subscrpt_subscription_stock_paused_email'] = new SubscriptionStockPaused();

		// The admin cancellation notices are free's reduced stand-ins. Pro ships
		// richer equivalents on the same events, so registering both would list
		// two of each in WooCommerce and mail the store owner twice.
		if ( ! subscrpt_pro_activated() ) {
			$emails['subscrpt_cancellation_admin']       = new CancellationAdmin();
			$emails['subscrpt_cancellation_saved_admin'] = new SavedAdmin();
		}

		return $emails;
	}

	/**
	 * Add subscription sections inside order mail.
	 *
	 * @param \WC_Order $order Order Object.
	 *
	 * @return void
	 */
	public function add_subscription_table( \WC_Order $order ) {
		$histories = Helper::get_subscriptions_from_order( $order->get_id() );

		if ( 0 === count( $histories ) ) {
			return;
		}

		/**
		 * Filter whether order emails show the "Related Subscriptions" box.
		 *
		 * Each history row carries the relation `type`: `renew` or `early-renew`
		 * for a renewal order, `new` for a first order.
		 *
		 * @param bool      $show      Whether to show the box.
		 * @param \WC_Order $order     Order the email is about.
		 * @param object[]  $histories Order-subscription relation rows.
		 */
		if ( ! apply_filters( 'subscrpt_show_email_related_subscriptions', true, $order, $histories ) ) {
			return;
		}

		// Completing the order activates a new subscription. A renewal continues one.
		$has_non_renewal = false;
		foreach ( $histories as $history ) {
			if ( ! self::is_renewal( $history ) ) {
				$has_non_renewal = true;
				break;
			}
		}
		$show_activation_notice = $has_non_renewal && ! $order->has_status( 'completed' );

		include 'views/subscription-table.php';
	}

	/**
	 * Whether a relation row is a renewal.
	 *
	 * @param object $history Order-subscription relation row.
	 *
	 * @return bool
	 */
	private static function is_renewal( $history ): bool {
		return in_array( $history->type, array( 'renew', 'early-renew' ), true );
	}

	/**
	 * Subscription status to show in an order email.
	 *
	 * A renewal's email is sent before the order moves the subscription on, so a
	 * paid renewal would still read as expired. Show the status it leads to.
	 *
	 * @param \WC_Order $order   Order the email is about.
	 * @param object    $history Order-subscription relation row.
	 *
	 * @return string
	 */
	public static function get_display_status( $order, $history ): string {
		$subscription_id = (int) $history->subscription_id;
		$status          = (string) get_post_status( $subscription_id );

		if (
			! self::is_renewal( $history )
			|| ! in_array( $status, array( 'expired', 'pending' ), true )
			|| ! $order->is_paid()
			|| Helper::is_awaiting_offline_payment( $order )
			|| ! self::is_renewal_unapplied( (int) $order->get_id(), $history )
		) {
			return $status;
		}

		// The final installment completes a split payment instead of renewing it.
		if (
			'split_payment' === subscrpt_get_payment_type( $subscription_id )
			&& 0 === subscrpt_get_remaining_payments( $subscription_id )
		) {
			return 'completed';
		}

		return 'active';
	}

	/**
	 * Whether a renewal order has yet to move its subscription on.
	 *
	 * Keeps a resent email for an older renewal on the subscription's real status.
	 *
	 * @param int    $order_id Renewal order id.
	 * @param object $history  Order-subscription relation row.
	 *
	 * @return bool
	 */
	private static function is_renewal_unapplied( int $order_id, $history ): bool {
		$subscription_id = (int) $history->subscription_id;

		// An early renewal waits in its own meta until its order completes.
		if ( 'early-renew' === $history->type ) {
			$waiting = get_post_meta( $subscription_id, '_order_waiting_early_renew_subscrpt_meta', true );
			return is_array( $waiting ) && (int) ( $waiting['order_id'] ?? 0 ) === $order_id;
		}

		return (int) get_post_meta( $subscription_id, '_subscrpt_order_id', true ) === $order_id
			&& (int) get_post_meta( $subscription_id, '_subscrpt_next_date_set_by_order', true ) !== $order_id;
	}
}
