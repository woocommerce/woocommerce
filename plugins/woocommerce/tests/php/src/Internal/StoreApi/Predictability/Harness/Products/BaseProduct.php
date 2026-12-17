<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\Products;

/**
 * An abstract product class, as a base for product types: the product-class check reads it among WooCommerce's
 * classes in its tests.
 */
abstract class BaseProduct extends \WC_Product_Simple {
}
