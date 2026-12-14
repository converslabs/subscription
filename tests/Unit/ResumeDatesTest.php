<?php
/**
 * Tests for the dates kept when a subscription becomes active again.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SpringDevs\Subscription\Illuminate\Order;

/**
 * Resuming a pending cancellation keeps the dates it already has.
 */
class ResumeDatesTest extends TestCase {

	/**
	 * Subscription id used throughout.
	 */
	const SUB_ID = 41;

	/**
	 * Hooks registered before this test, put back afterwards.
	 *
	 * @var array
	 */
	private $hooks = [];

	/**
	 * No meta recorded yet.
	 */
	protected function setUp(): void {
		$GLOBALS['wp_post_meta'] = [];
		$this->hooks             = $GLOBALS['wp_hooks_registry'];
	}

	/**
	 * Drop the hooks Order registered, so later tests do not run them.
	 */
	protected function tearDown(): void {
		$GLOBALS['wp_hooks_registry'] = $this->hooks;
	}

	/**
	 * Dates are left as they are, even once the period has passed.
	 */
	public function test_resume_from_pending_cancellation_keeps_the_dates(): void {
		$start = time() - 40 * 86400;
		$next  = time() - 10 * 86400;
		update_post_meta( self::SUB_ID, '_subscrpt_start_date', $start );
		update_post_meta( self::SUB_ID, '_subscrpt_next_date', $next );

		( new Order() )->generate_dates_for_subscription( self::SUB_ID, 'pe_cancelled' );

		$this->assertSame( $start, get_post_meta( self::SUB_ID, '_subscrpt_start_date', true ) );
		$this->assertSame( $next, get_post_meta( self::SUB_ID, '_subscrpt_next_date', true ) );
	}

	/**
	 * Date generation listens for the previous status.
	 */
	public function test_listener_accepts_the_previous_status(): void {
		$order = new Order();

		$this->assertContains(
			[ [ $order, 'generate_dates_for_subscription' ], 2 ],
			$GLOBALS['wp_hooks_registry']['subscrpt_subscription_activated'][10]
		);
	}
}
