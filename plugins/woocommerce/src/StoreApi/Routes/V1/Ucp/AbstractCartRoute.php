<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Routes\V1\Ucp;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\StoreApi\Routes\V1\AbstractCartRoute as StoreApiCartRoute;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\SessionHandler;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\CartMapper;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\CheckoutMapper;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Envelope;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\IdempotencyClaim;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\ProtocolVersion;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Utils;

/**
 * Shared behaviour of the UCP cart routes.
 *
 * Inherits session binding and cart loading from the Store API cart route. Adds the UCP
 * envelope, and keys the session off the path instead of a header.
 *
 * Writes are last-wins, as for every Store API cart: the session row is read when the
 * request starts and written whole at shutdown, with no lock or version check. Two
 * callers updating the same cart id at once can overwrite each other's lines.
 */
abstract class AbstractCartRoute extends StoreApiCartRoute {
	/**
	 * The routes schema.
	 *
	 * @var string
	 */
	const SCHEMA_TYPE = 'ucp-cart';

	/**
	 * Session key marking a cart that was cancelled through UCP.
	 *
	 * Without it a cancelled cart is indistinguishable from an empty one. Read by the UCP
	 * routes only, so a storefront session cloned from the cart keeps working.
	 */
	const CANCELLED_SESSION_KEY = 'ucp_cart_cancelled';

	/**
	 * Session key holding the checkout state: `created_at`, and once set `status`, `continue_url`, `order_id` and `fingerprint`.
	 *
	 * Its presence is what makes a cart session a checkout, so the cart routes read it too.
	 */
	const CHECKOUT_SESSION_KEY = 'ucp_checkout';

	/**
	 * Most lines one request may name.
	 *
	 * Each line can cost a product lookup, so an open route needs a ceiling. Matches the
	 * catalog search page size, so one page of results always fits in one cart request.
	 */
	const LINE_ITEMS_MAX = 100;

	/**
	 * Most discount codes one request may submit.
	 *
	 * Each code costs a coupon lookup and validation, where the Store API takes one code per request.
	 */
	const DISCOUNT_CODES_MAX = 10;

	/**
	 * Coupons this request took off the cart because the store has turned coupons off.
	 *
	 * @var array<int, string>
	 */
	private $disabled_coupons = array();

	/**
	 * Version the request being answered is served under, settled in get_response().
	 *
	 * @var ProtocolVersion|null
	 */
	private $version;

	/**
	 * Version the request being answered is served under.
	 *
	 * @return ProtocolVersion
	 */
	protected function version(): ProtocolVersion {
		return $this->version ?? new ProtocolVersion();
	}

	/**
	 * Build the `ucp` envelope for a response from this route.
	 *
	 * @param string $status Response status, `success` or `error`.
	 * @return array
	 */
	protected function ucp_metadata( string $status ): array {
		return ( new Envelope( $this->capability(), $this->version() ) )->metadata( $status );
	}

	/**
	 * The capability this route answers for, named in every envelope it sends.
	 *
	 * @return string One of the Utils::CAPABILITY_* constants.
	 */
	protected function capability(): string {
		return Utils::CAPABILITY_CART;
	}

	/**
	 * Answer the request, under the `Idempotency-Key` it carries.
	 *
	 * An unsupported version or a payload the route cannot read is refused before the key is
	 * claimed, so a 422 or 415 never touches the store. After that the key is settled before
	 * anything else runs: a replay must not load a session or resolve a cart id, since a
	 * retried `cancel` has to return the stored response rather than the `not_found` its own
	 * first run left behind.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response
	 */
	public function get_response( \WP_REST_Request $request ) {
		$this->version = ProtocolVersion::from_request( $request, $this->capability() );

		$refusal = Utils::refuse_unsupported_version( $request, $this->capability() ) ?? Utils::refuse_non_json_payload( $request, $this->capability() );
		if ( null !== $refusal ) {
			return $this->add_response_headers( $refusal );
		}

		$claim = IdempotencyClaim::for_request( $request, $this->capability() );

		if ( $claim instanceof \WP_REST_Response ) {
			// The gate answers without reaching the parent, so it stamps the cache directive itself.
			return $this->add_response_headers( $claim );
		}

		$response = $this->dispatch_ucp_request( $request );

		return null === $claim ? $response : $claim->settle( $response );
	}

