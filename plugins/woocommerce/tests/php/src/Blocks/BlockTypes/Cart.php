<?php
namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use Automattic\WooCommerce\Tests\Blocks\Mocks\CartCheckoutUtilsMock;

/**
 * Tests for the Cart block type
 *
 * @since $VID:$
 */
class Cart extends \WP_UnitTestCase {
	/**
	 * We ensure deep sort works with all sort of arrays.
	 */
	public function test_deep_sort_with_accents() {
		$test_array_1 = array(
			'0',
			'1',
			array( '2', '3' ),
		);
		$test_array_2 = array(
			array( '0', '1' ),
			'2',
			'3',
		);
		$this->assertEquals( $test_array_1, CartCheckoutUtilsMock::deep_sort_test( $test_array_1 ), '' );
		$this->assertEquals( $test_array_2, CartCheckoutUtilsMock::deep_sort_test( $test_array_2 ), '' );
	}

	/**
	 * @testdox The Cart block tells the Interactivity API router to load its page in full.
	 */
	public function test_disables_client_side_navigation(): void {
		wp_interactivity_config( 'core/router', array( 'clientNavigationDisabled' => false ) );

		do_blocks( '<!-- wp:woocommerce/cart /-->' );

		$this->assertTrue( wp_interactivity_config( 'core/router' )['clientNavigationDisabled'] );
	}
}
