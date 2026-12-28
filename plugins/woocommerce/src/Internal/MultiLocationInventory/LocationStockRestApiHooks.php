<?php
/**
 * LocationStockRestApiHooks class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Internal\Locations\Location;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\ProductFeed\Integrations\POSCatalog\POSIntegration;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the read-only location_stock field to product and variation REST responses, and so to the POS catalog,
 * which builds its entries with the REST controllers.
 *
 * The field is an empty list when the product has no POS stock count, and null when the stock could not be read.
 * Stock for a whole REST page or catalog batch is read with one query, the first time a product in it needs it.
 *
 * @internal
 */
class LocationStockRestApiHooks {

	public const FIELD_NAME = 'location_stock';

	/**
	 * Query argument that marks the product queries whose stock is read together.
	 */
	private const BATCH_QUERY_ARG = 'wc_location_stock_batch';

	/**
	 * Inventory controller.
	 *
	 * @var ProductInventoryController
	 */
	private $inventory_controller;

	/**
	 * Locations controller.
	 *
	 * @var LocationsController
	 */
	private $locations_controller;

	/**
	 * Inventory service.
	 *
	 * @var ProductInventoryService
	 */
	private $inventory_service;

	/**
	 * POS backorder setting.
	 *
	 * @var PosBackorderSetting
	 */
	private $pos_backorders;

	/**
	 * Which products can have POS stock.
	 *
	 * @var PosStockSupport
	 */
	private $pos_stock_support;

	/**
	 * The default POS location, or null when not looked up yet. False when there is none.
	 *
	 * @var array{id: int, name: string, capabilities: string[]}|false|null
	 */
	private $location = null;

	/**
	 * Ids of the current batch of products, and of their parents, whose stock is not read yet.
	 *
	 * @var int[]
	 */
	private $batch_ids = array();

	/**
	 * Stock rows that were read, keyed by product id.
	 *
	 * @var array<int, array{quantity: float, low_stock_amount: float|null}>
	 */
	private $inventory = array();

	/**
	 * Dependency injection.
	 *
	 * @internal
	 *
	 * @param ProductInventoryController $inventory_controller Inventory controller.
	 * @param LocationsController        $locations_controller Locations controller.
	 * @param ProductInventoryService    $inventory_service    Inventory service.
	 * @param PosBackorderSetting        $pos_backorders       POS backorder setting.
	 * @param PosStockSupport            $pos_stock_support    Which products can have POS stock.
	 */
	final public function init( ProductInventoryController $inventory_controller, LocationsController $locations_controller, ProductInventoryService $inventory_service, PosBackorderSetting $pos_backorders, PosStockSupport $pos_stock_support ): void {
		$this->inventory_controller = $inventory_controller;
		$this->locations_controller = $locations_controller;
		$this->inventory_service    = $inventory_service;
		$this->pos_backorders       = $pos_backorders;
		$this->pos_stock_support    = $pos_stock_support;
	}

	/**
	 * Register hooks. Called once from the bootstrap.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_field' ) );
		add_filter( 'woocommerce_rest_product_object_query', array( $this, 'handle_rest_object_query' ) );
		add_filter( 'woocommerce_rest_product_variation_object_query', array( $this, 'handle_rest_object_query' ) );
		add_filter( 'woocommerce_rest_query_vars', array( $this, 'handle_woocommerce_rest_query_vars' ) );
		add_filter( 'the_posts', array( $this, 'handle_the_posts' ), 10, 2 );
		add_filter( 'woocommerce_product_feed_args', array( $this, 'handle_woocommerce_product_feed_args' ), 10, 2 );
		add_filter( 'woocommerce_product_object_query', array( $this, 'handle_woocommerce_product_object_query' ), 10, 2 );
	}

	/**
	 * Register the field when the feature is enabled. Also called before the POS catalog is built, because the
	 * catalog runs in the background, where rest_api_init may not fire.
	 *
	 * @internal
	 */
	public function register_field(): void {
		if ( ! $this->inventory_controller->is_enabled() ) {
			return;
		}
		register_rest_field(
			array( 'product', 'product_variation' ),
			self::FIELD_NAME,
			array(
				'get_callback' => array( $this, 'get_field_value' ),
				'schema'       => $this->get_schema(),
			)
		);
	}

	/**
	 * Mark the query of a REST product or variation list, so that the stock of its page is read together.
	 *
	 * @internal
	 *
	 * @param mixed $args Query arguments.
	 * @return mixed
	 */
	public function handle_rest_object_query( $args ) {
		if ( is_array( $args ) && $this->inventory_controller->is_enabled() ) {
			$args[ self::BATCH_QUERY_ARG ] = true;
		}
		return $args;
	}

