<?php
/**
 * Customize Site Health recommendations for WooCommerce.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin;

use Automattic\WooCommerce\Enums\DefaultCustomerAddress;
use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register as Download_Directories;
use Automattic\WooCommerce\Internal\Utilities\FilesystemUtil;
use Automattic\WooCommerce\Internal\Utilities\ProductUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Exception;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use UnexpectedValueException;
use WC_Admin_Notices;
use WC_Admin_Status;
use WC_Helper_Updater;
use WC_Install;
use WC_Order_Query;
use WC_Product_Query;

defined( 'ABSPATH' ) || exit;

/**
 * SiteHealth class.
 */
class SiteHealth {
	/**
	 * REST API namespace for tests that Site Health runs asynchronously.
	 */
	private const REST_NAMESPACE = 'wc-site-health/v1';

	/**
	 * Minimum order metadata rows before the table size check can recommend investigation.
	 */
	private const ORDER_META_ROW_COUNT_THRESHOLD = 1000000;

	/**
	 * Minimum metadata rows per order before the table size check can recommend investigation.
	 */
	private const ORDER_META_ROWS_PER_ORDER_THRESHOLD = 200;

	/**
	 * Class instance.
	 *
	 * @var SiteHealth instance
	 */
	protected static $instance = null;

	/**
	 * Get class instance.
	 */
	public static function get_instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook into WooCommerce.
	 */
	public function __construct() {
		add_filter( 'site_status_should_suggest_persistent_object_cache', array( $this, 'should_suggest_persistent_object_cache' ) );
		add_filter( 'site_status_tests', array( $this, 'handle_site_status_tests' ) );
		add_action( 'rest_api_init', array( $this, 'register_async_test_routes' ) );
	}

	/**
	 * Register WooCommerce Site Health status tests.
	 *
	 * @internal
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function handle_site_status_tests( $tests ) {
		$tests['direct'] = $tests['direct'] ?? array();
		$tests['async']  = $tests['async'] ?? array();

		foreach ( $this->get_woocommerce_site_health_tests() as $test_id => $test ) {
			$run = function () use ( $test_id ) {
				return $this->run_test( $test_id );
			};

			if ( empty( $test['async'] ) ) {
				$tests['direct'][ $test_id ] = array(
					'label'     => $test['label'],
					'test'      => $run,
					'skip_cron' => $test['skip_cron'] ?? true,
				);
				continue;
			}

			$tests['async'][ $test_id ] = array(
				'label'             => $test['label'],
				'test'              => rest_url( self::REST_NAMESPACE . '/tests/' . $this->get_async_test_route( $test_id ) ),
				'has_rest'          => true,
				'async_direct_test' => $run,
				'skip_cron'         => true,
			);
		}

		return $tests;
	}

	/**
	 * Register REST API routes for the tests that Site Health runs asynchronously.
	 *
	 * @internal
	 */
	public function register_async_test_routes(): void {
		foreach ( $this->get_woocommerce_site_health_tests() as $test_id => $test ) {
			if ( empty( $test['async'] ) ) {
				continue;
			}

			register_rest_route(
				self::REST_NAMESPACE,
				'/tests/' . $this->get_async_test_route( $test_id ),
				array(
					'methods'             => 'GET',
					'callback'            => function () use ( $test_id ) {
						/**
						 * This filter is documented in wp-admin/includes/class-wp-site-health.php
						 *
						 * Core runs it for direct tests only, so apply it here for tests moved to async.
						 *
						 * @since 5.3.0
						 */
						return rest_ensure_response( apply_filters( 'site_status_test_result', $this->run_test( $test_id ) ) );
					},
					'permission_callback' => function () {
						return current_user_can( 'view_site_health_checks' );
					},
				)
			);
		}
	}

	/**
	 * Get the REST API route segment for an asynchronous test.
	 *
	 * @param string $test_id Site Health test ID.
	 * @return string
	 */
	private function get_async_test_route( string $test_id ): string {
		return str_replace( '_', '-', $test_id );
	}

	/**
	 * Run a registered WooCommerce Site Health test by ID.
	 *
	 * @param string $test_id Site Health test ID.
	 * @return array
	 */
	public function run_test( string $test_id ): array {
		$tests = $this->get_woocommerce_site_health_tests();

		if ( ! isset( $tests[ $test_id ] ) ) {
			return array();
		}

		$test         = $tests[ $test_id ];
		$check_result = ( $test['check'] )();

		if ( is_array( $check_result ) ) {
			$context = $check_result;
			$is_good = empty( $check_result );
		} else {
			$context = null;
			$is_good = (bool) $check_result;
		}

		$data        = $is_good ? $test['good'] : $test['fail'];
		$label       = is_callable( $data['label'] )
			? ( $data['label'] )( $context )
			: $data['label'];
		$status      = $is_good ? 'good' : ( $data['status'] ?? 'recommended' );
		$status      = is_callable( $status )
			? $status( $context )
			: $status;
		$description = is_callable( $data['description'] )
			? ( $data['description'] )( $context )
			: $data['description'];

		$actions_html = '';
		if ( ! $is_good && ! empty( $data['actions'] ) ) {
			foreach ( $data['actions'] as $action ) {
				$url = is_callable( $action['url'] ) ? ( $action['url'] )( $context ) : $action['url'];

				if ( empty( $url ) ) {
					continue;
				}

				$actions_html .= $this->get_site_health_action( $url, $action['label'], ! empty( $action['new_tab'] ) );
			}
		}

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => 'security' === $test['badge'] ? __( 'Security', 'woocommerce' ) : __( 'Performance', 'woocommerce' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => $actions_html,
			'test'        => $test_id,
		);
	}

