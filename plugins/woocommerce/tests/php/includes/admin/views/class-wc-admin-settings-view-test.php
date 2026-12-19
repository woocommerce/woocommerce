<?php
declare( strict_types = 1 );
/**
 * Class WC_Admin_Settings_View_Test file.
 *
 * @package WooCommerce\Tests\Admin\Views
 */

/**
 * Unit tests for admin settings views.
 */
class WC_Admin_Settings_View_Test extends WC_Unit_Test_Case {

	/**
	 * Hook priority for admin feature mocks.
	 *
	 * @var int
	 */
	private const HOOK_PRIORITY = 9999;

	/**
	 * Mocked WooCommerce Admin feature flags.
	 *
	 * @var string[]
	 */
	private $enabled_admin_features_mock = array();

	/**
	 * Admin user ID.
	 *
	 * @var int
	 */
	private $admin_user_id = 0;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'woocommerce_admin_features', array( $this, 'get_mocked_admin_features' ), self::HOOK_PRIORITY );

		$this->admin_user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_user_id );
		update_option( 'woocommerce_show_marketplace_suggestions', 'yes' );
		update_option( 'woocommerce_default_country', 'US:CA' );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		unset( $_GET['zone_id'], $_GET['page'], $_GET['wc_settings_search'] );
		delete_option( 'woocommerce_feature_settings_search_enabled' );
		delete_option( 'woocommerce_show_marketplace_suggestions' );
		delete_option( 'woocommerce_default_country' );
		delete_option( 'woocommerce_onboarding_profile' );
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * @testdox Should not render the generic shipping marketplace link on Shipping settings.
	 */
	public function test_shipping_marketplace_link_is_not_rendered_on_shipping_settings(): void {
		$output = $this->render_settings_view( 'shipping' );

		$this->assertStringNotContainsString(
			'wc-settings-marketplace-link',
			$output,
			'Shipping settings marketplace fallback links are rendered by the shipping recommendations component.'
		);
		$this->assertStringNotContainsString(
			'shipping-delivery-and-fulfillment',
			$output,
			'The generic Shipping settings marketplace URL should not be rendered by the PHP settings template.'
		);
	}

	/**
	 * @testdox Should render the shipping marketplace link on Shipping settings subsections.
	 */
	public function test_shipping_marketplace_link_is_rendered_on_shipping_settings_subsections(): void {
		$output = $this->render_settings_view( 'shipping', 'options' );

		$this->assertStringContainsString(
			'data-settings-tab="shipping"',
			$output
		);
		$this->assertStringContainsString(
			'data-settings-section="options"',
			$output
		);
		$this->assertStringContainsString(
			'shipping-delivery-and-fulfillment',
			$output
		);
	}

	/**
	 * @testdox Should not render the shipping marketplace link when marketplace suggestions are disabled.
	 */
	public function test_shipping_marketplace_link_is_not_rendered_when_marketplace_suggestions_are_disabled(): void {
		update_option( 'woocommerce_show_marketplace_suggestions', 'no' );

		$output = $this->render_settings_view( 'shipping', 'options' );

		$this->assertStringNotContainsString(
			'data-settings-tab="shipping"',
			$output
		);
		$this->assertStringNotContainsString(
			'shipping-delivery-and-fulfillment',
			$output
		);
	}

	/**
	 * @testdox Should render the shipping marketplace link on Shipping zone screens.
	 */
	public function test_shipping_marketplace_link_is_rendered_on_shipping_zone_screens(): void {
		$_GET['zone_id'] = '1';

		$output = $this->render_settings_view( 'shipping' );

		$this->assertStringContainsString(
			'data-settings-tab="shipping"',
			$output
		);
		$this->assertStringContainsString(
			'shipping-delivery-and-fulfillment',
			$output
		);
	}

	/**
	 * @testdox Should render the shipping marketplace link for users who cannot install plugins.
	 */
	public function test_shipping_marketplace_link_is_rendered_for_users_without_plugin_install_permissions(): void {
		$shop_manager_user_id = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		wp_set_current_user( $shop_manager_user_id );
		$this->assertFalse( current_user_can( 'install_plugins' ) );

		$output = $this->render_settings_view( 'shipping' );

		$this->assertStringContainsString(
			'data-settings-tab="shipping"',
			$output
		);
		$this->assertStringContainsString(
			'shipping-delivery-and-fulfillment',
			$output
		);
	}

	/**
	 * @testdox Should keep non-shipping marketplace links when shipping smart defaults are enabled.
	 */
	public function test_non_shipping_marketplace_links_are_rendered_when_shipping_smart_defaults_are_enabled(): void {
		$this->enabled_admin_features_mock = array( 'shipping-smart-defaults' );

		$output = $this->render_settings_view( 'products' );

		$this->assertStringContainsString(
			'data-settings-tab="products"',
			$output,
			'Marketplace links for unrelated settings tabs should not be affected.'
		);
		$this->assertStringContainsString(
			'merchandising',
			$output,
			'Marketplace URLs for unrelated settings tabs should not be affected.'
		);
	}

	/**
	 * @testdox Should render the regular settings screen for a settings search when the search feature is disabled.
	 */
	public function test_settings_search_is_ignored_when_the_feature_is_disabled(): void {
		update_option( 'woocommerce_feature_settings_search_enabled', 'no' );
		$_GET['page']               = 'wc-settings';
		$_GET['wc_settings_search'] = 'stock';

		$output = $this->render_settings_view( 'products' );

		$this->assertStringContainsString( 'id="mainform"', $output );
		$this->assertStringNotContainsString( 'wc-settings-search-screen', $output );
	}

	/**
	 * @testdox Should render the search results in place of the settings form for a settings search.
	 */
	public function test_settings_search_results_replace_the_settings_form(): void {
		update_option( 'woocommerce_feature_settings_search_enabled', 'yes' );
		$_GET['page']               = 'wc-settings';
		$_GET['wc_settings_search'] = 'stock';
		// The payment extensions suggested in the Payments screen come with promotions that are fetched from WooCommerce.com.
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				return false === strpos( (string) $url, '/wcpay/incentives' ) ? $response : new \WP_Error( 'no_network', 'No network in tests.' );
			},
			10,
			3
		);

		$output = $this->render_settings_view( 'products' );

		$this->assertStringContainsString( 'wc-settings-search-screen', $output );
		$this->assertStringNotContainsString( 'id="mainform"', $output );
		$this->assertSame( substr_count( $output, '<div' ), substr_count( $output, '</div>' ) );
	}

	/**
	 * @testdox Should render the regular settings screen, whole, when the settings search fails.
	 */
	public function test_settings_search_failure_falls_back_to_the_settings_form(): void {
		update_option( 'woocommerce_feature_settings_search_enabled', 'yes' );
		$_GET['page']               = 'wc-settings';
		$_GET['wc_settings_search'] = 'stock';
		$failing                    = new class() extends \Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsSearchUI {
			/**
			 * Fail.
			 *
			 * @param array $tabs Tabs of the settings screen.
			 * @throws \RuntimeException Always.
			 */
			public function get_results_screen( array $tabs ): ?string {
				throw new \RuntimeException( 'Search is broken.' );
			}
		};
		wc_get_container()->replace( \Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsSearchUI::class, $failing );

		try {
			$output = $this->render_settings_view( 'products' );
		} finally {
			wc_get_container()->reset_all_replacements();
		}

		$this->assertStringContainsString( 'id="mainform"', $output );
		$this->assertStringNotContainsString( 'wc-settings-search-screen', $output );
	}

	/**
	 * Render the admin settings view.
	 *
	 * @param string $current_tab The current settings tab.
	 * @param string $current_section The current settings section.
	 * @return string
	 */
	private function render_settings_view( string $current_tab, string $current_section = '' ): string {
		$tabs = array(
			'products' => 'Products',
			'shipping' => 'Shipping',
		);

		ob_start();
		include WC_ABSPATH . 'includes/admin/views/html-admin-settings.php';
		return (string) ob_get_clean();
	}

	/**
	 * Returns a mocked list of enabled WC Admin features.
	 *
	 * @return string[]
	 */
	public function get_mocked_admin_features(): array {
		return $this->enabled_admin_features_mock;
	}
}
