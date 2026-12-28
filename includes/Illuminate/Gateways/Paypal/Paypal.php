<?php
/**
 * PayPal payment gateway.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Illuminate\Gateways\Paypal;

use Exception;
use PHPUnit\TextUI\Help;
use SpringDevs\Subscription\Illuminate\Action;
use SpringDevs\Subscription\Illuminate\Helper;
use SpringDevs\Subscription\Illuminate\Subscription\Subscription;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

/**
 * Class PayPal
 * PayPal Payment Gateway for Subscription Plugin
 *
 * @package SpringDevs\Subscription\Illuminate\Gateways
 */
class Paypal extends \WC_Payment_Gateway {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Sandbox mode.
	 *
	 * @var bool
	 */
	public $sandbox_mode = false;

	/**
	 * PayPal Client ID.
	 *
	 * @var string
	 */
	protected $client_id;

	/**
	 * PayPal Client Secret.
	 *
	 * @var string
	 */
	protected $client_secret;

	/**
	 * PayPal Webhook ID.
	 *
	 * @var string
	 */
	protected $webhook_id;

	/**
	 * API endpoint for PayPal.
	 *
	 * @var string
	 */
	protected $api_endpoint;

	/**
	 * Constructor for the gateway.
	 */
	public function __construct() {
		$this->id                 = 'wp_subscription_paypal';
		$this->has_fields         = false;
		$this->method_title       = __( 'PayPal for WPSubscription', 'subscription' );
		$this->method_description = __( 'Accept wp subscription recurring payments through PayPal. Only WPSubscription is supported.', 'subscription' );
		// `subscrpt_single_subscription_with_products`: one subscription plus regular products in one order.
		$this->supports           = [ 'products', 'subscriptions', 'refunds', 'subscrpt_single_subscription_with_products' ];
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public hook name kept for backward compatibility; renaming it would break existing listeners.
		$this->icon               = apply_filters( 'wp_subscription_paypal_icon', SUBSCRPT_URL . '/assets/images/integrations/paypal.svg' );

		// Load the settings.
		$this->init_form_fields();
		$this->init_settings();

		// Plugin variables.
		$this->enabled     = $this->get_option( 'enabled' );
		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		// PayPal Credentials.
		$this->sandbox_mode = 'yes' === $this->get_option( 'testmode', 'no' );

		if ( $this->sandbox_mode ) {
			$this->client_id     = $this->get_option( 'sandbox_client_id' );
			$this->client_secret = $this->get_option( 'sandbox_client_secret' );
			$this->webhook_id    = $this->get_option( 'sandbox_webhook_id' );
		} else {
			$this->client_id     = $this->get_option( 'client_id' );
			$this->client_secret = $this->get_option( 'client_secret' );
			$this->webhook_id    = $this->get_option( 'webhook_id' );
		}

		// Set Webhook URL.
		$this->update_option( 'webhook_url', $this->get_webhook_url() );

		// Set API endpoint.
		$this->api_endpoint = $this->sandbox_mode ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';

		// Store first instance as the singleton (WooCommerce creates it; blocks integration reuses it).
		if ( null === self::$instance ) {
			self::$instance = $this;
		}

		// Ensure PayPal mapping table exists (create if missing).
		// This handles cases where plugin activation hook may have been skipped.
		try {
			PaypalDB::maybe_create_tables();
		} catch ( \Throwable $e ) {
			subscrpt_write_debug_log( 'PayPal DB ensure failed: ' . $e->getMessage() );
		}

		// Actions.
		$this->init_actions();
	}

	/**
	 * Get the singleton gateway instance.
	 *
	 * Returns the WooCommerce-managed instance when available. Falls back to
	 * creating a new instance only if the gateway has not been loaded yet.
	 *
	 * @return self
	 */
	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialize actions for the gateway.
	 */
	protected function init_actions() {
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );

		// Process order after payment.
		add_action( 'woocommerce_thankyou', [ $this, 'order_received_page' ] );

		// Hide gateway if no wp_subscription products are available.
		add_filter( 'woocommerce_available_payment_gateways', [ $this,'remove_wp_subs_paypal_gateway' ] );

		// WooCommerce webhook.
		add_action( 'woocommerce_api_' . $this->id, [ $this, 'process_webhook' ] );

		// WooCommerce and the blocks integration each create a gateway. Only the first follows
		// the subscription, so PayPal is asked once per change.
		if ( self::$instance !== $this ) {
			return;
		}

		// Do not expire a subscription PayPal is still billing.
		add_filter( 'subscrpt_should_expire_subscription', [ $this, 'maybe_hold_expiry' ], 10, 2 );

		// Keep PayPal as the payment method on renewal orders.
		add_filter( 'subscrpt_before_saving_renewal_order', [ $this, 'copy_payment_method_to_renewal' ], 10, 3 );

		// Pause billing while a cancellation is pending, and start it again if the customer stays.
		add_action( 'subscrpt_subscription_pending_cancellation', [ $this, 'suspend_on_pending_cancellation' ] );
		add_action( 'subscrpt_subscription_resumed', [ $this, 'activate_on_resume' ] );

