<?php

namespace Fixtures\AbilityRules;

use WP_Error;

function error_codes( string $code ): void {
	new \WP_Error( 'woocommerce_ability_product_not_found' );
	new \WP_Error( 'woocommerce_product_not_found' );
	new WP_Error( 'error', 'Message' );
	new \WP_Error( 'ability_invalid_input' );
	new \WP_Error( $code );
	new \Exception( 'woocommerce_product_not_found' );
}

class ErrorHelpers {
	public static function not_found( string $code ): WP_Error {
		return new WP_Error( $code );
	}

	public static function is_taken( string $code ): bool {
		return '' === $code;
	}

	public static function save( \WC_Product $product, string $failure_code ): ?WP_Error {
		return null;
	}

	public function fail( string $message, string $error_code ): WP_Error {
		return new WP_Error( $error_code, $message );
	}

	public function calls( \WC_Product $product ): void {
		self::not_found( 'woocommerce_ability_payment_gateway_not_found' );
		self::not_found( 'woocommerce_payment_gateway_not_found' );
		self::save( $product, 'woocommerce_product_create_failed' );
		$this->fail( 'woocommerce_message_is_not_a_code', 'product_failed' );
		$this->fail( error_code: 'failed', message: 'Message' );
		self::is_taken( 'woocommerce_coupon_code' );
		update_option( 'woocommerce_some_option', 'value' );
	}
}

class ErrorCodeConstants {
	private const NOT_FOUND = 'woocommerce_ability_product_not_found';

	public function build( string $suffix ): void {
		new WP_Error( self::NOT_FOUND );
		new WP_Error( 'woocommerce_' . 'concatenated' );
		new WP_Error( 'woocommerce_ability_' . $suffix );
		new WP_Error( 'woocommerce_' . $suffix );
	}
}

function named_error_codes(): void {
	new WP_Error( message: 'woocommerce_product_message', code: 'woocommerce_ability_product_not_found' );
	new WP_Error( message: 'Message', code: 'woocommerce_product_not_found' );
}

function resource_codes(): void {
	new WP_Error( 'woocommerce_ability_product_term_not_found' );
	new WP_Error( 'woocommerce_product_term_not_found' );
	new WP_Error( 'woocommerce_rest_product_invalid_id' );
	new WP_Error( 'woocommerce_products_not_found' );
	new WP_Error( 'woocommerce_ability_shipping_disabled' );
	new WP_Error( 'woocommerce_ability_invalid_cursor' );
}
