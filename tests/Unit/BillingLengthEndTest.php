<?php
/**
 * Tests for how a subscription ends after its last payment.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}

	// Post and comment stubs. Each is guarded and behaves the same in every test
	// file that declares it, so load order does not matter.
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

	if ( ! function_exists( 'get_posts' ) ) {
		function get_posts( $args = [] ) {
			$GLOBALS['wp_get_posts_args'][] = $args;
			return $GLOBALS['wp_get_posts'] ?? [];
		}
	}

	if ( ! function_exists( 'delete_post_meta' ) ) {
		function delete_post_meta( $post_id, $key, $value = '' ) {
			unset( $GLOBALS['wp_post_meta'][ $post_id ][ $key ] );
			return true;
		}
	}
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Illuminate\Action;
	use SpringDevs\Subscription\Illuminate\AutoRenewal;
	use SpringDevs\Subscription\Illuminate\Helper;
	use SpringDevs\Subscription\Illuminate\Stats;

	/**
	 * A recurring subscription with a billing length expires when its last paid
	 * period ends. A split payment completes after its last instalment.
	 */
	class BillingLengthEndTest extends TestCase {

		/**
		 * Subscription 10 to product 20, active, due again in a week.
		 */
		protected function setUp(): void {
			$GLOBALS['wc_orders']        = [];
			$GLOBALS['wp_comments']      = [];
			$GLOBALS['wp_updated_posts'] = [];
			$GLOBALS['applied_actions']  = [];
			$GLOBALS['wp_options']       = [];
			$GLOBALS['wp_posts']         = [
				10 => (object) [
					'ID'          => 10,
					'post_status' => 'active',
					'post_type'   => 'subscrpt_order',
				],
			];
			$GLOBALS['wp_post_meta']     = [
				10 => [
					'_subscrpt_product_id' => 20,
					'_subscrpt_next_date'  => time() + 7 * DAY_IN_SECONDS,
				],
			];
		}

		/**
		 * Drop the fixtures a test installed.
		 */
		protected function tearDown(): void {
			unset( $GLOBALS['wpdb'], $GLOBALS['wp_posts'], $GLOBALS['wp_get_posts'] );
		}

		/**
		 * A recurring product that ends after three payments.
		 */
		private function recurring_with_length(): void {
			$GLOBALS['wp_post_meta'][20] = [
				'_subscrpt_payment_type'   => 'recurring',
				'_subscrpt_billing_length' => '3',
			];
		}

		/**
		 * A split payment of three instalments.
		 */
		private function split_payment(): void {
			$GLOBALS['wp_post_meta'][20] = [
				'_subscrpt_payment_type'   => 'split_payment',
				'_subscrpt_max_no_payment' => '3',
			];
		}

		/**
		 * The third payment of a recurring subscription with a length of 3 is its
		 * last, and leaves it active with its next date: the end of that period.
		 */
		public function test_recurring_last_payment_keeps_it_active_until_period_end(): void {
			$this->recurring_with_length();
			$next_date = $GLOBALS['wp_post_meta'][10]['_subscrpt_next_date'];

			$this->pay( 2 );
			$this->assertFalse( subscrpt_is_billing_length_reached( 10 ) );

			$this->pay( 3 );
			$this->assertTrue( subscrpt_is_max_payments_reached( 10 ) );
			$this->assertTrue( subscrpt_is_billing_length_reached( 10 ) );

			$this->assertSame( 'active', get_post_status( 10 ) );
			$this->assertSame( [], $GLOBALS['wp_updated_posts'] );
			$this->assertSame( $next_date, $GLOBALS['wp_post_meta'][10]['_subscrpt_next_date'] );
			$this->assertArrayNotHasKey( 'subscrpt_split_payment_completed', $GLOBALS['applied_actions'] );
			$this->assertArrayNotHasKey( '_subscrpt_split_payment_completed_fired', $GLOBALS['wp_post_meta'][10] );
		}

		/**
		 * Activating a recurring subscription after its last payment keeps it
		 * active; it is never completed.
		 */
		public function test_recurring_last_payment_activates_not_completes(): void {
			$this->recurring_with_length();
			$this->pay( 3 );

			Action::status( 'active', 10, false );

			$this->assertSame( 'active', get_post_status( 10 ) );
		}

		/**
		 * When the last paid period ends and the cron expires it, no renewal order
		 * is created, no renewal is recorded as failed and no grace period starts.
		 */
		public function test_recurring_expires_at_period_end_without_renewal(): void {
			$this->recurring_with_length();
			$this->pay( 3 );
			$GLOBALS['wp_posts'][10]->post_status = 'expired';
			$GLOBALS['wp_options']['subscrpt_default_payment_grace_period'] = '7';

			$auto_renewal = ( new \ReflectionClass( AutoRenewal::class ) )->newInstanceWithoutConstructor();
			$auto_renewal->after_subscription_expired( 10 );
			$auto_renewal->maybe_trigger_grace_start_hook( 10 );

			$this->assertCount( 1, $GLOBALS['wp_comments'] );
			$this->assertStringContainsString( 'billing length of 3 payments', $GLOBALS['wp_comments'][0]['comment_content'] );
			$this->assertStringNotContainsString( 'Renewal failed', $GLOBALS['wp_comments'][0]['comment_content'] );
			$this->assertArrayNotHasKey( 'subscrpt_grace_period_started', $GLOBALS['applied_actions'] );
			$this->assertSame( 'expired', get_post_status( 10 ) );
		}

		/**
		 * A renewal order asked for directly is refused, and an active subscription
		 * is left to run out its paid period instead of expiring early.
		 */
		public function test_recurring_renewal_order_refused_without_expiring(): void {
			$this->recurring_with_length();
			$this->pay( 3 );

			$this->assertFalse( Helper::create_renewal_order( 10 ) );
			$this->assertSame( 'active', get_post_status( 10 ) );
			$this->assertSame( [], $GLOBALS['wp_updated_posts'] );
		}

		/**
		 * A split payment still completes after its last instalment: status
		 * `completed`, no next date, the completion action fired once.
		 */
		public function test_split_payment_completes_after_last_instalment(): void {
			$this->split_payment();

			$this->pay( 2 );
			$this->assertFalse( subscrpt_is_max_payments_reached( 10 ) );
			$this->assertSame( 'active', get_post_status( 10 ) );

			$this->pay( 3 );
			$this->assertTrue( subscrpt_is_max_payments_reached( 10 ) );
			$this->assertFalse( subscrpt_is_billing_length_reached( 10 ) );

			$this->assertSame( 'completed', get_post_status( 10 ) );
			$this->assertArrayNotHasKey( '_subscrpt_next_date', $GLOBALS['wp_post_meta'][10] );
			$this->assertCount( 1, $GLOBALS['applied_actions']['subscrpt_split_payment_completed'] );
		}

		/**
		 * Activating a split payment after its last instalment still completes it.
		 */
		public function test_split_payment_last_instalment_activates_as_completed(): void {
			$this->split_payment();
			$this->pay( 3 );
			$GLOBALS['wp_post_meta'][10]['_subscrpt_split_payment_completed_fired'] = true;

			Action::status( 'active', 10, false );

			$this->assertSame( 'completed', get_post_status( 10 ) );
		}

		/**
		 * Once its billing length is paid, a recurring subscription's next date
		 * reads "Ends on"; before that it keeps the next-payment label.
		 */
		public function test_next_date_reads_ends_on_after_last_payment(): void {
			$this->recurring_with_length();

			$this->pay( 2 );
			$this->assertSame( 'Next payment date', subscrpt_get_next_date_label( 10, 'Next payment date' ) );
			$this->assertSame( 'December 9, 2026', subscrpt_format_next_date( 10, 'December 9, 2026' ) );

			$this->pay( 3 );
			$this->assertSame( 'Ends on', subscrpt_get_next_date_label( 10, 'Next payment date' ) );
			$this->assertSame( 'Ends on December 9, 2026', subscrpt_format_next_date( 10, 'December 9, 2026' ) );
		}

		/**
		 * The admin date editor's hint says the date moves the end once the
		 * billing length is paid, and that renewals follow it before then.
		 */
		public function test_next_date_hint_after_last_payment(): void {
			$this->recurring_with_length();

			$this->pay( 2 );
			$this->assertSame( 'Later renewals follow from the new date.', subscrpt_get_next_date_hint( 10 ) );

			$this->pay( 3 );
			$this->assertSame( 'Changing the date moves when the subscription ends.', subscrpt_get_next_date_hint( 10 ) );
		}

		/**
		 * An admin date change is recorded as an end date change once the billing
		 * length is paid, matching its note, and as a next payment date change
		 * before then.
		 */
		public function test_next_date_change_activity_after_last_payment(): void {
			$this->recurring_with_length();

			$this->pay( 2 );
			$this->assertSame( 'Next Payment Date Changed', subscrpt_get_next_date_change_activity( 10 ) );

			$this->pay( 3 );
			$this->assertSame( 'End Date Changed', subscrpt_get_next_date_change_activity( 10 ) );
		}

		/**
		 * The payment type label tells a split payment and a recurring subscription
		 * with a billing length apart from one that renews until cancelled.
		 */
		public function test_payment_type_label(): void {
			$GLOBALS['wp_post_meta'][20] = [ '_subscrpt_payment_type' => 'recurring' ];
			$this->assertSame( 'Recurring', subscrpt_get_payment_type_label( 10 ) );

			$this->recurring_with_length();
			$this->assertSame( 'Recurring with an End', subscrpt_get_payment_type_label( 10 ) );

			$this->split_payment();
			$this->assertSame( 'Split Payment', subscrpt_get_payment_type_label( 10 ) );
		}

		/**
		 * The activation note after the last payment says it ends with the period;
		 * before that it says a next payment date was set.
		 */
		public function test_activation_note_after_last_payment(): void {
			$this->recurring_with_length();
			$GLOBALS['wp_posts'][10]->post_status = 'expired';

			$this->pay( 2 );
			Action::status( 'active', 10 );
			$this->assertSame( 'Subscription activated. Next payment due date set.', $GLOBALS['wp_comments'][0]['comment_content'] );

			$GLOBALS['wp_posts'][10]->post_status = 'expired';
			$this->pay( 3 );
			Action::status( 'active', 10 );
			$this->assertSame( 'Subscription activated. This was its last payment, so it ends when this period ends.', $GLOBALS['wp_comments'][1]['comment_content'] );
		}

		/**
		 * "Renewals due" leaves out a subscription that expires on its next date.
		 */
		public function test_renewals_due_leaves_out_paid_billing_length(): void {
			$this->recurring_with_length();
			$GLOBALS['wp_get_posts'] = [ 10 ];

			$this->pay( 2 );
			$this->assertArrayNotHasKey( 'post__not_in', Stats::renewals_due_args( 7 ) );

			$this->pay( 3 );
			$this->assertSame( [ 10 ], Stats::renewals_due_args( 7 )['post__not_in'] );
		}

		/**
		 * A recurring subscription without a billing length, and a split payment
		 * after its last instalment, keep the next-payment label.
		 */
		public function test_next_date_label_unchanged_without_billing_length_end(): void {
			$GLOBALS['wp_post_meta'][20] = [ '_subscrpt_payment_type' => 'recurring' ];
			$this->pay( 5 );
			$this->assertSame( 'Next Payment', subscrpt_get_next_date_label( 10, 'Next Payment' ) );

			$this->split_payment();
			$GLOBALS['wp_post_meta'][10]['_subscrpt_split_payment_completed_fired'] = true;
			$this->pay( 3 );
			$this->assertSame( 'Next Payment', subscrpt_get_next_date_label( 10, 'Next Payment' ) );
			$this->assertSame( 'December 9, 2026', subscrpt_format_next_date( 10, 'December 9, 2026' ) );
		}

		/**
		 * Record paid orders against subscription 10: the first is the sign-up, the rest renewals.
		 *
		 * @param int $count Paid orders.
		 */
		private function pay( int $count ): void {
			$GLOBALS['wc_orders'] = [];
			$relations            = [];

			for ( $i = 1; $i <= $count; $i++ ) {
				$GLOBALS['wc_orders'][ 100 + $i ] = new class() {
					/**
					 * Paid.
					 *
					 * @return bool
					 */
					public function is_paid() {
						return true;
					}

					/**
					 * Order status.
					 *
					 * @return string
					 */
					public function get_status() {
						return 'completed';
					}
				};

				$relations[] = (object) [
					'subscription_id' => 10,
					'order_id'        => 100 + $i,
					'type'            => 1 === $i ? 'new' : 'renew',
				];
			}

			$GLOBALS['wpdb'] = new class( $relations ) {
				/**
				 * Table prefix.
				 *
				 * @var string
				 */
				public $prefix = 'wp_';

				/**
				 * Relation rows.
				 *
				 * @var array
				 */
				private $relations;

				/**
				 * Keep the relation rows.
				 *
				 * @param array $relations Relation rows.
				 */
				public function __construct( array $relations ) {
					$this->relations = $relations;
				}

				/**
				 * Pass the query through.
				 *
				 * @param string $query Query.
				 * @param mixed  ...$args Arguments.
				 *
				 * @return string
				 */
				public function prepare( $query, ...$args ) {
					return $query;
				}

				/**
				 * Every relation row of subscription 10.
				 *
				 * @param string $query Query.
				 *
				 * @return array
				 */
				public function get_results( $query ) {
					return $this->relations;
				}
			};
		}
	}
}
