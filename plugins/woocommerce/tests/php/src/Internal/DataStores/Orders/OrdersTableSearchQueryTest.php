<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\DataStores\Orders;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableQuery;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\Utilities\DatabaseUtil;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
use WC_Order;
use WC_Order_Item_Product;

/**
 * Tests for order search with HPOS full-text search indexes.
 */
class OrdersTableSearchQueryTest extends \WC_Unit_Test_Case {
	use HPOSToggleTrait;

	/**
	 * Billing first name, last name, company, city, item name and shipping first and last name of the orders searched by the tests.
	 */
	private const ORDERS = array(
		'John Smith'   => array( 'John', 'Smith', '', '', 'Logitech G502 Mouse', '', '' ),
		'John Brown'   => array( 'John', 'Brown', '', '', 'Logitech Keyboard', '', '' ),
		'Anna Smith'   => array( 'Anna', 'Smith', '', '', 'Razer G502 Clone', '', '' ),
		'Ti Nguyen'    => array( 'Ti', 'Nguyen', '', '', 'Hoodie with Logo', '', '' ),
		'Will Jones'   => array( 'Will', 'Jones', '', '', 'Beanie', '', '' ),
		'Carla Mendes' => array( 'Carla', 'Mendes', 'acme_corp', 'London', 'Desk Lamp', '', '' ),
		'Hanako Sato'  => array( 'Hanako', 'Sato', '𠮷野家', 'Tokyo', 'Bento Box', '', '' ),
		'Marta Quinn'  => array( 'Marta', 'Quinn', '', '', 'Floor Fan', 'Pablo', 'Reyes' ),
	);

	/**
	 * Order IDs keyed by billing name.
	 *
	 * @var int[]
	 */
	private static $order_ids = array();

	/**
	 * Whether this class created the address full-text index.
	 *
	 * @var bool
	 */
	private static $created_address_index = false;

	/**
	 * Whether this class created the order item full-text index.
	 *
	 * @var bool
	 */
	private static $created_item_index = false;

	/**
	 * Raw values of the HPOS feature and usage options before this class ran, keyed by option name.
	 *
	 * @var array
	 */
	private static $hpos_options = array();

	/**
	 * Create the indexes and orders outside the test transaction, since InnoDB full-text search only sees committed rows.
	 */
	public static function wpSetUpBeforeClass(): void {
		self::setup_cot_tables();

		$db_util                     = wc_get_container()->get( DatabaseUtil::class );
		self::$created_address_index = ! $db_util->fts_index_on_order_address_table_exists();
		self::$created_item_index    = ! $db_util->fts_index_on_order_item_table_exists();
		if ( self::$created_address_index ) {
			$db_util->create_fts_index_order_address_table();
		}
		if ( self::$created_item_index ) {
			$db_util->create_fts_index_order_item_table();
		}

		$option_names = array(
			wc_get_container()->get( FeaturesController::class )->feature_enable_option_name( 'custom_order_tables' ),
			CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION,
		);
		foreach ( $option_names as $option_name ) {
			self::$hpos_options[ $option_name ] = get_option( $option_name );
		}

		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		OrderHelper::toggle_cot_feature_and_usage( true );

		foreach ( self::ORDERS as $name => list( $first_name, $last_name, $company, $city, $item_name, $shipping_first_name, $shipping_last_name ) ) {
			$order = new WC_Order();
			$order->set_billing_first_name( $first_name );
			$order->set_billing_last_name( $last_name );
			$order->set_billing_company( $company );
			$order->set_billing_city( $city );
			$order->set_shipping_first_name( $shipping_first_name );
			$order->set_shipping_last_name( $shipping_last_name );
			$item = new WC_Order_Item_Product();
			$item->set_name( $item_name );
			$order->add_item( $item );
			$order->save();

			self::$order_ids[ $name ] = $order->get_id();
		}

		self::restore_hpos_options();
		remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
	}

