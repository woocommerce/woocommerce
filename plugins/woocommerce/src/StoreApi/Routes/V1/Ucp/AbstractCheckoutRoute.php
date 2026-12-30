<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Routes\V1\Ucp;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\StoreApi\Schemas\V1\OrderSchema;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\StoreApi\Utilities\SessionConcurrencyGuard;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\CheckoutMapper;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\CheckoutSessionClaim;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\IdempotencyClaim;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Utils;
use Automattic\WooCommerce\Utilities\ShippingUtil;

/**
 * Shared behaviour of the UCP checkout routes.
 *
 * A checkout is a cart session promoted through `POST /checkout-sessions`, so its id is the
 * cart id and every cart route rule applies: path-bound token session, no nonce, last-wins
 * writes. The checkout's own state sits beside the cart in the WC session.
 */
abstract class AbstractCheckoutRoute extends AbstractCartRoute {
	/**
	 * The routes schema.
	 *
	 * @var string
	 */
	const SCHEMA_TYPE = 'ucp-checkout';

	/**
	 * Id given to a shipping address the request sends without one.
	 */
	private const DEFAULT_DESTINATION_ID = 'shipping_address';

	/**
	 * The capability this route answers for.
	 *
	 * @return string
	 */
	protected function capability(): string {
		return Utils::CAPABILITY_CHECKOUT;
	}

	/**
	 * Build the `ucp` envelope, with the `payment_handlers` registry a checkout response requires.
	 *
	 * Empty: these routes take no payment, and `complete` hands the buyer to the store instead.
	 *
	 * @param string $status Response status, `success` or `error`.
	 * @return array
	 */
	protected function ucp_metadata( string $status ): array {
		$metadata                     = parent::ucp_metadata( $status );
		$metadata['payment_handlers'] = new \stdClass();

		return $metadata;
	}

	/**
	 * Build the response for a checkout id that does not resolve.
	 *
	 * Unlike the cart routes, a 404: the checkout REST binding names it as a transport error.
	 *
	 * @return \WP_REST_Response
	 */
	protected function ucp_not_found(): \WP_REST_Response {
		return $this->ucp_error( 'not_found', __( 'Checkout session not found.', 'woocommerce' ), 'unrecoverable', 404, '$.id' );
	}

	/**
	 * The claim the request in progress holds on its checkout, if it took one.
	 *
	 * @var CheckoutSessionClaim|null
	 */
	private $claim = null;

	/**
	 * Whether the request still owns its checkout, which one that outlived its claim does not.
	 *
	 * @return bool
	 */
	protected function owns_checkout(): bool {
		return null !== $this->claim && $this->claim->is_held();
	}

	/**
	 * Dispatch the request, letting only one request at a time change a checkout.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	protected function get_response_by_request_method( \WP_REST_Request $request ) {
		if ( 'GET' === $request->get_method() || '' === $this->route_cart_id( $request ) ) {
			return parent::get_response_by_request_method( $request );
		}

		$claim = CheckoutSessionClaim::acquire( $this->bound_session_key() );

		if ( false === $claim ) {
			return $this->ucp_error( 'CONFLICT', __( 'This checkout session is being changed by another request. Please try again.', 'woocommerce' ), 'recoverable', 409, '$.status' );
		}

		if ( null === $claim ) {
			$response = $this->ucp_error( 'TRANSPORT_ERROR', __( 'The checkout session could not be locked. Please try again.', 'woocommerce' ), 'recoverable', 503 );
			$response->header( 'Retry-After', (string) IdempotencyClaim::RETRY_AFTER_SECONDS );

			return $response;
		}

		$this->claim = $claim;

		$held = true;

		try {
			// The session was loaded before the claim was held, and a route may write to it without opening the checkout.
			$response = $this->refuse_changed_session() ?? parent::get_response_by_request_method( $request );
		} finally {
			$session  = WC()->session;
			$saveable = ! $session || method_exists( $session, 'save_data' );
			$held     = $claim->is_held();

			if ( $session && $saveable ) {
				if ( $held ) {
					// Saved before the release, so the next request to take the claim loads what this one wrote.
					$session->save_data();
				} else {
					// The claim's new owner may have saved the session since: neither save may write over it.
					remove_action( 'shutdown', array( $session, 'save_data' ), 20 );
				}
			}

			// A session that cannot be saved on demand keeps the claim until shutdown, after it saves itself.
			if ( $saveable ) {
				$claim->release();
			}

			// The route instance outlives the request.
			$this->claim = null;

			// Here, so it also runs when the route threw after doing that work.
			if ( ! $held ) {
				$this->discard_unsaved_work();
			}
		}

		// Nothing was saved, so the change the response reports was not made, and must not be stored for a replay either.
		if ( ! $held && $response instanceof \WP_REST_Response && $response->get_status() < 400 ) {
			return $this->taken_over_response();
		}

		return $response;
	}

	/**
	 * Undo what a request that lost its claim did outside its session, which was not saved.
	 *
	 * @return void
	 */
	protected function discard_unsaved_work(): void {}

