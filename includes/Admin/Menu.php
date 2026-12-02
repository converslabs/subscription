<?php
/**
 * Admin menu + shared admin header/breadcrumb renderer.
 *
 * @package SpringDevs\Subscription\Admin
 */

namespace SpringDevs\Subscription\Admin;

use SpringDevs\Subscription\Illuminate\Helper;
use SpringDevs\Subscription\Illuminate\Stats;

/**
 * Menu class
 *
 * @package SpringDevs\Subscription\Admin
 */
class Menu {

	/**
	 * Initialize the class
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'create_admin_menu' ) );
		add_action( 'admin_menu', array( $this, 'reorder_submenu' ), 999 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_ajax_subscrpt_bulk_action', array( $this, 'handle_bulk_action_ajax' ) );
		add_action( 'admin_init', array( $this, 'maybe_onboarding_redirect' ) );
	}

	/**
	 * Send a first-time user to the onboarding wizard when they open the
	 * WPSubscription dashboard with no plan created yet.
	 *
	 * This runs on the dashboard visit rather than on activation, so it works
	 * regardless of when WooCommerce gets installed (the plugin only loads its
	 * admin once WooCommerce is active). A persistent "seen" flag makes it fire
	 * at most once, so the user is never trapped away from the dashboard.
	 *
	 * @return void
	 */
	public function maybe_onboarding_redirect() {
		// Only on the WPSubscription dashboard page.
		if ( ! isset( $_GET['page'] ) || 'wp-subscription' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- menu navigation, no state change.
			return;
		}

		if ( wp_doing_ajax() || is_network_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Fire at most once, ever.
		if ( get_option( 'subscrpt_onboarding_seen' ) ) {
			return;
		}
		update_option( 'subscrpt_onboarding_seen', 1, false );

		// Only first-time users with no plan yet.
		if ( ! empty( \SpringDevs\Subscription\Illuminate\Plans\PlanRepository::get_groups() ) ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=wp-subscription-onboarding' ) );
		exit;
	}

	/**
	 * Enqueue admin assets
	 */
	public function enqueue_admin_assets() {
		wp_enqueue_style(
			'wp-subscription-admin',
			SUBSCRPT_ASSETS . '/css/admin.css',
			array(),
			SUBSCRPT_VERSION
		);

		// Enqueue admin JavaScript for subscription list functionality
		wp_enqueue_script(
			'sdevs_subscription_admin',
			SUBSCRPT_ASSETS . '/js/admin.js',
			array( 'jquery', 'wp-i18n' ),
			SUBSCRPT_VERSION,
			true
		);

		// Enqueue onboarding wizard styles.
		wp_enqueue_style(
			'subscrpt-onboarding-wizard',
			SUBSCRPT_ASSETS . '/css/admin/onboarding-wizard.css',
			array(),
			SUBSCRPT_VERSION
		);

		// Enqueue onboarding wizard JS (loaded on wizard page). Depends on the
		// admin components so the cadence picker (adv-select) is ready.
		wp_enqueue_script(
			'subscrpt-onboarding-wizard',
			SUBSCRPT_ASSETS . '/js/admin/onboarding-wizard.js',
			array( 'jquery', 'subscrpt_admin_components', 'wp-i18n' ),
			SUBSCRPT_VERSION,
			true
		);
		wp_set_script_translations( 'subscrpt-onboarding-wizard', 'subscription', SUBSCRPT_PATH . '/languages' );
		$subscrpt_wizard_has_products = (bool) wc_get_products(
			array(
				'status' => array( 'publish', 'draft', 'pending', 'private' ),
				'limit'  => 1,
				'return' => 'ids',
			)
		);

		wp_localize_script(
			'subscrpt-onboarding-wizard',
			'subscrpt_wizard',
			array(
				'ajax_url'          => admin_url( 'admin-ajax.php' ),
				'subscriptions_url' => admin_url( 'admin.php?page=wp-subscription' ),
				'dashboard_url'     => admin_url( 'admin.php?page=wp-subscription' ),
				'products_url'      => admin_url( 'edit.php?post_type=product' ),
				'plans_url'         => admin_url( 'admin.php?page=wp-subscription-plans' ),
				'rest_url'          => rest_url( 'wpsubscription/v1/plans' ),
				'rest_nonce'        => wp_create_nonce( 'wp_rest' ),
				'currency_symbol'   => get_woocommerce_currency_symbol(),
				'is_pro'            => subscrpt_pro_activated(),
				'has_products'      => $subscrpt_wizard_has_products,
			)
		);

		// Localize script for AJAX
		wp_localize_script(
			'sdevs_subscription_admin',
			'wp_subscription_ajax',
			array(
				'nonce'   => wp_create_nonce( 'subscrpt_bulk_action_nonce' ),
				'ajaxurl' => admin_url( 'admin-ajax.php' ),
			)
		);
	}

	/**
	 * Create Subscriptions Menu.
	 */
	public function create_admin_menu() {
		$parent_slug = 'wp-subscription';
		// Determine if the menu is active
		$is_active = isset( $_GET['page'] ) && strpos( sanitize_text_field( wp_unslash( $_GET['page'] ) ), 'wp-subscription' ) === 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only menu highlighting, no state change.
		$icon_url  = $is_active
			? SUBSCRPT_ASSETS . '/images/icons/subscription-20.png'
			: SUBSCRPT_ASSETS . '/images/icons/subscription-20-gray.png';

		$pro_text  = __( 'WPSubscription Pro required', 'subscription' );
		$pro_badge = subscrpt_pro_activated() ? '' : ' <span title="' . $pro_text . '"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" style="fill:var(--wpsubs-brand);vertical-align:middle;margin-bottom:2.2px;flex-shrink:0;" aria-hidden="true"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M19 19h-14c-.5 0 -.9 -.3 -1 -.8l-2 -10c0 -.4 .1 -.8 .5 -1.1c.4 -.2 .8 -.2 1.1 0l4.1 3.3l3.4 -5.1c.4 -.6 1.3 -.6 1.7 0l3.4 5.1l4.1 -3.3c.3 -.3 .8 -.3 1.1 0c.4 .2 .5 .6 .5 1.1l-2 10c0 .5 -.5 .8 -1 .8z"/></svg></span>';

		// Main menu
		add_menu_page(
			__( 'WPSubscription', 'subscription' ),
			__( 'WPSubscription', 'subscription' ),
			'manage_options',
			$parent_slug,
			array( $this, 'render_dashboard_page' ),
			$icon_url,
			40
		);

		// Onboarding Wizard (hidden from menu with CSS. can be accessed via direct URL: admin.php?page=wp-subscription-onboarding)
		// CSS Record: admin.css -> `.wp-submenu a[href*="page=wp-subscription-onboarding"]`
		add_submenu_page(
			$parent_slug,
			__( 'Setup Wizard', 'subscription' ),
			__( 'Setup Wizard', 'subscription' ),
			'manage_options',
			'wp-subscription-onboarding',
			array( $this, 'render_onboarding_wizard' )
		);

		// Overview. WordPress makes the first submenu entry share the parent
		// slug, so this is the page the top-level item opens.
		add_submenu_page(
			$parent_slug,
			__( 'Overview', 'subscription' ),
			__( 'Overview', 'subscription' ),
			'manage_options',
			$parent_slug,
			array( $this, 'render_dashboard_page' )
		);

		// Subscriptions List. Moved off the parent slug when the dashboard took
		// it; render_dashboard_page() redirects here when the request carries
		// list-only query arguments, so old bookmarks still work.
		add_submenu_page(
			$parent_slug,
			__( 'Subscriptions', 'subscription' ),
			__( 'Subscriptions', 'subscription' ),
			'manage_options',
			'wp-subscription-list',
			array( $this, 'render_subscriptions_page' )
		);

		// Subscription Details (hidden from menu with CSS — accessed via admin.php?page=wp-subscription-details&id=ID).
		// CSS Record: admin.css -> `.wp-submenu a[href*="page=wp-subscription-details"]`
		add_submenu_page(
			$parent_slug,
			__( 'Subscription Details', 'subscription' ),
			__( 'Subscription Details', 'subscription' ),
			'manage_options',
			'wp-subscription-details',
			array( $this, 'render_subscription_details_page' )
		);

		// Stats Overview
		add_submenu_page(
			$parent_slug,
			__( 'Reports', 'subscription' ),
			__( 'Reports', 'subscription' ) . $pro_badge,
			'manage_options',
			'wp-subscription-stats',
			array( $this, 'render_stats_page' )
		);

		// Subscription Health
		add_submenu_page(
			$parent_slug,
			__( 'Health', 'subscription' ),
			__( 'Health', 'subscription' ) . $pro_badge,
			'manage_options',
			'wp-subscription-health',
			array( $this, 'render_health_page' )
		);

		// Delivery Schedules
		add_submenu_page(
			$parent_slug,
			__( 'Delivery', 'subscription' ),
			__( 'Delivery', 'subscription' ) . $pro_badge,
			'manage_options',
			'wp-subscription-delivery',
			array( $this, 'render_delivery_page' )
		);

		// Subscription Boxes
		add_submenu_page(
			$parent_slug,
			__( 'Boxes', 'subscription' ),
			__( 'Boxes', 'subscription' ) . $pro_badge,
			'manage_options',
			'wp-subscription-boxes',
			array( $this, 'render_boxes_page' )
		);

		// Help & Resources
		add_submenu_page(
			$parent_slug,
			__( 'Help', 'subscription' ),
			__( 'Help', 'subscription' ),
			'manage_options',
			'wp-subscription-support',
			array( $this, 'render_support_page' )
		);

		/*
		 * Subscriptions link under the WooCommerce menu, opening the list.
		 *
		 * A link, not a page: the slug is the list's URL and there is no
		 * callback, so WordPress registers no page and no hook for it.
		 * Registering `wp-subscription-list` under `woocommerce` as well would
		 * give the list a second hookname (`woocommerce_page_…` beside
		 * `wpsubscription_page_…`), and whichever parent WordPress found first
		 * would set the page's $hook_suffix, which its asset loading keys on.
		 */
		add_submenu_page(
			'woocommerce',
			__( 'Subscriptions', 'subscription' ),
			__( 'Subscriptions', 'subscription' ),
			'manage_options',
			'admin.php?page=wp-subscription-list'
		);
	}

	/**
	 * Reorder the WPSubscription submenu after all items are registered.
	 *
	 * Runs at admin_menu priority 999 so every plugin has already inserted
	 * its items. A filter lets the Pro plugin (or any extension) adjust the
	 * slug order before sorting is applied.
	 *
	 * @do_action subscrpt_submenu_order {string[]} $order Ordered list of submenu page slugs.
	 */
	public function reorder_submenu() {
		$parent = 'wp-subscription';

		global $submenu;

		if ( empty( $submenu[ $parent ] ) ) {
			return;
		}

		// slug => position. Use gaps of 10 so extensions can insert between items.
		//
		// The order is the same whether or not pro is active: a locked page
		// carries a pro badge but keeps its place, so the menu does not
		// rearrange itself the moment a licence is activated. Plans and
		// Cancellation Flow position themselves through the filter below.
		$default_order = [
			'wp-subscription'              => 5,   // Overview
			'wp-subscription-delivery'     => 20,  // Delivery (pro)
			'wp-subscription-boxes'        => 25,  // Boxes (preview)
			'wp-subscription-list'         => 30,  // Subscriptions
			'wp-subscription-stats'        => 40,  // Reports
			'wp-subscription-health'       => 50,  // Health
			'wp-subscription-integrations' => 60,  // Integrations
			'wp-subscription-settings'     => 998, // Settings
			'wp-subscription-license'      => 999, // License (pro)
			'wp-subscription-support'      => 1000, // Help & Resources
		];

		/**
		 * Filter the WPSubscription submenu slug order.
		 *
		 * Each entry is a slug => integer position pair. Lower positions appear
		 * first. Use gaps of 10 between built-in positions so extensions can
		 * insert their own slugs between existing items without renumbering.
		 *
		 * Example (an add-on placing its page between Reports and Health):
		 *   add_filter( 'subscrpt_submenu_order', function( $order ) {
		 *       $order['wp-subscription-my-addon'] = 45;
		 *       return $order;
		 *   } );
		 *
		 * @param array<string,int> $order Map of slug => position.
		 */
		$order = apply_filters( 'subscrpt_submenu_order', $default_order );

		// Sort by position value, preserving slug keys.
		asort( $order );

		// Index current items by slug for fast lookup.
		$indexed = [];
		foreach ( $submenu[ $parent ] as $item ) {
			$indexed[ $item[2] ] = $item;
		}

		// Build sorted list from the ordered slugs.
		$sorted = [];
		foreach ( $order as $slug => $position ) {
			if ( isset( $indexed[ $slug ] ) ) {
				$sorted[] = $indexed[ $slug ];
				unset( $indexed[ $slug ] );
			}
		}

		// Append any remaining items not covered by the order list.
		foreach ( $indexed as $item ) {
			$sorted[] = $item;
		}

		$submenu[ $parent ] = $sorted; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional reorder of submenu items.
	}

	/**
	 * Render the admin header
	 */
	public function render_admin_footer() {
		?>
		<div style="text-align:center;margin:38px 0 0 0;font-size:14px;color:#888;">
			<?php
			/* translators: %s: a heart symbol. */
			printf( esc_html__( 'Made with %s by the WPSubscription Team', 'subscription' ), '<span style="color:#e25555;font-size:1.1em;">♥</span>' );
			?>
			<div style="margin-top:6px;">
				<a href="https://wpsubscription.co/contact?utm_source=plugin&utm_medium=admin&utm_campaign=support" target="_blank" style="color:#2563eb;text-decoration:none;"><?php esc_html_e( 'Support', 'subscription' ); ?></a>
				&nbsp;/&nbsp;
				<a href="https://docs.wpsubscription.co/en?utm_source=plugin&utm_medium=admin&utm_campaign=docs" target="_blank" style="color:#2563eb;text-decoration:none;"><?php esc_html_e( 'Docs', 'subscription' ); ?></a>
			</div>
		</div>
		<?php
	}
	/**
	 * Render the admin header.
	 *
	 * The breadcrumb after the home icon is built from $breadcrumbs when given —
	 * an ordered trail supporting any number of levels — otherwise it falls back
	 * to the single $title segment (backward compatible with existing callers).
	 *
	 * Each breadcrumb item is an array: `[ 'label' => string, 'url' => string ]`.
	 * Items with a non-empty `url` render as links, except the last item, which is
	 * always the current (non-linked) page.
	 *
	 * @param string $title       Page title shown as the current segment when no
	 *                            $breadcrumbs trail is supplied.
	 * @param string $subtitle    Optional subtitle (reserved; not rendered).
	 * @param array  $breadcrumbs Ordered trail of `[ 'label', 'url' ]` items.
	 */
	public function render_admin_header( string $title = '', string $subtitle = '', array $breadcrumbs = [] ) {
		$current = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : 'wp-subscription'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page routing, no state change.

		// Kept for backward compatibility — extensions may hook here for side-effects.
		$menu_items = apply_filters( 'subscrpt_admin_header_menu_items', [], $current );
		unset( $menu_items ); // Nav no longer rendered in header; navigation is in WP sidebar.

		// Normalize to a single trail. Explicit breadcrumbs win; otherwise the
		// legacy single $title segment is used.
		// A long breadcrumb label is truncated for display; the full text is kept
		// so the renderer can add it as a title attribute.
		$make_crumb = static function ( $label, $url ) {
			$label = (string) $label;
			return [
				'label' => subscrpt_truncate_text( $label ),
				'full'  => $label,
				'url'   => (string) $url,
			];
		};

		$trail = [];
		if ( ! empty( $breadcrumbs ) ) {
			foreach ( $breadcrumbs as $crumb ) {
				if ( is_array( $crumb ) && '' !== ( $crumb['label'] ?? '' ) ) {
					$trail[] = $make_crumb( $crumb['label'], $crumb['url'] ?? '' );
				}
			}
		} elseif ( '' !== $title ) {
			$trail[] = $make_crumb( $title, '' );
		}

		$last_index = count( $trail ) - 1;
		?>
		<div class="wp-subscription-admin-header">
			<div class="wp-subscription-admin-header-inner">
			<div class="wp-subscription-admin-header-left">
				<nav class="wp-subscription-breadcrumb" aria-label="<?php esc_attr_e( 'Breadcrumb', 'subscription' ); ?>">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=wp-subscription' ) ); ?>" class="wp-subscription-breadcrumb-home" aria-label="<?php esc_attr_e( 'WPSubscription Home', 'subscription' ); ?>">
						<span class="dashicons dashicons-admin-home"></span>
					</a>
					<?php foreach ( $trail as $index => $crumb ) : ?>
						<span class="wp-subscription-breadcrumb-sep" aria-hidden="true">/</span>
						<?php $crumb_title = $crumb['full'] !== $crumb['label'] ? ' title="' . esc_attr( $crumb['full'] ) . '"' : ''; ?>
						<?php if ( '' !== $crumb['url'] && $index < $last_index ) : ?>
							<a href="<?php echo esc_url( $crumb['url'] ); ?>" class="wp-subscription-breadcrumb-link"<?php echo $crumb_title; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attribute pre-escaped. ?>><?php echo esc_html( $crumb['label'] ); ?></a>
						<?php else : ?>
							<span class="wp-subscription-breadcrumb-current"<?php echo $crumb_title; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attribute pre-escaped. ?>><?php echo esc_html( $crumb['label'] ); ?></span>
						<?php endif; ?>
					<?php endforeach; ?>
				</nav>
			</div>
			<div class="wp-subscription-admin-header-right">
				<?php
				/**
				 * Filters the pro licence state shown in the admin header.
				 *
				 * This plugin cannot ask the pro plugin directly — it runs alone
				 * on nearly every install, so naming a symbol pro declares would
				 * fatal there. Pro answers this filter when it is present; when
				 * it is not, the value stays null and no badge is rendered.
				 *
				 * @since 1.11.3
				 *
				 * @param array|null $license {
				 *     Licence state, or null when pro is not installed.
				 *
				 *     @type bool   $active Whether the licence is valid.
				 *     @type string $url    Admin URL of the licence page.
				 * }
				 */
				$license = apply_filters( 'subscrpt_admin_header_license', null );

				// Only the "Activate license" badge is shown; the "License active"
				// badge is intentionally hidden from the header.
				if ( is_array( $license ) && isset( $license['active'] ) && ! $license['active'] ) :
					$license_url = isset( $license['url'] ) ? (string) $license['url'] : '';
					?>
					<a href="<?php echo esc_url( $license_url ); ?>" class="wpsubs-badge wpsubs-badge--warning wp-subscription-license-badge">
						<span class="wpsubs-badge__dot"></span>
						<?php esc_html_e( 'Activate license', 'subscription' ); ?>
					</a>
					<?php
				endif;
				?>

				<?php if ( ! class_exists( 'Sdevs_Wc_Subscription_Pro' ) ) : ?>
					<a target="_blank" href="https://wpsubscription.co/?utm_source=plugin&utm_medium=admin&utm_campaign=upgrade_pro" class="wpsubs-btn wpsubs-btn--primary wpsubs-btn--sm" rel="noreferrer noopener">
						<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" style="flex-shrink:0;"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M19 19h-14c-.5 0 -.9 -.3 -1 -.8l-2 -10c0 -.4 .1 -.8 .5 -1.1c.4 -.2 .8 -.2 1.1 0l4.1 3.3l3.4 -5.1c.4 -.6 1.3 -.6 1.7 0l3.4 5.1l4.1 -3.3c.3 -.3 .8 -.3 1.1 0c.4 .2 .5 .6 .5 1.1l-2 10c0 .5 -.5 .8 -1 .8z"/></svg>
						<?php esc_html_e( 'Upgrade to Pro', 'subscription' ); ?>
					</a>
				<?php endif; ?>
<img src="<?php echo esc_url( SUBSCRPT_ASSETS . '/images/logo-title.svg' ); ?>" alt="WPSubscription" class="wp-subscription-logo">
			</div>
			</div>
		</div>
		<?php
		Notices::render();
	}

	/**
	 * Render the dashboard, or hand off to the list.
	 *
	 * The subscriptions list used to live on this slug. Anything still linking
	 * here with a list-only argument — a saved filter, a bookmarked search, a
	 * pagination link — means the list, so it is sent there with its arguments
	 * intact rather than landing on a dashboard that ignores them. The one
	 * exception is `post_status`, renamed to the `subscrpt_status` the list reads.
	 *
	 * @return void
	 */
	public function render_dashboard_page() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$list_args = array( 'post_status', 's', 'paged', 'filter_action', 'orderby', 'order', 'subscrpt_status', 'date_filter', 'per_page', 'renewal_due' );

		foreach ( $list_args as $arg ) {
			if ( isset( $_GET[ $arg ] ) && '' !== $_GET[ $arg ] ) {
				$query         = wp_unslash( $_GET );
				$query['page'] = 'wp-subscription-list';

				// The list filters on `subscrpt_status` and ignores `post_status`,
				// so forwarding the old name as-is lands on an unfiltered list.
				if ( isset( $query['post_status'] ) ) {
					if ( empty( $query['subscrpt_status'] ) ) {
						$query['subscrpt_status'] = $query['post_status'];
					}
					unset( $query['post_status'] );
				}

				wp_safe_redirect( add_query_arg( array_map( 'sanitize_text_field', $query ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		( new Dashboard() )->render();
	}

	/**
	 * Render Subscriptions page
	 */
	public function render_subscriptions_page() {
		$this->render_admin_header( __( 'Subscriptions', 'subscription' ), __( 'Manage your subscriptions', 'subscription' ) );

		// Handle filters
		$status      = isset( $_GET['subscrpt_status'] ) ? sanitize_text_field( wp_unslash( $_GET['subscrpt_status'] ) ) : '';
		$search      = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$date_filter = isset( $_GET['date_filter'] ) ? sanitize_text_field( wp_unslash( $_GET['date_filter'] ) ) : '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters, no state change.
		$per_page    = isset( $_GET['per_page'] ) ? max( 1, intval( $_GET['per_page'] ) ) : 20;
		$paged       = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
		$renewal_due = isset( $_GET['renewal_due'] ) ? min( 366, absint( $_GET['renewal_due'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Handle form submissions (both filters and bulk actions)
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' === $request_method ) {
			// Verify nonce before processing any POST data.
			$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'subscrpt_list_action' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'subscription' ) );
			}
			// Handle bulk actions
			if ( isset( $_POST['bulk_action'] ) || isset( $_POST['bulk_action2'] ) ) {
				$bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_text_field( wp_unslash( $_POST['bulk_action'] ) ) : sanitize_text_field( wp_unslash( $_POST['bulk_action2'] ?? '' ) );
				$action      = isset( $_POST['action'] ) ? sanitize_text_field( wp_unslash( $_POST['action'] ) ) : sanitize_text_field( wp_unslash( $_POST['action2'] ?? '' ) );

				if ( $bulk_action && $action && $action !== '-1' && isset( $_POST['subscription_ids'] ) && is_array( $_POST['subscription_ids'] ) ) {
					$subscription_ids = array_map( 'intval', $_POST['subscription_ids'] );

					// Only subscriptions; any other id in the request is skipped.
					$subscription_ids = array_filter(
						$subscription_ids,
						static function ( $sub_id ) {
							return 'subscrpt_order' === get_post_type( $sub_id );
						}
					);

					if ( $action === 'trash' ) {
						foreach ( $subscription_ids as $sub_id ) {
							wp_trash_post( $sub_id );
						}
					} elseif ( $action === 'restore' ) {
						foreach ( $subscription_ids as $sub_id ) {
							wp_untrash_post( $sub_id );
						}
					} elseif ( $action === 'delete' ) {
						foreach ( $subscription_ids as $sub_id ) {
							wp_delete_post( $sub_id, true );
						}
					}

					wp_safe_redirect( admin_url( 'admin.php?page=wp-subscription-list' ) );
					exit;
				}
			}

			// Handle filter form submission
			if ( isset( $_POST['filter_action'] ) ) {
				$filter_params = array();

				if ( ! empty( $_POST['subscrpt_status'] ) ) {
					$filter_params['subscrpt_status'] = sanitize_text_field( wp_unslash( $_POST['subscrpt_status'] ) );
				}
				if ( ! empty( $_POST['date_filter'] ) ) {
					$filter_params['date_filter'] = sanitize_text_field( wp_unslash( $_POST['date_filter'] ) );
				}
				if ( ! empty( $_POST['renewal_due'] ) ) {
					$filter_params['renewal_due'] = absint( $_POST['renewal_due'] );
				}
				if ( ! empty( $_POST['s'] ) ) {
					$filter_params['s'] = sanitize_text_field( wp_unslash( $_POST['s'] ) );
				}
				if ( ! empty( $_POST['per_page'] ) ) {
					$filter_params['per_page'] = intval( $_POST['per_page'] );
				}

				$redirect_url = add_query_arg( $filter_params, admin_url( 'admin.php?page=wp-subscription-list' ) );
				wp_safe_redirect( $redirect_url );
				exit;
			}
		}

		// Handle individual actions
		if ( isset( $_GET['action'] ) && ! empty( $_GET['sub_id'] ) ) {
			$sub_id = intval( $_GET['sub_id'] );
			$action = sanitize_text_field( wp_unslash( $_GET['action'] ) );
			$nonce  = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

			// Clean trash action.
			if ( $action === 'clean_trash' ) {
				// Verify nonce for security.
				$nonce_action = 'wpsubs_action_clean_trash';
				if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Security check failed. Please try again.', 'subscription' ) . '</p></div>';
					wp_die();
				}

				// Clean all trash items.
				$trash_posts = get_posts(
					[
						'post_type'   => 'subscrpt_order',
						'post_status' => 'trash',
						'numberposts' => -1,
						'fields'      => 'ids',
					]
				);

				foreach ( $trash_posts as $trash_id ) {
					wp_delete_post( $trash_id, true );
				}

				wp_safe_redirect( admin_url( 'admin.php?page=wp-subscription-list&subscrpt_status=trash' ) );
				exit;
			} else {
				// For other actions, verify nonce with subscription ID.
				$nonce_action = 'wpsubs_action_' . $sub_id;
				if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Security check failed. Please try again.', 'subscription' ) . '</p></div>';
					wp_die();
				}

				$redirect_url = admin_url( 'admin.php?page=wp-subscription-list' );

				switch ( $action ) {
					case 'duplicate':
						$post = get_post( $sub_id );
						if ( $post && $post->post_type === 'subscrpt_order' ) {
							$new_post = [
								'post_title'   => $post->post_title . ' (Copy)',
								'post_content' => $post->post_content,
								'post_status'  => 'draft',
								'post_type'    => 'subscrpt_order',
							];
							$new_id   = wp_insert_post( $new_post );
							if ( $new_id ) {
								$meta = get_post_meta( $sub_id );
								foreach ( $meta as $key => $values ) {
									foreach ( $values as $value ) {
										add_post_meta( $new_id, $key, maybe_unserialize( $value ) );
									}
								}
							}
						}
						break;
					case 'trash':
						if ( 'subscrpt_order' === get_post_type( $sub_id ) ) {
							wp_trash_post( $sub_id );
						}
						break;
					case 'restore':
						if ( 'subscrpt_order' === get_post_type( $sub_id ) ) {
							wp_untrash_post( $sub_id );
						}
						break;
					case 'delete':
						if ( 'subscrpt_order' === get_post_type( $sub_id ) ) {
							wp_delete_post( $sub_id, true );
						}
						$redirect_url = admin_url( 'admin.php?page=wp-subscription-list&subscrpt_status=trash' );
						break;
				}

				wp_safe_redirect( $redirect_url );
				exit;
			}
		}

		$args = [
			'post_type'      => 'subscrpt_order',
			'post_status'    => 'any',
			'posts_per_page' => $per_page,
			'paged'          => $paged,
			'orderby'        => 'date',
			'order'          => 'DESC',
		];

		if ( $status ) {
			$args['post_status'] = $status;
		}
		// Search only by subscription ID
		if ( $search !== '' ) {
			if ( is_numeric( $search ) ) {
				$args['p'] = intval( $search );
			} else {
				// If not numeric, return no results
				$args['post__in'] = array( 0 );
			}
		}
		// Dynamic date filter (YYYY-MM)
		if ( $date_filter && preg_match( '/^\d{4}-\d{2}$/', $date_filter ) ) {
			$year                 = substr( $date_filter, 0, 4 );
			$month                = substr( $date_filter, 5, 2 );
			$args['date_query'][] = [
				'year'  => intval( $year ),
				'month' => intval( $month ),
			];
		}
		// Next-renewal window, soonest first. The same arguments as the
		// Overview's "Renewals due" figure, so its 7-day rows equal its count.
		if ( $renewal_due ) {
			$due_args = Stats::renewals_due_args( $renewal_due );

			// Only an active subscription renews, so a renewal window combined
			// with any other status matches nothing — the filters AND together.
			if ( $status && $due_args['post_status'] !== $status ) {
				$args['post__in'] = array( 0 );
			}

			$args['post_status'] = $due_args['post_status'];
			$args['meta_query']  = $due_args['meta_query']; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$args['orderby']     = [ 'subscrpt_next_date' => 'ASC' ];

			// Subscriptions that expire on that date instead of renewing.
			if ( ! empty( $due_args['post__not_in'] ) ) {
				$args['post__not_in'] = $due_args['post__not_in'];
			}
		}

		$query         = new \WP_Query( $args );
		$subscriptions = $query->posts;
		$total         = $query->found_posts;
		$max_num_pages = $query->max_num_pages;

		// Get all possible statuses for filter dropdown
		$all_statuses = get_post_stati( [ 'show_in_admin_all_list' => true ], 'objects' );

		include __DIR__ . '/views/subscription-list.php';
		?>
		<div style="text-align:center;margin:38px 0 0 0;font-size:14px;color:#888;">
			<?php
			/* translators: %s: a heart symbol. */
			printf( esc_html__( 'Made with %s by the WPSubscription Team', 'subscription' ), '<span style="color:#e25555;font-size:1.1em;">♥</span>' );
			?>
			<div style="margin-top:6px;">
				<a href="https://wpsubscription.co/contact?utm_source=plugin&utm_medium=admin&utm_campaign=support" target="_blank" style="color:#2563eb;text-decoration:none;"><?php esc_html_e( 'Support', 'subscription' ); ?></a>
				&nbsp;/&nbsp;
				<a href="https://docs.wpsubscription.co/en?utm_source=plugin&utm_medium=admin&utm_campaign=docs" target="_blank" style="color:#2563eb;text-decoration:none;"><?php esc_html_e( 'Docs', 'subscription' ); ?></a>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the standalone Subscription Details page.
	 *
	 * Replaces the legacy metabox edit screen. Mirrors the list-page design
	 * shell (header + wpsubs components) and handles the status-change form.
	 *
	 * @return void
	 */
	public function render_subscription_details_page() {
		$subscription_id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;

		if ( ! $subscription_id || 'subscrpt_order' !== get_post_type( $subscription_id ) ) {
			wp_die( esc_html__( 'Invalid subscription.', 'subscription' ) );
		}

		if ( ! current_user_can( 'edit_post', $subscription_id ) ) {
			wp_die( esc_html__( 'You do not have permission to view this subscription.', 'subscription' ) );
		}

		$list_url    = admin_url( 'admin.php?page=wp-subscription-list' );
		$form_action = admin_url( 'admin.php?page=wp-subscription-details&id=' . $subscription_id );

		// Handle the status-change submission.
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' === $request_method && isset( $_POST['subscrpt_order_action'] ) ) {
			$nonce = isset( $_POST['subscrpt_order_action_nonce_field'] ) ? sanitize_text_field( wp_unslash( $_POST['subscrpt_order_action_nonce_field'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'subscrpt_order_action_nonce' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'subscription' ) );
			}

			$action = sanitize_text_field( wp_unslash( $_POST['subscrpt_order_action'] ) );
			if ( '' !== $action ) {
				Subscriptions::process_status_change( $subscription_id, $action );
			}

			wp_safe_redirect( $form_action );
			exit;
		}

		// Handle the next-payment-date submission.
		if ( 'POST' === $request_method && isset( $_POST['subscrpt_next_date'] ) ) {
			$nonce = isset( $_POST['subscrpt_next_date_nonce_field'] ) ? sanitize_text_field( wp_unslash( $_POST['subscrpt_next_date_nonce_field'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'subscrpt_next_date_nonce' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'subscription' ) );
			}

			$result = $this->change_next_payment_date( $subscription_id, sanitize_text_field( wp_unslash( $_POST['subscrpt_next_date'] ) ) );

			wp_safe_redirect( add_query_arg( 'subscrpt_next_date_result', $result, $form_action ) );
			exit;
		}

		$next_date_result = isset( $_GET['subscrpt_next_date_result'] ) ? sanitize_key( wp_unslash( $_GET['subscrpt_next_date_result'] ) ) : '';
		if ( '' !== $next_date_result ) {
			add_filter(
				'subscrpt_admin_notices',
				function ( $notices ) use ( $next_date_result, $subscription_id ) {
					// Once the billing length is paid, the date is when the subscription ends.
					$ends     = subscrpt_is_billing_length_reached( $subscription_id );
					$messages = array(
						'updated'     => array(
							'success',
							$ends
								? __( 'End date updated. The subscription expires on the new date and does not renew.', 'subscription' )
								: __( 'Next payment date updated. Later renewals follow from the new date.', 'subscription' ),
						),
						'invalid'     => array( 'error', __( 'Enter a valid date.', 'subscription' ) ),
						'past'        => array(
							'error',
							$ends
								? __( 'The end date must be in the future.', 'subscription' )
								: __( 'The next payment date must be in the future.', 'subscription' ),
						),
						'not_allowed' => array( 'error', __( 'The next payment date of this subscription cannot be changed.', 'subscription' ) ),
					);
					if ( isset( $messages[ $next_date_result ] ) ) {
						$notices[] = array(
							'id'      => 'subscrpt-next-date-' . $next_date_result,
							'type'    => $messages[ $next_date_result ][0],
							'message' => $messages[ $next_date_result ][1],
						);
					}
					return $notices;
				}
			);
		}

		// Allowed actions for the current status (mirrors Subscriptions::subscrpt_order_save_post()).
		$actions_data = array(
			'active'       => array(
				'label' => __( 'Activate Subscription', 'subscription' ),
				'value' => 'active',
			),
			'pending'      => array(
				'label' => __( 'Pending Subscription', 'subscription' ),
				'value' => 'pending',
			),
			'expire'       => array(
				'label' => __( 'Expire Subscription', 'subscription' ),
				'value' => 'expired',
			),
			'pe_cancelled' => array(
				'label' => __( 'Pending Cancel Subscription', 'subscription' ),
				'value' => 'pe_cancelled',
			),
			'cancelled'    => array(
				'label' => __( 'Cancel Subscription', 'subscription' ),
				'value' => 'cancelled',
			),
		);

		$map_actions = array(
			'pending'      => array( 'active', 'cancelled' ),
			'active'       => array( 'pe_cancelled', 'cancelled' ),
			'pe_cancelled' => array( 'active', 'cancelled' ),
			'cancelled'    => array( 'active' ),
			'expired'      => array( 'active', 'cancelled' ),
			'completed'    => array( 'cancelled' ),
		);

		$status  = get_post_status( $subscription_id );
		$actions = $map_actions[ $status ] ?? array();

		// Gather subscription data for the view.
		$subscription_data = Helper::get_subscription_data( $subscription_id );

		$order_id      = $subscription_data['order']['order_id'] ?? get_post_meta( $subscription_id, '_subscrpt_order_id', true );
		$order         = $order_id ? wc_get_order( $order_id ) : null;
		$order_item_id = $subscription_data['order']['order_item_id'] ?? get_post_meta( $subscription_id, '_subscrpt_order_item_id', true );
		$order_item    = ( $order && $order_item_id ) ? $order->get_item( $order_item_id ) : null;

		$rows = Subscriptions::get_info_rows( $subscription_id );

		// Next payment date editor.
		$next_date_lock  = $this->get_next_payment_date_lock( $subscription_id );
		$next_date_ts    = (int) get_post_meta( $subscription_id, '_subscrpt_next_date', true );
		$next_date_value = $next_date_ts > 0 ? wp_date( 'Y-m-d', $next_date_ts ) : '';
		$next_date_min   = wp_date( 'Y-m-d', time() + DAY_IN_SECONDS );

		// Related orders.
		$order_histories = Helper::get_related_orders( $subscription_id );

		$this->render_admin_header(
			'',
			'',
			array(
				array(
					'label' => __( 'Subscriptions', 'subscription' ),
					'url'   => $list_url,
				),
				array(
					'label' => '#' . $subscription_id,
					'url'   => '',
				),
			)
		);

		include __DIR__ . '/views/subscription-details.php';

		$this->render_admin_footer();
	}

	/**
	 * Why the next payment date of a subscription cannot be changed by hand.
	 *
	 * Only active subscriptions renew on the stored date. PayPal subscriptions
	 * are billed on PayPal's own schedule, so moving the date here would not
	 * move the charge.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return string Reason shown to the admin, or an empty string when the date can be changed.
	 */
	private function get_next_payment_date_lock( $subscription_id ) {
		if ( 'active' !== get_post_status( $subscription_id ) ) {
			return __( 'Only an active subscription\'s next payment date can be changed.', 'subscription' );
		}

		$order_id = get_post_meta( $subscription_id, '_subscrpt_order_id', true );
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( $order && 'wp_subscription_paypal' === $order->get_payment_method() ) {
			if ( subscrpt_is_billing_length_reached( $subscription_id ) ) {
				return __( 'PayPal has taken this subscription\'s last payment, so its end date cannot be changed here.', 'subscription' );
			}

			return __( 'PayPal bills this subscription on its own schedule, so its next payment date cannot be changed here.', 'subscription' );
		}

		return '';
	}

	/**
	 * Move a subscription's next payment date.
	 *
	 * Keeps the time of day of the current date. Renewals anchor to the stored
	 * date, so every later cycle follows from the new one.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $date            New date, Y-m-d in the site's timezone.
	 * @return string Result: updated, invalid, past or not_allowed.
	 */
	private function change_next_payment_date( $subscription_id, $date ) {
		if ( '' !== $this->get_next_payment_date_lock( $subscription_id ) ) {
			return 'not_allowed';
		}

		$timezone = wp_timezone();
		$new_date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $timezone );
		if ( ! $new_date || $new_date->format( 'Y-m-d' ) !== $date ) {
			return 'invalid';
		}

		$old_ts = (int) get_post_meta( $subscription_id, '_subscrpt_next_date', true );
		if ( $old_ts > 0 ) {
			$old_date = ( new \DateTimeImmutable( '@' . $old_ts ) )->setTimezone( $timezone );
			$new_date = $new_date->setTime( (int) $old_date->format( 'G' ), (int) $old_date->format( 'i' ), (int) $old_date->format( 's' ) );
		}

		if ( $new_date->getTimestamp() <= time() ) {
			return 'past';
		}

		if ( $new_date->getTimestamp() === $old_ts ) {
			return 'updated';
		}

		Helper::update_subscription_next_payment_date( $subscription_id, $new_date->format( DATE_ATOM ) );

		$date_format = get_option( 'date_format' );
		$user        = wp_get_current_user();
		$comment_id  = wp_insert_comment(
			array(
				'comment_author'  => 'Subscription for WooCommerce',
				'comment_content' => sprintf(
					subscrpt_is_billing_length_reached( $subscription_id )
						/* translators: 1: old end date, 2: new end date, 3: admin display name. */
						? __( 'End date changed from %1$s to %2$s by %3$s.', 'subscription' )
						/* translators: 1: old next payment date, 2: new next payment date, 3: admin display name. */
						: __( 'Next payment date changed from %1$s to %2$s by %3$s.', 'subscription' ),
					$old_ts > 0 ? wp_date( $date_format, $old_ts ) : '-',
					wp_date( $date_format, $new_date->getTimestamp() ),
					$user->display_name
				),
				'comment_post_ID' => $subscription_id,
				'comment_type'    => 'order_note',
			)
		);
		update_comment_meta( $comment_id, '_subscrpt_activity', subscrpt_get_next_date_change_activity( $subscription_id ) );
		update_comment_meta( $comment_id, '_subscrpt_activity_type', 'subs_next_date_changed' );

		return 'updated';
	}

	/**
	 * Render Stats page
	 */
	public function render_stats_page() {
		$this->render_admin_header( __( 'Reports', 'subscription' ), __( 'View your subscription analytics', 'subscription' ) );

		if ( ! subscrpt_pro_activated() ) {
			include 'views/reports-preview.php';
		} else {
			// Allow pro plugin to override the entire stats page content.
			do_action( 'subscrpt_render_stats_page' );
		}

		$this->render_admin_footer();
	}

	/**
	 * Render Health page
	 */
	public function render_health_page() {
		$this->render_admin_header( __( 'Health', 'subscription' ), __( 'Monitor your subscription health', 'subscription' ) );

		if ( ! subscrpt_pro_activated() ) {
			include 'views/health-preview.php';
		} else {
			// Allow pro plugin to render the full health page content.
			do_action( 'subscrpt_render_health_page' );
		}

		$this->render_admin_footer();
	}

	/**
	 * Render Delivery Schedules page.
	 * When pro is active, fires subscrpt_render_delivery_page for pro to handle.
	 */
	public function render_delivery_page() {
		$this->render_admin_header( __( 'Delivery Schedules', 'subscription' ), __( 'Track and manage subscription delivery schedules.', 'subscription' ) );

		if ( ! subscrpt_pro_activated() ) {
			include 'views/delivery-preview.php';
		} else {
			// Allow pro plugin to render the full delivery page content.
			do_action( 'subscrpt_render_delivery_page' );
		}

		$this->render_admin_footer();
	}

	/**
	 * Render the Subscription Boxes page.
	 *
	 * The preview is chosen with `has_action()` rather than the
	 * `subscrpt_pro_activated()` test the other locked pages use, and that
	 * difference is deliberate: only a Pro that renders the real Boxes screen
	 * (2.4.0 and later) listens for `subscrpt_render_boxes_page`, so a pro check
	 * would leave an older Pro install staring at an empty page. The preview
	 * therefore stays visible wherever nothing registers that listener.
	 *
	 * @do_action subscrpt_render_boxes_page Fires in place of the preview once an extension renders the real Boxes screen.
	 *
	 * @return void
	 */
	public function render_boxes_page() {
		$this->render_admin_header( __( 'Subscription Boxes', 'subscription' ), __( 'Plan box editions, lock contents before renewal, and pack what is due.', 'subscription' ) );

		if ( has_action( 'subscrpt_render_boxes_page' ) ) {
			do_action( 'subscrpt_render_boxes_page' );
		} else {
			include 'views/boxes-preview.php';
		}

		$this->render_admin_footer();
	}

	/**
	 * Render Support page
	 */
	public function render_support_page() {
		$this->render_admin_header( __( 'Help & Resources', 'subscription' ), __( 'Documentation, community links, and ways to get help with WPSubscription.', 'subscription' ) );
		include 'views/support.php';
		$this->render_admin_footer();
	}

	/**
	 * Render Onboarding Wizard page
	 * SPA-style: all sections rendered at once, JS controls visibility
	 * Initial load always shows page 1 (JS handles transitions from there)
	 */
	public function render_onboarding_wizard() {
		// Start session if not already started (used by the wizard reset handler).
		if ( ! session_id() && ! headers_sent() ) {
			session_start();
		}

		$this->render_admin_header( __( 'Setup Wizard', 'subscription' ), __( 'Create your first subscription plan', 'subscription' ) );
		include __DIR__ . '/views/onboarding-wizard.php';
		$this->render_admin_footer();
	}

	/**
	 * Render the legacy subscriptions list page (WP_List_Table based)
	 */
	public function render_legacy_subscriptions_page() {
		// No longer needed, as the menu now links directly to the post type list.
	}

	/**
	 * Handle bulk action AJAX
	 */
	public function handle_bulk_action_ajax() {
		// Verify nonce
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'subscrpt_bulk_action_nonce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'subscription' ) ) );
		}

		// Check permissions
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'subscription' ) ) );
		}

		// Get action and subscription IDs
		$bulk_action      = isset( $_POST['bulk_action'] ) ? sanitize_text_field( wp_unslash( $_POST['bulk_action'] ) ) : '';
		$subscription_ids = isset( $_POST['subscription_ids'] ) ? array_map( 'intval', $_POST['subscription_ids'] ) : array();

		if ( empty( $subscription_ids ) ) {
			wp_send_json_error( array( 'message' => __( 'No subscriptions selected.', 'subscription' ) ) );
		}

		$processed_count = 0;
		$errors          = array();

		foreach ( $subscription_ids as $subscription_id ) {
			$post = get_post( $subscription_id );

			if ( ! $post || $post->post_type !== 'subscrpt_order' ) {
				// translators: Subscription ID.
				$errors[] = sprintf( __( 'Subscription #%d not found.', 'subscription' ), $subscription_id );
				continue;
			}

			try {
				switch ( $bulk_action ) {
					case 'trash':
						if ( wp_trash_post( $subscription_id ) ) {
							++$processed_count;
						} else {
							$errors[] = sprintf(
								// translators: Subscription ID.
								__( 'Failed to move subscription #%d to trash.', 'subscription' ),
								$subscription_id
							);
						}
						break;

					case 'restore':
						if ( wp_untrash_post( $subscription_id ) ) {
							++$processed_count;
						} else {
							$errors[] = sprintf(
								// translators: Subscription ID.
								__( 'Failed to restore subscription #%d.', 'subscription' ),
								$subscription_id
							);
						}
						break;

					case 'delete':
						if ( wp_delete_post( $subscription_id, true ) ) {
							++$processed_count;
						} else {
							$errors[] = sprintf(
								// translators: Subscription ID.
								__( 'Failed to delete subscription #%d.', 'subscription' ),
								$subscription_id
							);
						}
						break;

					default:
						$errors[] = sprintf(
							// translators: Bulk action.
							__( 'Unknown action: %s', 'subscription' ),
							$bulk_action
						);
						break;
				}
			} catch ( Exception $e ) {
				$errors[] = sprintf(
					// translators: Subscription ID, Error message.
					__( 'Error processing subscription #%1$d: %2$s', 'subscription' ),
					$subscription_id,
					$e->getMessage()
				);
			}
		}

		// Prepare response message
		$message = '';
		if ( $processed_count > 0 ) {
			switch ( $bulk_action ) {
				case 'trash':
					$message = sprintf(
						// translators: Number of subscriptions.
						_n( '%d subscription moved to trash.', '%d subscriptions moved to trash.', $processed_count, 'subscription' ),
						$processed_count
					);
					break;
				case 'restore':
					$message = sprintf(
						// translators: Number of subscriptions.
						_n( '%d subscription restored.', '%d subscriptions restored.', $processed_count, 'subscription' ),
						$processed_count
					);
					break;
				case 'delete':
					$message = sprintf(
						// translators: Number of subscriptions.
						_n( '%d subscription permanently deleted.', '%d subscriptions permanently deleted.', $processed_count, 'subscription' ),
						$processed_count
					);
					break;
			}
		}

		if ( ! empty( $errors ) ) {
			$message .= ' ' . __( 'Some errors occurred:', 'subscription' ) . ' ' . implode( ', ', $errors );
		}

		if ( $processed_count > 0 ) {
			wp_send_json_success( array( 'message' => $message ) );
		} else {
			wp_send_json_error( array( 'message' => $message ? $message : __( 'No subscriptions were processed.', 'subscription' ) ) );
		}
	}
}
