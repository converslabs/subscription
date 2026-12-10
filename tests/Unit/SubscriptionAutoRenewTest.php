<?php
/**
 * Tests for reading a subscription's auto-renewal flag.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * No checkout writes `_subscrpt_auto_renew`; only the customer's My Account
 * toggle does. A subscription nobody toggled must follow the store's renewal
 * process, and a saved 0 must keep it off.
 */
class SubscriptionAutoRenewTest extends TestCase {

	/**
	 * Start with no meta or options.
	 */
	protected function setUp(): void {
		$GLOBALS['wp_post_meta'] = [];
		$GLOBALS['wp_options']   = [];
	}

	/**
	 * A flag never written follows automatic renewal.
	 */
	public function test_missing_flag_follows_automatic_renewal(): void {
		$GLOBALS['wp_options']['wp_subscription_renewal_process'] = 'auto';

		$this->assertTrue( subscrpt_is_subscription_auto_renew( 10 ) );
	}

	/**
	 * A flag never written follows manual renewal.
	 */
	public function test_missing_flag_follows_manual_renewal(): void {
		$GLOBALS['wp_options']['wp_subscription_renewal_process'] = 'manual';

		$this->assertFalse( subscrpt_is_subscription_auto_renew( 10 ) );
	}

	/**
	 * The customer turning auto renewal off wins over the store setting.
	 */
	public function test_saved_zero_stays_off(): void {
		$GLOBALS['wp_options']['wp_subscription_renewal_process'] = 'auto';
		$GLOBALS['wp_post_meta'][10]['_subscrpt_auto_renew']      = '0';

		$this->assertFalse( subscrpt_is_subscription_auto_renew( 10 ) );
	}

	/**
	 * The customer turning auto renewal on is on.
	 */
	public function test_saved_one_is_on(): void {
		$GLOBALS['wp_post_meta'][10]['_subscrpt_auto_renew'] = '1';

		$this->assertTrue( subscrpt_is_subscription_auto_renew( 10 ) );
	}
}
