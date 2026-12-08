<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities\Ucp;

use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;

/**
 * Maps a Store API cart response onto the UCP cart shape.
 *
 * Reads {@see \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema} output, so
 * cart tax display, image filters and stock validation follow the storefront.
 * Amounts are rescaled to the currency's ISO 4217 minor unit. Stateless; the catalog's
 * {@see \Automattic\WooCommerce\Internal\ProductFeed\Mapping\UcpProductMapper} is the same idea for products.
 */
class CartMapper {
	/**
	 * Build the UCP cart payload.
	 *
	 * @param array                $cart Store API cart response, as nested arrays.
	 * @param string               $cart_id Cart identifier.
	 * @param array<string, mixed> $context Optional `messages` to merge in, and the `discount_codes` the request submitted.
	 * @return array
	 */
	public function build_cart( array $cart, string $cart_id, array $context = array() ): array {
		$payload = array(
			'id'           => $cart_id,
			'currency'     => (string) $cart['totals']['currency_code'],
			'line_items'   => $this->line_items( array_values( (array) $cart['items'] ), (array) $cart['totals'] ),
			'totals'       => $this->totals( (array) $cart['totals'] ),
			'continue_url' => $this->continue_url( $cart_id ),
		);

		$discounts = $this->discounts( array_values( (array) ( $cart['coupons'] ?? array() ) ), $context['discount_codes'] ?? null, (array) $cart['totals'] );
		if ( null !== $discounts ) {
			$payload['discounts'] = $discounts;
		}

		$expires_at = $this->expires_at( $cart_id );
		if ( '' !== $expires_at ) {
			$payload['expires_at'] = $expires_at;
		}

		$messages = array_merge(
			is_array( $context['messages'] ?? null ) ? $context['messages'] : array(),
			$this->error_messages( (array) ( $cart['errors'] ?? array() ) )
		);
		if ( ! empty( $messages ) ) {
			$payload['messages'] = $messages;
		}

		return $payload;
	}

	/**
	 * Build the UCP line items.
	 *
	 * `item.id` is the variation id for variations, matching the ids catalog hands out.
	 *
	 * @param array $items Store API cart items.
	 * @param array $cart_totals Store API cart totals.
	 * @return array
	 */
	private function line_items( array $items, array $cart_totals ): array {
		$line_items  = array();
		$line_totals = array_column( $items, 'totals' );
		$subtotals   = $this->minor_units( array_column( $line_totals, 'line_subtotal' ), $cart_totals );
		$totals      = $this->minor_units( array_column( $line_totals, 'line_total' ), $cart_totals );

		foreach ( $items as $index => $cart_item ) {
			// The Store API keeps variation attributes apart from the name; a UCP title is
			// one string, so rejoin them as "Parent - a, b". WooCommerce builds stored
			// variation names the same way but leaves the attributes out past two; here
			// every attribute is kept, since the agent has no other place to read them.
			$title  = (string) $cart_item['name'];
			$values = array_column( (array) $cart_item['variation'], 'value' );
			if ( ! empty( $values ) ) {
				$title .= ' - ' . implode( ', ', $values );
			}

			$item = array(
				'id'    => (string) $cart_item['id'],
				'title' => $title,
				'price' => $this->minor_units( array( $cart_item['prices']['price'] ), $cart_totals )[0],
			);

			$image_url = $cart_item['images'][0]['thumbnail'] ?? '';
			if ( is_string( $image_url ) && '' !== $image_url ) {
				$item['image_url'] = $image_url;
			}

			$line_items[] = array(
				'id'       => (string) $cart_item['key'],
				'item'     => $item,
				'quantity' => (int) $cart_item['quantity'],
				'totals'   => array(
					array(
						'type'   => 'subtotal',
						'amount' => $subtotals[ $index ],
					),
					array(
						'type'   => 'total',
						'amount' => $totals[ $index ],
					),
				),
			);
		}

		return $line_items;
	}

	/**
	 * Build the totals breakdown.
	 *
	 * `subtotal`, `tax` and `total` are always present; a zero `tax` is valid (schema
	 * `minimum` 0) and tells the agent no tax applied. `discount`/`fulfillment`/`fee` are
	 * dropped when zero — the schema forbids a zero `discount` (`exclusiveMaximum` 0), and a
	 * zero shipping or fee is nothing to show. Discounts stay order-level: `discounts.applied`
	 * carries no allocations, and the discount extension totals those under `discount`.
	 *
	 * @param array $cart_totals Store API cart totals.
	 * @return array
	 */
	private function totals( array $cart_totals ): array {
		$amounts = $this->minor_units(
			array(
				'subtotal' => $cart_totals['total_items'],
				'discount' => - (int) $cart_totals['total_discount'],
				// Null until shipping is calculated.
				'shipping' => $cart_totals['total_shipping'] ?? 0,
				'fees'     => $cart_totals['total_fees'],
				'tax'      => $cart_totals['total_tax'],
			),
			$cart_totals
		);

		$totals = array(
			array(
				'type'   => 'subtotal',
				'amount' => $amounts['subtotal'],
			),
		);

		if ( $amounts['discount'] < 0 ) {
			$totals[] = array(
				'type'   => 'discount',
				'amount' => $amounts['discount'],
			);
		}

		$shipping = $amounts['shipping'];
		if ( $shipping > 0 ) {
			$totals[] = array(
				'type'   => 'fulfillment',
				'amount' => $shipping,
			);
		}

		$fees = $amounts['fees'];
		if ( $fees > 0 ) {
			$totals[] = array(
				'type'   => 'fee',
				'amount' => $fees,
			);
		}

		$totals[] = array(
			'type'   => 'tax',
			'amount' => $amounts['tax'],
		);

		$totals[] = array(
			'type'   => 'total',
			'amount' => $this->minor_units( array( $cart_totals['total_price'] ), $cart_totals )[0],
		);

		return $totals;
	}

