<?php
/**
 * Tests for the plan an add-to-cart request lands on.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SpringDevs\Subscription\Frontend\PlanCheckout;
use SpringDevs\Subscription\Illuminate\Plans\PlanRepository;

/**
 * A request names its plan with `subscrpt_plan_id`. A plan id that is not one
 * of the product's is handled like a request that names none.
 */
class PlanRequestFallbackTest extends TestCase {

	/**
	 * Product 50 offers plans 7 and 8; product 60 has no plans.
	 */
	protected function setUp(): void {
		$_REQUEST                     = [];
		$GLOBALS['wp_post_meta']      = [];
		$GLOBALS['wp_filter_returns'] = [];
		$GLOBALS['wp_object_cache']   = [
			PlanRepository::CACHE_GROUP => [
				'product_50' => [ $this->row( 7, '30' ), $this->row( 8, '25' ) ],
				'product_60' => [],
			],
		];
	}

	/**
	 * Leave no request behind.
	 */
	protected function tearDown(): void {
		$_REQUEST                   = [];
		$GLOBALS['wp_object_cache'] = [];
	}

	/**
	 * A resolved monthly plan row.
	 *
	 * @param int    $plan_id Plan (term) id.
	 * @param string $price   Regular price.
	 */
	private function row( int $plan_id, string $price ): array {
		return [
			'plan_group_id'     => 1,
			'group_type'        => 2,
			'group_title'       => 'Monthly',
			'group_data'        => [],
			'plan_id'           => $plan_id,
			'plan_title'        => 'Plan ' . $plan_id,
			'billing_interval'  => 3,
			'billing_frequency' => 1,
			'vid'               => 0,
			'relation_data'     => [ 'regular_price' => $price ],
			'plan_data'         => [],
			'free_trial'        => 0,
			'signup_fee'        => 0,
		];
	}

	/**
	 * Add a product to the cart with the request's plan id.
	 *
	 * @param int      $product_id Product.
	 * @param int|null $plan_id    Plan id sent, or null for none.
	 */
	private function add( int $product_id, ?int $plan_id = null ): array {
		if ( null !== $plan_id ) {
			$_REQUEST['subscrpt_plan_id'] = (string) $plan_id;
		}

		return ( new PlanCheckout() )->add_plan_to_cart( [], $product_id );
	}

	public function test_a_plan_id_that_is_not_the_products_lands_on_the_first_plan() {
		$item = $this->add( 50, 999999 );

		$this->assertSame( 7, $item['subscrpt_plan_id'] ?? null );
		$this->assertSame( 30.0, $item['subscrpt_plan_price'] ?? null );
		$this->assertSame( 7, PlanCheckout::resolve_request_plan_id( 50 ) );
	}

	public function test_a_plan_id_that_is_not_the_products_is_one_time_when_one_time_is_enabled() {
		$GLOBALS['wp_post_meta'][50]['_subscrpt_one_time_enabled'] = 'yes';

		$this->assertSame( [], $this->add( 50, 999999 ) );
		$this->assertSame( 0, PlanCheckout::resolve_request_plan_id( 50 ) );
	}

	public function test_a_plan_the_product_offers_is_chosen() {
		$item = $this->add( 50, 8 );

		$this->assertSame( 8, $item['subscrpt_plan_id'] ?? null );
		$this->assertSame( 25.0, $item['subscrpt_plan_price'] ?? null );
		$this->assertSame( 8, PlanCheckout::resolve_request_plan_id( 50 ) );
	}

	public function test_a_request_without_a_plan_lands_on_the_first_plan() {
		$this->assertSame( 7, $this->add( 50 )['subscrpt_plan_id'] ?? null );
	}

	public function test_a_product_without_plans_is_untouched() {
		$this->assertSame( [], $this->add( 60, 7 ) );
	}
}