	/**
	 * Refuse an id this store never signed, and restore the token slot afterwards.
	 *
	 * The slot is per-process, so leaving it set would bind the next dispatch in the same
	 * process — an internal `rest_do_request()`, or a test — to this cart's session.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response
	 */
	private function dispatch_ucp_request( \WP_REST_Request $request ): \WP_REST_Response {
		if ( '' !== $this->route_cart_id( $request ) && '' === $this->validated_cart_id( $request ) ) {
			return $this->add_response_headers( $this->ucp_not_found() );
		}

		$inherited_token = CartTokenUtils::get_request_cart_token();
		// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.RequestHeader -- Kept only to put it back afterwards, never used as the token.
		$inherited_header       = $request->get_header( 'Cart-Token' );
		$this->disabled_coupons = array();
		add_filter( 'woocommerce_coupon_get_usage_count', array( $this, 'usage_count_without_own_order' ), 10, 2 );

		try {
			return parent::get_response( $request );
		} finally {
			remove_filter( 'woocommerce_coupon_get_usage_count', array( $this, 'usage_count_without_own_order' ), 10 );
			$this->restore_request_cart_token( $request, $inherited_token, $inherited_header );
			remove_filter( 'woocommerce_session_handler', array( self::class, 'session_handler_class' ) );
		}
	}

	/**
	 * Leave the use this session's handed-off order recorded out of a coupon's usage count.
	 *
	 * The order spends the coupon while it awaits payment, and cart validation would otherwise
	 * refuse a usage-limited coupon to the very checkout that spent it.
	 *
	 * @internal
	 *
	 * @param int|string $count Usage count.
	 * @param \WC_Coupon $coupon The coupon.
	 * @return int|string
	 */
	public function usage_count_without_own_order( $count, $coupon ) {
		$order = wc_get_order( (int) ( $this->checkout_state()['order_id'] ?? 0 ) );

		// Read on every call: an order this request cancels gives its use back, and must stop counting here.
		if ( ! $order instanceof \WC_Order || ! $order->get_recorded_coupon_usage_counts() ) {
			return $count;
		}

		foreach ( $order->get_coupon_codes() as $code ) {
			if ( wc_is_same_coupon( $code, $coupon->get_code() ) ) {
				return max( 0, (int) $count - 1 );
			}
		}

		return $count;
	}

