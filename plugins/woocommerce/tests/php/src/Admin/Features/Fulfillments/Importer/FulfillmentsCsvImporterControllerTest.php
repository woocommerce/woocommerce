<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\Features\Fulfillments\Importer;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Admin\Features\Fulfillments\Importer\FulfillmentsCsvImporter;
use Automattic\WooCommerce\Admin\Features\Fulfillments\Importer\FulfillmentsCsvImporterController;
use Automattic\WooCommerce\Internal\Admin\Orders\PageController;
use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Tests\Admin\Features\Fulfillments\Helpers\FulfillmentsHelper;
use RuntimeException;
use WC_Unit_Test_Case;

/**
 * Tests for the FulfillmentsCsvImporterController class.
 */
class FulfillmentsCsvImporterControllerTest extends WC_Unit_Test_Case {

	private const HANDLE = 'wc-admin-fulfillments-importer';

	private const IMPORTER_ID = 'woocommerce_fulfillment_csv';

	private const MOUNT_POINT = '<div id="wc_fulfillments_importer_panel_container"></div>';

	/**
	 * The System Under Test.
	 *
	 * @var FulfillmentsCsvImporterController
	 */
	private $sut;

	/**
	 * Stub asset files and directories created by a test; removed in tearDown.
	 *
	 * @var string[]
	 */
	private $created_asset_paths = array();

	/**
	 * Values of the admin page globals before the test changed them.
	 *
	 * @var array<string, mixed>
	 */
	private $page_globals = array();

	/**
	 * Create the fulfillments tables once, outside the test transaction.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		FulfillmentsHelper::create_tables();
	}

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		FulfillmentsHelper::enable_fulfillments();
		$this->page_globals = array(
			'pagenow'            => $GLOBALS['pagenow'] ?? null,
			'plugin_page'        => $GLOBALS['plugin_page'] ?? null,
			'admin_page_hooks'   => $GLOBALS['admin_page_hooks'] ?? null,
			'submenu'            => $GLOBALS['submenu'] ?? null,
			'_registered_pages'  => $GLOBALS['_registered_pages'] ?? null,
			// add_submenu_page() writes this for a user who cannot open the screen.
			'_wp_submenu_nopriv' => $GLOBALS['_wp_submenu_nopriv'] ?? null,
		);
		$this->sut          = new FulfillmentsCsvImporterController();
	}

	/**
	 * Tear down process state the base classes do not reset.
	 */
	public function tearDown(): void {
		try {
			unset( $_GET['fulfillments_import_source'], $_GET['action'], $GLOBALS['wp_importers'][ self::IMPORTER_ID ] );
			foreach ( $this->page_globals as $name => $value ) {
				$GLOBALS[ $name ] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the value from setUp().
			}
			wp_dequeue_script( self::HANDLE );
			wp_deregister_script( self::HANDLE );
			wp_dequeue_style( self::HANDLE );
			wp_deregister_style( self::HANDLE );
			foreach ( array_reverse( $this->created_asset_paths ) as $path ) {
				if ( is_dir( $path ) ) {
					rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				} else {
					wp_delete_file( $path );
				}
			}
			$this->reset_container_replacements();
			$this->reset_container_resolutions();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * Log in as a new user with the given role.
	 *
	 * @param string $role Role slug.
	 */
	private function log_in_as( string $role ): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * Log in as a user who can open the orders screens but cannot manage WooCommerce.
	 */
	private function log_in_as_order_editor(): void {
		$user = $this->factory->user->create_and_get( array( 'role' => 'editor' ) );
		$user->add_cap( 'edit_shop_orders' );
		wp_set_current_user( $user->ID );
	}

	/**
	 * Load an orders screen for the given order storage.
	 *
	 * With HPOS the list and the single order share one screen id and differ by the `action` argument,
	 * which the page controller reads when it is set up.
	 *
	 * @param bool   $hpos   Whether orders are stored in the HPOS tables.
	 * @param string $screen `list` or `edit`.
	 */
	private function go_to_orders_screen( bool $hpos, string $screen ): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $hpos ? 'yes' : 'no' );

		if ( ! $hpos ) {
			set_current_screen( 'list' === $screen ? 'edit-shop_order' : 'shop_order' );
			return;
		}

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tearDown().
		$GLOBALS['pagenow']     = 'admin.php';
		$GLOBALS['plugin_page'] = 'wc-orders';
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		if ( 'edit' === $screen ) {
			$_GET['action'] = 'edit';
		}

		$page_controller = new PageController();
		$page_controller->setup();
		wc_get_container()->replace( PageController::class, $page_controller );
		$this->reset_container_resolutions();

		set_current_screen( 'woocommerce_page_wc-orders' );
	}