	/**
	 * Build the response refusing a request that lost its claim to another.
	 *
	 * @return \WP_REST_Response
	 */
	protected function taken_over_response(): \WP_REST_Response {
		return $this->ucp_error( 'CONFLICT', __( 'This checkout session was taken over by another request. Please try again.', 'woocommerce' ), 'recoverable', 409, '$.status' );
	}

	/**
	 * Refuse a request whose session another request saved after this one loaded it.
	 *
	 * @return \WP_REST_Response|null The 409, or null when the session is as it was loaded.
	 */
	private function refuse_changed_session(): ?\WP_REST_Response {
		if ( ! WC()->session || ! SessionConcurrencyGuard::has_changed( WC()->session ) ) {
			return null;
		}

		return $this->ucp_error( 'CONFLICT', __( 'This checkout session was changed by another request. Please try again.', 'woocommerce' ), 'recoverable', 409, '$.status' );
	}

	/**
	 * Load the state of the checkout the route path names, refusing one that cannot be acted on.
	 *
	 * @param bool $for_update Whether the request changes the checkout, which a completed, canceled or paid-but-unconfirmed one refuses.
	 * @return array<string, mixed>|\WP_REST_Response The state, or the 404/409 error response.
	 */
	protected function open_checkout( bool $for_update ) {
		if ( $for_update ) {
			$stored    = WC()->session ? WC()->session->get( self::CHECKOUT_SESSION_KEY ) : null;
			$order_ids = array_unique(
				array_filter(
					array_map(
						'absint',
						array(
							$this->get_draft_order_id(),
							is_array( $stored ) ? ( $stored['order_id'] ?? 0 ) : 0,
						)
					)
				)
			);

			foreach ( $order_ids as $order_id ) {
				if ( ! OrderController::lock_order( $order_id ) ) {
					return $this->ucp_error( 'CONFLICT', OrderController::get_order_lock_error_message(), 'recoverable', 409, '$.status' );
				}
			}

			// Checked again: the Store API checkout may have saved the session while this request waited for a lock.
			$refusal = $this->refuse_changed_session();

			if ( null !== $refusal ) {
				return $refusal;
			}
		}

		$state = $this->checkout_state();

		if ( null === $state ) {
			return $this->ucp_not_found();
		}

		if ( $for_update ) {
			if ( $this->is_terminal( $state ) ) {
				return $this->ucp_conflict();
			}

			if ( $this->awaits_confirmation( $state ) ) {
				return $this->ucp_conflict( __( 'This checkout session is awaiting confirmation of a payment the buyer already made.', 'woocommerce' ) );
			}
		}

		return $state;
	}

