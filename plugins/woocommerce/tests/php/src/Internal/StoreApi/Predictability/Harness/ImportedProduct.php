<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\Products\BaseProduct as TracedBase;

/**
 * A product class that extends another through an imported name: the product-class check reads it among WooCommerce's
 * classes in its tests.
 */
class ImportedProduct extends TracedBase {

	/**
	 * The product type.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'traced_imported';
	}
}