	/**
	 * Delete the orders and the indexes created by this class.
	 */
	public static function wpTearDownAfterClass(): void {
		global $wpdb;

		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		OrderHelper::toggle_cot_feature_and_usage( true );
		foreach ( self::$order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$order->delete( true );
			}
		}
		self::$order_ids = array();
		self::restore_hpos_options();
		remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );

		if ( self::$created_address_index ) {
			wc_get_container()->get( DatabaseUtil::class )->drop_fts_index_order_address_table();
		}
		if ( self::$created_item_index ) {
			$wpdb->query( "ALTER TABLE {$wpdb->prefix}woocommerce_order_items DROP INDEX order_item_fts" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses the trusted WordPress prefix and a fixed suffix.
		}
	}

	/**
	 * Put the HPOS feature and usage options back to their values before this class ran.
	 */
	private static function restore_hpos_options(): void {
		foreach ( self::$hpos_options as $option_name => $value ) {
			if ( false === $value ) {
				delete_option( $option_name );
			} else {
				update_option( $option_name, $value );
			}
		}
		wp_cache_flush();
	}

	/**
	 * Enable HPOS and its full-text search for each test.
	 */
	public function setUp(): void {
		parent::setUp();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->toggle_cot_feature_and_usage( true );

		// The full-text index always includes phone, which the address search only adds from database version 9.4.0.
		add_filter( 'pre_option_woocommerce_db_version', static fn() => WC_VERSION );
		add_filter( 'pre_option_' . CustomOrdersTableController::HPOS_FTS_INDEX_OPTION, static fn() => 'yes' );
		add_filter( 'pre_option_' . CustomOrdersTableController::HPOS_FTS_ADDRESS_INDEX_CREATED_OPTION, static fn() => 'yes' );
		add_filter( 'pre_option_' . CustomOrdersTableController::HPOS_FTS_ORDER_ITEM_INDEX_CREATED_OPTION, static fn() => 'yes' );
	}

	/**
	 * Restore the original HPOS state.
	 */
	public function tearDown(): void {
		self::restore_hpos_options();
		parent::tearDown();
	}

	/**
	 * @testdox Full-text order search for "$search" returns only orders matching every indexed word.
	 *
	 * @testWith ["John Smith", ["John Smith"]]
	 *           ["Smith", ["John Smith", "Anna Smith"]]
	 *           ["Logitech G502", ["John Smith"]]
	 *           ["Joh Smi", ["John Smith"]]
	 *           ["Ti Nguyen", ["Ti Nguyen"]]
	 *           ["Hoodie with Logo", ["Ti Nguyen"]]
	 *           ["Wil Jones", ["Will Jones"]]
	 *           ["acme_corp London", ["Carla Mendes"]]
	 *           ["𠮷野家 Tokyo", ["Hanako Sato"]]
	 *           ["John Logitech", []]
	 *           ["Marta Reyes", []]
	 *           ["Pablo Reyes", ["Marta Quinn"]]
	 *
	 * @param string   $search         Search term.
	 * @param string[] $expected_names Billing names of the expected orders.
	 */
	public function test_search_requires_all_indexed_words( string $search, array $expected_names ): void {
		global $wpdb;

		// Other InnoDB full-text settings make the search fall back to matching any word.
		$get_fts_token_size_limits = new \ReflectionMethod( DatabaseUtil::class, 'get_fts_token_size_limits' );
		$get_fts_token_size_limits->setAccessible( true );
		if ( false === $get_fts_token_size_limits->invoke( wc_get_container()->get( DatabaseUtil::class ) ) ) {
			$this->markTestSkipped( 'Requires InnoDB order tables with the default full-text stopwords.' );
		}

		$query = new OrdersTableQuery(
			array(
				's'      => $search,
				'return' => 'ids',
				'limit'  => -1,
			)
		);

		$this->assertSame( '', $wpdb->last_error, 'The search query should not produce a database error.' );
		$this->assertStringContainsString( 'AS fts_addresses ON', $query->request, 'The search should use the full-text index.' );
		$expected_ids = array_map( static fn( string $name ): int => self::$order_ids[ $name ], $expected_names );
		$found_ids    = array_intersect( array_map( 'intval', $query->orders ), self::$order_ids );
		$this->assertEqualsCanonicalizing( $expected_ids, array_values( $found_ids ), "Unexpected orders for the search \"$search\"." );
	}
}
