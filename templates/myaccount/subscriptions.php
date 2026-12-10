<?php
/**
 * Subscriptions Table
 *
 * @var int $current_page
 * @var WP_Query $postslist
 *
 * This template can be overridden by copying it to <your_theme>/subscription/myaccount/subscriptions.php
 *
 * @package SpringDevs\Subscription
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included inside a function or method; these variables are local to it.

use SpringDevs\Subscription\Illuminate\Helper;
use SpringDevs\Subscription\Illuminate\Subscription\Subscription;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<table class="woocommerce-orders-table woocommerce-MyAccount-orders shop_table shop_table_responsive my_account_orders account-orders-table my_account_subscrpt">
	<thead>
		<tr>
			<th scope="col" class="subscrpt-id"><?php esc_html_e( 'Subscription', 'subscription' ); ?></th>
			<th scope="col" class="order-status"><?php esc_html_e( 'Status', 'subscription' ); ?></th>
			<th scope="col" class="order-product"><?php esc_html_e( 'Product', 'subscription' ); ?></th>
			<th scope="col" class="subscrpt-next-date"><?php esc_html_e( 'Next Payment', 'subscription' ); ?></th>
			<th scope="col" class="subscrpt-total"><?php esc_html_e( 'Total', 'subscription' ); ?></th>
			<th scope="col" class="subscrpt-action"><?php esc_html_e( 'Actions', 'subscription' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php
		if ( $postslist->have_posts() ) :
			while ( $postslist->have_posts() ) :
				$postslist->the_post();

				$subscription_id   = get_the_ID();
				$subscription_data = Helper::get_subscription_data( $subscription_id );

				if ( ! $subscription_data ) {
					continue;
				}

				$subscrpt_status = $subscription_data['status'] ?? '';
				$verbose_status  = Helper::get_verbose_status( $subscrpt_status );

				$order_id      = $subscription_data['order']['order_id'] ?? 0;
				$order_item_id = $subscription_data['order']['order_item_id'] ?? 0;

				$wc_order   = wc_get_order( $order_id );
				$order_item = $wc_order ? $wc_order->get_item( $order_item_id ) : null;

				if ( ! $wc_order || ! $order_item ) {
					subscrpt_write_log( sprintf( 'Order or order item not found for subscription #%d', $subscription_id ) );
					continue;
				}

				$product_id   = $subscription_data['product']['product_id'] ?? 0;
				$product_name = $order_item->get_name();

				$start_date = $subscription_data['start_date'] ?? '';
				$start_date = ! empty( $start_date ) ? wp_date( 'F j, Y', strtotime( $start_date ) ) : '-';

				$next_date = $subscription_data['next_date'] ?? '';
				$next_date = ! empty( $next_date ) && SpringDevs\Subscription\Illuminate\Helper::has_next_payment( $subscrpt_status ) ? subscrpt_format_next_date( $subscription_id, wp_date( 'F j, Y', strtotime( $next_date ) ) ) : '-';

				$trial      = get_post_meta( get_the_ID(), '_subscrpt_trial', true );
				$trial_mode = get_post_meta( get_the_ID(), '_subscrpt_trial_mode', true );
				$trial_mode = empty( $trial_mode ) ? 'off' : $trial_mode;

				// Renewal total, already net of any discount that recurs.
				$display_totals = Helper::get_subscription_display_totals( $subscription_id, $order_item );
				$price          = $display_totals['total'];

				$product_price_html = Helper::format_price_with_order_item( $price, $order_item->get_id() );

				$is_grace_period = isset( $subscription_data['grace_period'] );
				$grace_remaining = $subscription_data['grace_period']['remaining_days'] ?? 0;

				$my_account_page_id = get_option( 'woocommerce_myaccount_page_id' );
				$my_account_url     = get_permalink( $my_account_page_id );
				$view_sub_endpoint  = Subscription::get_user_endpoint( 'view_subs' );
				$view_sub_url       = wc_get_endpoint_url( $view_sub_endpoint, get_the_ID(), $my_account_url );
				?>

				<tr>
					<td data-title="<?php echo esc_attr__( 'Subscription', 'subscription' ); ?>"><?php the_ID(); ?></td>

					<td data-title="<?php echo esc_attr__( 'Status', 'subscription' ); ?>">
						<?php if ( $is_grace_period && $grace_remaining > 0 ) : ?>
							<span class="subscrpt-legacy-status subscrpt-legacy-status--active grace-active">
								<?php esc_html_e( 'Active', 'subscription' ); ?>

								<?php
									$grace_remaining_text = sprintf(
										// translators: Number of days remaining in grace period.
										__( '%d days remaining!', 'subscription' ),
										$grace_remaining
									);
								?>
								<span class="grace-icon" data-tooltip="<?php echo esc_attr( $grace_remaining_text ); ?>">
									<span class="dashicons dashicons-warning"></span>
								</span>
							</span>
						<?php else : ?>
							<span class="subscrpt-legacy-status subscrpt-legacy-status--<?php echo esc_attr( strtolower( $subscrpt_status ) ); ?>">
								<?php echo esc_html( mb_strlen( $verbose_status ) > 9 ? mb_substr( $verbose_status, 0, 9 ) . '...' : $verbose_status ); ?>
							</span>
						<?php endif; ?>
					</td>
					
					<td data-title="<?php echo esc_attr__( 'Product', 'subscription' ); ?>"><?php echo esc_html( $product_name ); ?></td>
					
					<?php if ( 'on' !== $trial_mode || ! SpringDevs\Subscription\Illuminate\Helper::has_next_payment( $subscrpt_status ) ) : ?>
						<td data-title="<?php echo esc_attr__( 'Next Payment', 'subscription' ); ?>"><?php echo esc_html( $next_date ); ?></td>
					<?php else : ?>
						<td data-title="<?php echo esc_attr__( 'Next Payment', 'subscription' ); ?>"><small><?php esc_html_e( 'First Billing:', 'subscription' ); ?> </small><?php echo esc_html( $start_date ); ?></td>
					<?php endif; ?>

					<td data-title="<?php echo esc_attr__( 'Total', 'subscription' ); ?>"><?php echo wp_kses_post( $product_price_html ); ?></td>

					<td data-title="<?php echo esc_attr__( 'Actions', 'subscription' ); ?>">						
						<a href="<?php echo esc_url( $view_sub_url ); ?>" class="woocommerce-button <?php echo esc_attr( $wp_button_class ); ?> button view">
							<?php echo esc_html_e( 'View', 'subscription' ); ?>
						</a>
					</td>
				</tr>
				<?php
			endwhile;
			wp_reset_postdata();
		else :
			?>
			<tr>
				<td colspan="6">
					<p style="text-align: center;">
						<?php echo esc_html_e( 'No subscriptions available yet.', 'subscription' ); ?>
					</p>
				</td>
			</tr>
			<?php
		endif;
		?>
	</tbody>
</table>

<?php if ( 1 < $postslist->max_num_pages ) : ?>
	<div class="woocommerce-pagination woocommerce-pagination--without-numbers woocommerce-Pagination">
		<?php if ( 1 !== $current_page ) : ?>
			<a class="woocommerce-button woocommerce-button--previous woocommerce-Button woocommerce-Button--previous button<?php echo esc_attr( $wp_button_class ); ?>" href="<?php echo esc_url( wc_get_endpoint_url( Subscription::get_user_endpoint( 'subs_list' ), $current_page - 1 ) ); ?>"><?php esc_html_e( 'Previous', 'subscription' ); ?></a>
		<?php endif; ?>

		<?php if ( intval( $postslist->max_num_pages ) !== $current_page ) : ?>
			<a class="woocommerce-button woocommerce-button--next woocommerce-Button woocommerce-Button--next button<?php echo esc_attr( $wp_button_class ); ?>" href="<?php echo esc_url( wc_get_endpoint_url( Subscription::get_user_endpoint( 'subs_list' ), $current_page + 1 ) ); ?>"><?php esc_html_e( 'Next', 'subscription' ); ?></a>
		<?php endif; ?>
	</div>
<?php endif; ?>
