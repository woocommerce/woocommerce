<?php
/**
 * Update functions tests
 *
 * @package WooCommerce\Tests\Functions.
 */

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Admin\API\Reports\Cache as ReportsCache;
use Automattic\WooCommerce\Admin\API\Reports\Orders\DataStore as OrdersDataStore;
use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as OrdersStatsDataStore;
use Automattic\WooCommerce\Admin\Notes\Note;
use Automattic\WooCommerce\Admin\Notes\Notes;
use Automattic\WooCommerce\Blocks\InboxNotifications;
use Automattic\WooCommerce\Blocks\Options as BlockOptions;
use Automattic\WooCommerce\Blocks\Utils\BlockTemplateUtils;
use Automattic\WooCommerce\Enums\OrderInternalStatus;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\VariationGallery\Package as VariationGalleryPackage;

/**
 * Class WC_Core_Functions_Test
 */
class WC_Update_Functions_Test extends \WC_Unit_Test_Case {

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		delete_option( 'woocommerce_feature_customer_stock_notifications_enabled' );
		parent::tearDown();
	}

	/**
	 * Test wc_update_343_cleanup_foreign_keys() function.
	 *
	 * @ddlInTransaction The update callback under test drops foreign keys.
	 */
	public function test_verify_wc_update_343_cleanup_foreign_keys_removes_foreign_keys() {
		global $wpdb;

		// Add matching foreign keys between wc_download_log and wc_download_log_permission_id as it previously existed.
		$wpdb->query(
			"ALTER TABLE `{$wpdb->prefix}wc_download_log`
					ADD CONSTRAINT `wc_download_log_ib`
					FOREIGN KEY (`permission_id`)
					REFERENCES `{$wpdb->prefix}woocommerce_downloadable_product_permissions` (`permission_id`) ON DELETE CASCADE,
					ADD CONSTRAINT `wc_download_log_ib_2`
					FOREIGN KEY (`permission_id`)
					REFERENCES `{$wpdb->prefix}woocommerce_downloadable_product_permissions` (`permission_id`) ON DELETE CASCADE"
		);
		$table_definition = $wpdb->get_var( "SHOW CREATE TABLE {$wpdb->prefix}wc_download_log", 1 );
		$this->assertNotFalse( strpos( $table_definition, 'wc_download_log_ib' ) );
		$this->assertNotFalse( strpos( $table_definition, 'wc_download_log_ib_2' ) );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		wc_update_343_cleanup_foreign_keys();

		// Verify that the keys were properly removed.
		$table_definition = $wpdb->get_var( "SHOW CREATE TABLE {$wpdb->prefix}wc_download_log", 1 );
		$this->assertFalse( strpos( $table_definition, 'wc_download_log_ib' ) );
	}

	/**
	 * Test wc_update_352_drop_download_log_fk() function.
	 *
	 * @ddlInTransaction The update callback under test drops foreign keys.
	 */
	public function test_verify_wc_update_352_drop_download_log_fk_removes_foreign_keys() {
		global $wpdb;

		// Add the foreign key between wc_download_log and wc_download_log_permission_id as it previously existed.
		$wpdb->query(
			"ALTER TABLE `{$wpdb->prefix}wc_download_log`
					ADD CONSTRAINT `fk_wc_download_log_permission_id`
					FOREIGN KEY (`permission_id`)
					REFERENCES `{$wpdb->prefix}woocommerce_downloadable_product_permissions` (`permission_id`) ON DELETE CASCADE"
		);
		$table_definition = $wpdb->get_var( "SHOW CREATE TABLE {$wpdb->prefix}wc_download_log", 1 );
		$this->assertNotFalse( strpos( $table_definition, 'fk_wc_download_log_permission_id' ) );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		wc_update_352_drop_download_log_fk();

		// Verify that the key was properly removed.
		$table_definition = $wpdb->get_var( "SHOW CREATE TABLE {$wpdb->prefix}wc_download_log", 1 );
		$this->assertFalse( strpos( $table_definition, 'fk_wc_download_log_permission_id' ) );
	}

	/**
	 * Test wc_update_700_remove_download_log_fk() function.
	 *
	 * @ddlInTransaction The update callback under test drops foreign keys.
	 */
	public function test_verify_wc_update_700_remove_download_log_fk_removes_foreign_keys() {
		global $wpdb;

		// Add the foreign key between wc_download_log and wc_download_log_permission_id as it previously existed.
		$wpdb->query(
			"ALTER TABLE `{$wpdb->prefix}wc_download_log`
					ADD CONSTRAINT `fk_{$wpdb->prefix}wc_download_log_permission_id`
					FOREIGN KEY (`permission_id`)
					REFERENCES `{$wpdb->prefix}woocommerce_downloadable_product_permissions` (`permission_id`) ON DELETE CASCADE"
		);
		$table_definition = $wpdb->get_var( "SHOW CREATE TABLE {$wpdb->prefix}wc_download_log", 1 );
		$this->assertNotFalse( strpos( $table_definition, "fk_{$wpdb->prefix}wc_download_log_permission_id" ) );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		wc_update_700_remove_download_log_fk();

		// Verify that the key was properly removed.
		$table_definition = $wpdb->get_var( "SHOW CREATE TABLE {$wpdb->prefix}wc_download_log", 1 );
		$this->assertFalse( strpos( $table_definition, "fk_{$wpdb->prefix}wc_download_log_permission_id" ) );
	}

	/**
	 * Test woocommerce_hooked_blocks_version option gets set to "no" when block hooks are disabled for unapproved block themes.
	 *
	 * @return void
	 */
	public function test_wc_update_920_add_wc_hooked_blocks_version_option_block_hooks_version_is_set_to_no() {
		add_filter( 'woocommerce_hooked_blocks_theme_include_list', '__return_empty_array', 999, 1 );

		switch_theme( 'twentytwentytwo' );

		delete_option( 'woocommerce_hooked_blocks_version' );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		wc_update_920_add_wc_hooked_blocks_version_option();

		$this->assertEquals( 'no', get_option( 'woocommerce_hooked_blocks_version' ) );
	}

	/**
	 * Test woocommerce_hooked_blocks_version option gets set to "8.4.0" for approved block themes.
	 *
	 * @return void
	 */
	public function test_wc_update_920_add_wc_hooked_blocks_version_option_block_hooks_version_is_set_to_840() {
		switch_theme( 'twentytwentytwo' );

		delete_option( 'woocommerce_hooked_blocks_version' );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		wc_update_920_add_wc_hooked_blocks_version_option();

		$this->assertEquals( '8.4.0', get_option( 'woocommerce_hooked_blocks_version' ) );
	}

	/**
	 * Test woocommerce_hooked_blocks_version option is not overwritten
	 *
	 * @return void
	 */
	public function test_wc_update_920_add_wc_hooked_blocks_version_option_block_hooks_version_is_not_overwritten() {
		switch_theme( 'twentytwentytwo' );

		delete_option( 'woocommerce_hooked_blocks_version' );
		add_option( 'woocommerce_hooked_blocks_version', '1.0.0' );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		wc_update_920_add_wc_hooked_blocks_version_option();

		$this->assertEquals( '1.0.0', get_option( 'woocommerce_hooked_blocks_version' ) );
	}

	/**
	 * Test woocommerce_hooked_blocks_version option is not overwritten
	 *
	 * @return void
	 */
	public function test_wc_update_920_add_wc_hooked_blocks_version_option_block_hooks_version_not_present_for_classic_themes() {
		switch_theme( 'storefront' );

		delete_option( 'woocommerce_hooked_blocks_version' );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		wc_update_920_add_wc_hooked_blocks_version_option();

		$this->assertEquals( null, get_option( 'woocommerce_hooked_blocks_version', null ) );
	}

	/**
	 * Test that wc_update_790_blockified_product_grid_block sets the option value to false.
	 *
	 * @return void
	 */
	public function test_wc_update_790_blockified_product_grid_block() {
		delete_option( BlockOptions::WC_BLOCK_USE_BLOCKIFIED_PRODUCT_GRID_BLOCK_AS_TEMPLATE );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		wc_update_790_blockified_product_grid_block();

		$this->assertEquals( 'no', get_option( BlockOptions::WC_BLOCK_USE_BLOCKIFIED_PRODUCT_GRID_BLOCK_AS_TEMPLATE ) );
	}

	/**
	 * Tests wc_update_830_rename_checkout_template.
	 * This test verifies that the function correctly renames the checkout template to 'page-checkout'.
	 *
	 * @return void
	 */
	public function test_wc_update_830_rename_checkout_template() {
		// Get the current template and update the name back to 'checkout'.
		$template = get_block_template( BlockTemplateUtils::PLUGIN_SLUG . '//page-checkout', 'wp_template' );

		if ( $template && ! empty( $template->wp_id ) ) {
			wp_update_post(
				array(
					'ID'        => $template->wp_id,
					'post_name' => 'checkout',
				)
			);
		}

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';
		wc_update_830_rename_checkout_template();

		// Get the updated template and verify its name has been changed to 'page-checkout'.
		$updated_template = get_block_template( BlockTemplateUtils::PLUGIN_SLUG . '//checkout', 'wp_template' );

		if ( $updated_template && ! empty( $updated_template->wp_id ) ) {
			$post = get_post( $updated_template->wp_id );
			$this->assertEquals( 'page-checkout', $post->post_name );
		} else {
			// If no template exists, this assertion will pass since there's nothing to rename.
			$this->assertTrue( true );
		}
	}

	/**
	 * Tests wc_update_830_rename_cart_template.
	 * This test verifies that the function correctly renames the cart template to 'page-cart'.
	 *
	 * @return void
	 */
	public function test_wc_update_830_rename_cart_template() {
		// Get the current template and update the name back 'cart'.
		$template = get_block_template( BlockTemplateUtils::PLUGIN_SLUG . '//page-cart', 'wp_template' );

		if ( $template && ! empty( $template->wp_id ) ) {
			wp_update_post(
				array(
					'ID'        => $template->wp_id,
					'post_name' => 'cart',
				)
			);
		}

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';
		wc_update_830_rename_cart_template();

		// Get the updated template and verify its name has been changed to 'page-cart'.
		$updated_template = get_block_template( BlockTemplateUtils::PLUGIN_SLUG . '//cart', 'wp_template' );

		if ( $updated_template && ! empty( $updated_template->wp_id ) ) {
			$post = get_post( $updated_template->wp_id );
			$this->assertEquals( 'page-cart', $post->post_name );
		} else {
			// If no template exists, this assertion will pass since there's nothing to rename.
			$this->assertTrue( true );
		}
	}

	/**
	 * Test wc_update_1040_cleanup_legacy_ptk_patterns_fetching removes the obsolete option and actions.
	 *
	 * @return void
	 */
	public function test_wc_update_1040_cleanup_legacy_ptk_patterns_fetching() {
		// Set up the option that should be removed.
		add_option( 'last_fetch_patterns_request', time() );
		$this->assertNotFalse( get_option( 'last_fetch_patterns_request' ), 'Option should exist before update' );

		// Schedule legacy actions that should be removed.
		as_schedule_single_action( time(), 'fetch_patterns' );
		$this->assertTrue( as_has_scheduled_action( 'fetch_patterns' ), 'fetch_patterns action should exist before update' );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		wc_update_1040_cleanup_legacy_ptk_patterns_fetching();

		// Verify the option was removed.
		$this->assertFalse( get_option( 'last_fetch_patterns_request' ), 'Option should be removed after update' );

		// Verify the actions were removed.
		$this->assertFalse( as_has_scheduled_action( 'fetch_patterns' ), 'fetch_patterns action should be removed after update' );
	}

	/**
	 * @testdox Migration converts legacy 'no' (not immediate) to new 'yes' (scheduled).
	 */
	public function test_migrate_analytics_import_option_legacy_no_becomes_yes(): void {
		delete_option( 'woocommerce_analytics_scheduled_import' );
		update_option( 'woocommerce_analytics_immediate_import', 'no' );

		wc_update_1080_migrate_analytics_import_option();

		$this->assertSame( 'yes', get_option( 'woocommerce_analytics_scheduled_import' ) );
		$this->assertFalse( get_option( 'woocommerce_analytics_immediate_import' ) );
	}

	/**
	 * @testdox Migration converts legacy 'yes' (immediate) to new 'no' (not scheduled).
	 */
	public function test_migrate_analytics_import_option_legacy_yes_becomes_no(): void {
		delete_option( 'woocommerce_analytics_scheduled_import' );
		update_option( 'woocommerce_analytics_immediate_import', 'yes' );

		wc_update_1080_migrate_analytics_import_option();

		$this->assertSame( 'no', get_option( 'woocommerce_analytics_scheduled_import' ) );
		$this->assertFalse( get_option( 'woocommerce_analytics_immediate_import' ) );
	}

	/**
	 * @testdox Migration does nothing when legacy option is absent.
	 */
	public function test_migrate_analytics_import_option_no_legacy_option(): void {
		delete_option( 'woocommerce_analytics_immediate_import' );
		delete_option( 'woocommerce_analytics_scheduled_import' );

		wc_update_1080_migrate_analytics_import_option();

		$this->assertFalse( get_option( 'woocommerce_analytics_scheduled_import' ) );
	}

	/**
	 * @testdox Migration preserves existing new option and deletes legacy.
	 */
	public function test_migrate_analytics_import_option_new_option_already_exists(): void {
		update_option( 'woocommerce_analytics_scheduled_import', 'yes' );
		update_option( 'woocommerce_analytics_immediate_import', 'yes' );

		wc_update_1080_migrate_analytics_import_option();

		$this->assertSame( 'yes', get_option( 'woocommerce_analytics_scheduled_import' ) );
		$this->assertFalse( get_option( 'woocommerce_analytics_immediate_import' ) );
	}

	/**
	 * @testdox Migration sets the point_of_sale feature flag option to yes regardless of the previous value.
	 */
	public function test_wc_update_1100_enable_point_of_sale_feature(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		update_option( 'woocommerce_feature_point_of_sale_enabled', 'no' );
		wc_update_1100_enable_point_of_sale_feature();
		$this->assertSame( 'yes', get_option( 'woocommerce_feature_point_of_sale_enabled' ) );

		delete_option( 'woocommerce_feature_point_of_sale_enabled' );
		wc_update_1100_enable_point_of_sale_feature();
		$this->assertSame( 'yes', get_option( 'woocommerce_feature_point_of_sale_enabled' ) );
	}

	/**
	 * @testdox Migration removes the deprecated variation gallery feature option.
	 */
	public function test_wc_update_11101_remove_deprecated_variation_gallery_option(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		delete_option( VariationGalleryPackage::ENABLE_OPTION_NAME );
		wc_update_11101_remove_deprecated_variation_gallery_option();
		$this->assertFalse( get_option( VariationGalleryPackage::ENABLE_OPTION_NAME ) );

		update_option( VariationGalleryPackage::ENABLE_OPTION_NAME, 'no' );
		wc_update_11101_remove_deprecated_variation_gallery_option();
		$this->assertFalse( get_option( VariationGalleryPackage::ENABLE_OPTION_NAME ) );

		update_option( VariationGalleryPackage::ENABLE_OPTION_NAME, 'yes' );
		wc_update_11101_remove_deprecated_variation_gallery_option();
		$this->assertFalse( get_option( VariationGalleryPackage::ENABLE_OPTION_NAME ) );
	}

	/**
	 * @testdox Migration deletes the cached dashboard out-of-stock count.
	 */
	public function test_wc_update_1110_delete_dashboard_outofstock_count_transient(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		set_transient( 'wc_outofstock_count', 3, DAY_IN_SECONDS );
		$this->assertSame( 3, get_transient( 'wc_outofstock_count' ) );

		wc_update_1110_delete_dashboard_outofstock_count_transient();
		$this->assertFalse( get_transient( 'wc_outofstock_count' ) );
	}

	/**
	 * @testdox Migration enables the customer_stock_notifications feature when the alpha constant is set.
	 */
	public function test_wc_update_1120_migrate_stock_notifications_alpha_constant_opts_in(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		delete_option( 'woocommerce_feature_customer_stock_notifications_enabled' );
		Constants::set_constant( 'WOOCOMMERCE_BIS_ALPHA_ENABLED', true );

		wc_update_1120_migrate_stock_notifications_alpha_constant();

		$this->assertSame( 'yes', get_option( 'woocommerce_feature_customer_stock_notifications_enabled' ) );
	}

	/**
	 * @testdox Migration leaves the feature untouched when the alpha constant is absent or falsy.
	 */
	public function test_wc_update_1120_migrate_stock_notifications_alpha_constant_without_opt_in(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		delete_option( 'woocommerce_feature_customer_stock_notifications_enabled' );
		Constants::clear_single_constant( 'WOOCOMMERCE_BIS_ALPHA_ENABLED' );

		wc_update_1120_migrate_stock_notifications_alpha_constant();

		$this->assertFalse( get_option( 'woocommerce_feature_customer_stock_notifications_enabled' ) );

		Constants::set_constant( 'WOOCOMMERCE_BIS_ALPHA_ENABLED', false );

		wc_update_1120_migrate_stock_notifications_alpha_constant();

		$this->assertFalse( get_option( 'woocommerce_feature_customer_stock_notifications_enabled' ) );
	}

	/**
	 * @testdox Migration overwrites the 'no' that WC_Install::create_options() seeds before the update callbacks run.
	 */
	public function test_wc_update_1120_migrate_stock_notifications_alpha_constant_overwrites_seeded_option(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		update_option( 'woocommerce_feature_customer_stock_notifications_enabled', 'no' );
		Constants::set_constant( 'WOOCOMMERCE_BIS_ALPHA_ENABLED', true );

		wc_update_1120_migrate_stock_notifications_alpha_constant();

		$this->assertSame( 'yes', get_option( 'woocommerce_feature_customer_stock_notifications_enabled' ) );
	}

	/**
	 * @testdox Migration lets FeaturesController announce the change, so the feature runs its own activation side effects.
	 */
	public function test_wc_update_1120_migrate_stock_notifications_alpha_constant_fires_feature_enabled_changed(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		update_option( 'woocommerce_feature_customer_stock_notifications_enabled', 'no' );
		Constants::set_constant( 'WOOCOMMERCE_BIS_ALPHA_ENABLED', true );

		$changes  = array();
		$listener = function ( $feature_id, $enabled ) use ( &$changes ) {
			$changes[ $feature_id ] = $enabled;
		};

		add_action( FeaturesController::FEATURE_ENABLED_CHANGED_ACTION, $listener, 10, 2 );

		try {
			wc_update_1120_migrate_stock_notifications_alpha_constant();
		} finally {
			remove_action( FeaturesController::FEATURE_ENABLED_CHANGED_ACTION, $listener, 10 );
		}

		$this->assertArrayHasKey( 'customer_stock_notifications', $changes );
		$this->assertTrue( $changes['customer_stock_notifications'] );
	}

	/**
	 * @testdox The 11.5.0 update fills only unset stock notification options: live stores keep today's behaviour, others get double opt-in.
	 *
	 * @dataProvider provide_wc_update_1150_set_stock_notification_defaults
	 *
	 * @param string|null $enabled         Stored enable option, or null when unset.
	 * @param string|null $allow_signups   Stored sign-ups option, or null when unset.
	 * @param string|null $double_opt_in   Stored double opt-in option, or null when unset.
	 * @param string      $expected_allow  Expected sign-ups option.
	 * @param string      $expected_double Expected double opt-in option.
	 */
	public function test_wc_update_1150_set_stock_notification_defaults( ?string $enabled, ?string $allow_signups, ?string $double_opt_in, string $expected_allow, string $expected_double ): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$options = array(
			'woocommerce_feature_customer_stock_notifications_enabled'       => $enabled,
			'woocommerce_customer_stock_notifications_allow_signups'         => $allow_signups,
			'woocommerce_customer_stock_notifications_require_double_opt_in' => $double_opt_in,
		);
		foreach ( $options as $option => $value ) {
			delete_option( $option );
			if ( null !== $value ) {
				update_option( $option, $value );
			}
		}

		wc_update_1150_set_stock_notification_defaults();

		$this->assertSame( $expected_allow, get_option( 'woocommerce_customer_stock_notifications_allow_signups' ) );
		$this->assertSame( $expected_double, get_option( 'woocommerce_customer_stock_notifications_require_double_opt_in' ) );
		$this->assertSame( $enabled ?? false, get_option( 'woocommerce_feature_customer_stock_notifications_enabled' ), 'The enable option is never written.' );
	}

	/**
	 * Store states for the 11.5.0 stock notification defaults update.
	 *
	 * @return array<string, array<string|null>>
	 */
	public function provide_wc_update_1150_set_stock_notification_defaults(): array {
		return array(
			'never enabled, all unset' => array( null, null, null, 'yes', 'yes' ),
			'on, sub-options unset'    => array( 'yes', null, null, 'no', 'no' ),
			'on, merchant choices'     => array( 'yes', 'yes', 'no', 'yes', 'no' ),
		);
	}

	/**
	 * @testdox Migration sanitizes dirty coupon codes and invalidates every coupon code lookup entry once, on the last batch.
	 */
	public function test_wc_update_450_sanitize_coupons_code_invalidates_the_lookup_cache(): void {
		$coupon_id = $this->create_coupon_with_stored_title( ' dirty-code ' );

		// Start the batch at this coupon, so the assertions do not depend on what else is in the database.
		update_option( 'woocommerce_update_450_last_coupon_id', $coupon_id - 1 );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$prefix_before = WC_Cache_Helper::get_cache_prefix( 'coupons' );

		$this->assertTrue( (bool) wc_update_450_sanitize_coupons_code(), 'The migration should ask for another batch while coupons remain.' );

		$this->assertSame( 'dirty-code', get_post( $coupon_id )->post_title, 'The migration should have sanitized the code.' );
		$this->assertSame( 'yes', get_option( 'woocommerce_update_450_codes_changed' ), 'The rewrite should be recorded for the last batch.' );
		$this->assertSame(
			$prefix_before,
			WC_Cache_Helper::get_cache_prefix( 'coupons' ),
			'A batch that rewrites a code should not rotate the coupons group on its own.'
		);

		$this->run_wc_update_450_sanitize_coupons_code_to_completion();

		$this->assertNotSame(
			$prefix_before,
			WC_Cache_Helper::get_cache_prefix( 'coupons' ),
			'The last batch should strand the lookup entries the rewritten codes were cached under.'
		);
		$this->assertFalse( get_option( 'woocommerce_update_450_codes_changed' ), 'The migration should clean up the flag it persisted.' );
	}

	/**
	 * @testdox Migration keeps the coupon code lookup cache when there is nothing to sanitize.
	 */
	public function test_wc_update_450_sanitize_coupons_code_keeps_the_lookup_cache_when_no_code_changes(): void {
		$coupon_id = wp_insert_post(
			array(
				'post_type'   => 'shop_coupon',
				'post_title'  => 'clean-code',
				'post_status' => 'publish',
			)
		);

		update_option( 'woocommerce_update_450_last_coupon_id', $coupon_id - 1 );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$prefix_before = WC_Cache_Helper::get_cache_prefix( 'coupons' );

		$this->run_wc_update_450_sanitize_coupons_code_to_completion();

		$this->assertSame(
			$prefix_before,
			WC_Cache_Helper::get_cache_prefix( 'coupons' ),
			'A run that rewrites no code should leave the warm lookup entries alone.'
		);
	}

	/**
	 * @testdox Migration stores coupon codes in the format coupon lookups expect, without adding slashes.
	 *
	 * @testWith ["a&b", "a&amp;b"]
	 *           ["test's", "test's"]
	 *           ["a\\b", "a\\b"]
	 *
	 * @param string $stored_title   Title stored before the migration.
	 * @param string $expected_title Title expected after the migration.
	 */
	public function test_wc_update_450_sanitize_coupons_code_stores_codes_as_lookups_expect( string $stored_title, string $expected_title ): void {
		$coupon_id = $this->create_coupon_with_stored_title( $stored_title );

		update_option( 'woocommerce_update_450_last_coupon_id', $coupon_id - 1 );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$this->run_wc_update_450_sanitize_coupons_code_to_completion();

		$this->assertSame( $expected_title, get_post( $coupon_id )->post_title );
	}

	/**
	 * @testdox Migration keeps emoji in coupon codes encoded when the posts table can't store them, like coupon saves do.
	 *
	 * @testWith ["SALE&#x1f389;", "SALE&#x1f389;"]
	 *           ["B&Q&#x1f389;", "B&amp;Q&#x1f389;"]
	 *
	 * @param string $stored_title   Title stored before the migration.
	 * @param string $expected_title Title expected after the migration.
	 */
	public function test_wc_update_450_sanitize_coupons_code_keeps_emoji_encoded_for_utf8_tables( string $stored_title, string $expected_title ): void {
		global $wpdb;

		$coupon_id = $this->create_coupon_with_stored_title( $stored_title );

		add_filter(
			'pre_get_col_charset',
			function ( $charset, $table, $column ) use ( $wpdb ) {
				return $wpdb->posts === $table && 'post_title' === $column ? 'utf8' : $charset;
			},
			10,
			3
		);
		update_option( 'woocommerce_update_450_last_coupon_id', $coupon_id - 1 );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$this->run_wc_update_450_sanitize_coupons_code_to_completion();

		$this->assertSame( $expected_title, get_post( $coupon_id )->post_title );
	}

	/**
	 * Create a coupon and write its title directly, as the 4.5.0 migration exists for titles WordPress would not store today.
	 *
	 * @param string $title Raw post title to store.
	 * @return int Coupon ID.
	 */
	private function create_coupon_with_stored_title( string $title ): int {
		global $wpdb;

		$coupon_id = wp_insert_post(
			array(
				'post_type'   => 'shop_coupon',
				'post_title'  => 'placeholder',
				'post_status' => 'publish',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_title' => $title ), array( 'ID' => $coupon_id ) );
		clean_post_cache( $coupon_id );

		return $coupon_id;
	}

	/**
	 * Run the 4.5.0 coupon code migration until it reports there is nothing left to process.
	 *
	 * @return void
	 */
	private function run_wc_update_450_sanitize_coupons_code_to_completion(): void {
		$batches = 0;

		while ( wc_update_450_sanitize_coupons_code() ) {
			$this->assertLessThan( 100, ++$batches, 'The coupon code migration should reach its last batch.' );
		}
	}

	/**
	 * @testdox Migration deletes the retired Surface Cart and Checkout note.
	 */
	public function test_wc_update_1120_delete_surface_cart_checkout_note(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$note = new Note();
		$note->set_name( InboxNotifications::SURFACE_CART_CHECKOUT_NOTE_NAME );
		$note->set_title( 'Surface Cart and Checkout' );
		$note->set_content( 'Test content' );
		$note->set_type( Note::E_WC_ADMIN_NOTE_INFORMATIONAL );
		$note->set_source( 'PHPUNIT_TEST' );
		$note->add_action( 'learn-more', 'Learn more', 'https://woocommerce.com/' );
		$note->save();
		$this->assertNotFalse( Notes::get_note_by_name( InboxNotifications::SURFACE_CART_CHECKOUT_NOTE_NAME ), 'The retired note fixture should exist before the update.' );

		wc_update_1120_delete_surface_cart_checkout_note();

		$this->assertFalse( Notes::get_note_by_name( InboxNotifications::SURFACE_CART_CHECKOUT_NOTE_NAME ), 'The retired note should be deleted during the update.' );

		wc_update_1120_delete_surface_cart_checkout_note();
		$this->assertFalse( Notes::get_note_by_name( InboxNotifications::SURFACE_CART_CHECKOUT_NOTE_NAME ), 'The update should remain safe when the note is already absent.' );
	}

	/**
	 * @testdox Migration resets stale refund markers in batches and invalidates cached Analytics reports.
	 */
	public function test_wc_update_11202_reset_refund_returning_customer_markers(): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 5,
				'line_items' => array(),
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );
		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$order_stats_table = $wpdb->prefix . 'wc_order_stats';
		$get_marker        = static function ( int $order_id ) use ( $wpdb, $order_stats_table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name cannot be prepared.
			return $wpdb->get_var( $wpdb->prepare( "SELECT returning_customer FROM {$order_stats_table} WHERE order_id = %d", $order_id ) );
		};

		// Older first-order recalculations could overwrite the refund's NULL marker.
		$this->assertSame( 1, $wpdb->update( $order_stats_table, array( 'returning_customer' => 1 ), array( 'order_id' => $refund->get_id() ), array( '%d' ), array( '%d' ) ) );
		$this->assertSame( '0', $get_marker( $order->get_id() ), 'The order row should start with a non-stale marker.' );

		$cache_key        = 'wc_update_11202_analytics_report';
		$version_key      = ReportsCache::VERSION_OPTION . '-transient-version';
		$original_version = get_transient( $version_key );
		set_transient( $version_key, 'stale-version' );

		try {
			ReportsCache::set( $cache_key, 'stale-value' );
			$this->assertSame( 'stale-value', ReportsCache::get( $cache_key ) );

			$this->assertTrue( wc_update_11202_reset_refund_returning_customer_markers(), 'A batch with stale refund rows should request another run.' );
			$this->assertSame( $refund->get_id(), (int) get_option( 'woocommerce_update_11202_last_refund_order_id' ), 'The last processed order ID should be stored between batches.' );
			$this->assertSame( 'stale-value', ReportsCache::get( $cache_key ), 'The cache should stay valid until the last batch completes.' );

			$this->assertFalse( wc_update_11202_reset_refund_returning_customer_markers(), 'A run with no stale refund rows should complete.' );
			$this->assertFalse( get_option( 'woocommerce_update_11202_last_refund_order_id' ), 'The last processed order ID should be cleared on completion.' );
			$this->assertFalse( ReportsCache::get( $cache_key ), 'The cache should be invalidated once the migration completes.' );
		} finally {
			delete_transient( $cache_key );
			if ( false === $original_version ) {
				delete_transient( $version_key );
			} else {
				set_transient( $version_key, $original_version );
			}
		}

		$this->assertNull( $get_marker( $refund->get_id() ), 'The refund row marker should be reset to NULL.' );
		$this->assertSame( '0', $get_marker( $order->get_id() ), 'The order row marker should be left unchanged.' );
	}

	/**
	 * @testdox Migration deletes the lookup rows of unpublished variations and keeps every other row.
	 *
	 * @testWith ["private"]
	 *           ["draft"]
	 *           ["pending"]
	 *           ["trash"]
	 *
	 * @param string $status The status of the variation that is not published.
	 */
	public function test_wc_update_1130_delete_unpublished_variation_lookup_rows( string $status ): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$product       = WC_Helper_Product::create_variation_product();
		$variation_ids = $product->get_children();
		$this->assertGreaterThanOrEqual( 2, count( $variation_ids ) );

		$unpublished_variation = wc_get_product( $variation_ids[0] );
		$unpublished_variation->set_status( $status );
		$unpublished_variation->save();

		$lookup_table = $wpdb->prefix . 'wc_product_attributes_lookup';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$lookup_table}" );
		$rows = array(
			array( $product->get_id(), 0 ),
			array( $variation_ids[0], 1 ),
			array( $variation_ids[1], 1 ),
		);
		foreach ( $rows as list( $product_id, $is_variation_attribute ) ) {
			$wpdb->insert(
				$lookup_table,
				array(
					'product_id'             => $product_id,
					'product_or_parent_id'   => $product->get_id(),
					'taxonomy'               => 'pa_size',
					'term_id'                => 1,
					'is_variation_attribute' => $is_variation_attribute,
					'in_stock'               => 1,
				),
				array( '%d', '%d', '%s', '%d', '%d', '%d' )
			);
		}

		// Saving the variation queued its own invalidation, flush it so that only the migration's is observed.
		WC_Cache_Helper::delete_transients_on_shutdown();
		$counts_transient = 'wc_layered_nav_counts_pa_size';
		set_transient( $counts_transient, array( 'query_hash' => array( 1 => 2 ) ) );

		$batches = 0;
		while ( wc_update_1130_delete_unpublished_variation_lookup_rows() ) {
			++$batches;
			$this->assertLessThan( 10, $batches, 'The migration reschedules itself until every batch is done.' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$remaining = array_map( 'intval', $wpdb->get_col( "SELECT product_id FROM {$lookup_table}" ) );
		$this->assertEqualsCanonicalizing( array( $product->get_id(), $variation_ids[1] ), $remaining );

		WC_Cache_Helper::delete_transients_on_shutdown();
		$this->assertFalse( get_transient( $counts_transient ), 'The layered nav counts cached from the deleted rows are invalidated.' );

		$this->assertFalse(
			get_option( 'woocommerce_update_1130_last_unpublished_variation_id' ),
			'The batch cursor is cleaned up once the migration is done.'
		);
	}

	/**
	 * @testdox Migration keeps the rows of a variation that was published after its batch was selected.
	 */
	public function test_wc_update_1130_delete_unpublished_variation_lookup_rows_rechecks_the_status_at_delete_time(): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$product      = WC_Helper_Product::create_variation_product();
		$variation_id = $product->get_children()[0];
		$variation    = wc_get_product( $variation_id );
		$variation->set_status( ProductStatus::PRIVATE );
		$variation->save();

		$lookup_table = $wpdb->prefix . 'wc_product_attributes_lookup';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$lookup_table}" );
		$wpdb->insert(
			$lookup_table,
			array(
				'product_id'             => $variation_id,
				'product_or_parent_id'   => $product->get_id(),
				'taxonomy'               => 'pa_size',
				'term_id'                => 1,
				'is_variation_attribute' => 1,
				'in_stock'               => 1,
			),
			array( '%d', '%d', '%s', '%d', '%d', '%d' )
		);

		// With direct updates on, a save that re-enables the variation writes its rows back between the batch
		// SELECT and the DELETE. Publishing it the moment the DELETE is issued reproduces that ordering.
		$republished = false;
		add_filter(
			'query',
			function ( $query ) use ( &$republished, $lookup_table, $variation_id ) {
				if ( ! $republished && str_starts_with( ltrim( $query ), 'DELETE' ) && str_contains( $query, $lookup_table ) ) {
					$republished = true;
					global $wpdb;
					$wpdb->update( $wpdb->posts, array( 'post_status' => ProductStatus::PUBLISH ), array( 'ID' => $variation_id ) );
				}
				return $query;
			}
		);

		while ( wc_update_1130_delete_unpublished_variation_lookup_rows() ) {
			continue;
		}

		$this->assertTrue( $republished, 'The variation is published while the batch DELETE is issued.' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$remaining = array_map( 'intval', $wpdb->get_col( "SELECT product_id FROM {$lookup_table}" ) );
		$this->assertSame( array( $variation_id ), $remaining, 'The rows of a variation published since its batch was selected are kept.' );
	}

	/**
	 * @testdox Migration handles unpublished variations 250 at a time and resumes after the last one it handled.
	 */
	public function test_wc_update_1130_delete_unpublished_variation_lookup_rows_in_batches(): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$lookup_table = $wpdb->prefix . 'wc_product_attributes_lookup';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$lookup_table}" );

		$insert_post = function ( string $post_type, string $status, int $parent_id = 0 ) use ( $wpdb ): int {
			$wpdb->insert(
				$wpdb->posts,
				array(
					'post_type'   => $post_type,
					'post_status' => $status,
					'post_parent' => $parent_id,
				),
				array( '%s', '%s', '%d' )
			);
			return (int) $wpdb->insert_id;
		};

		$parent_id       = $insert_post( 'product', ProductStatus::PUBLISH );
		$unpublished_ids = array();
		$published_id    = 0;
		for ( $i = 0; $i < 251; $i++ ) {
			// A published variation inside the first batch's id range must keep its rows.
			if ( 125 === $i ) {
				$published_id = $insert_post( 'product_variation', ProductStatus::PUBLISH, $parent_id );
			}
			$unpublished_ids[] = $insert_post( 'product_variation', ProductStatus::PRIVATE, $parent_id );
		}

		foreach ( array_merge( $unpublished_ids, array( $published_id ) ) as $variation_id ) {
			$wpdb->insert(
				$lookup_table,
				array(
					'product_id'             => $variation_id,
					'product_or_parent_id'   => $parent_id,
					'taxonomy'               => 'pa_size',
					'term_id'                => 1,
					'is_variation_attribute' => 1,
					'in_stock'               => 1,
				),
				array( '%d', '%d', '%s', '%d', '%d', '%d' )
			);
		}

		$this->assertSame(
			'251',
			$wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_status != 'publish'" ),
			'Only the seeded variations are unpublished, so the batch boundaries are the ones asserted below.'
		);

		$remaining = function () use ( $wpdb, $lookup_table ): array {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return array_map( 'intval', $wpdb->get_col( "SELECT product_id FROM {$lookup_table} ORDER BY product_id" ) );
		};

		$this->assertTrue( wc_update_1130_delete_unpublished_variation_lookup_rows(), 'The first batch leaves work for another run.' );
		$this->assertSame( array( $published_id, $unpublished_ids[250] ), $remaining(), 'The first batch handles the 250 lowest unpublished ids and skips the published one among them.' );

		$this->assertTrue( wc_update_1130_delete_unpublished_variation_lookup_rows(), 'The second batch resumes after the last id of the first one.' );
		$this->assertSame( array( $published_id ), $remaining(), 'The second batch handles the remaining unpublished variation.' );

		$this->assertFalse( wc_update_1130_delete_unpublished_variation_lookup_rows(), 'An empty batch ends the migration.' );
		$this->assertFalse( get_option( 'woocommerce_update_1130_last_unpublished_variation_id' ), 'The batch cursor is cleaned up once the migration is done.' );
	}

	/**
	 * @testdox Migration keeps going when another run has already saved the same or a later cursor.
	 *
	 * @testWith [0]
	 *           [1000]
	 *
	 * @param int $ahead How far past this batch the other run has already moved the cursor.
	 */
	public function test_wc_update_1130_delete_unpublished_variation_lookup_rows_accepts_a_concurrent_cursor( int $ahead ): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$variation_id = $this->create_private_variation_with_lookup_row();
		$option       = 'woocommerce_update_1130_last_unpublished_variation_id';
		$lookup_table = $GLOBALS['wpdb']->prefix . 'wc_product_attributes_lookup';
		// The other run saves its cursor while this one is deleting the same batch. It is another process, so it writes the
		// row without going through this process's option cache, which still holds the option as missing.
		add_filter(
			'query',
			function ( $query ) use ( $option, $variation_id, $ahead, $lookup_table ) {
				global $wpdb;
				if ( str_starts_with( ltrim( $query ), 'DELETE' ) && str_contains( $query, $lookup_table ) ) {
					$wpdb->query(
						$wpdb->prepare(
							"INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %d, 'off' )",
							$option,
							$variation_id + $ahead
						)
					);
				}
				return $query;
			}
		);

		$this->assertTrue( wc_update_1130_delete_unpublished_variation_lookup_rows(), 'A cursor saved by another run is progress, not a failure.' );
		$this->assertGreaterThanOrEqual( $variation_id, (int) get_option( $option ), 'The saved cursor covers this batch.' );
	}

	/**
	 * @testdox Migration stops instead of reselecting the same batch when its cursor can't be saved.
	 */
	public function test_wc_update_1130_delete_unpublished_variation_lookup_rows_stops_when_the_cursor_cannot_be_saved(): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$this->create_private_variation_with_lookup_row();
		$option = 'woocommerce_update_1130_last_unpublished_variation_id';
		add_filter(
			"pre_update_option_{$option}",
			function ( $value, $old_value ) {
				return $old_value;
			},
			10,
			2
		);
		// Saving the variation queued its own invalidation, flush it so that only the migration's is observed.
		WC_Cache_Helper::delete_transients_on_shutdown();
		$counts_transient = 'wc_layered_nav_counts_pa_size';
		set_transient( $counts_transient, array( 'query_hash' => array( 1 => 2 ) ) );

		$this->assertFalse( wc_update_1130_delete_unpublished_variation_lookup_rows(), 'An unsaved cursor would select the same batch forever, so the migration stops.' );
		$this->assertFalse( get_option( $option ), 'The cursor is cleaned up when the migration stops.' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_product_attributes_lookup" ), 'The batch deleted before the stop stays deleted.' );
		WC_Cache_Helper::delete_transients_on_shutdown();
		$this->assertFalse( get_transient( $counts_transient ), 'The layered nav counts cached from the deleted batch are invalidated when the migration stops.' );
	}

	/**
	 * Create a variable product with one private variation, leaving that variation's row as the lookup table's only row.
	 *
	 * @return int The id of the private variation.
	 */
	private function create_private_variation_with_lookup_row(): int {
		global $wpdb;

		$product      = WC_Helper_Product::create_variation_product();
		$variation_id = $product->get_children()[0];
		$variation    = wc_get_product( $variation_id );
		$variation->set_status( ProductStatus::PRIVATE );
		$variation->save();

		$lookup_table = $wpdb->prefix . 'wc_product_attributes_lookup';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$lookup_table}" );
		$wpdb->insert(
			$lookup_table,
			array(
				'product_id'             => $variation_id,
				'product_or_parent_id'   => $product->get_id(),
				'taxonomy'               => 'pa_size',
				'term_id'                => 1,
				'is_variation_attribute' => 1,
				'in_stock'               => 1,
			),
			array( '%d', '%d', '%s', '%d', '%d', '%d' )
		);

		return $variation_id;
	}

	/**
	 * @testdox wc_update_1120_cleanup_inherited_variation_images removes a variation thumbnail that duplicates the parent's featured image.
	 */
	public function test_wc_update_1120_removes_variation_thumbnail_duplicating_parent() {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';
		update_option( 'woocommerce_db_version', '11.1.0' );
		$variation_id = $this->create_variation_with_thumbnails( '77', '77' );

		$this->assertFalse( wc_update_1120_cleanup_inherited_variation_images(), 'A batch smaller than the limit should complete in one run.' );
		$this->assertSame( '', get_post_meta( $variation_id, '_thumbnail_id', true ), 'The duplicated thumbnail should be removed so the variation inherits again.' );
	}

	/**
	 * @testdox wc_update_1120_cleanup_inherited_variation_images keeps a variation thumbnail that diverged from the parent's featured image.
	 */
	public function test_wc_update_1120_keeps_diverged_variation_thumbnail() {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';
		update_option( 'woocommerce_db_version', '11.1.0' );
		$variation_id = $this->create_variation_with_thumbnails( '77', '88' );

		$this->assertFalse( wc_update_1120_cleanup_inherited_variation_images() );
		$this->assertSame( '88', get_post_meta( $variation_id, '_thumbnail_id', true ), 'A diverged value may be a deliberate merchant choice and must survive the cleanup.' );
	}

	/**
	 * @testdox wc_update_1120_cleanup_inherited_variation_images removes only metadata values that duplicate the parent image.
	 */
	public function test_wc_update_1120_keeps_other_thumbnail_metadata_values() {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';
		update_option( 'woocommerce_db_version', '11.1.0' );
		$variation_id = $this->create_variation_with_thumbnails( '77', '77' );
		add_post_meta( $variation_id, '_thumbnail_id', '88' );

		wc_update_1120_cleanup_inherited_variation_images();

		$this->assertSame( array( '88' ), get_post_meta( $variation_id, '_thumbnail_id', false ), 'Only the value duplicating the parent image should be removed.' );
	}

	/**
	 * @testdox wc_update_1120_cleanup_inherited_variation_images never runs again once completed, even if update callbacks are replayed.
	 */
	public function test_wc_update_1120_does_not_run_again_after_completion() {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';
		update_option( 'woocommerce_db_version', '11.1.0' );
		update_option( 'woocommerce_update_1120_completed_at', time() );
		$variation_id = $this->create_variation_with_thumbnails( '77', '77' );

		$this->assertFalse( wc_update_1120_cleanup_inherited_variation_images() );
		$this->assertSame( '77', get_post_meta( $variation_id, '_thumbnail_id', true ), 'A value matching the parent after the one-time cleanup may be deliberate and must survive a replay.' );
	}

	/**
	 * @testdox wc_update_1120_cleanup_inherited_variation_images matches only the parent's canonical thumbnail, not stale duplicate rows.
	 */
	public function test_wc_update_1120_ignores_stale_duplicate_parent_thumbnail_rows() {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';
		update_option( 'woocommerce_db_version', '11.1.0' );
		$variation_id = $this->create_variation_with_thumbnails( '88', '77' );
		$parent_id    = wp_get_post_parent_id( $variation_id );
		add_post_meta( $parent_id, '_thumbnail_id', '77' );

		wc_update_1120_cleanup_inherited_variation_images();

		$this->assertSame( '77', get_post_meta( $variation_id, '_thumbnail_id', true ), 'A value matching only a stale duplicate parent row may be deliberate and must survive.' );
	}

	/**
	 * @testdox wc_update_1120_cleanup_inherited_variation_images skips stores upgrading from before the variation gallery existed.
	 */
	public function test_wc_update_1120_skips_stores_upgrading_from_before_10_9() {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';
		update_option( 'woocommerce_db_version', '10.8.0' );
		$variation_id = $this->create_variation_with_thumbnails( '77', '77' );

		$this->assertFalse( wc_update_1120_cleanup_inherited_variation_images() );
		$this->assertSame( '77', get_post_meta( $variation_id, '_thumbnail_id', true ), 'Stores never exposed to the bug must not be touched.' );
	}

	/**
	 * Create a variable product and return its first variation's ID, with the given thumbnail meta on parent and variation.
	 *
	 * @param string $parent_thumbnail_id    Meta value for the parent's _thumbnail_id.
	 * @param string $variation_thumbnail_id Meta value for the variation's _thumbnail_id.
	 * @return int
	 */
	private function create_variation_with_thumbnails( string $parent_thumbnail_id, string $variation_thumbnail_id ): int {
		$product      = WC_Helper_Product::create_variation_product();
		$variation_id = $product->get_children()[0];

		update_post_meta( $product->get_id(), '_thumbnail_id', $parent_thumbnail_id );
		update_post_meta( $variation_id, '_thumbnail_id', $variation_thumbnail_id );

		return $variation_id;
	}

	/**
	 * @testdox Migration rewrites stored stock notification emails in canonical form and leaves canonical rows alone.
	 */
	public function test_wc_update_11203_normalize_stock_notification_emails(): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$db_updates = WC_Install::get_db_update_callbacks();

		$this->assertArrayHasKey( '11.2.0', $db_updates );
		$this->assertContains( 'wc_update_11203_normalize_stock_notification_emails', $db_updates['11.2.0'] );

		$table = $wpdb->prefix . 'wc_stock_notifications';
		foreach ( array( 'Legacy@Example.com', " padded@example.com\t", 'canonical@example.com' ) as $email ) {
			$wpdb->insert(
				$table,
				array(
					'product_id'       => 1,
					'user_id'          => 0,
					'user_email'       => $email,
					'status'           => 'active',
					'date_created_gmt' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}

		$this->assertFalse( wc_update_11203_normalize_stock_notification_emails(), 'A table smaller than one batch should complete in a single run' );
		$this->assertFalse( get_option( 'woocommerce_update_11203_last_stock_notification_id' ), 'The cursor should be cleared on completion' );

		$emails = $wpdb->get_col( "SELECT user_email FROM {$table} WHERE product_id = 1 ORDER BY id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertSame( array( 'legacy@example.com', 'padded@example.com', 'canonical@example.com' ), $emails );
	}

	/**
	 * @testdox Migration resumes from the persisted cursor and leaves rows before it untouched.
	 */
	public function test_wc_update_11203_normalize_stock_notification_emails_resumes_from_cursor(): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$table = $wpdb->prefix . 'wc_stock_notifications';
		$ids   = array();
		foreach ( array( 'Before@Example.com', 'After@Example.com' ) as $email ) {
			$wpdb->insert(
				$table,
				array(
					'product_id'       => 1,
					'user_id'          => 0,
					'user_email'       => $email,
					'status'           => 'active',
					'date_created_gmt' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			$ids[] = $wpdb->insert_id;
		}

		update_option( 'woocommerce_update_11203_last_stock_notification_id', $ids[0], false );

		wc_update_11203_normalize_stock_notification_emails();

		$emails = $wpdb->get_col( "SELECT user_email FROM {$table} WHERE product_id = 1 ORDER BY id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertSame( array( 'Before@Example.com', 'after@example.com' ), $emails );
	}

	/**
	 * @testdox Migration stops at the first failed write, clears its cursor and does not request another run.
	 */
	public function test_wc_update_11203_normalize_stock_notification_emails_stops_on_failed_write(): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$table = $wpdb->prefix . 'wc_stock_notifications';
		foreach ( array( 'First@Example.com', 'Second@Example.com' ) as $email ) {
			$wpdb->insert(
				$table,
				array(
					'product_id'       => 1,
					'user_id'          => 0,
					'user_email'       => $email,
					'status'           => 'active',
					'date_created_gmt' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}

		$break_update = function ( $query ) use ( $table ) {
			return 0 === strpos( $query, "UPDATE `{$table}` SET `user_email`" ) ? "UPDATE `{$table}` SET `no_such_column` = 1" : $query;
		};
		add_filter( 'query', $break_update );
		$suppressed = $wpdb->suppress_errors();

		try {
			$this->assertFalse( wc_update_11203_normalize_stock_notification_emails(), 'A failed write should not request another run' );
		} finally {
			$wpdb->suppress_errors( $suppressed );
			remove_filter( 'query', $break_update );
		}

		$this->assertFalse( get_option( 'woocommerce_update_11203_last_stock_notification_id' ), 'The cursor should be cleared after a failed write' );

		$emails = $wpdb->get_col( "SELECT user_email FROM {$table} WHERE product_id = 1 ORDER BY id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertSame( array( 'First@Example.com', 'Second@Example.com' ), $emails, 'No row should be rewritten after the write fails' );
	}

	/**
	 * @testdox wc_update_1130_set_legacy_variation_price_hash_option sets the option when absent and skips when already set.
	 */
	public function test_wc_update_1130_set_legacy_variation_price_hash_option(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		// When the option does not exist, the migration must create it with 'yes'.
		delete_option( 'woocommerce_use_legacy_get_variations_price_hash' );
		wc_update_1130_set_legacy_variation_price_hash_option();
		$this->assertSame( 'yes', get_option( 'woocommerce_use_legacy_get_variations_price_hash' ), 'Migration must set "yes" for existing stores.' );

		// When the option already exists (e.g. new store set to 'no'), the migration must not overwrite it.
		update_option( 'woocommerce_use_legacy_get_variations_price_hash', 'no' );
		wc_update_1130_set_legacy_variation_price_hash_option();
		$this->assertSame( 'no', get_option( 'woocommerce_use_legacy_get_variations_price_hash' ), 'Migration must not overwrite an existing option.' );
	}

	/**
	 * @testdox wc_update_1130_delete_stock_notification_sync_notice_option deletes the old restock notice option.
	 */
	public function test_wc_update_1130_delete_stock_notification_sync_notice_option(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		update_option( 'wc_customer_stock_notifications_product_sync_notice', '<p>pending</p>' );
		wc_update_1130_delete_stock_notification_sync_notice_option();
		$this->assertFalse( get_option( 'wc_customer_stock_notifications_product_sync_notice' ) );
	}

	/**
	 * @testdox Migration backfills the payment method on order and refund rows, then clears its cursor, the report cache and the payment method filter cache.
	 */
	public function test_wc_update_1130_backfill_order_stats_payment_method(): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'cheque' );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		OrdersStatsDataStore::sync_order( $order->get_id() );

		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 10.00,
			)
		);
		$this->assertNotWPError( $refund );
		OrdersStatsDataStore::sync_order( $refund->get_id() );

		// A child order that is not a refund, such as a scheduled payment, has no gateway until it is paid.
		$child_order = wc_create_order( array( 'parent' => $order->get_id() ) );
		OrdersStatsDataStore::sync_order( $child_order->get_id() );

		$stats_table = $wpdb->prefix . 'wc_order_stats';

		$get_payment_method = function ( $order_id ) use ( $wpdb, $stats_table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is code-defined.
			return $wpdb->get_var( $wpdb->prepare( "SELECT payment_method FROM {$stats_table} WHERE order_id = %d", $order_id ) );
		};

		// Reproduce the rows as they were written before the column existed.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is code-defined.
		$wpdb->query( "UPDATE {$stats_table} SET payment_method = NULL" );
		$this->assertNull( $get_payment_method( $order->get_id() ), 'The order row should start without a payment method.' );

		// A wc-admin page load before the backfill ends caches the payment method filter without the gateway.
		wp_cache_delete( OrdersDataStore::ORDERS_PAYMENT_METHODS_ALL_CACHE_KEY, 'woocommerce_analytics' );
		$this->assertSame( array(), OrdersDataStore::get_all_payment_methods() );

		$cache_key        = 'wc_update_1130_payment_method_report';
		$version_key      = ReportsCache::VERSION_OPTION . '-transient-version';
		$original_version = get_transient( $version_key );
		set_transient( $version_key, 'stale-version' );

		try {
			ReportsCache::set( $cache_key, 'stale-value' );
			$this->assertSame( 'stale-value', ReportsCache::get( $cache_key ) );

			$batches = 0;
			while ( wc_update_1130_backfill_order_stats_payment_method() ) {
				++$batches;
				$this->assertLessThan( 10, $batches, 'The migration reschedules itself until every batch is done.' );
			}

			$this->assertFalse( ReportsCache::get( $cache_key ), 'The report rows cached without a payment method are invalidated on completion.' );
		} finally {
			delete_transient( $cache_key );
			if ( false === $original_version ) {
				delete_transient( $version_key );
			} else {
				set_transient( $version_key, $original_version );
			}
		}

		$this->assertSame( 'cheque', $get_payment_method( $order->get_id() ) );
		$this->assertSame( 'cheque', $get_payment_method( $refund->get_id() ), 'A refund takes the payment method of the order it refunds.' );
		$this->assertNull( $get_payment_method( $child_order->get_id() ), 'A child order that is not a refund does not take the payment method of its parent.' );
		$this->assertFalse( get_option( 'woocommerce_update_1130_last_payment_method_order_id' ), 'The cursor is cleared on completion.' );
		$this->assertSame( array( 'cheque' ), OrdersDataStore::get_all_payment_methods(), 'The payment method filter cached before the backfill ended is cleared on completion.' );
	}

	/**
	 * @testdox Migration carries its cursor between batches, so it reaches the rows past the first batch.
	 */
	public function test_wc_update_1130_backfill_order_stats_payment_method_in_batches(): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$stats_table = $wpdb->prefix . 'wc_order_stats';
		$cursor      = 'woocommerce_update_1130_last_payment_method_order_id';
		$date        = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is code-defined.
		$first_id = (int) $wpdb->get_var( "SELECT MAX(order_id) FROM {$stats_table}" ) + 1;
		$last_id  = $first_id + 500;

		// One full batch of rows and one row more. The cursor is under test, so the rows need no order behind them.
		for ( $order_id = $first_id; $order_id <= $last_id; $order_id++ ) {
			$wpdb->insert(
				$stats_table,
				array(
					'order_id'         => $order_id,
					'status'           => OrderInternalStatus::COMPLETED,
					'customer_id'      => 0,
					'date_created'     => $date,
					'date_created_gmt' => $date,
				),
				array( '%d', '%s', '%d', '%s', '%s' )
			);
		}

		// Start past the rows other tests may have left, so the batches hold only the rows above.
		update_option( $cursor, $first_id - 1, false );

		$this->assertTrue( wc_update_1130_backfill_order_stats_payment_method(), 'A full batch leaves work for another run.' );
		$this->assertSame( $first_id + 499, (int) get_option( $cursor ), 'The cursor is saved at the last id of the batch.' );

		$this->assertTrue( wc_update_1130_backfill_order_stats_payment_method(), 'The second batch resumes after the cursor.' );
		$this->assertSame( $last_id, (int) get_option( $cursor ), 'The second batch takes the row past the first batch.' );

		$this->assertFalse( wc_update_1130_backfill_order_stats_payment_method(), 'An empty batch ends the migration.' );
		$this->assertFalse( get_option( $cursor ), 'The cursor is cleared on completion.' );
	}

	/**
	 * @testdox Migration stops at a failed write, clears its cursor and leaves the row without a payment method.
	 */
	public function test_wc_update_1130_backfill_order_stats_payment_method_stops_on_failed_write(): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'cheque' );
		$order->save();
		OrdersStatsDataStore::sync_order( $order->get_id() );

		$stats_table = $wpdb->prefix . 'wc_order_stats';
		$cursor      = 'woocommerce_update_1130_last_payment_method_order_id';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is code-defined.
		$wpdb->query( "UPDATE {$stats_table} SET payment_method = NULL" );
		update_option( $cursor, $order->get_id() - 1, false );

		$break_update = function ( $query ) use ( $stats_table ) {
			return 0 === strpos( $query, "UPDATE {$stats_table} " ) ? "UPDATE {$stats_table} SET no_such_column = 1" : $query;
		};
		add_filter( 'query', $break_update );
		$suppressed = $wpdb->suppress_errors();

		try {
			$this->assertFalse( wc_update_1130_backfill_order_stats_payment_method(), 'A failed write does not request another run.' );
		} finally {
			$wpdb->suppress_errors( $suppressed );
			remove_filter( 'query', $break_update );
		}

		$this->assertFalse( get_option( $cursor ), 'The cursor saved by an earlier batch is cleared after a failed write.' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is code-defined.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT payment_method FROM {$stats_table} WHERE order_id = %d", $order->get_id() ), ARRAY_A );
		$this->assertSame( array( 'payment_method' => null ), $row, 'The row keeps a NULL payment method after a failed write.' );
	}

	/**
	 * @testdox wc_update_1142_delete_api_keys_for_deleted_users deletes an orphaned key while leaving a valid key untouched.
	 */
	public function test_wc_update_1142_delete_api_keys_for_deleted_users(): void {
		global $wpdb;

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$valid_user_id = $this->factory->user->create( array( 'role' => 'customer' ) );

		foreach ( array( $valid_user_id, $valid_user_id + 1 ) as $user_id ) {
			$wpdb->insert(
				$wpdb->prefix . 'woocommerce_api_keys',
				array(
					'user_id'         => $user_id,
					'description'     => 'Test key',
					'permissions'     => 'read',
					'consumer_key'    => wc_api_hash( 'ck_test_' . $user_id ),
					'consumer_secret' => 'cs_test',
					'truncated_key'   => 'ck_test',
				)
			);
		}

		wc_update_1142_delete_api_keys_for_deleted_users();

		$this->assertNotNull(
			$wpdb->get_var( $wpdb->prepare( "SELECT key_id FROM {$wpdb->prefix}woocommerce_api_keys WHERE user_id = %d", $valid_user_id ) ),
			'A key for a user that still exists must be left untouched.'
		);
		$this->assertNull(
			$wpdb->get_var( $wpdb->prepare( "SELECT key_id FROM {$wpdb->prefix}woocommerce_api_keys WHERE user_id = %d", $valid_user_id + 1 ) ),
			'A key for a user that no longer exists should be deleted.'
		);
	}

	/**
	 * @testdox wc_update_1122_remove_objects_from_default_attributes should remove stored objects without creating them and keep plain text that only looks like one.
	 */
	public function test_wc_update_1122_remove_objects_from_default_attributes(): void {
		global $wpdb;
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		ObjectInstantiationProbe::$was_unserialized = false;
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$stored = array(
			'object'     => serialize(
				array(
					'pa_color' => 'blue',
					'probe'    => new ObjectInstantiationProbe(),
				)
			),
			'unreadable' => 'a:1:{s:5:"probe";O:24:"ObjectInstantiationProbe":0:{}',
			'only'       => serialize( new ObjectInstantiationProbe() ),
			'broken'     => 'a:1:{s:4:"note";s:5:"TO: Größe";}',
			'text'       => serialize( array( 'note' => 'O:8:"stdClass":0:{}' ) ),
			'nested'     => serialize(
				array(
					'pa_color' => 'blue',
					'list'     => array( new ObjectInstantiationProbe() ),
				)
			),
			'recursive'  => 'a:2:{i:0;R:1;i:1;s:2:"O:";}',
		);
		// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$product_ids = array();
		foreach ( $stored as $label => $meta_value ) {
			$product_ids[ $label ] = wp_insert_post(
				array(
					'post_type'  => 'product',
					'post_title' => $label,
				)
			);
			// Stored directly, as only a corrupted row can hold an object.
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $product_ids[ $label ],
					'meta_key'   => '_default_attributes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $meta_value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
		}

		wc_update_1122_remove_objects_from_default_attributes();

		$read = fn( string $label ) => $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_default_attributes'", $product_ids[ $label ] ) );
		$this->assertFalse( ObjectInstantiationProbe::$was_unserialized, 'The migration must not create the stored objects' );
		$this->assertSame( serialize( array( 'pa_color' => 'blue' ) ), $read( 'object' ), 'Objects are removed and string defaults kept' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$this->assertNull( $read( 'unreadable' ), 'A row holding an object that cannot be decoded is deleted' );
		$this->assertNull( $read( 'only' ), 'A row that is only an object is deleted' );
		$this->assertSame( $stored['broken'], $read( 'broken' ), 'A row that cannot be decoded but holds no object is kept' );
		$this->assertSame( $stored['text'], $read( 'text' ), 'Text that only looks like an object is kept' );
		$this->assertSame( serialize( array( 'pa_color' => 'blue' ) ), $read( 'nested' ), 'Objects nested in arrays are removed' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$this->assertSame( $stored['recursive'], $read( 'recursive' ), 'A self-referencing row without objects is kept, and does not stop the migration' );
	}

	/**
	 * @testdox wc_update_1131_invalidate_postcode_match_caches makes ZIP+4 postcodes match zones and tax rates cached before the fix.
	 */
	public function test_wc_update_1131_invalidate_postcode_match_caches(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'Honolulu' );
		$zone->add_location( 'US', 'country' );
		$zone->add_location( '96801', 'postcode' );
		$zone->save();

		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Honolulu',
				'tax_rate_priority' => '1',
				'tax_rate_order'    => '1',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $rate_id, '96801' );

		// What a lookup before the fix cached for a ZIP+4 postcode: the fallback zone and no tax rate.
		wp_cache_set( WC_Cache_Helper::get_cache_prefix( 'shipping_zones' ) . 'wc_shipping_zone_' . md5( 'US++968011234' ), 0, 'shipping_zones' );
		wp_cache_set( WC_Cache_Helper::get_cache_prefix( 'taxes' ) . 'wc_tax_rates_' . md5( 'US+++968011234+' ), array(), 'taxes' );

		$package      = array(
			'destination' => array(
				'country'  => 'US',
				'state'    => '',
				'postcode' => '96801-1234',
			),
		);
		$tax_location = array(
			'country'  => 'US',
			'postcode' => '96801-1234',
		);

		$this->assertSame( 0, WC_Shipping_Zones::get_zone_matching_package( $package )->get_id(), 'The stale zone match is served before the update.' );
		$this->assertSame( array(), WC_Tax::find_rates( $tax_location ), 'The stale tax match is served before the update.' );

		wc_update_1131_invalidate_postcode_match_caches();

		$this->assertSame( $zone->get_id(), WC_Shipping_Zones::get_zone_matching_package( $package )->get_id() );
		$this->assertArrayHasKey( $rate_id, WC_Tax::find_rates( $tax_location ) );
	}

	/**
	 * @testdox wc_update_1131_invalidate_postcode_match_caches makes a cart calculate again the shipping rates it stored before the fix.
	 */
	public function test_wc_update_1131_invalidate_postcode_match_caches_recalculates_stored_package_rates(): void {
		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		$package = array(
			'contents'    => array(),
			'destination' => array(
				'country'  => 'US',
				'state'    => '',
				'postcode' => '96801-1234',
			),
		);

		// What a cart session stored before the fix: a rate from the zone the ZIP+4 postcode fell back to.
		WC()->shipping()->calculate_shipping_for_package( $package );
		$stored_rates          = WC()->session->get( 'shipping_for_package_0' );
		$stored_rates['rates'] = array( 'flat_rate:99' => new WC_Shipping_Rate( 'flat_rate:99', 'Fallback rate', 10, array(), 'flat_rate' ) );
		WC()->session->set( 'shipping_for_package_0', $stored_rates );

		$this->assertArrayHasKey( 'flat_rate:99', WC()->shipping()->calculate_shipping_for_package( $package )['rates'], 'The stored rate is served before the update.' );

		wc_update_1131_invalidate_postcode_match_caches();

		$this->assertArrayNotHasKey( 'flat_rate:99', WC()->shipping()->calculate_shipping_for_package( $package )['rates'], 'The rates are calculated again after the update.' );
	}
}