	/**
	 * Register the import screen the way WordPress does, so the controller learns its screen ID.
	 *
	 * WC_Admin_Menus registers the parent at priority 9, which is what names the screen's hook.
	 */
	private function register_importer_page(): void {
		$GLOBALS['admin_page_hooks']['woocommerce'] = 'woocommerce'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tearDown().
		$this->sut->handle_admin_menu();
	}

	/**
	 * Load the import screen, as WordPress sets it up for a submenu page of WooCommerce.
	 *
	 * @param bool $hpos Whether orders are stored in the HPOS tables.
	 */
	private function go_to_importer_page( bool $hpos = true ): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $hpos ? 'yes' : 'no' );
		$this->register_importer_page();

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tearDown().
		$GLOBALS['pagenow']     = 'admin.php';
		$GLOBALS['plugin_page'] = FulfillmentsCsvImporterController::PAGE_SLUG;
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited

		set_current_screen( 'woocommerce_page_' . FulfillmentsCsvImporterController::PAGE_SLUG );
	}

	/**
	 * Write a stub asset registry when the admin bundle is not built, as in the CI PHPUnit jobs.
	 * tearDown() removes every directory and file this creates.
	 *
	 * @param string $relative_path Asset file path under the admin dist folder.
	 */
	private function ensure_asset_registry( string $relative_path ): void {
		$file = WC_ADMIN_ABSPATH . WC_ADMIN_DIST_JS_FOLDER . $relative_path . '.asset.php';
		if ( is_readable( $file ) || is_readable( WC_ADMIN_ABSPATH . WC_ADMIN_DIST_JS_FOLDER . $relative_path . '.min.asset.php' ) ) {
			return;
		}

		$missing_dirs = array();
		$path         = dirname( $file );
		while ( ! is_dir( $path ) ) {
			array_unshift( $missing_dirs, $path );
			$path = dirname( $path );
		}
		$this->assertTrue( wp_mkdir_p( dirname( $file ) ), dirname( $file ) . ' should be writable for the stub asset registry' );
		$this->created_asset_paths = array_merge( $this->created_asset_paths, $missing_dirs );

		file_put_contents( $file, "<?php return array( 'dependencies' => array(), 'version' => 'test' );" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->created_asset_paths[] = $file;
	}

	/**
	 * Enqueue the importer as a shop manager and return its localized settings.
	 *
	 * @param bool $importer_page Whether to load the import screen rather than the orders list.
	 * @param bool $hpos          Whether orders are stored in the HPOS tables.
	 * @return array
	 */
	private function enqueue_and_get_settings( bool $importer_page = true, bool $hpos = true ): array {
		$this->ensure_asset_registry( 'wp-admin-scripts/fulfillments-importer' );
		$this->ensure_asset_registry( 'fulfillments-importer/style' );
		$this->log_in_as( 'shop_manager' );
		if ( $importer_page ) {
			$this->go_to_importer_page( $hpos );
		} else {
			$this->go_to_orders_screen( $hpos, 'list' );
		}

		$this->sut->handle_admin_enqueue_scripts();

		$data   = (string) wp_scripts()->get_data( self::HANDLE, 'data' );
		$prefix = 'var wcFulfillmentsImporterSettings = ';
		$this->assertStringStartsWith( $prefix, $data, 'The importer script should carry its settings' );

		return json_decode( rtrim( substr( $data, strlen( $prefix ) ), ';' ), true );
	}

	/**
	 * Capture what the import screen prints.
	 *
	 * @return string
	 */
	private function get_importer_page_output(): string {
		ob_start();
		$this->sut->render_importer_page();
		return (string) ob_get_clean();
	}

	/**
	 * @testdox Should print the heading and the mount point the wizard renders into.
	 */
	public function test_importer_page_prints_the_mount_point(): void {
		$output = $this->get_importer_page_output();

		$this->assertStringContainsString( self::MOUNT_POINT, $output, 'The wizard needs its mount point' );
		$this->assertStringContainsString( 'Import fulfillments', $output, 'The screen should be named before the script loads' );
	}

	/**
	 * @testdox Should remove the menu item on admin_head, not on admin_menu.
	 *
	 * The tests below drive the two methods directly, so only this one catches the screen being
	 * taken out of the menu before admin.php has resolved it.
	 */
	public function test_menu_item_removal_is_wired_to_admin_head(): void {
		$this->sut->register();

		$this->assertNotFalse( has_action( 'admin_head', array( $this->sut, 'handle_admin_head' ) ), 'The item has to survive until the screen has loaded' );
		$this->assertFalse( has_action( 'admin_menu', array( $this->sut, 'handle_admin_head' ) ), 'Removing it on admin_menu stops the screen loading at all' );
		$this->assertNotFalse( has_action( 'admin_menu', array( $this->sut, 'handle_admin_menu' ) ), 'The screen still has to be registered on admin_menu' );
	}

	/**
	 * @testdox Should register the import screen under WooCommerce and name its hook after that parent.
	 */
	public function test_page_is_registered_under_woocommerce(): void {
		$this->log_in_as( 'shop_manager' );

		$this->register_importer_page();

		$this->assertArrayHasKey(
			'woocommerce_page_' . FulfillmentsCsvImporterController::PAGE_SLUG,
			$GLOBALS['_registered_pages'],
			'The screen should hang off the WooCommerce menu'
		);
	}

	/**
	 * @testdox Should not register the screen for a user who cannot run the import.
	 *
	 * add_submenu_page() registers nothing when the current user lacks the capability, which is
	 * what keeps the screen, and the assets it needs, away from them.
	 */
	public function test_page_is_not_registered_for_a_user_who_cannot_run_the_import(): void {
		$this->log_in_as_order_editor();

		$this->register_importer_page();

		$this->assertArrayNotHasKey(
			'woocommerce_page_' . FulfillmentsCsvImporterController::PAGE_SLUG,
			$GLOBALS['_registered_pages'] ?? array(),
			'A user who cannot run the import must not reach the screen'
		);
	}

	/**
	 * @testdox Should leave the menu item in place until admin_head, which is what keeps the screen loading.
	 *
	 * admin.php finds a plugin page's parent, and with it the hook its callback is attached to, by
	 * looking the slug up in the submenu. Taken out any earlier, the screen dies with "The requested
	 * page does not exist."
	 */
	public function test_menu_item_is_removed_only_once_the_screen_has_loaded(): void {
		$this->log_in_as( 'shop_manager' );

		$this->register_importer_page();

		$this->assertContains(
			FulfillmentsCsvImporterController::PAGE_SLUG,
			wp_list_pluck( $GLOBALS['submenu']['woocommerce'] ?? array(), 2 ),
			'admin.php resolves the screen through the submenu, so the item has to still be there'
		);

		$this->sut->handle_admin_head();

		$this->assertNotContains(
			FulfillmentsCsvImporterController::PAGE_SLUG,
			wp_list_pluck( $GLOBALS['submenu']['woocommerce'] ?? array(), 2 ),
			'The screen is reached from the orders list and Tools > Import, not from the menu'
		);
	}

	/**
	 * @testdox Should resolve the screen the way admin.php does, with the menu item still in place.
	 */
	public function test_screen_resolves_to_the_callback_admin_php_would_run(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$this->log_in_as( 'shop_manager' );

		$this->go_to_importer_page();

		$this->assertSame(
			'woocommerce_page_' . FulfillmentsCsvImporterController::PAGE_SLUG,
			get_plugin_page_hook( FulfillmentsCsvImporterController::PAGE_SLUG, 'admin.php' ),
			'admin.php has to find the hook the screen callback is attached to'
		);
	}

	/**
	 * @testdox Should keep Orders highlighted while the import screen is open, for both order storages.
	 * @testWith [true, "wc-orders"]
	 *           [false, "edit.php?post_type=shop_order"]
	 *
	 * @param bool   $hpos     Whether orders are stored in the HPOS tables.
	 * @param string $expected Submenu slug that should be highlighted, as PageController and the
	 *                         `shop_order` post type register it.
	 */
	public function test_submenu_file_highlights_orders( bool $hpos, string $expected ): void {
		$this->log_in_as( 'shop_manager' );
		$this->go_to_importer_page( $hpos );

		$this->assertSame( $expected, $this->sut->handle_submenu_file( 'something-else' ) );
	}

	/**
	 * @testdox Should leave the highlighted submenu item alone on every other screen.
	 */
	public function test_submenu_file_is_untouched_elsewhere(): void {
		$this->log_in_as( 'shop_manager' );
		$this->register_importer_page();
		$this->go_to_orders_screen( true, 'list' );

		$this->assertSame( 'wc-orders', $this->sut->handle_submenu_file( 'wc-orders' ) );
		$this->assertNull( $this->sut->handle_submenu_file( null ) );
	}

	/**
	 * @testdox Should enqueue the script and the style on the import screen and localize what the wizard needs.
	 * @testWith [true, "admin.php?page=wc-orders"]
	 *           [false, "edit.php?post_type=shop_order"]
	 *
	 * @param bool   $hpos       Whether orders are stored in the HPOS tables.
	 * @param string $orders_url Orders list the screen should return to.
	 */
	public function test_enqueue_localizes_settings( bool $hpos, string $orders_url ): void {
		$settings = $this->enqueue_and_get_settings( true, $hpos );

		$this->assertTrue( wp_script_is( self::HANDLE, 'enqueued' ), 'The script should be enqueued' );
		$this->assertTrue( wp_style_is( self::HANDLE, 'enqueued' ), 'The style should be enqueued under its own handle' );
		// wp_localize_script casts every scalar value to a string.
		$this->assertSame( '/wc/v3/fulfillments/import', $settings['importRoute'] ?? null, 'The script should post to the import route' );
		$this->assertSame( (string) FulfillmentsCsvImporter::DEFAULT_CHUNK_SIZE, $settings['chunkSize'] ?? null, 'The script should get the default chunk size' );
		$this->assertSame( (string) FulfillmentsCsvImporter::MAX_IMPORT_ROWS, $settings['maxRows'] ?? null, 'The script should get the row limit' );
		$this->assertSame( admin_url( $orders_url ), $settings['ordersUrl'] ?? null, 'The screen should know the orders list it returns to' );
		$this->assertArrayNotHasKey( 'importerUrl', $settings, 'The screen does not link to itself' );
	}

	/**
	 * @testdox Should enqueue only the script on the orders list, carrying the link to the import screen.
	 */
	public function test_enqueue_on_the_orders_list_only_links_to_the_import_screen(): void {
		$settings = $this->enqueue_and_get_settings( false );

		$this->assertTrue( wp_script_is( self::HANDLE, 'enqueued' ), 'The orders list needs the script for its link' );
		$this->assertFalse( wp_style_is( self::HANDLE, 'enqueued' ), 'The wizard style belongs on the import screen only' );
		$this->assertSame(
			admin_url( 'admin.php?page=' . FulfillmentsCsvImporterController::PAGE_SLUG . '&fulfillments_import_source=orders_list' ),
			$settings['importerUrl'] ?? null,
			'The link should name the orders list as its source'
		);
		$this->assertArrayNotHasKey( 'importRoute', $settings, 'The orders list never runs an import' );
	}

	/**
	 * @testdox Should localize the chunk size a store sets through the filter.
	 */
	public function test_enqueue_localizes_the_filtered_chunk_size(): void {
		add_filter( 'woocommerce_fulfillments_csv_importer_chunk_size', fn() => 500 );

		$settings = $this->enqueue_and_get_settings();

		$this->assertSame( '500', $settings['chunkSize'], 'The script must request the chunk size the server allows' );
	}

	/**
	 * @testdox Should report only a source the screen knows, and otherwise report a direct visit.
	 * @testWith ["orders_list", "orders_list"]
	 *           ["tools_import", "tools_import"]
	 *           ["somewhere_else", "direct"]
	 *           [["orders_list"], "direct"]
	 *
	 * @param mixed  $value    Value of the query argument.
	 * @param string $expected Localized source.
	 */
	public function test_enqueue_localizes_the_source( $value, string $expected ): void {
		$_GET['fulfillments_import_source'] = $value;

		$settings = $this->enqueue_and_get_settings();

		$this->assertSame( $expected, $settings['source'], 'A bookmark or an unknown source is a direct visit' );
	}

	/**
	 * @testdox Should report a direct visit when the request names no source.
	 */
	public function test_enqueue_localizes_a_direct_visit(): void {
		$settings = $this->enqueue_and_get_settings();

		$this->assertSame( 'direct', $settings['source'] );
	}

	/**
	 * @testdox Should load the right-to-left style file and the script translations.
	 */
	public function test_enqueue_sets_up_rtl_and_translations(): void {
		$this->enqueue_and_get_settings();

		$this->assertSame( 'replace', wp_styles()->get_data( self::HANDLE, 'rtl' ), 'A right-to-left site should get the -rtl style file' );
		$this->assertSame( 'woocommerce', wp_scripts()->registered[ self::HANDLE ]->textdomain, 'The script strings should be translatable' );
	}

	/**
	 * @testdox Should enqueue nothing on the single order screen, or for a user who cannot run the import.
	 * @testWith ["single order screen", true, false]
	 *           ["orders list", false, false]
	 *           ["import screen", false, true]
	 *
	 * @param string $label         Screen and user under test, for the failure message.
	 * @param bool   $can_manage    Whether the current user can manage WooCommerce.
	 * @param bool   $importer_page Whether to load the import screen rather than the orders list.
	 */
	public function test_enqueue_skips_other_screens_and_users( string $label, bool $can_manage, bool $importer_page ): void {
		$this->ensure_asset_registry( 'wp-admin-scripts/fulfillments-importer' );
		$this->ensure_asset_registry( 'fulfillments-importer/style' );
		if ( $can_manage ) {
			$this->log_in_as( 'shop_manager' );
		} else {
			$this->log_in_as_order_editor();
		}
		if ( $importer_page ) {
			$this->go_to_importer_page();
		} else {
			$this->go_to_orders_screen( true, $can_manage ? 'edit' : 'list' );
		}

		$this->sut->handle_admin_enqueue_scripts();

		$this->assertFalse( wp_script_is( self::HANDLE, 'enqueued' ), "The script must not load on the {$label}" );
		$this->assertFalse( wp_style_is( self::HANDLE, 'enqueued' ), "The style must not load on the {$label}" );
	}

	/**
	 * @testdox Should list the importer under Tools > Import for users who can run it.
	 * @testWith ["shop_manager", true, true]
	 *           ["shop_manager", false, false]
	 *           ["editor", true, false]
	 *
	 * @param string $role            Role of the current user.
	 * @param bool   $importers_load  Whether WordPress is loading importers.
	 * @param bool   $expected        Whether the importer should be listed.
	 */
	public function test_importer_is_listed_for_users_who_can_run_it( string $role, bool $importers_load, bool $expected ): void {
		require_once ABSPATH . 'wp-admin/includes/import.php';
		if ( $importers_load ) {
			Constants::set_constant( 'WP_LOAD_IMPORTERS', true );
		}
		$this->log_in_as( $role );

		$this->sut->handle_admin_init();

		$this->assertSame( $expected, isset( $GLOBALS['wp_importers'][ self::IMPORTER_ID ] ), "Listing for a {$role}" );
	}

	/**
	 * @testdox Should not list the importer for a user who can manage WooCommerce but cannot open the orders list.
	 */
	public function test_importer_is_not_listed_for_users_who_cannot_open_the_orders_list(): void {
		require_once ABSPATH . 'wp-admin/includes/import.php';
		Constants::set_constant( 'WP_LOAD_IMPORTERS', true );
		$user = $this->factory->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'manage_woocommerce' );
		$user->add_cap( 'import' );
		wp_set_current_user( $user->ID );

		$this->sut->handle_admin_init();

		$this->assertFalse( isset( $GLOBALS['wp_importers'][ self::IMPORTER_ID ] ), '"Run Importer" would lead to an orders list the user cannot open' );
	}

	/**
	 * @testdox Should list the source argument as removable, and leave other filter values alone.
	 */
	public function test_source_argument_is_removable(): void {
		$this->sut->register();

		$this->assertContains( 'fulfillments_import_source', wp_removable_query_args(), 'A reload of the screen must not report it opening again' );
		$this->assertSame( 'not-an-array', $this->sut->handle_removable_query_args( 'not-an-array' ), 'A value another plugin broke should pass through unchanged' );
	}

	/**
	 * @testdox Should send "Run Importer" to the import screen, naming Tools > Import as its source.
	 */
	public function test_run_importer_redirects_to_the_import_screen(): void {
		// Stops the request before the exit that follows the redirect.
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new RuntimeException( esc_url_raw( $location ) );
			}
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( admin_url( 'admin.php?page=' . FulfillmentsCsvImporterController::PAGE_SLUG . '&fulfillments_import_source=tools_import' ) );

		$this->sut->handle_load_importer();
	}

	/**
	 * @testdox Should print a link to the import screen as the Tools > Import placeholder body.
	 */
	public function test_importer_placeholder_links_to_the_import_screen(): void {
		ob_start();
		$this->sut->render_importer_link();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString(
			'href="' . esc_url( admin_url( 'admin.php?page=' . FulfillmentsCsvImporterController::PAGE_SLUG . '&fulfillments_import_source=tools_import' ) ) . '"',
			$output,
			'The placeholder should link to the import screen'
		);
	}
}
