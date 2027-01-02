<?php
/**
 * Base test case for all WooCommerce tests.
 *
 * @package WooCommerce\Tests
 */

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\Admin\Analytics;
use Automattic\WooCommerce\Internal\ProductFilters\TaxonomyHierarchyData;
use Automattic\WooCommerce\Internal\Tax\TaxRateDataStore;
use Automattic\WooCommerce\Proxies\LegacyProxy;
use Automattic\WooCommerce\Testing\Tools\CodeHacking\CodeHacker;
use Automattic\WooCommerce\Utilities\OrderUtil;
use PHPUnit\Framework\Constraint\IsType;

/**
 * WC Unit Test Case.
 *
 * Provides WooCommerce-specific setup/tear down/assert methods, custom factories,
 * and helper functions.
 *
 * @since 2.2
 */
class WC_Unit_Test_Case extends WP_HTTP_TestCase {

	public const DEFAULT_FLOAT_COMPARISON_DELTA = 1e-10;

	/**
	 * Holds the WC_Unit_Test_Factory instance.
	 *
	 * @var WC_Unit_Test_Factory
	 */
	protected $factory;

	/**
	 * @var int Keeps the count of how many times disable_code_hacker has been invoked.
	 */
	private static $code_hacker_temporary_disables_requested = 0;

	/**
	 * Stable filter used to run product attribute lookup updates synchronously.
	 *
	 * @var Closure|null
	 */
	private static $direct_product_attribute_lookup_updates_filter;

	/**
	 * How many unbalanced enable_direct_product_attribute_lookup_updates() calls are active.
	 *
	 * @var int
	 */
	private static $direct_product_attribute_lookup_updates_depth = 0;

	/**
	 * The WC()->customer instance at setUp(), which teardown puts back with its state.
	 *
	 * @var WC_Customer|null
	 */
	private $customer_at_setup;

	/**
	 * The internal state of $customer_at_setup when the test started.
	 *
	 * @var array<string, mixed>
	 */
	private $customer_state_at_setup = array();

	/**
	 * $_SERVER at setUp(), or null until setUp() saves it.
	 *
	 * @var array<string, mixed>|null
	 */
	private $server_at_setup = null;

	/**
	 * Constants::$set_constants at setUp(), or null until setUp() saves it.
	 *
	 * @var array<string, mixed>|null
	 */
	private $constant_overrides_at_setup = null;

	/**
	 * Whether WordPress used an external object cache at setUp(), wrapped so that WordPress's own
	 * null (never set) can be saved too, or null until setUp() saves it.
	 *
	 * @var array{using: bool|null}|null
	 */
	private $object_cache_mode_at_setup = null;

	/**
	 * The registered block types at setUp(), by name, or null until setUp() saves them.
	 *
	 * @var array<string, WP_Block_Type>|null
	 */
	private $block_types_at_setup = null;

	/**
	 * The mailer to put back after the test, or false when the test did not rebuild it.
	 *
	 * @var WC_Emails|null|false
	 */
	private $mailer_before_rebuild = false;

	/**
	 * Users that create_super_admin() made super admins, revoked after the class.
	 *
	 * @var int[]
	 */
	private static $super_admin_ids = array();

	/**
	 * Enable synchronous product attribute lookup updates for test fixtures.
	 *
	 * Calls can be nested; the filter is removed once every enable has been
	 * balanced by a disable_direct_product_attribute_lookup_updates() call.
	 */
	protected static function enable_direct_product_attribute_lookup_updates(): void {
		if ( null === self::$direct_product_attribute_lookup_updates_filter ) {
			self::$direct_product_attribute_lookup_updates_filter = static function () {
				return 'yes';
			};
		}

		if ( 0 === self::$direct_product_attribute_lookup_updates_depth++ ) {
			add_filter( 'pre_option_woocommerce_attribute_lookup_direct_updates', self::$direct_product_attribute_lookup_updates_filter );
		}
	}

	/**
	 * Restore the product attribute lookup update mode after fixture work.
	 */
	protected static function disable_direct_product_attribute_lookup_updates(): void {
		if ( self::$direct_product_attribute_lookup_updates_depth > 0 && 0 === --self::$direct_product_attribute_lookup_updates_depth ) {
			remove_filter( 'pre_option_woocommerce_attribute_lookup_direct_updates', self::$direct_product_attribute_lookup_updates_filter );
		}
	}