	/**
	 * Get the registry of WooCommerce Site Health tests.
	 *
	 * Each entry describes one test:
	 *   - label: visible test name in Site Health.
	 *   - badge: 'security' or 'performance'.
	 *   - async: optional; true to run the test after the page loads, for checks that make loopback requests.
	 *   - check: callable returning bool (true = good) or array (empty = good, otherwise context for description/actions).
	 *   - skip_cron: whether to exclude a direct test from scheduled checks (defaults to true).
	 *   - good: result data when the check passes (label, description).
	 *   - fail: result data when the check fails (status defaults to 'recommended', label, description, optional actions).
	 *     Label, status, and description may be callables that receive the check context. An action URL may be a callable
	 *     too; the action is left out when it returns an empty value.
	 *
	 * @return array<string, array>
	 */
	protected function get_woocommerce_site_health_tests(): array {
		$tests = array(
			'woocommerce_secure_connection'            => array(
				'label' => __( 'WooCommerce secure connection', 'woocommerce' ),
				'badge' => 'security',
				'check' => array( $this, 'is_store_using_secure_connection' ),
				'good'  => array(
					'label'       => __( 'WooCommerce store uses a secure connection', 'woocommerce' ),
					'description' => __( 'Customer data is protected by HTTPS on your store pages.', 'woocommerce' ),
				),
				'fail'  => array(
					'status'      => 'critical',
					'label'       => __( 'WooCommerce store is not using a secure connection', 'woocommerce' ),
					'description' => __( 'WooCommerce strongly recommends serving your entire store over HTTPS to help keep customer data secure.', 'woocommerce' ),
					'actions'     => array(
						array(
							'url'     => 'https://woocommerce.com/document/ssl-and-https/',
							'label'   => __( 'Learn more about HTTPS', 'woocommerce' ),
							'new_tab' => true,
						),
					),
				),
			),
			'woocommerce_uploads_directory_protection' => array(
				'label' => __( 'WooCommerce uploads directory protection', 'woocommerce' ),
				'badge' => 'security',
				'async' => true,
				'check' => array( $this, 'is_uploads_directory_protected' ),
				'good'  => array(
					'label'       => __( 'WooCommerce uploads directory is protected', 'woocommerce' ),
					'description' => function () {
						return $this->uses_redirect_download_method()
							? __( 'The directory used for downloadable product files is not browsable from the web.', 'woocommerce' )
							: __( 'Files in the WooCommerce uploads directory cannot be accessed directly from the web.', 'woocommerce' );
					},
				),
				'fail'  => array(
					'status'      => function ( ?array $context ) {
						return empty( $context['unverified'] ) && empty( $context['nothing_stored'] ) ? 'critical' : 'recommended';
					},
					'label'       => function ( ?array $context ) {
						if ( ! empty( $context['unverified'] ) ) {
							return __( 'WooCommerce could not verify uploads directory protection', 'woocommerce' );
						}

						if ( ! empty( $context['nothing_stored'] ) ) {
							return __( 'WooCommerce uploads directory is not protected', 'woocommerce' );
						}

						return $this->uses_redirect_download_method()
							? __( 'WooCommerce uploads directory is browsable from the web', 'woocommerce' )
							: __( 'Files in the WooCommerce uploads directory can be accessed directly from the web', 'woocommerce' );
					},
					'description' => function ( ?array $context ) {
						if ( $this->uses_redirect_download_method() ) {
							return ! empty( $context['unverified'] )
								? __( 'WooCommerce could not confirm whether the WooCommerce uploads directory can be browsed from the web. This happens when WooCommerce cannot create a test folder in the directory, a test request to your site fails, a firewall or other page answers instead, or uploads are served from somewhere else, such as a CDN or behind a login. Try again later.', 'woocommerce' ) . $this->get_manual_check_hint()
								: __( 'Directory browsing can expose downloadable product files. Configure your web server to prevent directory indexing for the WooCommerce uploads directory.', 'woocommerce' ) . $this->get_ignored_htaccess_hint();
						}

						if ( ! empty( $context['unverified'] ) ) {
							return __( 'WooCommerce could not confirm whether downloadable product files can be accessed directly from the web. This happens when test files cannot be written to the uploads directory, a test request to your site fails, a firewall or other page answers instead, or uploads are served from somewhere else, such as a CDN or behind a login. Try again later.', 'woocommerce' ) . $this->get_manual_check_hint();
						}

						if ( ! empty( $context['products_unknown'] ) ) {
							return __( 'Your web server does not block direct access to the WooCommerce uploads directory. Nothing is stored there right now, but WooCommerce could not check whether your store has downloadable products because product data is being updated. Check again once the update finishes, and block direct access to this directory before you sell downloadable products.', 'woocommerce' ) . $this->get_uploads_exposure_hint( $context );
						}

						if ( ! empty( $context['nothing_stored'] ) ) {
							return __( 'Your web server does not block direct access to the WooCommerce uploads directory. Your store has no downloadable products and nothing stored there is at risk right now, but files added later would be. Block direct access to this directory before you sell downloadable products.', 'woocommerce' ) . $this->get_uploads_exposure_hint( $context );
						}

						if ( ! empty( $context['rewritten'] ) ) {
							return __( 'Your web server blocks the normal URLs of files in the WooCommerce uploads directory, but anyone can still download them, such as downloadable product files, by adding an extra folder name to the URL. The WordPress multisite rewrite rules in many NGINX configurations allow this. Configure your web server to block these URLs too.', 'woocommerce' );
						}

						return __( 'Anyone with the URL of a file in the WooCommerce uploads directory, such as a downloadable product file, can download it. Configure your web server to block direct access to this directory.', 'woocommerce' ) . $this->get_ignored_htaccess_hint();
					},
					'actions'     => array(
						array(
							'url'     => 'https://woocommerce.com/document/digital-downloadable-product-handling/#protecting-your-uploads-directory',
							'label'   => __( 'Learn how to protect downloads', 'woocommerce' ),
							'new_tab' => true,
						),
						array(
							'url'     => fn( ?array $context ) => empty( $context['unverified'] ) && ! empty( $GLOBALS['is_apache'] )
								? 'https://developer.woocommerce.com/docs/code-snippets/using_apache_server_to_protect_your_uploads_directory/'
								: '',
							'label'   => __( 'Apache configuration guide', 'woocommerce' ),
							'new_tab' => true,
						),
						array(
							'url'     => function ( ?array $context ) {
								if ( ! empty( $context['rewritten'] ) ) {
									return 'https://developer.woocommerce.com/docs/code-snippets/using_nginx_server_to_protect_your_uploads_directory/#configurations-with-wordpress-multisite-rewrite-rules';
								}

								return empty( $context['unverified'] ) && ! empty( $GLOBALS['is_nginx'] )
									? 'https://developer.woocommerce.com/docs/code-snippets/using_nginx_server_to_protect_your_uploads_directory/'
									: '';
							},
							'label'   => __( 'NGINX configuration guide', 'woocommerce' ),
							'new_tab' => true,
						),
						array(
							'url'     => fn( ?array $context ) => empty( $context['unverified'] ) ? '' : $this->get_uploads_protection_check_guide_url(),
							'label'   => __( 'How to check it yourself', 'woocommerce' ),
							'new_tab' => true,
						),
					),
				),
			),
			'woocommerce_template_overrides'           => array(
				'label' => __( 'WooCommerce template overrides', 'woocommerce' ),
				'badge' => 'performance',
				'check' => fn() => ! $this->has_outdated_template_overrides(),
				'good'  => array(
					'label'       => __( 'WooCommerce template overrides are up to date', 'woocommerce' ),
					'description' => __( 'The active theme does not contain outdated WooCommerce template overrides.', 'woocommerce' ),
				),
				'fail'  => array(
					'label'       => __( 'Your theme contains outdated WooCommerce template overrides', 'woocommerce' ),
					'description' => __( 'Outdated template overrides may not be compatible with the current version of WooCommerce.', 'woocommerce' ),
					'actions'     => array(
						array(
							'url'   => admin_url( 'admin.php?page=wc-status#status-table-templates' ),
							'label' => __( 'View affected templates', 'woocommerce' ),
						),
						array(
							'url'     => 'https://woocommerce.com/document/template-structure/',
							'label'   => __( 'Learn more about templates', 'woocommerce' ),
							'new_tab' => true,
						),
					),
				),
			),
			'woocommerce_maxmind_geolocation'          => array(
				'label' => __( 'WooCommerce MaxMind geolocation', 'woocommerce' ),
				'badge' => 'performance',
				'check' => fn() => ! $this->needs_maxmind_license_key(),
				'good'  => array(
					'label'       => __( 'WooCommerce geolocation is configured', 'woocommerce' ),
					'description' => __( 'Your store does not require further MaxMind geolocation configuration.', 'woocommerce' ),
				),
				'fail'  => array(
					'label'       => __( 'WooCommerce geolocation needs a MaxMind license key', 'woocommerce' ),
					'description' => __( 'A MaxMind license key is required when the default customer location uses geolocation.', 'woocommerce' ),
					'actions'     => array(
						array(
							'url'   => admin_url( 'admin.php?page=wc-settings&tab=integration&section=maxmind_geolocation' ),
							'label' => __( 'Configure MaxMind geolocation', 'woocommerce' ),
						),
						array(
							'url'   => admin_url( 'admin.php?page=wc-settings&tab=general' ),
							'label' => __( 'Change default customer location', 'woocommerce' ),
						),
					),
				),
			),
			'woocommerce_download_method'              => array(
				'label' => __( 'WooCommerce download method', 'woocommerce' ),
				'badge' => 'security',
				'check' => fn() => 'redirect' !== get_option( 'woocommerce_file_download_method' ),
				'good'  => array(
					'label'       => __( 'WooCommerce uses a supported download method', 'woocommerce' ),
					'description' => __( 'Your store is not configured to use the deprecated Redirect only download method.', 'woocommerce' ),
				),
				'fail'  => array(
					'label'       => __( 'WooCommerce is using the deprecated Redirect only download method', 'woocommerce' ),
					'description' => __( 'Redirect only is deprecated for downloadable products. Choose a different download method, or allow redirects only as a fallback.', 'woocommerce' ),
					'actions'     => array(
						array(
							'url'   => admin_url( 'admin.php?page=wc-settings&tab=products&section=downloadable' ),
							'label' => __( 'Review download settings', 'woocommerce' ),
						),
					),
				),
			),
			'woocommerce_database_tables'              => array(
				'label' => __( 'WooCommerce database tables', 'woocommerce' ),
				'badge' => 'performance',
				'check' => fn() => WC_Install::get_missing_base_tables(),
				'good'  => array(
					'label'       => __( 'WooCommerce database tables are present', 'woocommerce' ),
					'description' => __( 'All required WooCommerce database tables exist.', 'woocommerce' ),
				),
				'fail'  => array(
					'status'      => 'critical',
					'label'       => __( 'WooCommerce database tables are missing', 'woocommerce' ),
					'description' => fn( array $missing_tables ) => sprintf(
						/* translators: %s: Comma-separated list of missing database tables. */
						__( 'One or more tables required for WooCommerce to function are missing: %s.', 'woocommerce' ),
						implode( ', ', $missing_tables )
					),
					'actions'     => array(
						array(
							'url'   => wp_nonce_url( admin_url( 'admin.php?page=wc-status&tab=tools&action=verify_db_tables' ), 'debug_action' ),
							'label' => __( 'Check database tables again', 'woocommerce' ),
						),
					),
				),
			),
			'woocommerce_hpos_sync_on_read'            => array(
				'label' => __( 'WooCommerce HPOS sync on read', 'woocommerce' ),
				'badge' => 'performance',
				'check' => fn() => ! $this->should_show_hpos_sync_on_read_status(),
				'good'  => array(
					'label'       => __( 'WooCommerce HPOS sync on read does not require attention', 'woocommerce' ),
					'description' => __( 'Your current order storage configuration is not affected by the HPOS sync-on-read change.', 'woocommerce' ),
				),
				'fail'  => array(
					'label'       => __( 'WooCommerce HPOS sync on read is disabled', 'woocommerce' ),
					'description' => __( 'Compatibility mode for HPOS no longer pulls order changes made to the posts database back into orders automatically. Review this if custom code modifies orders outside WooCommerce.', 'woocommerce' ),
					'actions'     => array(
						array(
							'url'   => admin_url( 'admin.php?page=wc-settings&tab=advanced&section=features' ),
							'label' => __( 'Review order storage settings', 'woocommerce' ),
						),
						array(
							'url'     => 'https://developer.woocommerce.com/2026/02/16/hpos-sync-on-read-to-be-disabled-by-default-in-woocommerce-10-7/',
							'label'   => __( 'Learn more about this change', 'woocommerce' ),
							'new_tab' => true,
						),
					),
				),
			),
			'woocommerce_legacy_shipping_methods'      => array(
				'label' => __( 'WooCommerce legacy shipping methods', 'woocommerce' ),
				'badge' => 'performance',
				'check' => fn() => ! $this->has_legacy_shipping_methods_enabled(),
				'good'  => array(
					'label'       => __( 'WooCommerce legacy shipping methods are not enabled', 'woocommerce' ),
					'description' => __( 'Your store is not using deprecated legacy shipping methods.', 'woocommerce' ),
				),
				'fail'  => array(
					'label'       => __( 'WooCommerce legacy shipping methods are enabled', 'woocommerce' ),
					'description' => __( 'Legacy shipping methods are deprecated. Set up rates with shipping zones instead.', 'woocommerce' ),
					'actions'     => array(
						array(
							'url'   => admin_url( 'admin.php?page=wc-settings&tab=shipping' ),
							'label' => __( 'Review shipping zones', 'woocommerce' ),
						),
						array(
							'url'     => 'https://woocommerce.com/document/setting-up-shipping-zones/',
							'label'   => __( 'Learn more about shipping zones', 'woocommerce' ),
							'new_tab' => true,
						),
					),
				),
			),
			'woocommerce_shipping_methods'             => array(
				'label' => __( 'WooCommerce shipping methods', 'woocommerce' ),
				'badge' => 'performance',
				'check' => fn() => ! $this->needs_shipping_methods(),
				'good'  => array(
					'label'       => __( 'WooCommerce shipping methods are configured', 'woocommerce' ),
					'description' => __( 'Your store does not need additional shipping method setup.', 'woocommerce' ),
				),
				'fail'  => array(
					'status'      => 'critical',
					'label'       => __( 'WooCommerce shipping is enabled but no shipping methods are configured', 'woocommerce' ),
					'description' => __( 'Customers cannot purchase physical goods until at least one shipping method is available.', 'woocommerce' ),
					'actions'     => array(
						array(
							'url'   => admin_url( 'admin.php?page=wc-settings&tab=shipping' ),
							'label' => __( 'Set up shipping methods', 'woocommerce' ),
						),
						array(
							'url'     => 'https://woocommerce.com/document/setting-up-shipping-zones/',
							'label'   => __( 'Learn more about shipping zones', 'woocommerce' ),
							'new_tab' => true,
						),
					),
				),
			),
			'woocommerce_approved_download_directories_sync' => array(
				'label' => __( 'WooCommerce approved download directories', 'woocommerce' ),
				'badge' => 'security',
				'check' => fn() => ! WC_Admin_Notices::has_notice( 'download_directories_sync_complete' ),
				'good'  => array(
					'label'       => __( 'WooCommerce approved download directories do not require review', 'woocommerce' ),
					'description' => __( 'There is no completed approved download directory synchronization waiting for review.', 'woocommerce' ),
				),
				'fail'  => array(
					'label'       => __( 'WooCommerce approved download directories need review', 'woocommerce' ),
					'description' => __( 'Approved product download directory synchronization has completed. Review the list to confirm downloadable product files remain protected.', 'woocommerce' ),
					'actions'     => array(
						array(
							'url'   => admin_url( 'admin.php?page=wc-settings&tab=products&section=download_urls' ),
							'label' => __( 'Review approved directories', 'woocommerce' ),
						),
						array(
							'url'   => wp_nonce_url(
								add_query_arg( 'wc-hide-notice', 'download_directories_sync_complete', admin_url( 'site-health.php' ) ),
								'woocommerce_hide_notices_nonce',
								'_wc_notice_nonce'
							),
							'label' => __( 'Mark as reviewed', 'woocommerce' ),
						),
						array(
							'url'     => 'https://woocommerce.com/document/approved-download-directories',
							'label'   => __( 'Learn more about approved directories', 'woocommerce' ),
							'new_tab' => true,
						),
					),
				),
			),
			'woocommerce_approved_download_directories_enforcement' => array(
				'label' => __( 'WooCommerce approved download directories', 'woocommerce' ),
				'badge' => 'security',
				'check' => fn() => Download_Directories::MODE_ENABLED === wc_get_container()->get( Download_Directories::class )->get_mode(),
				'good'  => array(
					'label'       => __( 'WooCommerce approved download directory rules are enforced', 'woocommerce' ),
					'description' => __( 'Downloadable product files are restricted to approved directories.', 'woocommerce' ),
				),
				'fail'  => array(
					'label'       => __( 'WooCommerce approved download directory rules are not enforced', 'woocommerce' ),
					'description' => __( 'Enable approved download directory rules to control which local and remote locations can be used for downloadable product files. This reduces the risk of exposing unintended files or connecting to unapproved remote locations.', 'woocommerce' ),
					'actions'     => array(
						array(
							'url'   => admin_url( 'admin.php?page=wc-settings&tab=products&section=download_urls' ),
							'label' => __( 'Review approved directory rules', 'woocommerce' ),
						),
						array(
							'url'     => 'https://woocommerce.com/document/approved-download-directories',
							'label'   => __( 'Learn more about approved directories', 'woocommerce' ),
							'new_tab' => true,
						),
					),
				),
			),
			'woocommerce_com_extension_updates'        => array(
				'label' => __( 'WooCommerce.com plugin updates', 'woocommerce' ),
				'badge' => 'security',
				'check' => fn() => ! $this->has_outdated_woocommerce_com_plugins(),
				'good'  => array(
					'label'       => __( 'WooCommerce.com plugin updates do not require attention', 'woocommerce' ),
					'description' => __( 'Your store can receive WooCommerce.com plugin updates, or no outdated WooCommerce.com plugins were found.', 'woocommerce' ),
				),
				'fail'  => array(
					'label'       => __( 'WooCommerce.com plugin updates require attention', 'woocommerce' ),
					'description' => __( 'Your store might be at risk because it is running old versions of WooCommerce plugins. Connect your store to WooCommerce.com to get updates and streamlined support for your subscriptions.', 'woocommerce' ),
					'actions'     => array(
						array(
							'url'   => $this->get_woocommerce_com_extensions_url(),
							'label' => __( 'Connect your store', 'woocommerce' ),
						),
					),
				),
			),
		);

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$tests['woocommerce_order_meta_table_size'] = array(
				'label'     => __( 'WooCommerce order metadata table size', 'woocommerce' ),
				'badge'     => 'performance',
				'skip_cron' => false,
				'check'     => fn() => $this->get_order_meta_table_size_issue(),
				'good'      => array(
					'label'       => __( 'WooCommerce order metadata table passed the size check', 'woocommerce' ),
					'description' => __( 'WooCommerce did not detect an unusually large order metadata table.', 'woocommerce' ),
				),
				'fail'      => array(
					'label'       => static fn( array $context ) => ! empty( $context['unverified'] )
						? __( 'WooCommerce could not check the order metadata table size', 'woocommerce' )
						: __( 'WooCommerce order metadata table is unusually large', 'woocommerce' ),
					'description' => static fn( array $context ) => ! empty( $context['unverified'] )
						? __( 'The database did not return row estimates for the order tables, so WooCommerce could not check the order metadata table size.', 'woocommerce' )
						: sprintf(
							/* translators: 1: Estimated number of order metadata rows. 2: Estimated number of order rows. */
							__( 'The row counts are %1$s for the order metadata table and %2$s for the orders table. These are estimates and may be out of date. Excess order metadata can slow down checkout and order management. Ask your hosting provider or support team to investigate before deleting data.', 'woocommerce' ),
							number_format_i18n( $context['meta_rows'] ),
							number_format_i18n( $context['order_rows'] )
						),
				),
			);
		}

