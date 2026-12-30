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
	 * UCP postal address field name to WooCommerce address field name.
	 */
	const POSTAL_FIELDS = array(
		'first_name'       => 'first_name',
		'last_name'        => 'last_name',
		'street_address'   => 'address_1',
		'extended_address' => 'address_2',
		'address_locality' => 'city',
		'address_region'   => 'state',
		'postal_code'      => 'postcode',
		'address_country'  => 'country',
		'phone_number'     => 'phone',
	);

	/**
	 * Build the UCP checkout payload, without the `ucp` envelope.
	 *
	 * @param array                $cart Store API cart response, as nested arrays.
	 * @param string               $checkout_id Checkout identifier.
	 * @param array<string, mixed> $state Stored `status`, `continue_url` and `destination_id`, the `order_id` of an order handed off for payment, and the `order` once paid.
	 * @param array<string, mixed> $context Optional `messages` and `discount_codes`, as {@see CartMapper::build_cart()} takes them, the `buyer_fields` and `destination_fields` to return, and whether `fulfillment` is served.
	 * @return array
	 */
	public function build_checkout( array $cart, string $checkout_id, array $state, array $context = array() ): array {
		$payload  = ( new CartMapper() )->build_cart( $cart, $checkout_id, $context );
		$status   = (string) ( $state['status'] ?? '' );
		$placed   = ! empty( $state['order'] ) || self::STATUS_COMPLETE_IN_PROGRESS === $status;
		$missing  = $placed ? array() : $this->missing_requirements( $cart, ! empty( $context['fulfillment'] ) );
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

		if ( ! $placed && ! empty( $cart['needs_shipping'] ) && ! empty( $context['fulfillment'] ) ) {
			$payload['fulfillment'] = array( 'methods' => array( $this->shipping_method( $cart, $state['destination_id'] ?? null, (array) ( $context['destination_fields'] ?? array() ) ) ) );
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
	 * Report what the buyer still has to supply before the checkout can complete.
	 *
	 * @param array $cart Store API cart response.
	 * @param bool  $fulfillment Whether the checkout is served with the fulfillment extension.
	 * @return array Error messages, empty when nothing is missing.
	 */
	private function missing_requirements( array $cart, bool $fulfillment ): array {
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
			$shipping_path   = $fulfillment ? '$.fulfillment.methods[0].destinations' : '$.shipping_address';

			if ( ! empty( $shipping_fields ) ) {
				/* translators: %s: comma-separated list of address field labels. */
				$missing[ $shipping_path ] = sprintf( __( 'The shipping address is missing: %s.', 'woocommerce' ), implode( ', ', $shipping_fields ) );
			} elseif ( ! $this->has_shipping_option( $cart ) ) {
				$missing[ $shipping_path ] = __( 'No shipping option is available for this shipping address.', 'woocommerce' );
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
	 * Build the fulfillment extension's shipping method, with a group per shipping package and an option per rate.
	 *
	 * @param array       $cart Store API cart response.
	 * @param string|null $destination_id Id of the address the checkout ships to, or null while it has none.
	 * @param string[]    $fields WooCommerce names of the address fields the request set, the only ones returned, as for the buyer.
	 * @return array
	 */
	private function shipping_method( array $cart, ?string $destination_id, array $fields ): array {
		// Taken from the cart rather than the rates, which are missing until an address allows calculating them.
		$contents = array_values( array_column( WC()->cart->get_shipping_packages(), 'contents' ) );
		$method   = array(
			'id'            => 'shipping',
			'type'          => 'shipping',
			'line_item_ids' => array_values( array_unique( array_column( array_merge( ...$contents ), 'key' ) ) ),
		);

		if ( null !== $destination_id ) {
			$destination = array(
				'type' => 'shipping_address',
				'id'   => $destination_id,
			);

			foreach ( array_intersect( self::POSTAL_FIELDS, $fields ) as $name => $key ) {
				$value = (string) ( $cart['shipping_address'][ $key ] ?? '' );
				if ( '' !== $value ) {
					$destination[ $name ] = $value;
				}
			}

			$method['selected_destination_id'] = $destination_id;
			$method['destinations']            = array( $destination );
		}

		$method['groups'] = array();

		foreach ( (array) ( $cart['shipping_rates'] ?? array() ) as $package ) {
			$group = array(
				'id'                 => (string) $package['package_id'],
				'line_item_ids'      => array_map( 'strval', array_column( $package['items'], 'key' ) ),
				'selected_option_id' => null,
				'options'            => array(),
			);

			foreach ( $package['shipping_rates'] as $rate ) {
				$price = (int) $rate['price'];
				$tax   = (int) $rate['taxes'];

				$group['options'][] = array(
					'id'     => (string) $rate['rate_id'],
					// The Store API formats the name as HTML; agents get plain text.
					'title'  => html_entity_decode( wp_strip_all_tags( $rate['name'] ), ENT_QUOTES, 'UTF-8' ),
					'totals' => array(
						array(
							'type'   => 'fulfillment',
							'amount' => $price,
						),
						array(
							'type'   => 'tax',
							'amount' => $tax,
						),
						array(
							'type'   => 'total',
							'amount' => $price + $tax,
						),
					),
				);

				if ( $rate['selected'] ) {
					$group['selected_option_id'] = (string) $rate['rate_id'];
				}
			}

			$method['groups'][] = $group;
		}

		return $method;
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

		return $links;
	}
}
