<?php
/**
 * Tests for the free-trial note on a legacy (non-plan) product's price.
 *
 * @package SpringDevs\Subscription
 */

namespace SpringDevs\Subscription\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SpringDevs\Subscription\Admin\Product as AdminProduct;
use SpringDevs\Subscription\Frontend\Product as FrontendProduct;
use SpringDevs\Subscription\Utils\SubscriptionProduct;

/**
 * A legacy subscription product, enabled and with a trial the customer can use.
 *
 * Stands in for the checks that need a customer and a database.
 */
class LegacyTrialProduct extends SubscriptionProduct {

	/**
	 * Always a subscription.
	 */
	public function is_enabled(): bool {
		return true;
	}

	/**
	 * A trial whenever one is set.
	 */
	public function has_trial(): bool {
		return $this->get_trial_timing_per() > 0;
	}
}

/**
 * Frontend\Product::change_price_html() and Admin\Product::change_price_html().
 */
class LegacyTrialNoteTest extends TestCase {

	/**
	 * German, as a translation file would supply it.
	 */
	private const GERMAN = [
		'+ %s free trial!' => '+ %s kostenlos testen!',
		'%s day'           => [ '%s Tag', '%s Tage' ],
		'%s week'          => [ '%s Woche', '%s Wochen' ],
	];

	/**
	 * Start every test in English, with the stand-in product wrapper.
	 */
	protected function setUp(): void {
		$GLOBALS['test_translations'] = [];
		$GLOBALS['wp_hooks_registry'] = [];

		add_filter(
			'_subscrpt_product_data_class',
			static function () {
				return LegacyTrialProduct::class;
			}
		);
	}

	/**
	 * Leave nothing behind for the next test class.
	 */
	protected function tearDown(): void {
		$GLOBALS['test_translations'] = [];
		$GLOBALS['wp_hooks_registry'] = [];
	}

	/**
	 * A legacy subscription product with a trial.
	 *
	 * @param int    $count Trial length.
	 * @param string $unit  Stored trial unit.
	 */
	private function product( int $count, string $unit ): \WC_Product {
		return new \WC_Product(
			7,
			'Legacy',
			[
				'meta' => [
					'_subscrpt_enabled'             => 'yes',
					'_subscrpt_timing_option'       => 'months',
					'_subscrpt_trial_timing_per'    => $count,
					'_subscrpt_trial_timing_option' => $unit,
				],
			]
		);
	}

	/**
	 * The storefront note in English reads the count and unit.
	 */
	public function test_storefront_note_in_english() {
		$html = ( new FrontendProduct() )->change_price_html( '$10', $this->product( 7, 'days' ) );

		$this->assertStringContainsString( '<small> + 7 days free trial!</small>', $html );
		$this->assertStringNotContainsString( 'Get', $html );
	}

	/**
	 * A one-unit trial reads the singular.
	 */
	public function test_storefront_note_singular() {
		$html = ( new FrontendProduct() )->change_price_html( '$10', $this->product( 1, 'weeks' ) );

		$this->assertStringContainsString( '+ 1 week free trial!', $html );
	}

	/**
	 * A German site reads the whole note in German.
	 */
	public function test_storefront_note_in_german() {
		$GLOBALS['test_translations'] = self::GERMAN;

		$html = ( new FrontendProduct() )->change_price_html( '10 €', $this->product( 7, 'days' ) );

		$this->assertStringContainsString( '<small> + 7 Tage kostenlos testen!</small>', $html );
		$this->assertStringNotContainsString( 'free trial', $html );
	}

	/**
	 * No trial, no note.
	 */
	public function test_storefront_without_trial() {
		$html = ( new FrontendProduct() )->change_price_html( '$10', $this->product( 0, 'days' ) );

		$this->assertStringNotContainsString( 'free trial', $html );
	}

	/**
	 * The admin product list note in English.
	 */
	public function test_admin_note_in_english() {
		$html = ( new AdminProduct() )->change_price_html( '$10', $this->product( 14, 'day' ) );

		$this->assertStringEndsWith( '<br/> + 14 days free trial!', $html );
	}

	/**
	 * The admin product list note in German.
	 */
	public function test_admin_note_in_german() {
		$GLOBALS['test_translations'] = self::GERMAN;

		$html = ( new AdminProduct() )->change_price_html( '10 €', $this->product( 1, 'week' ) );

		$this->assertStringEndsWith( '<br/> + 1 Woche kostenlos testen!', $html );
	}
}