	/**
	 * Run a callback with synchronous product attribute lookup updates enabled.
	 *
	 * Use for fixture creation/deletion so product writes update the lookup
	 * table directly instead of leaving scheduled actions behind.
	 *
	 * @param callable $callback Fixture lifecycle callback.
	 * @return mixed The callback's return value.
	 */
	public static function with_direct_product_attribute_lookup_updates( callable $callback ) {
		self::enable_direct_product_attribute_lookup_updates();
		try {
			return $callback();
		} finally {
			self::disable_direct_product_attribute_lookup_updates();
		}
	}

	/**
	 * Increase the count of Code Hacker disable requests, and effectively disable it if the count was zero.
	 * Does nothing if the code hacker wasn't enabled when the test suite started running.
	 */
	protected static function disable_code_hacker() {
		if ( CodeHacker::is_enabled() ) {
			CodeHacker::disable();
			self::$code_hacker_temporary_disables_requested = 1;
		} elseif ( self::$code_hacker_temporary_disables_requested > 0 ) {
			++self::$code_hacker_temporary_disables_requested;
		}
	}

	/**
	 * Decrease the count of Code Hacker disable requests, and effectively re-enable it if the count reaches zero.
	 * Does nothing if the count is already zero.
	 */
	protected static function reenable_code_hacker() {
		if ( self::$code_hacker_temporary_disables_requested > 0 ) {
			--self::$code_hacker_temporary_disables_requested;
			if ( 0 === self::$code_hacker_temporary_disables_requested ) {
				CodeHacker::enable();
			}
		}
	}

	/**
	 * Setup test case.
	 *
	 * @since 2.2
	 */
	public function setUp(): void {

		parent::setUp();

		// Add custom factories.
		$this->factory = new WC_Unit_Test_Factory();

		// Setup mock WC session handler.
		add_filter( 'woocommerce_session_handler', array( $this, 'set_mock_session_handler' ) );

		$this->setOutputCallback( array( $this, 'filter_output' ) );

		// Register post types before each test.
		WC_Post_types::register_post_types();
		WC_Post_types::register_taxonomies();
		$this->unregister_stale_attribute_taxonomies();

		CodeHacker::reset_hacks();

		// Reset the instance of MockableLegacyProxy that was registered during bootstrap,
		// in order to start the test in a clean state (without anything mocked).
		wc_get_container()->get( LegacyProxy::class )->reset();

		$this->customer_at_setup       = WC()->customer instanceof WC_Customer ? WC()->customer : null;
		$this->customer_state_at_setup = $this->customer_at_setup ? self::customer_state( $this->customer_at_setup ) : array();

		$this->server_at_setup             = $_SERVER;
		$this->constant_overrides_at_setup = Constants::$set_constants;
		$this->object_cache_mode_at_setup  = array( 'using' => $GLOBALS['_wp_using_ext_object_cache'] ?? null );
		$this->block_types_at_setup        = WP_Block_Type_Registry::get_instance()->get_all_registered();
	}

	/**
	 * Unregister pa_* taxonomies, and drop their $wc_product_attributes entries, once the attribute row is gone.
	 *
	 * The per-test rollback deletes the attribute rows a test created but leaves the taxonomies registered,
	 * and WC_Post_Types::register_taxonomies() does not rebuild them after bootstrap.
	 */
	private function unregister_stale_attribute_taxonomies(): void {
		global $wpdb, $wc_product_attributes;

		// Read the table directly: wc_get_attribute_taxonomies() would fill the attribute cache before the test runs.
		$attribute_taxonomies = array_map(
			'wc_attribute_taxonomy_name',
			$wpdb->get_col( "SELECT attribute_name FROM {$wpdb->prefix}woocommerce_attribute_taxonomies" )
		);

		// Use the registry keys: a renamed attribute's taxonomy object can keep its old name.
		foreach ( array_keys( get_taxonomies() ) as $taxonomy ) {
			if ( 0 === strpos( $taxonomy, 'pa_' ) && ! in_array( $taxonomy, $attribute_taxonomies, true ) ) {
				unregister_taxonomy( $taxonomy );
			}
		}

		$wc_product_attributes = array_intersect_key( (array) $wc_product_attributes, array_flip( $attribute_taxonomies ) );
	}

