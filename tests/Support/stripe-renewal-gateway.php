<?php
/**
 * Free's Stripe renewal hooks, run in a PHP process of its own.
 *
 * The Stripe class extends WooCommerce Stripe's gateway, so loading it needs that
 * class declared, and once declared it cannot be taken away again:
 * StripeRenewalCloneTest checks the suite runs without it. StripeRenewalGatewayTest
 * runs this script instead, as PlansProGateTest runs plans-with-pro.php.
 *
 * Prints JSON, one entry per scenario: whether after_create_renew_order() charged
 * the renewal, the Stripe meta copy_stripe_metadata() wrote to it, its payment
 * method, the subscription's `_subscrpt_auto_renew` afterwards, and the meta
 * Helper::clone_stripe_metadata_for_renewal() wrote when called on its own, as
 * pro's early renewal calls it.
 *
 * @package SpringDevs\Subscription
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped

/**
 * Store meta as WordPress does, as a string: `true` reads back as '1'. The
 * suite's stub keeps the PHP value, and the clone reads the flag strictly.
 *
 * @param int    $post_id Post id.
 * @param string $key     Meta key.
 * @param mixed  $value   Value.
 *
 * @return bool
 */
function update_post_meta( $post_id, $key, $value ) {
	$GLOBALS['wp_post_meta'][ $post_id ][ $key ] = is_scalar( $value ) ? (string) $value : $value;
	return true;
}

require dirname( __DIR__ ) . '/bootstrap.php';

use SpringDevs\Subscription\Illuminate\Gateways\Stripe\Stripe;
use SpringDevs\Subscription\Illuminate\Helper;

/**
 * WooCommerce Stripe's gateway, as much of it as declaring free's subclass needs.
 */
class WC_Stripe_Payment_Gateway {}

/**
 * A saved payment token, as WooCommerce stores one.
 */
class Fake_Payment_Token {
	/**
	 * Gateway id.
	 *
	 * @var string
	 */
	private $gateway;

	/**
	 * Stripe PaymentMethod id.
	 *
	 * @var string
	 */
	private $token;

	/**
	 * Build the token.
	 *
	 * @param string $gateway Gateway id.
	 * @param string $token   Stripe PaymentMethod id.
	 */
	public function __construct( string $gateway, string $token ) {
		$this->gateway = $gateway;
		$this->token   = $token;
	}

	/**
	 * Gateway id.
	 *
	 * @return string
	 */
	public function get_gateway_id() {
		return $this->gateway;
	}

	/**
	 * Stripe PaymentMethod id.
	 *
	 * @return string
	 */
	public function get_token() {
		return $this->token;
	}
}

/**
 * WooCommerce's token store: the customer's default token is a global.
 */
class WC_Payment_Tokens {
	/**
	 * The default token.
	 *
	 * @param int $user_id User id.
	 *
	 * @return Fake_Payment_Token|null
	 */
	public static function get_customer_default_token( $user_id ) {
		return $GLOBALS['fake_default_token'][ $user_id ] ?? null;
	}
}

/**
 * WooCommerce Stripe's API: PaymentMethods are a global, keyed by id.
 */
class WC_Stripe_API {
	/**
	 * Retrieve a Stripe object.
	 *
	 * @param string $path API path.
	 *
	 * @return object
	 */
	public static function retrieve( $path ) {
		$GLOBALS['fake_stripe_calls'][] = $path;
		$id                             = substr( $path, strlen( 'payment_methods/' ) );

		if ( isset( $GLOBALS['fake_payment_methods'][ $id ] ) ) {
			return (object) [ 'customer' => $GLOBALS['fake_payment_methods'][ $id ] ];
		}

		return (object) [ 'error' => (object) [ 'message' => 'No such PaymentMethod' ] ];
	}
}

/**
 * Free's gateway, recording a charge instead of calling Stripe.
 */
class Recording_Stripe extends Stripe {
	/**
	 * Renewal orders charged.
	 *
	 * @var int[]
	 */
	public $charged = [];

	/**
	 * Record the charge.
	 *
	 * @param object $renewal_order Renewal order.
	 */
	public function pay_renew_order( $renewal_order ) {
		$this->charged[] = $renewal_order->get_id();
	}
}

/**
 * An order with a payment method and meta, recording what is written to it.
 */
class Fake_Renewal_Order {
	/**
	 * Order id.
	 *
	 * @var int
	 */
	private $id;

	/**
	 * Payment method.
	 *
	 * @var string
	 */
	public $method;

	/**
	 * Meta on the order.
	 *
	 * @var array
	 */
	private $meta;

	/**
	 * Meta written to the order.
	 *
	 * @var array
	 */
	public $written = [];

	/**
	 * WordPress user who placed the order.
	 *
	 * @var int
	 */
	private $customer_id;

	/**
	 * Build the order.
	 *
	 * @param int    $id          Order id.
	 * @param string $method      Payment method.
	 * @param array  $meta        Meta on the order.
	 * @param int    $customer_id WordPress user who placed it.
	 */
	public function __construct( int $id, string $method, array $meta = [], int $customer_id = 0 ) {
		$this->id          = $id;
		$this->method      = $method;
		$this->meta        = $meta;
		$this->customer_id = $customer_id;
	}

	/**
	 * WordPress user who placed the order.
	 *
	 * @return int
	 */
	public function get_customer_id() {
		return $this->customer_id;
	}

