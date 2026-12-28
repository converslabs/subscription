<?php
/**
 * Admin integrations screen.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Admin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integrations class
 *
 * @package SpringDevs\Subscription\Admin
 */
class Integrations {
	/**
	 * Integrations list.
	 *
	 * @var array
	 */
	protected $integrations = [];

	/**
	 * Initialize the class
	 */
	public function __construct() {
		// Initialize.
		add_action( 'init', [ $this, 'init' ], 10 );

		// Admin menu (sidebar).
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ), 20 );

		// WPSubscription navbar.
		add_filter( 'subscrpt_admin_header_menu_items', [ $this, 'add_integrations_menu_item' ], 10, 2 );

		// Enqueue integrations scripts.
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_integrations_scripts' ] );

		// Integrations AJAX handler.
		// add_action( 'admin_ajax_integrations_handler', [ $this,'integrations_handler_callback' ] );
		// add_action( 'admin_ajax_nopriv_integrations_handler', [ $this,'integrations_handler_callback' ] );
	}

	/**
	 * Initialize the integrations.
	 */
	public function init() {
		// Set integrations.
		$this->integrations = $this->get_integrations();
	}

	/**
	 * Register submenu under `subscriptions` menu.
	 *
	 * @return void
	 */
	public function register_admin_menu() {
		$parent_slug = 'wp-subscription';
		add_submenu_page(
			$parent_slug,
			__( 'Integrations', 'subscription' ),
			__( 'Integrations', 'subscription' ),
			'manage_options',
			'wp-subscription-integrations',
			[ $this, 'render_integrations_page' ],
		);
	}

	/**
	 * Add Integrations link to the WPSubscription admin header menu.
	 *
	 * @param array  $menu_items Array of menu items.
	 * @param string $current Current active menu item slug.
	 */
	public function add_integrations_menu_item( $menu_items, $current ) {
		$menu_items[] = [
			'slug'  => 'wp-subscription-integrations',
			'label' => __( 'Integrations', 'subscription' ),
			'url'   => admin_url( 'admin.php?page=wp-subscription-integrations' ),
		];
		return $menu_items;
	}

	/**
	 * Enqueue scripts for integrations page.
	 */
	public function enqueue_integrations_scripts() {
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( $screen->id, 'wp-subscription-integrations' ) ) {
			return;
		}

		wp_enqueue_script( 'subscrpt-integrations', SUBSCRPT_ASSETS . '/js/integration_settings.js', [ 'wp-i18n' ], SUBSCRPT_VERSION, true );
		wp_set_script_translations( 'subscrpt-integrations', 'subscription', SUBSCRPT_PATH . '/languages' );

		wp_localize_script(
			'subscrpt-integrations',
			'subscrptIntegrations',
			array(
				'nonce'   => wp_create_nonce( 'subscrpt_integration_install_nonce' ),
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			)
		);

		// Browser-side filter rail. Enqueued on this hook, not in the render
		// callback, so it always loads.
		wp_enqueue_script( 'subscrpt-integrations-filter', SUBSCRPT_ASSETS . '/js/admin/integrations-filter.js', [], SUBSCRPT_VERSION, true );
	}

	/**
	 * Handle AJAX request for integrations.
	 */
	public function integrations_handler_callback() {
		check_ajax_referer( 'wp_subs_integrations_nonce', 'nonce' );

		$action_callback = ! empty( $_POST['action_callback'] ) ? sanitize_text_field( wp_unslash( $_POST['action_callback'] ) ) : '';

		dd( '🔽 action_callback', $action_callback );
	}

	/**
	 * Check if a payment gateway is installed and active.
	 *
	 * @param string $gateway_id Gateway ID.
	 * @param bool   $partial_match Whether to allow partial match of gateway ID.
	 * @return bool
	 */
	public static function is_gateway_installed( $gateway_id, $partial_match = false ) {
		$installed_gateways = WC()->payment_gateways()->payment_gateways();

		// Partial match check. For gateways with dynamic IDs.
		if ( $partial_match ) {
			foreach ( $installed_gateways as $key => $gateway ) {
				if ( strpos( $key, $gateway_id ) !== false ) {
					return true;
				}
			}
			return false;
		}

		return isset( $installed_gateways[ $gateway_id ] );
	}

	/**
	 * Check if a payment gateway is enabled.
	 *
	 * @param string $gateway_id Gateway ID.
	 * @param bool   $partial_match Whether to allow partial match of gateway ID.
	 * @return bool
	 */
	public static function is_gateway_enabled( $gateway_id, $partial_match = false ) {
		$installed_gateways = WC()->payment_gateways()->payment_gateways();

		// Partial match check. For gateways with dynamic IDs.
		if ( $partial_match ) {
			foreach ( $installed_gateways as $key => $gateway ) {
				if ( strpos( $key, $gateway_id ) !== false ) {
					return $gateway->is_available();
				}
			}
			return false;
		}

		if ( ! isset( $installed_gateways[ $gateway_id ] ) ) {
			return false;
		}
		return $installed_gateways[ $gateway_id ]->is_available();
	}



	/**
	 * Check if a gateway is installed by plugin file.
	 *
	 * @param string $plugin_file Plugin file path.
	 * @return bool
	 */
	protected function is_plugin_installed( $plugin_file ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		return isset( $plugins[ $plugin_file ] );
	}

	/**
	 * Check if a gateway plugin is active.
	 *
	 * @param string $plugin_file Plugin file path.
	 * @return bool
	 */
	protected function is_plugin_active( $plugin_file ) {
		return is_plugin_active( $plugin_file );
	}

	/**
	 * Find the basename of an installed plugin from its wp.org slug.
	 *
	 * @param string $slug The wp.org plugin slug, which is also its directory.
	 * @return string The plugin basename, or an empty string when not installed.
	 */
	protected function find_plugin_file( $slug ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $plugin_file ) {
			if ( 0 === strpos( $plugin_file, $slug . '/' ) ) {
				return $plugin_file;
			}
		}
		return '';
	}

	/**
	 * Mark a gateway card installed when its plugin is on disk, and give it an
	 * Activate action for when that plugin is inactive.
	 *
	 * Gateway cards otherwise detect installation by a class the plugin declares,
	 * which only exists while it is active, so an installed-but-inactive gateway
	 * offered "Install Now" and the install failed on the existing folder.
	 *
	 * @param array  $integration The integration card.
	 * @param string $slug        The wp.org plugin slug.
	 * @return array
	 */
	protected function with_gateway_plugin_state( array $integration, $slug ) {
		$plugin_file = $this->find_plugin_file( $slug );
		if ( '' === $plugin_file ) {
			return $integration;
		}

		$integration['is_installed'] = true;
		$integration['plugin_file']  = $plugin_file;
		$integration['actions'][]    = [
			'action'   => 'activate',
			'label'    => __( 'Activate', 'subscription' ),
			'type'     => 'function',
			'function' => "subscrptActivatePlugin(this, '" . esc_js( $plugin_file ) . "')",
		];
		return $integration;
	}

	/**
	 * Check if a payment gateway is enabled.
	 *
	 * @param string $gateway_id Gateway ID.
	 */
	public function is_payment_gateway_enabled( $gateway_id ) {
		$gateways = WC()->payment_gateways->get_available_payment_gateways();
		return isset( $gateways[ $gateway_id ] );
	}

	/**
	 * Get the list of integrations.
	 *
	 * @return array
	 */
	protected function get_integrations(): array {
		$integrations = [
			'paypal'   => [
				'title'              => 'PayPal',
				'description'        => __( 'Accept recurring subscription payments directly through PayPal.', 'subscription' ),
				'icon_url'           => SUBSCRPT_ASSETS . '/images/integrations/paypal.svg',
				'type'               => 'payment_gateway',
				'is_installed'       => 'on' === get_option( 'wp_subs_paypal_integration_enabled', 'off' ),
				'is_active'          => self::is_gateway_enabled( 'wp_subscription_paypal' ),
				'supports_recurring' => true,
				'actions'            => [
					// [
					// 'action'   => 'install',
					// 'label'    => 'Install Now',
					// 'type'     => 'function',
					// 'function' => 'wpSubsInstallPaypalIntegration()',
					// ],
					[
						'action' => 'settings',
						'label'  => __( 'Settings', 'subscription' ),
						'type'   => 'link',
						'url'    => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=wp_subscription_paypal' ),
					],
					// [
					// 'action'   => 'uninstall',
					// 'label'    => 'Uninstall',
					// 'type'     => 'function',
					// 'function' => 'wpSubsUninstallPaypalIntegration()',
					// 'class'    => 'button button-primary wp-subs-button-danger',
					// ],
				],
			],
			'mercadopago' => [
				'title'              => 'Mercado Pago',
				'description'        => __( 'Accept recurring subscription payments with Mercado Pago (Latin America).', 'subscription' ),
				'icon_url'           => SUBSCRPT_ASSETS . '/images/integrations/mercadopago.svg',
				'type'               => 'payment_gateway',
				'is_installed'       => true,
				'is_active'          => self::is_gateway_enabled( 'wp_subscription_mercadopago' ),
				'supports_recurring' => true,
				'actions'            => [
					[
						'action' => 'settings',
						'label'  => __( 'Settings', 'subscription' ),
						'type'   => 'link',
						'url'    => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=wp_subscription_mercadopago' ),
					],
				],
			],
			'stripe'   => [
				'title'              => 'Stripe',
				'description'        => __( 'Process subscription payments securely with Stripe.', 'subscription' ),
				'icon_url'           => SUBSCRPT_ASSETS . '/images/integrations/stripe.png',
				'type'               => 'payment_gateway',
				'is_installed'       => class_exists( 'WC_Stripe' ),
				'is_active'          => self::is_gateway_enabled( 'stripe' ),
				'supports_recurring' => true,
				'actions'            => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'woocommerce-gateway-stripe')",
					],
					[
						'action' => 'settings',
						'label'  => __( 'Settings', 'subscription' ),
						'type'   => 'link',
						'url'    => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe&panel=settings' ),
					],
				],
			],
			'paddle'   => [
				'title'              => 'Paddle',
				'description'        => __( 'Process subscription payments securely with Paddle.', 'subscription' ),
				'icon_url'           => SUBSCRPT_ASSETS . '/images/integrations/paddle.svg',
				'type'               => 'payment_gateway',
				'is_installed'       => class_exists( 'SmartPayWoo\Gateways\Paddle\SmartPay_Paddle' ),
				'is_active'          => self::is_gateway_enabled( 'smartpay_paddle' ),
				'supports_recurring' => true,
				'actions'            => [
					[
						'action' => 'install',
						'label'  => __( 'Get Paddle', 'subscription' ),
						'type'   => 'external_link',
						'url'    => 'https://wpsmartpay.com/paddle-for-woocommerce/',
					],
					[
						'action'     => 'enable',
						'label'      => __( 'Enable Gateway', 'subscription' ),
						'type'       => 'toggle_option',
						'option_key' => 'woocommerce_enable_paddle_gateway',
						'value'      => true,
					],
					[
						'action' => 'settings',
						'label'  => __( 'Settings', 'subscription' ),
						'type'   => 'link',
						'url'    => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=smartpay_paddle&from=WCADMIN_PAYMENT_SETTINGS' ),
					],
					[
						'label' => __( 'More Details', 'subscription' ),
						'type'  => 'external_link',
						'url'   => 'https://wpsmartpay.com/paddle-for-woocommerce/',
					],
				],
			],
			'mollie'   => [
				'title'              => 'Mollie',
				'description'        => __( 'Pay for subscriptions with Mollie Payments for WooCommerce.', 'subscription' ),
				'icon_url'           => SUBSCRPT_ASSETS . '/images/integrations/mollie.png',
				'type'               => 'payment_gateway',
				'is_pro'             => true,
				'is_installed'       => class_exists( 'Mollie\WooCommerce\Activation\ActivationModule' ),
				'is_active'          => self::is_gateway_enabled( 'mollie_wc_gateway', true ),
				'supports_recurring' => true,
				'actions'            => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'mollie-payments-for-woocommerce')",
					],
					[
						'action' => 'settings',
						'label'  => __( 'Settings', 'subscription' ),
						'type'   => 'link',
						'url'    => admin_url( 'admin.php?page=wc-settings&tab=mollie_settings' ),
					],
					[
						'label' => __( 'More Details', 'subscription' ),
						'type'  => 'external_link',
						'url'   => 'https://docs.wpsubscription.co/en/wpsubscription-payment-with-mollie?utm_source=plugin&utm_medium=admin&utm_campaign=docs',
					],
				],
			],
			'razorpay' => [
				'title'              => 'Razorpay',
				'description'        => __( 'Pay for subscriptions securely with Razorpay for WooCommerce.', 'subscription' ),
				'icon_url'           => SUBSCRPT_ASSETS . '/images/integrations/razorpay.png',
				'type'               => 'payment_gateway',
				'is_pro'             => true,
				'is_beta'            => true,
				'is_installed'       => class_exists( 'WC_Razorpay' ),
				'is_active'          => self::is_gateway_enabled( 'razorpay' ),
				'supports_recurring' => true,
				'actions'            => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'woo-razorpay')",
					],
					[
						'action' => 'settings',
						'label'  => __( 'Settings', 'subscription' ),
						'type'   => 'link',
						'url'    => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=razorpay' ),
					],
					[
						'label' => __( 'More Details', 'subscription' ),
						'type'  => 'external_link',
						'url'   => 'https://docs.wpsubscription.co/en/wpsubscription-payment-with-razorpay?utm_source=plugin&utm_medium=admin&utm_campaign=docs',
					],
				],
			],
			'xendit'   => [
				'title'              => 'Xendit',
				'description'        => __( 'Pay for subscriptions securely with Xendit for WooCommerce.', 'subscription' ),
				'icon_url'           => SUBSCRPT_ASSETS . '/images/integrations/xendit.png',
				'type'               => 'payment_gateway',
				'is_pro'             => true,
				'is_beta'            => true,
				'is_installed'       => class_exists( 'WC_Xendit_CC' ),
				'is_active'          => self::is_gateway_enabled( 'xendit' ),
				'supports_recurring' => true,
				'actions'            => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'woo-xendit-virtual-accounts')",
					],
					[
						'action' => 'settings',
						'label'  => __( 'Settings', 'subscription' ),
						'type'   => 'link',
						'url'    => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=xendit_gateway' ),
					],
					[
						'label' => __( 'More Details', 'subscription' ),
						'type'  => 'external_link',
						'url'   => 'https://docs.wpsubscription.co/en/wpsubscription-payment-with-xendit?utm_source=plugin&utm_medium=admin&utm_campaign=docs',
					],
				],
			],
			'paystack' => [
				'title'              => 'Paystack',
				'description'        => __( 'Pay for subscriptions securely with Paystack for WooCommerce.', 'subscription' ),
				'icon_url'           => SUBSCRPT_ASSETS . '/images/integrations/paystack.png',
				'type'               => 'payment_gateway',
				'is_pro'             => true,
				'is_beta'            => true,
				'is_installed'       => class_exists( 'WC_Gateway_Paystack' ),
				'is_active'          => self::is_gateway_enabled( 'paystack' ),
				'supports_recurring' => true,
				'actions'            => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'woo-paystack')",
					],
					[
						'action' => 'settings',
						'label'  => __( 'Settings', 'subscription' ),
						'type'   => 'link',
						'url'    => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=paystack' ),
					],
				],
			],
			'woopayments' => [
				'title'              => 'WooPayments',
				'description'        => __( 'Renew subscriptions automatically with cards saved by WooPayments.', 'subscription' ),
				'icon_url'           => SUBSCRPT_ASSETS . '/images/integrations/woopayments.svg',
				'type'               => 'payment_gateway',
				'is_pro'             => true,
				'is_beta'            => true,
				'is_installed'       => defined( 'WCPAY_PLUGIN_FILE' ),
				'is_active'          => self::is_gateway_enabled( 'woocommerce_payments' ),
				'supports_recurring' => true,
				'actions'            => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'woocommerce-payments')",
					],
					[
						'action' => 'settings',
						'label'  => __( 'Settings', 'subscription' ),
						'type'   => 'link',
						'url'    => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments' ),
					],
				],
			],
		];

		$integrations['stripe']   = $this->with_gateway_plugin_state( $integrations['stripe'], 'woocommerce-gateway-stripe' );
		$integrations['paystack'] = $this->with_gateway_plugin_state( $integrations['paystack'], 'woo-paystack' );
		$integrations['mollie']   = $this->with_gateway_plugin_state( $integrations['mollie'], 'mollie-payments-for-woocommerce' );
		$integrations['razorpay'] = $this->with_gateway_plugin_state( $integrations['razorpay'], 'woo-razorpay' );
		$integrations['xendit']   = $this->with_gateway_plugin_state( $integrations['xendit'], 'woo-xendit-virtual-accounts' );
		$integrations['woopayments'] = $this->with_gateway_plugin_state( $integrations['woopayments'], 'woocommerce-payments' );

		// Third-party integrations (requires Pro plugin to function).
		$third_party = [
			// LMS.
			'tutor_lms'   => [
				'title'        => 'Tutor LMS',
				'description'  => __( 'Restrict course access based on subscription status. Enroll and unenroll students automatically.', 'subscription' ),
				'icon_url'     => SUBSCRPT_ASSETS . '/images/integrations/tutor-lms.jpeg',
				'type'         => 'third_party',
				'is_pro'       => true,
				'category'     => 'lms',
				'is_installed' => $this->is_plugin_installed( 'tutor/tutor.php' ),
				'is_active'    => is_plugin_active( 'tutor/tutor.php' ) && class_exists( 'TUTOR\Tutor' ),
				'actions'      => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'tutor')",
					],
					[
						'action'   => 'activate',
						'label'    => __( 'Activate', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptActivatePlugin(this, 'tutor/tutor.php')",
					],
					[
						'label' => __( 'Learn More', 'subscription' ),
						'type'  => 'external_link',
						'url'   => 'https://docs.wpsubscription.co/en/wpsubscription-tutor-lms?utm_source=plugin&utm_medium=admin&utm_campaign=docs',
					],
				],
			],
			'learnpress'  => [
				'title'        => 'LearnPress',
				'description'  => __( 'Connect subscriptions with LearnPress courses. Enroll users automatically when subscriptions are active.', 'subscription' ),
				'icon_url'     => SUBSCRPT_ASSETS . '/images/integrations/learnpress.png',
				'type'         => 'third_party',
				'is_pro'       => true,
				'category'     => 'lms',
				'is_installed' => $this->is_plugin_installed( 'learnpress/learnpress.php' ),
				'is_active'    => is_plugin_active( 'learnpress/learnpress.php' ) && class_exists( 'LearnPress' ),
				'actions'      => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'learnpress')",
					],
					[
						'action'   => 'activate',
						'label'    => __( 'Activate', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptActivatePlugin(this, 'learnpress/learnpress.php')",
					],
					[
						'label' => __( 'Learn More', 'subscription' ),
						'type'  => 'external_link',
						'url'   => 'https://docs.wpsubscription.co/en/wpsubscription-learnpress-lms?utm_source=plugin&utm_medium=admin&utm_campaign=docs',
					],
				],
			],
			'learndash'   => [
				'title'        => 'LearnDash',
				'description'  => __( 'Sync subscription status with LearnDash group enrollment and course access.', 'subscription' ),
				'icon_url'     => SUBSCRPT_ASSETS . '/images/integrations/learndash.jpeg',
				'type'         => 'third_party',
				'is_pro'       => true,
				'category'     => 'lms',
				'is_installed' => $this->is_plugin_installed( 'sfwd-lms/sfwd_lms.php' ),
				'is_active'    => is_plugin_active( 'sfwd-lms/sfwd_lms.php' ) && class_exists( 'LearnDash\Core\App' ),
				'actions'      => [
					[
						'action' => 'install',
						'label'  => __( 'Get LearnDash', 'subscription' ),
						'type'   => 'external_link',
						'url'    => 'https://www.learndash.com/',
					],
					[
						'action'   => 'activate',
						'label'    => __( 'Activate', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptActivatePlugin(this, 'sfwd-lms/sfwd_lms.php')",
					],
					[
						'label' => __( 'Learn More', 'subscription' ),
						'type'  => 'external_link',
						'url'   => 'https://docs.wpsubscription.co/en/wpsubscription-learndash-lms?utm_source=plugin&utm_medium=admin&utm_campaign=docs',
					],
				],
			],
			// CRM.
			'fluentcrm'   => [
				'title'        => 'FluentCRM',
				'description'  => __( 'Trigger email sequences and manage contacts based on subscription events and status changes.', 'subscription' ),
				'icon_url'     => SUBSCRPT_ASSETS . '/images/integrations/fluentcrm.png',
				'type'         => 'third_party',
				'is_pro'       => true,
				'category'     => 'crm',
				'is_installed' => $this->is_plugin_installed( 'fluent-crm/fluent-crm.php' ),
				'is_active'    => class_exists( 'FluentCrm\App\Services\Funnel\BaseTrigger' ),
				'actions'      => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'fluent-crm')",
					],
					[
						'action'   => 'activate',
						'label'    => __( 'Activate', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptActivatePlugin(this, 'fluent-crm/fluent-crm.php')",
					],
					[
						'label' => __( 'Learn More', 'subscription' ),
						'type'  => 'external_link',
						'url'   => 'https://docs.wpsubscription.co/en/wpsubscription-fluent-crm?utm_source=plugin&utm_medium=admin&utm_campaign=docs',
					],
				],
			],
			// Automation.
			'automatorwp' => [
				'title'        => 'AutomatorWP',
				'description'  => __( 'Build powerful automations triggered by subscription events without writing any code.', 'subscription' ),
				'icon_url'     => SUBSCRPT_ASSETS . '/images/integrations/automatorwp.png',
				'type'         => 'third_party',
				'is_pro'       => true,
				'category'     => 'automation',
				'is_installed' => $this->is_plugin_installed( 'automatorwp/automatorwp.php' ),
				'is_active'    => is_plugin_active( 'automatorwp/automatorwp.php' ) && class_exists( 'AutomatorWP' ),
				'actions'      => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'automatorwp')",
					],
					[
						'action'   => 'activate',
						'label'    => __( 'Activate', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptActivatePlugin(this, 'automatorwp/automatorwp.php')",
					],
					// [
					// 'label' => __( 'Learn More', 'subscription' ),
					// 'type'  => 'external_link',
					// 'url'   => 'https://docs.wpsubscription.co/en/',
					// ],
				],
			],
			'wpfusion'    => [
				'title'        => 'WP Fusion',
				'description'  => __( 'Sync subscription data with your CRM and marketing platforms through WP Fusion.', 'subscription' ),
				'icon_url'     => SUBSCRPT_ASSETS . '/images/integrations/wp-fusion.png',
				'type'         => 'third_party',
				'is_pro'       => true,
				'category'     => 'automation',
				'is_installed' => $this->is_plugin_installed( 'wp-fusion/wp-fusion.php' ) || class_exists( 'WPF_Integrations_Base' ),
				'is_active'    => class_exists( 'WPF_Integrations_Base' ),
				'actions'      => [
					[
						'action' => 'install',
						'label'  => __( 'Get WP Fusion', 'subscription' ),
						'type'   => 'external_link',
						'url'    => 'https://wpfusion.com/',
					],
					[
						'action'   => 'activate',
						'label'    => __( 'Activate', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptActivatePlugin(this, 'wp-fusion/wp-fusion.php')",
					],
					// [
					// 'label' => __( 'Learn More', 'subscription' ),
					// 'type'  => 'external_link',
					// 'url'   => 'https://docs.wpsubscription.co/en/',
					// ],
				],
			],
			// Email Marketing.
			'mailpoet'    => [
				'title'        => 'MailPoet',
				'description'  => __( 'Add subscribers to MailPoet lists and trigger email automations based on subscription lifecycle events.', 'subscription' ),
				'icon_url'     => SUBSCRPT_ASSETS . '/images/integrations/mailpoet.png',
				'type'         => 'third_party',
				'is_pro'       => true,
				'category'     => 'email',
				'is_installed' => $this->is_plugin_installed( 'mailpoet/mailpoet.php' ) || is_plugin_active( 'mailpoet-premium/mailpoet-premium.php' ),
				'is_active'    => is_plugin_active( 'mailpoet/mailpoet.php' ) || is_plugin_active( 'mailpoet-premium/mailpoet-premium.php' ),
				'actions'      => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'mailpoet')",
					],
					[
						'action'   => 'activate',
						'label'    => __( 'Activate', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptActivatePlugin(this, 'mailpoet/mailpoet.php')",
					],
					[
						'label' => __( 'Learn More', 'subscription' ),
						'type'  => 'external_link',
						'url'   => 'https://docs.wpsubscription.co/en/wpsubscription-mailpoet?utm_source=plugin&utm_medium=admin&utm_campaign=docs',
					],
				],
			],
			// License Management.
			'wp_soft_lic' => [
				'title'        => 'WP Software License',
				'description'  => __( 'Issue and validate software licenses for subscription-based digital products.', 'subscription' ),
				'icon_url'     => SUBSCRPT_ASSETS . '/images/integrations/wp-software-license.png',
				'type'         => 'third_party',
				'is_pro'       => true,
				'category'     => 'license',
				'is_installed' => $this->is_plugin_installed( 'software-license/software-license.php' ),
				'is_active'    => is_plugin_active( 'software-license/software-license.php' ) && class_exists( 'WOO_SL' ),
				'actions'      => [
					[
						'action' => 'install',
						'label'  => __( 'Get Plugin', 'subscription' ),
						'type'   => 'external_link',
						'url'    => 'https://wpsoftwarelicense.com/',
					],
					[
						'action'   => 'activate',
						'label'    => __( 'Activate', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptActivatePlugin(this, 'software-license/software-license.php')",
					],
					// [
					// 'label' => __( 'Learn More', 'subscription' ),
					// 'type'  => 'external_link',
					// 'url'   => 'https://docs.wpsubscription.co/en/',
					// ],
				],
			],
			'license_mgr' => [
				'title'        => 'License Manager for WooCommerce',
				'description'  => __( 'Generate and manage software license keys that are automatically tied to active subscriptions.', 'subscription' ),
				'icon_url'     => SUBSCRPT_ASSETS . '/images/integrations/license-manager.png',
				'type'         => 'third_party',
				'is_pro'       => true,
				'category'     => 'license',
				'is_installed' => $this->is_plugin_installed( 'license-manager-for-woocommerce/license-manager-for-woocommerce.php' ),
				'is_active'    => is_plugin_active( 'license-manager-for-woocommerce/license-manager-for-woocommerce.php' ) && class_exists( 'LicenseManagerForWooCommerce\Models\Resources\License' ),
				'actions'      => [
					[
						'action'   => 'install',
						'label'    => __( 'Install Now', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptInstallPlugin(this, 'license-manager-for-woocommerce')",
					],
					[
						'action'   => 'activate',
						'label'    => __( 'Activate', 'subscription' ),
						'type'     => 'function',
						'function' => "subscrptActivatePlugin(this, 'license-manager-for-woocommerce/license-manager-for-woocommerce.php')",
					],
					// [
					// 'label' => __( 'Learn More', 'subscription' ),
					// 'type'  => 'external_link',
					// 'url'   => 'https://docs.wpsubscription.co/en/',
					// ],
				],
			],
		];
		$integrations = array_merge( $integrations, $third_party );

		// Add more integrations as needed.
		$integrations = apply_filters( 'wpsubs_integrations', $integrations );

		return $integrations;
	}

	/**
	 * Filter actions.
	 *
	 * @param array $integrations Integrations array.
	 */
	protected function filter_integration_actions( array $integrations ): array {
		$cleaned_integrations = [];

		foreach ( $integrations as $integration ) {
			$is_installed = $integration['is_installed'] ?? false;
			$is_active    = $integration['is_active'] ?? false;

			// A gateway card is "active" when its gateway is enabled, which is not
			// the same as its plugin being active; read the plugin itself.
			$plugin_file   = $integration['plugin_file'] ?? '';
			$plugin_active = '' !== $plugin_file ? is_plugin_active( $plugin_file ) : $is_active;

			$cleaned_actions   = [];
			$shown_install_url = null;

			foreach ( $integration['actions'] as $integration_action ) {
				$action_tag = $integration_action['action'] ?? null;

				if ( 'install' === $action_tag ) {
					if ( ! $is_installed ) {
						$cleaned_actions[] = $integration_action;
						$shown_install_url = $integration_action['url'] ?? null;
					}
					continue;
				}
				if ( 'uninstall' === $action_tag ) {
					if ( $is_installed ) {
						$cleaned_actions[] = $integration_action;
					}
					continue;
				}
				if ( 'activate' === $action_tag ) {
					if ( $is_installed && ! $plugin_active ) {
						$cleaned_actions[] = $integration_action;
					}
					continue;
				}
				if ( 'enable' === $action_tag ) {
					if ( $is_installed && ! $is_active ) {
						$cleaned_actions[] = $integration_action;
					}
					continue;
				}
				if ( 'settings' === $action_tag ) {
					if ( $is_installed && ( '' === $plugin_file || $plugin_active ) ) {
						$cleaned_actions[] = $integration_action;
					}
					continue;
				}

				// Default. Skip a "More Details"-style link that just repeats the
				// install/"Get X" link already shown (e.g. Paddle), so the card
				// does not carry the same URL twice.
				if ( null !== $shown_install_url && ( $integration_action['url'] ?? null ) === $shown_install_url ) {
					continue;
				}
				$cleaned_actions[] = $integration_action;
			}

			// Overwrite.
			$integration['actions'] = $cleaned_actions;
			$cleaned_integrations[] = $integration;
		}

		return $cleaned_integrations;
	}

	/**
	 * Render the Integrations admin page.
	 */
	public function render_integrations_page() {
		$integrations = $this->integrations;
		$integrations = $this->filter_integration_actions( $integrations );

		$menu = new \SpringDevs\Subscription\Admin\Menu();
		$menu->render_admin_header( __( 'Integrations', 'subscription' ) );
		include 'views/integrations.php';
		$menu->render_admin_footer();
	}
}
