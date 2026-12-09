<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Screens\Settings;

use Automattic\WooCommerce\Internal\Admin\Screens\Settings\SettingsScreen;
use WC_Unit_Test_Case;

/**
 * Tests for the SettingsScreen class.
 */
class SettingsScreenTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var SettingsScreen
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new SettingsScreen();
		add_action( 'admin_notices', '__return_null' );
		add_action( 'all_admin_notices', '__return_null' );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		unset( $_GET['page'], $_GET['p'] );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * @testdox Should remove admin notices on the settings screen.
	 */
	public function test_removes_admin_notices_on_the_screen(): void {
		$_GET['page'] = 'wc-settings-screen-wp-admin';

		$this->sut->handle_in_admin_header();

		$this->assertFalse( has_action( 'admin_notices' ), 'admin_notices callbacks should be removed' );
		$this->assertFalse( has_action( 'all_admin_notices' ), 'all_admin_notices callbacks should be removed' );
	}

	/**
	 * @testdox Should keep admin notices on other admin pages.
	 */
	public function test_keeps_admin_notices_on_other_pages(): void {
		$_GET['page'] = 'wc-settings';

		$this->sut->handle_in_admin_header();

		$this->assertNotFalse( has_action( 'admin_notices', '__return_null' ), 'admin_notices callbacks should stay' );
		$this->assertNotFalse( has_action( 'all_admin_notices', '__return_null' ), 'all_admin_notices callbacks should stay' );
	}

	/**
	 * @testdox Should append entity fields and view config paths for a settings route.
	 */
	public function test_preloads_paths_for_settings_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['p'] = '/settings/payments/cheque?tab=general';

		$paths = $this->sut->handle_preload_paths( array( '/existing' ) );

		$this->assertSame(
			array(
				'/existing',
				'/wp/v2/entity-fields?kind=woo_settings_payments&name=cheque',
				'/wp/v2/view-config?kind=woo_settings_payments&name=cheque',
			),
			$paths
		);
	}

	/**
	 * @testdox Should preload entity fields and view config for extension sub-pages.
	 */
	public function test_preloads_paths_for_extension_pages(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['p'] = '/settings/payments/woopayments/woopay';

		$paths = $this->sut->handle_preload_paths( array() );

		$this->assertSame(
			array(
				'/wp/v2/entity-fields?kind=woo_settings_payments&name=woopayments%2Fwoopay',
				'/wp/v2/view-config?kind=woo_settings_payments&name=woopayments%2Fwoopay',
			),
			$paths
		);
	}

	/**
	 * @testdox Should leave preload paths unchanged for invalid or missing route paths.
	 */
	public function test_skips_preload_for_invalid_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		foreach ( array( '', '/settings/payments/../evil', '/settings/payments//cheque' ) as $route ) {
			$_GET['p'] = $route;
			$this->assertSame( array( '/existing' ), $this->sut->handle_preload_paths( array( '/existing' ) ) );
		}
	}

	/**
	 * @testdox Should leave preload paths unchanged when the user cannot manage WooCommerce.
	 */
	public function test_skips_preload_without_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_GET['p'] = '/settings/payments/cheque';

		$this->assertSame( array( '/existing' ), $this->sut->handle_preload_paths( array( '/existing' ) ) );
	}
}
