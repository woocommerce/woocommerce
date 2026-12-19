<?php
/**
 * Settings search ability tests.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\AbilitiesLoader;

/**
 * Tests the ability that searches the settings.
 */
class SettingsSearchTest extends \WC_Unit_Test_Case {

	private const ABILITY = 'woocommerce/settings-search';

	/**
	 * Enable the feature, register abilities and authenticate a manager.
	 */
	public function setUp(): void {
		parent::setUp();

		// The payment extensions suggested in the Payments screen come with promotions that are fetched from WooCommerce.com.
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				return false === strpos( (string) $url, '/wcpay/incentives' ) ? $response : new \WP_Error( 'no_network', 'No network in tests.' );
			},
			10,
			3
		);

		update_option( 'woocommerce_feature_settings_search_enabled', 'yes' );
		add_action( 'wp_abilities_api_init', array( AbilitiesLoader::class, 'register_abilities' ) );
		do_action( 'wp_abilities_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	/**
	 * Unregister the ability, which only exists while the feature is enabled.
	 */
	public function tearDown(): void {
		if ( wp_has_ability( self::ABILITY ) ) {
			wp_unregister_ability( self::ABILITY );
		}

		parent::tearDown();
	}

	/**
	 * @testdox Should return the results with their location, and what is needed to read and change a setting.
	 */
	public function test_search(): void {
		$result = wp_get_ability( self::ABILITY )->execute(
			array(
				'search'   => 'lost password',
				'per_page' => 100,
			)
		);

		$this->assertIsArray( $result );
		$this->assertGreaterThan( 0, $result['total'] );
		$by_location = array_column( $result['results'], null, 'location' );
		$this->assertArrayHasKey( 'Advanced > Page setup > Account endpoints > Lost password', $by_location );
		$setting = $by_location['Advanced > Page setup > Account endpoints > Lost password'];
		$this->assertSame( 'setting', $setting['kind'] );
		$this->assertSame( 'advanced', $setting['settings_group'] );
		$this->assertSame( 'woocommerce_myaccount_lost_password_endpoint', $setting['setting_id'] );
		$this->assertArrayNotHasKey( 'highlights', $setting );
	}

	/**
	 * @testdox Should refuse to search for users who can't see the settings.
	 */
	public function test_permissions(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );

		$result = wp_get_ability( self::ABILITY )->execute( array( 'search' => 'lost password' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	/**
	 * @testdox Should not register the ability when the feature is disabled.
	 */
	public function test_feature_disabled(): void {
		wp_unregister_ability( self::ABILITY );
		update_option( 'woocommerce_feature_settings_search_enabled', 'no' );

		AbilitiesLoader::register_abilities();

		$this->assertFalse( wp_has_ability( self::ABILITY ) );
	}
}
