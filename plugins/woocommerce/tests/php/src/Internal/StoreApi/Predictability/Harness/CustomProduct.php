<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

/**
 * A product type a plugin adds, whose class extends WooCommerce's simple product without changing its behavior.
 */
class CustomProduct extends \WC_Product_Simple {

	/**
	 * The product type.
	 *
	 * @var string
	 */
	const TYPE = 'traced_custom';

	/**
	 * The product type.
	 *
	 * @return string
	 */
	public function get_type() {
		return self::TYPE;
	}

	/**
	 * Makes WooCommerce load products of this type with this class, as it does for a class named after the type.
	 */
	public static function register(): void {
		if ( ! class_exists( 'WC_Product_Traced_Custom', false ) ) {
			class_alias( self::class, 'WC_Product_Traced_Custom' );
		}
	}

	/**
	 * Creates a published product of this type.
	 *
	 * @return \WC_Product
	 */
	public static function create(): \WC_Product {
		$product = new self();
		$product->set_props(
			array(
				'name'          => 'Traced custom',
				'regular_price' => 8,
			)
		);
		$product->save();
		return wc_get_product( $product->get_id() );
	}
}
