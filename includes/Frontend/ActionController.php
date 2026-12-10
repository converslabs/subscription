<?php
/**
 * Handles subscription actions requested from the My Account area.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Frontend;

use SpringDevs\Subscription\Illuminate\Action;
use SpringDevs\Subscription\Illuminate\Cancellation;
use SpringDevs\Subscription\Illuminate\Helper;
use SpringDevs\Subscription\Illuminate\Subscription\Subscription;

/**
 * Class ActionController
 *
 * @package SpringDevs\Subscription\Frontend
 */
class ActionController {

	/**
	 * Initialize the class
	 */
	public function __construct() {
		add_action( 'before_single_subscrpt_content', array( $this, 'control_action_subscrpt' ) );
	}

	/**
	 * Take Subscription Action.
	 */
	public function control_action_subscrpt() {
		if ( ! ( isset( $_GET['subscrpt_id'] ) && isset( $_GET['action'] ) && isset( $_GET['wpnonce'] ) ) ) {
			return;
		}

		$subscrpt_id = sanitize_text_field( wp_unslash( $_GET['subscrpt_id'] ) );
		$action      = sanitize_text_field( wp_unslash( $_GET['action'] ) );
		$wpnonce     = sanitize_text_field( wp_unslash( $_GET['wpnonce'] ) );

		// Nonce check
		if ( ! wp_verify_nonce( $wpnonce, 'subscrpt_nonce' ) ) {
			$error_notice = __( "You don't have permission to modify this subscription. If you believe this is an error, please contact support.", 'subscription' );
			wc_add_notice( $error_notice, 'error' );

			$view_subscription_endpoint = Subscription::get_user_endpoint( 'view_subs' );
			$redirect_url               = wc_get_endpoint_url( $view_subscription_endpoint, $subscrpt_id, wc_get_page_permalink( 'myaccount' ) );
			return wp_safe_redirect( $redirect_url );
		}

		// User check
		$subs_post       = get_post( $subscrpt_id );
		$author_id       = $subs_post ? (int) $subs_post->post_author : 0;
		$current_user_id = get_current_user_id();
		$user_is_admin   = current_user_can( 'manage_options' );
		$is_subscription = $subs_post && 'subscrpt_order' === $subs_post->post_type;

		if ( ! $is_subscription || ( ! $user_is_admin && (int) $author_id !== (int) $current_user_id ) ) {
			$error_notice = __( "You don't have permission to modify this subscription. If you believe this is an error, please contact support.", 'subscription' );
			wc_add_notice( $error_notice, 'error' );

			$view_subscription_endpoint = Subscription::get_user_endpoint( 'view_subs' );
			$redirect_url               = wc_get_endpoint_url( $view_subscription_endpoint, $subscrpt_id, wc_get_page_permalink( 'myaccount' ) );
			return wp_safe_redirect( $redirect_url );
		}

		// Get view subscription endpoint slug.
		$view_subs_endpoint = Subscription::get_user_endpoint( 'view_subs' );

		// Each action the controller runs itself applies only from the statuses its button shows for.
		$allowed_statuses = self::allowed_statuses( $action );
		if ( null !== $allowed_statuses && ! in_array( get_post_status( $subscrpt_id ), $allowed_statuses, true ) ) {
			wc_add_notice( __( 'This action is not available for this subscription.', 'subscription' ), 'error' );
			wp_safe_redirect( wc_get_endpoint_url( $view_subs_endpoint, $subscrpt_id, wc_get_page_permalink( 'myaccount' ) ) );
			exit;
		}

		// Reactivate keeps the current billing period, so it is offered only while that period lasts.
		if ( 'reactivate' === $action && ! self::can_reactivate( (int) $subscrpt_id ) ) {
			wc_add_notice( __( 'The billing period of this subscription has ended, so it can no longer be reactivated. Please purchase the subscription again to continue.', 'subscription' ), 'error' );
			wp_safe_redirect( wc_get_endpoint_url( $view_subs_endpoint, $subscrpt_id, wc_get_page_permalink( 'myaccount' ) ) );
			exit;
		}

		// Check maximum payment limit for renewal-related actions (including early renewal)
		$renewal_actions = apply_filters( 'subscrpt_renewal_actions', array( 'renew', 'renew-on', 'early-renew' ) );
		if ( in_array( $action, $renewal_actions, true ) && subscrpt_is_max_payments_reached( $subscrpt_id ) ) {
			wc_add_notice( __( 'This subscription has reached its maximum payment limit and cannot be renewed further.', 'subscription' ), 'error' );
			wp_safe_redirect( wc_get_endpoint_url( $view_subs_endpoint, $subscrpt_id, wc_get_page_permalink( 'myaccount' ) ) );
			exit;
		}

		if ( 'renew' === $action && ! subscrpt_is_auto_renew_enabled() ) {
			$this->manual_renew_product( $subscrpt_id );
		} elseif ( 'cancelled' === $action ) {
			$status      = get_post_status( $subscrpt_id );
			$user_cancel = get_post_meta( $subscrpt_id, '_subscrpt_user_cancel', true );
			if ( ! Helper::can_user_cancel( $user_cancel ) ) {
				return;
			} elseif ( 'active' === $status ) {
				Action::status( 'pe_cancelled', $subscrpt_id );
			} else {
				Action::status( $action, $subscrpt_id );
			}
		} elseif ( 'reactivate' === $action ) {
			Action::status( 'active', $subscrpt_id );
		} elseif ( 'renew-on' === $action ) {
			update_post_meta( $subscrpt_id, '_subscrpt_auto_renew', 1 );
		} elseif ( 'renew-off' === $action ) {
			update_post_meta( $subscrpt_id, '_subscrpt_auto_renew', 0 );
		} elseif ( 'renew' === $action && subscrpt_is_auto_renew_enabled() ) {
			Helper::create_renewal_order( $subscrpt_id );
		} else {
			// Only actions someone registered are passed on to listeners.
			if ( ! in_array( $action, self::forwarded_actions(), true ) ) {
				wc_add_notice( __( 'This action is not available for this subscription.', 'subscription' ), 'error' );
				wp_safe_redirect( wc_get_endpoint_url( $view_subs_endpoint, $subscrpt_id, wc_get_page_permalink( 'myaccount' ) ) );
				exit;
			}

			// Safety check: If this is any kind of renewal action and limit is reached, block it
			if ( subscrpt_is_max_payments_reached( $subscrpt_id ) &&
				( strpos( $action, 'renew' ) !== false || strpos( $action, 'renewal' ) !== false ) ) {
				wc_add_notice( __( 'This subscription has reached its maximum payment limit and cannot be renewed further.', 'subscription' ), 'error' );
				wp_safe_redirect( wc_get_endpoint_url( $view_subs_endpoint, $subscrpt_id, wc_get_page_permalink( 'myaccount' ) ) );
				exit;
			}

			do_action( 'subscrpt_execute_actions', $subscrpt_id, $action );
		}
		wp_safe_redirect( wc_get_endpoint_url( $view_subs_endpoint, $subscrpt_id, wc_get_page_permalink( 'myaccount' ) ) );
		exit;
	}

