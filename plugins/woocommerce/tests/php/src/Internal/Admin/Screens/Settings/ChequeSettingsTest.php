<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Screens\Settings;

use Automattic\WooCommerce\Internal\Admin\Screens\AdminScreens;
use Automattic\WooCommerce\Internal\Admin\Screens\Settings\ChequeSettings;
use WC_Unit_Test_Case;

/**
 * Tests for the ChequeSettings class.
 */
class ChequeSettingsTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var ChequeSettings
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new ChequeSettings();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		unset( $_GET['p'] );
		wp_set_current_user( 0 );
		remove_all_filters( 'woocommerce_admin_get_feature_config' );
		parent::tearDown();
	}

	/**
	 * @testdox Should preload the cheque gateway endpoint on the cheque settings route.
	 */
	public function test_preloads_cheque_gateway_on_cheque_route(): void {
		$this->enable_admin_screens_flag( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['p'] = '/settings/payments/cheque';

		$this->assertSame(
			array( '/existing', '/wc/v3/payment_gateways/cheque' ),
			$this->sut->handle_preload_paths( array( '/existing' ) )
		);
	}

	/**
	 * @testdox Should not preload the cheque gateway endpoint on other routes.
	 */
	public function test_skips_cheque_gateway_on_other_routes(): void {
		$this->enable_admin_screens_flag( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['p'] = '/settings/payments/bacs';

		$this->assertSame(
			array( '/existing' ),
			$this->sut->handle_preload_paths( array( '/existing' ) )
		);
	}

	/**
	 * @testdox Should not preload the cheque gateway endpoint when the feature flag is off.
	 */
	public function test_skips_cheque_gateway_when_flag_disabled(): void {
		$this->enable_admin_screens_flag( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['p'] = '/settings/payments/cheque';

		$this->assertSame(
			array( '/existing' ),
			$this->sut->handle_preload_paths( array( '/existing' ) )
		);
	}

	/**
	 * Enable or disable the experimental admin screens feature flag.
	 *
	 * @param bool $enabled Whether the flag should be enabled.
	 */
	private function enable_admin_screens_flag( bool $enabled ): void {
		add_filter(
			'woocommerce_admin_get_feature_config',
			static function ( $features ) use ( $enabled ) {
				$features[ AdminScreens::FEATURE_FLAG ] = $enabled;
				return $features;
			}
		);
	}
}
