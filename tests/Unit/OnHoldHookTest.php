<?php
/**
 * Tests that putting a subscription on hold fires the on-hold lifecycle hook.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	// Post and comment stubs. Each is guarded and behaves the same in every
	// test file that declares it, so load order does not matter.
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
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Illuminate\Action;
	use SpringDevs\Subscription\Illuminate\Helper;

	/**
	 * `on_hold` is the registered status, but only `on-hold` used to fire
	 * `subscrpt_subscription_on_hold`, so no pause or suspension ever did.
	 */
	class OnHoldHookTest extends TestCase {

		/**
		 * Subscription id used throughout.
		 */
		const SUB_ID = 52;

		/**
		 * An active subscription and nothing recorded yet.
		 */
		protected function setUp(): void {
			$GLOBALS['wp_posts']         = [
				self::SUB_ID => (object) [
					'ID'          => self::SUB_ID,
					'post_status' => 'active',
					'post_type'   => 'subscrpt_order',
				],
			];
			$GLOBALS['wp_updated_posts'] = [];
			$GLOBALS['wp_comments']      = [];
			$GLOBALS['applied_actions']  = [];
		}

		/**
		 * How many times a hook fired for the subscription.
		 *
		 * @param string $hook Hook name.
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
		 * Both spellings of on hold.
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
		 * Each spelling fires the on-hold hook once and writes its note.
		 *
		 * @dataProvider on_hold_spellings
		 *
		 * @param string $status Status passed to Action::status().
		 */
		public function test_on_hold_fires_the_on_hold_hook( string $status ): void {
			Action::status( $status, self::SUB_ID );

			$this->assertSame( 1, $this->fired( 'subscrpt_subscription_on_hold' ) );
			$this->assertSame( 0, $this->fired( 'subscrpt_subscription_pending' ) );
			$this->assertCount( 1, $GLOBALS['wp_comments'] );
		}

		/**
		 * The note no longer blames a payment failure, since a pause is not one.
		 */
		public function test_on_hold_note_names_no_cause(): void {
			Action::status( 'on_hold', self::SUB_ID );

			$this->assertSame( 'Subscription is On Hold.', $GLOBALS['wp_comments'][0]['comment_content'] );
		}

		/**
		 * A subscription already on hold is not reported as newly on hold.
		 */
		public function test_no_hook_when_already_on_hold(): void {
			$GLOBALS['wp_posts'][ self::SUB_ID ]->post_status = 'on_hold';

			Action::status( 'on_hold', self::SUB_ID );

			$this->assertSame( 0, $this->fired( 'subscrpt_subscription_on_hold' ) );
		}

		/**
		 * A caller that asks for no note gets no lifecycle hook either, as before.
		 */
		public function test_no_hook_without_a_note(): void {
			Action::status( 'on_hold', self::SUB_ID, false );

			$this->assertSame( 0, $this->fired( 'subscrpt_subscription_on_hold' ) );
			$this->assertSame( 1, $this->fired( 'subscrpt_subscription_status_changed' ) );
		}

		/**
		 * The pause helper writes the registered status, not the legacy spelling.
		 */
		public function test_pause_helper_writes_the_registered_status(): void {
			Helper::pause_subscription( self::SUB_ID );

			$this->assertSame( 'on_hold', $GLOBALS['wp_posts'][ self::SUB_ID ]->post_status );
			$this->assertSame( 1, $this->fired( 'subscrpt_subscription_on_hold' ) );
		}

		/**
		 * Pro tells a free plugin with this fix from an older one by this function.
		 */
		public function test_marker_function_is_defined(): void {
			$this->assertTrue( function_exists( 'subscrpt_fires_on_hold_hook' ) );
			$this->assertTrue( subscrpt_fires_on_hold_hook() );
		}
	}
}
