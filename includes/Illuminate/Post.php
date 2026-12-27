<?php
/**
 * Registers the subscription post types and statuses.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Illuminate;

/**
 * Post class - managing `subscrpt_order` post.
 */
class Post {

	/**
	 * Initialize the class.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'create_post_type' ) );
		add_filter( 'post_updated_messages', array( $this, 'update_post_labels' ) );
		add_filter( 'wp_untrash_post_status', array( $this, 'untrash_to_previous_status' ), 10, 3 );
	}

	/**
	 * Restore a trashed subscription to the status it had, not WordPress's default `draft`.
	 *
	 * @param string $new_status      Status WordPress would restore to.
	 * @param int    $post_id         Post ID.
	 * @param string $previous_status Status before the post was trashed.
	 *
	 * @return string
	 */
	public function untrash_to_previous_status( $new_status, $post_id, $previous_status ) {
		if ( 'subscrpt_order' !== get_post_type( $post_id ) || empty( $previous_status ) ) {
			return $new_status;
		}

		return $previous_status;
	}

	/**
	 * Add post labels on `subscrpt_order`.
	 *
	 * @param array $messages Messages.
	 *
	 * @return array
	 */
	public function update_post_labels( $messages ) {
		$messages['subscrpt_order'] = array(
			__( 'Subscription updated.', 'subscription' ),
			__( 'Subscription updated.', 'subscription' ),
			'Custom field updated.',
			'Custom field deleted.',
			__( 'Subscription updated.', 'subscription' ),
			false,
			__( 'Subscription published.', 'subscription' ),
			__( 'Subscription saved.', 'subscription' ),
			__( 'Subscription submitted.', 'subscription' ),
			false,
			__( 'Subscription draft updated.', 'subscription' ),
		);
		return $messages;
	}

	/**
	 * Capabilities for the subscription post types.
	 *
	 * Subscriptions hold customer billing details, so every primitive capability
	 * maps to `manage_woocommerce` instead of the core post capabilities a
	 * Contributor or Author holds. No one creates these posts by hand.
	 *
	 * @return array
	 */
	private static function store_manager_caps() {
		$cap = 'manage_woocommerce';

		return array(
			'create_posts'           => false,
			'edit_posts'             => $cap,
			'edit_others_posts'      => $cap,
			'edit_private_posts'     => $cap,
			'edit_published_posts'   => $cap,
			'publish_posts'          => $cap,
			'read_private_posts'     => $cap,
			'delete_posts'           => $cap,
			'delete_others_posts'    => $cap,
			'delete_private_posts'   => $cap,
			'delete_published_posts' => $cap,
		);
	}

	/**
	 * Register `subscrpt_order` post type and statuses.
	 *
	 * @return void
	 */
	public function create_post_type() {
		$this->register_subscription_post_type();
		$this->register_subscription_item_post_type();
		$this->register_post_status();
	}

	/**
	 * Register ``subscrpt_order`` post type
	 */
	public function register_subscription_post_type() {
		$labels = array(
			'name'              => __( 'Subscriptions', 'subscription' ),
			'singular_name'     => __( 'Subscription', 'subscription' ),
			'name_admin_bar'    => __( 'Subscription\'s', 'subscription' ),
			'archives'          => __( 'Item Archives', 'subscription' ),
			'attributes'        => __( 'Item Attributes', 'subscription' ),
			'parent_item_colon' => __( 'Parent :', 'subscription' ),
			'all_items'         => __( 'Subscriptions', 'subscription' ),
			'add_new_item'      => __( 'Add New Subscription', 'subscription' ),
			'add_new'           => __( 'Add Subscription', 'subscription' ),
			'new_item'          => __( 'New Subscription', 'subscription' ),
			'edit_item'         => __( 'Edit Subscription', 'subscription' ),
			'update_item'       => __( 'Update Subscription', 'subscription' ),
			'view_item'         => __( 'View Subscription', 'subscription' ),
			'view_items'        => __( 'View Subscription', 'subscription' ),
			'search_items'      => __( 'Search Subscription', 'subscription' ),
			'not_found'         => __( 'No subscriptions found.', 'subscription' ),
			'item_updated'      => __( 'Subscription updated.', 'subscription' ),
		);

		$args = array(
			'label'                 => __( 'Subscriptions', 'subscription' ),
			'labels'                => $labels,
			'description'           => '',
			'public'                => false,
			'publicly_queryable'    => false,
			'show_ui'               => true,
			'delete_with_user'      => false,
			'show_in_rest'          => false,
			'has_archive'           => false,
			'show_in_menu'          => false,
			'show_in_nav_menus'     => false,
			'exclude_from_search'   => false,
			'capability_type'       => 'post',
			'map_meta_cap'          => true,
			'capabilities'          => self::store_manager_caps(),
			'hierarchical'          => false,
			'rewrite'               => array(
				'slug'       => 'subscrpt_order',
				'with_front' => true,
			),
			'query_var'             => true,
			'supports'              => false,
		);

		$args = apply_filters( 'subscrpt_order_post_args', $args );

		register_post_type( 'subscrpt_order', $args );
	}

