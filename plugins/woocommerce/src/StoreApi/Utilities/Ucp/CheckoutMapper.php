<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities\Ucp;

/**
 * Maps a Store API cart response and the checkout state kept beside it onto the UCP checkout shape.
 *
 * Line items, totals, expiry and cart messages come from {@see CartMapper}, so a checkout prices
 * exactly like the cart it was promoted from. A paid checkout is handed its order in that shape.
 */
class CheckoutMapper {
	const STATUS_INCOMPLETE           = 'incomplete';
	const STATUS_READY_FOR_COMPLETE   = 'ready_for_complete';
	const STATUS_REQUIRES_ESCALATION  = 'requires_escalation';
	const STATUS_COMPLETE_IN_PROGRESS = 'complete_in_progress';
	const STATUS_COMPLETED            = 'completed';
	const STATUS_CANCELED             = 'canceled';

	/**
	 * Build the UCP checkout payload, without the `ucp` envelope.
	 *
	 * @param array                $cart Store API cart response, as nested arrays.
	 * @param string               $checkout_id Checkout identifier.
	 * @param array<string, mixed> $state Stored `status` and `continue_url`, the `order_id` of an order handed off for payment, and the `order` once paid.
	 * @param array<string, mixed> $context Optional `messages` and `discount_codes`, as {@see CartMapper::build_cart()} takes them, and the `buyer_fields` to return.
	 * @return array
	 */
	public function build_checkout( array $cart, string $checkout_id, array $state, array $context = array() ): array {
		$payload  = ( new CartMapper() )->build_cart( $cart, $checkout_id, $context );
		$status   = (string) ( $state['status'] ?? '' );
		$placed   = ! empty( $state['order'] ) || self::STATUS_COMPLETE_IN_PROGRESS === $status;
		$missing  = $placed ? array() : $this->missing_requirements( $cart );
		$messages = array_merge( $payload['messages'] ?? array(), $missing );

		// A checkout carries a `continue_url` only at escalation: the payment page, or the cart's own when nothing is to pay.
		unset( $payload['continue_url'] );

		if ( '' === $status ) {
			$status = empty( $cart['items'] ) || ! empty( $cart['errors'] ) || ! empty( $missing ) ? self::STATUS_INCOMPLETE : self::STATUS_READY_FOR_COMPLETE;
		}

		$payload['status'] = $status;
		$payload['links']  = $this->policy_links();

		$buyer = $this->buyer( (array) ( $cart['billing_address'] ?? array() ), (array) ( $context['buyer_fields'] ?? array() ) );
		if ( ! empty( $buyer ) ) {
			$payload['buyer'] = $buyer;
		}

		if ( self::STATUS_REQUIRES_ESCALATION === $status && ! empty( $state['continue_url'] ) ) {
			$payload['continue_url'] = (string) $state['continue_url'];
			$messages[]              = array(
				'type'         => 'error',
				'code'         => 'ESCALATION_REQUIRED',
				// Without an order the hand-off is the cart alone: the store checkout asks the buyer's details again.
				'content'      => empty( $state['order_id'] )
					? __( 'There is nothing to pay, so the buyer must place the order on the store, starting from the cart at continue_url.', 'woocommerce' )
					: __( 'Payment must be completed by the buyer at continue_url.', 'woocommerce' ),
				'severity'     => 'requires_buyer_review',
				'path'         => '$',
				'content_type' => 'plain',
			);

			if ( $this->has_downloadable_product( $cart ) ) {
				$messages[] = array(
					'type'         => 'error',
					'code'         => 'ESCALATION_REQUIRED',
					'content'      => __( 'This order contains a downloadable product, so the buyer must review and accept the terms on the store at continue_url.', 'woocommerce' ),
					'severity'     => 'requires_buyer_review',
					'path'         => '$',
					'content_type' => 'plain',
				);
			}
		}

		if ( ! empty( $state['order'] ) ) {
			$payload['order'] = $state['order'];
		}

		unset( $payload['messages'] );
		if ( ! empty( $messages ) ) {
			$payload['messages'] = $messages;
		}

		return $payload;
	}