	/**
	 * Actions passed on through `subscrpt_execute_actions`.
	 *
	 * Any other action string a request carries is refused before it reaches
	 * listeners. The defaults are the actions add-ons handle today.
	 *
	 * @return string[]
	 */
	public static function forwarded_actions(): array {
		/**
		 * Filters the customer actions passed on through `subscrpt_execute_actions`.
		 *
		 * Add the action name a My Account button sends. Its listener still checks
		 * the subscription's state before acting.
		 *
		 * @param string[] $actions Action names.
		 */
		return (array) apply_filters( 'subscrpt_customer_actions', array( 'early-renew', 'cancel-downgrade', 'box-skip' ) );
	}

	/**
	 * Statuses a subscription must be in for an action this controller runs itself.
	 *
	 * Mirrors the buttons on the subscription page. Actions handled elsewhere,
	 * through `subscrpt_execute_actions`, return null and check their own state.
	 *
	 * @param string $action Action name.
	 *
	 * @return string[]|null
	 */
	public static function allowed_statuses( string $action ): ?array {
		$running = array( 'pending', 'active', 'on_hold', 'on-hold' );

		$map = array(
			'cancelled'  => $running,
			'reactivate' => array( 'pe_cancelled' ),
			'renew'      => array( 'expired' ),
			'renew-on'   => array_merge( $running, array( 'pe_cancelled' ) ),
			'renew-off'  => array_merge( $running, array( 'pe_cancelled' ) ),
		);

		return $map[ $action ] ?? null;
	}

	/**
	 * Whether a pending cancellation can still be reactivated.
	 *
	 * Reactivating keeps the dates already paid for, so it is available only until
	 * the billing period ends or the scheduled cancellation time arrives.
	 *
	 * @param int $subscription_id Subscription ID.
	 *
	 * @return bool
	 */
	public static function can_reactivate( int $subscription_id ): bool {
		if ( 'pe_cancelled' !== get_post_status( $subscription_id ) ) {
			return false;
		}

		$now       = time();
		$next_date = (int) get_post_meta( $subscription_id, '_subscrpt_next_date', true );
		$cancel_at = (int) get_post_meta( $subscription_id, Cancellation::CANCEL_AT_META, true );

		if ( $next_date > 0 && $next_date <= $now ) {
			return false;
		}

		return ! ( $cancel_at > 0 && $cancel_at <= $now );
	}

	/**
	 * Manually Renew Subscription.
	 *
	 * @param Int $subscrpt_id Subscription ID.
	 */
	public function manual_renew_product( $subscrpt_id ) {
		$product_id                = get_post_meta( $subscrpt_id, '_subscrpt_product_id', true );
		$subscription_variation_id = get_post_meta( $subscrpt_id, '_subscrpt_variation_id', true );

		$variation_id = 0;
		if ( isset( $variation_id ) ) {
			$variation_id = $variation_id;
		}

		WC()->cart->empty_cart();

		WC()->cart->add_to_cart(
			$product_id,
			1,
			$variation_id,
			array(),
			array( 'renew_subscrpt' => true )
		);

		// Empty unless the store set one, and wc_add_notice( '' ) renders an empty
		// green box rather than nothing, so only add it when there is a message.
		$cart_notice = subscrpt_get_manual_renew_cart_notice();
		if ( '' !== $cart_notice ) {
			wc_add_notice( $cart_notice, 'success' );
		}
		$this->redirect( wc_get_cart_url() );
	}

	/**
	 * Redirect on URL.
	 *
	 * @param String $url URL.
	 */
	public function redirect( $url ) {
		wp_safe_redirect( esc_url( $url ) );
		exit;
	}
}
