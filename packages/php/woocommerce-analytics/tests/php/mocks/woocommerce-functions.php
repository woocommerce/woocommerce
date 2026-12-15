<?php
/**
 * WooCommerce function mocks for testing.
 *
 * @package automattic/woocommerce-analytics
 */

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid

/**
 * Global variable to store mock order for testing.
 *
 * @var mixed
 */
global $wc_get_order_mock_return;
$wc_get_order_mock_return = false;

/**
 * Global variable to track wc_get_order calls.
 *
 * @var array
 */
global $wc_get_order_calls;
$wc_get_order_calls = array();

/**
 * Whether is_order_received_page() reports the order received page.
 *
 * @var bool
 */
global $wc_is_order_received_page;
$wc_is_order_received_page = false;

if ( ! defined( 'WC_ROUNDING_PRECISION' ) ) {
	define( 'WC_ROUNDING_PRECISION', 6 );
}

if ( ! function_exists( 'wc_get_order' ) ) {
	/**
	 * Mock wc_get_order function.
	 *
	 * @param mixed $the_order Post object or post ID of the order.
	 * @return mixed The mocked return value.
	 */
	function wc_get_order( $the_order = false ) {
		global $wc_get_order_mock_return, $wc_get_order_calls;
		$wc_get_order_calls[] = $the_order;
		return $wc_get_order_mock_return;
	}
}

/**
 * Orders wc_get_orders() returns.
 *
 * @var array
 */
global $wc_get_orders_mock_return;
$wc_get_orders_mock_return = array();

/**
 * Arguments of each wc_get_orders() call, under `args`.
 *
 * @var array
 */
global $wc_get_orders_calls;
$wc_get_orders_calls = array();

if ( ! function_exists( 'wc_get_orders' ) ) {
	/**
	 * Mock wc_get_orders function.
	 *
	 * @param array $args Query arguments.
	 * @return array The mocked orders.
	 */
	function wc_get_orders( $args = array() ) {
		global $wc_get_orders_mock_return, $wc_get_orders_calls;
		$wc_get_orders_calls[] = array( 'args' => $args );
		return $wc_get_orders_mock_return;
	}
}

if ( ! function_exists( 'wc_get_order_statuses' ) ) {
	/**
	 * Mock wc_get_order_statuses function: WooCommerce's default statuses, without trash.
	 *
	 * @return array
	 */
	function wc_get_order_statuses() {
		return array(
			'wc-pending'    => 'Pending payment',
			'wc-processing' => 'Processing',
			'wc-on-hold'    => 'On hold',
			'wc-completed'  => 'Completed',
			'wc-cancelled'  => 'Cancelled',
			'wc-refunded'   => 'Refunded',
			'wc-failed'     => 'Failed',
		);
	}
}

/**
 * Products wc_get_product() returns, by id.
 *
 * @var object[]
 */
global $wc_products_mock;
$wc_products_mock = array();

if ( ! function_exists( 'wc_get_product' ) ) {
	/**
	 * Mock wc_get_product function.
	 *
	 * @param mixed $the_product Product id or object.
	 * @return object|null The product in the `$wc_products_mock` global, or none.
	 */
	function wc_get_product( $the_product = false ) {
		global $wc_products_mock;
		return is_numeric( $the_product ) ? ( $wc_products_mock[ (int) $the_product ] ?? null ) : null;
	}
}

if ( ! function_exists( 'WC' ) ) {
	/**
	 * Mock WC function.
	 *
	 * @return object Mock WooCommerce object.
	 */
	function WC() {
		global $wc_cart_mock;
		$wc       = new class() {
			/**
			 * Session property.
			 *
			 * @var object|null
			 */
			public $session = null;

			/**
			 * Cart property, set from the `$wc_cart_mock` global.
			 *
			 * @var object|null
			 */
			public $cart = null;
		};
		$wc->cart = $wc_cart_mock ?? null;
		return $wc;
	}
}

if ( ! function_exists( 'wc_get_page_id' ) ) {
	/**
	 * Mock wc_get_page_id function.
	 *
	 * @param string $page Page slug.
	 * @return int Always -1, no page is set up.
	 */
	function wc_get_page_id( $page ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		return -1;
	}
}

if ( ! function_exists( 'wc_post_content_has_shortcode' ) ) {
	/**
	 * Mock wc_post_content_has_shortcode function, same as WooCommerce's.
	 *
	 * @param string $tag Shortcode tag.
	 * @return bool Whether the global post's content has the shortcode.
	 */
	function wc_post_content_has_shortcode( $tag = '' ) {
		global $post;
		return is_singular() && $post instanceof WP_Post && has_shortcode( $post->post_content, $tag );
	}
}

if ( ! function_exists( 'is_cart' ) ) {
	/**
	 * Mock is_cart function.
	 *
	 * @return bool Always false; tests exercise generic front-end pages.
	 */
	function is_cart() {
		return false;
	}
}

if ( ! function_exists( 'is_order_received_page' ) ) {
	/**
	 * Mock is_order_received_page function.
	 *
	 * @return bool The `$wc_is_order_received_page` global.
	 */
	function is_order_received_page() {
		global $wc_is_order_received_page;
		return (bool) $wc_is_order_received_page;
	}
}

if ( ! function_exists( 'is_checkout_pay_page' ) ) {
	/**
	 * Mock is_checkout_pay_page function.
	 *
	 * @return bool The `$wc_is_checkout_pay_page` global.
	 */
	function is_checkout_pay_page() {
		global $wc_is_checkout_pay_page;
		return (bool) $wc_is_checkout_pay_page;
	}
}

if ( ! function_exists( 'wc_float_to_string' ) ) {
	/**
	 * Mock wc_float_to_string function, same as WooCommerce's.
	 *
	 * @param mixed $float Value to format.
	 * @return mixed A float as a string with a `.` decimal separator; anything else unchanged.
	 */
	function wc_float_to_string( $float ) {
		if ( ! is_float( $float ) ) {
			return $float;
		}
		$locale = localeconv();
		return str_replace( $locale['decimal_point'], '.', strval( $float ) );
	}
}

if ( ! function_exists( 'is_account_page' ) ) {
	/**
	 * Mock is_account_page function.
	 *
	 * @return bool Always false; tests exercise generic front-end pages.
	 */
	function is_account_page() {
		return false;
	}
}

/**
 * Whether is_shop() reports the shop page.
 *
 * @var bool
 */
global $wc_is_shop;
$wc_is_shop = false;

if ( ! function_exists( 'is_shop' ) ) {
	/**
	 * Mock is_shop function.
	 *
	 * @return bool The `$wc_is_shop` global.
	 */
	function is_shop() {
		global $wc_is_shop;
		return (bool) $wc_is_shop;
	}
}

/**
 * Whether is_product() reports a single product page.
 *
 * @var bool
 */
global $wc_is_product;
$wc_is_product = false;

if ( ! function_exists( 'is_product' ) ) {
	/**
	 * Mock is_product function.
	 *
	 * @return bool The `$wc_is_product` global.
	 */
	function is_product() {
		global $wc_is_product;
		return (bool) $wc_is_product;
	}
}