	/**
	 * Whether the handed-off order holds a payment the store has yet to confirm, such as a bank transfer.
	 *
	 * The buyer paid in the browser, where the cart would have been emptied; this session was not, so
	 * it is locked until the store accepts or cancels that payment, or a second order would be made.
	 *
	 * @param array<string, mixed> $state Checkout state.
	 * @return bool
	 */
	protected function awaits_confirmation( array $state ): bool {
		$order = empty( $state['order_id'] ) ? null : wc_get_order( (int) $state['order_id'] );

		return $order instanceof \WC_Order && ! $order->has_status( $this->payable_statuses( $order ) );
	}

	/**
	 * The statuses in which the payment page still takes an order, as `WC_Order::needs_payment()` lists them.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string>
	 */
	protected function payable_statuses( \WC_Order $order ): array {
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Core's hook, documented in WC_Order::needs_payment().
		return (array) apply_filters( 'woocommerce_valid_order_statuses_for_payment', array( OrderStatus::PENDING, OrderStatus::FAILED ), $order );
	}

	/**
	 * Cancel the order handed to the buyer while its payment page would still take it, and forget the hand-off.
	 *
	 * Once the checkout changes or ends, that order no longer matches it and must not be paid.
	 * The state is saved without the hand-off, unless the order was paid meanwhile and stays.
	 *
	 * @param array<string, mixed> $state Checkout state.
	 * @param string               $note Order note explaining the cancellation.
	 * @return array<string, mixed> The state without the hand-off, or unchanged, `order_id` included, when the order was paid meanwhile or could not be cancelled.
	 */
	protected function cancel_handed_off_order( array $state, string $note ): array {
		$order = empty( $state['order_id'] ) ? null : wc_get_order( (int) $state['order_id'] );

		if ( $order instanceof \WC_Order ) {
			// Paid, or put on hold, since the request began: the checkout keeps its order and hand-off.
			if ( ! $order->has_status( $this->payable_statuses( $order ) ) ) {
				return $state;
			}

			// The payment page's own list, so a failed attempt the buyer could retry is closed too.
			// A cancellation that did not save leaves the order payable, so the checkout goes on tracking it.
			if ( ! $order->update_status( OrderStatus::CANCELLED, $note ) ) {
				return $state;
			}

			if ( (int) $this->get_draft_order_id() === $order->get_id() ) {
				$this->set_draft_order_id( 0 );
			}
		}

		unset( $state['order_id'], $state['fingerprint'], $state['status'], $state['continue_url'] );
		$this->save_checkout_state( $state );

		return $state;
	}

	/**
	 * Whether the handed-off order can still be paid, as it can after a cancellation that failed.
	 *
	 * @param array<string, mixed> $state Checkout state.
	 * @return bool
	 */
	protected function hand_off_is_payable( array $state ): bool {
		$order = empty( $state['order_id'] ) ? null : wc_get_order( (int) $state['order_id'] );

		return $order instanceof \WC_Order && $order->has_status( $this->payable_statuses( $order ) );
	}

	/**
	 * Refuse a request whose order was paid, or put on hold, while it ran, as if it had arrived a moment later.
	 *
	 * An order still payable is one that could not be cancelled, which a retry may yet do.
	 *
	 * @return \WP_REST_Response
	 */
	protected function refuse_kept_order(): \WP_REST_Response {
		$refusal = $this->open_checkout( true );

		if ( $refusal instanceof \WP_REST_Response ) {
			return $refusal;
		}

		if ( $this->hand_off_is_payable( $refusal ) ) {
			return $this->ucp_error( 'TRANSPORT_ERROR', __( 'The order handed off earlier could not be canceled. Please try again.', 'woocommerce' ), 'recoverable', 500 );
		}

		return $this->ucp_conflict();
	}

