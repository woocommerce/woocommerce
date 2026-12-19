<?php
/**
 * Tests for the "Collect sales tax" onboarding task.
 *
 * @package WooCommerce\Admin\Tests\Admin\Features\OnboardingTasks\Tasks
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\Features\OnboardingTasks\Tasks;

use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskList;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\Tasks\Tax;
use WC_Unit_Test_Case;

/**
 * Tax task test.
 */
class TaxTest extends WC_Unit_Test_Case {

	/**
	 * @testdox WooCommerce Tax is recommended to stores based in the United States only.
	 */
	public function test_get_automated_support_countries_is_us_only(): void {
		$this->assertSame( array( 'US' ), Tax::get_automated_support_countries() );
	}

	/**
	 * @testdox The task data sent to the "Set up tax" screen lists only the United States for WooCommerce Tax.
	 */
	public function test_additional_data_lists_us_only_for_woocommerce_tax(): void {
		$task = new Tax( new TaskList() );

		$additional_data = $task->get_additional_data();

		$this->assertSame( array( 'US' ), $additional_data['woocommerce_tax_countries'] );
	}
}