	/**
	 * Tear down test case.
	 *
	 * The cart, notices, country locale, loaded shipping methods, and customer live on
	 * WC() singletons that survive database rollback and hook restoration. Reset them
	 * along with $_SERVER, Constants overrides, and the block type registry so their
	 * state does not leak into later tests.
	 *
	 * @since 11.1.0
	 */
	public function tearDown(): void {
		try {
			// PHPUnit runs tearDown() even when a subclass skips the test before calling parent::setUp().
			// Each restore then finds no saved state and leaves the current one alone.
			$this->restore_server_superglobal();
			$this->restore_constant_overrides();
			$this->restore_object_cache_mode();
			$this->restore_block_type_registry();
			$this->restore_mailer();

			// Function and static-method mocks are process-wide. Reset them here so the test
			// that installs one is the last to see it, including when the next test extends a
			// WordPress base class that never runs setUp() on this hierarchy.
			CodeHacker::reset_hacks();

			$this->reset_analytics_reload_flag();
			$this->reset_product_filters_term_trees();
			$this->reset_tax_rate_rows();
			$this->clear_wc_singleton_state();
		} finally {
			// The parent teardown must always run: it rolls back the database
			// transaction and restores the hooks. Skipping it would poison every
			// test that runs after this one.
			parent::tearDown();
		}
	}

	/**
	 * Turn on hook-driven transactional emails for the current test.
	 *
	 * The test bootstrap leaves them off. This adds the email dispatch hooks and makes the next use of the mailer
	 * build a fresh one, so its listeners exist. The hook restore after the test removes the hooks, and the previous
	 * mailer is put back.
	 *
	 * @return void
	 */
	protected function enable_transactional_emails(): void {
		$this->rebuild_mailer();
		WC_Emails::init_transactional_emails();
	}

	/**
	 * Make the next use of the mailer build a fresh one inside the current test.
	 *
	 * The emails the mailer loads depend on the features enabled when it is built, and the shared one is otherwise
	 * built in whichever earlier test needed it first. The previous mailer is put back after the test.
	 *
	 * @return void
	 */
	protected function rebuild_mailer(): void {
		$instance = new ReflectionProperty( WC_Emails::class, 'instance' );
		$instance->setAccessible( true );
		if ( false === $this->mailer_before_rebuild ) {
			$this->mailer_before_rebuild = $instance->getValue();
		}
		$instance->setValue( null, null );
	}

	/**
	 * Put back the mailer that was in place before rebuild_mailer(), if the test rebuilt it.
	 *
	 * @return void
	 */
	private function restore_mailer(): void {
		if ( false === $this->mailer_before_rebuild ) {
			return;
		}
		$instance = new ReflectionProperty( WC_Emails::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, $this->mailer_before_rebuild );
		$this->mailer_before_rebuild = false;
	}

	/**
	 * Clear the WC() singleton state that survives the parent teardown.
	 *
	 * Kept separate from tearDown() so it can be asserted directly, without a test having to
	 * depend on running after another one.
	 *
	 * @since 11.1.0
	 */
	protected function clear_wc_singleton_state(): void {
		if ( isset( WC()->cart ) ) {
			// Emptying the cart writes to the session via the woocommerce_cart_emptied
			// callbacks, so only do it when that singleton is present too — tests may
			// legitimately null it out.
			if ( isset( WC()->session ) ) {
				// The parent teardown rolls back persistent cart database changes.
				WC()->cart->empty_cart( false );
			}

			// Loading a Store API cart route sets this to 'store-api' and never puts it
			// back, and production code branches on it.
			WC()->cart->cart_context = 'shortcode';
		}

		if ( isset( WC()->session ) ) {
			wc_clear_notices();
		}

		if ( WC()->session instanceof WC_Session ) {
			// The session row is rolled back but the session object keeps what it loaded, which no longer matches
			// storage. Make its next save a full write instead of a merge against that stale snapshot.
			( function () {
				$this->replace_session_on_save();
			} )->call( WC()->session );
		}

		if ( isset( WC()->countries ) ) {
			// The locale is cached on first read. A test that reads it while a
			// woocommerce_get_country_locale filter is attached leaves the filtered
			// value behind, because the hook restore removes the filter but not the
			// cache it produced.
			WC()->countries->locale = array();
		}

		// WC_Shipping caches the loaded methods, including any a test's filters or zones added.
		WC()->shipping()->unregister_shipping_methods();

		if ( $this->customer_at_setup ) {
			// Tests swap in a customer for another user, or change addresses, tax exemption, meta
			// and other props through setters, which also leave entries in the change set. Put back
			// the setUp() instance with its exact state, so later tests start from the same one.
			WC()->customer = $this->customer_at_setup;
			self::customer_state( $this->customer_at_setup, $this->customer_state_at_setup );
		}
	}

