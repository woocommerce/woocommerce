<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\Features\OnboardingTasks\Tasks;

use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskList;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\Tasks\Tax;
use WC_Tax;
use WC_Unit_Test_Case;

/**
 * Tests when the tax setup task is complete.
 */
class TaxTest extends WC_Unit_Test_Case {

	/**
	 * A new task each time, because it remembers its completion.
	 *
	 * @return bool
	 */
	private function is_complete(): bool {
		return ( new Tax( new TaskList( array( 'id' => 'setup' ) ) ) )->is_complete();
	}

	/**
	 * @testdox Should be complete only when the no sales tax option is on.
	 * @testWith [true, true]
	 *           ["1", true]
	 *           ["yes", true]
	 *           ["no", false]
	 *           ["", false]
	 *           [null, false]
	 *
	 * @param mixed $value       Option value, or null to leave the option out.
	 * @param bool  $is_complete Expected completion.
	 */
	public function test_no_sales_tax_option( $value, bool $is_complete ): void {
		delete_option( 'woocommerce_no_sales_tax' );
		if ( null !== $value ) {
			update_option( 'woocommerce_no_sales_tax', $value );
		}

		$this->assertSame( $is_complete, $this->is_complete() );
	}

	/**
	 * @testdox Should stay complete with a tax rate when the no sales tax option is off.
	 */
	public function test_tax_rate_completes_task_when_option_is_off(): void {
		update_option( 'woocommerce_no_sales_tax', 'no' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'US',
				'tax_rate'         => '10.0000',
				'tax_rate_name'    => 'Tax',
			)
		);

		$this->assertTrue( $this->is_complete() );
	}
}
