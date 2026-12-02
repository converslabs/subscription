<?php
/**
 * Tests that both spellings of on hold are read as on hold.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	// Query stubs. Each is guarded and behaves the same in every test file
	// that declares it, so load order does not matter.
	if ( ! function_exists( 'get_current_user_id' ) ) {
		function get_current_user_id() {
			return (int) ( $GLOBALS['wp_current_user_id'] ?? 0 );
		}
	}

	if ( ! function_exists( 'wp_parse_args' ) ) {
		function wp_parse_args( $args, $defaults = [] ) {
			return array_merge( $defaults, (array) $args );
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
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Illuminate\Helper;

	/**
	 * `on_hold` is the registered status. Subscriptions stored as the legacy
	 * `on-hold` are migrated to it, so every read that knew only `on-hold`
	 * must accept `on_hold` too, and keep accepting `on-hold`.
	 */
	class OnHoldReadsTest extends TestCase {

		/**
		 * A signed-in customer with no subscriptions.
		 */
		protected function setUp(): void {
			$GLOBALS['wp_current_user_id'] = 7;
			$GLOBALS['wp_posts']           = [];
		}

		/**
		 * Both spellings.
		 *
		 * @return array
		 */
		public static function on_hold_spellings(): array {
			return [
				'registered status' => [ 'on_hold' ],
				'legacy spelling'   => [ 'on-hold' ],
			];
		}

		/**
		 * Both spellings are labelled On Hold.
		 *
		 * @dataProvider on_hold_spellings
		 *
		 * @param string $status Stored status.
		 */
		public function test_both_spellings_are_labelled_on_hold( string $status ): void {
			$this->assertSame( 'On Hold', Helper::get_verbose_status( $status ) );
		}

		/**
		 * The full status map is unchanged, so option lists built from it are too.
		 */
		public function test_full_status_map_is_unchanged(): void {
			$statuses = Helper::get_verbose_status( '', true );

			$this->assertArrayHasKey( 'on-hold', $statuses );
			$this->assertArrayNotHasKey( 'on_hold', $statuses );
		}

		/**
		 * A subscription on hold, in either spelling, has used the trial.
		 *
		 * @dataProvider on_hold_spellings
		 *
		 * @param string $status Stored status.
		 */
		public function test_on_hold_subscription_has_used_the_trial( string $status ): void {
			$GLOBALS['wp_posts'][31] = (object) [
				'ID'          => 31,
				'post_status' => $status,
			];

			$this->assertFalse( Helper::check_trial( 500 ) );
		}

		/**
		 * With no subscription the trial is still available.
		 */
		public function test_trial_available_without_a_subscription(): void {
			$this->assertTrue( Helper::check_trial( 500 ) );
		}
	}
}
