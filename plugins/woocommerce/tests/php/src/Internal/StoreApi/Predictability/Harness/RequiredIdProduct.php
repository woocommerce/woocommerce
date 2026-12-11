<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

/**
 * A product class whose constructor needs the product, as WC_Product_Factory always passes it: the product-class check
 * reads it among WooCommerce's classes in its tests.
 */
class RequiredIdProduct extends \WC_Product_Simple {

	/**
	 * Constructor.
	 *
	 * @param int|\WC_Product|object $product Product ID, product or post object.
	 */
	public function __construct( $product ) { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- It makes the product a required argument.
		parent::__construct( $product );
	}

	/**
	 * The product type.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'traced_required_id';
	}
}
