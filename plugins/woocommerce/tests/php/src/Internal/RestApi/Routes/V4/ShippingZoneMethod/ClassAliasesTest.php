<?php
declare(strict_types=1);

namespace Automattic\WooCommerce\Tests\Internal\RestApi\Routes\V4\ShippingZoneMethod;

use Automattic\WooCommerce\Internal\Shipping\ShippingZoneMethodService;
use WC_Unit_Test_Case;

/**
 * Tests for the shim that keeps the v4 ShippingZoneMethodService FQCN working.
 */
class ClassAliasesTest extends WC_Unit_Test_Case {

	private const OLD_SERVICE = 'Automattic\WooCommerce\Internal\RestApi\Routes\V4\ShippingZoneMethod\ShippingZoneMethodService';

	/**
	 * @testdox The old ShippingZoneMethodService FQCN autoloads and aliases the relocated class.
	 */
	public function test_old_service_name_aliases_new_class(): void {
		$this->assertTrue( class_exists( self::OLD_SERVICE ), 'The old ShippingZoneMethodService FQCN should still autoload via its shim' );

		$this->assertSame( ShippingZoneMethodService::class, ( new \ReflectionClass( self::OLD_SERVICE ) )->getName(), 'The old FQCN should be an alias of the relocated class, not a subclass' );
	}
}
