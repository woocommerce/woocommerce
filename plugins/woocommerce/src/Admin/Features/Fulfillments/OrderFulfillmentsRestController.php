<?php
/**
 * FulfillmentsAPISchema class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Admin\Features\Fulfillments;

use Automattic\WooCommerce\Internal\Admin\Settings\Exceptions\ApiException;
use Automattic\WooCommerce\Utilities\MetaDataUtil;
use Automattic\WooCommerce\Internal\RestApiControllerBase;
use WC_Order;
use WP_Http;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * OrderFulfillmentsRestController class file.
 *
 * !> Note: This REST controller is only created for `WC_Order` type of entities, that allow
 * !> managing fulfillments only for admins. Regular users can only view their fulfillments.
 * !>
 * !> If you are using another entity type for your fulfillments, you should create a new controller.
 *
 * @package Automattic\WooCommerce\Admin\Features\Fulfillments
 */
class OrderFulfillmentsRestController extends RestApiControllerBase {
	/**
	 * Endpoint namespace.
	 *
	 * @var non-falsy-string
	 */
	protected $namespace = 'wc/v3';

	/**
	 * REST API base.
	 *
	 * @var non-falsy-string
	 */
	protected $rest_base = '/orders/(?P<order_id>[\d]+)/fulfillments';

	/**
	 * Get the WooCommerce REST API namespace for the class.
	 *
	 * @return string
	 */
	protected function get_rest_api_namespace(): string {
		return 'order_fulfillments';
	}

