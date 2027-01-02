<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities\Ucp;

use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;

/**
 * Maps a Store API cart response onto the UCP cart shape.
 *
 * Reads {@see \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema} output, so
 * cart tax display, minor units, image filters and stock validation follow the
 * storefront. Stateless; the catalog's {@see \Automattic\WooCommerce\Internal\ProductFeed\Mapping\UcpProductMapper}
 * is the same idea for products.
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
			'line_items'   => $this->line_items( (array) $cart['items'] ),
			'totals'       => $this->totals( (array) $cart['totals'] ),
			'continue_url' => $this->continue_url( $cart_id ),
			'links'        => $this->policy_links(),
		);

		$discounts = $this->discounts( (array) ( $cart['coupons'] ?? array() ), $context['discount_codes'] ?? null );
		if ( null !== $discounts ) {
			$payload['discounts'] = $discounts;
		}

		$expires_at = $this->expires_at( $cart_id );
		if ( '' !== $expires_at ) {
			$payload['expires_at'] = $expires_at;
		}

		$messages = array_merge(
			is_array( $context['messages'] ?? null ) ? $context['messages'] : array(),
			$this->error_messages( (array) ( $cart['errors'] ?? array() ) ),
			$this->backorder_messages( (array) $cart['items'], $payload['line_items'] )
		);
		$warning  = Utils::minor_unit_warning( $payload['currency'], (int) ( $cart['totals']['currency_minor_unit'] ?? wc_get_price_decimals() ) );
		if ( null !== $warning ) {
			$messages[] = $warning;
		}
		if ( ! empty( $messages ) ) {
			$payload['messages'] = $messages;
		}

		return $payload;
	}

	/**
	 * Build the UCP line items.
	 *
	 * `item.id` is the variant id for variations, matching the ids catalog hands out.
	 *
	 * @param array $items Store API cart items.
	 * @return array
	 */
	private function line_items( array $items ): array {
		$line_items = array();

		foreach ( $items as $cart_item ) {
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
				'id'    => (string) ( $cart_item['catalog_id'] ?? $cart_item['id'] ),
				'title' => $title,
				'price' => (int) $cart_item['prices']['price'],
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
						'amount' => (int) $cart_item['totals']['line_subtotal'],
					),
					array(
						'type'   => 'total',
						'amount' => (int) $cart_item['totals']['line_total'],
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
	 * @param array $cart_totals Store API cart totals, already in minor units.
	 * @return array
	 */
	private function totals( array $cart_totals ): array {
		$totals = array(
			array(
				'type'   => 'subtotal',
				'amount' => (int) $cart_totals['total_items'],
			),
		);

		$discount = (int) $cart_totals['total_discount'];
		if ( $discount > 0 ) {
			$totals[] = array(
				'type'   => 'discount',
				'amount' => -$discount,
			);
		}

		// Null until shipping is calculated.
		$shipping = (int) ( $cart_totals['total_shipping'] ?? 0 );
		if ( $shipping > 0 ) {
			$totals[] = array(
				'type'   => 'fulfillment',
				'amount' => $shipping,
			);
		}

		$fees = (int) $cart_totals['total_fees'];
		if ( $fees > 0 ) {
			$totals[] = array(
				'type'   => 'fee',
				'amount' => $fees,
			);
		}

		$totals[] = array(
			'type'   => 'tax',
			'amount' => (int) $cart_totals['total_tax'],
		);

		$totals[] = array(
			'type'   => 'total',
			'amount' => (int) $cart_totals['total_price'],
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
	 * @return array|null Null when no code was submitted or applied.
	 */
	private function discounts( array $coupons, ?array $submitted ): ?array {
		if ( null === $submitted && empty( $coupons ) ) {
			return null;
		}

		$applied = array();
		foreach ( $coupons as $coupon ) {
			$applied[] = array(
				'code'   => (string) $coupon['code'],
				'title'  => (string) $coupon['code'],
				'amount' => (int) $coupon['totals']['total_discount'],
			);
		}

		return array(
			'codes'   => $submitted ?? array_column( $applied, 'code' ),
			'applied' => $applied,
		);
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
	 * Warn about each line on backorder whose product is set to notify the customer.
	 *
	 * @param array $items Store API cart items.
	 * @param array $line_items UCP line items built from them, in the same order.
	 * @return array
	 */
	private function backorder_messages( array $items, array $line_items ): array {
		$messages = array();

		foreach ( array_values( $items ) as $index => $cart_item ) {
			if ( empty( $cart_item['show_backorder_badge'] ) ) {
				continue;
			}

			$messages[] = array(
				'type'         => 'warning',
				'code'         => 'delayed_fulfillment',
				/* translators: %s: product name. */
				'content'      => sprintf( __( '"%s" is available on backorder.', 'woocommerce' ), $line_items[ $index ]['item']['title'] ),
				'path'         => sprintf( '$.line_items[%d]', $index ),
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
	 * The token is for the session the route bound after validating the id, not read off the id again,
	 * which may expire mid-request.
	 *
	 * @param string $cart_id Cart identifier, passed to the filter.
	 * @return string
	 */
	public function continue_url( string $cart_id ): string {
		$customer_id  = WC()->session ? (string) WC()->session->get_customer_id() : '';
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

	/**
	 * Build the links to the store's policy and FAQ pages, for the pages that are published.
	 *
	 * @return array
	 */
	private function policy_links(): array {
		$pages = array(
			'privacy_policy'   => array( (int) get_option( 'wp_page_for_privacy_policy' ), __( 'Privacy policy', 'woocommerce' ) ),
			'terms_of_service' => array( wc_terms_and_conditions_page_id(), __( 'Terms and conditions', 'woocommerce' ) ),
			'refund_policy'    => array( wc_get_page_id( 'refund_returns' ), __( 'Refund and returns policy', 'woocommerce' ) ),
			'shipping_policy'  => array( wc_get_page_id( 'shipping_policy' ), __( 'Shipping policy', 'woocommerce' ) ),
			'faq'              => array( wc_get_page_id( 'faq' ), __( 'FAQ', 'woocommerce' ) ),
		);

		$links = array();
		foreach ( $pages as $type => list( $page_id, $title ) ) {
			// Unlike wc_get_page_permalink(), never falls back to the home page or links a draft:
			// WooCommerce creates the refund page as a draft.
			$url = $page_id > 0 && 'publish' === get_post_status( $page_id ) ? get_permalink( $page_id ) : false;
			if ( is_string( $url ) && '' !== $url ) {
				$links[] = array(
					'type'  => $type,
					'url'   => $url,
					'title' => $title,
				);
			}
		}

		return $links;
	}
}