	/**
	 * Fingerprint what a handed-off order is built from: cart contents and total, coupons, addresses and shipping choice.
	 *
	 * @return string
	 */
	protected function hand_off_fingerprint(): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					$this->cart_controller->get_cart_instance()->get_cart_hash(),
					$this->cart_controller->get_cart_instance()->get_applied_coupons(),
					WC()->customer->get_billing(),
					WC()->customer->get_shipping(),
					WC()->session->get( 'chosen_shipping_methods' ),
				)
			)
		);
	}

	/**
	 * Store the checkout state in the bound session.
	 *
	 * @param array<string, mixed> $state Checkout state.
	 */
	protected function save_checkout_state( array $state ): void {
		unset( $state['order'] );
		WC()->session->set( self::CHECKOUT_SESSION_KEY, $state );
	}

	/**
	 * Build the response refusing a change to a checkout in a state that does not take one.
	 *
	 * @param string $message Why the change is refused; defaults to the checkout being completed or canceled.
	 * @return \WP_REST_Response
	 */
	protected function ucp_conflict( string $message = '' ): \WP_REST_Response {
		if ( '' === $message ) {
			$message = __( 'This checkout session is already completed or canceled.', 'woocommerce' );
		}

		return $this->ucp_error( 'CONFLICT', $message, 'unrecoverable', 409, '$.status' );
	}

	/**
	 * Build a successful checkout response.
	 *
	 * A paid checkout is read from its order: the cart session lives on and follows later price and stock changes.
	 * So is one whose payment awaits the store's confirmation, which reads as `complete_in_progress`.
	 * A cart changed behind a hand-off voids it for the read too, until an update or complete cancels the order.
	 *
	 * @param string               $checkout_id Checkout identifier.
	 * @param array<string, mixed> $state Checkout state.
	 * @param int                  $http_status HTTP status.
	 * @param array|null           $cart Store API cart response already built for this request, or null to build it.
	 * @param array<string, mixed> $context Optional response context, as {@see CheckoutMapper::build_checkout()} takes it.
	 * @return \WP_REST_Response
	 */
	protected function checkout_response( string $checkout_id, array $state, int $http_status = 200, ?array $cart = null, array $context = array() ): \WP_REST_Response {
		$order_id = (int) ( $state['order']['id'] ?? 0 );

		if ( ! $order_id && $this->awaits_confirmation( $state ) ) {
			// The buyer has paid, so the payment page must not be offered again while the store confirms.
			$order_id        = (int) $state['order_id'];
			$state['status'] = CheckoutMapper::STATUS_COMPLETE_IN_PROGRESS;
			unset( $state['continue_url'] );
		}

		$order = $order_id ? wc_get_order( $order_id ) : null;

		if ( $order instanceof \WC_Order ) {
			$cart = $this->order_as_cart( $order );
		} elseif ( ! empty( $state['continue_url'] ) && ( $state['fingerprint'] ?? '' ) !== $this->hand_off_fingerprint() ) {
			unset( $state['status'], $state['continue_url'] );
		}

		return new \WP_REST_Response(
			array_merge(
				array( 'ucp' => $this->ucp_metadata( 'success' ) ),
				( new CheckoutMapper() )->build_checkout( $cart ?? $this->cart_item_response(), $checkout_id, $state, array_merge( $context, array( 'fulfillment' => $this->version()->serves_fulfillment() ) ) )
			),
			$http_status
		);
	}

	/**
	 * Build the Store API order response in the shape of a cart response, for the mappers to read.
	 *
	 * The order schema differs from the cart's where an order line is not a cart line: its ids,
	 * its name, and a price that is the product's current one rather than the one paid.
	 *
	 * @param \WC_Order $order The paid or on-hold order.
	 * @return array
	 */
	private function order_as_cart( \WC_Order $order ): array {
		$cart     = (array) json_decode( (string) wp_json_encode( $this->schema_controller->get( OrderSchema::IDENTIFIER )->get_item_response( $order ) ), true );
		$with_tax = 'incl' === get_option( 'woocommerce_tax_display_cart' );

		foreach ( array_values( $order->get_items() ) as $index => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product || ! isset( $cart['items'][ $index ] ) ) {
				continue;
			}

			$line     = $cart['items'][ $index ];
			$product  = $item->get_product();
			$subtotal = (int) $line['totals']['line_subtotal'] + ( $with_tax ? (int) $line['totals']['line_subtotal_tax'] : 0 );

			$line['id']              = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
			$line['key']             = (string) $item->get_id();
			$line['prices']['price'] = (int) round( $subtotal / max( 1, (int) $item->get_quantity() ) );

			// The id the line was bought under. An order written before it was kept gets one built
			// from the "Any" values the line keeps as meta.
			if ( $item->get_variation_id() ) {
				$chosen = array();
				foreach ( $item->get_meta_data() as $meta ) {
					$chosen[ 'attribute_' . $meta->key ] = $meta->value;
				}
				$kept               = (string) $item->get_meta( Utils::ITEM_ID_META_KEY );
				$line['catalog_id'] = '' !== $kept ? $kept : Utils::variant_id( $item->get_variation_id(), $chosen );
			}

			// An order line's name already holds the attributes the mapper appends from `variation`.
			if ( ! empty( $line['variation'] ) && $product instanceof \WC_Product ) {
				$line['name'] = $product->get_title();
			}

			$cart['items'][ $index ] = $line;
		}

		// A cart's `total_items` is the subtotal before discounts; an order's is the sum after them.
		$cart['totals']['total_items'] = $cart['totals']['subtotal'];
		$cart['errors']                = array();

		return $cart;
	}

	/**
	 * Replace the cart lines with the request's `line_items`, when it sends them.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response|null An error response, or null when the lines were applied or left alone.
	 */
	protected function update_line_items( \WP_REST_Request $request ): ?\WP_REST_Response {
		$line_items = Utils::json_param( $request, 'line_items' );

		if ( null === $line_items ) {
			return null;
		}

		$desired = $this->parse_line_items( $line_items );

		return $desired instanceof \WP_REST_Response ? $desired : $this->apply_line_items( $desired );
	}

	/**
	 * Read the request's `fulfillment`: the address to ship to, its id, and the option selected for each group.
	 *
	 * One shipping method with one destination is taken, as a WooCommerce cart ships to one address.
	 *
	 * @param \WP_REST_Request          $request Request object.
	 * @param array<string, mixed>|null $state Checkout state, or null when the request creates the checkout.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array{destination: array<string, string>|null, destination_id: string|null, options: array<int, array{0: string, 1: string}>}|\WP_REST_Response
	 *         The address by WooCommerce field name, the id and the group and option id pairs, or an error response.
	 */
	protected function parse_fulfillment( \WP_REST_Request $request, ?array $state = null ) {
		$parsed = array(
			'destination'    => null,
			'destination_id' => $this->pick_fields( Utils::json_param( $request, 'shipping_address' ), CheckoutMapper::POSTAL_FIELDS ) ? self::DEFAULT_DESTINATION_ID : ( $state['destination_id'] ?? null ),
			'options'        => array(),
		);

		$fulfillment = $this->version()->serves_fulfillment() && wc_shipping_enabled() ? Utils::json_param( $request, 'fulfillment' ) : null;

		if ( null === $fulfillment ) {
			return $parsed;
		}

		$methods = is_array( $fulfillment ) ? ( $fulfillment['methods'] ?? array() ) : null;

		if ( ! is_array( $methods ) || count( $methods ) > 1 ) {
			return $this->ucp_error( 'VALIDATION_ERROR', __( 'fulfillment.methods must be an array of at most one method.', 'woocommerce' ), 'recoverable', 400, '$.fulfillment.methods' );
		}

		if ( empty( $methods ) ) {
			return $parsed;
		}

		$path   = '$.fulfillment.methods[0]';
		$method = $methods[0] ?? null;

		if ( ! is_array( $method ) || 'shipping' !== ( $method['type'] ?? 'shipping' ) ) {
			return $this->ucp_error( 'VALIDATION_ERROR', __( 'Only the shipping fulfillment method is supported.', 'woocommerce' ), 'recoverable', 400, $path . '.type' );
		}

		$destinations = $method['destinations'] ?? array();

		if ( ! is_array( $destinations ) || count( $destinations ) > 1 || ( $destinations && ! is_array( $destinations[0] ?? null ) ) ) {
			return $this->ucp_error( 'VALIDATION_ERROR', __( 'destinations must be an array of at most one address.', 'woocommerce' ), 'recoverable', 400, $path . '.destinations' );
		}

		$ids     = array(
			'.destinations[0].id'      => $destinations[0]['id'] ?? null,
			'.selected_destination_id' => $method['selected_destination_id'] ?? null,
		);
		$address = $this->pick_fields( $destinations[0] ?? null, CheckoutMapper::POSTAL_FIELDS );

		foreach ( $ids as $field => $id ) {
			if ( null !== $id && ( ! is_string( $id ) || '' === $id ) ) {
				return $this->ucp_error( 'VALIDATION_ERROR', __( 'A destination id must be a non-empty string.', 'woocommerce' ), 'recoverable', 400, $path . $field );
			}
		}

		if ( $address ) {
			// A destination is a whole address, so nothing of the previous one may be left in it.
			$parsed['destination']    = array_merge( array_fill_keys( array_diff( CheckoutMapper::POSTAL_FIELDS, array( 'country' ) ), '' ), $address );
			$parsed['destination_id'] = $ids['.destinations[0].id'] ?? self::DEFAULT_DESTINATION_ID;
		}

		foreach ( $ids as $field => $id ) {
			if ( null !== $id && $id !== $parsed['destination_id'] ) {
				return $this->refuse_destination( $request, $state, $path . $field );
			}
		}

		$groups = $method['groups'] ?? array();

		foreach ( is_array( $groups ) ? $groups : array( $groups ) as $index => $group ) {
			if ( ! is_array( $group ) || ! is_string( $group['id'] ?? null ) || ! is_string( $group['selected_option_id'] ?? '' ) ) {
				return $this->ucp_error( 'VALIDATION_ERROR', __( 'Each fulfillment group requires an id, and its selected_option_id must be a string.', 'woocommerce' ), 'recoverable', 400, sprintf( '%s.groups[%d]', $path, (int) $index ) );
			}

			if ( isset( $group['selected_option_id'] ) ) {
				$parsed['options'][ (int) $index ] = array( $group['id'], $group['selected_option_id'] );
			}
		}

		return $parsed;
	}

	/**
	 * Refuse a destination id the checkout does not know, returning the checkout unchanged when there is one.
	 *
	 * @param \WP_REST_Request          $request Request object.
	 * @param array<string, mixed>|null $state Checkout state, or null when the request creates the checkout.
	 * @param string                    $path JSONPath of the id.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response
	 */
	private function refuse_destination( \WP_REST_Request $request, ?array $state, string $path ): \WP_REST_Response {
		$message = __( 'This destination is not known. Send its address in destinations.', 'woocommerce' );

		if ( null === $state ) {
			return $this->ucp_error( 'not_found', $message, 'recoverable', 200, $path );
		}

		return $this->checkout_response(
			$this->route_cart_id( $request ),
			$state,
			200,
			null,
			array(
				'messages' => array(
					array(
						'type'         => 'error',
						'code'         => 'not_found',
						'content'      => $message,
						'severity'     => 'recoverable',
						'path'         => $path,
						'content_type' => 'plain',
					),
				),
			)
		);
	}

	/**
	 * Apply the request's discount codes, then its shipping options, which a coupon can add to.
	 *
	 * @param \WP_REST_Request        $request Request object.
	 * @param array<int, string>|null $codes Codes from parse_discount_codes().
	 * @param array<string, mixed>    $fulfillment Result of parse_fulfillment().
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, mixed> Context for the response, as {@see CheckoutMapper::build_checkout()} takes it.
	 */
	protected function apply_checkout_extensions( \WP_REST_Request $request, ?array $codes, array $fulfillment ): array {
		$context  = $this->apply_discount_codes( $codes );
		$messages = array_merge( $context['messages'] ?? array(), $this->select_fulfillment_options( $fulfillment['options'], $request ) );

		return array_merge(
			$context,
			array(
				'messages'           => $messages,
				'buyer_fields'       => $this->buyer_fields_set( $request ),
				'destination_fields' => array_keys( array_diff( $fulfillment['destination'] ?? array(), array( '' ) ) ),
			)
		);
	}

	/**
	 * Select the shipping rates the request names, reporting one its package does not offer as a warning.
	 *
	 * @param array<int, array{0: string, 1: string}> $options Group and option id pairs from parse_fulfillment().
	 * @param \WP_REST_Request                        $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array Messages for the response.
	 */
	private function select_fulfillment_options( array $options, \WP_REST_Request $request ): array {
		if ( empty( $options ) ) {
			return array();
		}

		$messages = array();

		// Lists the current rates, which a selection is checked against and is dropped for when they change.
		$this->cart_controller->calculate_totals();

		foreach ( $options as $index => list( $group_id, $option_id ) ) {
			if ( ! ShippingUtil::is_shipping_rate_listed( $group_id, $option_id ) ) {
				$messages[] = array(
					'type'         => 'warning',
					'code'         => 'fulfillment_option_unavailable',
					'content'      => __( 'This shipping option is not available, so it was not selected.', 'woocommerce' ),
					'path'         => sprintf( '$.fulfillment.methods[0].groups[%d].selected_option_id', $index ),
					'content_type' => 'plain',
				);
				continue;
			}

			$this->cart_controller->select_shipping_rate( $group_id, $option_id );

			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Store API hook, documented in Routes\V1\CartSelectShippingRate.
			do_action( 'woocommerce_store_api_cart_select_shipping_rate', $group_id, $option_id, $request );
		}

		$this->cart_controller->calculate_totals();

		return $messages;
	}

	/**
	 * Apply the request's `buyer`, `billing_address` and `shipping_address` to the session customer.
	 *
	 * Only the fields sent are changed. Each address is sanitized and validated by the Store API
	 * address schema, as `POST /cart/update-customer` does.
	 *
	 * @param \WP_REST_Request           $request Request object.
	 * @param array<string, string>|null $destination Address from parse_fulfillment(), used instead of `shipping_address`.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response|null An error response, or null when the customer was updated or left alone.
	 */
	protected function update_customer( \WP_REST_Request $request, ?array $destination = null ): ?\WP_REST_Response {
		$billing_address = $this->pick_fields( Utils::json_param( $request, 'billing_address' ), CheckoutMapper::POSTAL_FIELDS );
		$changes         = array(
			'billing'  => array_merge(
				$billing_address,
				$this->pick_fields(
					Utils::json_param( $request, 'buyer' ),
					array(
						'first_name'   => 'first_name',
						'last_name'    => 'last_name',
						'email'        => 'email',
						'phone_number' => 'phone',
					)
				)
			),
			'shipping' => $destination ?? $this->pick_fields( Utils::json_param( $request, 'shipping_address' ), CheckoutMapper::POSTAL_FIELDS ),
		);

		if ( empty( $changes['billing'] ) && empty( $changes['shipping'] ) ) {
			return null;
		}

		// As the Store API does: without shipping, taxes follow the billing address whatever the tax setting.
		if ( empty( $changes['shipping'] ) && ! $this->cart_controller->get_cart_instance()->needs_shipping() ) {
			$changes['shipping'] = $changes['billing'];
		}

		$customer = WC()->customer;
		$changes  = $this->share_between_addresses( $changes, $customer, empty( $billing_address ) );
		$props    = array();

		foreach ( $changes as $type => $fields ) {
			if ( empty( $fields ) ) {
				continue;
			}

			$address_schema = 'billing' === $type ? $this->cart_schema->billing_address_schema : $this->cart_schema->shipping_address_schema;
			$param          = $type . '_address';
			$address        = $address_schema->sanitize_callback( array_merge( $address_schema->get_item_response( $customer ), $fields ), $request, $param );
			$valid          = $address_schema->validate_callback( $address, $request, $param );

			if ( true !== $valid ) {
				$message = is_wp_error( $valid ) ? implode( ' ', $valid->get_error_messages() ) : __( 'Invalid address.', 'woocommerce' );

				$path = 'shipping' === $type && null !== $destination ? 'fulfillment.methods[0].destinations[0]' : $param;

				return $this->ucp_error( 'VALIDATION_ERROR', $message, 'recoverable', 400, '$.' . $path );
			}

			foreach ( $address as $key => $value ) {
				$props[ $type . '_' . $key ] = $value;
			}
		}

		$customer->set_props( $props );
		$customer->save();
		$this->cart_controller->calculate_totals();

		return null;
	}

	/**
	 * Name the `buyer` fields the request set, for the response to confirm.
	 *
	 * An empty value is left out: the other address may fill it, and that value is not the request's.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return string[]
	 */
	protected function buyer_fields_set( \WP_REST_Request $request ): array {
		$buyer = Utils::json_param( $request, 'buyer' );

		return array_keys(
			array_filter(
				is_array( $buyer ) ? $buyer : array(),
				static function ( $value ): bool {
					return is_scalar( $value ) && '' !== (string) $value;
				}
			)
		);
	}

	/**
	 * Let one address supply what the other lacks, as the storefront's "same address for billing" does.
	 *
	 * Billing follows a shipping change while the two still match and the request names no billing
	 * address of its own. A name or phone held by only one address is copied to the other.
	 *
	 * @param array{billing: array<string, string>, shipping: array<string, string>} $changes Fields the request changes, per address.
	 * @param \WC_Customer                                                           $customer The session customer, before the changes.
	 * @param bool                                                                   $follow Whether billing may follow shipping.
	 * @return array{billing: array<string, string>, shipping: array<string, string>}
	 */
	private function share_between_addresses( array $changes, \WC_Customer $customer, bool $follow ): array {
		$billing  = $customer->get_billing();
		$shipping = $customer->get_shipping();
		$postal   = array_flip( array( 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) );

		if ( $follow && array_intersect_key( $billing, $postal ) === array_intersect_key( $shipping, $postal ) ) {
			$changes['billing'] = array_merge( array_intersect_key( $changes['shipping'], $postal ), $changes['billing'] );
		}

		$billing  = array_merge( $billing, $changes['billing'] );
		$shipping = array_merge( $shipping, $changes['shipping'] );

		foreach ( array( 'first_name', 'last_name', 'phone' ) as $key ) {
			if ( '' === (string) $billing[ $key ] && '' !== (string) $shipping[ $key ] ) {
				$changes['billing'][ $key ] = (string) $shipping[ $key ];
			} elseif ( '' === (string) $shipping[ $key ] && '' !== (string) $billing[ $key ] ) {
				$changes['shipping'][ $key ] = (string) $billing[ $key ];
			}
		}

		return $changes;
	}

	/**
	 * Copy the scalar fields of a request object into WooCommerce field names.
	 *
	 * @param mixed                 $input Request object, ignored unless an array.
	 * @param array<string, string> $map UCP field name to WooCommerce field name.
	 * @return array<string, string>
	 */
	private function pick_fields( $input, array $map ): array {
		$fields = array();

		if ( is_array( $input ) ) {
			foreach ( $map as $from => $to ) {
				if ( isset( $input[ $from ] ) && is_scalar( $input[ $from ] ) ) {
					$fields[ $to ] = (string) $input[ $from ];
				}
			}
		}

		return $fields;
	}
}