	/**
	 * Send only the cache directive; the other Store API headers serve browser clients.
	 *
	 * A UCP client holds the cart credential as the path id and reads `id` from the body,
	 * sends no nonce and keeps no hash-keyed cache. Leaving the parent's builder out also
	 * keeps a `Cart-Token` for whatever session is in memory off an answer built before
	 * the route binds one, such as the not-found refusal above.
	 *
	 * @param \WP_REST_Response $response The response object.
	 *
	 * @return \WP_REST_Response
	 */
	protected function add_response_headers( \WP_REST_Response $response ) {
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Put the request's cart token slot and `Cart-Token` header back the way they were found.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @param string           $token   The token the request arrived with, or '' for none.
	 * @param string|null      $header  The header the request object arrived with, or null for none.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function restore_request_cart_token( \WP_REST_Request $request, string $token, ?string $header ): void {
		// The object can outlive this dispatch, and would carry this cart's token to whatever reads it next.
		if ( null === $header ) {
			$request->remove_header( 'Cart-Token' );
		} else {
			$request->set_header( 'Cart-Token', $header );
		}

		if ( '' === $token ) {
			// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.ServerSuperglobal -- Clearing the slot, not reading the token from it.
			unset( $_SERVER['HTTP_CART_TOKEN'] );
			return;
		}

		// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.ServerSuperglobalWrite -- Restoring the value the request arrived with, already validated by whatever read it.
		$_SERVER['HTTP_CART_TOKEN'] = $token;
	}

	/**
	 * Bind the session to the cart id in the route path.
	 *
	 * The parent also lowers each line to the stock left before handling the request. No
	 * human watches a UCP cart and `complete` carries no expected total, so a shortfall is
	 * left in place for cart validation to report instead of being absorbed.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @throws \RuntimeException When a previous cart session load failed.
	 * @throws \Throwable When the cart cannot be loaded.
	 *
	 * @return void
	 */
	protected function load_cart_session( \WP_REST_Request $request ) {
		if ( WC()->cart instanceof \WC_Cart && ! \WC_Cart_Session::are_updates_enabled_for_cart( WC()->cart ) ) {
			throw new \RuntimeException( 'The cart is unavailable after its session failed to load.' );
		}

		$session_id_payload = Utils::session_id_payload( $this->route_cart_id( $request ) );

		if ( '' === $session_id_payload['user_id'] ) {
			// Creation starts from a fresh guest session: its key is minted here, never
			// inherited from a Cart-Token header or from the logged-in user. Without this the
			// token handler would key an empty session on the user id and overwrite the
			// shopper's own session row on save.
			$session_id_payload = array(
				'user_id' => wc_rand_hash( 't_', 30 ),
				'exp'     => time() + Utils::session_lifetime(),
			);
		}

		// Expires with the id, so the session row does too.
		$cart_token = CartTokenUtils::get_cart_token_with_expiration( $session_id_payload['user_id'], $session_id_payload['exp'] );

		$request->set_header( 'Cart-Token', $cart_token );
		// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.ServerSuperglobalWrite -- A token minted just above for the session the path id names, or a fresh one; put in the slot PHP would have filled from a Cart-Token header.
		$_SERVER['HTTP_CART_TOKEN'] = $cart_token;

		// The parent promotes the token handler only for a request that carries a token,
		// which would leave cart creation on the cookie handler. UCP has no cookie to
		// trust: the id is the only credential, so the handler is fixed for every route.
		add_filter( 'woocommerce_session_handler', array( self::class, 'session_handler_class' ) );

		// An extension that calls wc_load_cart() on init leaves a session already in memory, so
		// load_cart() below keeps it and the filter above never binds: the request would act on
		// that cookie or guest session instead of the id it named. Drop it unless it already is
		// the token handler for this id, so a legitimate request keeps its own loaded cart.
		$session = WC()->session;
		if ( ! $session instanceof SessionHandler || (string) $session->get_customer_id() !== $session_id_payload['user_id'] ) {
			$this->discard_preloaded_cart_session();
		}

		try {
			$this->cart_controller->load_cart();
		} catch ( \Throwable $error ) {
			// The parent's flag: a later load in the same process must refuse, not reuse, this cart.
			if ( WC()->cart instanceof \WC_Cart ) {
				\WC_Cart_Session::set_updates_enabled_for_cart( WC()->cart, false );
			}

			throw $error;
		}

		$this->remove_disabled_coupons();
	}

	/**
	 * Take the coupons off a cart that got them before the store turned coupons off.
	 *
	 * Core then only refuses to add a coupon: one already applied goes on discounting, into the order.
	 */
	private function remove_disabled_coupons(): void {
		$cart = $this->cart_controller->get_cart_instance();

		if ( wc_coupons_enabled() || ! $cart->get_applied_coupons() ) {
			return;
		}

		$this->disabled_coupons = array_values( $cart->get_applied_coupons() );

		foreach ( $this->disabled_coupons as $code ) {
			$cart->remove_coupon( $code );
		}

		$cart->calculate_totals();
	}

	/**
	 * Reset to the cart state a REST request starts from, before anything called wc_load_cart().
	 *
	 * Clearing the session, cart, customer and the one-time load marker lets load_cart()
	 * rebuild through the forced token handler, whatever ran earlier in the request.
	 */
	private function discard_preloaded_cart_session(): void {
		WC()->session  = null; // @phpstan-ignore assign.propertyType (Defaults to null; reset so load_cart() rebuilds it.)
		WC()->customer = null; // @phpstan-ignore assign.propertyType (Same.)
		WC()->cart     = null; // @phpstan-ignore assign.propertyType (Same.)
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Clears the per-process marker so load_cart() reloads.
		unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] );
	}

	/**
	 * The session handler a UCP cart route binds to.
	 *
	 * Token-keyed, so an id this store signed is the only way to reach a cart. Without a
	 * valid token it mints an empty session, which is what cart creation needs.
	 *
	 * @return string
	 */
	public static function session_handler_class(): string {
		return SessionHandler::class;
	}

	/**
	 * The request's cart id when this store signed it and it has not expired, or '' otherwise.
	 *
	 * Read from the request every time: the route instance outlives a request, so a
	 * cached id would bind the next dispatch in the same process to this cart.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return string
	 */
	protected function validated_cart_id( \WP_REST_Request $request ): string {
		$cart_id = $this->route_cart_id( $request );

		return '' !== Utils::session_id_payload( $cart_id )['user_id'] ? $cart_id : '';
	}

	/**
	 * Dispatch the request, refusing a cart that was cancelled or that a checkout owns.
	 *
	 * Runs after the session is bound, so one check covers every id-bearing route. A live checkout's
	 * cart is readable but changed only through the checkout routes, which close the buyer's order.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	protected function get_response_by_request_method( \WP_REST_Request $request ) {
		if ( '' !== $this->route_cart_id( $request ) ) {
			$bound_key = $this->bound_session_key();

			// The handler starts a session of its own, or one with no key, when the id expires between the two checks.
			if ( '' === $bound_key || $this->cart_is_cancelled() || Utils::session_id_payload( $this->route_cart_id( $request ) )['user_id'] !== $bound_key ) {
				return $this->ucp_not_found();
			}

			$checkout = Utils::CAPABILITY_CART === $this->capability() ? $this->checkout_state() : null;

			if ( null !== $checkout && $this->is_terminal( $checkout ) ) {
				return $this->ucp_not_found();
			}

			if ( null !== $checkout && 'GET' !== $request->get_method() ) {
				return $this->ucp_error( 'CONFLICT', __( 'This cart has become a checkout session, which the checkout routes manage.', 'woocommerce' ), 'recoverable', 409, '$.id' );
			}
		}

		return parent::get_response_by_request_method( $request );
	}

	/**
	 * UCP requests are not browser requests, so they carry no nonce.
	 *
	 * Safe because `load_cart_session()` binds every route to the token-keyed session
	 * handler, so no request here reads the browser's session cookie: there is no ambient
	 * credential for a cross-site request to ride on. Cart creation is left open
	 * deliberately — it mints a guest session of its own, whoever is logged in.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return bool
	 */
	protected function requires_nonce( \WP_REST_Request $request ) {
		return false;
	}

	/**
	 * Read the cart id from the route path.
	 *
	 * `get_url_params()` only: `get_param()` merges body and query over it, which would
	 * let a caller name a session the route never handed them.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return string The path-supplied id, or '' when the route has no `id` segment.
	 */
	protected function route_cart_id( \WP_REST_Request $request ): string {
		$params = $request->get_url_params();

		return isset( $params['id'] ) && is_scalar( $params['id'] ) ? (string) $params['id'] : '';
	}

	/**
	 * Mint the cart id for the session the request is bound to.
	 *
	 * @return string '' when the session is not the one this request created.
	 */
	protected function current_cart_id(): string {
		$cart_token = CartTokenUtils::get_cart_token_payload( CartTokenUtils::get_request_cart_token() );

		if ( '' === $this->bound_session_key() || $this->bound_session_key() !== (string) $cart_token['user_id'] ) {
			return '';
		}

		// The expiry the session was created with, so the id, its `expires_at` and the session row agree.
		return Utils::session_id( $this->bound_session_key(), (int) $cart_token['exp'] );
	}

	/**
	 * Key of the session the request is bound to.
	 *
	 * @return string
	 */
	protected function bound_session_key(): string {
		return WC()->session ? (string) WC()->session->get_customer_id() : '';
	}

	/**
	 * Whether the bound session's cart was cancelled through UCP.
	 *
	 * @return bool
	 */
	protected function cart_is_cancelled(): bool {
		$session = WC()->session;

		return $session ? (bool) $session->get( self::CANCELLED_SESSION_KEY ) : false;
	}

	/**
	 * The bound session's checkout state, with the order filled in once the buyer has paid it.
	 *
	 * Paying happens in the browser, outside this session, so `completed` is read off the
	 * order rather than stored. An order that can no longer be paid, such as one the hold-stock
	 * timer cancelled, drops the hand-off so the status derives again.
	 *
	 * @return array<string, mixed>|null Null when the session holds no checkout.
	 */
	protected function checkout_state(): ?array {
		$state = WC()->session ? WC()->session->get( self::CHECKOUT_SESSION_KEY ) : null;

		if ( ! is_array( $state ) ) {
			return null;
		}

		$order = empty( $state['order_id'] ) ? null : wc_get_order( (int) $state['order_id'] );

		// Paid once is completed for good: a later refund or cancellation must not reopen the checkout.
		if ( $order instanceof \WC_Order && ( $order->is_paid() || $order->get_date_paid() || $order->has_status( OrderStatus::REFUNDED ) ) ) {
			$state['status'] = CheckoutMapper::STATUS_COMPLETED;
			$state['order']  = array(
				'id'            => (string) $order->get_id(),
				'permalink_url' => $order->get_checkout_order_received_url(),
			);
		} elseif ( ! empty( $state['order_id'] ) && ! ( $order instanceof \WC_Order && $order->has_status( array( OrderStatus::PENDING, OrderStatus::FAILED, OrderStatus::ON_HOLD ) ) ) ) {
			// Status list rather than needs_payment(): that is false for a zero-total order, and
			// on-hold is a payment the buyer made that the store has yet to confirm.
			unset( $state['status'], $state['continue_url'], $state['order_id'] );
		}

		return $state;
	}

	/**
	 * Whether a checkout is completed or canceled.
	 *
	 * @param array<string, mixed> $state Checkout state.
	 * @return bool
	 */
	protected function is_terminal( array $state ): bool {
		return in_array( $state['status'] ?? '', array( CheckoutMapper::STATUS_COMPLETED, CheckoutMapper::STATUS_CANCELED ), true );
	}

	/**
	 * Build a successful cart response.
	 *
	 * @param string               $cart_id Cart identifier.
	 * @param array<string, mixed> $context Optional `messages` and `discount_codes`, as {@see CartMapper::build_cart()} takes them.
	 * @return \WP_REST_Response
	 */
	protected function cart_response( string $cart_id, array $context = array() ): \WP_REST_Response {
		return new \WP_REST_Response(
			array_merge(
				array( 'ucp' => $this->ucp_metadata( 'success' ) ),
				( new CartMapper() )->build_cart( $this->cart_item_response(), $cart_id, $context )
			),
			200
		);
	}

	/**
	 * Build the Store API cart response for the current cart, as nested arrays.
	 *
	 * @return array
	 */
	protected function cart_item_response(): array {
		// Nested values are stdClass; decode through JSON for uniform array access.
		$cart = (array) json_decode( (string) wp_json_encode( $this->schema->get_item_response( $this->cart_controller->get_cart_for_response() ) ), true );

		// Added here, not through cart validation, which stops at the first failing check and would drop them.
		foreach ( $this->disabled_coupons as $code ) {
			$cart['errors'][] = array(
				'code'    => 'woocommerce_rest_cart_coupon_error',
				/* translators: %s: coupon code. */
				'message' => sprintf( __( 'The "%s" coupon has been removed from your cart: coupons are disabled.', 'woocommerce' ), $code ),
			);
		}

		return $cart;
	}

	/**
	 * Build an error response.
	 *
	 * `$status` follows the split UCP draws: a malformed request is a transport error and
	 * keeps a non-2xx status, while a valid request that ends in a refusal is a business
	 * outcome and is reported at 200 through `ucp.status` and `messages`.
	 *
	 * @param string $code Error code.
	 * @param string $message Error message.
	 * @param string $severity Error severity.
	 * @param int    $status HTTP status.
	 * @param string $path JSONPath of the offending field.
	 * @return \WP_REST_Response
	 */
	protected function ucp_error( string $code, string $message, string $severity, int $status, string $path = '$' ): \WP_REST_Response {
		return ( new Envelope( $this->capability(), $this->version() ) )->error( $code, $message, $severity, $status, $path );
	}

	/**
	 * Report an error the parent raised in the UCP envelope.
	 *
	 * Every failure the Store API base class produces — a session that fails to load,
	 * a `RouteException` a handler let through, an unexpected exception — funnels through
	 * here. The cart's own code is kept where UCP has a name for it, and the HTTP status
	 * is the parent's. The `cart` payload the parent attaches to a 409 conflict is dropped:
	 * the UCP envelope has no slot for it, and the client re-reads the cart instead.
	 *
	 * @param \WP_Error $error WP Error object.
	 * @return \WP_REST_Response
	 */
	protected function error_to_response( $error ) {
		$data    = $error->get_error_data();
		$status  = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
		$message = (string) $error->get_error_message();

		return $this->ucp_error(
			Utils::cart_error_code( (string) $error->get_error_code(), 'TRANSPORT_ERROR' ),
			'' !== $message ? $message : __( 'The cart could not be loaded. Please try again.', 'woocommerce' ),
			$status >= 500 ? 'unrecoverable' : 'recoverable',
			$status
		);
	}

	/**
	 * Build the response for a cart id that does not resolve.
	 *
	 * Never existed, expired and cancelled are reported alike, and at 200: the request was
	 * valid, so the refusal is a business outcome. See `ucp_error()`.
	 *
	 * @return \WP_REST_Response
	 */
	protected function ucp_not_found(): \WP_REST_Response {
		return ( new Envelope( Utils::CAPABILITY_CART, $this->version() ) )->error( 'not_found', __( 'Cart not found.', 'woocommerce' ), 'unrecoverable', 200, '$.id' );
	}

	/**
	 * Parse the `line_items` of a request body into desired quantities.
	 *
	 * Two lines can hold the same product and differ only in cart item data, as an add-on
	 * does, so a payload naming a line is collected per cart item. A line id the cart no
	 * longer holds falls back to `item.id`: the buyer may have removed it meanwhile.
	 *
	 * A malformed payload is refused at 400, an unsellable id at 200 — see `ucp_error()`.
	 *
	 * @param mixed $line_items Raw `line_items` value.
	 * @return array{by_key: array<string, int>, by_product: array<int|string, int>}|\WP_REST_Response
	 *         Quantities per cart item key and per catalog item id, or an error response.
	 */
	protected function parse_line_items( $line_items ) {
		if ( ! is_array( $line_items ) ) {
			return $this->ucp_error( 'VALIDATION_ERROR', __( 'line_items must be an array.', 'woocommerce' ), 'recoverable', 400, '$.line_items' );
		}

		if ( count( $line_items ) > self::LINE_ITEMS_MAX ) {
			return $this->ucp_error(
				'VALIDATION_ERROR',
				/* translators: %d: maximum number of line items accepted in one request. */
				sprintf( __( 'line_items may hold at most %d entries.', 'woocommerce' ), self::LINE_ITEMS_MAX ),
				'recoverable',
				400,
				'$.line_items'
			);
		}

		$cart_items = $this->cart_controller->get_cart_items();
		$desired    = array(
			'by_key'     => array(),
			'by_product' => array(),
		);

		foreach ( $line_items as $index => $line_item ) {
			$path = sprintf( '$.line_items[%d]', (int) $index );

			if ( ! is_array( $line_item ) || ! isset( $line_item['item']['id'] ) || ! is_scalar( $line_item['item']['id'] ) ) {
				return $this->ucp_error( 'VALIDATION_ERROR', __( 'Each line item requires item.id.', 'woocommerce' ), 'recoverable', 400, $path . '.item.id' );
			}

			$quantity = $line_item['quantity'] ?? 1;

			// A fractional or out-of-range quantity would be changed by the integer cast below.
			if ( ! is_numeric( $quantity ) || (float) $quantity < 1 || (float) $quantity >= $this->version()->integer_limit() || floor( (float) $quantity ) !== (float) $quantity ) {
				return $this->ucp_error( 'VALIDATION_ERROR', __( 'Line item quantity must be a whole number of at least 1.', 'woocommerce' ), 'recoverable', 400, $path . '.quantity' );
			}

			$quantity = (int) $quantity;

			if ( isset( $line_item['item']['quantity_unit'] ) && $this->version()->reads_quantity_unit() ) {
				$quantity_unit = $line_item['item']['quantity_unit'];

				if ( ! is_array( $quantity_unit ) || ! is_string( $quantity_unit['unit'] ?? null ) || ! is_int( $quantity_unit['scale'] ?? 0 ) ) {
					return $this->ucp_error( 'VALIDATION_ERROR', __( 'quantity_unit requires a string unit, and scale must be an integer.', 'woocommerce' ), 'recoverable', 400, $path . '.item.quantity_unit' );
				}

				// The store sells whole items only: `C62` at scale 0.
				if ( 'C62' !== $quantity_unit['unit'] || 0 !== ( $quantity_unit['scale'] ?? 0 ) ) {
					return $this->ucp_error( 'quantity_unit_mismatch', __( 'This item is sold by the piece. Resubmit the quantity as a count of whole items.', 'woocommerce' ), 'recoverable', 200, $path . '.item.quantity_unit' );
				}
			}

			$item_key = isset( $line_item['id'] ) && is_scalar( $line_item['id'] ) ? (string) $line_item['id'] : '';

			// A named line is addressed directly, so the product behind it is not
			// re-resolved: one that has since gone out of stock must still be adjustable.
			if ( '' !== $item_key && isset( $cart_items[ $item_key ] ) ) {
				$desired['by_key'][ $item_key ] = ( $desired['by_key'][ $item_key ] ?? 0 ) + $quantity;
				continue;
			}

			$resolved = Utils::resolve_variant_id( (string) $line_item['item']['id'] );

			// The payload is well formed; the store simply has nothing orderable under that
			// id. A business outcome, so 200 like every other refusal. An id matching no
			// product is `not_found`; one matching a product a cart line cannot hold — a
			// variable parent, grouped, external or otherwise unpurchasable — exists but is
			// unavailable.
			if ( null === $resolved ) {
				return $this->ucp_error( 'not_found', __( 'Product not found.', 'woocommerce' ), 'unrecoverable', 200, $path . '.item.id' );
			}

			$product = $resolved['product'];

			if ( $product instanceof \WC_Product_Variable || ! $product->is_purchasable() ) {
				$message = $product instanceof \WC_Product_Variable
					? __( 'This product is only orderable as one of its variants. Use a variant id from the catalog.', 'woocommerce' )
					: __( 'This product cannot be added to a cart.', 'woocommerce' );

				return $this->ucp_error( 'item_unavailable', $message, 'recoverable', 200, $path . '.item.id' );
			}

			// Repeating an id is additive, matching how a cart treats two adds of the
			// same product.
			$item_id                           = $resolved['id'];
			$desired['by_product'][ $item_id ] = ( $desired['by_product'][ $item_id ] ?? 0 ) + $quantity;
		}

		return $desired;
	}

	/**
	 * Bring the cart in line with a set of desired quantities.
	 *
	 * `line_items` is the complete desired state, so an unaccounted-for line is removed.
	 * An entry naming a cart item addresses that one; an entry naming only a product takes
	 * the first line holding it, and further lines of that product go.
	 *
	 * A refusal from the cart is returned in the UCP envelope, carrying the cart's own
	 * message, since the Store API error shape has no `ucp` object to read. Removals run
	 * before adds, so the contents are restored first: otherwise replacing a cart with
	 * something out of stock would empty it.
	 *
	 * @param array{by_key: array<string, int>, by_product: array<int|string, int>} $desired Desired quantities.
	 * @return \WP_REST_Response|null An error response, or null when the cart was updated.
	 * @throws \Throwable Anything other than a cart refusal, after the cart is restored.
	 */
	protected function apply_line_items( array $desired ) {
		$cart     = $this->cart_controller->get_cart_instance();
		$snapshot = $cart->get_cart_contents();

		try {
			$this->reconcile_line_items( $desired );
		} catch ( \Throwable $error ) {
			// Whatever threw, including a hook inside the cart, the removals already
			// applied must not stand.
			$cart->set_cart_contents( $snapshot );
			$this->cart_controller->calculate_totals();

			if ( ! $error instanceof RouteException ) {
				throw $error;
			}

			return $this->ucp_error(
				Utils::cart_error_code( $error->getErrorCode() ),
				$error->getMessage(),
				'recoverable',
				200,
				'$.line_items'
			);
		}

		return null;
	}

	/**
	 * Read the request's `discounts.codes`, normalized as WooCommerce stores coupon codes.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<int, string>|\WP_REST_Response|null The codes, a 400 error response, or null when the request sends none.
	 */
	protected function parse_discount_codes( \WP_REST_Request $request ) {
		$discounts = Utils::json_param( $request, 'discounts' );

		if ( ! is_array( $discounts ) || ! array_key_exists( 'codes', $discounts ) ) {
			return null;
		}

		$codes = $discounts['codes'];

		if ( ! is_array( $codes ) || array_values( $codes ) !== $codes || count( $codes ) > self::DISCOUNT_CODES_MAX ) {
			return $this->ucp_error(
				'VALIDATION_ERROR',
				/* translators: %d: maximum number of discount codes accepted in one request. */
				sprintf( __( 'discounts.codes must be an array of at most %d strings.', 'woocommerce' ), self::DISCOUNT_CODES_MAX ),
				'recoverable',
				400,
				'$.discounts.codes'
			);
		}

		foreach ( $codes as $index => $code ) {
			if ( ! is_string( $code ) ) {
				return $this->ucp_error( 'VALIDATION_ERROR', __( 'Each discount code must be a string.', 'woocommerce' ), 'recoverable', 400, sprintf( '$.discounts.codes[%d]', $index ) );
			}

			$codes[ $index ] = wc_format_coupon_code( trim( $code ) );
		}

		return $codes;
	}

	/**
	 * Replace the cart's coupons with the submitted codes, which an empty list clears.
	 *
	 * A code the cart refuses is reported as a warning at its index, and the rest still apply.
	 *
	 * @param array<int, string>|null $codes Codes from parse_discount_codes(), or null to leave the coupons alone.
	 * @return array<string, mixed> Context for the response: the `discount_codes` to echo and any `messages`.
	 */
	protected function apply_discount_codes( ?array $codes ): array {
		if ( null === $codes ) {
			return array();
		}

		$messages = array();

		if ( ! wc_coupons_enabled() ) {
			foreach ( $codes as $index => $code ) {
				$messages[] = $this->discount_warning( 'discount_code_invalid', __( 'Coupons are disabled.', 'woocommerce' ), $index );
			}

			return array( 'messages' => $messages );
		}

		$cart = $this->cart_controller->get_cart_instance();

		foreach ( $cart->get_applied_coupons() as $applied ) {
			if ( ! in_array( $applied, $codes, true ) ) {
				$cart->remove_coupon( $applied );
			}
		}

		$rejected = array();

		foreach ( $codes as $index => $code ) {
			if ( $this->cart_controller->has_coupon( $code ) ) {
				continue;
			}

			// The cart's refusal names no reason, so the one coupon validation gives is caught on its way out.
			$reason  = null;
			$capture = static function ( $message, $error_code ) use ( &$reason ) {
				$reason = (int) $error_code;
				return $message;
			};
			add_filter( 'woocommerce_coupon_error', $capture, PHP_INT_MAX, 2 );

			try {
				$this->cart_controller->apply_coupon( $code );
			} catch ( RouteException $error ) {
				$rejected[ $code ] = true;
				$messages[]        = $this->discount_warning( $this->discount_error_code( $code, $reason ), wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ), $index );
			} finally {
				remove_filter( 'woocommerce_coupon_error', $capture, PHP_INT_MAX );
			}
		}

		// An individual-use coupon removes the coupons applied before it.
		foreach ( $codes as $index => $code ) {
			if ( ! isset( $rejected[ $code ] ) && ! $this->cart_controller->has_coupon( $code ) ) {
				/* translators: %s: coupon code. */
				$messages[] = $this->discount_warning( 'discount_code_combination_disallowed', sprintf( __( 'Coupon code "%s" cannot be used together with the other coupons applied.', 'woocommerce' ), $code ), $index );
			}
		}

		$this->cart_controller->calculate_totals();

		return array(
			'discount_codes' => $codes,
			'messages'       => $messages,
		);
	}

	/**
	 * The discount extension's rejection code for a coupon the cart refused.
	 *
	 * @param string   $code The refused coupon code.
	 * @param int|null $reason The `WC_Coupon::E_WC_COUPON_*` code coupon validation gave, or null when it never ran.
	 * @return string
	 */
	private function discount_error_code( string $code, ?int $reason ): string {
		switch ( $reason ) {
			case \WC_Coupon::E_WC_COUPON_EXPIRED:
				return 'discount_code_expired';
			case \WC_Coupon::E_WC_COUPON_USAGE_LIMIT_COUPON_STUCK_GUEST:
				return 'discount_code_user_not_logged_in';
			case \WC_Coupon::E_WC_COUPON_NOT_YOURS_REMOVED:
			case \WC_Coupon::E_WC_COUPON_USAGE_LIMIT_COUPON_STUCK:
				return 'discount_code_user_ineligible';
			case null:
				// Past validation, the cart only refuses an existing coupon for an individual-use one already applied.
				return wc_get_coupon_id_by_code( $code ) ? 'discount_code_combination_disallowed' : 'discount_code_invalid';
			default:
				return 'discount_code_invalid';
		}
	}

	/**
	 * Build the warning reporting a submitted discount code that was not applied.
	 *
	 * @param string $code Rejection code.
	 * @param string $content Message for the buyer.
	 * @param int    $index Position of the code in `discounts.codes`.
	 * @return array
	 */
	private function discount_warning( string $code, string $content, int $index ): array {
		return array(
			'type'         => 'warning',
			'code'         => $code,
			'content'      => $content,
			'path'         => sprintf( '$.discounts.codes[%d]', $index ),
			'content_type' => 'plain',
		);
	}

	/**
	 * Reconcile the cart to the desired quantities.
	 *
	 * @param array{by_key: array<string, int>, by_product: array<int|string, int>} $desired Desired quantities.
	 * @throws RouteException When an item cannot be added or adjusted.
	 */
	private function reconcile_line_items( array $desired ): void {
		$by_key     = $desired['by_key'];
		$by_product = $desired['by_product'];

		foreach ( $this->cart_controller->get_cart_items() as $key => $cart_item ) {
			$key        = (string) $key;
			$product_id = $cart_item['variation_id']
				? Utils::variant_id( (int) $cart_item['variation_id'], (array) $cart_item['variation'] )
				: (string) $cart_item['product_id'];
			$quantity   = (int) $cart_item['quantity'];

			if ( isset( $by_key[ $key ] ) ) {
				$target = $by_key[ $key ];
			} elseif ( isset( $by_product[ $product_id ] ) ) {
				$target = $by_product[ $product_id ];
				// Claimed, so a second line of the same product is not kept as a duplicate.
				unset( $by_product[ $product_id ] );
			} else {
				$this->cart_controller->get_cart_instance()->remove_cart_item( $key );
				continue;
			}

			if ( $target !== $quantity ) {
				// Totals are recalculated once below, not per changed line.
				$this->cart_controller->set_cart_item_quantity( $key, $target, false );
			}
		}

		foreach ( $by_product as $item_id => $quantity ) {
			list( $product_id, $attributes ) = Utils::parse_variant_id( (string) $item_id );

			$variation = array();
			foreach ( $attributes as $attribute => $value ) {
				$variation[] = compact( 'attribute', 'value' );
			}

			$this->cart_controller->add_to_cart(
				array(
					'id'        => $product_id,
					'quantity'  => $quantity,
					'variation' => $variation,
				)
			);
		}

		$this->cart_controller->calculate_totals();
	}
}
