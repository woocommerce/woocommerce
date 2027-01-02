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
	 * Request URI before the test changed it.
	 *
	 * @var string|null
	 */
	private $request_uri;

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
			'pagenow'     => $GLOBALS['pagenow'] ?? null,
			'plugin_page' => $GLOBALS['plugin_page'] ?? null,
		);
		$this->request_uri  = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Kept as is and restored in tearDown().
		$this->sut          = new FulfillmentsCsvImporterController();
	}

	/**
	 * Tear down process state the base classes do not reset.
	 */
	public function tearDown(): void {
		try {
			unset( $_GET['fulfillments_importer'], $_GET['action'], $GLOBALS['wp_importers'][ self::IMPORTER_ID ] );
			$_SERVER['REQUEST_URI'] = $this->request_uri;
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
	 * Enqueue the importer on the HPOS orders list as a shop manager and return its localized settings.
	 *
	 * @return array
	 */
	private function enqueue_and_get_settings(): array {
		$this->ensure_asset_registry( 'wp-admin-scripts/fulfillments-importer' );
		$this->ensure_asset_registry( 'fulfillments-importer/style' );
		$this->log_in_as( 'shop_manager' );
		$this->go_to_orders_screen( true, 'list' );

		$this->sut->handle_admin_enqueue_scripts();

		$data   = (string) wp_scripts()->get_data( self::HANDLE, 'data' );
		$prefix = 'var wcFulfillmentsImporterSettings = ';
		$this->assertStringStartsWith( $prefix, $data, 'The importer script should carry its settings' );

		return json_decode( rtrim( substr( $data, strlen( $prefix ) ), ';' ), true );
	}

	/**
	 * Capture what the mount point callback prints.
	 *
	 * @return string
	 */
	private function get_mount_point_output(): string {
		ob_start();
		$this->sut->handle_admin_footer();
		return (string) ob_get_clean();
	}

	/**
	 * @testdox Should print the mount point on the orders list only, for both order storages.
	 * @testWith [true, "list", true]
	 *           [true, "edit", false]
	 *           [false, "list", true]
	 *           [false, "edit", false]
	 *
	 * @param bool   $hpos     Whether orders are stored in the HPOS tables.
	 * @param string $screen   Orders screen to load.
	 * @param bool   $expected Whether the mount point should be printed.
	 */
	public function test_mount_point_is_printed_on_the_orders_list_only( bool $hpos, string $screen, bool $expected ): void {
		$this->log_in_as( 'shop_manager' );
		$this->go_to_orders_screen( $hpos, $screen );

		$this->assertSame( $expected ? self::MOUNT_POINT : '', $this->get_mount_point_output(), "Orders {$screen} screen with HPOS " . ( $hpos ? 'on' : 'off' ) );
	}

	/**
	 * @testdox Should print no mount point on other admin screens.
	 */
	public function test_mount_point_is_not_printed_on_other_screens(): void {
		$this->log_in_as( 'shop_manager' );
		set_current_screen( 'dashboard' );

		$this->assertSame( '', $this->get_mount_point_output(), 'The dashboard must not get the importer' );
	}

	/**
	 * @testdox Should print no mount point for users who cannot manage WooCommerce.
	 */
	public function test_mount_point_requires_manage_woocommerce(): void {
		$this->log_in_as_order_editor();
		$this->go_to_orders_screen( true, 'list' );

		$this->assertSame( '', $this->get_mount_point_output(), 'A user who cannot run the import must not get the importer' );
	}

	/**
	 * @testdox Should enqueue the script and the style and localize the route, chunk size and row limit.
	 */
	public function test_enqueue_localizes_settings(): void {
		$settings = $this->enqueue_and_get_settings();

		$this->assertTrue( wp_script_is( self::HANDLE, 'enqueued' ), 'The script should be enqueued' );
		$this->assertTrue( wp_style_is( self::HANDLE, 'enqueued' ), 'The style should be enqueued under its own handle' );
		// wp_localize_script casts every scalar value to a string.
		$this->assertSame( '/wc/v3/fulfillments/import', $settings['importRoute'] ?? null, 'The script should post to the import route' );
		$this->assertSame( (string) FulfillmentsCsvImporter::DEFAULT_CHUNK_SIZE, $settings['chunkSize'] ?? null, 'The script should get the default chunk size' );
		$this->assertSame( (string) FulfillmentsCsvImporter::MAX_IMPORT_ROWS, $settings['maxRows'] ?? null, 'The script should get the row limit' );
		$this->assertSame( '', $settings['autoOpen'] ?? null, 'The wizard should not open without the query argument' );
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
	 * @testdox Should set the auto-open flag only when the request carries fulfillments_importer=open.
	 * @testWith ["open", "1"]
	 *           ["closed", ""]
	 *           [["open"], ""]
	 *
	 * @param mixed  $value    Value of the query argument.
	 * @param string $expected Localized flag.
	 */
	public function test_enqueue_localizes_the_auto_open_flag( $value, string $expected ): void {
		$_GET['fulfillments_importer'] = $value;

		$settings = $this->enqueue_and_get_settings();

		$this->assertSame( $expected, $settings['autoOpen'], 'Only fulfillments_importer=open opens the wizard' );
	}

	/**
	 * @testdox Should take the auto-open argument out of the request URI, which the list table builds its links from.
	 */
	public function test_enqueue_removes_the_auto_open_argument_from_the_request_uri(): void {
		$_GET['fulfillments_importer'] = 'open';
		$_SERVER['REQUEST_URI']        = '/wp-admin/admin.php?page=wc-orders&fulfillments_importer=open&paged=2';

		$this->enqueue_and_get_settings();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared with the expected value only.
		$this->assertSame( '/wp-admin/admin.php?page=wc-orders&paged=2', $_SERVER['REQUEST_URI'], 'Sort links and the bulk action referer must not open the wizard again' );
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
	 * @testdox Should enqueue nothing on the single order screen or for users who cannot manage WooCommerce.
	 * @testWith [true, "edit"]
	 *           [false, "list"]
	 *
	 * @param bool   $can_manage Whether the current user can manage WooCommerce.
	 * @param string $screen     Orders screen to load.
	 */
	public function test_enqueue_skips_other_screens_and_users( bool $can_manage, string $screen ): void {
		$this->ensure_asset_registry( 'wp-admin-scripts/fulfillments-importer' );
		$this->ensure_asset_registry( 'fulfillments-importer/style' );
		if ( $can_manage ) {
			$this->log_in_as( 'shop_manager' );
		} else {
			$this->log_in_as_order_editor();
		}
		$this->go_to_orders_screen( true, $screen );

		$this->sut->handle_admin_enqueue_scripts();

		$this->assertFalse( wp_script_is( self::HANDLE, 'enqueued' ), "The script must not load on the orders {$screen} screen" );
		$this->assertFalse( wp_style_is( self::HANDLE, 'enqueued' ), "The style must not load on the orders {$screen} screen" );
	}

	/**
	 * @testdox Should list the auto-open argument as removable and leave other filter values alone.
	 */
	public function test_auto_open_argument_is_removable(): void {
		$this->assertContains( 'fulfillments_importer', wp_removable_query_args(), 'WordPress should strip the argument from the address bar' );
		$this->assertSame( 'not-an-array', $this->sut->handle_removable_query_args( 'not-an-array' ), 'A value another plugin broke should pass through unchanged' );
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
	 * @testdox Should send "Run Importer" to the orders list of the active order storage with the wizard open.
	 * @testWith [true, "admin.php?page=wc-orders&fulfillments_importer=open"]
	 *           [false, "edit.php?post_type=shop_order&fulfillments_importer=open"]
	 *
	 * @param bool   $hpos     Whether orders are stored in the HPOS tables.
	 * @param string $expected Orders list path the request should be sent to.
	 */
	public function test_run_importer_redirects_to_the_orders_list( bool $hpos, string $expected ): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $hpos ? 'yes' : 'no' );
		// Stops the request before the exit that follows the redirect.
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new RuntimeException( esc_url_raw( $location ) );
			}
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( admin_url( $expected ) );

		$this->sut->handle_load_importer();
	}

	/**
	 * @testdox Should print a link to the orders list of the active order storage as the importer page body.
	 * @testWith [true, "admin.php?page=wc-orders&fulfillments_importer=open"]
	 *           [false, "edit.php?post_type=shop_order&fulfillments_importer=open"]
	 *
	 * @param bool   $hpos     Whether orders are stored in the HPOS tables.
	 * @param string $expected Orders list path the page should link to.
	 */
	public function test_importer_page_links_to_the_orders_list( bool $hpos, string $expected ): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $hpos ? 'yes' : 'no' );

		ob_start();
		$this->sut->render_importer_link();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'href="' . esc_url( admin_url( $expected ) ) . '"', $output, 'The page should link to the orders list with the wizard open' );
	}
}