	/**
	 * Order id.
	 *
	 * @return int
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Payment method.
	 *
	 * @return string
	 */
	public function get_payment_method() {
		return $this->method;
	}

	/**
	 * Payment method title.
	 *
	 * @return string
	 */
	public function get_payment_method_title() {
		return $this->method;
	}

	/**
	 * Meta value.
	 *
	 * @param string $key Meta key.
	 *
	 * @return string
	 */
	public function get_meta( $key ) {
		return $this->meta[ $key ] ?? '';
	}

	/**
	 * Record a meta write.
	 *
	 * @param string $key   Meta key.
	 * @param mixed  $value Value.
	 */
	public function update_meta_data( $key, $value ) {
		$this->written[ $key ] = $value;
	}

	/**
	 * Record the payment method.
	 *
	 * @param string $method Method id.
	 */
	public function set_payment_method( $method ) {
		$this->method = $method;
	}

	/**
	 * Ignore the title.
	 *
	 * @param string $title Title.
	 */
	public function set_payment_method_title( $title ) {}
}

$stripe_ids = [
	'_stripe_customer_id' => 'cus_1',
	'_stripe_source_id'   => 'pm_1',
];

// [ old order's method, its meta, saved `_subscrpt_auto_renew` (null: never written), store renewal process ].
$scenarios = [
	'woopayments'           => [ 'woocommerce_payments', [ '_stripe_customer_id' => 'cus_1' ], null, 'auto' ],
	'stripe_sepa_debit'     => [ 'stripe_sepa_debit', $stripe_ids, null, 'auto' ],
	'flag_off'              => [ 'stripe', $stripe_ids, '0', 'auto' ],
	'missing_flag_auto'     => [ 'stripe', $stripe_ids, null, 'auto' ],
	'missing_flag_manual'   => [ 'stripe', $stripe_ids, null, 'manual' ],
	'stripe_prefix_no_meta' => [ 'stripe_link', [], null, 'auto' ],
	'one_time_method'       => [ 'stripe_p24', $stripe_ids, null, 'auto' ],
];

$results = [];

foreach ( $scenarios as $name => [ $method, $meta, $flag, $process ] ) {
	$GLOBALS['wp_post_meta'] = [];
	$GLOBALS['wp_options']   = [ 'wp_subscription_renewal_process' => $process ];

	if ( null !== $flag ) {
		$GLOBALS['wp_post_meta'][10]['_subscrpt_auto_renew'] = $flag;
	}

	$gateway = new Recording_Stripe();
	$old     = new Fake_Renewal_Order( 11, $method, $meta );
	$new     = new Fake_Renewal_Order( 12, '' );

	$gateway->copy_stripe_metadata( $new, $old, 10 );
	$gateway->after_create_renew_order( $new, $old, 10 );

	$results[ $name ] = [
		'charged' => in_array( 12, $gateway->charged, true ),
		'written' => $new->written,
		'method'  => $new->method,
		'flag'    => $GLOBALS['wp_post_meta'][10]['_subscrpt_auto_renew'] ?? null,
	];

	// The clone on its own, from the same starting meta.
	$GLOBALS['wp_post_meta'] = [];

	if ( null !== $flag ) {
		$GLOBALS['wp_post_meta'][10]['_subscrpt_auto_renew'] = $flag;
	}

	$cloned = new Fake_Renewal_Order( 13, '' );
	Helper::clone_stripe_metadata_for_renewal( 10, $old, $cloned );

	$results[ $name ]['cloned'] = $cloned->written;
}

// A customer who made another saved card default: [ default token, PaymentMethods and their Stripe customers ].
$default_card_scenarios = [
	'default_card'                => [ new Fake_Payment_Token( 'stripe', 'pm_2' ), [ 'pm_2' => 'cus_1' ] ],
	'default_card_other_customer' => [ new Fake_Payment_Token( 'stripe', 'pm_2' ), [ 'pm_2' => 'cus_9' ] ],
	'default_card_detached'       => [ new Fake_Payment_Token( 'stripe', 'pm_2' ), [] ],
	'default_other_gateway'       => [ new Fake_Payment_Token( 'stripe_sepa_debit', 'pm_2' ), [ 'pm_2' => 'cus_1' ] ],
	'default_is_order_card'       => [ new Fake_Payment_Token( 'stripe', 'pm_1' ), [ 'pm_1' => 'cus_1' ] ],
	'no_default_card'             => [ null, [] ],
];

foreach ( $default_card_scenarios as $name => [ $token, $payment_methods ] ) {
	$GLOBALS['wp_post_meta']         = [];
	$GLOBALS['wp_options']           = [ 'wp_subscription_renewal_process' => 'auto' ];
	$GLOBALS['fake_default_token']   = [ 5 => $token ];
	$GLOBALS['fake_payment_methods'] = $payment_methods;
	$GLOBALS['fake_stripe_calls']    = [];

	$gateway = new Recording_Stripe();
	$old     = new Fake_Renewal_Order( 11, 'stripe', $stripe_ids, 5 );
	$new     = new Fake_Renewal_Order( 12, '' );

	$gateway->copy_stripe_metadata( $new, $old, 10 );
	$gateway->after_create_renew_order( $new, $old, 10 );

	$results[ $name ] = [
		'charged'      => in_array( 12, $gateway->charged, true ),
		'written'      => $new->written,
		'method'       => $new->method,
		'stripe_calls' => $GLOBALS['fake_stripe_calls'],
	];
}

echo wp_json_encode( $results );
