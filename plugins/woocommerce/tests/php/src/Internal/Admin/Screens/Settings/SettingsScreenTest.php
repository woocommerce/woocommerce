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
		unset( $_GET['page'] );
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
	 * @testdox Should preload entity fields, view config, and gateway data for the cheque page.
	 */
	public function test_preloads_paths_for_cheque_page(): void {
		$paths = $this->sut->get_preload_paths( '/settings/payments/cheque' );

		$this->assertCount( 4, $paths );
		$this->assertStringStartsWith( '/?_fields=description,generate_animated_image_subsizes,', $paths[0] );
		$this->assertSame( '/wp/v2/entity-fields?kind=woo_settings_payments&name=cheque', $paths[1] );
		$this->assertSame( '/wp/v2/view-config?kind=woo_settings_payments&name=cheque', $paths[2] );
		$this->assertSame( '/wc/v3/payment_gateways/cheque', $paths[3] );
	}

	/**
	 * @testdox Should preload entity fields and view config for extension pages and sub-pages.
	 */
	public function test_preloads_paths_for_extension_pages(): void {
		$paths = $this->sut->get_preload_paths( '/settings/payments/woopayments/woopay' );

		$this->assertCount( 3, $paths );
		$this->assertSame( '/wp/v2/entity-fields?kind=woo_settings_payments&name=woopayments%2Fwoopay', $paths[1] );
		$this->assertSame( '/wp/v2/view-config?kind=woo_settings_payments&name=woopayments%2Fwoopay', $paths[2] );
	}

	/**
	 * @testdox Should only preload the root index path for invalid or missing route paths.
	 */
	public function test_preloads_only_root_path_for_invalid_route(): void {
		$this->assertCount( 1, $this->sut->get_preload_paths( '' ) );
		$this->assertCount( 1, $this->sut->get_preload_paths( '/settings/payments/../evil' ) );
		$this->assertCount( 1, $this->sut->get_preload_paths( '/settings/payments//cheque' ) );
	}
}
