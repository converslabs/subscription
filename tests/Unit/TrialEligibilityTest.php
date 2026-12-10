<?php
/**
 * Tests for whether a customer may still start a product's trial.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	if ( ! function_exists( 'get_current_user_id' ) ) {
		function get_current_user_id() {
			return (int) ( $GLOBALS['wp_current_user_id'] ?? 0 );
		}
	}

	if ( ! function_exists( 'wp_parse_args' ) ) {
		function wp_parse_args( $args, $defaults = [] ) {
			return array_merge( (array) $defaults, (array) $args );
		}
	}

	if ( ! function_exists( 'get_posts' ) ) {
		/**
		 * The fixture posts whose `_subscrpt_product_id` meta matches the query.
		 */
		function get_posts( $args = [] ) {
			$product_id = (int) ( $args['meta_query'][0]['value'] ?? 0 );

			return array_values(
				array_filter(
					$GLOBALS['wp_get_posts'] ?? [],
					static function ( $post ) use ( $product_id ) {
						return (int) get_post_meta( $post->ID, '_subscrpt_product_id', true ) === $product_id;
					}
				)
			);
		}
	}
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Illuminate\Helper;

	/**
	 * A trial is offered once per customer and product.
	 *
	 * Runs in its own process: the get_posts() stub above filters by product, and
	 * another test file defines a get_posts() that does not. Whichever loads first
	 * would otherwise win.
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	class TrialEligibilityTest extends TestCase {

		/**
		 * Product id used throughout.
		 */
		const PRODUCT_ID = 55;

		/**
		 * A signed-in customer with no subscriptions.
		 */
		protected function setUp(): void {
			$GLOBALS['wp_post_meta']       = [];
			$GLOBALS['wp_get_posts']       = [];
			$GLOBALS['wp_current_user_id'] = 7;
		}

		/**
		 * Give the customer a subscription to a product in a status.
		 *
		 * @param string $status     Post status.
		 * @param int    $product_id Product id.
		 */
		private function subscription( string $status, int $product_id = self::PRODUCT_ID ): void {
			$id                         = 100 + count( $GLOBALS['wp_get_posts'] );
			$GLOBALS['wp_get_posts'][]  = (object) [
				'ID'          => $id,
				'post_status' => $status,
			];
			update_post_meta( $id, '_subscrpt_product_id', $product_id );
		}

		/**
		 * Every status a subscription can be in.
		 *
		 * @return array
		 */
		public static function held_statuses(): array {
			return [
				'pending'              => [ 'pending' ],
				'active'               => [ 'active' ],
				'on hold'              => [ 'on_hold' ],
				'on hold (older data)' => [ 'on-hold' ],
				'pending cancellation' => [ 'pe_cancelled' ],
				'cancelled'            => [ 'cancelled' ],
				'expired'              => [ 'expired' ],
				'completed'            => [ 'completed' ],
			];
		}

		/**
		 * Any subscription the customer has held for the product used up its trial.
		 *
		 * @dataProvider held_statuses
		 *
		 * @param string $status Status of the earlier subscription.
		 */
		public function test_earlier_subscription_uses_up_the_trial( string $status ): void {
			$this->subscription( $status );

			$this->assertFalse( Helper::check_trial( self::PRODUCT_ID ) );
		}

		/**
		 * A customer with no subscription to the product may start its trial.
		 */
		public function test_trial_is_offered_without_an_earlier_subscription(): void {
			$this->subscription( 'active', 99 );

			$this->assertTrue( Helper::check_trial( self::PRODUCT_ID ) );
		}

		/**
		 * A subscription in the trash does not count.
		 */
		public function test_trashed_subscription_does_not_count(): void {
			$this->subscription( 'trash' );

			$this->assertTrue( Helper::check_trial( self::PRODUCT_ID ) );
		}
	}
}
