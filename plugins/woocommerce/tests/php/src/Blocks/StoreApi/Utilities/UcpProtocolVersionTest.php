<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Utilities\Ucp\ProtocolVersion;

/**
 * Tests for the UCP ProtocolVersion class.
 */
class UcpProtocolVersionTest extends \WC_Unit_Test_Case {
	/**
	 * @testdox Each version names the specification page it publishes for a capability.
	 *
	 * @testWith ["2026-04-08", "dev.ucp.shopping.cart",     "https://ucp.dev/2026-04-08/specification/cart"]
	 *           ["2026-04-08", "dev.ucp.shopping.discount", "https://ucp.dev/2026-04-08/specification/discount"]
	 *           ["2026-04-08", "dev.ucp.shopping.fulfillment", "https://ucp.dev/2026-04-08/specification/fulfillment"]
	 *           ["2026-08-25", "dev.ucp.shopping.cart",     "https://ucp.dev/2026-08-25/specification/shopping/cart"]
	 *           ["2026-08-25", "dev.ucp.shopping.checkout", "https://ucp.dev/2026-08-25/specification/shopping/checkout"]
	 *           ["2026-08-25", "dev.ucp.shopping.discount", "https://ucp.dev/2026-08-25/specification/shopping/extensions/discount"]
	 *           ["2026-08-25", "dev.ucp.shopping.fulfillment", "https://ucp.dev/2026-08-25/specification/shopping/extensions/fulfillment"]
	 *
	 * @param string $version    Version date.
	 * @param string $capability Capability name.
	 * @param string $expected   Expected address.
	 */
	public function test_spec_url_follows_the_version( string $version, string $capability, string $expected ): void {
		$this->assertSame( $expected, ( new ProtocolVersion( $version ) )->spec_url( $capability ) );
	}
}
