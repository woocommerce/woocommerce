<?php
/**
 * Full country and state names for REST API billing and shipping addresses.
 *
 * @package WooCommerce\Internal\RestApi
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\RestApi;

/**
 * Shared by the REST API order and customer controllers, which both expose billing and shipping addresses.
 */
trait AddressNamesTrait {

	/**
	 * Add the full country and state names to a billing or shipping address array, alongside their existing codes.
	 *
	 * @since 11.6.0
	 *
	 * @param array $address Address data, keyed by field name, with a 'country' code and optionally a 'state' code.
	 * @return array Address data with 'country_name' and 'state_name' added.
	 */
	protected function add_address_names( $address ) {
		$countries = WC()->countries->get_countries();

		$address['country_name'] = isset( $address['country'] ) && isset( $countries[ $address['country'] ] )
			? $countries[ $address['country'] ]
			: (string) ( $address['country'] ?? '' );

		if ( empty( $address['state'] ) ) {
			$address['state_name'] = (string) ( $address['state'] ?? '' );
			return $address;
		}

		$states = WC()->countries->get_states( $address['country'] ?? '' );

		$address['state_name'] = is_array( $states ) && isset( $states[ $address['state'] ] )
			? $states[ $address['state'] ]
			: $address['state'];

		return $address;
	}
}
