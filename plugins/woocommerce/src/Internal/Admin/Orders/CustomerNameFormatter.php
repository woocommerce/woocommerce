<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Orders;

/**
 * Formats customer names on the admin order screens.
 *
 * The translated "full name" format follows the current user's locale, so an admin whose profile language orders
 * names differently (e.g. Chinese) would see every customer's name in that order. On the admin order screens, names
 * follow the address's country instead: countries whose address format sets the name order keep that order, and all
 * others use the first name followed by the last name, whatever the admin's or the store's locale.
 *
 * @since n.e.x.t
 */
class CustomerNameFormatter {

	/**
	 * Get a customer's full name, ordered for the address's country.
	 *
	 * @param string $first_name First name.
	 * @param string $last_name  Last name.
	 * @param string $country    Country code of the address.
	 * @return string
	 */
	public function get_full_name( string $first_name, string $last_name, string $country ): string {
		$names = $this->is_last_name_first( $country ) ? array( $last_name, $first_name ) : array( $first_name, $last_name );

		return trim( implode( ' ', $names ) );
	}

	/**
	 * Run a callback that formats order addresses, using the admin name order for the `{name}` placeholders.
	 *
	 * @param callable $callback Callback that formats one or more addresses.
	 * @return mixed What the callback returns.
	 */
	public function with_admin_name_format( callable $callback ) {
		// Run early so that customizations hooked at the default priority still apply.
		add_filter( 'woocommerce_formatted_address_replacements', array( $this, 'handle_formatted_address_replacements' ), 0, 2 );

		try {
			return $callback();
		} finally {
			remove_filter( 'woocommerce_formatted_address_replacements', array( $this, 'handle_formatted_address_replacements' ), 0 );
		}
	}

	/**
	 * Replace the `{name}` placeholders with the full name ordered for the address's country.
	 *
	 * @internal For exclusive usage within this class, backwards compatibility not guaranteed.
	 *
	 * @param array $replacements Address format placeholders and their values.
	 * @param array $args         Address being formatted.
	 * @return array
	 */
	public function handle_formatted_address_replacements( $replacements, $args ) {
		if ( ! is_array( $replacements ) || ! is_array( $args ) ) {
			return $replacements;
		}

		$full_name = $this->get_full_name(
			(string) ( $args['first_name'] ?? '' ),
			(string) ( $args['last_name'] ?? '' ),
			(string) ( $args['country'] ?? '' )
		);

		$replacements['{name}']       = $full_name;
		$replacements['{name_upper}'] = wc_strtoupper( $full_name );

		return $replacements;
	}

	/**
	 * Whether the address format for a country puts the last name before the first name.
	 *
	 * @param string $country Country code.
	 * @return bool
	 */
	private function is_last_name_first( string $country ): bool {
		$formats = WC()->countries->get_address_formats();
		$format  = $formats[ $country ] ?? $formats['default'] ?? '';

		$first_name_position = strpos( $format, '{first_name' );
		$last_name_position  = strpos( $format, '{last_name' );

		return false !== $first_name_position && false !== $last_name_position && $last_name_position < $first_name_position;
	}
}