	/**
	 * Let the mark through to WP_Query. The REST controllers drop query arguments that are not allowed. Only
	 * handle_rest_object_query() sets this one: request parameters cannot.
	 *
	 * @internal
	 *
	 * @param mixed $vars Allowed query arguments.
	 * @return mixed
	 */
	public function handle_woocommerce_rest_query_vars( $vars ) {
		if ( is_array( $vars ) && $this->inventory_controller->is_enabled() ) {
			$vars[] = self::BATCH_QUERY_ARG;
		}
		return $vars;
	}

	/**
	 * Remember the posts of a marked REST list query as the current batch.
	 *
	 * @internal
	 *
	 * @param mixed $posts Posts found.
	 * @param mixed $query The query.
	 * @return mixed
	 */
	public function handle_the_posts( $posts, $query ) {
		if ( ! $query instanceof \WP_Query || ! $query->get( self::BATCH_QUERY_ARG ) || ! is_array( $posts ) ) {
			return $posts;
		}
		$ids = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				$ids[] = $post->ID;
				$ids[] = $post->post_parent;
			}
		}
		$this->start_batch( $ids );
		return $posts;
	}

	/**
	 * Before the POS catalog is built, register the field and mark its product queries.
	 *
	 * @internal
	 *
	 * @param mixed $args        Arguments for wc_get_products().
	 * @param mixed $integration The integration that builds the feed.
	 * @return mixed
	 */
	public function handle_woocommerce_product_feed_args( $args, $integration ) {
		if ( ! is_array( $args ) || ! $integration instanceof POSIntegration || ! $this->inventory_controller->is_enabled() ) {
			return $args;
		}
		$this->register_field();
		// The catalog can run for a long time, so look the location up again.
		$this->location                = null;
		$args[ self::BATCH_QUERY_ARG ] = true;
		return $args;
	}

	/**
	 * Remember the products of a marked catalog query as the current batch.
	 *
	 * @internal
	 *
	 * @param mixed $results Products found: a list, or an object with a products list when paginated.
	 * @param mixed $args    Query arguments.
	 * @return mixed
	 */
	public function handle_woocommerce_product_object_query( $results, $args ) {
		if ( ! is_array( $args ) || empty( $args[ self::BATCH_QUERY_ARG ] ) ) {
			return $results;
		}
		$products = is_object( $results ) && isset( $results->products ) ? $results->products : $results;
		$ids      = array();
		foreach ( (array) $products as $product ) {
			if ( $product instanceof \WC_Product ) {
				$ids[] = $product->get_id();
				$ids[] = $product->get_parent_id();
			}
		}
		$this->start_batch( $ids );
		return $results;
	}

	/**
	 * Get the field value for a REST response.
	 *
	 * @internal
	 *
	 * @param mixed $data Response data prepared so far.
	 * @return array<int, array<string, mixed>>|null
	 */
	public function get_field_value( $data ): ?array {
		$product = is_array( $data ) && isset( $data['id'] ) ? wc_get_product( absint( $data['id'] ) ) : null;
		return $product instanceof \WC_Product ? $this->get_location_stock( $product ) : array();
	}

	/**
	 * Get the stock of a product at each location. Empty when the product has no POS stock count, and null when
	 * the stock could not be read, so that a failure does not look like 0 stock.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return array<int, array<string, mixed>>|null
	 */
	public function get_location_stock( \WC_Product $product ): ?array {
		if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) || ! $product->managing_stock() ) {
			return array();
		}

		try {
			$location = $this->get_location();
			if ( false === $location ) {
				return array();
			}
			$this->maybe_read_batch( $product->get_id(), $location['id'] );
			if ( ! $this->pos_stock_support->supports_product( $product ) ) {
				return array();
			}

			// A variation can use its parent's stock, and then its parent's backorders setting.
			$stock_product_id = $product->get_stock_managed_by_id();
			$stock_product    = $stock_product_id === $product->get_id() ? $product : wc_get_product( $stock_product_id );
			if ( ! $stock_product instanceof \WC_Product ) {
				return array();
			}
			$inventory = $this->get_inventory( $stock_product_id, $location['id'] );
		} catch ( \Exception $e ) {
			wc_get_logger()->error(
				sprintf( 'Could not read the POS stock of product %d: %s', $product->get_id(), $e->getMessage() ),
				array( 'source' => 'multi-location-inventory' )
			);
			return null;
		}

		$out_of_stock_amount = abs( (float) get_option( 'woocommerce_notify_no_stock_amount', 0 ) );

		return array(
			array(
				'id'               => $location['id'],
				'capabilities'     => $location['capabilities'],
				'name'             => $location['name'],
				'quantity'         => wc_stock_amount( $inventory['quantity'] ),
				'stock_status'     => $inventory['quantity'] > $out_of_stock_amount ? ProductStockStatus::IN_STOCK : ProductStockStatus::OUT_OF_STOCK,
				'backorders'       => wc_bool_to_string( $this->pos_backorders->is_allowed( $stock_product ) ),
				'low_stock_amount' => null === $inventory['low_stock_amount'] ? null : wc_stock_amount( $inventory['low_stock_amount'] ),
			),
		);
	}

	/**
	 * Start a new batch of products. Their stock is read when the first of them needs it, so that nothing is read
	 * when the field was not requested.
	 *
	 * @param int[] $ids Ids of the products and their parents.
	 */
	private function start_batch( array $ids ): void {
		$this->batch_ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$this->inventory = array();
	}

	/**
	 * Read the stock of the current batch, when the product is in it and the batch was not read yet. Also loads the
	 * posts of the batch, for the parents of variations, which the support check and the backorders setting read.
	 *
	 * @param int $product_id  Product id.
	 * @param int $location_id Location id.
	 * @throws \Exception When the stock cannot be read.
	 */
	private function maybe_read_batch( int $product_id, int $location_id ): void {
		if ( ! in_array( $product_id, $this->batch_ids, true ) ) {
			return;
		}
		$ids             = $this->batch_ids;
		$this->batch_ids = array();
		_prime_post_caches( $ids );
		$this->inventory = $this->inventory_service->get_inventory_for_products( $ids, $location_id );
	}

	/**
	 * Get the stock row of a product, from the batch when it was read with it. A product outside the batch is read
	 * on its own and not kept, so that a later response in the same request shows a later change.
	 *
	 * @param int $product_id  Id of the product or variation that manages the stock.
	 * @param int $location_id Location id.
	 * @return array{quantity: float, low_stock_amount: float|null}
	 * @throws \Exception When the stock cannot be read.
	 */
	private function get_inventory( int $product_id, int $location_id ): array {
		return $this->inventory[ $product_id ] ?? $this->inventory_service->get_inventory_for_products( array( $product_id ), $location_id )[ $product_id ];
	}

	/**
	 * Get the default POS location, looked up once.
	 *
	 * @return array{id: int, name: string, capabilities: string[]}|false False when there is none.
	 * @throws \Exception When the location cannot be looked up.
	 */
	private function get_location() {
		if ( null === $this->location ) {
			$location_id = $this->locations_controller->get_default_location_id( LocationCapability::POS );
			if ( $location_id <= 0 ) {
				$this->location = false;
			} else {
				$location       = new Location( $location_id );
				$this->location = array(
					'id'           => $location->get_id(),
					'name'         => $location->get_name(),
					'capabilities' => array_values( $location->get_capabilities() ),
				);
			}
		}
		return $this->location;
	}

	/**
	 * Get the field schema.
	 *
	 * @return array<string, mixed>
	 */
	private function get_schema(): array {
		return array(
			'description' => __( 'Stock at each location. Empty when the product has no stock count at any location. Null when the stock could not be read.', 'woocommerce' ),
			'type'        => array( 'array', 'null' ),
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
			'items'       => array(
				'type'       => 'object',
				'properties' => array(
					'id'               => array(
						'description' => __( 'Location ID.', 'woocommerce' ),
						'type'        => 'integer',
					),
					'capabilities'     => array(
						'description' => __( 'What the location can be used for, such as pos.', 'woocommerce' ),
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
					),
					'name'             => array(
						'description' => __( 'Location name.', 'woocommerce' ),
						'type'        => 'string',
					),
					'quantity'         => array(
						'description' => __( 'Stock quantity at the location.', 'woocommerce' ),
						'type'        => 'number',
					),
					'stock_status'     => array(
						'description' => __( 'Stock status at the location.', 'woocommerce' ),
						'type'        => 'string',
						'enum'        => array( ProductStockStatus::IN_STOCK, ProductStockStatus::OUT_OF_STOCK ),
					),
					'backorders'       => array(
						'description' => __( 'Whether the product can be sold at the location when it is out of stock.', 'woocommerce' ),
						'type'        => 'string',
						'enum'        => array( 'yes', 'no' ),
					),
					'low_stock_amount' => array(
						'description' => __( 'Low stock threshold at the location. Null means the store default.', 'woocommerce' ),
						'type'        => array( 'number', 'null' ),
					),
				),
			),
		);
	}
}
