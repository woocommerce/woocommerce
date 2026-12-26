<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\Mocks;

use Automattic\WooCommerce\Blocks\BlockTypes\Checkout;

/**
 * A mock class.
 */
class CheckoutMock extends Checkout {

	/**
	 * Mock the enqueue_data method so we can call it from tests.
	 *
	 * @return void
	 */
	public function mock_enqueue_data() {
		$this->enqueue_data();
	}

	/**
	 * Call the render method so we can test it.
	 *
	 * @param string $content Block content.
	 * @return string
	 */
	public function mock_render( string $content ): string {
		return $this->render( array(), $content, null );
	}
}