	/**
	 * Build the discount extension's `discounts` object.
	 *
	 * `codes` echoes what the request submitted, rejected codes included, or else the coupons applied.
	 * WooCommerce coupons have no buyer-facing name, so the code is the title.
	 *
	 * @param array      $coupons Store API cart coupons.
	 * @param array|null $submitted Normalized codes the request submitted, or null when it sent none.
	 * @param array      $cart_totals Store API cart totals.
	 * @return array|null Null when no code was submitted or applied.
	 */
	private function discounts( array $coupons, ?array $submitted, array $cart_totals ): ?array {
		if ( null === $submitted && empty( $coupons ) ) {
			return null;
		}

		// Rescaled after the subtotal, as in totals(), so the amounts add up to the `discount` total.
		$amounts = $this->minor_units(
			array_merge(
				array( $cart_totals['total_items'] ),
				array_map(
					function ( $coupon ) {
						return - (int) $coupon['totals']['total_discount'];
					},
					$coupons
				)
			),
			$cart_totals
		);

		$applied = array();
		foreach ( $coupons as $index => $coupon ) {
			$applied[] = array(
				'code'   => (string) $coupon['code'],
				'title'  => (string) $coupon['code'],
				'amount' => -$amounts[ $index + 1 ],
			);
		}

		return array(
			'codes'   => $submitted ?? array_column( $applied, 'code' ),
			'applied' => $applied,
		);
	}

	/**
	 * Rescale Store API amounts to the cart currency's minor unit, as {@see Utils::to_minor_units()} does.
	 *
	 * @param array $amounts Store API amounts.
	 * @param array $cart_totals Store API cart totals, which name the currency and the decimals of the amounts.
	 * @return int[]
	 */
	private function minor_units( array $amounts, array $cart_totals ): array {
		return Utils::to_minor_units( $amounts, (int) $cart_totals['currency_minor_unit'], (string) $cart_totals['currency_code'] );
	}

	/**
	 * Surface the cart's own validation errors, such as stock that ran out since the
	 * item was added, as recoverable messages.
	 *
	 * @param array $errors Store API cart errors, each `{ code, message }`.
	 * @return array
	 */
	private function error_messages( array $errors ): array {
		$messages = array();

		foreach ( $errors as $error ) {
			$code = (string) ( $error['code'] ?? '' );
			// A coupon the cart no longer accepts, which the cart has removed.
			$is_coupon = 'woocommerce_rest_cart_coupon_error' === $code;

			$messages[] = array(
				'type'         => 'warning',
				'code'         => $is_coupon ? 'discount_code_invalid' : Utils::cart_error_code( $code ),
				'content'      => (string) ( $error['message'] ?? '' ),
				'severity'     => 'recoverable',
				'path'         => $is_coupon ? '$.discounts.codes' : '$.line_items',
				'content_type' => 'plain',
			);
		}

		return $messages;
	}

	/**
	 * Build the URL that hands the cart to the buyer's own browser.
	 *
	 * `WC_Session_Handler` clones the cart of the guest session named by the `session`
	 * argument. That is a link token, never the cart id: the URL is shared, and the id is a credential.
	 *
	 * @param string $cart_id Cart identifier.
	 * @return string
	 */
	public function continue_url( string $cart_id ): string {
		$customer_id  = Utils::session_id_payload( $cart_id )['user_id'];
		$continue_url = wc_get_cart_url();

		if ( '' !== $customer_id ) {
			$continue_url = add_query_arg( 'session', CartTokenUtils::get_cart_link_token( $customer_id ), $continue_url );
		}

		/**
		 * Filters the URL a UCP cart hands the buyer for completing the purchase.
		 *
		 * @since 11.4.0
		 *
		 * @param string $continue_url Continue URL.
		 * @param string $cart_id Cart identifier.
		 */
		return (string) apply_filters( 'woocommerce_ucp_cart_continue_url', $continue_url, $cart_id );
	}

	/**
	 * Resolve the cart's expiry from its token.
	 *
	 * @param string $cart_id Cart identifier.
	 * @return string RFC 3339 timestamp, or '' when the token carries no expiry.
	 */
	private function expires_at( string $cart_id ): string {
		$expiry = Utils::session_id_payload( $cart_id )['exp'];

		return $expiry > 0 ? gmdate( 'c', $expiry ) : '';
	}
}
