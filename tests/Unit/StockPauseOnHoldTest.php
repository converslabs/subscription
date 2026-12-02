<?php
/**
 * Tests for the "treat a low-stock pause as on hold" setting.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	// Post, comment and query stubs. Each is guarded and behaves the same in
	// every test file that declares it, so load order does not matter.
	if ( ! function_exists( 'get_post_status' ) ) {
		function get_post_status( $post_id ) {
			$post = $GLOBALS['wp_posts'][ (int) $post_id ] ?? null;
			return $post ? $post->post_status : false;
		}
	}

	if ( ! function_exists( 'wp_update_post' ) ) {
		function wp_update_post( $postarr ) {
			$GLOBALS['wp_updated_posts'][] = $postarr;
			$post                          = $GLOBALS['wp_posts'][ (int) $postarr['ID'] ] ?? null;
			if ( $post && isset( $postarr['post_status'] ) ) {
				$post->post_status = $postarr['post_status'];
			}
			return (int) $postarr['ID'];
		}
	}

	if ( ! function_exists( 'wp_insert_comment' ) ) {
		function wp_insert_comment( $data ) {
			$GLOBALS['wp_comments'][] = $data;
			return count( $GLOBALS['wp_comments'] );
		}
	}

	if ( ! function_exists( 'update_comment_meta' ) ) {
		function update_comment_meta( $comment_id, $key, $value ) {
			return true;
		}
	}

	if ( ! function_exists( 'delete_post_meta' ) ) {
		function delete_post_meta( $post_id, $key, $value = '' ) {
			unset( $GLOBALS['wp_post_meta'][ $post_id ][ $key ] );
			return true;
		}
	}

	if ( ! function_exists( 'get_posts' ) ) {
		function get_posts( $args = [] ) {
			$statuses = $args['post_status'] ?? 'any';
			$posts    = [];
			foreach ( $GLOBALS['wp_posts'] ?? [] as $post ) {
				if ( 'any' === $statuses || in_array( $post->post_status, (array) $statuses, true ) ) {
					$posts[] = $post;
				}
			}
			if ( 'ids' === ( $args['fields'] ?? '' ) ) {
				return array_map(
					static function ( $post ) {
						return $post->ID;
					},
					$posts
				);
			}
			return $posts;
		}
	}

	if ( ! function_exists( 'WC' ) ) {
		/**
		 * Just enough of WooCommerce for status changes that build the mailer.
		 */
		function WC() {
			return new class() {
				public function mailer() {
					return null;
				}
			};
		}
	}
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Illuminate\Order;
	use SpringDevs\Subscription\Illuminate\StockPause;

	/**
	 * A low-stock pause used to change the status quietly, so no integration
	 * heard about it. The setting lets it go through the normal status path;
	 * off, nothing changes.
	 */
	class StockPauseOnHoldTest extends TestCase {

		const SUB_ID = 63;

		/**
		 * A stock-paused-capable store: pause on, auto resume on, one
		 * subscription, no listeners but date generation.
		 */
		protected function setUp(): void {
			$GLOBALS['wp_options']        = [
				'wp_subscription_stock_pause'       => '1',
				'wp_subscription_stock_auto_resume' => '1',
			];
			$GLOBALS['wp_post_meta']      = [];
			$GLOBALS['wp_posts']          = [];
			$GLOBALS['wp_updated_posts']  = [];
			$GLOBALS['wp_comments']       = [];
			$GLOBALS['applied_actions']   = [];
			$GLOBALS['wp_hooks_registry'] = [];
			$GLOBALS['wp_filter']         = [];
		}

		/**
		 * Give the store a subscription in a status.
		 *
		 * @param string $status Status.
		 */
		private function subscription( string $status ): void {
			$GLOBALS['wp_posts'][ self::SUB_ID ] = (object) [
				'ID'          => self::SUB_ID,
				'post_status' => $status,
				'post_type'   => 'subscrpt_order',
			];
		}

		/**
		 * Switch the setting.
		 *
		 * @param bool $on On or off.
		 */
		private function setting( bool $on ): void {
			$GLOBALS['wp_options']['wp_subscription_stock_pause_as_on_hold'] = $on ? '1' : '';
		}

		/**
		 * A product in or out of stock.
		 *
		 * @param bool $in_stock In stock.
		 *
		 * @return \WC_Product
		 */
		private function product( bool $in_stock ): \WC_Product {
			return new class( 300, 'Coffee', [ 'stock' => $in_stock ] ) extends \WC_Product {
				/**
				 * Whether it is in stock.
				 *
				 * @var bool
				 */
				public $stock;

				/**
				 * Stock status.
				 *
				 * @return string
				 */
				public function get_stock_status() {
					return $this->stock ? 'instock' : 'outofstock';
				}

				/**
				 * No quantity managed.
				 *
				 * @return bool
				 */
				public function managing_stock() {
					return false;
				}

				/**
				 * No quantity.
				 *
				 * @return null
				 */
				public function get_stock_quantity() {
					return null;
				}
			};
		}

		/**
		 * How many times a hook fired for the subscription.
		 *
		 * @param string $hook Hook.
		 *
		 * @return int
		 */
		private function fired( string $hook ): int {
			$count = 0;
			foreach ( $GLOBALS['applied_actions'][ $hook ] ?? [] as $args ) {
				if ( self::SUB_ID === ( $args[0] ?? null ) ) {
					++$count;
				}
			}
			return $count;
		}

		/**
		 * The note texts written.
		 *
		 * @return string[]
		 */
		private function notes(): array {
			return array_column( $GLOBALS['wp_comments'], 'comment_content' );
		}

		/**
		 * Off by default.
		 */
		public function test_off_by_default(): void {
			$this->assertFalse( StockPause::treats_pause_as_on_hold() );
		}

		/**
		 * Off: the pause is quiet, as before.
		 */
		public function test_off_pause_fires_no_on_hold_hook(): void {
			$this->subscription( 'active' );

			( new StockPause() )->sync( $this->product( false ) );

			$this->assertSame( 'on_hold', get_post_status( self::SUB_ID ) );
			$this->assertSame( 0, $this->fired( 'subscrpt_subscription_on_hold' ) );
			$this->assertSame( 1, $this->fired( 'subscrpt_subscription_stock_paused' ) );
			$this->assertSame( [ 'Subscription paused because the product is low on stock.' ], $this->notes() );
		}

		/**
		 * On: the pause fires the on-hold hook and says why.
		 */
		public function test_on_pause_fires_the_on_hold_hook(): void {
			$this->setting( true );
			$this->subscription( 'active' );

			( new StockPause() )->sync( $this->product( false ) );

			$this->assertSame( 'on_hold', get_post_status( self::SUB_ID ) );
			$this->assertSame( 1, $this->fired( 'subscrpt_subscription_on_hold' ) );
			$this->assertSame( 1, $this->fired( 'subscrpt_subscription_stock_paused' ) );
			$this->assertContains( 'Subscription paused because the product is low on stock.', $this->notes() );
		}

		/**
		 * Off: the resume is quiet, as before.
		 */
		public function test_off_resume_fires_no_activation_hook(): void {
			$this->subscription( 'on_hold' );
			update_post_meta( self::SUB_ID, StockPause::META_KEY, 1 );

			( new StockPause() )->sync( $this->product( true ) );

			$this->assertSame( 'active', get_post_status( self::SUB_ID ) );
			$this->assertSame( 0, $this->fired( 'subscrpt_subscription_activated' ) );
			$this->assertSame( 1, $this->fired( 'subscrpt_subscription_stock_resumed' ) );
		}

		/**
		 * On: the resume fires the activation hook, and the dates stay.
		 */
		public function test_on_resume_fires_activation_and_keeps_dates(): void {
			$this->setting( true );
			$this->subscription( 'on_hold' );
			update_post_meta( self::SUB_ID, StockPause::META_KEY, 1 );
			update_post_meta( self::SUB_ID, '_subscrpt_start_date', 1000 );
			update_post_meta( self::SUB_ID, '_subscrpt_next_date', 2000 );

			// The real date generation listens, as on a live site. Were it not
			// skipped, it would read order data this test does not provide.
			new Order();

			( new StockPause() )->sync( $this->product( true ) );

			$this->assertSame( 'active', get_post_status( self::SUB_ID ) );
			$this->assertSame( 1, $this->fired( 'subscrpt_subscription_activated' ) );
			$this->assertSame( 1000, get_post_meta( self::SUB_ID, '_subscrpt_start_date', true ) );
			$this->assertSame( 2000, get_post_meta( self::SUB_ID, '_subscrpt_next_date', true ) );
			$this->assertFalse( StockPause::is_resuming( self::SUB_ID ) );
		}

		/**
		 * On: the activation note says the dates were kept, not that they were set.
		 */
		public function test_on_resume_note_says_dates_kept(): void {
			$this->setting( true );
			$this->subscription( 'on_hold' );
			update_post_meta( self::SUB_ID, StockPause::META_KEY, 1 );

			( new StockPause() )->sync( $this->product( true ) );

			$notes = $this->notes();
			$this->assertContains( 'Subscription resumed after stock recovered. Dates kept.', $notes );
			$this->assertNotContains( 'Subscription activated. Next payment due date set.', $notes );
		}

		/**
		 * Any other activation keeps the shared note.
		 */
		public function test_other_activation_keeps_the_shared_note(): void {
			$this->subscription( 'on_hold' );

			\SpringDevs\Subscription\Illuminate\Action::status( 'active', self::SUB_ID );

			$this->assertSame( [ 'Subscription activated. Next payment due date set.' ], $this->notes() );
		}

		/**
		 * The date guard applies only during a stock resume.
		 */
		public function test_not_resuming_outside_a_stock_resume(): void {
			$this->assertFalse( StockPause::is_resuming( self::SUB_ID ) );
			$this->assertFalse( StockPause::is_resuming( 0 ) );
		}
	}
}
