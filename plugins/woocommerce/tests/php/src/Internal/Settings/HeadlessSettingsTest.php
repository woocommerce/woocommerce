<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Settings;

use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskList;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\Tasks\LaunchYourStore;
use Automattic\WooCommerce\Internal\Abilities\AbilitiesLoader;
use WC_Admin_Settings;
use WC_Unit_Test_Case;

/**
 * Tests the settings that are registered without a settings page field.
 */
class HeadlessSettingsTest extends WC_Unit_Test_Case {

	/**
	 * A shop manager, who may read and change the settings.
	 *
	 * @var int
	 */
	private static $acting_user_id;

	/**
	 * The user outlives each test's rollback; WordPress deletes it after the class.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$acting_user_id = $factory->user->create( array( 'role' => 'shop_manager' ) );
	}

	/**
	 * Register abilities and authenticate a manager.
	 */
	public function setUp(): void {
		parent::setUp();
		add_action( 'wp_abilities_api_init', array( AbilitiesLoader::class, 'register_abilities' ) );
		do_action( 'wp_abilities_api_init' );
		wp_set_current_user( self::$acting_user_id );
	}

	/**
	 * Reads settings of a group through the ability.
	 *
	 * @param string   $group   Settings group.
	 * @param string[] $ids     Setting IDs.
	 * @return array
	 */
	private function query( string $group, array $ids ): array {
		$result = wp_get_ability( 'woocommerce/settings-query' )->execute(
			array(
				'group'   => $group,
				'include' => $ids,
			)
		);
		$this->assertIsArray( $result );
		return $result;
	}

	/**
	 * Changes one setting through the ability.
	 *
	 * @param string $group Settings group.
	 * @param string $id    Setting ID.
	 * @param string $value New value.
	 * @return array
	 */
	private function update( string $group, string $id, string $value ): array {
		$result = wp_get_ability( 'woocommerce/settings-update' )->execute(
			array(
				'group'    => $group,
				'settings' => array(
					array(
						'id'    => $id,
						'value' => $value,
					),
				),
			)
		);
		$this->assertIsArray( $result );
		return $result['settings'][0];
	}

	/**
	 * @testdox Should change a setting, report the previous value and accept it back.
	 * @testWith ["site-visibility", "woocommerce_coming_soon"]
	 *           ["site-visibility", "woocommerce_store_pages_only"]
	 *           ["general", "woocommerce_no_sales_tax"]
	 *
	 * @param string $group Settings group.
	 * @param string $id    Setting ID.
	 */
	public function test_setting_round_trip( string $group, string $id ): void {
		delete_option( $id );
		$setting = $this->query( $group, array( $id ) )['settings'][0];
		$this->assertSame( 'no', $setting['value'], 'A missing option should read as off' );
		$this->assertNotEmpty( $setting['label'] );
		$this->assertNotEmpty( $setting['description'] );

		$result = $this->update( $group, $id, 'yes' );
		$this->assertSame( 'no', $result['previous'] );
		$this->assertSame( 'yes', $result['value'] );
		$this->assertSame( 'yes', get_option( $id ) );

		$this->update( $group, $id, $result['previous'] );
		$this->assertSame( 'no', get_option( $id ) );
	}

	/**
	 * @testdox Should not reveal the options behind the private link.
	 */
	public function test_private_link_is_not_exposed(): void {
		update_option( 'woocommerce_private_link', 'yes' );
		update_option( 'woocommerce_share_key', 'secret-sentinel' );

		$result = wp_get_ability( 'woocommerce/settings-query' )->execute( array( 'group' => 'site-visibility' ) );

		$this->assertSame( array( 'woocommerce_coming_soon', 'woocommerce_store_pages_only' ), array_column( $result['settings'], 'id' ) );
		$this->assertStringNotContainsString( 'secret-sentinel', wp_json_encode( $result ) );
	}

	/**
	 * @testdox Should not render the settings as fields of their settings page.
	 * @testWith ["site-visibility", ["woocommerce_coming_soon", "woocommerce_store_pages_only"]]
	 *           ["general", ["woocommerce_no_sales_tax"]]
	 *
	 * @param string   $group Settings page ID.
	 * @param string[] $ids   Setting IDs.
	 */
	public function test_settings_page_does_not_render_fields( string $group, array $ids ): void {
		$pages = array_values( array_filter( WC_Admin_Settings::get_settings_pages(), static fn( $page ) => $page->get_id() === $group ) );
		$this->assertCount( 1, $pages );

		$rendered = array_column( $pages[0]->get_settings_for_section( '' ), 'id' );

		$this->assertNotEmpty( $rendered );
		$this->assertSame( array(), array_intersect( $ids, $rendered ) );
	}

	/**
	 * @testdox Should complete the launch task when coming soon mode is turned off.
	 */
	public function test_launching_completes_the_launch_task(): void {
		update_option( 'woocommerce_coming_soon', 'yes' );
		$task = new LaunchYourStore( new TaskList( array( 'id' => 'setup' ) ) );
		$this->assertFalse( $task->is_complete() );

		$this->update( 'site-visibility', 'woocommerce_coming_soon', 'no' );

		$this->assertTrue( $task->is_complete() );
	}

	/**
	 * @testdox Should read the choice made on the Home screen, which is stored as true, as yes and accept it back.
	 */
	public function test_home_screen_tax_choice_round_trip(): void {
		update_option( 'woocommerce_no_sales_tax', true );
		wp_cache_flush();
		$this->assertSame( '1', get_option( 'woocommerce_no_sales_tax' ) );

		$value = $this->query( 'general', array( 'woocommerce_no_sales_tax' ) )['settings'][0]['value'];
		$this->assertSame( 'yes', $value );

		$this->assertSame( 'yes', $this->update( 'general', 'woocommerce_no_sales_tax', $value )['previous'] );
		$this->assertSame( 'yes', get_option( 'woocommerce_no_sales_tax' ) );
	}

	/**
	 * @testdox Should not report a checkbox stored as 1 as on when the store treats it as off.
	 */
	public function test_checkbox_stored_as_one_is_not_reported_as_on(): void {
		update_option( 'woocommerce_coming_soon', '1' );
		update_option( 'woocommerce_calc_taxes', '1' );
		$this->assertFalse( wc_tax_enabled() );

		$this->assertNotSame( 'yes', $this->query( 'site-visibility', array( 'woocommerce_coming_soon' ) )['settings'][0]['value'] );
		$this->assertNotSame( 'yes', $this->query( 'general', array( 'woocommerce_calc_taxes' ) )['settings'][0]['value'] );
	}

	/**
	 * @testdox Should keep the settings when another callback returns an invalid value for the group.
	 */
	public function test_tolerates_invalid_group_settings(): void {
		add_filter( 'woocommerce_settings-general', '__return_null', 9 );

		$result = $this->query( 'general', array( 'woocommerce_no_sales_tax' ) );

		$this->assertSame( 1, $result['total'] );
	}
}