		// Cancel subscription.
		add_action( 'subscrpt_subscription_expired', [ $this, 'handle_subscription_cancellation' ] );
		add_action( 'subscrpt_subscription_cancelled', [ $this, 'handle_subscription_cancellation' ] );
	}

	/**
	 * Initialize Gateway Settings Form Fields.
	 */
	public function init_form_fields() {
		// Gateway settings styles.
		wp_enqueue_style( 'wp-subscription-gateway-settings', SUBSCRPT_ASSETS . '/css/gateway.css', [], SUBSCRPT_VERSION, 'all' );

		// Settings JS.
		wp_enqueue_script( 'wp-subscription-gateway-settings-script', SUBSCRPT_ASSETS . '/js/gateway.js', [ 'jquery', 'wp-i18n' ], SUBSCRPT_VERSION, true );
		wp_set_script_translations( 'wp-subscription-gateway-settings-script', 'subscription', SUBSCRPT_PATH . '/languages' );

		// Live/Sandbox toggle script.
		wp_enqueue_script( 'wp-subscription-gateway-settings-toggle-script', SUBSCRPT_ASSETS . '/js/gateway_options_toggler.js', [ 'jquery' ], SUBSCRPT_VERSION, true );

		$this->form_fields = [
			'enabled'                    => [
				'title'       => __( 'Enable/Disable', 'subscription' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable PayPal for WPSubscription', 'subscription' ),
				'default'     => 'no',
				'description' => __( 'Enable or Disable PayPal for WPSubscription payment gateway', 'subscription' ),
				'desc_tip'    => true,
				'class'       => 'wpsubs-toggle',
			],
			'testmode'                   => [
				'title'       => __( 'Test Mode', 'subscription' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable PayPal Sandbox', 'subscription' ),
				'default'     => 'no',
				'description' => __( 'PayPal sandbox can be used to test payments without using real money.', 'subscription' ),
				'desc_tip'    => true,
				'class'       => 'wpsubs-toggle',
			],

			'title'                      => [
				'title'       => __( 'Title', 'subscription' ),
				'type'        => 'text',
				'description' => __( 'This controls the title which the user sees during checkout.', 'subscription' ),
				'default'     => __( 'PayPal', 'subscription' ),
				'desc_tip'    => true,
			],
			'description'                => [
				'title'       => __( 'Description', 'subscription' ),
				'type'        => 'textarea',
				'description' => __( 'This controls the description which the user sees during checkout.', 'subscription' ),
				'default'     => __( 'Pay via PayPal; you can pay with your credit card if you do not have a PayPal account.', 'subscription' ),
				'desc_tip'    => true,
				'css'         => 'width: 400px; height: 75px;',
			],

			'paypal_creds_title'         => [
				'title'       => __( 'PayPal Credentials', 'subscription' ),
				'type'        => 'title',
				'description' => '',
				'class'       => 'wpsubs-paypal-live-creds',
			],
			'paypal_sandbox_creds_title' => [
				'title'       => __( 'PayPal Sandbox Credentials', 'subscription' ),
				'type'        => 'title',
				'description' => '',
				'class'       => 'wpsubs-paypal-sandbox-creds',
			],

			'paypal_creds_desc'          => [
				'title'       => '',
				'type'        => 'title',
				'description' => sprintf(
					// Translators: %1$s is the link to PayPal developer account, %2$s is the link to My Apps & Credentials.
					__( 'Create a <a href="%1$s" target="_blank">PayPal developer account</a>, go to <a href="%2$s" target="_blank">My Apps & Credentials</a>, select the toggle ( Sandbox or Live ), create an app, and copy <b>Client ID</b> and <b>Secret</b>.', 'subscription' ),
					'https://developer.paypal.com',
					'https://developer.paypal.com/dashboard/applications'
				),
			],
			'email'                      => [
				'title'       => __( 'Email', 'subscription' ),
				'type'        => 'email',
				'description' => __( 'PayPal Email Address (used to receive payments)', 'subscription' ),
				'default'     => '',
				'desc_tip'    => true,
			],

			// Live Credentials.
			'client_id'                  => [
				'title'       => __( 'Client ID', 'subscription' ),
				'type'        => 'password',
				'description' => __( 'Enter your PayPal Client ID copied from PayPal Apps & Credentials.', 'subscription' ),
				'default'     => '',
				'desc_tip'    => true,
				'class'       => 'wpsubs-paypal-live-creds',
			],
			'client_secret'              => [
				'title'       => __( 'Secret', 'subscription' ),
				'type'        => 'password',
				'description' => __( 'Enter your PayPal Secret copied from PayPal Apps & Credentials.', 'subscription' ),
				'default'     => '',
				'desc_tip'    => true,
				'class'       => 'wpsubs-paypal-live-creds',
			],
			'webhook_id'                 => [
				'title'       => __( 'Webhook ID', 'subscription' ),
				'type'        => 'password',
				'description' => __( 'Enter your Webhook ID copied from PayPal Apps & Credentials for webhook validation.', 'subscription' ),
				'default'     => '',
				'desc_tip'    => true,
				'class'       => 'wpsubs-paypal-live-creds',
			],

			// Sandbox Credentials.
			'sandbox_client_id'          => [
				'title'       => __( 'Client ID', 'subscription' ),
				'type'        => 'password',
				'description' => __( 'Enter your PayPal Client ID copied from PayPal Apps & Credentials.', 'subscription' ),
				'default'     => '',
				'desc_tip'    => true,
				'class'       => 'wpsubs-paypal-sandbox-creds',
			],
			'sandbox_client_secret'      => [
				'title'       => __( 'Secret', 'subscription' ),
				'type'        => 'password',
				'description' => __( 'Enter your PayPal Secret copied from PayPal Apps & Credentials.', 'subscription' ),
				'default'     => '',
				'desc_tip'    => true,
				'class'       => 'wpsubs-paypal-sandbox-creds',
			],
			'sandbox_webhook_id'         => [
				'title'       => __( 'Webhook ID', 'subscription' ),
				'type'        => 'password',
				'description' => __( 'Enter your Webhook ID copied from PayPal Apps & Credentials for webhook validation.', 'subscription' ),
				'default'     => '',
				'desc_tip'    => true,
				'class'       => 'wpsubs-paypal-sandbox-creds',
			],

			'webhook_url'                => [
				'title'       => __( 'Webhook URL', 'subscription' ),
				'type'        => 'text',
				'description' => __( '<p>In the <strong style="color:#1d4ed8">Apps & Credentials</strong> page of PayPal developer account open the newly created application and click <strong style="color:#1d4ed8">Add Webhook</strong> button.<br> On the <strong>Webhook URL</strong> field use this webhook link', 'subscription' ),
				'default'     => $this->get_webhook_url(),
				'disabled'    => true,
				'class'       => 'wpsubs-webhook-url',
			],
		];
	}

	/**
	 * Check if paypal can be used for the currency selected in the store.
	 *
	 * @return boolean
	 */
	public function is_currency_supported() {
		return in_array(
			get_woocommerce_currency(),
			apply_filters(
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public hook name kept for backward compatibility; renaming it would break existing listeners.
				'wp_subs_paypal_supported_currencies',
				[ 'AUD', 'BRL', 'CAD', 'MXN', 'NZD', 'HKD', 'SGD', 'USD', 'EUR', 'JPY', 'NOK', 'CZK', 'DKK', 'HUF', 'ILS', 'MYR', 'PHP', 'PLN', 'SEK', 'CHF', 'TWD', 'THB', 'GBP', 'RUB', 'INR' ]
			),
			true
		);
	}

	/**
	 * Show admin options is valid for use.
	 *
	 * @since 1.0.0
	 */
	public function admin_options() {
		if ( $this->is_currency_supported() ) {
			parent::admin_options();
		} else {
			$currency_not_supported_message = sprintf(
				// Translators: %s is the title of the payment gateway.
				__( '<strong>%s</strong> options are disabled. PayPal Standard does not support your store currency.', 'subscription' ),
				$this->title
			);

			?>
			<div class="inline error">
				<p>
					<?php echo wp_kses_post( $currency_not_supported_message ); ?>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * Get webhook URL for PayPal.
	 */
	public function get_webhook_url(): string {
		return add_query_arg( 'wc-api', $this->id, trailingslashit( get_home_url() ) );
	}

	/**
	 * Process order after payment received.
	 *
	 * @param int $order_id Order ID.
	 */
	public function order_received_page( $order_id ) {
		if ( ! is_order_received_page() || empty( $order_id ) ) {
			return;
		}

		$order = wc_get_order( $order_id );

		// Return if order is not valid.
		if ( ! $order || empty( $order ) ) {
			return;
		}
		// Return if the order is not using WPSUBS PayPal.
		if ( $order->get_payment_method() !== $this->id ) {
			return;
		}

		// Return if the order is already completed.
		if ( 'completed' === $order->get_status() ) {
			// Translators: %d is the order ID.
			$log_message = sprintf( __( 'Order %d was already completed. Skipping PayPal check.', 'subscription' ), $order_id );
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message );
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		// ? We are checking $_GET parameters directly from PayPal redirect, nonce is not applicable here.
		$paypal_subscription_id = isset( $_GET['subscription_id'] ) ? sanitize_text_field( wp_unslash( $_GET['subscription_id'] ) ) : '';
		$paypal_ba_token        = isset( $_GET['ba_token'] ) ? sanitize_text_field( wp_unslash( $_GET['ba_token'] ) ) : '';
		$paypal_token           = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$paypal_payment_approved = false;
		$paypal_billing_active   = false;

		$stored_subscription_id = $order->get_meta( $this->get_meta_key( 'subscription_id' ), true );

		// OLD key migration.
		// If no data check if the data exists with the old key. And update if necessary.
		// ? Dev note: Remove after JAN 1, 2026.
		if ( empty( $stored_subscription_id ) ) {
			$stored_subscription_id = $order->get_meta( '_wp_subs_paypal_subscription_id', true );

			if ( ! empty( $stored_subscription_id ) ) {
				$order->update_meta_data( $this->get_meta_key( 'subscription_id' ), $stored_subscription_id );
				$order->save();
			}
		}

		// The return URL only names a subscription; the order's own record decides which one counts.
		$paypal_subscription_data = null;
		if ( ! self::is_paypal_resource_id( $paypal_subscription_id ) || $paypal_subscription_id === $stored_subscription_id ) {
			$paypal_subscription_id = $stored_subscription_id;
		} else {
			$paypal_subscription_data = $this->get_paypal_subscription( $paypal_subscription_id );

			if ( ! $paypal_subscription_data || ! self::paypal_custom_id_matches( $paypal_subscription_data->custom_id ?? '', $order ) ) {
				$paypal_subscription_id   = $stored_subscription_id;
				$paypal_subscription_data = null;
			}
		}

		if ( ! empty( $paypal_subscription_id ) ) {
			if ( ! $paypal_subscription_data ) {
				$paypal_subscription_data = $this->get_paypal_subscription( $paypal_subscription_id );
			}

			if ( $paypal_subscription_data && in_array( $paypal_subscription_data->status ?? '', [ 'ACTIVE', 'APPROVED' ], true ) ) {
				$paypal_payment_approved = true;
				$paypal_billing_active   = true;

				if ( $paypal_subscription_id !== $stored_subscription_id ) {
					$order->update_meta_data( $this->get_meta_key( 'subscription_id' ), $paypal_subscription_id );
					$order->save();
				}
			}
		}

		// Fallback to check PayPal Order if Subscription is not available. It must be one PayPal made for this order.
		if ( ! $paypal_payment_approved && self::is_paypal_resource_id( $paypal_token ) ) {
			$paypal_order_data = $this->get_paypal_order( $paypal_token );

			if (
				$paypal_order_data
				&& in_array( $paypal_order_data->status ?? '', [ 'APPROVED', 'COMPLETED' ], true )
				&& self::paypal_order_belongs_to( $paypal_order_data, $order )
			) {
				$paypal_payment_approved = true;
			}
		}

		if ( $paypal_payment_approved ) {
			$order->update_status( 'completed', __( 'PayPal payment completed successfully.', 'subscription' ) );
			$order->save();

			// Pre-populate mapping table so the first webhook can resolve without the slow order-meta fallback query.
			if ( ! empty( $paypal_subscription_id ) ) {
				$subscriptions = Helper::get_subscriptions_from_order( $order_id );
				$subscription  = ! empty( $subscriptions ) ? reset( $subscriptions ) : null;

				if ( ! $subscription ) {
					foreach ( $order->get_items() as $item ) {
						$tmp = Helper::get_subscription_from_order_item_id( $item->get_id() );
						if ( ! empty( $tmp ) ) {
							$subscription = $tmp;
							break;
						}
					}
				}

				if ( $subscription ) {
					PaypalDB::upsert_mapping(
						$paypal_subscription_id,
						(int) $subscription->subscription_id,
						(int) $order_id
					);

					// The order activated the subscription, so the activation webhook may find nothing left to change.
					if ( $paypal_billing_active ) {
						$this->set_paypal_status( (int) $subscription->subscription_id, 'active' );
					}
				}
			}
		}
	}

	/**
	 * Whether a value has the shape of a PayPal subscription or order id.
	 *
	 * PayPal ids are upper-case letters, digits and hyphens. Anything else is not
	 * one, and must not be put into an API URL.
	 *
	 * @param mixed $id Candidate id.
	 */
	public static function is_paypal_resource_id( $id ): bool {
		return is_string( $id ) && 1 === preg_match( '/^[A-Z0-9-]{1,64}$/', $id );
	}

	/**
	 * Whether a PayPal `custom_id` names this WooCommerce order, by id or key.
	 *
	 * @param mixed    $custom_id `custom_id` PayPal returned.
	 * @param WC_Order $order     Order.
	 */
	public static function paypal_custom_id_matches( $custom_id, $order ): bool {
		$custom_id = is_scalar( $custom_id ) ? (string) $custom_id : '';
		if ( '' === $custom_id ) {
			return false;
		}

		return (string) $order->get_id() === $custom_id || (string) $order->get_order_key() === $custom_id;
	}

	/**
	 * Whether a PayPal checkout order was made for this WooCommerce order.
	 *
	 * @param object   $paypal_order PayPal order data.
	 * @param WC_Order $order        Order.
	 */
	public static function paypal_order_belongs_to( $paypal_order, $order ): bool {
		foreach ( (array) ( $paypal_order->purchase_units ?? [] ) as $unit ) {
			foreach ( [ 'custom_id', 'invoice_id', 'reference_id' ] as $field ) {
				if ( self::paypal_custom_id_matches( $unit->$field ?? '', $order ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Remove PayPal gateway if no wp_subscription products are in checkout.
	 *
	 * @param array $available_gateways Available gateways.
	 */
	public function remove_wp_subs_paypal_gateway( $available_gateways ) {
		if ( ! is_checkout() || ! is_array( $available_gateways ) || empty( $available_gateways ) ) {
			return $available_gateways;
		}

		$has_subs_in_cart = false;
		$cart_items       = WC()->cart->cart_contents;
		foreach ( $cart_items as $cart_item ) {
			if (
				isset( $cart_item['subscription'] ) ||
				$cart_item['data']->get_meta( '_subscrpt_enabled' )
			) {
				$has_subs_in_cart = true;
				break;
			}
		}

		if ( ! $has_subs_in_cart && isset( $available_gateways[ $this->id ] ) ) {
			unset( $available_gateways[ $this->id ] );
		}

		return $available_gateways;
	}

	/**
	 * Process webhook from PayPal.
	 */
	public function process_webhook() {
		// Get raw webhook data.
		$raw_body = file_get_contents( 'php://input' );
		$headers  = function_exists( 'getallheaders' ) ? (array) getallheaders() : [];

		if ( empty( $raw_body ) ) {
			subscrpt_write_log( 'PayPal webhook data is empty.' );
			subscrpt_write_debug_log( 'PayPal - process_webhook EMPTY' );
			wp_die( 'PayPal webhook data is empty.', '400 Bad Request', [ 'response' => 400 ] );
		}

		// Verify webhook.
		$this->verify_webhook( $headers, $raw_body );

		// Decode webhook data.
		$webhook_data = json_decode( $raw_body, true );

		// Get event type from webhook data.
		$event = isset( $webhook_data['event_type'] ) ? sanitize_text_field( $webhook_data['event_type'] ) : '';

		// Supported transaction events.
		$transaction_events = [
			'PAYMENT.SALE.COMPLETED',
			'PAYMENT.SALE.REFUNDED',
		];

		// Supported subscription events.
		$subscription_events = [
			'BILLING.SUBSCRIPTION.ACTIVATED',
			'BILLING.SUBSCRIPTION.UPDATED',
			'BILLING.SUBSCRIPTION.EXPIRED',
			'BILLING.SUBSCRIPTION.SUSPENDED',
			'BILLING.SUBSCRIPTION.CANCELLED',
		];

		// Get subscription ID from webhook data.
		$paypal_subscription_id = isset( $webhook_data['resource']['billing_agreement_id'] )
			? sanitize_text_field( $webhook_data['resource']['billing_agreement_id'] )
			: ( isset( $webhook_data['resource']['id'] ) ? sanitize_text_field( $webhook_data['resource']['id'] ) : null );

		// Look up WP subscription ID from the PayPal mapping table.
		$wpsubs_id = ! empty( $paypal_subscription_id ) ? PaypalDB::get_subscription_by_paypal_id( $paypal_subscription_id ) : null;

		// If no WP subscription ID found, try to find the order using the PayPal subscription ID in order meta.
		if ( empty( $wpsubs_id ) && ! empty( $paypal_subscription_id ) ) {
			$chk_orders = wc_get_orders(
				[
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Required for this lookup.
					'meta_key'   => $this->get_meta_key( 'subscription_id' ),
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Required for this lookup.
					'meta_value' => $paypal_subscription_id,
					'limit'      => 1,
				]
			);

			$chk_order         = ! empty( $chk_orders ) ? reset( $chk_orders ) : null;
			$chk_subscriptions = $chk_order ? Helper::get_subscriptions_from_order( $chk_order->get_id() ) : null;
			$chk_subscription  = ! empty( $chk_subscriptions ) ? reset( $chk_subscriptions ) : null;

			if ( ! $chk_subscription && $chk_order ) {
				foreach ( $chk_order->get_items() as $item ) {
					$tmp = Helper::get_subscription_from_order_item_id( $item->get_id() );
					if ( ! empty( $tmp ) ) {
						$chk_subscription = $tmp;
						break;
					}
				}
			}

			// Update mapping table.
			if ( ! empty( $chk_subscription ) ) {
				PaypalDB::upsert_mapping(
					$paypal_subscription_id,
					(int) $chk_subscription->subscription_id,
					(int) $chk_order->get_id()
				);
				$wpsubs_id = (int) $chk_subscription->subscription_id;
			}
		}

		// Order object.
		$order = null;

		// Get transaction ID from webhook data.
		$transaction_id = isset( $webhook_data['resource']['sale_id'] )
			? sanitize_text_field( $webhook_data['resource']['sale_id'] )
			: ( isset( $webhook_data['resource']['id'] ) ? sanitize_text_field( $webhook_data['resource']['id'] ) : '' );

		// Get order by Transaction ID.
		if ( ! empty( $transaction_id ) ) {
			$orders = wc_get_orders( [ 'transaction_id' => $transaction_id ] );

			if ( ! empty( $orders ) ) {
				$order = reset( $orders );
			}
		}

		// Get parent order if the order is a refund order action.
		if ( $order && strpos( get_class( $order ), 'OrderRefund' ) ) {
			$parent_id = $order->get_parent_id() ?? null;

			if ( $parent_id ) {
				$order = wc_get_order( $parent_id );
			}
		}

		// Gate ALL events when both $order and $wpsubs_id are unresolved — return 425 so PayPal
		// retries. Previously this guard was subscription-events-only; transaction events (e.g.
		// PAYMENT.SALE.COMPLETED) fell through and returned a 404 which PayPal treats as a
		// permanent failure and never retries, leaving the renewal order in "pending" forever.
		if ( empty( $order ) && empty( $wpsubs_id ) ) {
			$log_message = sprintf(
				// translators: %s: event name.
				__( 'PayPal webhook received [%s]. Order not found. Queuing for retry.', 'subscription' ),
				$event,
			);
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $webhook_data ) );
			wp_die( esc_html( $log_message ), '425 Too Early', array( 'response' => 425 ) );
		}

		// Finally, handle the webhook.
		if ( in_array( $event, $transaction_events, true ) ) {
			$this->handle_transaction_event( $webhook_data, $order, $transaction_id, $paypal_subscription_id, $wpsubs_id );
		} elseif ( in_array( $event, $subscription_events, true ) ) {
			$this->handle_subscription_event( $webhook_data, $order, $transaction_id, $paypal_subscription_id, $wpsubs_id );
		} else {
			$log_message = sprintf(
				// translators: %1$s: alert name; %2$s: order id.
				__( 'PayPal webhook received [%s]. No actions taken.', 'subscription' ),
				$event,
			);
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $webhook_data ) );
			wp_die( esc_html( $log_message ), '200 success', array( 'response' => 200 ) );
		}
	}

	/**
	 * Verify webhook data from PayPal.
	 *
	 * @param array  $headers       Headers from the request.
	 * @param string $raw_body Webhook raw body from PayPal.
	 */
	public function verify_webhook( array $headers, string $raw_body ) {
		// The webhook ID is part of the signed message; without it any signature is meaningless.
		if ( empty( $this->webhook_id ) ) {
			subscrpt_write_log( 'PayPal webhook: Webhook ID is not configured. Cannot verify webhook.' );
			wp_die( 'Error: Webhook ID not configured. Cannot verify webhook.', '403 Forbidden', array( 'response' => 403 ) );
		}

		// Get PayPal Access Token.
		$access_token = $this->get_paypal_access_token();
		if ( ! $access_token ) {
			subscrpt_write_log( 'PayPal webhook: Access Token unavailable.' );
			wp_die( 'Error: Access token not available. Cannot verify webhook.', '401 Unauthorized', array( 'response' => 401 ) );
		}

		// Header names arrive in any case (lowercase over HTTP/2), so look them up upper-cased.
		$headers = array_change_key_case( $headers, CASE_UPPER );

		// Prepare the request data to verify the webhook.
		$payload = [
			'auth_algo'         => $headers['PAYPAL-AUTH-ALGO'] ?? '',
			'cert_url'          => $headers['PAYPAL-CERT-URL'] ?? '',
			'transmission_id'   => $headers['PAYPAL-TRANSMISSION-ID'] ?? '',
			'transmission_sig'  => $headers['PAYPAL-TRANSMISSION-SIG'] ?? '',
			'transmission_time' => $headers['PAYPAL-TRANSMISSION-TIME'] ?? '',
			'webhook_id'        => $this->webhook_id ?? '',
			'webhook_event'     => $raw_body,
		];

		// Verify webhook via REST API.
		$verified = $this->verify_paypal_webhook_rest_api( $payload, $raw_body, $access_token );

		if ( ! $verified ) {
			// Fallback to manual method if REST API verification fails.
			subscrpt_write_log( 'PayPal webhook REST API verification failed. Retrying with manual verification.' );

			$verified = $this->verify_paypal_webhook_manual( $payload, $raw_body );
		}

		if ( ! $verified ) {
			subscrpt_write_log( 'PayPal webhook verification failed.' );
			subscrpt_write_debug_log( 'Webhook verification failed for data: ' . sanitize_text_field( $raw_body ) );
			wp_die( 'Error: PayPal webhook verification failed.', '403 Forbidden', array( 'response' => 403 ) );
		}
	}

	/**
	 * Verify PayPal webhook with REST API.
	 *
	 * @param array  $payload       Payload data for verification.
	 * @param string $raw_body Webhook raw body from PayPal.
	 * @param string $access_token  PayPal Access Token.
	 */
	protected function verify_paypal_webhook_rest_api( array $payload, string $raw_body, string $access_token ): bool {
		// Fix the webhook_event to be an array.
		$payload['webhook_event'] = json_decode( $raw_body, true );

		// Verify webhook signature via PayPal REST API.
		try {
			$url  = $this->api_endpoint . '/v1/notifications/verify-webhook-signature';
			$args = [
				'method'  => 'POST',
				'headers' => [
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( $payload ),
			];

			$response            = wp_remote_post( $url, $args );
			$response_data       = json_decode( wp_remote_retrieve_body( $response ), true );
			$verification_status = $response_data['verification_status'] ?? null;

			if ( empty( $verification_status ) || 'success' !== strtolower( $verification_status ) ) {
				subscrpt_write_debug_log( 'PayPal Webhook Verification: ' . wp_json_encode( $response_data ) );
				return false;
			}

			return ( 'success' === strtolower( $verification_status ) ) ? true : false;

		} catch ( Exception $e ) {
			$log_message = 'PayPal Webhook Verification Failed: ' . $e->getMessage();
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message );
			return false;
		}
	}

	/**
	 * Verify PayPal webhook manually (self verification).
	 *
	 * @param array  $payload       Payload data for verification.
	 * @param string $raw_body Webhook raw body from PayPal.
	 */
	protected function verify_paypal_webhook_manual( array $payload, string $raw_body ): bool {
		// Enforce CRC32 for 32-bit systems (edge case)
		$crc = sprintf( '%u', crc32( $raw_body ) );

		// Build Message
		$message = implode(
			'|',
			[
				$payload['transmission_id'],
				$payload['transmission_time'],
				$payload['webhook_id'],
				$crc,
			]
		);

		// Only ever fetch a certificate PayPal itself serves.
		$cert_url = (string) $payload['cert_url'];
		if ( ! self::is_paypal_cert_url( $cert_url ) ) {
			subscrpt_write_log( 'PayPal webhook manual verification: rejected certificate URL ' . esc_url_raw( $cert_url ) );
			return false;
		}

		// Fetch & cache cert
		$cache_key = 'paypal_cert_' . md5( $cert_url );

		$cert_pem = get_transient( $cache_key );

		if ( ! $cert_pem ) {
			$response = wp_safe_remote_get( $cert_url, [ 'timeout' => 20 ] );
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				return false;
			}

			$cert_pem = wp_remote_retrieve_body( $response );
			if ( ! self::is_valid_paypal_cert( $cert_pem ) ) {
				subscrpt_write_log( 'PayPal webhook manual verification: certificate is not a valid PayPal certificate.' );
				return false;
			}

			set_transient( $cache_key, $cert_pem, DAY_IN_SECONDS );
		}

		if ( empty( $cert_pem ) ) {
			return false;
		}

		// Signature
		$signature = base64_decode( $payload['transmission_sig'], true );

		if ( false === $signature ) {
			return false;
		}

		// Final verification
		$verified = openssl_verify(
			$message,
			$signature,
			$cert_pem,
			OPENSSL_ALGO_SHA256
		);

		return ( 1 === $verified );
	}

	/**
	 * Whether a webhook certificate URL points at PayPal's certificate endpoint.
	 *
	 * @param string $cert_url Certificate URL from the `PAYPAL-CERT-URL` header.
	 */
	public static function is_paypal_cert_url( string $cert_url ): bool {
		$parts = wp_parse_url( $cert_url );

		if ( empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		if ( isset( $parts['port'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}

		$host = strtolower( $parts['host'] );
		if ( '.paypal.com' !== substr( $host, -11 ) ) {
			return false;
		}

		return 0 === strpos( $parts['path'] ?? '', '/v1/notifications/certs/' );
	}

	/**
	 * Whether a PEM certificate parses and is inside its validity window.
	 *
	 * Origin is proven by is_paypal_cert_url() plus TLS verification on the fetch.
	 *
	 * @param string $cert_pem PEM encoded certificate.
	 */
	public static function is_valid_paypal_cert( string $cert_pem ): bool {
		if ( '' === $cert_pem || ! function_exists( 'openssl_x509_parse' ) ) {
			return false;
		}

		$cert = openssl_x509_parse( $cert_pem );
		if ( empty( $cert ) ) {
			return false;
		}

		$now = time();

		return ! empty( $cert['validFrom_time_t'] ) && ! empty( $cert['validTo_time_t'] )
			&& $now >= $cert['validFrom_time_t'] && $now <= $cert['validTo_time_t'];
	}

	/**
	 * Process Payment.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		$result = $this->process_paypal_payment( $order );

		// WooCommerce shows checkout notices, not the result's message, so a failed
		// payment would otherwise only show its generic "error processing" notice.
		if ( 'success' !== ( $result['result'] ?? '' ) && ! empty( $result['response'] ) ) {
			wc_add_notice( $result['response'], 'error' );
		}

		return $result;
	}

	/**
	 * Process payments in PayPal.
	 *
	 * @param WC_Order $order The order object.
	 */
	protected function process_paypal_payment( WC_Order $order ): array {
		// Get PayPal Access Token.
		$access_token = $this->get_paypal_access_token();
		if ( ! $access_token ) {
			return [
				'result'   => 'error',
				'redirect' => '',
				'response' => 'PayPal payment failed. Please try again.',
			];
		}

		// Pick the subscription line. The order may also hold regular products
		// (a mixed cart), which are charged once at signup through the setup fee.
		$order_item = null;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			// A line is a subscription when checkout recorded one for it; a plan
			// product bought one-time has no relation and is a regular product.
			if ( ! Helper::get_subscription_from_order_item_id( $item->get_id() ) ) {
				continue;
			}

			if ( $order_item ) {
				return [
					'result'   => 'error',
					'redirect' => '',
					'response' => __( 'PayPal can only bill one subscription per order. Please check out each subscription separately.', 'subscription' ),
				];
			}

			$order_item = $item;
		}

		// No subscription line found: keep the previous behaviour and use the first item.
		if ( ! $order_item ) {
			$order_items = $order->get_items();
			$order_item  = ! empty( $order_items ) ? reset( $order_items ) : null;
		}

		// Get WooCommerce Product.
		$wc_product_id   = null;
		$wc_variation_id = null;
		$wc_product      = null;
		if ( $order_item && $order_item instanceof WC_Order_Item_Product ) {
			$wc_product_id   = $order_item->get_product_id();
			$wc_variation_id = $order_item->get_variation_id();
			$wc_product      = wc_get_product( $wc_product_id );
		}

		if ( ! $wc_product ) {
			return [
				'result'   => 'error',
				'redirect' => '',
				'response' => 'Invalid product in order. Please check the order details.',
			];
		}

		// A PayPal plan bills one unit per cycle (its quantity_supported is off).
		if ( Helper::get_subscription_from_order_item_id( $order_item->get_id() ) && $order_item->get_quantity() > 1 ) {
			return [
				'result'   => 'error',
				'redirect' => '',
				'response' => __( 'PayPal can only bill one unit of a subscription. Please set the subscription quantity to 1, or choose another payment method.', 'subscription' ),
			];
		}

		// Get PayPal Product ID.
		$paypal_product_id = $this->get_paypal_product_id( $wc_product_id, $access_token );

		if ( ! $paypal_product_id ) {
			return [
				'result'   => 'error',
				'redirect' => '',
				'response' => 'PayPal payment failed. Please try again. (Failed to get PayPal product ID)',
			];
		}

		// What PayPal must charge for this order: the first charge equals the order
		// total, renewals carry recurring coupons, and the trial is the one checkout gave.
		$plan_product = $wc_variation_id ? wc_get_product( $wc_variation_id ) : $wc_product;
		$schedule     = $plan_product ? $this->get_billing_schedule( $order, $plan_product, $order_item ) : null;

		if ( ! $schedule ) {
			return [
				'result'   => 'error',
				'redirect' => '',
				'response' => __( 'PayPal cannot bill this order total. Please choose another payment method or check out the subscription separately.', 'subscription' ),
			];
		}

		$plan_shape = [
			'free_first' => $schedule['free_first'],
			'intro'      => null !== $schedule['intro'],
		];

		// Get PayPal Plan ID.
		$paypal_plan_id = $this->get_paypal_plan_id( $wc_product_id, $wc_variation_id, $paypal_product_id, $access_token, $order_item, $plan_shape );

		if ( ! $paypal_plan_id ) {
			return [
				'result'   => 'error',
				'redirect' => '',
				'response' => 'PayPal payment failed. Please try again. (Failed to get PayPal plan ID)',
			];
		}

		// Get return URL.
		$return_url = $this->get_return_url( $order );
		$return_url = wp_http_validate_url( $return_url ) ? $return_url : home_url( $return_url );

		// Create Subscription in PayPal.
		$paypal_subscription_data = [
			'plan_id'             => $paypal_plan_id,
			'custom_id'           => (string) $order->get_id(),
			'application_context' => [
				'return_url' => $return_url,
				'cancel_url' => $order->get_cancel_order_url(),
			],
		];

		// Per-subscription values on top of the stored plan, which is shared by every
		// buyer of the product and is not changed. The setup fee carries the signup fee,
		// shipping, tax, fees and any regular products on the order (charged once).
		$currency      = get_woocommerce_currency();
		$terms         = $this->get_billing_terms( $plan_product, $order_item );
		$plan_override = [
			'payment_preferences' => [
				'setup_fee' => [
					'value'         => self::format_paypal_amount( $schedule['setup_fee'], $currency ),
					'currency_code' => $currency,
				],
			],
		];

		$cycle_overrides = self::build_cycle_overrides( $schedule, $terms['price'], $terms['total_cycles'], $currency );
		if ( $cycle_overrides ) {
			$plan_override['billing_cycles'] = $cycle_overrides;
		}

		$paypal_subscription_data['plan'] = $plan_override;

		$paypal_subscription = $this->create_paypal_subscription( $paypal_subscription_data, $access_token );

		if ( empty( $paypal_subscription->id ?? null ) ) {
			return [
				'result'   => 'error',
				'redirect' => '',
				'response' => 'PayPal payment failed. Please try again. (Failed to create PayPal subscription)',
			];
		}

		// Save PayPal Subscription ID in order meta.
		$order->update_meta_data( $this->get_meta_key( 'subscription_id' ), $paypal_subscription->id );
		$order->save();

		// Get payment link.
		$paypal_subscription_pay_link = null;
		foreach ( ( $paypal_subscription->links ?? [] ) as $link_obj ) {
			if ( 'approve' === $link_obj->rel ) {
				$paypal_subscription_pay_link = $link_obj->href;
				break;
			}
		}

		if ( empty( $paypal_subscription_pay_link ) ) {
			return [
				'result'   => 'error',
				'redirect' => '',
				'response' => 'PayPal payment failed. Please try again. (Failed to get PayPal subscription approval link)',
			];
		} else {
			return [
				'result'   => 'success',
				'redirect' => $paypal_subscription_pay_link,
			];
		}
	}

	/**
	 * Get PayPal product ID.
	 *
	 * @param int    $wc_product_id WooCommerce Product ID.
	 * @param string $access_token  PayPal Access Token.
	 */
	public function get_paypal_product_id( int $wc_product_id, string $access_token ): ?string {
		$wc_product = wc_get_product( $wc_product_id );

		// Get data from product meta.
		// TODO: add home_url, wc_product_id etc to avoid duplication in paypal.
		$paypal_data = get_post_meta( $wc_product_id, $this->get_meta_key( 'product_data' ), true );

		$paypal_product_id = $paypal_data['product_id'] ?? null;
		$paypal_image_url  = $paypal_data['image_url'] ?? null;

		// If PayPal product ID is not available in meta, get or create a new PayPal product.
		if ( ! $paypal_product_id ) {
			$paypal_product = $this->get_or_create_paypal_product( $wc_product, $access_token );

			if ( $paypal_product ) {
				$paypal_product_id = $paypal_product->id;

				// Save PayPal product ID in WooCommerce product meta.
				$data = [
					'product_id' => $paypal_product->id,
					'image_url'  => $paypal_product->image_url ?? '',
					'home_url'   => $product_data->home_url ?? '',
				];
				update_post_meta( $wc_product_id, $this->get_meta_key( 'product_data' ), $data );
			}
		}

		// TODO: add logic to update image url if changed.
		// $current_image_url = $this->truncate_string( wp_get_attachment_url( $wc_product->get_image_id() ), 2000 );
		// if ( $paypal_product_id && $paypal_image_url !== $current_image_url ) {}

		// Return PayPal product ID or null if not found.
		return $paypal_product_id;
	}

	/**
	 * Get PayPal plan ID.
	 *
	 * @param int    $wc_product_id WooCommerce Product ID.
	 * @param int    $wc_variation_id WooCommerce Variation ID.
	 * @param string $paypal_product_id PayPal Product ID.
	 * @param string $access_token  PayPal Access Token.
	 * @param mixed  $order_item    Order item; when it carries a selected plan, the PayPal plan is built from it.
	 * @param array  $shape         Billing cycle layout, see generate_plan_data().
	 */
	public function get_paypal_plan_id( int $wc_product_id, int $wc_variation_id, string $paypal_product_id, string $access_token, $order_item = null, array $shape = [] ): ?string {
		$wc_product = wc_get_product( $wc_product_id );
		if ( 0 !== $wc_variation_id ) {
			$wc_product = wc_get_product( $wc_variation_id );
		}

		// Generate fingerprint of current critical billing fields (price, currency, interval, trial, signup fee, cycles).
		$fingerprint = $this->generate_plan_fingerprint( $wc_product, $order_item, $shape );

		// Load stored plans array from product meta.
		$stored_plans = get_post_meta( $wc_product_id, $this->get_meta_key( 'plans' ), true );
		if ( ! is_array( $stored_plans ) ) {
			$stored_plans = [];
		}

		// Return the existing plan whose fingerprint matches the current product configuration.
		foreach ( $stored_plans as $plan_entry ) {
			if ( isset( $plan_entry['fingerprint'] ) && $plan_entry['fingerprint'] === $fingerprint ) {
				return $plan_entry['plan_id'];
			}
		}

		// No matching plan found — create a new one for the current configuration.
		$plan_data   = $this->generate_plan_data( $wc_product, $paypal_product_id, $order_item, $shape );
		$paypal_plan = $this->create_paypal_plan( $plan_data, $access_token );

		if ( $paypal_plan ) {
			$stored_plans[] = [
				'plan_id'     => $paypal_plan->id,
				'fingerprint' => $fingerprint,
			];
			update_post_meta( $wc_product_id, $this->get_meta_key( 'plans' ), $stored_plans );
			return $paypal_plan->id;
		}

		return null;
	}

	/**
	 * Get or create PayPal product.
	 *
	 * @param WC_Product $wc_product WooCommerce Product.
	 * @param string     $access_token PayPal Access Token.
	 */
	public function get_or_create_paypal_product( WC_Product $wc_product, string $access_token ) {
		// Prepare product data.
		$product_data = [
			'name'        => $this->truncate_string( $wc_product->get_name(), 126 ),
			'description' => $this->truncate_string( $wc_product->get_short_description(), 256 ),
			'type'        => $wc_product->get_virtual() ? 'DIGITAL' : 'PHYSICAL',
			'image_url'   => $wc_product->get_image_id() ? $this->truncate_string( wp_get_attachment_url( $wc_product->get_image_id() ), 2000 ) : '',
			'home_url'    => $this->truncate_string( get_permalink( $wc_product->get_id() ), 2000 ),
		];

		// TODO: implement logic to find existing PayPal product.
		// $paypal_product = $this->find_paypal_product( $product_data, $access_token );

		// If not found, create a new PayPal product.
		$paypal_product = $this->create_paypal_product( $product_data, $access_token );

		// Return PayPal product or null.
		return $paypal_product;
	}

	/**
	 * Tell whether a sale on a completed order without a transaction ID is a renewal.
	 *
	 * The initial sale is charged at checkout, so it is created within a day of the order.
	 * A free-trial or zero-total order has no initial sale, and a later sale is a renewal.
	 *
	 * @param WC_Order $order        The completed order that has no transaction ID.
	 * @param array    $webhook_data Webhook data from PayPal.
	 */
	private function is_renewal_sale( WC_Order $order, array $webhook_data ): bool {
		if ( (float) $order->get_total() <= 0 ) {
			return true;
		}

		$sale_time   = strtotime( (string) ( $webhook_data['resource']['create_time'] ?? '' ) );
		$order_stamp = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;

		return $sale_time && $order_stamp && ( $sale_time - $order_stamp ) > DAY_IN_SECONDS;
	}

	/**
	 * Copy the PayPal payment method onto a renewal order.
	 *
	 * Hooked to `subscrpt_before_saving_renewal_order`. A renewal order is created without
	 * a payment method, and the subscription then points at it, so without this every
	 * PayPal check that reads the subscription's order fails from the first renewal on.
	 *
	 * An order renewed before the method was copied has none; the subscription's PayPal
	 * agreement then says how it is paid.
	 *
	 * @param WC_Order $new_order       Renewal order.
	 * @param WC_Order $old_order       Order the renewal is created from.
	 * @param int      $subscription_id Subscription ID.
	 * @return WC_Order
	 */
	public function copy_payment_method_to_renewal( $new_order, $old_order, $subscription_id = 0 ) {
		if ( ! $new_order instanceof WC_Order || ! $old_order instanceof WC_Order ) {
			return $new_order;
		}

		$old_method = (string) $old_order->get_payment_method();
		if ( $old_method === $this->id || ( '' === $old_method && $subscription_id && '' !== $this->get_agreement_id( (int) $subscription_id ) ) ) {
			$new_order->set_payment_method( $this->id );
			$new_order->set_payment_method_title( $old_order->get_payment_method_title() ? $old_order->get_payment_method_title() : $this->title );
		}

		return $new_order;
	}

	/**
	 * Keep a PayPal-managed subscription from expiring while PayPal is still billing it.
	 *
	 * Hooked to `subscrpt_should_expire_subscription`. PayPal may bill later than the
	 * WPSubscription due date, so a subscription PayPal bills gets a three day grace.
	 * No recorded status counts as billing: stores have subscriptions whose activation
	 * was never recorded.
	 *
	 * @param bool $should_expire   Whether the cron should expire the subscription.
	 * @param int  $subscription_id Subscription ID.
	 */
	public function maybe_hold_expiry( $should_expire, $subscription_id ) {
		if ( ! $should_expire ) {
			return $should_expire;
		}

		$next = (int) get_post_meta( $subscription_id, '_subscrpt_next_date', true );
		if ( $next <= 0 || time() >= $next + ( 3 * DAY_IN_SECONDS ) ) {
			return $should_expire;
		}

		if ( ! in_array( $this->get_paypal_status( (int) $subscription_id ), [ '', 'active' ], true ) ) {
			return $should_expire;
		}

		return '' === $this->get_agreement_id( (int) $subscription_id );
	}

	/**
	 * PayPal status last recorded on a subscription.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return string active, suspended, cancelled, expired, or '' when never recorded.
	 */
	private function get_paypal_status( int $subscription_id ): string {
		return (string) get_post_meta( $subscription_id, $this->get_meta_key( 'paypal_subs_status' ), true );
	}

	/**
	 * Record a subscription's PayPal status.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $status          active, suspended, cancelled or expired.
	 */
	private function set_paypal_status( int $subscription_id, string $status ): void {
		update_post_meta( $subscription_id, $this->get_meta_key( 'paypal_subs_status' ), $status );
	}

	/**
	 * PayPal subscription that bills a subscription.
	 *
	 * The current order may be a renewal that carries neither the id nor a payment method,
	 * so its other orders are searched too, newest first. A paid order's id is preferred:
	 * an unpaid one may come from an abandoned checkout. A paid order with another gateway
	 * ends the search, because the customer has moved away from PayPal.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return string PayPal subscription ID, or '' when PayPal does not bill it.
	 */
	private function get_agreement_id( int $subscription_id ): string {
		$order_ids = [ (int) get_post_meta( $subscription_id, '_subscrpt_order_id', true ) ];
		foreach ( Helper::get_related_orders( $subscription_id ) as $row ) {
			$order_ids[] = (int) $row->order_id;
		}

		$unpaid_order_agreement = '';
		foreach ( array_unique( array_filter( $order_ids ) ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			$method = (string) $order->get_payment_method();
			if ( '' !== $method && $method !== $this->id ) {
				if ( $order->is_paid() ) {
					return '';
				}
				continue;
			}

			$agreement_id = (string) $order->get_meta( $this->get_meta_key( 'subscription_id' ) );

			// OLD key migration.
			// If no data check if the data exists with the old key. And update if necessary.
			// ? Dev note: Remove after JAN 1, 2026.
			if ( '' === $agreement_id ) {
				$agreement_id = (string) $order->get_meta( '_wp_subs_paypal_subscription_id', true );

				if ( '' !== $agreement_id ) {
					$order->update_meta_data( $this->get_meta_key( 'subscription_id' ), $agreement_id );
					$order->save();
				}
			}

			if ( '' === $agreement_id ) {
				continue;
			}

			if ( $order->is_paid() ) {
				return $agreement_id;
			}

			if ( '' === $unpaid_order_agreement ) {
				$unpaid_order_agreement = $agreement_id;
			}
		}

		return $unpaid_order_agreement;
	}

	/**
	 * Handle transaction event from PayPal.
	 *
	 * @param array         $webhook_data    Webhook data from PayPal.
	 * @param WC_Order|null $order           Order object, or null if not yet resolved by transaction ID.
	 * @param string|null   $transaction_id  Transaction ID from webhook data.
	 * @param string|null   $subscription_id PayPal subscription ID from webhook data.
	 * @param int|null      $wpsubs_id       WP subscription post ID resolved from mapping table.
	 */
	public function handle_transaction_event( array $webhook_data, ?WC_Order $order, ?string $transaction_id, ?string $subscription_id, ?int $wpsubs_id = null ) {
		// Get event type.
		$event = $webhook_data['event_type'] ?? 'N/A';

		switch ( $event ) {
			case 'PAYMENT.SALE.COMPLETED':
				// If order was found by transaction_id and is already completed, this is a duplicate delivery.
				if ( $order && $order->has_status( 'completed' ) ) {
					$log_message = sprintf(
						// translators: %s: transaction id.
						__( 'Transaction webhook [PAYMENT.SALE.COMPLETED] already processed for transaction #%s. Skipping.', 'subscription' ),
						$transaction_id
					);
					subscrpt_write_log( $log_message );
					wp_die( esc_html( $log_message ), '200 Success', array( 'response' => 200 ) );
				}

				// Resolve order via subscription when not found by transaction_id.
				if ( ! $order && $wpsubs_id ) {
					$related      = Helper::get_related_orders( $wpsubs_id );
					$latest_row   = ! empty( $related ) ? reset( $related ) : null;
					$latest_order = $latest_row ? wc_get_order( (int) $latest_row->order_id ) : null;

					if ( $latest_order ) {
						$existing_txn = $latest_order->get_transaction_id();

						if ( $existing_txn && $existing_txn === $transaction_id ) {
							// Same transaction already on the order — duplicate delivery.
							$log_message = sprintf(
								// translators: %s: transaction id.
								__( 'Transaction webhook [PAYMENT.SALE.COMPLETED] already processed for transaction #%s. Skipping.', 'subscription' ),
								$transaction_id
							);
							subscrpt_write_log( $log_message );
							wp_die( esc_html( $log_message ), '200 Success', array( 'response' => 200 ) );
						} elseif ( $existing_txn && $existing_txn !== $transaction_id && 'new' === ( $latest_row->type ?? '' ) && $this->is_signup_sale( (string) $subscription_id ) ) {
							// A setup fee (signup fee, or regular products on the order) and the first
							// cycle are separate sales at signup. The second one belongs to the same order.
							$this->record_sale( $latest_order, $transaction_id, (float) ( $webhook_data['resource']['amount']['total'] ?? 0 ) );
							// translators: %s: transaction id.
							$latest_order->add_order_note( sprintf( __( 'PayPal signup payment recorded by webhook. Transaction ID: %s', 'subscription' ), $transaction_id ) );
							$latest_order->save();

							$log_message = sprintf(
								// translators: %s: transaction id.
								__( 'Transaction webhook [PAYMENT.SALE.COMPLETED] recorded signup transaction #%s on the subscription order.', 'subscription' ),
								$transaction_id
							);
							subscrpt_write_log( $log_message );
							wp_die( esc_html( $log_message ), '200 Success', array( 'response' => 200 ) );
						} elseif ( $existing_txn && $existing_txn !== $transaction_id ) {
							// Order already has a different transaction — this is a renewal payment.
							$order = Helper::create_renewal_order( $wpsubs_id );
							if ( $order ) {
								// translators: %s: transaction id.
								$order->add_order_note( sprintf( __( 'Renewal order created by PayPal webhook. Transaction ID: %s', 'subscription' ), $transaction_id ) );
								$order->save();
							}
						} elseif ( $latest_order->has_status( 'completed' ) && $this->is_renewal_sale( $latest_order, $webhook_data ) ) {
							// The completed parent order never receives a renewal payment (a trial has no initial sale).
							$order = Helper::create_renewal_order( $wpsubs_id );
							if ( $order ) {
								// translators: %s: transaction id.
								$order->add_order_note( sprintf( __( 'Renewal order created by PayPal webhook. Transaction ID: %s', 'subscription' ), $transaction_id ) );
								$order->save();
							}
						} else {
							// No transaction ID yet — initial payment arriving before or after thank-you page.
							$order = $latest_order;
						}
					}
				}

				if ( ! $order ) {
					$log_message = sprintf(
						// translators: %1$s: event; %2$s: subscription id.
						__( 'Transaction webhook received [%1$s]. No order found for subscription #%2$s.', 'subscription' ),
						$event,
						$subscription_id
					);
					subscrpt_write_log( $log_message );
					subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $webhook_data ) );
					wp_die( esc_html( $log_message ), '404 not found', array( 'response' => 404 ) );
				}

				if ( ! $order instanceof \WC_Order ) {
					$log_message = sprintf(
						// translators: %s: subscription id.
						__( 'Transaction webhook received [PAYMENT.SALE.COMPLETED]. Failed to create renewal order for subscription #%s.', 'subscription' ),
						$wpsubs_id
					);
					subscrpt_write_log( $log_message );
					subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $webhook_data ) );
					wp_die( esc_html( $log_message ), '500 Internal Error', array( 'response' => 500 ) );
				}

				$order->set_transaction_id( $transaction_id );
				$this->record_sale( $order, $transaction_id, (float) ( $webhook_data['resource']['amount']['total'] ?? 0 ) );

				// If already completed (e.g. thank-you page ran first), just record the transaction ID.
				if ( $order->has_status( 'completed' ) ) {
					$order->add_order_note( __( 'PayPal transaction ID recorded by webhook.', 'subscription' ) );
					$order->save();

					// translators: %s: alert name.
					$log_message = sprintf( __( 'Transaction webhook received [%s]. Order already completed; transaction ID updated.', 'subscription' ), $event );
					subscrpt_write_log( $log_message );
					wp_die( esc_html( $log_message ), '200 Success', array( 'response' => 200 ) );
				}

				if ( $order->update_status( 'completed' ) ) {
					$order->add_order_note( __( 'Payment completed by paypal webhook.', 'subscription' ) );
					$order->save();

					// translators: %s: alert name.
					$log_message = sprintf( __( 'Transaction webhook received [%s]. Payment completed.', 'subscription' ), $event );
					subscrpt_write_log( $log_message );
					wp_die( esc_html( $log_message ), '200 Success', array( 'response' => 200 ) );
				} else {
					$order->add_order_note( __( 'Failed to complete payment. Requested by paypal webhook.', 'subscription' ) );
					$order->save();

					// translators: %s: alert name.
					$log_message = sprintf( __( 'Transaction webhook received [%s]. Payment completion failed.', 'subscription' ), $event );
					subscrpt_write_log( $log_message );
					wp_die( esc_html( $log_message ), '506 Internal Error', array( 'response' => 506 ) );
				}
				break;

			case 'PAYMENT.SALE.REFUNDED':
				if ( ! $order ) {
					$log_message = sprintf(
						// translators: %1$s: event; %2$s: subscription id.
						__( 'Transaction webhook received [%1$s]. No order found for subscription #%2$s.', 'subscription' ),
						$event,
						$subscription_id
					);
					subscrpt_write_log( $log_message );
					subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $webhook_data ) );
					wp_die( esc_html( $log_message ), '404 not found', array( 'response' => 404 ) );
				}

				$refund_amount = (float) ( $webhook_data['resource']['amount']['total'] ?? 0 );
				$order_total   = (float) $order->get_total();
				$is_full       = $refund_amount >= $order_total;

				if ( $is_full ) {
					$order->update_status( 'refunded' );
				}

				$order->add_order_note(
					$is_full
						? __( 'Full payment refunded by PayPal webhook.', 'subscription' )
						: sprintf(
							// translators: %s: refunded amount.
							__( 'Partial payment refunded by PayPal webhook. Amount: %s', 'subscription' ),
							wc_price( $refund_amount, [ 'currency' => $order->get_currency() ] )
						)
				);
				$order->save();

				// translators: %s: alert name.
				$log_message = sprintf( __( 'Transaction webhook received [%s]. Payment refunded.', 'subscription' ), $event );
				subscrpt_write_log( $log_message );
				wp_die( esc_html( $log_message ), '200 Success', array( 'response' => 200 ) );
				break;

			default:
				$log_message = sprintf(
					// translators: %s: alert name.
					__( 'Transaction webhook received [%s]. No actions taken.', 'subscription' ),
					$event,
				);
				subscrpt_write_log( $log_message );
				subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $webhook_data ) );
				wp_die( esc_html( $log_message ), '200 success', array( 'response' => 200 ) );
		}
	}

	/**
	 * Handle subscription event from PayPal.
	 *
	 * @param array         $webhook_data           Webhook data from PayPal.
	 * @param WC_Order|null $order                  Order object, or null when resolved via $wpsubs_id.
	 * @param string|null   $transaction_id          Transaction ID from webhook data.
	 * @param string|null   $paypal_subscription_id  PayPal subscription ID from webhook data.
	 * @param int|null      $wpsubs_id               WP subscription post ID resolved from mapping table.
	 */
	public function handle_subscription_event( array $webhook_data, ?WC_Order $order, ?string $transaction_id, ?string $paypal_subscription_id, ?int $wpsubs_id = null ) {
		// Get event type.
		$event = $webhook_data['event_type'] ?? 'N/A';

		if ( ! $wpsubs_id ) {
			// Subscription.
			$subscription = Helper::get_subscriptions_from_order( $order );

			// If no subscription, try to get from order item.
			if ( empty( $subscription ) ) {
				$log_message = sprintf(
				// translators: %s: alert name.
					__( 'Subscription webhook received [%s]. Subscription not found. Attempting to get from order item.', 'subscription' ),
					$event
				);
				subscrpt_write_log( $log_message );
				subscrpt_write_debug_log( $log_message );

				$order_items = $order->get_items();
				foreach ( $order_items as $item ) {
					$tmp_subs = Helper::get_subscription_from_order_item_id( $item->get_id() );

					if ( ! empty( $tmp_subs ) ) {
						$subscription = $tmp_subs;

						if ( ! empty( $subscription->subscription_id ?? null ) ) {
							$log_message = sprintf(
								// translators: %s: subscription id.
								__( 'Subscription found [ID: %s]. Processing webhook.', 'subscription' ),
								$subscription->subscription_id
							);
							subscrpt_write_log( $log_message );
							subscrpt_write_debug_log( $log_message );
						}
						break;
					}
				}
			}

			// If still no subscription, exit.
			if ( empty( $subscription ) || empty( $subscription->subscription_id ?? null ) ) {
				$log_message = sprintf(
					// translators: %s: alert name.
					__( 'Subscription webhook received [%s]. Subscription not found. Stopping Process.', 'subscription' ),
					$event,
				);
				subscrpt_write_log( $log_message );
				subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $webhook_data ) );
				wp_die( esc_html( $log_message ), '404 not found', array( 'response' => 404 ) );
			}

			$subscription_id = $subscription->subscription_id;
		} else {
			$subscription_id = $wpsubs_id;
		}

		switch ( $event ) {
			case 'BILLING.SUBSCRIPTION.ACTIVATED':
				$post_status = get_post_status( $subscription_id );

				// Only the customer or the store takes back a cancellation, not a late webhook.
				if ( 'pe_cancelled' !== $post_status ) {
					$this->set_paypal_status( (int) $subscription_id, 'active' );
				}

				if ( ! in_array( $post_status, [ 'active', 'pe_cancelled' ], true ) ) {
					Action::status( 'active', $subscription_id );

					$log_message = __( 'Subscription activated by PayPal webhook.', 'subscription' );
					subscrpt_write_log( $log_message );
					wp_die( esc_html( $log_message ), '200 success', array( 'response' => 200 ) );
				}

				// translators: %s: alert name.
				$log_message = sprintf( __( 'Subscription webhook received [%s]. No actions taken.', 'subscription' ), $event );
				subscrpt_write_log( $log_message );
				wp_die( esc_html( $log_message ), '200 success', array( 'response' => 200 ) );
				break;

			case 'BILLING.SUBSCRIPTION.SUSPENDED':
				// Access lasts until the paid term ends, so only the PayPal status changes. A webhook that
				// arrives after billing started again is out of date.
				$paypal_subscription = 'pe_cancelled' === get_post_status( $subscription_id ) ? null : $this->get_paypal_subscription( (string) $paypal_subscription_id );
				if ( 'ACTIVE' !== ( $paypal_subscription->status ?? '' ) ) {
					$this->set_paypal_status( (int) $subscription_id, 'suspended' );
				}

				// translators: %s: alert name.
				$log_message = sprintf( __( 'Subscription webhook received [%s]. PayPal status recorded.', 'subscription' ), $event );
				subscrpt_write_log( $log_message );
				wp_die( esc_html( $log_message ), '200 success', array( 'response' => 200 ) );
				break;

			case 'BILLING.SUBSCRIPTION.EXPIRED':
				// Recorded first: ending the subscription must not cancel what PayPal already ended.
				$this->set_paypal_status( (int) $subscription_id, 'expired' );

				if ( in_array( get_post_status( $subscription_id ), [ 'active', 'pe_cancelled' ], true ) ) {
					Action::status( 'expired', $subscription_id );

					$log_message = __( 'Subscription expired by PayPal webhook.', 'subscription' );
					subscrpt_write_log( $log_message );
					wp_die( esc_html( $log_message ), '200 success', array( 'response' => 200 ) );
				}

				// translators: %s: alert name.
				$log_message = sprintf( __( 'Subscription webhook received [%s]. No actions taken.', 'subscription' ), $event );
				subscrpt_write_log( $log_message );
				wp_die( esc_html( $log_message ), '200 success', array( 'response' => 200 ) );
				break;

			case 'BILLING.SUBSCRIPTION.CANCELLED':
				$this->set_paypal_status( (int) $subscription_id, 'cancelled' );

				// A pending cancellation keeps the term the customer paid for and ends on its own date.
				if ( ! in_array( get_post_status( $subscription_id ), [ 'cancelled', 'expired', 'pe_cancelled' ], true ) ) {
					Action::status( 'cancelled', $subscription_id );

					$log_message = __( 'Subscription cancelled by PayPal webhook.', 'subscription' );
					subscrpt_write_log( $log_message );
					wp_die( esc_html( $log_message ), '200 success', array( 'response' => 200 ) );
				}

				// translators: %s: alert name.
				$log_message = sprintf( __( 'Subscription webhook received [%s]. No actions taken.', 'subscription' ), $event );
				subscrpt_write_log( $log_message );
				wp_die( esc_html( $log_message ), '200 success', array( 'response' => 200 ) );
				break;

			default:
				$log_message = sprintf(
						// translators: %s: alert name.
					__( 'Subscription webhook received [%s]. No actions taken.', 'subscription' ),
					$event,
				);
				subscrpt_write_log( $log_message );
				subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $webhook_data ) );
				wp_die( esc_html( $log_message ), '200 success', array( 'response' => 200 ) );
				break;
		}
	}

	/**
	 * Handle subscription cancellation.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function handle_subscription_cancellation( int $subscription_id ) {
		// PayPal has already stopped for good.
		if ( in_array( $this->get_paypal_status( $subscription_id ), [ 'cancelled', 'expired' ], true ) ) {
			return;
		}

		$agreement_id = $this->get_agreement_id( $subscription_id );
		if ( '' === $agreement_id ) {
			return;
		}

		if ( $this->send_agreement_action( $agreement_id, 'cancel', 'Customer requested cancellation.' ) ) {
			$this->set_paypal_status( $subscription_id, 'cancelled' );
			subscrpt_write_log( "Subscription #{$subscription_id} cancelled successfully in PayPal." );
			return;
		}

		subscrpt_write_log( "Failed to cancel subscription #{$subscription_id} in PayPal." );
		$this->add_billing_note(
			$subscription_id,
			/* translators: %s: PayPal subscription ID. */
			sprintf( __( 'PayPal billing could not be cancelled. Cancel subscription %s in PayPal so the customer is not charged again.', 'subscription' ), $agreement_id )
		);
	}

	/**
	 * Pause PayPal billing when a cancellation becomes pending.
	 *
	 * PayPal charges on the day the term ends, so waiting for the final cancellation
	 * is too late. Suspending, unlike cancelling, can be undone if the customer stays.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function suspend_on_pending_cancellation( $subscription_id ) {
		$subscription_id = (int) $subscription_id;

		// A cancellation that is due at once is already final here.
		if ( 'pe_cancelled' !== get_post_status( $subscription_id ) || in_array( $this->get_paypal_status( $subscription_id ), [ 'suspended', 'cancelled', 'expired' ], true ) ) {
			return;
		}

		$agreement_id = $this->get_agreement_id( $subscription_id );
		if ( '' === $agreement_id ) {
			return;
		}

		if ( $this->send_agreement_action( $agreement_id, 'suspend', 'Customer requested cancellation.' ) ) {
			$this->set_paypal_status( $subscription_id, 'suspended' );
			subscrpt_write_log( "Subscription #{$subscription_id} suspended in PayPal." );
			return;
		}

		subscrpt_write_log( "Failed to suspend subscription #{$subscription_id} in PayPal." );
		$this->add_billing_note(
			$subscription_id,
			/* translators: %s: PayPal subscription ID. */
			sprintf( __( 'PayPal billing could not be paused. Suspend subscription %s in PayPal so the customer is not charged again.', 'subscription' ), $agreement_id )
		);
	}

	/**
	 * Start PayPal billing again when a cancelled subscription is resumed.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function activate_on_resume( $subscription_id ) {
		$subscription_id = (int) $subscription_id;
		$agreement_id    = $this->get_agreement_id( $subscription_id );
		if ( '' === $agreement_id ) {
			return;
		}

		// The recorded status may be behind PayPal, and skipping this wrongly would leave the subscription unbilled.
		$paypal_subscription = $this->get_paypal_subscription( $agreement_id );
		$paypal_status       = (string) ( $paypal_subscription->status ?? '' );

		if ( 'ACTIVE' === $paypal_status ) {
			$this->set_paypal_status( $subscription_id, 'active' );
			return;
		}

		if ( in_array( $paypal_status, [ 'CANCELLED', 'EXPIRED' ], true ) ) {
			$this->set_paypal_status( $subscription_id, strtolower( $paypal_status ) );
			$this->add_billing_note(
				$subscription_id,
				/* translators: %s: PayPal subscription ID. */
				sprintf( __( 'PayPal subscription %s has ended and cannot be restarted. PayPal will not charge the next renewal.', 'subscription' ), $agreement_id )
			);
			return;
		}

		if ( $this->send_agreement_action( $agreement_id, 'activate', 'Customer resumed the subscription.' ) ) {
			$this->set_paypal_status( $subscription_id, 'active' );
			subscrpt_write_log( "Subscription #{$subscription_id} activated again in PayPal." );
			return;
		}

		subscrpt_write_log( "Failed to activate subscription #{$subscription_id} in PayPal." );
		$this->add_billing_note(
			$subscription_id,
			/* translators: %s: PayPal subscription ID. */
			sprintf( __( 'PayPal billing could not be started again. Activate subscription %s in PayPal to charge the next renewal.', 'subscription' ), $agreement_id )
		);
	}

	/**
	 * Tell the store, on the subscription and its order, that PayPal needs attention.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $note            Note.
	 */
	private function add_billing_note( int $subscription_id, string $note ): void {
		$comment_id = wp_insert_comment(
			[
				'comment_author'  => 'Subscription for WooCommerce',
				'comment_content' => $note,
				'comment_post_ID' => $subscription_id,
				'comment_type'    => 'order_note',
			]
		);
		update_comment_meta( $comment_id, '_subscrpt_activity', 'PayPal Billing' );
		update_comment_meta( $comment_id, '_subscrpt_activity_type', 'paypal_billing' );

		// The subscription's activities are only listed with Pro; every store can read its order.
		$order = wc_get_order( (int) get_post_meta( $subscription_id, '_subscrpt_order_id', true ) );
		if ( $order instanceof WC_Order ) {
			$order->add_order_note( $note );
		}
	}

	// * ------------------------------------------------------------------------ * //
	// * -------------------- Utility Methods [start] --------------------------- * //

	/**
	 * Truncate long string.
	 *
	 * @param string $long_string The long string to truncate.
	 * @param int    $max_length  The maximum length of the string.
	 * @return string The truncated string if it exceeds the maximum length, otherwise the original string
	 */
	public function truncate_string( string $long_string, int $max_length = 48 ): string {
		return strlen( $long_string ) <= $max_length ? $long_string : substr( $long_string, 0, $max_length );
	}

	/**
	 * Get a readable error message from a failed PayPal API call.
	 *
	 * PayPal's top-level message is generic (e.g. "The requested action could not be performed,
	 * semantically incorrect, or failed business validation."). The actual reason is in `details`,
	 * so append each issue, field and description, plus the debug ID PayPal support asks for.
	 *
	 * @param array|\WP_Error $response      Response from wp_remote_*.
	 * @param object|null     $response_data Decoded response body.
	 * @return string
	 */
	public function get_paypal_error_message( $response, ?object $response_data ): string {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}

		$message = $response_data->error_description ?? $response_data->message ?? 'Unknown error';

		$details = [];
		foreach ( (array) ( $response_data->details ?? [] ) as $detail ) {
			$issue     = $detail->issue ?? '';
			$field     = ! empty( $detail->field ) ? ' (' . $detail->field . ')' : '';
			$details[] = trim( $issue . $field . ( ! empty( $detail->description ) ? ': ' . $detail->description : '' ) );
		}
		if ( ! empty( $details ) ) {
			$message .= ' Details: ' . implode( '; ', $details );
		}

		if ( ! empty( $response_data->debug_id ) ) {
			$message .= ' (PayPal debug ID: ' . $response_data->debug_id . ')';
		}

		return $message;
	}

	/**
	 * Get Prefixed Meta Key.
	 * Prefix the key with '_wp_subs_' to avoid possible conflicts with other plugins.
	 *
	 * @param string      $key The key to prefix.
	 * @param string|null $mode_override Optional mode override (sandbox/live).
	 */
	public function get_meta_key( string $key, ?string $mode_override = null ): string {
		$keys         = [
			'product_data'       => 'product_data',
			'plan_id'            => 'plan_id',
			'plan_desc'          => 'plan_description',
			'plans'              => 'plans',
			'subscription_id'    => 'subscription_id',
			'paypal_subs_status' => 'paypal_subs_status',
		];
		$selected_key = $keys[ $key ] ?? $key;

		$mode_string = $this->sandbox_mode ? 'sandbox_' : 'live_';
		if ( ! empty( $mode_override ) ) {
			$mode_string = 'sandbox' === $mode_override ? 'sandbox_' : 'live_';
		}

		return '_wp_subs_paypal_' . $mode_string . $selected_key;
	}

	/**
	 * Convert a billing interval string to PayPal's uppercase singular format.
	 * subscrpt_get_typos function of the plugin have translator on the intervals. PayPal will only accept english.
	 *
	 * @param string $interval Raw interval string (e.g. 'month', 'months', 'WEEK').
	 * @return string PayPal interval constant: DAY, WEEK, MONTH, or YEAR.
	 */
	private function convert_paypal_interval( string $interval ): string {
		switch ( strtolower( $interval ) ) {
			case 'day':
			case 'days':
				return 'DAY';
			case 'week':
			case 'weeks':
				return 'WEEK';
			case 'month':
			case 'months':
				return 'MONTH';
			case 'year':
			case 'years':
				return 'YEAR';
			default:
				return 'MONTH';
		}
	}

	/**
	 * Whether a sale on a PayPal subscription is still part of its signup.
	 *
	 * At signup PayPal charges the setup fee and the first cycle as separate
	 * sales, both within the first billing cycle (a trial is the first cycle).
	 *
	 * @param string $paypal_subscription_id PayPal subscription id.
	 * @return bool
	 */
	private function is_signup_sale( string $paypal_subscription_id ): bool {
		$paypal_subscription = $paypal_subscription_id ? $this->get_paypal_subscription( $paypal_subscription_id ) : null;
		if ( ! $paypal_subscription ) {
			return false;
		}

		$cycles_completed = 0;
		foreach ( (array) ( $paypal_subscription->billing_info->cycle_executions ?? [] ) as $cycle ) {
			$cycles_completed += (int) ( $cycle->cycles_completed ?? 0 );
		}

		return $cycles_completed <= 1;
	}

	/**
	 * Remember a PayPal sale and its amount on the order it paid for, for refunds.
	 *
	 * @param WC_Order $order          The order.
	 * @param string   $transaction_id PayPal sale id.
	 * @param float    $amount         Sale amount.
	 */
	private function record_sale( WC_Order $order, string $transaction_id, float $amount ): void {
		$sales = $order->get_meta( '_wpsubs_paypal_sales' );
		$sales = is_array( $sales ) ? $sales : [];

		$sales[ $transaction_id ] = $amount;
		$order->update_meta_data( '_wpsubs_paypal_sales', $sales );
	}

	/**
	 * Billing schedule PayPal must follow for an order.
	 *
	 * @param WC_Order   $order      The order.
	 * @param WC_Product $wc_product Subscription product (simple or variation) the plan is built from.
	 * @param mixed      $order_item Order item carrying the selected plan, or null.
	 * @return array|null See build_billing_schedule().
	 */
	private function get_billing_schedule( WC_Order $order, WC_Product $wc_product, $order_item = null ): ?array {
		$terms     = $this->get_billing_terms( $wc_product, $order_item );
		$recurring = $terms['price'];
		$renewals  = -1;

		$discounts = $this->get_recurring_discounts( $order, $wc_product );
		if ( $discounts['coupons'] ) {
			$discounted = self::apply_recurring_discounts( $terms['base_price'], $discounts['coupons'] );
			$recurring  = (float) wc_get_price_including_tax( $wc_product, [ 'price' => $discounted ] );
			$renewals   = $discounts['renewals'];
		}

		return self::build_billing_schedule(
			(float) $order->get_total(),
			$terms['price'],
			$recurring,
			$renewals,
			$terms['trial_count'] > 0,
			$terms['total_cycles'],
			self::get_paypal_currency_decimals( get_woocommerce_currency() )
		);
	}

	/**
	 * Coupons on an order whose discount also applies to this subscription's renewals.
	 *
	 * @param WC_Order   $order      The order.
	 * @param WC_Product $wc_product Subscription product (simple or variation).
	 * @return array{coupons: array<int, array{type: string, amount: float}>, renewals: int} Coupons, and how
	 *         many renewals they cover (-1 for every renewal).
	 */
	private function get_recurring_discounts( WC_Order $order, WC_Product $wc_product ): array {
		$coupons = [];
		$limits  = [];

		foreach ( $order->get_items( 'coupon' ) as $coupon_line ) {
			$coupon = new \WC_Coupon( $coupon_line->get_code() );

			/** This filter is documented in includes/Illuminate/Helper.php */
			if ( ! apply_filters( 'subscrpt_coupon_is_recurring', false, $coupon, '' ) ) {
				continue;
			}

			/** This filter is documented in includes/Illuminate/Helper.php */
			$limit = (int) apply_filters( 'subscrpt_coupon_recurring_limit', 0, $coupon, '' );

			// A limit of one covers the initial payment only.
			if ( 1 === $limit ) {
				continue;
			}

			if ( $coupon->is_type( wc_get_product_coupon_types() ) && ! $coupon->is_valid_for_product( $wc_product ) ) {
				continue;
			}

			$coupons[] = [
				'type'   => (string) $coupon->get_discount_type(),
				'amount' => (float) $coupon->get_amount(),
			];

			if ( $limit > 0 ) {
				$limits[] = $limit;
			}
		}

		return [
			'coupons'  => $coupons,
			// The limit counts the initial payment. The earliest limit ends the discounted price.
			'renewals' => $limits ? min( $limits ) - 1 : -1,
		];
	}

	/**
	 * Recurring price after recurring coupons, as a renewal order holding this one line computes it.
	 *
	 * Discounts are computed on the price (not one after another) and never take it below zero.
	 *
	 * @param float $price   Recurring price, as entered in the store.
	 * @param array $coupons Coupons, each `[ 'type' => percent|fixed_product|fixed_cart, 'amount' => float ]`.
	 * @return float
	 */
	public static function apply_recurring_discounts( float $price, array $coupons ): float {
		$discount = 0.0;

		foreach ( $coupons as $coupon ) {
			$amount = max( 0.0, (float) ( $coupon['amount'] ?? 0 ) );

			switch ( $coupon['type'] ?? '' ) {
				case 'percent':
					$discount += $price * min( 100.0, $amount ) / 100;
					break;
				case 'fixed_product':
				case 'fixed_cart':
					$discount += $amount;
					break;
			}
		}

		return max( 0.0, $price - min( $price, $discount ) );
	}

	/**
	 * Billing schedule that makes PayPal charge what WooCommerce charges.
	 *
	 * Today PayPal charges the setup fee, plus the first priced cycle unless the plan
	 * starts with a free cycle. The order total goes to the setup fee, so:
	 *
	 * - with a trial, the free first cycle is the trial (as before);
	 * - without one, when the order total is at least the first cycle, the setup fee is
	 *   the difference (as before);
	 * - without one, when the order total is below the first cycle (a first-payment
	 *   discount), the first period is a free cycle and the setup fee is the order total.
	 *
	 * Renewals are charged at the recurring price after recurring coupons. A discount for
	 * a limited number of renewals is a discounted cycle before the regular one.
	 *
	 * @param float $order_total         Order total.
	 * @param float $regular_price       Plan price, tax included.
	 * @param float $recurring_price     Price after recurring coupons, tax included.
	 * @param int   $discounted_renewals Renewals the recurring price covers, -1 for every renewal.
	 * @param bool  $has_trial           Whether checkout gave this customer a trial.
	 * @param int   $max_payments        Payments the subscription runs for, 0 for no end.
	 * @param int   $decimals            Decimal places of the currency on PayPal.
	 * @return array{setup_fee: float, free_first: string, intro: array{price: float, cycles: int}|null, regular: array{price: float, cycles: int}}|null
	 *         `free_first` is '' (none), 'trial' or 'period'. Null when PayPal cannot bill the order.
	 */
	public static function build_billing_schedule( float $order_total, float $regular_price, float $recurring_price, int $discounted_renewals, bool $has_trial, int $max_payments, int $decimals = 2 ): ?array {
		$total     = round( $order_total, $decimals );
		$full      = round( $regular_price, $decimals );
		$recurring = round( $recurring_price, $decimals );
		$limited   = $discounted_renewals > 0 && abs( $recurring - $full ) > 0;

		$free_first = '';
		if ( $has_trial ) {
			$free_first = 'trial';
		} elseif ( $total < $recurring ) {
			$free_first = 'period';
		}

		$setup_fee = '' === $free_first ? self::calculate_setup_fee( $total, $recurring, false, $decimals ) : $total;

		// Priced cycles PayPal runs. A free first period stands for the first payment;
		// a trial keeps the count it always had.
		$priced = 'period' === $free_first ? $max_payments - 1 : $max_payments;
		if ( $max_payments > 0 && $priced < 1 ) {
			return null;
		}
		$priced = max( 0, $priced );

		$intro   = null;
		$regular = [
			'price'  => $limited ? $full : $recurring,
			'cycles' => $priced,
		];

		if ( $limited ) {
			// The first cycle is discounted too when it is charged today.
			$intro_cycles = min( 999, $discounted_renewals + ( '' === $free_first ? 1 : 0 ) );

			if ( 0 === $priced || $intro_cycles < $priced ) {
				$intro             = [
					'price'  => $recurring,
					'cycles' => $intro_cycles,
				];
				$regular['cycles'] = 0 === $priced ? 0 : $priced - $intro_cycles;
			} else {
				// The discount covers every payment.
				$regular['price'] = $recurring;
			}
		}

		return [
			'setup_fee'  => (float) $setup_fee,
			'free_first' => $free_first,
			'intro'      => $intro,
			'regular'    => $regular,
		];
	}

	/**
	 * Billing cycle layout of a plan, in sequence order.
	 *
	 * @param string $free_first '' (none), 'trial' or 'period'.
	 * @param bool   $intro      Whether a discounted cycle runs before the regular one.
	 * @return string[] Roles: 'free', 'intro', 'regular'.
	 */
	public static function get_cycle_layout( string $free_first, bool $intro ): array {
		$layout = [];
		if ( '' !== $free_first ) {
			$layout[] = 'free';
		}
		if ( $intro ) {
			$layout[] = 'intro';
		}
		$layout[] = 'regular';

		return $layout;
	}

	/**
	 * Billing cycle overrides for a subscription, where the schedule differs from its plan.
	 *
	 * The plan's cycles are priced at the plan price and its regular cycle runs the plan's
	 * cycle count, so a plain order sends none. PayPal only lets a subscription reprice or
	 * recount the plan's own cycles, by sequence.
	 *
	 * @param array  $schedule     Schedule from build_billing_schedule().
	 * @param float  $plan_price   Price of the plan's priced cycles.
	 * @param int    $plan_cycles  Cycle count of the plan's regular cycle.
	 * @param string $currency     ISO currency code.
	 * @return array
	 */
	public static function build_cycle_overrides( array $schedule, float $plan_price, int $plan_cycles, string $currency ): array {
		$overrides = [];
		$layout    = self::get_cycle_layout( $schedule['free_first'], null !== $schedule['intro'] );

		foreach ( $layout as $index => $role ) {
			if ( 'free' === $role ) {
				continue;
			}

			$cycle = 'intro' === $role ? $schedule['intro'] : $schedule['regular'];
			$base  = 'intro' === $role ? 1 : $plan_cycles;

			$same_price = self::format_paypal_amount( $cycle['price'], $currency ) === self::format_paypal_amount( $plan_price, $currency );
			if ( $same_price && (int) $cycle['cycles'] === $base ) {
				continue;
			}

			$overrides[] = [
				'sequence'       => $index + 1,
				'total_cycles'   => (int) $cycle['cycles'],
				'pricing_scheme' => [
					'fixed_price' => [
						'value'         => self::format_paypal_amount( $cycle['price'], $currency ),
						'currency_code' => $currency,
					],
				],
			];
		}

		return $overrides;
	}

	/**
	 * Setup fee for a first charge of `$order_total`.
	 *
	 * PayPal's first charge is the setup fee plus the first regular cycle, or the
	 * setup fee alone when the plan starts with a (free) trial cycle. Both amounts
	 * are rounded to the currency's precision first, so they add up exactly.
	 *
	 * @param float $order_total Order total.
	 * @param float $cycle_price Recurring price of the plan, tax included.
	 * @param bool  $has_trial   Whether the plan starts with a trial cycle.
	 * @param int   $decimals    Decimal places of the currency on PayPal.
	 * @return float|null Setup fee, or null when the order total is below the first cycle.
	 */
	public static function calculate_setup_fee( float $order_total, float $cycle_price, bool $has_trial, int $decimals = 2 ): ?float {
		$first_cycle = $has_trial ? 0.0 : round( $cycle_price, $decimals );
		$setup_fee   = round( round( $order_total, $decimals ) - $first_cycle, $decimals );

		if ( $setup_fee < 0 ) {
			return null;
		}

		// Avoid sending "-0".
		return $setup_fee + 0.0;
	}

	/**
	 * Decimal places PayPal accepts for a currency's amounts.
	 *
	 * @param string $currency ISO currency code.
	 * @return int
	 */
	public static function get_paypal_currency_decimals( string $currency ): int {
		// PayPal does not accept decimals in these currencies.
		return in_array( strtoupper( $currency ), [ 'HUF', 'JPY', 'TWD' ], true ) ? 0 : 2;
	}

	/**
	 * Parse a stored trial such as "7 days" into its length and unit.
	 *
	 * @param mixed $trial Stored trial, or empty for none.
	 * @return array{0: int, 1: string} Length (0 for no trial) and unit.
	 */
	public static function parse_trial( $trial ): array {
		if ( is_scalar( $trial ) && preg_match( '/^\s*(\d+)\s*([a-z]+)/i', (string) $trial, $matches ) && (int) $matches[1] > 0 ) {
			return [ (int) $matches[1], strtolower( $matches[2] ) ];
		}

		return [ 0, 'days' ];
	}

	/**
	 * The trial checkout recorded on an order item (`_subscrpt_meta`).
	 *
	 * @param mixed $item_meta The item's `_subscrpt_meta`.
	 * @return array{0: int, 1: string}|null Length and unit (length 0 when no trial was given), or null when nothing was recorded.
	 */
	public static function parse_recorded_trial( $item_meta ): ?array {
		if ( ! is_array( $item_meta ) || ! array_key_exists( 'trial', $item_meta ) ) {
			return null;
		}

		return self::parse_trial( $item_meta['trial'] );
	}

	/**
	 * Format an amount the way PayPal accepts it for a currency.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency ISO currency code.
	 * @return string
	 */
	public static function format_paypal_amount( float $amount, string $currency ): string {
		$decimals = self::get_paypal_currency_decimals( $currency );

		// Round first, so a value such as -0.001 is sent as "0".
		return number_format( round( $amount, $decimals ) + 0.0, $decimals, '.', '' );
	}

	/**
	 * Resolve the billing terms PayPal must charge for an order item.
	 *
	 * An item that carries a selected plan (`_subscrpt_plan_id`) bills on that plan's
	 * interval, trial, length and price. Anything else falls back to the legacy product timing.
	 *
	 * @param WC_Product $wc_product WooCommerce product (simple or variation).
	 * @param mixed      $order_item Order item, or null.
	 * @return array{base_price: float, price: float, interval: string, interval_count: int, trial_interval: string, trial_count: int, signup_fee: float, total_cycles: int}
	 */
	private function get_billing_terms( WC_Product $wc_product, $order_item = null ): array {
		if ( $order_item instanceof WC_Order_Item_Product && $order_item->get_meta( '_subscrpt_plan_id' ) ) {
			$terms = $order_item->get_meta( '_subscrpt_plan_terms' );
			$terms = is_array( $terms ) ? $terms : [];

			// The trial is stored as a string such as "7 days".
			list( $trial_count, $trial_unit ) = self::parse_trial( $terms['trial'] ?? null );
			$trial_interval                   = $this->convert_paypal_interval( $trial_unit );

			$plan_price = (float) $order_item->get_meta( '_subscrpt_plan_price' );

			return [
				'base_price'     => $plan_price,
				'price'          => (float) wc_get_price_including_tax( $wc_product, [ 'price' => $plan_price ] ),
				'interval'       => $this->convert_paypal_interval( (string) ( $terms['type'] ?? 'months' ) ),
				'interval_count' => max( 1, (int) ( $terms['time'] ?? 1 ) ),
				'trial_interval' => $trial_interval,
				'trial_count'    => $trial_count,
				'signup_fee'     => (float) ( $terms['signup_fee'] ?? 0 ),
				// The cycle count is stored on the item, not inside the terms array.
				'total_cycles'   => (int) $order_item->get_meta( '_subscrpt_plan_max_no_payment' ),
			];
		}

		$wpsubs_product = Subscription::get_subs_product( $wc_product );
		$meta_cycles    = $wc_product->get_meta( '_subscrpt_max_no_payment' );

		// A recurring product that ends after a number of cycles keeps that length apart.
		if ( ! $meta_cycles ) {
			$meta_cycles = $wc_product->get_meta( '_subscrpt_billing_length' );
		}

		// Checkout records on the item the trial this customer was given (none when
		// they had one before). Older items without that record use the product's trial.
		$recorded_trial = $order_item instanceof WC_Order_Item_Product ? self::parse_recorded_trial( $order_item->get_meta( '_subscrpt_meta' ) ) : null;

		return [
			'base_price'     => (float) $wc_product->get_price(),
			'price'          => (float) wc_get_price_including_tax( $wc_product ),
			'interval'       => $this->convert_paypal_interval( $wpsubs_product->get_timing_option() ),
			'interval_count' => (int) $wpsubs_product->get_timing_per(),
			'trial_interval' => $this->convert_paypal_interval( $recorded_trial && $recorded_trial[0] > 0 ? $recorded_trial[1] : $wpsubs_product->get_trial_timing_option() ),
			'trial_count'    => $recorded_trial ? $recorded_trial[0] : (int) $wpsubs_product->get_trial_timing_per(),
			'signup_fee'     => (float) $wpsubs_product->get_signup_fee(),
			'total_cycles'   => $meta_cycles ? (int) $meta_cycles : 0,
		];
	}

	/**
	 * Generate a fingerprint hash of all critical billing fields for a product.
	 *
	 * The fingerprint encodes every field that determines a distinct PayPal billing
	 * plan (price, currency, interval, trial, signup fee, cycle count and the selected
	 * plan). Two configurations with identical critical fields produce the same
	 * fingerprint and can share a plan.
	 *
	 * @param WC_Product $wc_product WooCommerce product (simple or variation).
	 * @param mixed      $order_item Order item carrying the selected plan, or null.
	 * @param array      $shape      Billing cycle layout, see generate_plan_data().
	 * @return string MD5 hash of the critical fields.
	 */
	private function generate_plan_fingerprint( WC_Product $wc_product, $order_item = null, array $shape = [] ): string {
		$terms = $this->get_billing_terms( $wc_product, $order_item );

		$data = [
			'price'          => number_format( $terms['price'], 2, '.', '' ),
			'currency'       => get_woocommerce_currency(),
			'interval'       => $terms['interval'],
			'interval_count' => $terms['interval_count'],
			'trial_interval' => $terms['trial_interval'],
			'trial_count'    => $terms['trial_count'],
			'signup_fee'     => number_format( $terms['signup_fee'], 2, '.', '' ),
			'total_cycles'   => $terms['total_cycles'],
		];

		if ( $order_item instanceof WC_Order_Item_Product && $order_item->get_meta( '_subscrpt_plan_id' ) ) {
			$data['plan_id'] = (int) $order_item->get_meta( '_subscrpt_plan_id' );
		}

		// Only the newer layouts add a key, so existing plans keep matching.
		if ( 'period' === ( $shape['free_first'] ?? '' ) ) {
			$data['free_first_period'] = true;
		}
		if ( ! empty( $shape['intro'] ) ) {
			$data['intro_cycle'] = true;
		}

		return md5( wp_json_encode( $data ) );
	}

	/**
	 * Generate PayPal Plan Data.
	 *
	 * @param WC_Product $wc_product WooCommerce Product.
	 * @param string     $paypal_product_id PayPal Product ID.
	 * @param mixed      $order_item Order item carrying the selected plan, or null.
	 * @param array      $shape      Billing cycle layout: `free_first` ('' none, 'trial', or 'period' for a free
	 *                               first billing period) and `intro` (a discounted cycle before the regular one).
	 *                               Empty for the product's own layout.
	 */
	public function generate_plan_data( WC_Product $wc_product, string $paypal_product_id, $order_item = null, array $shape = [] ): array {
		// Name.
		$name = $this->truncate_string( $wc_product->get_name(), 126 );

		// Description.
		$description = $this->truncate_string( $wc_product->get_short_description(), 126 );

		// Billing terms from the selected plan, or the legacy product timing.
		$terms          = $this->get_billing_terms( $wc_product, $order_item );
		$price          = $terms['price'];
		$plan_length    = $terms['interval_count'];
		$plan_interval  = $terms['interval'];
		$trial_length   = $terms['trial_count'];
		$trial_interval = $terms['trial_interval'];
		$signup_fee     = $terms['signup_fee'];
		$total_cycles   = $terms['total_cycles'];

		$free_first = (string) ( $shape['free_first'] ?? ( (int) $trial_length > 0 ? 'trial' : '' ) );
		$currency   = get_woocommerce_currency();
		$frequency  = [
			'interval_unit'  => $plan_interval,
			'interval_count' => (int) $plan_length,
		];
		$price_data = [
			'fixed_price' => [
				'value'         => self::format_paypal_amount( (float) $price, $currency ),
				'currency_code' => $currency,
			],
		];

		// Billing Cycles.
		$billing_cycles = [];

		foreach ( self::get_cycle_layout( $free_first, ! empty( $shape['intro'] ) ) as $index => $role ) {
			$sequence = $index + 1;

			if ( 'free' === $role ) {
				// The trial, or one free billing period. One cycle; PayPal rejects 0.
				$billing_cycles[] = [
					'tenure_type'  => 'TRIAL',
					'sequence'     => $sequence,
					'total_cycles' => 1,
					'frequency'    => 'trial' === $free_first ? [
						'interval_unit'  => $trial_interval,
						'interval_count' => (int) $trial_length,
					] : $frequency,
				];
			} elseif ( 'intro' === $role ) {
				// Discounted cycles; each subscription sets their price and count.
				$billing_cycles[] = [
					'tenure_type'    => 'TRIAL',
					'sequence'       => $sequence,
					'total_cycles'   => 1,
					'pricing_scheme' => $price_data,
					'frequency'      => $frequency,
				];
			} else {
				$billing_cycles[] = [
					'tenure_type'    => 'REGULAR',
					'sequence'       => $sequence,
					'total_cycles'   => (int) $total_cycles,
					'pricing_scheme' => $price_data,
					'frequency'      => $frequency,
				];
			}
		}

		// Payment Preferences.
		$payment_preferences = [
			'auto_bill_outstanding'     => true,
			'setup_fee_failure_action'  => 'CANCEL',
			'payment_failure_threshold' => 3,
			'setup_fee'                 => [
				'value'         => self::format_paypal_amount( (float) $signup_fee, get_woocommerce_currency() ),
				'currency_code' => get_woocommerce_currency(),
			],
		];

		// Final Data.
		$plan_data = [
			'product_id'          => $paypal_product_id,
			'name'                => $name,
			'description'         => $description,
			'billing_cycles'      => $billing_cycles,
			'quantity_supported'  => false,
			'payment_preferences' => $payment_preferences,
		];
		return $plan_data;
	}

	// * -------------------- Utility Methods [end] --------------------------- * //
	// * ---------------------------------------------------------------------- * //


	// * ---------------------------------------------------------------- * //
	// * -------------------- API Operations [start] -------------------- * //
	// ? Keep this section strictly for API operations. No other logic like data extraction should be added here.

	/**
	 * Get PayPal Access Token.
	 */
	private function get_paypal_access_token(): ?string {
		try {
			$url  = $this->api_endpoint . '/v1/oauth2/token';
			$args = [
				'method'  => 'POST',
				'headers' => [
					'Accept'          => 'application/json',
					'Accept-Language' => 'en_US',
					'Authorization'   => 'Basic ' . base64_encode( $this->client_id . ':' . $this->client_secret ), // phpcs:ignore
				],
				'body'    => [
					'grant_type' => 'client_credentials',
				],
			];

			$response      = wp_remote_post( $url, $args );
			$response_data = json_decode( wp_remote_retrieve_body( $response ) );

			if ( isset( $response_data->error ) || ! isset( $response_data->access_token ) ) {
				$error_description = ! empty( $response_data ) ? $response_data->error_description ?? 'Unknown error' : 'Unknown error';
				$log_message       = 'Gateway Error : PayPal access token - ' . $error_description;
				subscrpt_write_log( $log_message );
				subscrpt_write_debug_log( $log_message );

				return null;
			}

			return $response_data->access_token;
		} catch ( Exception $e ) {
			$log_message = $e->getMessage();
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message );

			return null;
		}
	}

	/**
	 * Create PayPal product.
	 *
	 * @param array  $product_data   Product data to create.
	 * @param string $access_token   PayPal Access Token.
	 */
	private function create_paypal_product( array $product_data, string $access_token ): ?object {
		if ( empty( $product_data['name'] ?? null ) || empty( $product_data['type'] ?? null ) ) {
			$log_message = __( 'PayPal Product Creation Error: Product data is incomplete. Name and type are required.', 'subscription' );
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message );
			return null;
		}

		// Prepare the body for the API request.
		$body = [
			'name' => $product_data['name'],
			'type' => $product_data['type'],
		];
		if ( ! empty( $product_data['description'] ?? null ) ) {
			$body['description'] = $product_data['description'];
		}
		if ( ! empty( $product_data['category'] ?? null ) ) {
			$body['category'] = $product_data['category'];
		}
		if ( ! empty( $product_data['image_url'] ?? null ) && ! strpos( $product_data['image_url'], '.test' ) ) {
			$body['image_url'] = $product_data['image_url'];
		}
		if ( ! empty( $product_data['home_url'] ?? null ) && ! strpos( $product_data['home_url'], '.test' ) ) {
			$body['home_url'] = $product_data['home_url'];
		}

		try {
			$url  = $this->api_endpoint . '/v1/catalogs/products';
			$args = [
				'method'  => 'POST',
				'headers' => [
					'Authorization'     => 'Bearer ' . $access_token,
					'Content-Type'      => 'application/json',
					'Prefer'            => 'return=representation',
					'PayPal-Request-Id' => uniqid( 'wp-subs-paypal-', true ),
				],
				'body'    => wp_json_encode( $body ),
			];

			$response      = wp_remote_post( $url, $args );
			$response_data = json_decode( wp_remote_retrieve_body( $response ) );

			if ( empty( $response_data->id ?? null ) ) {
				$log_message = 'Error creating PayPal product: ' . $this->get_paypal_error_message( $response, $response_data );
				subscrpt_write_log( $log_message );
				subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $response_data ) );
				return null;
			}

			return $response_data;
		} catch ( Exception $e ) {
			$log_message = 'Error creating PayPal product: ' . $e->getMessage();
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message );
			return null;
		}
	}

	/**
	 * Create PayPal plan.
	 *
	 * @param array  $plan_data     Plan data to create.
	 * @param string $access_token  PayPal Access Token.
	 */
	private function create_paypal_plan( array $plan_data, string $access_token ): ?object {
		// Prepare the body for the API request.
		$body = [
			'product_id'          => $plan_data['product_id'],
			'name'                => $plan_data['name'],
			'billing_cycles'      => $plan_data['billing_cycles'],
			'payment_preferences' => $plan_data['payment_preferences'],
		];
		if ( ! empty( $plan_data['description'] ?? null ) ) {
			$body['description'] = $plan_data['description'];
		}
		if ( ! empty( $plan_data['quantity_supported'] ?? null ) ) {
			$body['quantity_supported'] = $plan_data['quantity_supported'];
		}

		try {
			$url  = $this->api_endpoint . '/v1/billing/plans';
			$args = [
				'method'  => 'POST',
				'headers' => [
					'Authorization'     => 'Bearer ' . $access_token,
					'Content-Type'      => 'application/json',
					'Prefer'            => 'return=representation',
					'PayPal-Request-Id' => uniqid( 'wp-subs-paypal-', true ),
				],
				'body'    => wp_json_encode( $body ),
			];

			$response      = wp_remote_post( $url, $args );
			$response_data = json_decode( wp_remote_retrieve_body( $response ) );

			if ( empty( $response_data->id ?? null ) ) {
				$log_message = 'Error creating PayPal plan: ' . $this->get_paypal_error_message( $response, $response_data );
				subscrpt_write_log( $log_message );
				subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $response_data ) );
				return null;
			}

			return $response_data;
		} catch ( Exception $e ) {
			$log_message = 'Error creating PayPal plan: ' . $e->getMessage();
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message );
			return null;
		}
	}

	/**
	 * Create PayPal subscription.
	 *
	 * @param array  $paypal_subscription_data PayPal subscription data.
	 * @param string $access_token    PayPal Access Token.
	 */
	private function create_paypal_subscription( array $paypal_subscription_data, string $access_token ): ?object {
		// Prepare the body for the API request.
		$body = [
			'plan_id'             => $paypal_subscription_data['plan_id'],
			'application_context' => $paypal_subscription_data['application_context'],
		];

		// Ties the PayPal subscription to its WooCommerce order, so a return can be checked against it.
		if ( ! empty( $paypal_subscription_data['custom_id'] ) ) {
			$body['custom_id'] = $paypal_subscription_data['custom_id'];
		}

		// Per-subscription plan override (e.g. the setup fee for a mixed order).
		if ( ! empty( $paypal_subscription_data['plan'] ) ) {
			$body['plan'] = $paypal_subscription_data['plan'];
		}

		try {
			$url  = $this->api_endpoint . '/v1/billing/subscriptions';
			$args = [
				'method'  => 'POST',
				'headers' => [
					'Authorization'     => 'Bearer ' . $access_token,
					'Content-Type'      => 'application/json',
					'Prefer'            => 'return=representation',
					'PayPal-Request-Id' => uniqid( 'wp-subs-paypal-', true ),
				],
				'body'    => wp_json_encode( $body ),
			];

			$response      = wp_remote_post( $url, $args );
			$response_data = json_decode( wp_remote_retrieve_body( $response ) );

			if ( empty( $response_data->id ?? null ) ) {
				$log_message = 'Error creating PayPal subscription: ' . $this->get_paypal_error_message( $response, $response_data );
				subscrpt_write_log( $log_message );
				subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $response_data ) );
				return null;
			}

			return $response_data;
		} catch ( Exception $e ) {
			$log_message = 'Error creating PayPal subscription: ' . $e->getMessage();
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message );
			return null;
		}
	}

	/**
	 * Process a refund via PayPal Captures API.
	 *
	 * @param int    $order_id WooCommerce order ID.
	 * @param float  $amount   Amount to refund, or null for full refund.
	 * @param string $reason   Reason for refund.
	 * @return bool|\WP_Error True on success, WP_Error on failure.
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new \WP_Error( 'invalid_order', __( 'Order not found.', 'subscription' ) );
		}

		$capture_id = $order->get_transaction_id();
		if ( ! $capture_id ) {
			return new \WP_Error( 'no_capture_id', __( 'PayPal capture ID not found on this order.', 'subscription' ) );
		}

		// A setup fee and the first cycle are separate sales: refund across them.
		$sales = $order->get_meta( '_wpsubs_paypal_sales' );
		if ( is_array( $sales ) && count( $sales ) > 1 ) {
			return $this->refund_sales( $order, $sales, null === $amount ? (float) $order->get_remaining_refund_amount() : (float) $amount, $reason );
		}

		return $this->refund_sale( $order, $capture_id, $amount, $reason );
	}

	/**
	 * Refund an amount across the PayPal sales of one order, oldest first.
	 *
	 * @param WC_Order $order  The order.
	 * @param array    $sales  Sale id => sale amount.
	 * @param float    $amount Amount to refund.
	 * @param string   $reason Reason for refund.
	 * @return bool|\WP_Error True on success, WP_Error on failure.
	 */
	private function refund_sales( WC_Order $order, array $sales, float $amount, string $reason ) {
		$refunded  = $order->get_meta( '_wpsubs_paypal_sales_refunded' );
		$refunded  = is_array( $refunded ) ? $refunded : [];
		$remaining = round( $amount, 2 );

		foreach ( $sales as $sale_id => $sale_amount ) {
			if ( $remaining <= 0 ) {
				break;
			}

			$available = round( (float) $sale_amount - (float) ( $refunded[ $sale_id ] ?? 0 ), 2 );
			$part      = min( $remaining, $available );
			if ( $part <= 0 ) {
				continue;
			}

			$result = $this->refund_sale( $order, (string) $sale_id, $part, $reason );
			if ( is_wp_error( $result ) ) {
				$order->update_meta_data( '_wpsubs_paypal_sales_refunded', $refunded );
				$order->save();
				return $result;
			}

			$refunded[ $sale_id ] = round( (float) ( $refunded[ $sale_id ] ?? 0 ) + $part, 2 );
			$remaining            = round( $remaining - $part, 2 );
		}

		$order->update_meta_data( '_wpsubs_paypal_sales_refunded', $refunded );
		$order->save();

		if ( $remaining > 0 ) {
			return new \WP_Error( 'paypal_refund_exceeds_sales', __( 'The refund is larger than what is left to refund on this order\'s PayPal payments.', 'subscription' ) );
		}

		return true;
	}

	/**
	 * Refund one PayPal sale.
	 *
	 * @param WC_Order   $order      The order.
	 * @param string     $capture_id PayPal sale id.
	 * @param float|null $amount     Amount to refund, or null for the whole sale.
	 * @param string     $reason     Reason for refund.
	 * @return bool|\WP_Error True on success, WP_Error on failure.
	 */
	private function refund_sale( WC_Order $order, string $capture_id, $amount, $reason ) {
		$access_token = $this->get_paypal_access_token();
		if ( ! $access_token ) {
			return new \WP_Error( 'no_access_token', __( 'Failed to get PayPal access token.', 'subscription' ) );
		}

		try {
			$url  = $this->api_endpoint . "/v1/payments/sale/{$capture_id}/refund";
			$body = [];

			if ( null !== $amount ) {
				$body['amount'] = [
					'total'    => self::format_paypal_amount( (float) $amount, $order->get_currency() ),
					'currency' => $order->get_currency(),
				];
			}

			if ( ! empty( $reason ) ) {
				$body['description'] = substr( $reason, 0, 255 );
			}

			$args = [
				'method'  => 'POST',
				'headers' => [
					'Authorization'     => 'Bearer ' . $access_token,
					'Content-Type'      => 'application/json',
					'PayPal-Request-Id' => uniqid( 'wp-subs-refund-', true ),
				],
				'body'    => wp_json_encode( $body ),
			];

			$response      = wp_remote_post( $url, $args );
			$response_code = (int) wp_remote_retrieve_response_code( $response );
			$response_data = json_decode( wp_remote_retrieve_body( $response ) );

			if ( 201 === $response_code ) {
				$refund_id = $response_data->id ?? '';
				$order->add_order_note(
					sprintf(
						// translators: %s: PayPal refund ID.
						__( 'PayPal refund initiated. Refund ID: %s', 'subscription' ),
						$refund_id
					)
				);
				return true;
			}

			$error_message = $response_data->message ?? $response_data->error_description ?? 'Unknown error';
			$log_message   = 'PayPal refund failed: ' . $error_message;
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $response_data ) );

			return new \WP_Error( 'paypal_refund_failed', $error_message );

		} catch ( Exception $e ) {
			$log_message = 'PayPal refund exception: ' . $e->getMessage();
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message );
			return new \WP_Error( 'paypal_refund_exception', $e->getMessage() );
		}
	}

	/**
	 * Cancel, suspend or activate a PayPal subscription.
	 *
	 * @param string $agreement_id PayPal subscription ID.
	 * @param string $action       cancel, suspend or activate.
	 * @param string $reason       Reason shown in PayPal.
	 * @return bool Whether PayPal confirmed it.
	 */
	private function send_agreement_action( string $agreement_id, string $action, string $reason ): bool {
		$access_token = $this->get_paypal_access_token();
		if ( ! $access_token ) {
			subscrpt_write_log( 'Access token not found. Retrying.' );

			$access_token = $this->get_paypal_access_token();
			if ( ! $access_token ) {
				subscrpt_write_log( 'Access token not found.' );
				return false;
			}
		}

		$response = wp_remote_post(
			$this->api_endpoint . "/v1/billing/subscriptions/$agreement_id/$action",
			[
				'timeout' => 20,
				'headers' => [
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( [ 'reason' => $reason ] ),
			]
		);

		// A timeout or an empty error response has no message, so only the status code confirms it.
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		$response_data = json_decode( wp_remote_retrieve_body( $response ) );
		$log_message   = "PayPal subscription {$agreement_id} {$action} failed [{$code}]: " . $this->get_paypal_error_message( $response, is_object( $response_data ) ? $response_data : null );
		subscrpt_write_log( $log_message );
		subscrpt_write_debug_log( $log_message );

		return false;
	}

	/**
	 * Get PayPal order details.
	 *
	 * @param string $order_id      PayPal Order ID.
	 */
	public function get_paypal_order( string $order_id ) {
		// Get PayPal Access Token.
		$access_token = $this->get_paypal_access_token();
		if ( ! $access_token ) {
			subscrpt_write_log( 'Failed to get PayPal order; Access Token unavailable.' );
			return false;
		}

		try {
			$url  = $this->api_endpoint . "/v2/checkout/orders/$order_id";
			$args = [
				'method'  => 'GET',
				'headers' => [
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				],
			];

			$response      = wp_remote_get( $url, $args );
			$response_data = json_decode( wp_remote_retrieve_body( $response ) );

			if ( empty( $response_data->id ?? null ) ) {
				$log_message = 'Error getting PayPal order: ' . ( $response_data->error_description ?? $response_data->message ?? 'Unknown error' );
				subscrpt_write_log( $log_message );
				subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $response_data ) );
				return null;
			}

			return $response_data;
		} catch ( Exception $e ) {
			$log_message = 'Failed to get PayPal order; ' . $e->getMessage();
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message );
			return false;
		}
	}

	/**
	 * Get PayPal subscription details.
	 *
	 * @param string $subscription_id PayPal Subscription ID.
	 */
	public function get_paypal_subscription( string $subscription_id ): ?object {
		// Get PayPal Access Token.
		$access_token = $this->get_paypal_access_token();
		if ( ! $access_token ) {
			subscrpt_write_log( 'Failed to get PayPal Subscription; Access Token unavailable.' );
			return null;
		}

		try {
			$url  = $this->api_endpoint . "/v1/billing/subscriptions/$subscription_id";
			$args = [
				'method'  => 'GET',
				'headers' => [
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				],
			];

			$response      = wp_remote_get( $url, $args );
			$response_data = json_decode( wp_remote_retrieve_body( $response ) );

			if ( empty( $response_data->id ?? null ) ) {
				$log_message = 'Error getting PayPal subscription: ' . ( $response_data->error_description ?? $response_data->message ?? 'Unknown error' );
				subscrpt_write_log( $log_message );
				subscrpt_write_debug_log( $log_message . ' ' . wp_json_encode( $response_data ) );
				return null;
			}

			return $response_data;
		} catch ( Exception $e ) {
			$log_message = 'Failed to get PayPal subscription; ' . $e->getMessage();
			subscrpt_write_log( $log_message );
			subscrpt_write_debug_log( $log_message );
			return null;
		}
	}

	// * -------------------- API Operations [end] -------------------- * //
	// * -------------------------------------------------------------- * //
}