	/**
	 * Read a customer's internal state, or write it back when $state is given.
	 *
	 * @param WC_Customer               $customer The customer.
	 * @param array<string, mixed>|null $state    State from an earlier read, to write back.
	 * @return array<string, mixed> The state as it was before any write.
	 */
	private static function customer_state( WC_Customer $customer, ?array $state = null ): array {
		// update_meta_data() changes WC_Meta_Data objects in place, so the saved state keeps its own copies.
		// Null means the meta was never read, and writing it back makes the next read reload it.
		$copy_meta = static fn ( $meta ) => is_array( $meta ) ? array_map( static fn ( WC_Meta_Data $item ) => clone $item, $meta ) : $meta;

		$access = function ( ?array $state ) use ( $copy_meta ): array {
			$current = array(
				'id'                  => $this->id,
				'data'                => $this->data,
				'changes'             => $this->changes,
				'meta_data'           => $copy_meta( $this->meta_data ),
				'is_vat_exempt'       => $this->is_vat_exempt,
				'calculated_shipping' => $this->calculated_shipping,
			);
			foreach ( (array) $state as $prop => $value ) {
				$this->$prop = 'meta_data' === $prop ? $copy_meta( $value ) : $value;
			}
			return $current;
		};

		return Closure::bind( $access, $customer, WC_Customer::class )( $state );
	}

	/**
	 * Put back $_SERVER from setUp(). Tests change it directly and through go_to(), and code that
	 * reads the request URI, client IP or user agent would otherwise see the previous test's values.
	 */
	protected function restore_server_superglobal(): void {
		if ( null === $this->server_at_setup ) {
			return;
		}

		$_SERVER = $this->server_at_setup;
	}

	/**
	 * Put back the Constants overrides from setUp(). Constants::set_constant() keeps them in a static
	 * store, so one a test forgets to clear would otherwise apply to every later test.
	 */
	protected function restore_constant_overrides(): void {
		if ( null === $this->constant_overrides_at_setup ) {
			return;
		}

		Constants::$set_constants = $this->constant_overrides_at_setup;
	}

	/**
	 * Put back whether WordPress uses an external object cache, as it was at setUp(). Tests switch it with
	 * wp_using_ext_object_cache() to exercise transients in the object cache, and putting the old value
	 * back through that function does nothing when it was null, so the switch would outlive the test.
	 */
	protected function restore_object_cache_mode(): void {
		if ( null === $this->object_cache_mode_at_setup ) {
			return;
		}

		$GLOBALS['_wp_using_ext_object_cache'] = $this->object_cache_mode_at_setup['using']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the value saved at setUp().
	}

	/**
	 * Put back the block types from setUp(): unregister the ones a test added or replaced, and
	 * register again the ones it removed. The registry is a singleton that outlives the test.
	 */
	protected function restore_block_type_registry(): void {
		if ( null === $this->block_types_at_setup ) {
			return;
		}

		$registry = WP_Block_Type_Registry::get_instance();

		foreach ( $registry->get_all_registered() as $name => $block_type ) {
			if ( ( $this->block_types_at_setup[ $name ] ?? null ) !== $block_type ) {
				$registry->unregister( $name );
			}
		}

		foreach ( $this->block_types_at_setup as $name => $block_type ) {
			if ( ! $registry->is_registered( $name ) ) {
				$registry->register( $block_type );
			}
		}
	}

	/**
	 * Clear the flag that makes Analytics redirect and exit() on the next settings save. Changing the
	 * Analytics option sets it, and it is static, so a later test that saves settings would end the
	 * PHPUnit process and every test after it would silently not run.
	 */
	protected function reset_analytics_reload_flag(): void {
		Closure::bind(
			static function (): void {
				self::$is_updated = false;
			},
			null,
			Analytics::class
		)();
	}

