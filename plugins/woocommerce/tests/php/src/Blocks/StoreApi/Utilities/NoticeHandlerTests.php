<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\NoticeHandler;

/**
 * NoticeHandler unit tests.
 */
class NoticeHandlerTests extends \WC_Unit_Test_Case {

	/**
	 * Test convert_notices_to_exceptions.
	 */
	public function test_convert_notices_to_exceptions() {
		$this->expectException( RouteException::class );
		$this->expectExceptionMessage( 'This is an error message with Some HTML in it.' );
		wc_add_notice( '<strong>This is an error message with <a href="#">Some HTML in it</a>.', 'error' );
		$errors = NoticeHandler::convert_notices_to_exceptions( 'test_error' );
	}

	/**
	 * Test convert_notices_to_wp_errors.
	 */
	public function test_convert_notices_to_wp_errors() {
		wc_add_notice( '<strong>This is an error message with <a href="#">Some HTML in it</a>.', 'error' );
		$errors = NoticeHandler::convert_notices_to_wp_errors( 'test_error' );
		$this->assertTrue( is_wp_error( $errors ) );
		$this->assertEquals( 1, count( $errors->get_error_codes() ) );
		$this->assertEquals( 'This is an error message with Some HTML in it.', $errors->get_error_message() );
		$this->assertEquals( 'test_error', $errors->get_error_code() );
	}

	/**
	 * @testdox Error notices queued before the cart loads are not converted, and notices added after it are.
	 */
	public function test_convert_skips_notices_queued_before_the_cart_loads(): void {
		wc_add_notice( 'Earlier error.', 'error' );
		$this->start_request_before_cart_loads();

		try {
			do_action( 'woocommerce_load_cart_from_session' );
			wc_add_notice( 'Earlier error.', 'error' );
			wc_add_notice( 'New error.', 'error' );

			$errors = NoticeHandler::convert_notices_to_wp_errors( 'test_error' );
		} finally {
			NoticeHandler::stop_ignoring_earlier_notices();
		}

		$this->assertSame( array( 'Earlier error.', 'New error.' ), $errors->get_error_messages( 'test_error' ), 'Only the notices added after the cart loaded should be converted.' );
		$this->assertSame( 3, wc_notice_count( 'error' ), 'Converting to WP_Error should leave the queue alone.' );
	}

	/**
	 * @testdox No exception is thrown for an error notice queued before the cart loads.
	 */
	public function test_convert_notices_to_exceptions_skips_notices_queued_before_the_cart_loads(): void {
		wc_add_notice( 'Earlier error.', 'error' );
		$this->start_request_before_cart_loads();

		try {
			do_action( 'woocommerce_load_cart_from_session' );
			NoticeHandler::convert_notices_to_exceptions( 'test_error' );
		} finally {
			NoticeHandler::stop_ignoring_earlier_notices();
		}

		$this->assertSame( 0, wc_notice_count( 'error' ), 'Converting to exceptions should still clear the queue.' );
	}

	/**
	 * @testdox Error notices are converted again once the request ends.
	 */
	public function test_notices_are_converted_again_after_the_request_ends(): void {
		wc_add_notice( 'Earlier error.', 'error' );
		$this->start_request_before_cart_loads();
		do_action( 'woocommerce_load_cart_from_session' );
		NoticeHandler::stop_ignoring_earlier_notices();

		$errors = NoticeHandler::convert_notices_to_wp_errors( 'test_error' );

		$this->assertSame( array( 'Earlier error.' ), $errors->get_error_messages( 'test_error' ) );
	}

	/**
	 * @testdox All error notices are converted when the cart loaded before the request started.
	 */
	public function test_notices_are_converted_when_the_cart_loaded_before_the_request(): void {
		wc_add_notice( 'Error from loading the cart early.', 'error' );
		do_action( 'woocommerce_load_cart_from_session' );
		NoticeHandler::start_ignoring_earlier_notices();

		try {
			$errors = NoticeHandler::convert_notices_to_wp_errors( 'test_error' );
		} finally {
			NoticeHandler::stop_ignoring_earlier_notices();
		}

		$this->assertSame( array( 'Error from loading the cart early.' ), $errors->get_error_messages( 'test_error' ) );
	}

	/**
	 * @testdox A nested request, such as a batch sub-request, keeps the notices recorded for the outer request.
	 */
	public function test_nested_request_keeps_the_outer_record(): void {
		wc_add_notice( 'Earlier error.', 'error' );
		$this->start_request_before_cart_loads();

		try {
			NoticeHandler::start_ignoring_earlier_notices();
			do_action( 'woocommerce_load_cart_from_session' );
			NoticeHandler::stop_ignoring_earlier_notices();

			NoticeHandler::start_ignoring_earlier_notices();
			$errors = NoticeHandler::convert_notices_to_wp_errors( 'test_error' );
			NoticeHandler::stop_ignoring_earlier_notices();
		} finally {
			NoticeHandler::stop_ignoring_earlier_notices();
		}

		$this->assertFalse( $errors->has_errors(), 'A later sub-request should still skip the earlier notice.' );
	}

	/**
	 * @testdox Hidden earlier notices are out of the queue until they are shown again.
	 */
	public function test_hide_and_show_earlier_notices(): void {
		wc_add_notice( 'Earlier error.', 'error' );
		$this->start_request_before_cart_loads();

		try {
			do_action( 'woocommerce_load_cart_from_session' );
			NoticeHandler::hide_earlier_notices();
			$hidden = wc_has_notice( 'Earlier error.', 'error' );
			wc_add_notice( 'New error.', 'error' );
			NoticeHandler::show_earlier_notices();
			$errors = NoticeHandler::convert_notices_to_wp_errors( 'test_error' );
		} finally {
			NoticeHandler::stop_ignoring_earlier_notices();
		}

		$this->assertFalse( $hidden, 'The earlier notice should be out of the queue while hidden.' );
		$this->assertSame( array( 'Earlier error.', 'New error.' ), wp_list_pluck( wc_get_notices( 'error' ), 'notice' ), 'The earlier notice should be back in front of the queue.' );
		$this->assertSame( array( 'New error.' ), $errors->get_error_messages( 'test_error' ), 'The earlier notice should still be skipped once shown.' );
	}

	/**
	 * @testdox An error notice added after the queue is cleared is converted, even if its text matches an earlier notice.
	 */
	public function test_notice_added_after_the_queue_is_cleared_is_converted(): void {
		wc_add_notice( 'Card declined.', 'error' );
		$this->start_request_before_cart_loads();

		try {
			do_action( 'woocommerce_load_cart_from_session' );
			NoticeHandler::convert_notices_to_exceptions( 'test_error' );
			wc_add_notice( 'Card declined.', 'error' );

			$this->expectException( RouteException::class );
			$this->expectExceptionMessage( 'Card declined.' );
			NoticeHandler::convert_notices_to_exceptions( 'test_error' );
		} finally {
			NoticeHandler::stop_ignoring_earlier_notices();
		}
	}

	/**
	 * Start a Store API request before the cart loads from the session, as happens in a real request.
	 */
	private function start_request_before_cart_loads(): void {
		unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] );
		NoticeHandler::start_ignoring_earlier_notices();
	}
}