	/**
	 * Register the routes for fulfillments.
	 */
	public function register_routes() {
		// Register the route for getting and setting order fulfillments.
		register_rest_route(
			$this->route_namespace,
			$this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'get_fulfillments' ),
					'permission_callback' => fn( $request ) => $this->check_permission_for_fulfillments( $request ),
					'args'                => $this->get_args_for_get_fulfillments(),
					'schema'              => $this->get_schema_for_get_fulfillments(),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'create_fulfillment' ),
					'permission_callback' => fn( $request ) => $this->check_permission_for_fulfillments( $request ),
					'args'                => $this->get_args_for_create_fulfillment(),
					'schema'              => $this->get_schema_for_create_fulfillment(),
				),
			),
		);

		// Register the route for getting a specific fulfillment.
		register_rest_route(
			$this->route_namespace,
			$this->rest_base . '/(?P<fulfillment_id>[\d]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'get_fulfillment' ),
					'permission_callback' => fn( $request ) => $this->check_permission_for_fulfillments( $request ),
					'args'                => $this->get_args_for_get_fulfillment(),
					'schema'              => $this->get_schema_for_get_fulfillment(),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'update_fulfillment' ),
					'permission_callback' => fn( $request ) => $this->check_permission_for_fulfillments( $request ),
					'args'                => $this->get_args_for_update_fulfillment(),
					'schema'              => $this->get_schema_for_update_fulfillment(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'delete_fulfillment' ),
					'permission_callback' => fn( $request ) => $this->check_permission_for_fulfillments( $request ),
					'args'                => $this->get_args_for_delete_fulfillment(),
					'schema'              => $this->get_schema_for_delete_fulfillment(),
				),
			),
		);

		// Register the route for fulfillment metadata.
		register_rest_route(
			$this->route_namespace,
			$this->rest_base . '/(?P<fulfillment_id>[\d]+)/metadata',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'get_fulfillment_meta' ),
					'permission_callback' => fn( $request ) => $this->check_permission_for_fulfillments( $request ),
					'args'                => $this->get_args_for_get_fulfillment_meta(),
					'schema'              => $this->get_schema_for_get_fulfillment_meta(),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'update_fulfillment_meta' ),
					'permission_callback' => fn( $request ) => $this->check_permission_for_fulfillments( $request ),
					'args'                => $this->get_args_for_update_fulfillment_meta(),
					'schema'              => $this->get_schema_for_update_fulfillment_meta(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'delete_fulfillment_meta' ),
					'permission_callback' => fn( $request ) => $this->check_permission_for_fulfillments( $request ),
					'args'                => $this->get_args_for_delete_fulfillment_meta(),
					'schema'              => $this->get_schema_for_delete_fulfillment_meta(),
				),
			),
		);

		// Register the route for tracking number lookup.
		register_rest_route(
			$this->route_namespace,
			$this->rest_base . '/lookup',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'get_tracking_number_details' ),
					'permission_callback' => fn( $request ) => $this->check_permission_for_fulfillments( $request ),
					'args'                => $this->get_args_for_get_tracking_number_details(),
					'schema'              => $this->get_schema_for_get_tracking_number_details(),
				),
			),
		);
	}

	/**
	 * Permission check for REST API endpoints, given the request method.
	 * For all fulfillments methods that have an order_id, we need to be sure the user has permission to view the order.
	 * For all other methods, we check if the user is logged in as admin and has the required capability.
	 *
	 * @param WP_REST_Request $request The request for which the permission is checked.
	 * @return bool|\WP_Error True if the current user has the capability, otherwise an "Unauthorized" error or False if no error is available for the request method.
	 *
	 * @throws \WP_Error If the URL contains an order, but the order does not exist.
	 */
	protected function check_permission_for_fulfillments( WP_REST_Request $request ) {
		// Fetch the order first if there's an order_id in the request.
		$order = null;
		if ( $request->has_param( 'order_id' ) ) {
			$order_id = $this->resolve_route_id( $request, 'order_id' );
			$order    = wc_get_order( $order_id );

			if ( ! $order ) {
				return new \WP_Error(
					'woocommerce_rest_order_invalid_id',
					esc_html__( 'Invalid order ID.', 'woocommerce' ),
					array( 'status' => esc_attr( WP_Http::NOT_FOUND ) )
				);
			}
		}

		// Check if the user is logged in as admin, and has the required capability.
		// Admins who can manage WooCommerce can view all fulfillments.
		if ( current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return true;
		}

		// Check if the order exists, and if the current user is the owner of the order, and the request is a read request.
		// Guest order fulfillments are rendered server-side via templates, so they don't need REST API access.
		// The get_current_user_id() > 0 check prevents unauthenticated users from accessing guest orders
		// where both get_current_user_id() and get_customer_id() would return 0.
		if ( get_current_user_id() > 0 && get_current_user_id() === $order->get_customer_id() && WP_REST_Server::READABLE === $request->get_method() ) {
			return true;
		}

		// Return an error related to the request method.
		$error_information = $this->get_authentication_error_by_method( $request->get_method() );

		if ( is_null( $error_information ) ) {
			return false;
		}

		return new \WP_Error(
			$error_information['code'],
			$error_information['message'],
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Resolve a route identifier (order or fulfillment id) from the matched URL.
	 *
	 * The native v3 routes carry both ids as URL path segments; the v4 facade injects them
	 * via set_param() after deriving them from the fulfillment. Reading the URL-captured
	 * value first keeps the handler bound to the route it matched, and falls back to the
	 * injected param for the v4 path.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @param string          $key     Either 'order_id' or 'fulfillment_id'.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return int The resolved identifier, or 0 when absent.
	 */
	private function resolve_route_id( WP_REST_Request $request, string $key ): int {
		$url_params = $request->get_url_params();

		return (int) ( $url_params[ $key ] ?? $request->get_param( $key ) );
	}

	/**
	 * Pick the fields a write request is allowed to change from the body.
	 *
	 * Identity fields (id, entity_id, entity_type) and raw storage props are controller-owned,
	 * so they are dropped here and never reach set_props() where they could redirect the write.
	 *
	 * @param array<string, mixed> $params The request body params.
	 * @return array<string, mixed> The mutable subset of the params.
	 */
	private function mutable_request_props( array $params ): array {
		return array_intersect_key( $params, array_flip( array( 'status', 'is_fulfilled' ) ) );
	}

	/**
	 * Get the fulfillments for the order.
	 *
	 * @since 10.1.0
	 * @since 10.8.0 Date fields are returned as ISO 8601 UTC with 'Z' suffix.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response The fulfillments for the order, or an error if the request fails.
	 */
	public function get_fulfillments( WP_REST_Request $request ): WP_REST_Response {
		$order_id     = $this->resolve_route_id( $request, 'order_id' );
		$fulfillments = array();

		// Fetch fulfillments for the order.
		try {
			/**
			 * Fulfillments data store.
			 *
			 * @var \Automattic\WooCommerce\Admin\Features\Fulfillments\DataStore\FulfillmentsDataStore $datastore
			 */
			$datastore    = \WC_Data_Store::load( 'order-fulfillment' );
			$fulfillments = $datastore->read_fulfillments( WC_Order::class, "$order_id" );
		} catch ( \Throwable $e ) {
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				WP_Http::BAD_REQUEST
			);
		}

		// Return the fulfillments.
		return new WP_REST_Response(
			array_map(
				fn( $fulfillment ) => $this->prepare_fulfillment_response_data( $fulfillment->get_raw_data() ),
				$fulfillments
			),
			WP_Http::OK
		);
	}

	/**
	 * Create a new fulfillment with the given data for the order.
	 *
	 * @since 10.1.0
	 * @since 10.8.0 Date fields in the response are returned as ISO 8601 UTC with 'Z' suffix.
	 * @since 10.8.0 Meta data from the request is normalized via MetaDataUtil.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response The created fulfillment, or an error if the request fails.
	 */
	public function create_fulfillment( WP_REST_Request $request ) {
		$order_id        = $this->resolve_route_id( $request, 'order_id' );
		$notify_customer = (bool) $request->get_param( 'notify_customer' );

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			// If the order does not exist, return an error.
			FulfillmentsTracker::track_fulfillment_validation_error( 'create', 'woocommerce_rest_order_invalid_id', $this->check_request_source( $request ) );
			return $this->prepare_error_response(
				'woocommerce_rest_order_invalid_id',
				esc_html__( 'Invalid order ID.', 'woocommerce' ),
				WP_Http::NOT_FOUND
			);
		}

		$lock = $this->lock_order_for_items( $order_id, $request );
		if ( $lock instanceof WP_REST_Response ) {
			return $lock;
		}

		// Create a new fulfillment.
		try {
			$fulfillment = new Fulfillment();
			$params      = (array) $request->get_json_params();
			// Only mutable fields come from the body. Identity (id, entity_id, entity_type) and raw storage
			// props are controller-owned and set below, so a body cannot turn create into an update or
			// attach the fulfillment to another entity.
			$fulfillment->set_props( $this->mutable_request_props( $params ) );
			$fulfillment->set_id( 0 );
			$fulfillment->set_entity_type( WC_Order::class );
			$fulfillment->set_entity_id( "$order_id" );
			if ( isset( $params['meta_data'] ) ) {
				$this->apply_request_meta_data( $params['meta_data'], $fulfillment );
			}

			$this->validate_item_quantities( $fulfillment, array(), $order_id, (bool) $request->get_param( 'skip_quantity_check' ) );
			$fulfillment->save();
			$this->unlock_order( $lock );

			FulfillmentsTracker::track_fulfillment_creation(
				$this->check_request_source( $request ),
				$fulfillment->get_is_fulfilled() ? 'fulfilled' : 'draft',
				$fulfillment->get_item_count() === (int) $order->get_item_count() ? 'full' : 'partial',
				$fulfillment->get_item_count(),
				(int) $order->get_item_count(),
				$notify_customer
			);

			// Track if tracking information was added with this new fulfillment.
			$this->maybe_track_tracking_added( $fulfillment, $request );

			if ( $fulfillment->get_is_fulfilled() && $notify_customer ) {
				/**
				 * Trigger the fulfillment created notification on creating a fulfilled fulfillment.
				 *
				 * @since 10.1.0
				 */
				do_action( 'woocommerce_fulfillment_created_notification', $order_id, $fulfillment, wc_get_order( $order_id ) );
				FulfillmentsTracker::track_fulfillment_notification_sent( 'fulfillment_created', $fulfillment->get_id(), $order_id );
			}
		} catch ( ApiException $ex ) {
			FulfillmentsTracker::track_fulfillment_validation_error( 'create', $ex->getErrorCode(), $this->check_request_source( $request ) );
			return $this->prepare_error_response(
				$ex->getErrorCode(),
				$ex->getMessage(),
				WP_Http::BAD_REQUEST
			);
		} catch ( \Exception $e ) {
			FulfillmentsTracker::track_fulfillment_validation_error( 'create', (string) $e->getCode(), $this->check_request_source( $request ) );
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				WP_Http::BAD_REQUEST
			);
		} finally {
			$this->unlock_order( $lock );
		}

		return new WP_REST_Response( $this->prepare_fulfillment_response_data( $fulfillment->get_raw_data() ), WP_Http::CREATED );
	}

	/**
	 * Get a specific fulfillment for the order.
	 *
	 * @since 10.1.0
	 * @since 10.8.0 Date fields in the response are returned as ISO 8601 UTC with 'Z' suffix.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response The fulfillment for the order, or an error if the request fails.
	 *
	 * @throws \Exception If the fulfillment is not found or is deleted.
	 */
	public function get_fulfillment( WP_REST_Request $request ): WP_REST_Response {
		$order_id       = $this->resolve_route_id( $request, 'order_id' );
		$fulfillment_id = $this->resolve_route_id( $request, 'fulfillment_id' );

		// Fetch the fulfillment for the order.
		try {
			$fulfillment = new Fulfillment( $fulfillment_id );
			$this->validate_fulfillment( $fulfillment, $fulfillment_id, $order_id );
			if ( $fulfillment->get_date_deleted() ) {
				throw new \Exception(
					esc_html__( 'Fulfillment not found.', 'woocommerce' ),
					WP_Http::NOT_FOUND
				);
			}
		} catch ( \Throwable $e ) {
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				WP_Http::BAD_REQUEST
			);
		}

		return new WP_REST_Response(
			$this->prepare_fulfillment_response_data( $fulfillment->get_raw_data() ),
			WP_Http::OK
		);
	}

	/**
	 * Update a specific fulfillment for the order.
	 *
	 * @since 10.1.0
	 * @since 10.8.0 Date fields in the response are returned as ISO 8601 UTC with 'Z' suffix.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response The updated fulfillment, or an error if the request fails.
	 */
	public function update_fulfillment( WP_REST_Request $request ): WP_REST_Response {
		$order_id          = $this->resolve_route_id( $request, 'order_id' );
		$fulfillment_id    = $this->resolve_route_id( $request, 'fulfillment_id' );
		$notify_customer   = (bool) $request->get_param( 'notify_customer' );
		$customer_note_raw = $request->get_param( 'customer_note' );
		$customer_note     = is_string( $customer_note_raw ) ? $customer_note_raw : '';

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			// If the order does not exist, return an error.
			FulfillmentsTracker::track_fulfillment_validation_error( 'update', 'woocommerce_rest_order_invalid_id', $this->check_request_source( $request ) );
			return $this->prepare_error_response(
				'woocommerce_rest_order_invalid_id',
				esc_html__( 'Invalid order ID.', 'woocommerce' ),
				WP_Http::NOT_FOUND
			);
		}

		$lock = $this->lock_order_for_items( $order_id, $request );
		if ( $lock instanceof WP_REST_Response ) {
			return $lock;
		}

		// Update the fulfillment for the order.
		try {
			$fulfillment     = new Fulfillment( $fulfillment_id );
			$previous_state  = $fulfillment->get_is_fulfilled();
			$previous_status = $fulfillment->get_status() ?? 'unfulfilled';
			$this->validate_fulfillment( $fulfillment, $fulfillment_id, $order_id );
			$stored_items = $fulfillment->get_items();

			$params = (array) $request->get_json_params();
			// Only mutable fields come from the body. Identity comes from the route and is set explicitly
			// below, so no field (including a props/props_from_storage payload) can redirect the write to
			// another row or move the fulfillment to another order.
			$fulfillment->set_props( $this->mutable_request_props( $params ) );
			$fulfillment->set_id( $fulfillment_id );
			$fulfillment->set_entity_type( WC_Order::class );
			$fulfillment->set_entity_id( (string) $order_id );
			$next_state = $fulfillment->get_is_fulfilled();

			if ( isset( $params['meta_data'] ) ) {
				$meta_data       = $params['meta_data'];
				$normalized_keys = $this->apply_request_meta_data( $meta_data, $fulfillment );

				// Remove meta keys not in the request. Skip if all entries were malformed
				// (non-empty input but no valid keys), to avoid accidental data loss.
				if ( empty( $meta_data ) || ! empty( $normalized_keys ) ) {
					$existing_meta_data = $fulfillment->get_meta_data();
					foreach ( $existing_meta_data as $meta ) {
						if ( ! in_array( $meta->key, $normalized_keys, true ) ) {
							$fulfillment->delete_meta_data( $meta->key );
						}
					}
				}
			}

			$changed_fields = $fulfillment->get_changes();

			$this->validate_item_quantities( $fulfillment, $stored_items, $order_id, (bool) $request->get_param( 'skip_quantity_check' ) );
			$fulfillment->save();
			$this->unlock_order( $lock );

			FulfillmentsTracker::track_fulfillment_update(
				$this->check_request_source( $request ),
				$fulfillment->get_id(),
				$previous_status,
				$changed_fields,
				$notify_customer
			);

			// Track if tracking information was added or changed in this update.
			$this->maybe_track_tracking_added( $fulfillment, $request, $changed_fields );

			if ( $notify_customer ) {
				if ( ! $previous_state && $next_state ) {
					/**
					 * Trigger the fulfillment created notification on fulfilling a fulfillment.
					 *
					 * @since 10.1.0
					 */
					do_action( 'woocommerce_fulfillment_created_notification', $order_id, $fulfillment, wc_get_order( $order_id ) );
					FulfillmentsTracker::track_fulfillment_notification_sent( 'fulfillment_created', $fulfillment->get_id(), $order_id );
				} elseif ( $next_state ) {
					/**
					 * Trigger the fulfillment updated notification on updating a fulfillment.
					 *
					 * @param int                        $order_id      The order ID.
					 * @param Fulfillment                $fulfillment   The fulfillment object.
					 * @param \WC_Order|\WC_Order_Refund|false $order    The order object.
					 * @param string                     $customer_note Optional customer note from the merchant.
					 *
					 * @since 10.1.0
					 * @since 10.8.0 Added $customer_note parameter.
					 */
					do_action( 'woocommerce_fulfillment_updated_notification', $order_id, $fulfillment, $order, $customer_note );
					FulfillmentsTracker::track_fulfillment_notification_sent( 'fulfillment_updated', $fulfillment->get_id(), $order_id );
				}
			}
		} catch ( ApiException $ex ) {
			FulfillmentsTracker::track_fulfillment_validation_error( 'update', $ex->getErrorCode(), $this->check_request_source( $request ) );
			return $this->prepare_error_response(
				$ex->getErrorCode(),
				$ex->getMessage(),
				WP_Http::BAD_REQUEST
			);
		} catch ( \Exception $e ) {
			FulfillmentsTracker::track_fulfillment_validation_error( 'update', (string) $e->getCode(), $this->check_request_source( $request ) );
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				WP_Http::BAD_REQUEST
			);
		} finally {
			$this->unlock_order( $lock );
		}

		return new WP_REST_Response(
			$this->prepare_fulfillment_response_data( $fulfillment->get_raw_data() ),
			WP_Http::OK
		);
	}

	/**
	 * Delete a specific fulfillment for the order.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response The deleted fulfillment, or an error if the request fails.
	 */
	public function delete_fulfillment( WP_REST_Request $request ) {
		$order_id        = $this->resolve_route_id( $request, 'order_id' );
		$fulfillment_id  = $this->resolve_route_id( $request, 'fulfillment_id' );
		$notify_customer = (bool) $request->get_param( 'notify_customer' );

		// Delete the fulfillment for the order.
		try {
			$fulfillment = new Fulfillment( $fulfillment_id );
			$this->validate_fulfillment( $fulfillment, $fulfillment_id, $order_id );
			$status = $fulfillment->get_status() ?? 'unfulfilled';
			$fulfillment->delete();
			FulfillmentsTracker::track_fulfillment_deletion(
				$this->check_request_source( $request ),
				$fulfillment_id,
				$status,
				$notify_customer
			);
		} catch ( ApiException $ex ) {
			FulfillmentsTracker::track_fulfillment_validation_error( 'delete', $ex->getErrorCode(), $this->check_request_source( $request ) );
			return $this->prepare_error_response(
				$ex->getErrorCode(),
				$ex->getMessage(),
				WP_Http::BAD_REQUEST
			);
		} catch ( \Exception $e ) {
			FulfillmentsTracker::track_fulfillment_validation_error( 'delete', (string) $e->getCode(), $this->check_request_source( $request ) );
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				WP_Http::BAD_REQUEST
			);
		}

		if ( $fulfillment->get_is_fulfilled() && $notify_customer ) {
			/**
			 * Trigger the fulfillment deleted notification.
			 *
			 * @since 10.1.0
			 */
			do_action( 'woocommerce_fulfillment_deleted_notification', $order_id, $fulfillment, wc_get_order( $order_id ) );
			FulfillmentsTracker::track_fulfillment_notification_sent( 'fulfillment_deleted', $fulfillment_id, $order_id );
		}

		return new WP_REST_Response(
			array(
				'message' => __( 'Fulfillment deleted successfully.', 'woocommerce' ),
			),
			WP_Http::OK
		);
	}

	/**
	 * Get the metadata for a specific fulfillment.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response The metadata for the fulfillment, or an error if the request fails.
	 */
	public function get_fulfillment_meta( WP_REST_Request $request ): WP_REST_Response {
		$order_id       = $this->resolve_route_id( $request, 'order_id' );
		$fulfillment_id = $this->resolve_route_id( $request, 'fulfillment_id' );

		// Fetch the metadata for the fulfillment.
		try {
			$fulfillment = new Fulfillment( $fulfillment_id );
			$this->validate_fulfillment( $fulfillment, $fulfillment_id, $order_id );
		} catch ( \Throwable $e ) {
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				WP_Http::BAD_REQUEST
			);
		}

		return new WP_REST_Response(
			$this->prepare_meta_data_for_response( $fulfillment->get_raw_meta_data() ),
			WP_Http::OK
		);
	}

	/**
	 * Update the metadata for a specific fulfillment.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response The updated metadata for the fulfillment, or an error if the request fails.
	 */
	public function update_fulfillment_meta( WP_REST_Request $request ): WP_REST_Response {
		$order_id       = $this->resolve_route_id( $request, 'order_id' );
		$fulfillment_id = $this->resolve_route_id( $request, 'fulfillment_id' );

		$lock = $this->lock_order_for_items( $order_id, $request );
		if ( $lock instanceof WP_REST_Response ) {
			return $lock;
		}

		// Update the metadata for the fulfillment.
		try {
			$fulfillment = new Fulfillment( $fulfillment_id );
			$this->validate_fulfillment( $fulfillment, $fulfillment_id, $order_id );
			$stored_items = $fulfillment->get_items();

			// Update the meta data keys that exist in the request.
			$meta_data       = $request->get_json_params()['meta_data'];
			$normalized_keys = $this->apply_request_meta_data( $meta_data, $fulfillment );

			// Remove meta keys not in the request. Skip if all entries were malformed
			// (non-empty input but no valid keys), to avoid accidental data loss.
			if ( empty( $meta_data ) || ! empty( $normalized_keys ) ) {
				$existing_meta_data = $fulfillment->get_meta_data();
				foreach ( $existing_meta_data as $meta ) {
					if ( ! in_array( $meta->key, $normalized_keys, true ) ) {
						$fulfillment->delete_meta_data( $meta->key );
					}
				}
			}
			$this->validate_item_quantities( $fulfillment, $stored_items, $order_id, (bool) $request->get_param( 'skip_quantity_check' ) );
			$fulfillment->save();
		} catch ( ApiException $ex ) {
			return $this->prepare_error_response(
				$ex->getErrorCode(),
				$ex->getMessage(),
				WP_Http::BAD_REQUEST
			);
		} catch ( \Throwable $e ) {
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				WP_Http::BAD_REQUEST
			);
		} finally {
			$this->unlock_order( $lock );
		}

		return new WP_REST_Response(
			$this->prepare_meta_data_for_response( $fulfillment->get_raw_meta_data() ),
			WP_Http::OK
		);
	}

	/**
	 * Delete the metadata for a specific fulfillment.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response The deleted metadata for the fulfillment, or an error if the request fails.
	 */
	public function delete_fulfillment_meta( WP_REST_Request $request ) {
		$order_id       = $this->resolve_route_id( $request, 'order_id' );
		$fulfillment_id = $this->resolve_route_id( $request, 'fulfillment_id' );

		// Delete the metadata for the fulfillment.
		try {
			$fulfillment = new Fulfillment( $fulfillment_id );
			$this->validate_fulfillment( $fulfillment, $fulfillment_id, $order_id );

			$meta_key = sanitize_text_field( wp_unslash( (string) $request->get_param( 'meta_key' ) ) );
			$fulfillment->delete_meta_data( $meta_key );
			$fulfillment->save();
		} catch ( ApiException $ex ) {
			return $this->prepare_error_response(
				$ex->getErrorCode(),
				$ex->getMessage(),
				WP_Http::BAD_REQUEST
			);
		} catch ( \Throwable $e ) {
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				WP_Http::BAD_REQUEST
			);
		}

		return new WP_REST_Response(
			$this->prepare_meta_data_for_response( $fulfillment->get_raw_meta_data() ),
			WP_Http::OK
		);
	}

	/**
	 * Get the tracking number details for a given tracking number, if possible.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_REST_Response The tracking number details, or an error if the request fails.
	 */
	public function get_tracking_number_details( WP_REST_Request $request ) {
		$order_id        = $this->resolve_route_id( $request, 'order_id' );
		$tracking_number = sanitize_text_field( $request->get_param( 'tracking_number' ) );

		if ( empty( $tracking_number ) ) {
			return $this->prepare_error_response(
				'woocommerce_rest_tracking_number_missing',
				__( 'Tracking number is required.', 'woocommerce' ),
				array( 'status' => WP_Http::BAD_REQUEST )
			);
		}

		if ( ! $order_id ) {
			return $this->prepare_error_response(
				'woocommerce_rest_order_id_missing',
				__( 'Order ID is required.', 'woocommerce' ),
				array( 'status' => WP_Http::BAD_REQUEST )
			);
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order instanceof WC_Order ) {
			return $this->prepare_error_response(
				'woocommerce_rest_order_invalid_id',
				__( 'Invalid order ID.', 'woocommerce' ),
				array( 'status' => WP_Http::NOT_FOUND )
			);
		}

		/**
		 * Parse the tracking number with additional parameters.
		 *
		 * @since 10.1.0
		 */
		$tracking_number_parse_result = apply_filters(
			'woocommerce_fulfillment_parse_tracking_number',
			$tracking_number,
			WC()->countries->get_base_country(),
			$order->get_shipping_country(),
		);

		return new WP_REST_Response( $tracking_number_parse_result, WP_Http::OK );
	}

	/**
	 * Get the arguments for the get order fulfillments endpoint.
	 *
	 * @return array
	 */
	private function get_args_for_get_fulfillments(): array {
		return array(
			'order_id' => array(
				'description' => __( 'Unique identifier for the order.', 'woocommerce' ),
				'type'        => 'integer',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
		);
	}

	/**
	 * Get the schema for the get order fulfillments endpoint.
	 *
	 * @return array
	 */
	private function get_schema_for_get_fulfillments(): array {
		$schema          = $this->get_base_schema();
		$schema['title'] = __( 'Get fulfillments response.', 'woocommerce' );
		$schema['type']  = 'array';
		$schema['items'] = array(
			'type'       => 'object',
			'properties' => $this->get_read_schema_for_fulfillment(),
		);
		return $schema;
	}

	/**
	 * Get the arguments for the create fulfillment endpoint.
	 *
	 * @return array
	 */
	private function get_args_for_create_fulfillment(): array {
		return $this->get_write_args_for_fulfillment( true );
	}

	/**
	 * Get the schema for the create fulfillment endpoint.
	 *
	 * @return array
	 */
	private function get_schema_for_create_fulfillment(): array {
		$schema               = $this->get_base_schema();
		$schema['title']      = __( 'Create fulfillment response.', 'woocommerce' );
		$schema['properties'] = $this->get_read_schema_for_fulfillment();
		return $schema;
	}

	/**
	 * Get the arguments for the get fulfillment endpoint.
	 *
	 * @return array
	 */
	private function get_args_for_get_fulfillment(): array {
		return array(
			'order_id'       => array(
				'description' => __( 'Unique identifier for the order.', 'woocommerce' ),
				'type'        => 'integer',
				'context'     => array( 'view', 'edit' ),
				'required'    => true,
			),
			'fulfillment_id' => array(
				'description' => __( 'Unique identifier for the fulfillment.', 'woocommerce' ),
				'type'        => 'integer',
				'context'     => array( 'view', 'edit' ),
				'required'    => true,
			),
		);
	}

	/**
	 * Get the schema for the get fulfillment endpoint.
	 *
	 * @return array
	 */
	private function get_schema_for_get_fulfillment(): array {
		$schema               = $this->get_base_schema();
		$schema['title']      = __( 'Get fulfillment response.', 'woocommerce' );
		$schema['properties'] = $this->get_read_schema_for_fulfillment();

		return $schema;
	}

	/**
	 * Get the arguments for the update fulfillment endpoint.
	 *
	 * @return array
	 */
	private function get_args_for_update_fulfillment(): array {
		return $this->get_write_args_for_fulfillment( false );
	}

	/**
	 * Get the schema for the update fulfillment endpoint.
	 *
	 * @return array
	 */
	private function get_schema_for_update_fulfillment(): array {
		$schema               = $this->get_base_schema();
		$schema['title']      = __( 'Update fulfillment response.', 'woocommerce' );
		$schema['type']       = 'object';
		$schema['properties'] = $this->get_read_schema_for_fulfillment();

		return $schema;
	}

	/**
	 * Get the arguments for the delete fulfillment endpoint.
	 *
	 * @return array
	 */
	private function get_args_for_delete_fulfillment(): array {
		return array(
			'order_id'        => array(
				'description' => __( 'Unique identifier for the order.', 'woocommerce' ),
				'type'        => 'integer',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'fulfillment_id'  => array(
				'description' => __( 'Unique identifier for the fulfillment.', 'woocommerce' ),
				'type'        => 'integer',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'notify_customer' => array(
				'description' => __( 'Whether to notify the customer about the fulfillment update.', 'woocommerce' ),
				'type'        => 'boolean',
				'default'     => false,
				'required'    => false,
				'context'     => array( 'view', 'edit' ),
			),
		);
	}

	/**
	 * Get the schema for the delete fulfillment endpoint.
	 *
	 * @return array
	 */
	private function get_schema_for_delete_fulfillment(): array {
		$schema               = $this->get_base_schema();
		$schema['title']      = __( 'Delete fulfillment response.', 'woocommerce' );
		$schema['properties'] = array(
			'message' => array(
				'description' => __( 'The response message.', 'woocommerce' ),
				'type'        => 'string',
				'required'    => true,
			),
		);

		return $schema;
	}

	/**
	 * Get the arguments for the get fulfillment meta endpoint.
	 *
	 * @return array
	 */
	private function get_args_for_get_fulfillment_meta(): array {
		return array(
			'order_id'       => array(
				'description' => __( 'Unique identifier for the order.', 'woocommerce' ),
				'type'        => 'integer',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'fulfillment_id' => array(
				'description' => __( 'Unique identifier for the fulfillment.', 'woocommerce' ),
				'type'        => 'integer',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
		);
	}

	/**
	 * Get the schema for the get fulfillment meta endpoint.
	 *
	 * @return array
	 */
	private function get_schema_for_get_fulfillment_meta(): array {
		$schema          = $this->get_base_schema();
		$schema['title'] = __( 'Get fulfillment meta data response.', 'woocommerce' );
		$schema['type']  = 'array';
		$schema['items'] = array(
			'description' => __( 'The meta data object.', 'woocommerce' ),
			'type'        => 'object',
			'properties'  => $this->get_schema_for_meta_data(),
		);

		return $schema;
	}

	/**
	 * Get the arguments for the update fulfillment meta endpoint.
	 *
	 * @return array
	 */
	private function get_args_for_update_fulfillment_meta(): array {
		return array(
			'order_id'            => array(
				'description' => __( 'Unique identifier for the order.', 'woocommerce' ),
				'type'        => 'integer',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'fulfillment_id'      => array(
				'description' => __( 'Unique identifier for the fulfillment.', 'woocommerce' ),
				'type'        => 'integer',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'meta_data'           => array(
				'description' => __( 'The meta data array.', 'woocommerce' ),
				'type'        => 'array',
				'required'    => true,
				'items'       => array(
					'description' => __( 'The meta data object.', 'woocommerce' ),
					'type'        => 'object',
					'properties'  => $this->get_schema_for_meta_data(),
				),
			),
			'skip_quantity_check' => array(
				'description' => __( 'Whether to accept more of an order item than is left to fulfill, for example for a replacement shipment. Items that are not on the order are always rejected.', 'woocommerce' ),
				'type'        => 'boolean',
				'default'     => false,
				'required'    => false,
				'context'     => array( 'view', 'edit' ),
			),
		);
	}

	/**
	 * Get the schema for the update fulfillment meta endpoint.
	 *
	 * @return array
	 */
	private function get_schema_for_update_fulfillment_meta(): array {
		$schema          = $this->get_base_schema();
		$schema['title'] = __( 'Update fulfillment meta data response.', 'woocommerce' );
		$schema['type']  = 'array';
		$schema['items'] = array(
			'description' => __( 'The meta data object.', 'woocommerce' ),
			'type'        => 'object',
			'properties'  => $this->get_schema_for_meta_data(),
		);

		return $schema;
	}

	/**
	 * Get the arguments for the delete fulfillment meta endpoint.
	 *
	 * @return array
	 */
	private function get_args_for_delete_fulfillment_meta(): array {
		return array(
			'order_id'       => array(
				'description' => __( 'Unique identifier for the order.', 'woocommerce' ),
				'type'        => 'integer',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'fulfillment_id' => array(
				'description' => __( 'Unique identifier for the fulfillment.', 'woocommerce' ),
				'type'        => 'integer',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'meta_key'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'description' => __( 'The meta key to delete.', 'woocommerce' ),
				'type'        => 'string',
				'required'    => true,
			),
		);
	}

	/**
	 * Get the schema for the delete fulfillment meta endpoint.
	 *
	 * @return array
	 */
	private function get_schema_for_delete_fulfillment_meta(): array {
		$schema          = $this->get_base_schema();
		$schema['title'] = __( 'Delete fulfillment meta data response.', 'woocommerce' );
		$schema['type']  = 'array';
		$schema['items'] = array(
			'description' => __( 'The meta data object.', 'woocommerce' ),
			'type'        => 'object',
			'properties'  => $this->get_schema_for_meta_data(),
		);

		return $schema;
	}

	/**
	 * Get the arguments for the get tracking number details endpoint.
	 *
	 * @return array
	 */
	private function get_args_for_get_tracking_number_details(): array {
		return array(
			'order_id'        => array(
				'description' => __( 'Unique identifier for the order.', 'woocommerce' ),
				'type'        => 'integer',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'tracking_number' => array(
				'description' => __( 'The tracking number to look up.', 'woocommerce' ),
				'type'        => 'string',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
		);
	}

	/**
	 * Get the schema for the get tracking number details endpoint.
	 *
	 * @return array
	 */
	private function get_schema_for_get_tracking_number_details(): array {
		$schema               = $this->get_base_schema();
		$schema['title']      = __( 'The tracking number details response.', 'woocommerce' );
		$schema['properties'] = array(
			'tracking_number'   => array(
				'description' => __( 'The tracking number.', 'woocommerce' ),
				'type'        => 'string',
				'required'    => true,
			),
			'shipping_provider' => array(
				'description' => __( 'The shipping provider.', 'woocommerce' ),
				'type'        => 'string',
				'required'    => true,
			),
			'tracking_url'      => array(
				'description' => __( 'The tracking URL.', 'woocommerce' ),
				'type'        => 'string',
				'required'    => true,
			),
			'possibilities'     => array(
				'description' => __( 'Ambiguous shipping providers list.', 'woocommerce' ),
				'type'        => 'array',
				'required'    => false,
				'items'       => array(
					'type' => 'string',
				),
			),
		);
		return $schema;
	}

	/**
	 * Get the base schema for the fulfillment with a read context.
	 *
	 * @return array
	 */
	private function get_read_schema_for_fulfillment() {
		return array(
			'id'           => array(
				'description' => __( 'Unique identifier for the fulfillment.', 'woocommerce' ),
				'type'        => 'integer',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'entity_type'  => array(
				'description' => __( 'The type of entity for which the fulfillment is created.', 'woocommerce' ),
				'type'        => 'string',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'entity_id'    => array(
				'description' => __( 'Unique identifier for the entity.', 'woocommerce' ),
				'type'        => 'string',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'status'       => array(
				'description' => __( 'The status of the fulfillment.', 'woocommerce' ),
				'type'        => 'string',
				'default'     => 'unfulfilled',
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'is_fulfilled' => array(
				'description' => __( 'Whether the fulfillment is fulfilled.', 'woocommerce' ),
				'type'        => 'boolean',
				'default'     => false,
				'required'    => true,
				'context'     => array( 'view', 'edit' ),
			),
			'date_updated' => array(
				'description' => __( 'The date the fulfillment was last updated.', 'woocommerce' ),
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'required'    => true,
			),
			'date_deleted' => array(
				'description' => __( 'The date the fulfillment was deleted.', 'woocommerce' ),
				'anyOf'       => array(
					array(
						'type' => 'string',
					),
					array(
						'type' => 'null',
					),
				),
				'default'     => null,
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'required'    => true,
			),
			'meta_data'    => array(
				'description' => __( 'Meta data for the fulfillment.', 'woocommerce' ),
				'type'        => 'array',
				'required'    => true,
				'items'       => $this->get_schema_for_meta_data(),
			),
		);
	}

	/**
	 * Get the base args for the fulfillment with a write context.
	 *
	 * @param bool $is_create Whether the args list is for a create request.
	 *
	 * @return array
	 */
	private function get_write_args_for_fulfillment( bool $is_create = false ) {
		return array_merge(
			! $is_create ? array(
				'fulfillment_id' => array(
					'description' => __( 'Unique identifier for the fulfillment.', 'woocommerce' ),
					'type'        => 'integer',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
			) : array(),
			array(
				'status'              => array(
					'description' => __( 'The status of the fulfillment.', 'woocommerce' ),
					'type'        => 'string',
					'default'     => 'unfulfilled',
					'required'    => false,
					'context'     => array( 'view', 'edit' ),
				),
				'is_fulfilled'        => array(
					'description' => __( 'Whether the fulfillment is fulfilled.', 'woocommerce' ),
					'type'        => 'boolean',
					'default'     => false,
					'required'    => false,
					'context'     => array( 'view', 'edit' ),
				),
				'meta_data'           => array(
					'description' => __( 'Meta data for the fulfillment.', 'woocommerce' ),
					'type'        => 'array',
					'required'    => true,
					'schema'      => $this->get_schema_for_meta_data(),
				),
				'notify_customer'     => array(
					'description' => __( 'Whether to notify the customer about the fulfillment update.', 'woocommerce' ),
					'type'        => 'boolean',
					'default'     => false,
					'required'    => false,
					'context'     => array( 'view', 'edit' ),
				),
				'skip_quantity_check' => array(
					'description' => __( 'Whether to accept more of an order item than is left to fulfill, for example for a replacement shipment. Items that are not on the order are always rejected.', 'woocommerce' ),
					'type'        => 'boolean',
					'default'     => false,
					'required'    => false,
					'context'     => array( 'view', 'edit' ),
				),
			),
			! $is_create ? array(
				'customer_note' => array(
					'description'       => __( 'A note from the merchant to include in the customer notification email. Basic HTML (links, bold, italic) is preserved; scripts and unsafe markup are stripped.', 'woocommerce' ),
					'type'              => 'string',
					'default'           => '',
					'required'          => false,
					'sanitize_callback' => 'wp_kses_post',
					'context'           => array( 'edit' ),
				),
			) : array()
		);
	}

	/**
	 * Get the schema for the meta data.
	 *
	 * @return array
	 */
	private function get_schema_for_meta_data(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'    => array(
					'description' => __( 'The unique identifier for the meta data. Set `0` for new records.', 'woocommerce' ),
					'type'        => 'integer',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'key'   => array(
					'description' => __( 'The key of the meta data.', 'woocommerce' ),
					'type'        => 'string',
					'required'    => true,
					'context'     => array( 'view', 'edit' ),
				),
				'value' => array(
					'description' => __( 'The value of the meta data.', 'woocommerce' ),
					'type'        => 'string',
					'required'    => true,
					'context'     => array( 'view', 'edit' ),
				),
			),
			'required'   => true,
			'context'    => array( 'view', 'edit' ),
			'readonly'   => true,
		);
	}

	/**
	 * Prepare an error response.
	 *
	 * @param string $code The error code.
	 * @param string $message The error message.
	 * @param int    $status The HTTP status code.
	 *
	 * @return WP_REST_Response The error response.
	 */
	private function prepare_error_response( $code, $message, $status ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'code'    => $code,
				'message' => $message,
				'data'    => array( 'status' => $status ),
			),
			$status
		);
	}

	/**
	 * Validate the fulfillment.
	 *
	 * @param Fulfillment $fulfillment The fulfillment object.
	 * @param int         $fulfillment_id The fulfillment ID.
	 * @param int         $order_id The order ID.
	 *
	 * @throws \Exception If the fulfillment ID is invalid.
	 */
	private function validate_fulfillment( Fulfillment $fulfillment, int $fulfillment_id, int $order_id ) {
		if ( $fulfillment->get_id() !== $fulfillment_id || $fulfillment->get_entity_type() !== WC_Order::class || $fulfillment->get_entity_id() !== "$order_id" ) {
			throw new \Exception( esc_html__( 'Invalid fulfillment ID.', 'woocommerce' ) );
		}
	}

	/**
	 * Lock the order's fulfillments when the request sends items, so that two requests cannot both fulfill the same ones.
	 *
	 * @param int             $order_id The order ID.
	 * @param WP_REST_Request $request  The request object.
	 *
	 * @return array|WP_REST_Response|null The lock, null when the request has no items, or an error response.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @phpstan-return array{table:string, name:string, value:string}|WP_REST_Response|null
	 */
	private function lock_order_for_items( int $order_id, WP_REST_Request $request ) {
		$params    = (array) $request->get_json_params();
		$meta_data = $params['meta_data'] ?? null;
		$meta_keys = is_array( $meta_data ) ? array_column( MetaDataUtil::normalize( $meta_data, 0 ), 'key' ) : array();
		if ( ! in_array( '_items', $meta_keys, true ) ) {
			return null;
		}

		$lock = FulfillmentOrderLock::acquire( $order_id );
		if ( null === $lock ) {
			return $this->prepare_error_response(
				'woocommerce_fulfillment_error',
				__( 'The fulfillments of this order are being changed by another request. Please try again.', 'woocommerce' ),
				WP_Http::CONFLICT
			);
		}
		if ( false === $lock ) {
			return $this->prepare_error_response(
				'woocommerce_fulfillment_error',
				__( 'Could not lock the fulfillments of this order. Please try again.', 'woocommerce' ),
				WP_Http::INTERNAL_SERVER_ERROR
			);
		}

		return $lock;
	}

	/**
	 * Release a lock from lock_order_for_items(). Does nothing when it was already released.
	 *
	 * @param array|null $lock The lock.
	 *
	 * @phpstan-param array{table:string, name:string, value:string}|null $lock
	 */
	private function unlock_order( ?array $lock ): void {
		if ( null !== $lock ) {
			FulfillmentOrderLock::release( $lock );
		}
	}

	/**
	 * Check that every item is on the order, and that enough is left of each one whose quantity goes up.
	 *
	 * Refunds do not change fulfilled fulfillments, so one can hold more than the order has left.
	 * Quantities that stay the same or go down are accepted to keep those editable.
	 *
	 * @param Fulfillment $fulfillment  The fulfillment with the requested items.
	 * @param array       $stored_items The items the fulfillment had before the request.
	 * @param int         $order_id     The order ID.
	 * @param bool        $skip_limit   Whether to accept more than is left. Items still have to be on the order.
	 *
	 * @throws FulfillmentException If an item is not on the order, or not enough of it is left.
	 *
	 * @phpstan-param array<int, mixed> $stored_items
	 */
	private function validate_item_quantities( Fulfillment $fulfillment, array $stored_items, int $order_id, bool $skip_limit ): void {
		$requested = $this->sum_item_quantities( $fulfillment->get_meta( '_items', true ) );
		if ( null === $requested ) {
			// The data store rejects malformed items with its own error.
			return;
		}

		$stored    = $this->sum_item_quantities( $stored_items ) ?? array();
		$increased = array_filter(
			$requested,
			function ( $qty, $item_id ) use ( $stored ) {
				return ! isset( $stored[ $item_id ] ) || $qty > $stored[ $item_id ];
			},
			ARRAY_FILTER_USE_BOTH
		);
		if ( empty( $increased ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			throw new FulfillmentException( esc_html__( 'Invalid order ID.', 'woocommerce' ) );
		}

		$order_items = $order->get_items();
		foreach ( $increased as $item_id => $qty ) {
			if ( ! isset( $order_items[ $item_id ] ) ) {
				/* translators: %d: order item ID. */
				throw new FulfillmentException( sprintf( esc_html__( 'Item #%d is not part of this order.', 'woocommerce' ), (int) $item_id ) );
			}
		}
		if ( $skip_limit ) {
			return;
		}

		/**
		 * Fulfillments data store.
		 *
		 * @var \Automattic\WooCommerce\Admin\Features\Fulfillments\DataStore\FulfillmentsDataStore $datastore
		 */
		$datastore          = \WC_Data_Store::load( 'order-fulfillment' );
		$other_fulfillments = array_filter(
			$datastore->read_fulfillments( WC_Order::class, "$order_id" ),
			function ( $other ) use ( $fulfillment ) {
				return $other->get_id() !== $fulfillment->get_id();
			}
		);
		$pending_items      = FulfillmentUtils::get_pending_items( $order, $other_fulfillments );

		foreach ( $increased as $item_id => $qty ) {
			$available = round( (float) ( $pending_items[ $item_id ]['qty'] ?? 0 ), 6 );
			if ( $qty > $available ) {
				/* translators: 1: order item ID, 2: quantity left to fulfill. */
				throw new FulfillmentException( sprintf( esc_html__( 'The quantity of item #%1$d is more than the %2$s left to fulfill.', 'woocommerce' ), (int) $item_id, esc_html( (string) $available ) ) );
			}
		}
	}

	/**
	 * Add up the quantity of each item.
	 *
	 * @param mixed $items The fulfillment items.
	 *
	 * @return array<int, float>|null Quantities by order item ID, or null when an item is malformed.
	 */
	private function sum_item_quantities( $items ): ?array {
		if ( ! is_array( $items ) ) {
			return null;
		}

		$quantities = array();
		foreach ( $items as $item ) {
			$item_id = is_array( $item ) ? ( $item['item_id'] ?? null ) : null;
			$qty     = is_array( $item ) ? ( $item['qty'] ?? null ) : null;
			if ( ! is_int( $item_id ) || $item_id <= 0 || ! ( is_int( $qty ) || is_float( $qty ) ) || $qty <= 0 ) {
				return null;
			}
			// Rounded because adding fractional quantities leaves a tiny difference.
			$quantities[ $item_id ] = round( ( $quantities[ $item_id ] ?? 0.0 ) + (float) $qty, 6 );
		}
		return $quantities;
	}

	/**
	 * Check the request source by inspecting headers or parameters.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return string The request source identifier.
	 */
	protected function check_request_source( WP_REST_Request $request ): string {
		// Check for a custom header.
		if ( $request->get_header( 'X-WC-Fulfillments-UI' ) ) {
			return 'fulfillments_modal';
		}

		return 'api'; // Default to API if no specific source is identified.
	}

	/**
	 * Track fulfillment_tracking_added if tracking information was added or changed.
	 *
	 * For new fulfillments ($changes is empty), fires whenever a tracking number is present.
	 * For updates, only fires when tracking-related meta (_tracking_number, _shipment_provider,
	 * or _tracking_url) actually changed.
	 *
	 * @param Fulfillment     $fulfillment The fulfillment object (after save).
	 * @param WP_REST_Request $request     The original request.
	 * @param array           $changes     The changes from Fulfillment::get_changes(), empty for creates.
	 *
	 * @phpstan-ignore-next-line missingType.generics
	 */
	private function maybe_track_tracking_added( Fulfillment $fulfillment, WP_REST_Request $request, array $changes = array() ): void {
		$tracking_number = $fulfillment->get_tracking_number();
		if ( empty( $tracking_number ) ) {
			return;
		}

		// For updates, only track when tracking-related meta actually changed.
		if ( ! empty( $changes ) ) {
			$meta_changes     = $changes['meta_data'] ?? array();
			$tracking_changed = array_key_exists( '_tracking_number', $meta_changes )
				|| array_key_exists( '_shipment_provider', $meta_changes )
				|| array_key_exists( '_tracking_url', $meta_changes );
			if ( ! $tracking_changed ) {
				return;
			}
		}

		$source            = $this->check_request_source( $request );
		$shipping_option   = $fulfillment->get_meta( '_shipping_option', true );
		$shipping_option   = ! empty( $shipping_option ) ? $shipping_option : '';
		$shipment_provider = $fulfillment->get_shipment_provider() ?? '';
		$is_custom         = 'other' === $shipment_provider;

		$entry_method      = FulfillmentsTracker::determine_tracking_entry_method( $source, $shipping_option );
		$resolved_provider = FulfillmentUtils::resolve_provider_name( $fulfillment );

		FulfillmentsTracker::track_fulfillment_tracking_added(
			$fulfillment->get_id(),
			$entry_method,
			$resolved_provider,
			$is_custom
		);
	}

	/**
	 * Apply request-supplied meta data to a fulfillment, routing `_date_fulfilled`
	 * through {@see Fulfillment::set_date_fulfilled()} so the UTC normalization
	 * contract is preserved regardless of input path.
	 *
	 * @since 10.8.0
	 *
	 * @param mixed       $meta_data   Raw meta data from the request (non-array values are ignored).
	 * @param Fulfillment $fulfillment Target fulfillment.
	 * @return array<int, string> Normalized meta keys present in the request.
	 */
	private function apply_request_meta_data( $meta_data, Fulfillment $fulfillment ): array {
		if ( ! is_array( $meta_data ) ) {
			return array();
		}

		$normalized = MetaDataUtil::normalize( $meta_data, 0 );
		foreach ( $normalized as $meta ) {
			if ( '_date_fulfilled' === $meta['key'] && is_string( $meta['value'] ) ) {
				$fulfillment->set_date_fulfilled( $meta['value'] );
				continue;
			}
			$fulfillment->update_meta_data( $meta['key'], $meta['value'], $meta['id'] );
		}

		return array_column( $normalized, 'key' );
	}

	/**
	 * Format the fulfillment raw data for a REST response by converting every
	 * UTC-stored datetime field into an ISO 8601 string with explicit 'Z' suffix.
	 *
	 * @since 10.8.0
	 * @param array<string, mixed> $raw_data The fulfillment raw data.
	 * @return array<string, mixed>
	 */
	private function prepare_fulfillment_response_data( array $raw_data ): array {
		$raw_data['date_updated'] = $this->format_utc_date_iso8601( $raw_data['date_updated'] ?? null );
		$raw_data['date_deleted'] = $this->format_utc_date_iso8601( $raw_data['date_deleted'] ?? null );

		if ( isset( $raw_data['meta_data'] ) && is_array( $raw_data['meta_data'] ) ) {
			$raw_data['meta_data'] = $this->prepare_meta_data_for_response( $raw_data['meta_data'] );
		}

		return $raw_data;
	}

	/**
	 * Format `_date_fulfilled` entries in a meta data array as ISO 8601 with 'Z'
	 * suffix. All other entries pass through unchanged.
	 *
	 * @since 10.8.0
	 *
	 * @param array<int, mixed> $meta_data Raw meta data array.
	 * @return array<int, mixed>
	 */
	private function prepare_meta_data_for_response( array $meta_data ): array {
		foreach ( $meta_data as &$meta ) {
			if ( is_array( $meta ) && isset( $meta['key'], $meta['value'] ) && '_date_fulfilled' === $meta['key'] && is_string( $meta['value'] ) ) {
				$meta['value'] = $this->format_utc_date_iso8601( $meta['value'] );
			}
		}
		unset( $meta );

		return $meta_data;
	}

	/**
	 * Convert a UTC 'Y-m-d H:i:s' datetime string to ISO 8601 with 'Z' suffix.
	 *
	 * @since 10.8.0
	 * @param string|null $date UTC datetime string.
	 * @return string|null ISO 8601 string with 'Z' suffix, or null for empty input.
	 */
	private function format_utc_date_iso8601( ?string $date ): ?string {
		if ( null === $date || '' === $date ) {
			return null;
		}
		$formatted = wc_rest_prepare_date_response( $date );
		return null === $formatted ? null : $formatted . 'Z';
	}
}