	/**
	 * Register ``subscrpt_order_item`` post type
	 */
	public function register_subscription_item_post_type() {
		$args = array(
			'label'                 => __( 'Subscription Items', 'subscription' ),
			// 'labels'                => ,
			'description'           => '',
			'public'                => false,
			'publicly_queryable'    => false,
			'show_ui'               => false,
			'delete_with_user'      => false,
			'show_in_rest'          => false,
			'has_archive'           => false,
			'show_in_menu'          => false,
			'show_in_nav_menus'     => false,
			'exclude_from_search'   => false,
			'capability_type'       => 'post',
			'map_meta_cap'          => true,
			'capabilities'          => self::store_manager_caps(),
			'hierarchical'          => false,
			'rewrite'               => array(
				'slug'       => 'subscription_item',
				'with_front' => false,
			),
			'query_var'             => true,
			'supports'              => false,
		);

		$args = apply_filters( 'subscrpt_order_item_post_args', $args );

		register_post_type( 'subscrpt_order_item', $args );
	}

	/**
	 * Register custom post status.
	 *
	 * @return void
	 */
	public function register_post_status() {
		// `pending` is core's own status. Statuses are global, not per post type,
		// so re-registering it here would change it for every post type.

		register_post_status(
			'active',
			array(
				'label'                     => _x( 'Active', 'post status label', 'subscription' ),
				'public'                    => true,
				// translators: active posts count.
				'label_count'               => _n_noop( 'Active <span class="count">(%s)</span>', 'Active <span class="count">(%s)</span>', 'subscription' ),
				'post_type'                 => array( 'subscrpt_order' ),
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'show_in_metabox_dropdown'  => true,
				'show_in_inline_dropdown'   => true,
				'dashicon'                  => '',
			)
		);

		register_post_status(
			'on_hold',
			array(
				'label'                     => _x( 'On Hold', 'post status label', 'subscription' ),
				'public'                    => true,
				// translators: on-hold posts count.
				'label_count'               => _n_noop( 'On Hold <span class="count">(%s)</span>', 'On Hold <span class="count">(%s)</span>', 'subscription' ),
				'post_type'                 => array( 'subscrpt_order' ),
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'show_in_metabox_dropdown'  => true,
				'show_in_inline_dropdown'   => true,
				'dashicon'                  => '',
			)
		);

		register_post_status(
			'cancelled',
			array(
				'label'                     => _x( 'Cancelled', 'post status label', 'subscription' ),
				'public'                    => true,
				// translators: cancelled posts count.
				'label_count'               => _n_noop( 'Cancelled <span class="count">(%s)</span>', 'Cancelled <span class="count">(%s)</span>', 'subscription' ),
				'post_type'                 => array( 'subscrpt_order' ),
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'show_in_metabox_dropdown'  => true,
				'show_in_inline_dropdown'   => true,
				'dashicon'                  => '',
			)
		);

		register_post_status(
			'expired',
			array(
				'label'                     => _x( 'Expired', 'post status label', 'subscription' ),
				'public'                    => true,
				// translators: expired posts count.
				'label_count'               => _n_noop( 'Expired <span class="count">(%s)</span>', 'Expired <span class="count">(%s)</span>', 'subscription' ),
				'post_type'                 => array( 'subscrpt_order' ),
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'show_in_metabox_dropdown'  => true,
				'show_in_inline_dropdown'   => true,
				'dashicon'                  => '',
			)
		);

		register_post_status(
			'completed',
			array(
				'label'                     => _x( 'Completed', 'post status label', 'subscription' ),
				'public'                    => true,
				// translators: completed posts count.
				'label_count'               => _n_noop( 'Completed <span class="count">(%s)</span>', 'Completed <span class="count">(%s)</span>', 'subscription' ),
				'post_type'                 => array( 'subscrpt_order' ),
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'show_in_metabox_dropdown'  => true,
				'show_in_inline_dropdown'   => true,
				'dashicon'                  => '',
			)
		);

		register_post_status(
			'pe_cancelled',
			array(
				'label'                     => _x( 'Pending Cancellation', 'post status label', 'subscription' ),
				'public'                    => true,
				// translators: pending cancellation posts count.
				'label_count'               => _n_noop( 'Pending Cancellation <span class="count">(%s)</span>', 'Pending Cancellation <span class="count">(%s)</span>', 'subscription' ),
				'post_type'                 => array( 'subscrpt_order' ),
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'show_in_metabox_dropdown'  => true,
				'show_in_inline_dropdown'   => true,
				'dashicon'                  => '',
			)
		);
	}
}
