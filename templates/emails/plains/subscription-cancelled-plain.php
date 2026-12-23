<?php
/**
 * Mail template for Subscription cancelled (Customer).
 *
 * @var string $email_heading Email Heading.
 * @var int $id Subscription id.
 * @var string $customer_name Customer display name, may be empty.
 * @var string $product_name Product name.
 * @var int $qty Subscription Quantity.
 * @var string $amount Subscription Amount with price format.
 * @var string $view_subscription_url Subscription view URL.
 *
 * @package SpringDevs\Subscription
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included inside a function or method; these variables are local to it.

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo esc_html( '= ' . $email_heading . " =\n\n" );

if ( ! empty( $customer_name ) ) {
	/* translators: %s: Customer display name. */
	echo esc_html( sprintf( __( 'Hi %s,', 'subscription' ), $customer_name ) ) . "\n\n";
} else {
	echo esc_html__( 'Hi there,', 'subscription' ) . "\n\n";
}

// translators: <b></b> tag.
$opening_paragraph = __( 'Your subscription is %1$s Cancelled! %2$s', 'subscription' );

echo wp_kses_post( sprintf( $opening_paragraph, '<b>', '</b>' ) . "\n\n" );

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

// translators: Subscription id.
echo esc_html( sprintf( __( 'Subscription Id: %s', 'subscription' ), $id ) . "\n" );

// translators: Product name.
echo esc_html( sprintf( __( 'Product: %s', 'subscription' ), $product_name ) . "\n" );

// translators: Subscription quantity.
echo esc_html( sprintf( __( 'Qty: %s', 'subscription' ), $qty ) . "\n" );

// translators: Subscription amount.
echo wp_kses_post( sprintf( __( 'Amount: %s', 'subscription' ), $amount ) . "\n" );


echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

echo esc_html__( 'View subscription:', 'subscription' ) . ' ' . esc_url_raw( $view_subscription_url ) . "\n\n";

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own hook, not ours to rename.
echo esc_html( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