	/**
	 * Whether the cart holds a downloadable product, which the buyer must complete on the store.
	 *
	 * The EU withdrawal waiver needs the buyer's own consent, which UCP cannot collect.
	 *
	 * @since 11.6.0
	 *
	 * @param array $cart Store API cart response.
	 * @return bool
	 */
	public function has_downloadable_product( array $cart ): bool {
		foreach ( (array) ( $cart['items'] ?? array() ) as $item ) {
			$product = wc_get_product( (int) $item['id'] );

			if ( $product instanceof \WC_Product && $product->is_downloadable() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Report what the buyer still has to supply before the checkout can complete.
	 *
	 * @param array $cart Store API cart response.
	 * @return array Error messages, empty when nothing is missing.
	 */
	private function missing_requirements( array $cart ): array {
		$missing = array();

		if ( '' === (string) ( $cart['billing_address']['email'] ?? '' ) ) {
			$missing['$.buyer.email'] = __( 'A buyer email is required.', 'woocommerce' );
		}

		$billing_fields = $this->missing_address_fields( (array) ( $cart['billing_address'] ?? array() ) );
		if ( ! empty( $billing_fields ) ) {
			/* translators: %s: comma-separated list of address field labels. */
			$missing['$.billing_address'] = sprintf( __( 'The billing address is missing: %s.', 'woocommerce' ), implode( ', ', $billing_fields ) );
		}

		if ( ! empty( $cart['needs_shipping'] ) ) {
			$shipping_fields = $this->missing_address_fields( (array) ( $cart['shipping_address'] ?? array() ) );

			if ( ! empty( $shipping_fields ) ) {
				/* translators: %s: comma-separated list of address field labels. */
				$missing['$.shipping_address'] = sprintf( __( 'The shipping address is missing: %s.', 'woocommerce' ), implode( ', ', $shipping_fields ) );
			} elseif ( ! $this->has_shipping_option( $cart ) ) {
				$missing['$.shipping_address'] = __( 'No shipping option is available for this shipping address.', 'woocommerce' );
			}
		}

		$messages = array();
		foreach ( $missing as $path => $content ) {
			$messages[] = array(
				'type'         => 'error',
				'code'         => 'missing',
				'content'      => $content,
				'severity'     => 'recoverable',
				'path'         => $path,
				'content_type' => 'plain',
			);
		}

		return $messages;
	}

	/**
	 * Labels of the fields an address lacks, by the rules the Store API checkout validates an order's addresses with.
	 *
	 * @param array $address Store API address.
	 * @return array<string>
	 */
	private function missing_address_fields( array $address ): array {
		$locales = WC()->countries->get_country_locale();
		$default = is_array( $locales['default'] ?? null ) ? $locales['default'] : WC()->countries->get_default_address_fields();
		$country = (array) ( $locales[ (string) ( $address['country'] ?? '' ) ] ?? array() );
		$labels  = array();

		foreach ( $default as $key => $field ) {
			$field = wp_parse_args( (array) ( $country[ $key ] ?? array() ), (array) $field );

			if ( wc_string_to_bool( $field['required'] ?? false ) && ! wc_string_to_bool( $field['hidden'] ?? false ) && '' === trim( (string) ( $address[ $key ] ?? '' ) ) ) {
				$labels[] = (string) ( $field['label'] ?? $key );
			}
		}

		return $labels;
	}

	/**
	 * Whether every shipping package of the cart has a rate selected.
	 *
	 * The payment page takes no shipping choice, so an order handed off without one ships for free.
	 *
	 * @param array $cart Store API cart response.
	 * @return bool
	 */
	private function has_shipping_option( array $cart ): bool {
		$packages = (array) ( $cart['shipping_rates'] ?? array() );

		foreach ( $packages as $package ) {
			if ( ! in_array( true, array_column( (array) ( $package['shipping_rates'] ?? array() ), 'selected' ), true ) ) {
				return false;
			}
		}

		return ! empty( $packages );
	}

	/**
	 * Build the UCP buyer from the cart billing address.
	 *
	 * Confirms what a request set and nothing else: the checkout id is the only credential, so
	 * details are not handed to a request that did not bring them.
	 *
	 * @param array    $billing Store API billing address.
	 * @param string[] $fields Buyer fields the request set.
	 * @return array<string, string> Only the fields that are set.
	 */
	private function buyer( array $billing, array $fields ): array {
		return array_filter(
			array_intersect_key(
				array(
					'first_name'   => (string) ( $billing['first_name'] ?? '' ),
					'last_name'    => (string) ( $billing['last_name'] ?? '' ),
					'email'        => (string) ( $billing['email'] ?? '' ),
					'phone_number' => (string) ( $billing['phone'] ?? '' ),
				),
				array_flip( $fields )
			),
			static function ( string $value ): bool {
				return '' !== $value;
			}
		);
	}

	/**
	 * Build the legal links the platform has to show the buyer, for the policy pages that are published.
	 *
	 * @return array
	 */
	private function policy_links(): array {
		$pages = array(
			'privacy_policy'   => array( (int) get_option( 'wp_page_for_privacy_policy' ), __( 'Privacy policy', 'woocommerce' ) ),
			'terms_of_service' => array( wc_terms_and_conditions_page_id(), __( 'Terms and conditions', 'woocommerce' ) ),
			'refund_policy'    => array( wc_get_page_id( 'refund_returns' ), __( 'Refund and returns policy', 'woocommerce' ) ),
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

		/**
		 * Filters the policy links a UCP checkout returns, for example to add a withdrawal policy.
		 *
		 * An entry without a type or an absolute http(s) URL is dropped.
		 *
		 * @since 11.6.0
		 *
		 * @param array $links Links, each with a `type`, a `url` and an optional `title`.
		 */
		$filtered = apply_filters( 'woocommerce_ucp_checkout_links', $links );

		return is_array( $filtered ) ? $this->well_formed_links( $filtered ) : $links;
	}

	/**
	 * Keep the links that have a type and an absolute http(s) URL.
	 *
	 * @param array $links Filtered links.
	 * @return array
	 */
	private function well_formed_links( array $links ): array {
		$valid = array();

		foreach ( $links as $link ) {
			if ( ! is_array( $link ) || ! is_string( $link['type'] ?? null ) || '' === trim( $link['type'] ) || ! is_string( $link['url'] ?? null ) ) {
				continue;
			}

			// Checked before escaping, which turns a bare word into a URL.
			$parts = wp_parse_url( $link['url'] );
			$url   = isset( $parts['scheme'], $parts['host'] ) ? esc_url_raw( $link['url'], array( 'http', 'https' ) ) : '';
			if ( '' === $url ) {
				continue;
			}

			$entry = array(
				'type' => $link['type'],
				'url'  => $url,
			);
			if ( is_string( $link['title'] ?? null ) ) {
				$entry['title'] = $link['title'];
			}
			$valid[] = $entry;
		}

		return $valid;
	}
}
