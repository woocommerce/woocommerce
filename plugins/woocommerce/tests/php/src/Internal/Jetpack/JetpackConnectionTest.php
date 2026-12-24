<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Jetpack;

use Automattic\WooCommerce\Internal\Jetpack\JetpackConnection;
use Automattic\WooCommerce\Tests\Helpers\JetpackConnectionManagerTrait;
use WC_Unit_Test_Case;

/**
 * Tests for the JetpackConnection class.
 */
class JetpackConnectionTest extends WC_Unit_Test_Case {
	use JetpackConnectionManagerTrait;

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		try {
			$this->reset_jetpack_connection_manager();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Should force registration of an unconnected site only when asked to.
	 *
	 * @testWith [[true], true]
	 *           [[], false]
	 *
	 * @param array $force_arg The force argument, or none to use the default.
	 * @param bool  $expected  Whether registration should be forced.
	 */
	public function test_get_authorization_url_forces_registration_only_when_asked( array $force_arg, bool $expected ): void {
		$calls = $this->use_recording_jetpack_connection_manager();

		JetpackConnection::get_authorization_url( 'https://example.com/wp-admin/', 'woocommerce-core-profiler', ...$force_arg );

		$this->assertSame( array( array( true, $expected ) ), $calls->getArrayCopy(), 'Registration should be attempted once with the expected force flag.' );
	}

	/**
	 * @testdox Should not attempt registration when the site is already connected.
	 */
	public function test_get_authorization_url_skips_registration_when_connected(): void {
		$calls = $this->use_recording_jetpack_connection_manager( true );

		JetpackConnection::get_authorization_url( 'https://example.com/wp-admin/', '', true );

		$this->assertSame( array(), $calls->getArrayCopy(), 'A connected site should not register again.' );
	}
}
