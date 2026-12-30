<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\SessionHandler;
use Automattic\WooCommerce\StoreApi\Utilities\CartController;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the cart session a POS request names with its POS cart token.
 *
 * Validates the POS token itself, then hands the Store API session handler an internal Store API
 * token for the same session, as the UCP cart routes do. The cookie session is never read.
 *
 * @since 11.6.0
 * @internal
 */
class CartSessionLoader {

	/**
	 * The token each load in progress found in the request, innermost last.
	 *
	 * @var string[]
	 */
	private array $original_tokens = array();

	/**
	 * The session created for a request without a token.
	 *
	 * @var array{session_id: string, expiration: int}|null
	 */
	private ?array $new_session = null;

	/**
	 * The outermost REST dispatch `$new_session` was created in.
	 *
	 * @var int
	 */
	private int $new_session_dispatch_id = 0;

	/**
	 * Load the cart of the session the request's POS cart token names, or of a new guest session when it has none.
	 *
	 * Call restore() once the request is handled, also when this method throws.
	 *
	 * @since 11.6.0
	 *
	 * @param CartController $cart_controller Cart controller of the route.
	 * @return array{session_id: string, expiration: int} The loaded session.
	 *
	 * @throws RouteException When the token is invalid, expired or not a POS token.
	 * @throws \RuntimeException When a previous cart session load failed.
	 * @throws \Throwable When the cart cannot be loaded.
	 */
	public function load( CartController $cart_controller ): array {
		$pos_token               = CartTokenUtils::get_request_cart_token();
		$this->original_tokens[] = $pos_token;

		$session = '' === $pos_token ? $this->get_new_session() : CartToken::get_session( $pos_token );

		if ( null === $session ) {
			throw new RouteException( 'woocommerce_pos_invalid_cart_token', esc_html__( 'The cart token is invalid or has expired. Start a new cart.', 'woocommerce' ), 400 );
		}

		if ( WC()->cart instanceof \WC_Cart && ! \WC_Cart_Session::are_updates_enabled_for_cart( WC()->cart ) ) {
			throw new \RuntimeException( 'The cart is unavailable after its session failed to load.' );
		}

		// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.ServerSuperglobalWrite -- A Store API token minted here for the session the validated POS token names; restore() puts the original back.
		$_SERVER['HTTP_CART_TOKEN'] = CartTokenUtils::get_cart_token_with_expiration( $session['session_id'], $session['expiration'] );

		add_filter( 'woocommerce_session_handler', array( self::class, 'session_handler_class' ), PHP_INT_MAX );

		// Anything that called wc_load_cart() earlier left a cookie or user session in memory, which load_cart()
		// would keep. A session already bound to this id (an earlier step of the same batch) stays loaded.
		$loaded_session = WC()->session;
		if ( ! $loaded_session instanceof SessionHandler || (string) $loaded_session->get_customer_id() !== $session['session_id'] ) {
			// Another cart of the same batch: store what its steps changed, or a later step on it would load the cart without it.
			if ( $loaded_session instanceof SessionHandler ) {
				if ( WC()->customer instanceof \WC_Customer ) {
					WC()->customer->save();
				}
				$loaded_session->save_data();
			}

			$this->discard_loaded_cart();
		}

		try {
			$cart_controller->load_cart();
		} catch ( \Throwable $error ) {
			if ( WC()->cart instanceof \WC_Cart ) {
				\WC_Cart_Session::set_updates_enabled_for_cart( WC()->cart, false );
			}

			throw $error;
		}

		return $session;
	}

	/**
	 * Put the request's cart token back the way load() found it.
	 *
	 * @since 11.6.0
	 */
	public function restore(): void {
		$token = array_pop( $this->original_tokens );

		if ( null === $token ) {
			return;
		}

		if ( ! $this->original_tokens ) {
			remove_filter( 'woocommerce_session_handler', array( self::class, 'session_handler_class' ), PHP_INT_MAX );
		}

		if ( '' === $token ) {
			// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.ServerSuperglobal -- Clearing the slot, not reading the token from it.
			unset( $_SERVER['HTTP_CART_TOKEN'] );
			return;
		}

		// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.ServerSuperglobalWrite -- Restoring the value the request arrived with.
		$_SERVER['HTTP_CART_TOKEN'] = $token;
	}

	/**
	 * Delete the loaded cart session and everything it holds in memory, once its sale has become an order.
	 *
	 * The next request with the same token finds an empty cart, with no customer, fees or order from this sale.
	 *
	 * @since 11.6.0
	 */
	public function discard(): void {
		$session = WC()->session;

		if ( $session instanceof SessionHandler ) {
			$session->destroy_session();
		}

		$this->discard_loaded_cart();
	}

	/**
	 * The session handler every POS cart request uses.
	 *
	 * @internal
	 */
	public static function session_handler_class(): string {
		return SessionHandler::class;
	}

	/**
	 * The guest session for a request without a token.
	 *
	 * The steps of one batch arrive without a token too, so they get the session its first step created.
	 *
	 * @return array{session_id: string, expiration: int}
	 */
	private function get_new_session(): array {
		$dispatch_id = Context::get_outer_dispatch_id();

		if ( null === $this->new_session || 0 === $dispatch_id || $dispatch_id !== $this->new_session_dispatch_id ) {
			$this->new_session             = array(
				'session_id' => wc_rand_hash( 't_', 30 ),
				'expiration' => CartToken::get_new_expiration(),
			);
			$this->new_session_dispatch_id = $dispatch_id;
		}

		return $this->new_session;
	}

	/**
	 * Reset to the state a REST request starts from, before anything called wc_load_cart().
	 */
	private function discard_loaded_cart(): void {
		// The discarded cart keeps its hooks, so stop it writing its contents into the POS session.
		if ( WC()->cart instanceof \WC_Cart ) {
			\WC_Cart_Session::set_updates_enabled_for_cart( WC()->cart, false );
		}

		// The discarded customer would otherwise write itself into whatever session is loaded when the request ends.
		if ( WC()->customer instanceof \WC_Customer ) {
			remove_action( 'shutdown', array( WC()->customer, 'save' ), 10 );
		}

		WC()->session  = null; // @phpstan-ignore assign.propertyType (Defaults to null; reset so load_cart() rebuilds it.)
		WC()->customer = null; // @phpstan-ignore assign.propertyType (Same.)
		WC()->cart     = null; // @phpstan-ignore assign.propertyType (Same.)
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Clears the per-process marker so load_cart() reloads.
		unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] );
	}
}
