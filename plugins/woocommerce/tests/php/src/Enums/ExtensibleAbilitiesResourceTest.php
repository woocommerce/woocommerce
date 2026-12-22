<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Enums;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use ReflectionClass;
use WC_Unit_Test_Case;

/**
 * Tests for the ExtensibleAbilitiesResource enum.
 */
class ExtensibleAbilitiesResourceTest extends WC_Unit_Test_Case {

	/**
	 * @testdox get_all() returns the value of every constant, so a new resource cannot be left out.
	 */
	public function test_get_all_returns_every_constant(): void {
		$constants = array_values( ( new ReflectionClass( ExtensibleAbilitiesResource::class ) )->getConstants() );

		$this->assertEqualsCanonicalizing( $constants, ExtensibleAbilitiesResource::get_all() );
	}
}
