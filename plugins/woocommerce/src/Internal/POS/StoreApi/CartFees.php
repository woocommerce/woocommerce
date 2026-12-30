<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

defined( 'ABSPATH' ) || exit;

/**
 * The custom amounts of a POS cart: fees kept in the cart session and added to the cart on POS requests only.
 *
 * WC_Cart forgets its fees between calculations and asks for them again each time, so the session
 * is where they live. A cart without items has no totals in core, so its fees wait for the first item.
 *
 * @since 11.6.0
 * @internal
 */
final class CartFees {

	/**
	 * Session key the fees are stored under.
	 */
	private const SESSION_KEY = 'pos_fees';

	/**
	 * Register the hooks.
	 *
	 * @since 11.6.0
	 */
	public static function register(): void {
		add_action( 'woocommerce_cart_calculate_fees', array( self::class, 'handle_cart_calculate_fees' ) );
		add_action( 'woocommerce_cart_emptied', array( self::class, 'handle_cart_emptied' ) );
	}

	/**
	 * Store a fee in the loaded cart session, replacing the fee stored under the same id.
	 *
	 * @since 11.6.0
	 *
	 * @param string $id        Id the client generated for the fee.
	 * @param string $name      Name shown for the fee.
	 * @param int    $amount    Amount in the minor unit of the store currency, more than zero and before tax.
	 * @param bool   $taxable   Whether tax is added to the fee.
	 * @param string $tax_class Tax class slug, or an empty string for the standard class.
	 */
	public static function set_fee( string $id, string $name, int $amount, bool $taxable = false, string $tax_class = '' ): void {
		$fees        = self::get_fees();
		$fees[ $id ] = array(
			'name'      => $name,
			'amount'    => $amount,
			'taxable'   => $taxable,
			'tax_class' => $tax_class,
		);

		WC()->session->set( self::SESSION_KEY, $fees );
	}

	/**
	 * Take the fee stored under an id out of the loaded cart session.
	 *
	 * @since 11.6.0
	 *
	 * @param string $id Id the client generated for the fee.
	 * @return bool False when the session stores no fee under the id.
	 */
	public static function remove_fee( string $id ): bool {
		$fees = self::get_fees();

		if ( ! isset( $fees[ $id ] ) ) {
			return false;
		}

		unset( $fees[ $id ] );
		WC()->session->set( self::SESSION_KEY, $fees );

		return true;
	}

	/**
	 * Everything the loaded cart session stores about its fees, to give back to restore_stored().
	 *
	 * @since 11.6.0
	 *
	 * @return mixed
	 */
	public static function get_stored() {
		return WC()->session instanceof \WC_Session ? WC()->session->get( self::SESSION_KEY, null ) : null;
	}

	/**
	 * Put the fees of the loaded cart session back to what get_stored() returned.
	 *
	 * @since 11.6.0
	 *
	 * @param mixed $stored Value get_stored() returned.
	 */
	public static function restore_stored( $stored ): void {
		if ( WC()->session instanceof \WC_Session ) {
			WC()->session->set( self::SESSION_KEY, $stored );
		}
	}

	/**
	 * Handle the woocommerce_cart_calculate_fees hook: add the stored fees to the cart of a POS request.
	 *
	 * @internal
	 *
	 * @param mixed $cart The cart being calculated.
	 */
	public static function handle_cart_calculate_fees( $cart ): void {
		if ( ! Context::is_pos_request() || ! $cart instanceof \WC_Cart || $cart->is_empty() ) {
			return;
		}

		foreach ( self::get_fees() as $id => $fee ) {
			$cart->fees_api()->add_fee(
				array(
					'id'        => (string) $id,
					'name'      => $fee['name'],
					'amount'    => wc_remove_number_precision( $fee['amount'] ),
					'taxable'   => $fee['taxable'],
					'tax_class' => $fee['tax_class'],
				)
			);
		}
	}

	/**
	 * Handle the woocommerce_cart_emptied hook: a POS cart emptied after its sale starts the next one without fees.
	 *
	 * @internal
	 */
	public static function handle_cart_emptied(): void {
		if ( ! Context::is_pos_request() || ! WC()->session instanceof \WC_Session ) {
			return;
		}

		WC()->session->set( self::SESSION_KEY, null );
	}

	/**
	 * The fees stored in the loaded cart session, keyed by id. Entries that are not what set_fee() stores are dropped.
	 *
	 * @return array<int|string, array{name: string, amount: int, taxable: bool, tax_class: string}>
	 */
	private static function get_fees(): array {
		$stored = WC()->session instanceof \WC_Session ? WC()->session->get( self::SESSION_KEY, array() ) : array();
		$fees   = array();

		foreach ( is_array( $stored ) ? $stored : array() as $id => $fee ) {
			if ( ! is_array( $fee ) || ! is_string( $fee['name'] ?? null ) || ! is_int( $fee['amount'] ?? null ) || $fee['amount'] <= 0 ) {
				continue;
			}

			$fees[ $id ] = array(
				'name'      => $fee['name'],
				'amount'    => $fee['amount'],
				'taxable'   => true === ( $fee['taxable'] ?? false ),
				'tax_class' => is_string( $fee['tax_class'] ?? null ) ? $fee['tax_class'] : '',
			);
		}

		return $fees;
	}
}
