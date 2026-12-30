<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities\Ucp;

/**
 * Builds the parts every UCP response shares, for one capability under one protocol version.
 *
 * @since 11.5.0
 */
final class Envelope {
	/**
	 * One of the Utils::CAPABILITY_* constants.
	 *
	 * @var string
	 */
	private $capability;

	/**
	 * Version the response is written for.
	 *
	 * @var ProtocolVersion
	 */
	private $version;

	/**
	 * Constructor.
	 *
	 * @param string               $capability One of the Utils::CAPABILITY_* constants.
	 * @param ProtocolVersion|null $version Version the request is served under; Utils::VERSION when null.
	 */
	public function __construct( string $capability, ?ProtocolVersion $version = null ) {
		$this->capability = $capability;
		$this->version    = $version ?? new ProtocolVersion();
	}

	/**
	 * Build the `ucp` member every UCP response carries.
	 *
	 * UCP requires `capabilities` to name only what is relevant to the operation being
	 * answered: its own capability, and the extensions declared on it.
	 *
	 * @param string $status Response status, `success` or `error`.
	 * @return array
	 */
	public function metadata( string $status ): array {
		$declarations = self::declarations( $this->version );
		$capabilities = array( $this->capability => array( $declarations[ $this->capability ] ?? array( 'version' => $this->version->id() ) ) );

		foreach ( $declarations as $name => $declaration ) {
			if ( in_array( $this->capability, $declaration['extends'] ?? array(), true ) ) {
				$capabilities[ $name ] = array( $declaration );
			}
		}

		return array(
			'version'      => $this->version->id(),
			'status'       => $status,
			'capabilities' => $capabilities,
		);
	}

	/**
	 * Build a UCP error response.
	 *
	 * `$status` follows the UCP split: a malformed request keeps a non-2xx status, a valid
	 * request that ends in a refusal is a business outcome reported at 200 through
	 * `ucp.status` and `messages`.
	 *
	 * @param string $code Error code.
	 * @param string $message Error message.
	 * @param string $severity Error severity.
	 * @param int    $status HTTP status.
	 * @param string $path JSONPath of the offending field.
	 * @return \WP_REST_Response
	 */
	public function error( string $code, string $message, string $severity, int $status, string $path = '$' ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ucp'      => $this->metadata( 'error' ),
				'messages' => array(
					array(
						'type'         => 'error',
						'code'         => $code,
						'content'      => $message,
						'severity'     => $severity,
						'path'         => $path,
						'content_type' => 'plain',
					),
				),
			),
			$status
		);
	}

	/**
	 * Spec and schema references for every capability the store serves, keyed by capability name.
	 *
	 * @param ProtocolVersion $version Version the references are for.
	 * @return array
	 */
	public static function declarations( ProtocolVersion $version ): array {
		$schemas = 'https://ucp.dev/' . $version->id() . '/schemas/shopping/';

		$declarations = array(
			Utils::CAPABILITY_CATALOG_SEARCH => array(
				'version' => $version->id(),
				'spec'    => $version->spec_url( Utils::CAPABILITY_CATALOG_SEARCH ),
				'schema'  => $schemas . 'catalog_search.json',
			),
			Utils::CAPABILITY_CATALOG_LOOKUP => array(
				'version' => $version->id(),
				'spec'    => $version->spec_url( Utils::CAPABILITY_CATALOG_LOOKUP ),
				'schema'  => $schemas . 'catalog_lookup.json',
			),
			Utils::CAPABILITY_CART           => array(
				'version' => $version->id(),
				'spec'    => $version->spec_url( Utils::CAPABILITY_CART ),
				'schema'  => $schemas . 'cart.json',
			),
			Utils::CAPABILITY_CHECKOUT       => array(
				'version' => $version->id(),
				'spec'    => $version->spec_url( Utils::CAPABILITY_CHECKOUT ),
				'schema'  => $schemas . 'checkout.json',
			),
		);

		if ( ! Utils::is_checkout_enabled() ) {
			unset( $declarations[ Utils::CAPABILITY_CHECKOUT ] );
		}

		// A store with coupons turned off has no code to apply.
		if ( wc_coupons_enabled() ) {
			$declarations[ Utils::CAPABILITY_DISCOUNT ] = array(
				'version' => $version->id(),
				'extends' => array_values( array_intersect( array( Utils::CAPABILITY_CART, Utils::CAPABILITY_CHECKOUT ), array_keys( $declarations ) ) ),
				'spec'    => $version->spec_url( Utils::CAPABILITY_DISCOUNT ),
				'schema'  => $schemas . 'discount.json',
			);
		}

		if ( $version->serves_fulfillment() && isset( $declarations[ Utils::CAPABILITY_CHECKOUT ] ) && wc_shipping_enabled() ) {
			$declarations[ Utils::CAPABILITY_FULFILLMENT ] = array(
				'version' => $version->id(),
				'extends' => array( Utils::CAPABILITY_CHECKOUT ),
				'spec'    => $version->spec_url( Utils::CAPABILITY_FULFILLMENT ),
				'schema'  => $schemas . 'fulfillment.json',
			);
		}

		return $declarations;
	}
}