		return $tests;
	}

	/**
	 * Get estimated row counts for the HPOS orders and metadata tables.
	 *
	 * @return array{order_rows: int, meta_rows: int}|null
	 */
	private function get_hpos_table_statistics(): ?array {
		global $wpdb;

		$tables     = array(
			'order_rows' => OrdersTableDataStore::get_orders_table_name(),
			'meta_rows'  => OrdersTableDataStore::get_meta_table_name(),
		);
		$row_counts = array();

		foreach ( $tables as $key => $table ) {
			// LIKE limits the lookup to the named table, unlike WHERE, which reads every table in the schema on MySQL 5.7 and MariaDB.
			// Naming the table also lets a database drop-in route the query to the server that holds it. The name is not passed
			// through esc_like() because drop-ins would then read it with a leftover backslash (see WordPress core ticket #57149).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This reads database-maintained table statistics during Site Health checks.
			$statuses = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $table ), ARRAY_A );
			$status   = null;

			// LIKE treats `_` as a wildcard, so only use the row for this exact table.
			foreach ( (array) $statuses as $row ) {
				if ( isset( $row['Name'] ) && 0 === strcasecmp( $row['Name'], $table ) ) {
					$status = $row;
					break;
				}
			}

			if ( ! is_array( $status ) || ! isset( $status['Rows'] ) || ! is_numeric( $status['Rows'] ) ) {
				return null;
			}

			$row_counts[ $key ] = (int) $status['Rows'];
		}

		return array(
			'order_rows' => $row_counts['order_rows'],
			'meta_rows'  => $row_counts['meta_rows'],
		);
	}

	/**
	 * Get context when the order metadata table is unusually large, or when its size could not be checked.
	 *
	 * @return array{order_rows: int, meta_rows: int}|array{unverified: true}|array{}
	 */
	private function get_order_meta_table_size_issue(): array {
		$table_statistics = $this->get_hpos_table_statistics();

		if ( null === $table_statistics ) {
			return array( 'unverified' => true );
		}

		if ( $table_statistics['meta_rows'] < self::ORDER_META_ROW_COUNT_THRESHOLD ) {
			return array();
		}

		if ( 0 !== $table_statistics['order_rows'] && intdiv( $table_statistics['meta_rows'], $table_statistics['order_rows'] ) < self::ORDER_META_ROWS_PER_ORDER_THRESHOLD ) {
			return array();
		}

		return $table_statistics;
	}

	/**
	 * Counts specific types of WooCommerce entities to determine if a persistent object cache would be beneficial.
	 *
	 * Note that if all measured WooCommerce entities are below their thresholds, this will return null so that the
	 * other normal WordPress checks will still be run.
	 *
	 * @param true|null $check A non-null value will short-circuit WP's normal tests for this.
	 *
	 * @return true|null True if the store would benefit from a persistent object cache. Otherwise null.
	 */
	public function should_suggest_persistent_object_cache( $check ) {
		// Skip this if some other filter has already determined yes.
		if ( true === $check ) {
			return $check;
		}

		$thresholds = array(
			'orders'   => 100,
			'products' => 100,
		);

		foreach ( $thresholds as $key => $threshold ) {
			try {
				switch ( $key ) {
					case 'orders':
						$orders_query   = new WC_Order_Query(
							array(
								'status'   => 'any',
								'limit'    => 1,
								'paginate' => true,
								'return'   => 'ids',
							)
						);
						$orders_results = $orders_query->get_orders();
						if ( $orders_results->total >= $threshold ) {
							$check = true;
						}
						break;

					case 'products':
						$products_query   = new WC_Product_Query(
							array(
								'status'   => 'any',
								'limit'    => 1,
								'paginate' => true,
								'return'   => 'ids',
							)
						);
						$products_results = $products_query->get_products();
						if ( $products_results->total >= $threshold ) {
							$check = true;
						}
						break;
				}
			} catch ( \Exception $exception ) {
				break;
			}

			if ( ! is_null( $check ) ) {
				break;
			}
		}

		return $check;
	}

	/**
	 * Create a Site Health action link.
	 *
	 * @param string $url              URL.
	 * @param string $label            Link label.
	 * @param bool   $opens_in_new_tab Whether the link opens in a new tab.
	 * @return string
	 */
	private function get_site_health_action( $url, $label, $opens_in_new_tab = false ) {
		if ( $opens_in_new_tab ) {
			return sprintf(
				'<p><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s' .
					'<span class="screen-reader-text"> %3$s</span><span aria-hidden="true" class="dashicons dashicons-external"></span></a></p>',
				esc_url( $url ),
				esc_html( $label ),
				esc_html__( '(opens in a new tab)', 'woocommerce' )
			);
		}

		return sprintf(
			'<p><a href="%1$s">%2$s</a></p>',
			esc_url( $url ),
			esc_html( $label )
		);
	}

	/**
	 * Determine whether the store is using HTTPS for WooCommerce pages.
	 *
	 * @return bool
	 */
	private function is_store_using_secure_connection() {
		$shop_page = wc_get_page_permalink( 'shop' );

		return is_ssl() && 'https' === substr( $shop_page, 0, 5 );
	}

	/**
	 * Check if the WooCommerce uploads directory is protected.
	 *
	 * With the "Redirect only" download method files are served directly by design, so only directory browsing is checked.
	 * Other methods need the files themselves to be blocked.
	 *
	 * An unprotected directory is only critical when something there is at risk: a downloadable product, or a file
	 * other than the ones WooCommerce adds itself. `rewritten` is set when files are only served through a rewritten URL.
	 *
	 * @return bool|array{unverified: true}|array{rewritten?: true, nothing_stored?: true, products_unknown?: true}
	 */
	private function is_uploads_directory_protected() {
		$uses_redirect = $this->uses_redirect_download_method();
		$status        = $uses_redirect ? $this->get_uploads_directory_browsing_status() : $this->get_uploads_file_access_status();

		if ( 'unverified' === $status ) {
			return array( 'unverified' => true );
		}

		if ( 'protected' === $status ) {
			return true;
		}

		if ( $uses_redirect ) {
			return false;
		}

		$context                   = 'rewritten' === $status ? array( 'rewritten' => true ) : array();
		$has_downloadable_products = $this->store_has_downloadable_products();

		if ( true === $has_downloadable_products || $this->has_files_in_uploads_directory() ) {
			return empty( $context ) ? false : $context;
		}

		$context['nothing_stored'] = true;

		if ( null === $has_downloadable_products ) {
			$context['products_unknown'] = true;
		}

		return $context;
	}

	/**
	 * Check whether any product or variation is downloadable.
	 *
	 * @return bool|null True when one is or the query fails, null while the product lookup table is being regenerated.
	 */
	private function store_has_downloadable_products(): ?bool {
		global $wpdb;

		if ( get_option( 'woocommerce_product_lookup_table_is_generating' ) ) {
			return null;
		}

		$product_id = $wpdb->get_var( "SELECT product_id FROM {$wpdb->wc_product_meta_lookup} WHERE downloadable = 1 LIMIT 1" );

		return null !== $product_id || '' !== $wpdb->last_error;
	}

	/**
	 * Check whether the WooCommerce uploads directory holds any file besides the ones WooCommerce adds itself.
	 *
	 * Those are the index.html and .htaccess guard files, Site Health test files and the MaxMind GeoLite2 database,
	 * which has a random file name and holds public data. The scan stops after a fixed number of entries.
	 *
	 * @return bool True when it does, when the directory can't be read, or when it has too many entries to scan.
	 */
	private function has_files_in_uploads_directory(): bool {
		$directory = wp_get_upload_dir()['basedir'] . '/woocommerce_uploads';

		if ( ! is_dir( $directory ) ) {
			return false;
		}

		try {
			$entries = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);
			$scanned = 0;

			foreach ( $entries as $entry ) {
				if ( ++$scanned > 500 ) {
					return true;
				}

				$name = $entry->getFilename();

				if (
					( $entry->isDir() && ! $entry->isLink() )
					|| in_array( $name, array( 'index.html', '.htaccess' ), true )
					|| preg_match( '/^wc-site-health-[0-9a-f]{12}\.txt$/', $name )
					|| ( 0 === $entries->getDepth() && preg_match( '/^([a-zA-Z0-9]+-)?GeoLite2-Country\.mmdb$/', $name ) )
				) {
					continue;
				}

				return true;
			}
		} catch ( UnexpectedValueException $e ) {
			return true;
		}

		return false;
	}

	/**
	 * Point Apache sites that serve the WooCommerce uploads directory at the most likely cause: an ignored .htaccess file.
	 *
	 * @return string The explanation with a leading space, or '' on other web servers.
	 */
	private function get_ignored_htaccess_hint(): string {
		if ( empty( $GLOBALS['is_apache'] ) ) {
			return '';
		}

		return ' ' . __( 'If your site runs on Apache, check that it reads the .htaccess file WooCommerce adds to this directory. Apache ignores it when AllowOverride is set to None.', 'woocommerce' );
	}

	/**
	 * Explain how the WooCommerce uploads directory is exposed: through a rewritten URL, or probably through an ignored .htaccess file.
	 *
	 * @param array|null $context The check context.
	 * @return string The explanation with a leading space, or ''.
	 */
	private function get_uploads_exposure_hint( ?array $context ): string {
		if ( empty( $context['rewritten'] ) ) {
			return $this->get_ignored_htaccess_hint();
		}

		return ' ' . __( 'Files there can only be reached by adding an extra folder name to the URL, which the WordPress multisite rewrite rules in many NGINX configurations allow.', 'woocommerce' );
	}

	/**
	 * Offer the manual checks when the uploads protection guide has them for this site's web server.
	 *
	 * @return string The offer with a leading space, or ''.
	 */
	private function get_manual_check_hint(): string {
		return '' === $this->get_uploads_protection_check_guide_url() ? '' : ' ' . __( 'You can also check it yourself.', 'woocommerce' );
	}

	/**
	 * Get the link to the manual checks in the uploads protection guide for this site's web server.
	 *
	 * @return string The URL, or '' when there's no guide for the web server.
	 */
	private function get_uploads_protection_check_guide_url(): string {
		if ( ! empty( $GLOBALS['is_apache'] ) ) {
			return 'https://developer.woocommerce.com/docs/code-snippets/using_apache_server_to_protect_your_uploads_directory/#check-your-configuration';
		}

		return ! empty( $GLOBALS['is_nginx'] )
			? 'https://developer.woocommerce.com/docs/code-snippets/using_nginx_server_to_protect_your_uploads_directory/#check-your-configuration'
			: '';
	}

	/**
	 * Check whether the WooCommerce uploads directory lists its files when requested from the web.
	 *
	 * @return string 'protected', 'unprotected', or 'unverified'.
	 */
	private function get_uploads_directory_browsing_status(): string {
		$is_listed = $this->is_uploads_directory_listed();

		if ( null === $is_listed ) {
			return 'unverified';
		}

		if ( $is_listed ) {
			return 'unprotected';
		}

		// A folder that isn't listed only shows protection if an ordinary upload is served. Offloaded uploads, a
		// site-wide login, or a firewall would hide a listing too.
		return true === $this->is_uploads_test_file_served( '' ) ? 'protected' : 'unverified';
	}

	/**
	 * Create a temporary folder and files in the WooCommerce uploads directory, request the directory and the folder, and delete them.
	 *
	 * Files can be stored in the directory itself or in its year/month folders, so both are checked. Only a listing names the
	 * temporary files or folder, so a page served instead, such as a replaced index.html or a theme 404, doesn't count.
	 *
	 * @return bool|null Whether either response listed its contents, or null if the check couldn't run or the answers can't be trusted.
	 */
	private function is_uploads_directory_listed(): ?bool {
		try {
			$folder_name  = 'wc-site-health-' . bin2hex( random_bytes( 6 ) );
			$file_name    = 'wc-site-health-' . bin2hex( random_bytes( 6 ) ) . '.txt';
			$cache_buster = bin2hex( random_bytes( 6 ) );
			$filesystem   = FilesystemUtil::get_wp_filesystem_direct();
		} catch ( Exception $e ) {
			return null;
		}

		$uploads     = wp_get_upload_dir();
		$folder      = 'woocommerce_uploads/' . $folder_name . '/';
		$folder_path = $uploads['basedir'] . '/' . $folder;
		// Named like the folder, so a directory listing that shows only files names it too.
		$directory_file_path = $uploads['basedir'] . '/woocommerce_uploads/' . $folder_name . '.txt';

		if ( ! $filesystem->mkdir( $folder_path ) ) {
			return null;
		}

		try {
			if ( ! $filesystem->put_contents( $folder_path . $file_name, '' ) || ! $filesystem->put_contents( $directory_file_path, '' ) ) {
				return null;
			}

			// Redirects are followed: a listing elsewhere still exposes the files. The query string gets past caches that keep
			// the full URL, and doesn't contain the temporary names, so a page that repeats the URL can't name them.
			$directory_response = wp_safe_remote_get( esc_url_raw( add_query_arg( 'wc-site-health', $cache_buster, $uploads['baseurl'] . '/woocommerce_uploads/' ) ) );
			$folder_response    = wp_safe_remote_get( esc_url_raw( $uploads['baseurl'] . '/' . $folder ) );
		} finally {
			$filesystem->delete( $folder_path . $file_name, false, 'f' );
			$filesystem->delete( $directory_file_path, false, 'f' );
			$filesystem->rmdir( $folder_path );
		}

		$directory_body = wp_remote_retrieve_body( $directory_response );
		$folder_body    = wp_remote_retrieve_body( $folder_response );

		if ( false !== strpos( $directory_body, $folder_name ) || false !== strpos( $folder_body, $file_name ) ) {
			return true;
		}

		$directory_code = intval( wp_remote_retrieve_response_code( $directory_response ) );
		$folder_code    = intval( wp_remote_retrieve_response_code( $folder_response ) );

		if ( $this->is_inconclusive_response_code( $directory_code ) || $this->is_inconclusive_response_code( $folder_code ) ) {
			return null;
		}

		// A page in place of both, such as a firewall challenge, hides a listing from this check but not from visitors.
		$is_page = static fn( int $code, string $body ): bool => $code >= 200 && $code < 300 && '' !== $body;

		return $is_page( $directory_code, $directory_body ) && $is_page( $folder_code, $folder_body ) ? null : false;
	}

	/**
	 * Check whether the web server serves files from the WooCommerce uploads directory directly.
	 *
	 * The directory request alone can't tell: the empty index.html WooCommerce installs there returns a blank 200
	 * even when every file is downloadable. So this requests a temporary file instead.
	 *
	 * @return string 'protected', 'unprotected', 'rewritten' when files are only served through a rewritten URL, or 'unverified'.
	 */
	private function get_uploads_file_access_status(): string {
		$is_rewritten = false;
		$is_served    = $this->is_uploads_test_file_served( 'woocommerce_uploads/', true, $is_rewritten );

		if ( null === $is_served ) {
			return 'unverified';
		}

		if ( $is_served ) {
			return $is_rewritten ? 'rewritten' : 'unprotected';
		}

		// A blocked file only shows protection if an ordinary upload is served. Offloaded uploads, a site-wide
		// login, or a server rule for the file type would block both.
		return $this->is_uploads_test_file_served( '' ) ? 'protected' : 'unverified';
	}

	/**
	 * Write a temporary file to the uploads directory, request it from the web, and delete it.
	 *
	 * NGINX multisite rules (`rewrite ^(/[^/]+)?(/wp-.*) $2 last;`) strip one path segment before `/wp-`, and the
	 * rewritten request passes `internal` locations. So when the file is blocked, it can also be requested once more
	 * with an extra segment in that position.
	 *
	 * @param string $subdir              Directory relative to the uploads base directory, with a trailing slash, or ''.
	 * @param bool   $check_prefixed_path Whether to also request the file with an extra path segment when it is blocked.
	 * @param bool   $is_rewritten        Set to whether the file was only served with the extra path segment.
	 * @return bool|null Whether the file's contents were served, or null if the check could not run.
	 */
	private function is_uploads_test_file_served( string $subdir, bool $check_prefixed_path = false, bool &$is_rewritten = false ): ?bool {
		try {
			$file_name  = 'wc-site-health-' . bin2hex( random_bytes( 6 ) ) . '.txt';
			$contents   = bin2hex( random_bytes( 16 ) );
			$segment    = bin2hex( random_bytes( 6 ) );
			$filesystem = FilesystemUtil::get_wp_filesystem_direct();
		} catch ( Exception $e ) {
			return null;
		}

		$uploads   = wp_get_upload_dir();
		$file_path = $uploads['basedir'] . '/' . $subdir . $file_name;

		$url = $uploads['baseurl'] . '/' . $subdir . $file_name;

		try {
			if ( ! $filesystem->put_contents( $file_path, $contents ) ) {
				return null;
			}

			$is_served = $this->is_url_serving_contents( $url, $contents );

			// The rewritten path is checked even when the first request was inconclusive: serving the file there is still proof.
			if ( true !== $is_served && $check_prefixed_path ) {
				$is_prefixed_served = $this->is_prefixed_url_serving_contents( $url, $segment, $contents );

				if ( false !== $is_prefixed_served ) {
					$is_rewritten = false === $is_served && true === $is_prefixed_served;
					$is_served    = $is_prefixed_served;
				}
			}
		} finally {
			$filesystem->delete( $file_path, false, 'f' );
		}

		return $is_served;
	}

	/**
	 * Request a URL again with an extra path segment where NGINX multisite rewrites strip one, and check whether it returns the given contents.
	 *
	 * The segment goes before the first `/wp-`: /wp-content/... becomes /<segment>/wp-content/.... For a site or network in a
	 * folder like /wp-shop, rewrites can be scoped to that folder instead, so /wp-shop/<segment>/wp-content/... is requested as well.
	 *
	 * @param string $url      The URL to request.
	 * @param string $segment  The extra path segment.
	 * @param string $contents The expected response body.
	 * @return bool|null Whether any request returned the contents, null if none did and one could not complete, or false.
	 */
	private function is_prefixed_url_serving_contents( string $url, string $segment, string $contents ): ?bool {
		$url_path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$patterns = array( '#^(https?://[^/]+.*?)(/wp-)#i' );

		foreach ( array( site_url(), network_site_url() ) as $install_url ) {
			$install_path = untrailingslashit( (string) wp_parse_url( $install_url, PHP_URL_PATH ) );

			if ( '' !== $install_path && 0 === strpos( $url_path, $install_path . '/' ) ) {
				$patterns[] = '#^(https?://[^/]+' . preg_quote( $install_path, '#' ) . '.*?)(/wp-)#i';
			}
		}

		$prefixed_urls = array();
		foreach ( $patterns as $pattern ) {
			$prefixed_url = preg_replace( $pattern, '$1/' . $segment . '$2', $url, 1 );

			if ( is_string( $prefixed_url ) && $prefixed_url !== $url ) {
				$prefixed_urls[] = $prefixed_url;
			}
		}

		$result = false;
		foreach ( array_unique( $prefixed_urls ) as $prefixed_url ) {
			$is_served = $this->is_url_serving_contents( $prefixed_url, $contents );

			if ( true === $is_served ) {
				return true;
			}

			if ( null === $is_served ) {
				$result = null;
			}
		}

		return $result;
	}

	/**
	 * Request a URL and check whether it returns the given contents.
	 *
	 * @param string $url      The URL to request.
	 * @param string $contents The expected response body.
	 * @return bool|null Whether the contents were served, or null if the request failed or its response code says nothing about protection.
	 */
	private function is_url_serving_contents( string $url, string $contents ): ?bool {
		$response = wp_safe_remote_get( esc_url_raw( $url ) );

		if ( is_wp_error( $response ) ) {
			return null;
		}

		// Looking for the random contents means a login page or soft 404 doesn't count as served, while a file wrapped by a proxy does.
		if ( false !== strpos( wp_remote_retrieve_body( $response ), $contents ) ) {
			return true;
		}

		return $this->is_inconclusive_response_code( intval( wp_remote_retrieve_response_code( $response ) ) ) ? null : false;
	}

	/**
	 * Check whether a test request's response code says nothing about protection: no response, a request accepted but
	 * not answered yet, such as a firewall challenge, a redirect that wasn't followed, a timeout, rate limiting, or a server error.
	 *
	 * @param int $response_code The response code, or 0 when there was no response.
	 * @return bool
	 */
	private function is_inconclusive_response_code( int $response_code ): bool {
		return 0 === $response_code
			|| ( $response_code >= 300 && $response_code < 400 )
			|| in_array( $response_code, array( 202, 408, 425, 429 ), true )
			|| $response_code >= 500;
	}

	/**
	 * Check whether downloadable products use the "Redirect only" download method.
	 *
	 * @return bool
	 */
	private function uses_redirect_download_method(): bool {
		return 'redirect' === get_option( 'woocommerce_file_download_method', 'force' );
	}

	/**
	 * Determine whether the active theme has outdated WooCommerce template overrides.
	 *
	 * @return bool
	 */
	private function has_outdated_template_overrides() {
		$core_templates = WC_Admin_Status::scan_template_files( WC()->plugin_path() . '/templates' );

		foreach ( $core_templates as $file ) {
			$theme_file = $this->get_theme_template_override_path( $file );

			if ( ! $theme_file ) {
				continue;
			}

			$core_version  = WC_Admin_Status::get_file_version( WC()->plugin_path() . '/templates/' . $file );
			$theme_version = WC_Admin_Status::get_file_version( $theme_file );

			if ( $core_version && $theme_version && version_compare( $theme_version, $core_version, '<' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the path to a theme template override, if one exists.
	 *
	 * @param string $file Template file.
	 * @return string|false
	 */
	private function get_theme_template_override_path( $file ) {
		$paths = array(
			get_stylesheet_directory() . '/' . $file,
			get_stylesheet_directory() . '/' . WC()->template_path() . $file,
			get_template_directory() . '/' . $file,
			get_template_directory() . '/' . WC()->template_path() . $file,
		);

		foreach ( $paths as $path ) {
			if ( file_exists( $path ) ) {
				return $path;
			}
		}

		return false;
	}

	/**
	 * Determine whether MaxMind geolocation requires a license key.
	 *
	 * @return bool
	 */
	private function needs_maxmind_license_key() {
		/**
		 * Filter whether MaxMind geolocation notices should be displayed.
		 *
		 * Previously used to suppress the MaxMind license key admin notice. Honoured
		 * here so the equivalent Site Health warning can be suppressed the same way.
		 *
		 * @since 3.9.0
		 *
		 * @param bool $display Whether to display MaxMind geolocation notices.
		 */
		if ( ! apply_filters( 'woocommerce_maxmind_geolocation_display_notices', true ) ) {
			return false;
		}

		$default_address = get_option( 'woocommerce_default_customer_address' );

		if ( ! in_array( $default_address, array( DefaultCustomerAddress::GEOLOCATION, DefaultCustomerAddress::GEOLOCATION_AJAX ), true ) ) {
			return false;
		}

		$integration_options = get_option( 'woocommerce_maxmind_geolocation_settings' );

		return empty( $integration_options['license_key'] );
	}

	/**
	 * Determine whether the HPOS sync-on-read status should be shown.
	 *
	 * @return bool
	 */
	private function should_show_hpos_sync_on_read_status() {
		return OrderUtil::custom_orders_table_usage_is_enabled()
			&& wc_get_container()->get( DataSynchronizer::class )->data_sync_is_enabled();
	}

	/**
	 * Determine whether any legacy shipping methods are enabled.
	 *
	 * @return bool
	 */
	private function has_legacy_shipping_methods_enabled() {
		$legacy_methods = array( 'flat_rate', 'free_shipping', 'international_delivery', 'local_delivery', 'local_pickup' );

		foreach ( $legacy_methods as $method ) {
			$options = get_option( 'woocommerce_' . $method . '_settings' );

			if ( $options && isset( $options['enabled'] ) && 'yes' === $options['enabled'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determine whether shipping is enabled but no methods are configured.
	 *
	 * @return bool
	 */
	private function needs_shipping_methods() {
		if ( ! wc_shipping_enabled() ) {
			return false;
		}

		$product_count = wc_get_container()->get( ProductUtil::class )->get_counts_for_type( 'product' );

		return ( $product_count[ ProductStatus::PUBLISH ] ?? 0 ) > 0 && 0 === wc_get_shipping_method_count();
	}

	/**
	 * Determine whether the store has outdated WooCommerce.com plugins that need connection to update.
	 *
	 * @return bool
	 */
	private function has_outdated_woocommerce_com_plugins() {
		if ( ! class_exists( WC_Helper_Updater::class ) ) {
			return false;
		}

		return 'long' === WC_Helper_Updater::get_woo_connect_notice_type();
	}

	/**
	 * Get the WooCommerce.com extensions admin URL.
	 *
	 * @return string
	 */
	private function get_woocommerce_com_extensions_url() {
		return add_query_arg(
			array(
				'page'         => 'wc-admin',
				'tab'          => 'my-subscriptions',
				'path'         => rawurlencode( '/extensions' ),
				'utm_source'   => 'site-health',
				'utm_campaign' => 'woo_extension_updates',
			),
			admin_url( 'admin.php' )
		);
	}
}