	/**
	 * Drop the term trees the product filters cache for each hierarchical taxonomy. The rollback removes a
	 * test's terms without firing the term hooks that would clear the trees, so the next test would read
	 * terms that no longer exist and miss the ones it creates.
	 */
	private function reset_product_filters_term_trees(): void {
		$hierarchy_data = wc_get_container()->get( TaxonomyHierarchyData::class );
		foreach ( get_taxonomies( array( 'hierarchical' => true ) ) as $taxonomy ) {
			$hierarchy_data->clear_cache( $taxonomy );
		}
	}

	/**
	 * Drop the cached tax rate rows. The rollback removes a test's rates without going through WC_Tax, so
	 * the next test to insert a rate with the same ID would get the old row.
	 */
	private function reset_tax_rate_rows(): void {
		wc_get_container()->get( TaxRateDataStore::class )->reset_cache();
	}

	/**
	 * Fire rest_api_init with only the provided callbacks attached.
	 *
	 * The global rest_api_init hook is stashed, replaced with a fresh hook
	 * holding just the callbacks, fired, and restored afterwards.
	 *
	 * @param callable[] $callbacks Callbacks to run on the isolated hook.
	 */
	protected static function do_isolated_rest_api_init( array $callbacks ): void {
		global $wp_filter;

		$rest_api_init_hook         = $wp_filter['rest_api_init'] ?? null;
		$wp_filter['rest_api_init'] = new WP_Hook(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The original hook is restored below.

		foreach ( $callbacks as $callback ) {
			add_action( 'rest_api_init', $callback );
		}

		try {
			do_action( 'rest_api_init' );
		} finally {
			if ( null === $rest_api_init_hook ) {
				unset( $wp_filter['rest_api_init'] );
			} else {
				$wp_filter['rest_api_init'] = $rest_api_init_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original hook.
			}
		}
	}

	/**
	 * Run a callback with $wp->query_vars['rest_route'] temporarily set (or unset).
	 *
	 * WooCommerce registers REST namespaces lazily based on the requested route,
	 * so this lets fixture code scope rest_api_init work to one namespace, or
	 * force full registration by passing null.
	 *
	 * @param string|null $route    REST route to expose during the callback, or null to unset it.
	 * @param callable    $callback Callback to run.
	 * @return mixed The callback's return value.
	 */
	public static function with_rest_route_context( ?string $route, callable $callback ) {
		$wp             = $GLOBALS['wp'] ?? null;
		$has_wp_context = is_object( $wp );
		$had_rest_route = $has_wp_context && array_key_exists( 'rest_route', $wp->query_vars );
		$rest_route     = $has_wp_context ? ( $wp->query_vars['rest_route'] ?? null ) : null;

		if ( $has_wp_context ) {
			if ( null === $route ) {
				unset( $wp->query_vars['rest_route'] );
			} else {
				$wp->query_vars['rest_route'] = $route;
			}
		}

		try {
			return $callback();
		} finally {
			if ( $has_wp_context ) {
				if ( $had_rest_route ) {
					$wp->query_vars['rest_route'] = $rest_route;
				} else {
					unset( $wp->query_vars['rest_route'] );
				}
			}
		}
	}

	/**
	 * Create a REST server with only the requested route callbacks registered.
	 *
	 * @param callable[] $route_registration_callbacks Callbacks that register routes on rest_api_init.
	 * @param bool       $register_default_filters     Whether to register WordPress default REST filters.
	 * @return WP_REST_Server
	 */
	protected function create_rest_server_with_routes( array $route_registration_callbacks, bool $register_default_filters = false ): WP_REST_Server {
		global $wp_rest_server;

		$wp_rest_server = new WP_REST_Server();

		if ( $register_default_filters ) {
			array_unshift( $route_registration_callbacks, 'rest_api_default_filters' );
		}

		self::do_isolated_rest_api_init( $route_registration_callbacks );

		return $wp_rest_server;
	}

	/**
	 * Clear the global REST server created for a test.
	 */
	protected function clear_rest_server(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
	}

	/**
	 * Set up class unit test.
	 *
	 * @since 3.5.0
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		// Terms are deleted in WP_UnitTestCase::tearDownAfterClass, then e.g. Uncategorized product_cat is missing.
		WC_Install::create_terms();
	}

	/**
	 * Clean up after tests have run.
	 */
	public static function tearDownAfterClass(): void {
		self::enable_direct_product_attribute_lookup_updates();
		try {
			self::revoke_super_admins();
			self::clear_hpos_orders();
			parent::tearDownAfterClass();
		} finally {
			self::disable_direct_product_attribute_lookup_updates();
		}
	}

	/**
	 * Mock the WC session using the abstract class as cookies are not available.
	 * during tests.
	 *
	 * @since  2.2
	 * @return string The $output string, sans newlines and tabs.
	 */
	public function set_mock_session_handler() {
		return 'WC_Mock_Session_Handler';
	}

	/**
	 * Strip newlines and tabs when using expectedOutputString() as otherwise.
	 * the most template-related tests will fail due to indentation/alignment in.
	 * the template not matching the sample strings set in the tests.
	 *
	 * @since 2.2
	 *
	 * @param string $output The captured output.
	 * @return string The $output string, sans newlines and tabs.
	 */
	public function filter_output( $output ) {

		$output = preg_replace( '/[\n]+/S', '', $output );
		$output = preg_replace( '/[\t]+/S', '', $output );

		return $output;
	}

	/**
	 * Throws an exception with an optional message and code.
	 *
	 * Note: can't use `throwException` as that's reserved.
	 *
	 * @since 3.3-dev
	 * @param string $message Optional. The exception message. Default is empty.
	 * @param int    $code    Optional. The exception code. Default is empty.
	 * @throws Exception Containing the given message and code.
	 */
	public function throwAnException( $message = null, $code = null ) {
		$message = $message ? $message : "We're all doomed!";
		throw new Exception( $message, $code );
	}

	/**
	 * Copies a file, temporarily disabling the code hacker.
	 * Use this instead of "copy" in tests for compatibility with the code hacker.
	 *
	 * TODO: Investigate why invoking "copy" within a test with the code hacker active causes the test to fail.
	 *
	 * @param string $source Path to the source file.
	 * @param string $dest The destination path.
	 * @return bool true on success or false on failure.
	 */
	public static function file_copy( $source, $dest ) {
		self::disable_code_hacker();
		$result = copy( $source, $dest );
		self::reenable_code_hacker();

		return $result;
	}

	/**
	 * Create a new user in a given role and set it as the current user.
	 *
	 * @param string $role The role for the user to be created.
	 * @return int The id of the user created.
	 */
	public function login_as_role( $role ) {
		$user_id = $this->factory->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * Create a new administrator user and set it as the current user.
	 *
	 * @return int The id of the user created.
	 */
	public function login_as_administrator() {
		return $this->login_as_role( 'administrator' );
	}

	/**
	 * Create an administrator with every capability an administrator has on a single site.
	 *
	 * On multisite, capabilities such as `install_plugins`, `update_plugins`, `edit_users` and `manage_sites`
	 * belong to super admins only, so there the user is also made a super admin.
	 *
	 * @return int The id of the user created.
	 */
	protected static function create_super_admin(): int {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		if ( is_multisite() ) {
			grant_super_admin( $user_id );
			self::$super_admin_ids[] = $user_id;
		}

		return $user_id;
	}

	/**
	 * Assert that wp_delete_user() removed a user. On multisite, it only removes the user from the current site.
	 *
	 * @param int    $user_id The id of the user.
	 * @param string $message The failure message.
	 */
	protected function assert_user_deleted( int $user_id, string $message = '' ): void {
		if ( is_multisite() ) {
			$this->assertFalse( is_user_member_of_blog( $user_id ), $message );
		} else {
			$this->assertFalse( get_userdata( $user_id ), $message );
		}
	}

	/**
	 * Revoke the super admins that create_super_admin() made in class fixtures, which the test rollback doesn't cover.
	 *
	 * The class teardown deletes those users with SQL, which would leave their logins in the network's super admin list.
	 */
	private static function revoke_super_admins(): void {
		foreach ( self::$super_admin_ids as $user_id ) {
			revoke_super_admin( $user_id );
		}
		self::$super_admin_ids = array();
	}

	/**
	 * Get an instance of a class that has been registered in the dependency injection container.
	 * To get an instance of a legacy class (such as the ones in the 'íncludes' directory) use
	 * 'get_legacy_instance_of' instead.
	 *
	 * @param string $class_name The class name to get an instance of.
	 *
	 * @return mixed The instance.
	 */
	public function get_instance_of( string $class_name ) {
		return wc_get_container()->get( $class_name );
	}

	/**
	 * Get an instance of  legacy class (such as the ones in the 'íncludes' directory).
	 * To get an instance of a class registered in the dependency injection container use 'get_instance_of' instead.
	 *
	 * @param string $class_name The class name to get an instance of.
	 *
	 * @return mixed The instance.
	 */
	public function get_legacy_instance_of( string $class_name ) {
		return wc_get_container()->get( LegacyProxy::class )->get_instance_of( $class_name );
	}

	/**
	 * Reset all the cached resolutions in the dependency injection container, so any further "get"
	 * for shared definitions will generate the instance again.
	 * This may be needed when registering mocks for already resolved shared classes.
	 */
	public function reset_container_resolutions() {
		wc_get_container()->reset_all_resolved();
	}

	/**
	 * Reset all the class registration replacements in the dependency injection container,
	 * so any further "get" will return an instance of the class originally registered.
	 * For this to work with shared definitions 'reset_container_resolutions' is required too.
	 */
	public function reset_container_replacements() {
		wc_get_container()->reset_all_replacements();
	}

	/**
	 * Reset the mock legacy proxy class so that all the registered mocks are unregistered.
	 */
	public function reset_legacy_proxy_mocks() {
		wc_get_container()->get( LegacyProxy::class )->reset();
	}

	/**
	 * Register the function mocks to use in the mockable LegacyProxy.
	 *
	 * @param array $mocks An associative array where keys are function names and values are function replacement callbacks.
	 *
	 * @throws \Exception Invalid parameter.
	 */
	public function register_legacy_proxy_function_mocks( array $mocks ) {
		wc_get_container()->get( LegacyProxy::class )->register_function_mocks( $mocks );
	}

	/**
	 * Register the static method mocks to use in the mockable LegacyProxy.
	 *
	 * @param array $mocks An associative array where keys are class names and values are associative arrays, in which keys are method names and values are method replacement callbacks.
	 *
	 * @throws \Exception Invalid parameter.
	 */
	public function register_legacy_proxy_static_mocks( array $mocks ) {
		wc_get_container()->get( LegacyProxy::class )->register_static_mocks( $mocks );
	}

	/**
	 * Register the class mocks to use in the mockable LegacyProxy.
	 *
	 * @param array $mocks An associative array where keys are class names and values are either factory callbacks (optionally with a $class_name argument) or objects.
	 *
	 * @throws \Exception Invalid parameter.
	 */
	public function register_legacy_proxy_class_mocks( array $mocks ) {
		wc_get_container()->get( LegacyProxy::class )->register_class_mocks( $mocks );
	}

	/**
	 * Register the global mocks to use in the mockable LegacyProxy.
	 *
	 * @param array $mocks An associative array where keys are global names and values are the replacements for each global.
	 */
	public function register_legacy_proxy_global_mocks( array $mocks ) {
		wc_get_container()->get( LegacyProxy::class )->register_global_mocks( $mocks );
	}

	/**
	 * Register a callback to be executed when the "exit" method is invoked.
	 *
	 * @param callable|null $mock The callback to be registered, or null to unregister it.
	 */
	public function register_exit_mock( ?callable $mock ) {
		wc_get_container()->get( LegacyProxy::class )->register_exit_mock( $mock );
	}

	/**
	 * Asserts that a certain callable output is equivalent to a given piece of HTML.
	 *
	 * "Equivalent" means that the string representations of the HTML pieces are equal
	 * except for line breaks, tabs and redundant whitespace.
	 *
	 * @param string   $expected The expected HTML.
	 * @param callable $callable The callable that is supposed to output the expected HTML.
	 * @param string   $message Optional error message to display if the assertion fails.
	 */
	protected function assertOutputsHTML( $expected, $callable, $message = '' ) {
		$actual = $this->capture_output_from( $callable );
		$this->assertEqualsHTML( $expected, $actual, $message );
	}

	/**
	 * Asserts that two pieces of HTML are equivalent.
	 *
	 * "Equivalent" means that the string representations of the HTML pieces are equal
	 * except for line breaks, tabs and redundant whitespace.
	 *
	 * @param string $expected The expected HTML.
	 * @param string $actual The HTML that is supposed to be equivalent to the expected one.
	 * @param string $message Optional error message to display if the assertion fails.
	 */
	protected function assertEqualsHTML( $expected, $actual, $message = '' ) {
		$this->assertEquals( $this->normalize_html( $expected ), $this->normalize_html( $actual ), $message );
	}

	/**
	 * Normalizes a block of HTML.
	 * Line breaks, tabs and redundant whitespaces are removed.
	 *
	 * @param string $html The block of HTML to normalize.
	 *
	 * @return string The normalized block.
	 */
	protected function normalize_html( $html ) {
		$html = $this->filter_output( $html );
		$html = str_replace( '&', '&amp;', $html );
		$html = preg_replace( '/> +</', '><', $html );

		$doc                     = new DomDocument();
		$doc->preserveWhiteSpace = false; //phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$doc->loadHTML( $html );

		return $doc->saveHTML();
	}

	/**
	 * Executes a callable, captures its output and returns it.
	 *
	 * @param callable $callable Callable to execute.
	 * @param mixed    ...$params Parameters to pass to the callable as arguments.
	 *
	 * @return false|string The output generated by the callable, or false if there is an error.
	 */
	protected function capture_output_from( $callable, ...$params ) {
		ob_start();
		call_user_func( $callable, ...$params );
		$output = ob_get_contents();
		ob_end_clean();
		return $output;
	}

	/**
	 * Get recorded tracks event by name.
	 *
	 * @param string $event_name Event name.
	 * @return WC_Tracks_Event|null
	 */
	public function get_tracks_events( $event_name ) {
		$events  = WC_Tracks_Footer_Pixel::get_events();
		$matches = array();

		foreach ( $events as $event ) {
			if ( $event->_en === $event_name ) {
				$matches[] = $event;
			}
		}

		return $matches;
	}

	/**
	 * Clear recorded tracks event.
	 */
	public function clear_tracks_events() {
		$events = WC_Tracks_Footer_Pixel::clear_events();
	}

	/**
	 * Assert that a valid tracks event has been recorded.
	 *
	 * @param string $event_name Event name.
	 */
	public function assertRecordedTracksEvent( $event_name ): void {
		$events = self::get_tracks_events( $event_name );
		$this->assertNotEmpty( $events );
	}

	/**
	 * Assert that a tracks event has not been recorded.
	 *
	 * @param string $event_name Event name.
	 */
	public function assertNotRecordedTracksEvent( $event_name ): void {
		$events = self::get_tracks_events( $event_name );
		$this->assertEmpty( $events );
	}

	/**
	 * Test that render_tracking_pixels includes required timestamp parameters.
	 *
	 * @param string $event_name Event name.
	 */
	public function assertTracksEventHasRequestTimestampAndNoCache( $event_name ) {
		ob_start();
		WC_Tracks_Footer_Pixel::instance()->render_tracking_pixels();
		$output = ob_get_clean();

		// Verify request timestamp and no cache parameters are present.
		$this->assertStringContainsString( $event_name, $output, 'Event name should be present in the output' );
		$this->assertStringContainsString( '_rt=', $output, 'Pixel URL should contain request timestamp parameter' );
		$this->assertStringContainsString( '_=', $output, 'Pixel URL should contain nocache parameter' );
	}

	/**
	 * Assert that the difference between two floats is smaller than a given delta.
	 *
	 * @param float      $expected The expected value.
	 * @param float      $actual The actual value.
	 * @param float|null $delta The maximum allowed difference, defaults to DEFAULT_FLOAT_COMPARISON_DELTA.
	 * @param string     $message An optional error message to use if the assertion fails.
	 */
	public function assertFloatEquals( $expected, $actual, ?float $delta = null, string $message = '' ) {
		$this->assertEqualsWithDelta( $expected, $actual, $delta ?? self::DEFAULT_FLOAT_COMPARISON_DELTA, $message );
	}

	/**
	 * Mark test skipped when HPOS is enabled.
	 *
	 * @param string $message Message to display when test is skipped.
	 */
	protected function skip_if_hpos_enabled( $message ) {
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( $message );
		}
	}

	/**
	 * Helper method to clear all HPOS orders.
	 */
	protected static function clear_hpos_orders() {
		global $wpdb;

		$order_tables = array_merge(
			array_values( \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::get_all_table_names_with_id() ),
			array(
				"{$wpdb->prefix}woocommerce_order_items",
				"{$wpdb->prefix}woocommerce_order_itemmeta",
			)
		);

		$existing_tables = array_unique( array_intersect( $order_tables, $wpdb->get_col( 'SHOW TABLES' ) ) );
		foreach ( $existing_tables as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM {$table}" );
		}
	}
}
