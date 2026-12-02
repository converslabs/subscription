<?php
/**
 * Plan detail - Products tab.
 *
 * Lists the products attached to this plan group. In free this is read-only:
 * products are connected from their own editor. With Pro active, an "Add
 * Products" bulk picker is available here.
 *
 * @var array $plan Plan (PlanPresenter shape).
 *
 * @package SpringDevs\Subscription\Admin
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included inside a function or method; these variables are local to it.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$pro_active = function_exists( 'subscrpt_pro_activated' ) && subscrpt_pro_activated();
// Products can only be attached once the plan group has at least one term.
$has_terms = ! empty( $plan['terms'] );
?>
<div style="padding-top:8px;">

	<?php if ( empty( $plan['products'] ) ) : ?>
		<div class="wpsubs-empty">
			<div class="wpsubs-empty__icon">📦</div>
			<h3 class="wpsubs-empty__title"><?php esc_html_e( 'No products connected', 'subscription' ); ?></h3>
			<?php if ( ! $has_terms ) : ?>
				<p class="wpsubs-empty__desc"><?php esc_html_e( 'Add at least one duration on the Durations tab before attaching products.', 'subscription' ); ?></p>
			<?php else : ?>
				<p class="wpsubs-empty__desc"><?php esc_html_e( 'Add products to this plan and set their prices here, or connect a product from its own Subscription tab.', 'subscription' ); ?></p>
				<button type="button" class="wpsubs-btn wpsubs-btn--primary" style="margin-top:20px;" data-wpsubs-modal-open="subscrpt-add-product">
					<span class="dashicons dashicons-plus-alt2" style="font-size:16px;width:16px;height:16px;line-height:1;"></span>
					<?php esc_html_e( 'Add Products', 'subscription' ); ?>
				</button>
			<?php endif; ?>
		</div>
	<?php else : ?>

		<?php
		/**
		 * Render the price table for a set of relation rows (Duration /
		 * Regular / Offer / Status). Each editable cell has a read view + a
		 * hidden input revealed by the card's Edit/Save buttons (JS).
		 *
		 * When $one_time is provided, a "One-time purchase" row is appended: its
		 * price is the product's/variation's native WooCommerce price and the
		 * card's single Save persists both the plan relations and the one-time
		 * native price. Pro-gated (read-only + Pro badge when Pro is inactive).
		 *
		 * @param array      $rows     Price rows (term / regular / offer / …).
		 * @param array|null $one_time One-time data: enabled, regular, offer.
		 */
		$subscrpt_render_rows = function ( $rows, $one_time = null ) {
			?>
			<table class="wpsubs-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Duration', 'subscription' ); ?></th>
						<th>
							<?php esc_html_e( 'Regular Price', 'subscription' ); ?>
							<?php echo wp_kses_post( wpsubs_render_hint( __( 'The recurring price charged each billing cycle.', 'subscription' ) ) ); ?>
						</th>
						<th>
							<?php esc_html_e( 'Offer Price', 'subscription' ); ?>
							<?php echo wp_kses_post( wpsubs_render_hint( __( 'A discounted recurring price shown in place of the regular price. Leave empty for no discount.', 'subscription' ) ) ); ?>
						</th>
						<th><?php esc_html_e( 'Status', 'subscription' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr data-subscrpt-relation="<?php echo esc_attr( $row['relation_id'] ); ?>" data-plan-id="<?php echo esc_attr( isset( $row['plan_id'] ) ? $row['plan_id'] : '' ); ?>">

							<td><?php echo esc_html( $row['term'] ); ?></td>
							<td>
								<span class="subscrpt-pe-view"><?php echo esc_html( $row['regular'] ); ?></span>
								<input type="number" min="0" step="0.01" class="wpsubs-input subscrpt-pe-edit" data-field="regular_price" value="<?php echo esc_attr( $row['regular_raw'] ); ?>" placeholder="0.00" style="display:none;width:120px;max-width:100%;" />
							</td>
							<td>
								<span class="subscrpt-pe-view"><?php echo ! empty( $row['has_offer'] ) ? esc_html( $row['offer'] ) : '<span style="color:var(--wpsubs-text-subtle);">&mdash;</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static dash markup / escaped price. ?></span>
								<input type="number" min="0" step="0.01" class="wpsubs-input subscrpt-pe-edit" data-field="sale_price" value="<?php echo esc_attr( $row['offer_raw'] ); ?>" placeholder="0.00" style="display:none;width:120px;max-width:100%;" />
							</td>
							<td>
								<span class="subscrpt-pe-view">
									<?php if ( ! empty( $row['exclude'] ) ) : ?>
										<span class="wpsubs-badge wpsubs-badge--draft"><?php esc_html_e( 'Disabled', 'subscription' ); ?></span>
									<?php else : ?>
										<span class="wpsubs-badge wpsubs-badge--active"><?php esc_html_e( 'Enabled', 'subscription' ); ?></span>
									<?php endif; ?>
								</span>
								<label class="wpsubs-settings-toggle-label subscrpt-pe-edit" style="display:none;align-items:center;" title="<?php esc_attr_e( 'Enable this plan for the product', 'subscription' ); ?>">
									<input type="checkbox" class="wpsubs-toggle" data-field="enabled" <?php checked( empty( $row['exclude'] ) ); ?> />
									<span class="wpsubs-toggle-ui" aria-hidden="true"></span>
								</label>
							</td>
						</tr>
					<?php endforeach; ?>

					<?php
					if ( is_array( $one_time ) ) :
						$subscrpt_ot_on   = ! empty( $one_time['enabled'] );
						$subscrpt_ot_reg  = (string) $one_time['regular'];
						$subscrpt_ot_off  = (string) $one_time['offer'];
						$subscrpt_ot_dash = '<span style="color:var(--wpsubs-text-subtle);">&mdash;</span>';
						$subscrpt_ot_rdsp = '' !== $subscrpt_ot_reg ? esc_html( \SpringDevs\Subscription\Admin\PlanPresenter::money( (float) $subscrpt_ot_reg ) ) : $subscrpt_ot_dash;
						$subscrpt_ot_odsp = '' !== $subscrpt_ot_off ? esc_html( \SpringDevs\Subscription\Admin\PlanPresenter::money( (float) $subscrpt_ot_off ) ) : $subscrpt_ot_dash;
						?>
						<tr data-subscrpt-onetime data-subscrpt-onetime-row style="border-top:2px solid var(--wpsubs-border,#e5e7eb);background:var(--wpsubs-surface-muted,#f6f7f7);">
							<td>
								<span style="display:inline-flex;align-items:center;gap:6px;">
									<span class="dashicons dashicons-cart" style="flex:0 0 auto;font-size:15px;width:15px;height:15px;color:var(--wpsubs-text-subtle);"></span>
									<?php esc_html_e( 'One-time purchase', 'subscription' ); ?>
									<?php echo wp_kses_post( wpsubs_render_hint( __( 'A single, non-recurring purchase at the product’s regular WooCommerce price.', 'subscription' ) ) ); ?>
								</span>
							</td>
						<?php
						// Two independent conditions, so two wrappers: the outer is the card's
						// read/edit cycle, the inner is the toggle. One element carrying both
						// would have them fight over `display`.
						$subscrpt_ot_hidden = $subscrpt_ot_on ? '' : ' style="display:none;"';
						?>
						<td>
							<span class="subscrpt-pe-view"><?php echo wp_kses_post( $subscrpt_ot_rdsp ); ?></span>
							<span class="subscrpt-pe-edit" style="display:none;">
								<span data-subscrpt-onetime-price<?php echo $subscrpt_ot_hidden; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal. ?>>
									<input type="number" min="0" step="0.01" class="wpsubs-input" data-ot-field="price" value="<?php echo esc_attr( $subscrpt_ot_reg ); ?>" placeholder="0.00" style="max-width:110px;" />
								</span>
							</span>
						</td>
						<td>
							<span class="subscrpt-pe-view"><?php echo wp_kses_post( $subscrpt_ot_odsp ); ?></span>
							<span class="subscrpt-pe-edit" style="display:none;">
								<span data-subscrpt-onetime-price<?php echo $subscrpt_ot_hidden; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal. ?>>
									<input type="number" min="0" step="0.01" class="wpsubs-input" data-ot-field="offer" value="<?php echo esc_attr( $subscrpt_ot_off ); ?>" placeholder="<?php esc_attr_e( 'No offer', 'subscription' ); ?>" style="max-width:110px;" />
								</span>
							</span>
						</td>
							<td>
								<span class="subscrpt-pe-view">
									<?php if ( $subscrpt_ot_on ) : ?>
										<span class="wpsubs-badge wpsubs-badge--active"><?php esc_html_e( 'Enabled', 'subscription' ); ?></span>
									<?php else : ?>
										<span class="wpsubs-badge wpsubs-badge--draft"><?php esc_html_e( 'Disabled', 'subscription' ); ?></span>
									<?php endif; ?>
								</span>
									<label class="wpsubs-settings-toggle-label subscrpt-pe-edit" style="display:none;align-items:center;" title="<?php esc_attr_e( 'Offer this product for one-time purchase', 'subscription' ); ?>">
										<input type="checkbox" class="wpsubs-toggle" data-subscrpt-onetime-enable <?php checked( $subscrpt_ot_on ); ?> />
										<span class="wpsubs-toggle-ui" aria-hidden="true"></span>
									</label>
							</td>
						</tr>
					<?php endif; ?>
				</tbody>
			</table>
			<?php
		};

		/**
		 * Render the price-card header controls: Edit / Cancel / Save.
		 * JS toggles the card into edit mode and saves the plan prices via REST.
		 */
		$subscrpt_price_actions = function () {
			?>
			<button type="button" class="wpsubs-btn wpsubs-btn--outline wpsubs-btn--sm" data-subscrpt-edit-prices>
				<span class="dashicons dashicons-edit" style="font-size:15px;width:15px;height:15px;line-height:1;"></span>
				<?php esc_html_e( 'Edit prices', 'subscription' ); ?>
			</button>
			<button type="button" class="wpsubs-btn wpsubs-btn--outline wpsubs-btn--sm" data-subscrpt-cancel-prices style="display:none;"><?php esc_html_e( 'Cancel', 'subscription' ); ?></button>
			<button type="button" class="wpsubs-btn wpsubs-btn--primary wpsubs-btn--sm" data-subscrpt-save-prices style="display:none;"><?php esc_html_e( 'Save', 'subscription' ); ?></button>
			<?php
		};

		/**
		 * Render a simple product's one-time purchase card (its own toggle + Save).
		 * One-time is product-specific: the price is the product’s native
		 * WooCommerce price (regular = one-time, sale = offer). Pro-gated: disabled
		 * with a Pro badge when Pro is inactive. Variable products use the
		 * per-variation one-time row inside render_rows().
		 *
		 * @param array $product Product entry (PlanPresenter shape).
		 */
		$subscrpt_render_onetime = function ( $product ) {
			$subscrpt_on        = ! empty( $product['one_time_on'] );
			$subscrpt_show_body = $subscrpt_on;
			?>
			<div style="width:90%;border-top:1px dashed var(--wpsubs-border-strong,#d1d5db);margin:16px auto 0;"></div>
			<div data-subscrpt-onetime data-subscrpt-onetime-card data-product-id="<?php echo esc_attr( $product['id'] ); ?>" style="border:1px solid var(--wpsubs-border,#e5e7eb);border-radius:8px;background:var(--wpsubs-surface,#fff);margin-top:14px;">
				<div style="display:flex;align-items:center;gap:10px;padding:11px 14px;">
					<span class="dashicons dashicons-cart" style="flex:0 0 auto;font-size:16px;width:16px;height:16px;color:var(--wpsubs-text-subtle);"></span>
					<strong style="font-size:13px;color:var(--wpsubs-text);"><?php esc_html_e( 'One-time purchase', 'subscription' ); ?></strong>
					<?php echo wp_kses_post( wpsubs_render_hint( __( 'This is the product’s regular WooCommerce price, charged when a customer buys it once instead of subscribing.', 'subscription' ) ) ); ?>
					<span class="wpsubs-toolbar__spacer"></span>
					<?php // The switch saves itself (plans.js): Save lives in the price row below, which hides while it is off. ?>
					<label class="wpsubs-settings-toggle-label" style="display:inline-flex;align-items:center;gap:6px;font-size:12px;color:var(--wpsubs-text-muted);cursor:pointer;">
						<input type="checkbox" class="wpsubs-toggle" data-subscrpt-onetime-enable <?php checked( $subscrpt_on ); ?> />
						<span class="wpsubs-toggle-ui" aria-hidden="true"></span>
						<span><?php esc_html_e( 'Allow one-time purchase', 'subscription' ); ?></span>
					</label>
				</div>
				<div data-subscrpt-onetime-body style="padding:12px 14px;border-top:1px solid var(--wpsubs-border,#e5e7eb);<?php echo $subscrpt_show_body ? '' : 'display:none;'; ?>">
					<?php // Flex on an inner row: the body's own inline display is what the switch toggles. ?>
					<div style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">
						<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:16px;max-width:460px;flex:1 1 360px;">
							<label style="display:flex;flex-direction:column;gap:5px;font-size:12px;color:var(--wpsubs-text-muted);">
								<?php esc_html_e( 'Regular Price', 'subscription' ); ?>
								<input type="number" min="0" step="0.01" class="wpsubs-input" data-ot-field="price" value="<?php echo esc_attr( $product['ot_regular'] ); ?>" placeholder="0.00" style="width:100%;box-sizing:border-box;" />
							</label>
							<label style="display:flex;flex-direction:column;gap:5px;font-size:12px;color:var(--wpsubs-text-muted);">
								<?php esc_html_e( 'Offer Price', 'subscription' ); ?>
								<input type="number" min="0" step="0.01" class="wpsubs-input" data-ot-field="offer" value="<?php echo esc_attr( $product['ot_offer'] ); ?>" placeholder="<?php esc_attr_e( 'No offer', 'subscription' ); ?>" style="width:100%;box-sizing:border-box;" />
							</label>
						</div>
						<button type="button" class="wpsubs-btn wpsubs-btn--primary wpsubs-btn--sm" data-subscrpt-onetime-save style="margin-left:auto;"><?php esc_html_e( 'Save', 'subscription' ); ?></button>
					</div>
				</div>
			</div>
			<?php
		};

		/**
		 * Render a simple product's "Allow User Cancellation" card. The switch
		 * saves itself (plans.js), as the one-time switch does. Variable products
		 * set it per variation in the product editor.
		 *
		 * @param array $product Product entry (PlanPresenter shape).
		 */
		$subscrpt_render_user_cancel = function ( $product ) {
			?>
			<div data-subscrpt-user-cancel-card data-product-id="<?php echo esc_attr( $product['id'] ); ?>" style="border:1px solid var(--wpsubs-border,#e5e7eb);border-radius:8px;background:var(--wpsubs-surface,#fff);margin-top:14px;">
				<div style="display:flex;align-items:center;gap:10px;padding:11px 14px;">
					<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 640" width="16" height="16" fill="currentColor" aria-hidden="true" focusable="false" style="flex:0 0 auto;color:var(--wpsubs-text-subtle);"><path d="M431.2 476.5L163.5 208.8C141.1 240.2 128 278.6 128 320C128 426 214 512 320 512C361.5 512 399.9 498.9 431.2 476.5zM476.5 431.2C498.9 399.8 512 361.4 512 320C512 214 426 128 320 128C278.5 128 240.1 141.1 208.8 163.5L476.5 431.2zM64 320C64 178.6 178.6 64 320 64C461.4 64 576 178.6 576 320C576 461.4 461.4 576 320 576C178.6 576 64 461.4 64 320z"/></svg>
					<strong style="font-size:13px;color:var(--wpsubs-text);"><?php esc_html_e( 'User cancellation', 'subscription' ); ?></strong>
					<?php echo wp_kses_post( wpsubs_render_hint( __( 'Allow subscribers to cancel their subscription manually from their account dashboard. Applies to subscriptions bought after the change.', 'subscription' ) ) ); ?>
					<span class="wpsubs-toolbar__spacer"></span>
					<label class="wpsubs-settings-toggle-label" style="display:inline-flex;align-items:center;gap:6px;font-size:12px;color:var(--wpsubs-text-muted);cursor:pointer;">
						<input type="checkbox" class="wpsubs-toggle" data-subscrpt-user-cancel-enable <?php checked( ! empty( $product['user_cancel'] ) ); ?> />
						<span class="wpsubs-toggle-ui" aria-hidden="true"></span>
						<span><?php esc_html_e( 'Allow User Cancellation', 'subscription' ); ?></span>
					</label>
				</div>
			</div>
			<?php
		};
	?>

		<div data-subscrpt-browse data-per-page="10">
			<div class="wpsubs-toolbar" style="margin-bottom:14px;">
				<div class="wpsubs-search">
					<div class="wpsubs-input-wrap wpsubs-input-wrap--icon-l">
						<svg class="wpsubs-input-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 11A6 6 0 1 1 5 11a6 6 0 0 1 12 0z"/></svg>
						<input type="search" class="wpsubs-input" placeholder="<?php esc_attr_e( 'Search products...', 'subscription' ); ?>" data-subscrpt-browse-search />
					</div>
				</div>

				<?php
				wpsubs_render_per_page_select(
					array(
						'name'  => 'subscrpt_products_per_page',
						'attrs' => array( 'data-subscrpt-browse-perpage' => '1' ),
					)
				);
				?>

				<div class="wpsubs-toolbar__spacer"></div>

				<button type="button" class="wpsubs-btn wpsubs-btn--outline" data-wpsubs-modal-open="subscrpt-bulk-price">
					<span class="dashicons dashicons-money-alt" style="font-size:16px;width:16px;height:16px;line-height:1;"></span>
					<?php esc_html_e( 'Quick price update', 'subscription' ); ?>
				</button>
			</div>

			<div class="wpsubs-accordion" data-multi="1" data-subscrpt-product-list data-subscrpt-sortable="products">
			<?php $subscrpt_is_first = true; ?>
			<?php foreach ( $plan['products'] as $product ) : ?>
				<?php $subscrpt_panel_id = 'subscrpt-prod-' . (int) $product['id']; ?>
				<div class="wpsubs-accordion__item" data-subscrpt-browse-item data-subscrpt-sort-item="<?php echo esc_attr( $product['id'] ); ?>" data-name="<?php echo esc_attr( strtolower( $product['name'] ) ); ?>" data-pid="<?php echo esc_attr( $product['id'] ); ?>">
					<div style="display:flex;align-items:stretch;background:var(--wpsubs-surface-muted,#f9fafb);">
						<span style="display:flex;align-items:center;padding-left:10px;">
							<button type="button" class="wpsubs-sort-handle" data-subscrpt-sort-handle title="<?php esc_attr_e( 'Drag to reorder', 'subscription' ); ?>" aria-label="<?php esc_attr_e( 'Drag to reorder', 'subscription' ); ?>">
								<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" width="16" height="16" fill="currentColor" aria-hidden="true"><circle cx="7" cy="5" r="1.5"/><circle cx="13" cy="5" r="1.5"/><circle cx="7" cy="10" r="1.5"/><circle cx="13" cy="10" r="1.5"/><circle cx="7" cy="15" r="1.5"/><circle cx="13" cy="15" r="1.5"/></svg>
							</button>
						</span>
						<button type="button" class="wpsubs-accordion__header wpsubs-accordion__header--chevron-start" style="flex:1 1 auto;min-width:0;background:transparent;" aria-controls="<?php echo esc_attr( $subscrpt_panel_id ); ?>" aria-expanded="<?php echo $subscrpt_is_first ? 'true' : 'false'; ?>">
							<span style="display:flex;align-items:center;gap:10px;min-width:0;">
								<span style="flex:0 0 auto;width:44px;height:44px;border-radius:6px;background:var(--wpsubs-surface,#fff);border:1px solid var(--wpsubs-border,#e5e7eb);overflow:hidden;display:flex;align-items:center;justify-content:center;">
									<?php if ( ! empty( $product['image'] ) ) : ?>
										<img src="<?php echo esc_url( $product['image'] ); ?>" alt="" style="width:100%;height:100%;object-fit:cover;display:block;" />
									<?php else : ?>
										<span class="dashicons dashicons-format-image" style="font-size:22px;width:22px;height:22px;color:var(--wpsubs-text-subtle);"></span>
									<?php endif; ?>
								</span>
								<span style="display:flex;flex-direction:column;min-width:0;line-height:1.35;">
								<span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?php echo esc_html( $product['name'] ); ?></span>
								<span style="font-size:12px;font-weight:400;color:var(--wpsubs-text-muted);white-space:nowrap;">
									<?php
									/* translators: %d: product ID. */
									$subscrpt_desc = sprintf( __( 'ID: %d', 'subscription' ), (int) $product['id'] );
									if ( ! empty( $product['is_variable'] ) ) {
										$subscrpt_var_count = count( $product['variations'] );
										/* translators: %d: number of variations. */
										$subscrpt_desc .= ' &middot; ' . sprintf( _n( '%d variation', '%d variations', $subscrpt_var_count, 'subscription' ), $subscrpt_var_count );
									}
									echo wp_kses_post( $subscrpt_desc );
									?>
								</span>
								</span>
							</span>
						</button>
						<div style="display:flex;align-items:center;gap:8px;padding:0 12px 0 4px;">
							<?php if ( ! empty( $product['edit_url'] ) ) : ?>
								<a href="<?php echo esc_url( $product['edit_url'] ); ?>" class="wpsubs-btn wpsubs-btn--muted wpsubs-btn--sm" target="_blank" rel="noopener">
									<span class="dashicons dashicons-external" aria-hidden="true"></span>
									<?php esc_html_e( 'Edit on WooCommerce', 'subscription' ); ?>
								</a>
							<?php endif; ?>
							<?php if ( ! empty( $product['view_url'] ) ) : ?>
								<a href="<?php echo esc_url( $product['view_url'] ); ?>" class="wpsubs-btn wpsubs-btn--muted wpsubs-btn--sm" target="_blank" rel="noopener">
									<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
									<?php esc_html_e( 'Preview product', 'subscription' ); ?>
								</a>
							<?php endif; ?>
							<?php if ( $pro_active ) : ?>
								<button type="button" class="wpsubs-btn wpsubs-btn--outline wpsubs-btn--sm wpsubs-btn--danger" data-subscrpt-remove-product="<?php echo esc_attr( $product['id'] ); ?>">
									<?php esc_html_e( 'Remove', 'subscription' ); ?>
								</button>
							<?php endif; ?>
						</div>
					</div>

					<div class="wpsubs-accordion__panel" id="<?php echo esc_attr( $subscrpt_panel_id ); ?>" style="padding:14px 16px;background:var(--wpsubs-surface-muted,#f9fafb);" <?php echo $subscrpt_is_first ? '' : 'hidden'; ?>>
						<?php if ( ! empty( $product['is_variable'] ) ) : ?>
							<div style="display:flex;flex-direction:column;gap:14px;">
								<?php foreach ( $product['variations'] as $variation ) : ?>
									<div data-subscrpt-price-card data-product-id="<?php echo esc_attr( $product['id'] ); ?>" data-variation-id="<?php echo esc_attr( $variation['vid'] ); ?>" style="border:1px solid var(--wpsubs-border,#e5e7eb);border-radius:8px;background:var(--wpsubs-surface,#fff);">
										<div style="display:flex;align-items:center;gap:10px;padding:11px 14px;border-bottom:1px solid var(--wpsubs-border,#e5e7eb);">
											<span class="dashicons dashicons-image-filter" style="flex:0 0 auto;font-size:16px;width:16px;height:16px;color:var(--wpsubs-text-subtle);"></span>
											<strong style="font-size:13px;color:var(--wpsubs-text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?php echo esc_html( $variation['name'] ); ?></strong>
											<span class="wpsubs-toolbar__spacer"></span>
											<?php $subscrpt_price_actions(); ?>
											<?php if ( $pro_active ) : ?>
												<button type="button" class="wpsubs-btn wpsubs-btn--outline wpsubs-btn--sm wpsubs-btn--danger" data-subscrpt-remove-variation data-oid="<?php echo esc_attr( $product['id'] ); ?>" data-vid="<?php echo esc_attr( $variation['vid'] ); ?>">
													<?php esc_html_e( 'Remove', 'subscription' ); ?>
												</button>
											<?php endif; ?>
										</div>
										<?php
										$subscrpt_render_rows(
											$variation['rows'],
											array(
												'enabled' => ! empty( $variation['one_time_on'] ),
												'regular' => $variation['ot_regular'],
												'offer'   => $variation['ot_offer'],
											)
										);
										?>
									</div>
								<?php endforeach; ?>
							</div>
						<?php else : ?>
							<div data-subscrpt-price-card data-product-id="<?php echo esc_attr( $product['id'] ); ?>" style="border:1px solid var(--wpsubs-border,#e5e7eb);border-radius:8px;background:var(--wpsubs-surface,#fff);">
								<div style="display:flex;align-items:center;gap:8px;padding:11px 14px;border-bottom:1px solid var(--wpsubs-border,#e5e7eb);">
									<strong style="font-size:13px;color:var(--wpsubs-text);"><?php esc_html_e( 'Pricing', 'subscription' ); ?></strong>
									<span class="wpsubs-toolbar__spacer"></span>
									<?php $subscrpt_price_actions(); ?>
								</div>
								<?php $subscrpt_render_rows( $product['rows'] ); ?>
							</div>
							<?php $subscrpt_render_onetime( $product ); ?>
							<?php $subscrpt_render_user_cancel( $product ); ?>
						<?php endif; ?>
					</div>
				</div>
				<?php $subscrpt_is_first = false; ?>
			<?php endforeach; ?>
			</div>

			<p data-subscrpt-browse-empty style="display:none;padding:20px 4px;color:var(--wpsubs-text-subtle);font-size:13px;text-align:center;">
				<?php esc_html_e( 'No products match your search.', 'subscription' ); ?>
			</p>

			<div data-subscrpt-browse-pager style="margin-top:14px;"></div>
		</div>

	<?php endif; ?>

</div>

<?php
require __DIR__ . '/modal-add-product.php';
require __DIR__ . '/modal-bulk-price.php';
