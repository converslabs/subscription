<?php
/**
 * Tests for the My Account subscription title and the admin list columns.
 *
 * @package SpringDevs\Subscription
 */

namespace {
	if ( ! function_exists( 'get_query_var' ) ) {
		function get_query_var( $key, $default = '' ) {
			return $GLOBALS['wp_query_vars'][ $key ] ?? $default;
		}
	}

	if ( ! function_exists( 'current_user_can' ) ) {
		function current_user_can( $capability, ...$args ) {
			return in_array( $capability, $GLOBALS['test_user_caps'] ?? [], true );
		}
	}
}

namespace SpringDevs\Subscription\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use SpringDevs\Subscription\Admin\Subscriptions;
	use SpringDevs\Subscription\Frontend\MyAccount;

	/**
	 * The title only ever shows a subscription number, and the list columns only
	 * ever print customer details for store managers.
	 */
	class AccountTitleAndListColumnsTest extends TestCase {

		/**
		 * No query vars, no capabilities.
		 */
		protected function setUp(): void {
			$GLOBALS['wp_query_vars']  = [];
			$GLOBALS['test_user_caps'] = [];
		}

		/**
		 * The My Account handler, without the hooks its constructor registers.
		 */
		private function account(): MyAccount {
			$account  = ( new \ReflectionClass( MyAccount::class ) )->newInstanceWithoutConstructor();
			$endpoint = new \ReflectionProperty( MyAccount::class, 'view_subscriptions_endpoint' );
			$endpoint->setAccessible( true );
			$endpoint->setValue( $account, 'subscription' );

			return $account;
		}

		public function test_the_title_shows_the_subscription_number() {
			$GLOBALS['wp_query_vars']['subscription'] = '123';

			$this->assertSame( 'Subscription #123', $this->account()->change_single_subscription_title( '' ) );
		}

		public function test_markup_in_the_query_var_never_reaches_the_title() {
			$GLOBALS['wp_query_vars']['subscription'] = 'AAA<svg data-x=foo(1);>CCC';

			$title = $this->account()->change_single_subscription_title( '' );

			$this->assertSame( 'Subscription #0', $title );
			$this->assertStringNotContainsString( '<', $title );
		}

		public function test_the_customer_column_prints_nothing_without_manage_woocommerce() {
			$GLOBALS['test_user_caps'] = [ 'edit_posts' ];
			$list                      = ( new \ReflectionClass( Subscriptions::class ) )->newInstanceWithoutConstructor();

			ob_start();
			$list->add_custom_columns_data( 'subscrpt_customer', 15 );

			$this->assertSame( '', ob_get_clean() );
		}
	}
}
