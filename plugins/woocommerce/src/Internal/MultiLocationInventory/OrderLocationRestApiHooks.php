<?php
/**
 * OrderLocationRestApiHooks class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Locations\Location;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationDataStore;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\Orders\PointOfSaleOrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Records which inventory location an order's stock comes from, through the location field of the orders REST API.
 *
 * POS orders that don't send a location get the default POS location. The location is saved on the order
 * before the order is saved, because the same save can set the status that reduces stock.
 *
 * @internal
 */
class OrderLocationRestApiHooks {

	public const FIELD_NAME = 'location';

	public const LOCATION_ID_META_KEY = '_inventory_location_id';

	/**
	 * A copy of the location's name, so the order can still show it after the location is deleted.
	 */
	public const LOCATION_NAME_META_KEY = '_inventory_location_name';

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
	 * Dependency injection.
	 *
	 * @internal
	 *
	 * @param ProductInventoryController $inventory_controller Inventory controller.
	 * @param LocationsController        $locations_controller Locations controller.
	 */
	final public function init( ProductInventoryController $inventory_controller, LocationsController $locations_controller ): void {
		$this->inventory_controller = $inventory_controller;
		$this->locations_controller = $locations_controller;
	}

	/**
	 * Register hooks. Called once from the bootstrap.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_field' ) );
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this, 'handle_woocommerce_rest_pre_insert_shop_order_object' ), 10, 3 );
	}

	/**
	 * Register the field when the feature is enabled. The value is written by
	 * handle_woocommerce_rest_pre_insert_shop_order_object(), because an update callback runs after the order is saved.
	 *
	 * @internal
	 */
	public function register_field(): void {
		if ( ! $this->inventory_controller->is_enabled() ) {
			return;
		}
		register_rest_field(
			'shop_order',
			self::FIELD_NAME,
			array(
				'get_callback' => array( $this, 'get_field_value' ),
				'schema'       => array(
					'description' => __( 'ID of the inventory location the order\'s stock comes from. Point of Sale orders that don\'t send one get the default Point of Sale location. It can\'t change after the order\'s stock is reduced.', 'woocommerce' ),
					'type'        => array( 'integer', 'null' ),
					'context'     => array( 'view', 'edit' ),
				),
			)
		);
	}

	/**
	 * Get the location id saved on the order, or null when it has none.
	 *
	 * @internal
	 *
	 * @param array $data Prepared order data.
	 * @return int|null
	 */
	public function get_field_value( $data ): ?int {
		$order = wc_get_order( (int) ( $data['id'] ?? 0 ) );
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$location_id = (int) $order->get_meta( self::LOCATION_ID_META_KEY );
		return $location_id > 0 ? $location_id : null;
	}

	/**
	 * Save the requested location, or the default POS location for a new POS order, on the order before it is saved.
	 *
	 * @internal
	 *
	 * @param mixed $order    The order to be saved.
	 * @param mixed $request  The REST request.
	 * @param mixed $creating Whether the order is being created.
	 * @return mixed The order, or a WP_Error that stops the request.
	 */
	public function handle_woocommerce_rest_pre_insert_shop_order_object( $order, $request, $creating ) {
		if ( ! $order instanceof \WC_Order || ! $request instanceof \WP_REST_Request || ! $this->inventory_controller->is_enabled() ) {
			return $order;
		}

		$requested_id = $request->get_param( self::FIELD_NAME );
		if ( null !== $requested_id ) {
			return $this->set_requested_location( $order, (int) $requested_id );
		}

		if ( (bool) $creating && $this->is_pos_request( $request ) ) {
			$this->set_default_pos_location( $order );
		}
		return $order;
	}

	/**
	 * Save a location the request asked for. It must exist.
	 *
	 * @param \WC_Order $order       The order.
	 * @param int       $location_id The requested location id.
	 * @return \WC_Order|\WP_Error
	 */
	private function set_requested_location( \WC_Order $order, int $location_id ) {
		if ( $location_id === (int) $order->get_meta( self::LOCATION_ID_META_KEY ) ) {
			return $order;
		}
		if ( $order->get_order_stock_reduced() ) {
			return new \WP_Error(
				'woocommerce_rest_location_cannot_change',
				__( 'The order\'s location can\'t change after its stock is reduced.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		try {
			if ( ! ( new LocationDataStore() )->location_exists( $location_id ) ) {
				return new \WP_Error(
					'woocommerce_rest_invalid_location',
					__( 'The location doesn\'t exist.', 'woocommerce' ),
					array( 'status' => 400 )
				);
			}
			$this->save_location( $order, new Location( $location_id ) );
		} catch ( \Exception $e ) {
			$this->log_error( sprintf( 'Could not read location %d for an order: %s', $location_id, $e->getMessage() ) );
			return new \WP_Error(
				'woocommerce_rest_location_read_failed',
				__( 'The location could not be read. Please try again.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}
		return $order;
	}

	/**
	 * Save the default POS location. When there is none, or it can't be read, the order is saved without a location,
	 * because a POS sale must not fail for this.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function set_default_pos_location( \WC_Order $order ): void {
		try {
			$location_id = $this->locations_controller->get_default_location_id( LocationCapability::POS );
			if ( 0 === $location_id ) {
				$this->log_error( 'A Point of Sale order was created without a location, because there is no default Point of Sale location.' );
				return;
			}
			$this->save_location( $order, new Location( $location_id ) );
		} catch ( \Exception $e ) {
			$this->log_error( 'A Point of Sale order was created without a location, because the default location could not be read: ' . $e->getMessage() );
		}
	}

	/**
	 * Check whether the request creates a POS order. The controller sets created_via after this filter runs,
	 * so the value comes from the request, cleaned in the same way.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function is_pos_request( \WP_REST_Request $request ): bool {
		$created_via = $request->get_param( 'created_via' );
		return is_string( $created_via ) && PointOfSaleOrderUtil::CREATED_VIA === sanitize_text_field( wp_unslash( $created_via ) );
	}

	/**
	 * Save the location's id and name on the order. The order is saved later by the REST controller.
	 *
	 * @param \WC_Order $order    The order.
	 * @param Location  $location The location.
	 */
	private function save_location( \WC_Order $order, Location $location ): void {
		$order->update_meta_data( self::LOCATION_ID_META_KEY, (string) $location->get_id() );
		$order->update_meta_data( self::LOCATION_NAME_META_KEY, $location->get_name() );
	}

	/**
	 * Log an error.
	 *
	 * @param string $message The message.
	 */
	private function log_error( string $message ): void {
		wc_get_logger()->error( $message, array( 'source' => 'multi-location-inventory' ) );
	}
}
