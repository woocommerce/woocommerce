<?php
/**
 * WooCommerce countries
 *
 * @package WooCommerce\l10n
 * @version 3.3.0
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;

/**
 * The WooCommerce countries class stores country/state data.
 *
 * @property-read array $states Country states.
 */
class WC_Countries {

	/**
	 * Locales list.
	 *
	 * @var array
	 */
	public $locale = array();

	/**
	 * List of address formats for locales.
	 *
	 * @var array
	 */
	public $address_formats = array();

	/**
	 * Cache of geographical regions.
	 *
	 * Only to be used by the get_* and load_* methods, as other methods may expect the regions to be
	 * loaded on demand.
	 *
	 * @var array
	 */
	private $geo_cache = array();

	/**
	 * Locale used to build the cached country locale settings.
	 *
	 * Null until get_country_locale() builds the public locale property.
	 *
	 * @var string|null
	 */
	private $country_locale_built_for = null;

	/**
	 * Whether get_country_locale() is building the country locale settings.
	 *
	 * @var bool
	 */
	private $country_locale_building = false;

	/**
	 * Full name formats translated into the site locale, keyed by locale.
	 *
	 * @var array<string, string>
	 */
	private $site_locale_full_name_formats = array();

	/**
	 * Locale most recently resolved by get_cache_locale().
	 *
	 * @var string|null
	 */
	private $last_cache_locale = null;

	/**
	 * Geographical cache entries being built, keyed by data type and locale.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private $geo_cache_building = array();

	/**
	 * Geographical caches to restore when the current locale resolution ends, keyed by object ID.
	 *
	 * Null while no lookup is resolving the request locale.
	 *
	 * @var array<int, array{0: WC_Countries, 1: array}>|null
	 */
	private static $locale_resolution_snapshots = null;

	/**
	 * Get the active request locale for geographical cache entries.
	 *
	 * Locale filter callbacks may read country data. While determine_locale() runs, those nested lookups reuse
	 * the last resolved locale instead of resolving it again, and whatever they cache is discarded afterwards.
	 *
	 * @return string
	 */
	private function get_cache_locale() {
		if ( null !== self::$locale_resolution_snapshots ) {
			$object_id = spl_object_id( $this );

			// Every writer of $geo_cache calls this method first, so an instance is snapshotted before any nested write.
			if ( ! isset( self::$locale_resolution_snapshots[ $object_id ] ) ) {
				self::$locale_resolution_snapshots[ $object_id ] = array( $this, $this->geo_cache );
			}

			return $this->last_cache_locale ?? 'en_US';
		}

		self::$locale_resolution_snapshots = array();

		try {
			$locale = determine_locale();
		} finally {
			self::restore_locale_resolution_snapshots();
		}

		$this->last_cache_locale = is_string( $locale ) && $locale ? $locale : 'en_US';

		return $this->last_cache_locale;
	}

	/**
	 * Restore the geographical caches that nested lookups changed while the locale was resolving, and end the resolution.
	 *
	 * This is a separate method so PHPStan does not treat the registry as the empty array set before determine_locale().
	 *
	 * @return void
	 */
	private static function restore_locale_resolution_snapshots() {
		foreach ( self::$locale_resolution_snapshots ?? array() as $snapshot ) {
			$snapshot[0]->geo_cache = $snapshot[1];
		}

		self::$locale_resolution_snapshots = null;
	}

	/**
	 * Auto-load in-accessible properties on demand.
	 *
	 * @param  mixed $key Key.
	 * @return mixed
	 */
	public function __get( $key ) {
		if ( 'countries' === $key ) {
			return $this->get_countries();
		} elseif ( 'states' === $key ) {
			return $this->get_states();
		} elseif ( 'continents' === $key ) {
			return $this->get_continents();
		}
	}

	/**
	 * Read the countries or states property from inside the class.
	 *
	 * Uses a real property when the object has one, as a plain read would. Otherwise calls __get() directly, because
	 * PHP returns null for a magic property that is already being read further up the stack (a locale filter can do that).
	 *
	 * @param string $key Property name.
	 * @return mixed
	 */
	private function read_geo_property( $key ) {
		return array_key_exists( $key, get_object_vars( $this ) ) ? $this->{$key} : $this->__get( $key );
	}

	/**
	 * Get all countries.
	 *
	 * @return array
	 */
	public function get_countries() {
		$locale = $this->get_cache_locale();

		if ( empty( $this->geo_cache['countries'][ $locale ] ) ) {
			// A lookup made while this entry is being built (for example from a locale filter) gets no data instead of recursing.
			if ( isset( $this->geo_cache_building['countries'][ $locale ] ) ) {
				return array();
			}

			$this->geo_cache_building['countries'][ $locale ] = true;

			try {
				/**
				 * Allows filtering of the list of countries in WC.
				 *
				 * @since 1.5.3
				 *
				 * @param array $countries
				 */
				$this->geo_cache['countries'][ $locale ] = apply_filters( 'woocommerce_countries', include WC()->plugin_path() . '/i18n/countries.php' );
				/**
				 * Filters whether the list of countries is sorted by name.
				 *
				 * @since 2.0.0
				 *
				 * @param bool $sort Whether to sort the countries. Default true.
				 */
				if ( apply_filters( 'woocommerce_sort_countries', true ) ) {
					wc_asort_by_locale( $this->geo_cache['countries'][ $locale ], $locale );
				}
			} finally {
				unset( $this->geo_cache_building['countries'][ $locale ] );
			}
		}

		return $this->geo_cache['countries'][ $locale ];
	}

	/**
	 * Check if a given code represents a valid ISO 3166-1 alpha-2 code for a country known to us.
	 *
	 * @since 5.1.0
	 * @param string $country_code The country code to check as a ISO 3166-1 alpha-2 code.
	 * @return bool True if the country is known to us, false otherwise.
	 */
	public function country_exists( $country_code ) {
		return isset( $this->get_countries()[ $country_code ] );
	}

	/**
	 * Searches for a valid ISO 3166-1 alpha-2 code using the provided alpha-3 code.
	 *
	 * @since 10.3.0
	 * @param string $country_code The alpha-3 country code to search for.
	 * @return string|null The alpha-2 country code, or null if not found.
	 *
	 * @throws \Exception If an error occurs while looking up the country code.
	 */
	public function get_country_from_alpha_3_code( $country_code ) {
		// Validate input.
		if ( empty( $country_code ) || ! is_string( $country_code ) ) {
			return null;
		}

		try {
			$data = ( new Automattic\WooCommerce\Vendor\League\ISO3166\ISO3166() )->alpha3( $country_code );
			if ( ! isset( $data['alpha2'] ) ) {
				throw new \Exception( 'Alpha-2 country code not found for alpha-3 code.' );
			}

			// Return the alpha-2 code.
			return $data['alpha2'];
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Get all continents.
	 *
	 * @return array
	 */
	public function get_continents() {
		$locale = $this->get_cache_locale();

		if ( empty( $this->geo_cache['continents'][ $locale ] ) ) {
			if ( isset( $this->geo_cache_building['continents'][ $locale ] ) ) {
				return array();
			}

			$this->geo_cache_building['continents'][ $locale ] = true;

			try {
				/**
				 * Allows filtering of continents in WC.
				 *
				 * @since 2.6.0
				 *
				 * @param array[array] $continents
				 */
				$this->geo_cache['continents'][ $locale ] = apply_filters( 'woocommerce_continents', include WC()->plugin_path() . '/i18n/continents.php' );
			} finally {
				unset( $this->geo_cache_building['continents'][ $locale ] );
			}
		}

		return $this->geo_cache['continents'][ $locale ];
	}

	/**
	 * Get continent code for a country code.
	 *
	 * @since 2.6.0
	 * @param string $cc Country code.
	 * @return string
	 */
	public function get_continent_code_for_country( $cc ) {
		$cc                 = trim( strtoupper( $cc ) );
		$continents         = $this->get_continents();
		$continents_and_ccs = wp_list_pluck( $continents, 'countries' );
		foreach ( $continents_and_ccs as $continent_code => $countries ) {
			if ( false !== array_search( $cc, $countries, true ) ) {
				return $continent_code;
			}
		}

		return '';
	}

	/**
	 * Get calling code for a country code.
	 *
	 * @since 3.6.0
	 * @param string $cc Country code.
	 * @return string|array Some countries have multiple. The code will be stripped of - and spaces and always be prefixed with +.
	 */
	public function get_country_calling_code( $cc ) {
		$codes = wp_cache_get( 'calling-codes', 'countries' );

		if ( ! $codes ) {
			$codes = include WC()->plugin_path() . '/i18n/phone.php';
			wp_cache_set( 'calling-codes', $codes, 'countries' );
		}

		$calling_code = isset( $codes[ $cc ] ) ? $codes[ $cc ] : '';

		if ( is_array( $calling_code ) ) {
			$calling_code = $calling_code[0];
		}

		return $calling_code;
	}

	/**
	 * Get continents that the store ships to.
	 *
	 * @since 3.6.0
	 * @return array
	 */
	public function get_shipping_continents() {
		$continents             = $this->get_continents();
		$shipping_countries     = $this->get_shipping_countries();
		$shipping_country_codes = array_keys( $shipping_countries );
		$shipping_continents    = array();

		foreach ( $continents as $continent_code => $continent ) {
			if ( count( array_intersect( $continent['countries'], $shipping_country_codes ) ) ) {
				$shipping_continents[ $continent_code ] = $continent;
			}
		}

		return $shipping_continents;
	}

	/**
	 * Load the states.
	 *
	 * @deprecated 3.6.0 This method was used to load state files, but is no longer needed. @see get_states().
	 */
	public function load_country_states() {
		global $states;

		$locale = $this->get_cache_locale();
		$states = include WC()->plugin_path() . '/i18n/states.php';

		/**
		 * Allows filtering of country states in WC.
		 *
		 * @since 1.5.3
		 *
		 * @param array $states
		 */
		$this->geo_cache['states'][ $locale ] = apply_filters( 'woocommerce_states', $states );
	}

	/**
	 * Get the states for a country.
	 *
	 * @param  string $cc Country code.
	 * @return false|array of states
	 */
	public function get_states( $cc = null ) {
		$locale = $this->get_cache_locale();

		if ( ! isset( $this->geo_cache['states'][ $locale ] ) ) {
			if ( isset( $this->geo_cache_building['states'][ $locale ] ) ) {
				return is_null( $cc ) ? array() : false;
			}

			$this->geo_cache_building['states'][ $locale ] = true;

			try {
				/**
				 * Allows filtering of country states in WC.
				 *
				 * @since 1.5.3
				 *
				 * @param array $states
				 */
				$this->geo_cache['states'][ $locale ] = apply_filters( 'woocommerce_states', include WC()->plugin_path() . '/i18n/states.php' );
			} finally {
				unset( $this->geo_cache_building['states'][ $locale ] );
			}
		}

		if ( ! is_null( $cc ) ) {
			return isset( $this->geo_cache['states'][ $locale ][ $cc ] ) ? $this->geo_cache['states'][ $locale ][ $cc ] : false;
		} else {
			return $this->geo_cache['states'][ $locale ];
		}
	}

	/**
	 * Get the base address (first line) for the store.
	 *
	 * @since 3.1.1
	 * @return string
	 */
	public function get_base_address() {
		$base_address = get_option( 'woocommerce_store_address', '' );
		return apply_filters( 'woocommerce_countries_base_address', $base_address );
	}

	/**
	 * Get the base address (second line) for the store.
	 *
	 * @since 3.1.1
	 * @return string
	 */
	public function get_base_address_2() {
		$base_address_2 = get_option( 'woocommerce_store_address_2', '' );
		return apply_filters( 'woocommerce_countries_base_address_2', $base_address_2 );
	}

	/**
	 * Get the base country for the store.
	 *
	 * @return string
	 */
	public function get_base_country() {
		$default = wc_get_base_location();
		return apply_filters( 'woocommerce_countries_base_country', $default['country'] );
	}

	/**
	 * Get the base state for the store.
	 *
	 * @return string
	 */
	public function get_base_state() {
		$default = wc_get_base_location();
		return apply_filters( 'woocommerce_countries_base_state', $default['state'] );
	}

	/**
	 * Get the base city for the store.
	 *
	 * @version 3.1.1
	 * @return string
	 */
	public function get_base_city() {
		$base_city = get_option( 'woocommerce_store_city', '' );
		return apply_filters( 'woocommerce_countries_base_city', $base_city );
	}

	/**
	 * Get the base postcode for the store.
	 *
	 * @since 3.1.1
	 * @return string
	 */
	public function get_base_postcode() {
		$base_postcode = get_option( 'woocommerce_store_postcode', '' );
		return apply_filters( 'woocommerce_countries_base_postcode', $base_postcode );
	}

	/**
	 * Get countries that the store sells to.
	 *
	 * @return array
	 */
	public function get_allowed_countries() {
		$countries         = $this->read_geo_property( 'countries' );
		$allowed_countries = get_option( 'woocommerce_allowed_countries' );

		if ( 'all_except' === $allowed_countries ) {
			$except_countries = get_option( 'woocommerce_all_except_countries', array() );

			if ( $except_countries ) {
				foreach ( $except_countries as $country ) {
					unset( $countries[ $country ] );
				}
			}
		} elseif ( 'specific' === $allowed_countries ) {
			$all_countries = $countries;
			$countries     = array();
			$raw_countries = get_option( 'woocommerce_specific_allowed_countries', array() );

			if ( $raw_countries ) {
				foreach ( $raw_countries as $country ) {
					// The list is empty while it is being built, so a lookup made from a country filter gets no entries.
					if ( isset( $all_countries[ $country ] ) ) {
						$countries[ $country ] = $all_countries[ $country ];
					}
				}
			}
		}

		/**
		 * Filter the list of allowed selling countries.
		 *
		 * @since 3.3.0
		 * @param array $countries
		 */
		return apply_filters( 'woocommerce_countries_allowed_countries', $countries );
	}

	/**
	 * Get countries that the store ships to.
	 *
	 * @return array
	 */
	public function get_shipping_countries() {
		// If shipping is disabled, return an empty array.
		if ( 'disabled' === get_option( 'woocommerce_ship_to_countries' ) ) {
			return array();
		}

		// Default to selling countries.
		$countries = $this->get_allowed_countries();

		// All indicates that all countries are allowed, regardless of where you sell to.
		if ( 'all' === get_option( 'woocommerce_ship_to_countries' ) ) {
			$countries = $this->read_geo_property( 'countries' );
		} elseif ( 'specific' === get_option( 'woocommerce_ship_to_countries' ) ) {
			$all_countries = $this->read_geo_property( 'countries' );
			$countries     = array();
			$raw_countries = get_option( 'woocommerce_specific_ship_to_countries', array() );

			if ( $raw_countries ) {
				foreach ( $raw_countries as $country ) {
					// The list is empty while it is being built, so a lookup made from a country filter gets no entries.
					if ( isset( $all_countries[ $country ] ) ) {
						$countries[ $country ] = $all_countries[ $country ];
					}
				}
			}
		}

		/**
		 * Filter the list of allowed selling countries.
		 *
		 * @since 3.3.0
		 * @param array $countries
		 */
		return apply_filters( 'woocommerce_countries_shipping_countries', $countries );
	}

	/**
	 * Get allowed country states.
	 *
	 * @return array
	 */
	public function get_allowed_country_states() {
		if ( get_option( 'woocommerce_allowed_countries' ) !== 'specific' ) {
			return $this->read_geo_property( 'states' );
		}

		$states = array();

		$raw_countries = get_option( 'woocommerce_specific_allowed_countries' );

		if ( $raw_countries ) {
			$all_states = $this->read_geo_property( 'states' );

			foreach ( $raw_countries as $country ) {
				if ( isset( $all_states[ $country ] ) ) {
					$states[ $country ] = $all_states[ $country ];
				}
			}
		}

		return apply_filters( 'woocommerce_countries_allowed_country_states', $states );
	}

	/**
	 * Get shipping country states.
	 *
	 * @return array
	 */
	public function get_shipping_country_states() {
		if ( get_option( 'woocommerce_ship_to_countries' ) === '' ) {
			return $this->get_allowed_country_states();
		}

		if ( get_option( 'woocommerce_ship_to_countries' ) !== 'specific' ) {
			return $this->read_geo_property( 'states' );
		}

		$states = array();

		$raw_countries = get_option( 'woocommerce_specific_ship_to_countries' );

		if ( $raw_countries ) {
			$all_states = $this->read_geo_property( 'states' );

			foreach ( $raw_countries as $country ) {
				if ( ! empty( $all_states[ $country ] ) ) {
					$states[ $country ] = $all_states[ $country ];
				}
			}
		}

		return apply_filters( 'woocommerce_countries_shipping_country_states', $states );
	}

	/**
	 * Gets an array of countries in the EU.
	 *
	 * @param  string $type Type of countries to retrieve. Blank for EU member countries. eu_vat for EU VAT countries.
	 * @return string[]
	 */
	public function get_european_union_countries( $type = '' ) {
		$countries = array( 'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK' );

		if ( 'eu_vat' === $type ) {
			$countries[] = 'MC';
		}

		return apply_filters( 'woocommerce_european_union_countries', $countries, $type );
	}

	/**
	 * Gets an array of Non-EU countries that use VAT as the Local name for their taxes based on this list - https://en.wikipedia.org/wiki/Value-added_tax#Non-European_Union_countries
	 *
	 * @deprecated 4.0.0
	 * @since 3.9.0
	 * @return string[]
	 */
	public function countries_using_vat() {
		wc_deprecated_function( 'countries_using_vat', '4.0', 'WC_Countries::get_vat_countries' );
		$countries = array( 'AE', 'AL', 'AR', 'AZ', 'BB', 'BH', 'BO', 'BS', 'BY', 'CL', 'CO', 'EC', 'EG', 'ET', 'FJ', 'FO', 'GH', 'GM', 'GT', 'IL', 'IR', 'IS', 'KN', 'KR', 'KZ', 'LK', 'MD', 'ME', 'MK', 'MN', 'MU', 'MX', 'NA', 'NG', 'NP', 'PS', 'PY', 'RS', 'RU', 'RW', 'SA', 'SV', 'TH', 'TR', 'UA', 'UY', 'UZ', 'VE', 'VN', 'ZA' );

		return apply_filters( 'woocommerce_countries_using_vat', $countries );
	}

	/**
	 * Gets an array of countries using VAT.
	 *
	 * @since 4.0.0
	 * @return string[] of country codes.
	 */
	public function get_vat_countries() {
		$eu_countries  = $this->get_european_union_countries();
		$vat_countries = array( 'AE', 'AL', 'AR', 'AZ', 'BB', 'BH', 'BO', 'BS', 'BY', 'CL', 'CO', 'EC', 'EG', 'ET', 'FJ', 'FO', 'GB', 'GH', 'GM', 'GT', 'IL', 'IM', 'IR', 'IS', 'KN', 'KR', 'KZ', 'LK', 'MC', 'MD', 'ME', 'MK', 'MN', 'MU', 'MX', 'NA', 'NG', 'NO', 'NP', 'PS', 'PY', 'RS', 'RU', 'RW', 'SA', 'SV', 'TH', 'TR', 'UA', 'UY', 'UZ', 'VE', 'VN', 'XK', 'ZA' );

		return apply_filters( 'woocommerce_vat_countries', array_merge( $eu_countries, $vat_countries ) );
	}

	/**
	 * Gets the correct string for shipping - either 'to the' or 'to'.
	 *
	 * @param string $country_code Country code.
	 * @return string
	 */
	public function shipping_to_prefix( $country_code = '' ) {
		$country_code = $country_code ? $country_code : WC()->customer->get_shipping_country();
		$countries    = array( 'AE', 'CZ', 'DO', 'GB', 'NL', 'PH', 'US', 'USAF' );
		$return       = in_array( $country_code, $countries, true ) ? _x( 'to the', 'shipping country prefix', 'woocommerce' ) : _x( 'to', 'shipping country prefix', 'woocommerce' );

		return apply_filters( 'woocommerce_countries_shipping_to_prefix', $return, $country_code );
	}

	/**
	 * Prefix certain countries with 'the'.
	 *
	 * @param string $country_code Country code.
	 * @return string
	 */
	public function estimated_for_prefix( $country_code = '' ) {
		$country_code = $country_code ? $country_code : $this->get_base_country();
		$countries    = array( 'AE', 'CZ', 'DO', 'GB', 'NL', 'PH', 'US', 'USAF' );
		$return       = in_array( $country_code, $countries, true ) ? __( 'the', 'woocommerce' ) . ' ' : '';

		return apply_filters( 'woocommerce_countries_estimated_for_prefix', $return, $country_code );
	}

	/**
	 * Correctly name tax in some countries VAT on the frontend.
	 *
	 * @return string
	 */
	public function tax_or_vat() {
		$return = in_array( $this->get_base_country(), $this->get_vat_countries(), true ) ? __( 'VAT', 'woocommerce' ) : __( 'Tax', 'woocommerce' );

		return apply_filters( 'woocommerce_countries_tax_or_vat', $return );
	}

	/**
	 * Include the Inc Tax label.
	 *
	 * @return string
	 */
	public function inc_tax_or_vat() {
		$return = in_array( $this->get_base_country(), $this->get_vat_countries(), true ) ? __( '(incl. VAT)', 'woocommerce' ) : __( '(incl. tax)', 'woocommerce' );

		return apply_filters( 'woocommerce_countries_inc_tax_or_vat', $return );
	}

	/**
	 * Include the Ex Tax label.
	 *
	 * @return string
	 */
	public function ex_tax_or_vat() {
		$return = in_array( $this->get_base_country(), $this->get_vat_countries(), true ) ? __( '(excl. VAT)', 'woocommerce' ) : __( '(excl. tax)', 'woocommerce' );

		return apply_filters( 'woocommerce_countries_ex_tax_or_vat', $return );
	}

	/**
	 * Outputs the list of countries and states for use in dropdown boxes.
	 *
	 * @param string $selected_country Selected country.
	 * @param string $selected_state   Selected state.
	 * @param bool   $escape           If we should escape HTML.
	 */
	public function country_dropdown_options( $selected_country = '', $selected_state = '', $escape = false ) {
		if ( $this->read_geo_property( 'countries' ) ) {
			foreach ( $this->read_geo_property( 'countries' ) as $key => $value ) {
				$states = $this->get_states( $key );
				if ( $states ) {
					// Maybe default the selected state as the first one.
					if ( $selected_country === $key && '*' === $selected_state ) {
						$selected_state = key( $states ) ?? '*';
					}

					echo '<optgroup label="' . esc_attr( $value ) . '">';
					foreach ( $states as $state_key => $state_value ) {
						echo '<option value="' . esc_attr( $key ) . ':' . esc_attr( $state_key ) . '"';

						if ( $selected_country === $key && $selected_state === $state_key ) {
							echo ' selected="selected"';
						}

						echo '>' . esc_html( $value ) . ' &mdash; ' . ( $escape ? esc_html( $state_value ) : $state_value ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

					}
					echo '</optgroup>';
				} else {
					echo '<option';
					if ( $selected_country === $key && '*' === $selected_state ) {
						echo ' selected="selected"';
					}
					echo ' value="' . esc_attr( $key ) . '">' . ( $escape ? esc_html( $value ) : $value ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
			}
		}
	}

	/**
	 * Get country address formats.
	 *
	 * These define how addresses are formatted for display in various countries.
	 *
	 * @return array
	 */
	public function get_address_formats() {
		if ( empty( $this->address_formats ) ) {
			$this->address_formats = apply_filters(
				'woocommerce_localisation_address_formats',
				array(
					'default' => "{name}\n{company}\n{address_1}\n{address_2}\n{city}\n{state}\n{postcode}\n{country}",
					'AT'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'AU'      => "{name}\n{company}\n{address_1}\n{address_2}\n{city} {state} {postcode}\n{country}",
					'BE'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'CA'      => "{company}\n{name}\n{address_1}\n{address_2}\n{city} {state_code} {postcode}\n{country}",
					'CH'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'CL'      => "{company}\n{name}\n{address_1}\n{address_2}\n{state}\n{postcode} {city}\n{country}",
					'CN'      => "{country} {postcode}\n{state}, {city}, {address_2}, {address_1}\n{company}\n{name}",
					'CZ'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'DE'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'DK'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'EE'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'ES'      => "{name}\n{company}\n{address_1}\n{address_2}\n{postcode} {city}\n{state}\n{country}",
					'FI'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'FR'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city_upper}\n{country}",
					'HK'      => "{company}\n{first_name} {last_name_upper}\n{address_1}\n{address_2}\n{city_upper}\n{state_upper}\n{country}",
					'HU'      => "{last_name} {first_name}\n{company}\n{city}\n{address_1}\n{address_2}\n{postcode}\n{country}",
					'IN'      => "{company}\n{name}\n{address_1}\n{address_2}\n{city} {postcode}\n{state}, {country}",
					'IS'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'IT'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode}\n{city}\n{state_upper}\n{country}",
					'JM'      => "{name}\n{company}\n{address_1}\n{address_2}\n{city}\n{state}\n{postcode_upper}\n{country}",
					'JP'      => "{postcode}\n{state} {city} {address_1}\n{address_2}\n{company}\n{last_name} {first_name}\n{country}",
					'LI'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'NL'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'NO'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'NZ'      => "{name}\n{company}\n{address_1}\n{address_2}\n{city} {postcode}\n{country}",
					'PL'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'PR'      => "{company}\n{name}\n{address_1} {address_2}\n{city} \n{country} {postcode}",
					'PT'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'RS'      => "{name}\n{company}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'SE'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'SI'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'SK'      => "{company}\n{name}\n{address_1}\n{address_2}\n{postcode} {city}\n{country}",
					'TR'      => "{name}\n{company}\n{address_1}\n{address_2}\n{postcode} {city} {state}\n{country}",
					'TW'      => "{company}\n{last_name} {first_name}\n{address_1}\n{address_2}\n{state}, {city} {postcode}\n{country}",
					'UG'      => "{name}\n{company}\n{address_1}\n{address_2}\n{city}\n{state}, {country}",
					'US'      => "{name}\n{company}\n{address_1}\n{address_2}\n{city}, {state_code} {postcode}\n{country}",
					'VN'      => "{name}\n{company}\n{address_1}\n{address_2}\n{city} {postcode}\n{country}",
				)
			);
		}
		return $this->address_formats;
	}

	/**
	 * Format a customer's full name from their first and last name.
	 *
	 * Uses the store's locale rather than the current user's, so that a customer's name reads the same in
	 * every context. For example, an admin who has set their profile language to Chinese should still see
	 * "Rachel Green" rather than "GreenRachel" for a customer of an English store.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $first_name First name.
	 * @param string $last_name  Last name.
	 * @return string
	 */
	public function get_formatted_full_name( $first_name, $last_name ) {
		return sprintf( $this->get_full_name_format(), $first_name, $last_name );
	}

	/**
	 * Get the translated full name format for the store's locale.
	 *
	 * When the current request runs in a different locale than the store (e.g. an admin with their own
	 * profile language), the format is looked up in the store's locale once per request and cached.
	 *
	 * @return string Format with %1$s for the first name and %2$s for the last name.
	 */
	private function get_full_name_format() {
		$site_locale = get_locale();

		if ( $this->get_cache_locale() === $site_locale ) {
			/* translators: 1: first name 2: last name */
			return _x( '%1$s %2$s', 'full name', 'woocommerce' );
		}

		if ( ! isset( $this->site_locale_full_name_formats[ $site_locale ] ) ) {
			wc_switch_to_site_locale();
			/* translators: 1: first name 2: last name */
			$this->site_locale_full_name_formats[ $site_locale ] = _x( '%1$s %2$s', 'full name', 'woocommerce' );
			wc_restore_locale();
		}

		return $this->site_locale_full_name_formats[ $site_locale ];
	}

	/**
	 * Get country address format.
	 *
	 * @param  array  $args Arguments.
	 * @param  string $separator How to separate address lines. @since 3.5.0.
	 * @return string
	 */
	public function get_formatted_address( $args = array(), $separator = '<br/>' ) {
		$default_args = array(
			'first_name' => '',
			'last_name'  => '',
			'company'    => '',
			'address_1'  => '',
			'address_2'  => '',
			'city'       => '',
			'state'      => '',
			'postcode'   => '',
			'country'    => '',
		);

		$args    = array_map( 'trim', wp_parse_args( $args, $default_args ) );
		$state   = $args['state'];
		$country = $args['country'];

		// Get all formats.
		$formats = $this->get_address_formats();

		// Get format for the address' country.
		$format = ( $country && isset( $formats[ $country ] ) ) ? $formats[ $country ] : $formats['default'];

		// Handle full country name.
		$full_country = ( isset( $this->read_geo_property( 'countries' )[ $country ] ) ) ? $this->read_geo_property( 'countries' )[ $country ] : $country;

		// Country is not needed if the same as base.
		if ( $country === $this->get_base_country() && ! apply_filters( 'woocommerce_formatted_address_force_country_display', false ) ) {
			$format = str_replace( '{country}', '', $format );
		}

		// Handle full state name.
		$full_state = ( $country && $state && isset( $this->read_geo_property( 'states' )[ $country ][ $state ] ) ) ? $this->read_geo_property( 'states' )[ $country ][ $state ] : $state;

		// Translations can store accented names as HTML entities, such as "Anc&ocirc;ne". Decode them so uppercasing and escaping below don't break them.
		$full_country = html_entity_decode( $full_country, ENT_QUOTES, get_bloginfo( 'charset' ) );
		$full_state   = html_entity_decode( $full_state, ENT_QUOTES, get_bloginfo( 'charset' ) );

		// Substitute address parts into the string.
		$replace = array_map(
			'esc_html',
			apply_filters(
				'woocommerce_formatted_address_replacements',
				array(
					'{first_name}'       => $args['first_name'],
					'{last_name}'        => $args['last_name'],
					'{name}'             => $this->get_formatted_full_name( $args['first_name'], $args['last_name'] ),
					'{company}'          => $args['company'],
					'{address_1}'        => $args['address_1'],
					'{address_2}'        => $args['address_2'],
					'{city}'             => $args['city'],
					'{state}'            => $full_state,
					'{postcode}'         => $args['postcode'],
					'{country}'          => $full_country,
					'{first_name_upper}' => wc_strtoupper( $args['first_name'] ),
					'{last_name_upper}'  => wc_strtoupper( $args['last_name'] ),
					'{name_upper}'       => wc_strtoupper( $this->get_formatted_full_name( $args['first_name'], $args['last_name'] ) ),
					'{company_upper}'    => wc_strtoupper( $args['company'] ),
					'{address_1_upper}'  => wc_strtoupper( $args['address_1'] ),
					'{address_2_upper}'  => wc_strtoupper( $args['address_2'] ),
					'{city_upper}'       => wc_strtoupper( $args['city'] ),
					'{state_upper}'      => wc_strtoupper( $full_state ),
					'{state_code}'       => wc_strtoupper( $state ),
					'{postcode_upper}'   => wc_strtoupper( $args['postcode'] ),
					'{country_upper}'    => wc_strtoupper( $full_country ),
				),
				$args
			)
		);

		$formatted_address = str_replace( array_keys( $replace ), $replace, $format );

		// Clean up white space.
		$formatted_address = preg_replace( '/  +/', ' ', trim( $formatted_address ) );
		$formatted_address = preg_replace( '/\n\n+/', "\n", $formatted_address );

		// Break newlines apart and remove empty lines/trim commas and white space.
		$formatted_address = array_filter( array_map( array( $this, 'trim_formatted_address_line' ), explode( "\n", $formatted_address ) ) );

		// Add html breaks.
		$formatted_address = implode( $separator, $formatted_address );

		// We're done!
		return $formatted_address;
	}

	/**
	 * Trim white space and commas off a line.
	 *
	 * @param  string $line Line.
	 * @return string
	 */
	private function trim_formatted_address_line( $line ) {
		return trim( $line, ', ' );
	}

	/**
	 * Returns the fields we show by default. This can be filtered later on.
	 *
	 * @return array
	 */
	public function get_default_address_fields() {
		$address_2_label = __( 'Apartment, suite, unit, etc.', 'woocommerce' );

		// If necessary, append '(optional)' to the placeholder: we don't need to worry about the
		// label, though, as woocommerce_form_field() takes care of that.
		if ( 'optional' === CartCheckoutUtils::get_address_2_field_visibility() ) {
			$address_2_placeholder = __( 'Apartment, suite, unit, etc. (optional)', 'woocommerce' );
		} else {
			$address_2_placeholder = $address_2_label;
		}

		$fields = array(
			'first_name' => array(
				'label'        => __( 'First name', 'woocommerce' ),
				'required'     => true,
				'class'        => array( 'form-row-first' ),
				'autocomplete' => 'given-name',
				'priority'     => 10,
			),
			'last_name'  => array(
				'label'        => __( 'Last name', 'woocommerce' ),
				'required'     => true,
				'class'        => array( 'form-row-last' ),
				'autocomplete' => 'family-name',
				'priority'     => 20,
			),
			'company'    => array(
				'label'        => __( 'Company name', 'woocommerce' ),
				'class'        => array( 'form-row-wide' ),
				'autocomplete' => 'organization',
				'priority'     => 30,
				'required'     => 'required' === CartCheckoutUtils::get_company_field_visibility(),
			),
			'country'    => array(
				'type'         => 'country',
				'label'        => __( 'Country / Region', 'woocommerce' ),
				'required'     => true,
				'class'        => array( 'form-row-wide', 'address-field', 'update_totals_on_change' ),
				'autocomplete' => 'country',
				'priority'     => 40,
			),
			'address_1'  => array(
				'label'        => __( 'Street address', 'woocommerce' ),
				/* translators: use local order of street name and house number. */
				'placeholder'  => esc_attr__( 'House number and street name', 'woocommerce' ),
				'required'     => true,
				'class'        => array( 'form-row-wide', 'address-field' ),
				'autocomplete' => 'address-line1',
				'priority'     => 50,
			),
			'address_2'  => array(
				'label'        => $address_2_label,
				'label_class'  => array( 'screen-reader-text' ),
				'placeholder'  => esc_attr( $address_2_placeholder ),
				'class'        => array( 'form-row-wide', 'address-field' ),
				'autocomplete' => 'address-line2',
				'priority'     => 60,
				'required'     => 'required' === CartCheckoutUtils::get_address_2_field_visibility(),
			),
			'city'       => array(
				'label'        => __( 'Town / City', 'woocommerce' ),
				'required'     => true,
				'class'        => array( 'form-row-wide', 'address-field' ),
				'autocomplete' => 'address-level2',
				'priority'     => 70,
			),
			'state'      => array(
				'type'         => 'state',
				'label'        => __( 'State / County', 'woocommerce' ),
				'required'     => true,
				'class'        => array( 'form-row-wide', 'address-field' ),
				'validate'     => array( 'state' ),
				'autocomplete' => 'address-level1',
				'priority'     => 80,
			),
			'postcode'   => array(
				'label'        => __( 'Postcode / ZIP', 'woocommerce' ),
				'required'     => true,
				'class'        => array( 'form-row-wide', 'address-field' ),
				'validate'     => array( 'postcode' ),
				'autocomplete' => 'postal-code',
				'priority'     => 90,
			),
			'phone'      => array(
				'label'        => __( 'Phone', 'woocommerce' ),
				'required'     => 'required' === CartCheckoutUtils::get_phone_field_visibility(),
				'type'         => 'tel',
				'class'        => array( 'form-row-wide' ),
				'validate'     => array( 'phone' ),
				'autocomplete' => 'tel',
				'priority'     => 100,
			),
		);

		if ( 'hidden' === CartCheckoutUtils::get_phone_field_visibility() ) {
			unset( $fields['phone'] );
		}

		if ( 'hidden' === CartCheckoutUtils::get_company_field_visibility() ) {
			unset( $fields['company'] );
		}

		if ( 'hidden' === CartCheckoutUtils::get_address_2_field_visibility() ) {
			unset( $fields['address_2'] );
		}

		$default_address_fields = apply_filters( 'woocommerce_default_address_fields', $fields );
		// Sort each of the fields based on priority.
		uasort( $default_address_fields, 'wc_checkout_fields_uasort_comparison' );

		return $default_address_fields;
	}

	/**
	 * Get JS selectors for fields which are shown/hidden depending on the locale.
	 *
	 * @return array
	 */
	public function get_country_locale_field_selectors() {
		$locale_fields = array(
			'address_1' => '#billing_address_1_field, #shipping_address_1_field',
			'address_2' => '#billing_address_2_field, #shipping_address_2_field',
			'state'     => '#billing_state_field, #shipping_state_field, #calc_shipping_state_field',
			'postcode'  => '#billing_postcode_field, #shipping_postcode_field, #calc_shipping_postcode_field',
			'city'      => '#billing_city_field, #shipping_city_field, #calc_shipping_city_field',
			'country'   => '#billing_country_field, #shipping_country_field, #calc_shipping_country_field',
			'phone'     => '#billing_phone_field, #shipping_phone_field',
		);
		return apply_filters( 'woocommerce_country_locale_field_selectors', $locale_fields );
	}

	/**
	 * Get country locale settings.
	 *
	 * These locales override the default country selections after a country is chosen.
	 *
	 * @return array
	 */
	public function get_country_locale() {
		if ( ! empty( $this->locale ) && null === $this->country_locale_built_for ) {
			return $this->locale;
		}

		$cache_locale = $this->get_cache_locale();

		if ( empty( $this->locale ) || ( null !== $this->country_locale_built_for && $cache_locale !== $this->country_locale_built_for ) ) {
			// The settings are narrowed to the country list, so a lookup made while either is being built gets the previous settings.
			if ( $this->country_locale_building || isset( $this->geo_cache_building['countries'][ $cache_locale ] ) ) {
				return $this->locale;
			}

			$this->country_locale_building = true;

			try {
				/**
				 * Filters the address field settings of each country.
				 *
				 * @since 1.5.4
				 *
				 * @param array $locale Address field settings keyed by country code.
				 */
				$locale = apply_filters(
					'woocommerce_get_country_locale',
					array(
						'AE' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'required' => false,
							),
						),
						'AF' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'AL' => array(
							'state' => array(
								'label' => __( 'County', 'woocommerce' ),
							),
						),
						'AO' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'AT' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'AU' => array(
							'city'     => array(
								'label' => __( 'Suburb', 'woocommerce' ),
							),
							'postcode' => array(
								'label' => __( 'Postcode', 'woocommerce' ),
							),
							'state'    => array(
								'label' => __( 'State', 'woocommerce' ),
							),
						),
						'AX' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'BA' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'label'    => __( 'Canton', 'woocommerce' ),
								'required' => false,
								'hidden'   => true,
							),
						),
						'BD' => array(
							'postcode' => array(
								'required' => false,
							),
							'state'    => array(
								'label' => __( 'District', 'woocommerce' ),
							),
						),
						'BE' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'BG' => array(
							'state' => array(
								'required' => false,
							),
						),
						'BH' => array(
							'postcode' => array(
								'required' => false,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'BI' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'BJ' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'label' => __( 'Department', 'woocommerce' ),
							),
						),
						'BO' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'label' => __( 'Department', 'woocommerce' ),
							),
						),
						'BS' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'BW' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
								'label'    => __( 'District', 'woocommerce' ),
							),
						),
						'BZ' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'required' => false,
							),
						),
						'CA' => array(
							'postcode' => array(
								'label' => __( 'Postal code', 'woocommerce' ),
							),
							'state'    => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'CH' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'label'    => __( 'Canton', 'woocommerce' ),
								'required' => false,
							),
						),
						'CL' => array(
							'city'     => array(
								'required' => true,
							),
							'postcode' => array(
								'required' => false,
								// Hidden for stores within Chile. @see https://github.com/woocommerce/woocommerce/issues/36546.
								'hidden'   => 'CL' === $this->get_base_country(),
							),
							'state'    => array(
								'label' => __( 'Region', 'woocommerce' ),
							),
						),
						'CN' => array(
							'state' => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'CO' => array(
							'postcode' => array(
								'required' => false,
							),
							'state'    => array(
								'label' => __( 'Department', 'woocommerce' ),
							),
						),
						'CR' => array(
							'state' => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'CW' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'required' => false,
							),
						),
						'CY' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'CZ' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'DE' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
							),
						),
						'DK' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'DO' => array(
							'state' => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'EC' => array(
							'state' => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'EE' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'ET' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'FI' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'FR' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'GG' => array(
							'state' => array(
								'required' => false,
								'label'    => __( 'Parish', 'woocommerce' ),
							),
						),
						'GH' => array(
							'postcode' => array(
								'required' => false,
							),
							'state'    => array(
								'label' => __( 'Region', 'woocommerce' ),
							),
						),
						'GP' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'GF' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'GR' => array(
							'state' => array(
								'required' => false,
							),
						),
						'GT' => array(
							'postcode' => array(
								'required' => false,
							),
							'state'    => array(
								'label' => __( 'Department', 'woocommerce' ),
							),
						),
						'HK' => array(
							'postcode' => array(
								'required' => false,
							),
							'city'     => array(
								'label' => __( 'Town / District', 'woocommerce' ),
							),
							'state'    => array(
								'label' => __( 'Region', 'woocommerce' ),
							),
						),
						'HN' => array(
							'state' => array(
								'label' => __( 'Department', 'woocommerce' ),
							),
						),
						'HU' => array(
							'last_name'  => array(
								'class'    => array( 'form-row-first' ),
								'priority' => 10,
							),
							'first_name' => array(
								'class'    => array( 'form-row-last' ),
								'priority' => 20,
							),
							'postcode'   => array(
								'class'    => array( 'form-row-first', 'address-field' ),
								'priority' => 65,
							),
							'city'       => array(
								'class' => array( 'form-row-last', 'address-field' ),
							),
							'address_1'  => array(
								'priority' => 71,
							),
							'address_2'  => array(
								'priority' => 72,
							),
							'state'      => array(
								'label'    => __( 'County', 'woocommerce' ),
								'required' => false,
							),
						),
						'ID' => array(
							'state' => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'IE' => array(
							'postcode' => array(
								'required' => true,
								'label'    => __( 'Eircode', 'woocommerce' ),
							),
							'state'    => array(
								'label' => __( 'County', 'woocommerce' ),
							),
						),
						'IS' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'IL' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'IM' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'IN' => array(
							'postcode' => array(
								'label' => __( 'PIN Code', 'woocommerce' ),
							),
							'state'    => array(
								'label' => __( 'State', 'woocommerce' ),
							),
						),
						'IR' => array(
							'state'     => array(
								'priority' => 50,
							),
							'city'      => array(
								'priority' => 60,
							),
							'address_1' => array(
								'priority' => 70,
							),
							'address_2' => array(
								'priority' => 80,
							),
						),
						'IT' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => true,
								'label'    => __( 'Province', 'woocommerce' ),
							),
						),
						'JM' => array(
							'city'     => array(
								'label' => __( 'Town / City / Post Office', 'woocommerce' ),
							),
							'postcode' => array(
								'required' => false,
								'label'    => __( 'Postal Code', 'woocommerce' ),
							),
							'state'    => array(
								'required' => true,
								'label'    => __( 'Parish', 'woocommerce' ),
							),
						),
						'JP' => array(
							'last_name'  => array(
								'class'    => array( 'form-row-first' ),
								'priority' => 10,
							),
							'first_name' => array(
								'class'    => array( 'form-row-last' ),
								'priority' => 20,
							),
							'postcode'   => array(
								'class'    => array( 'form-row-first', 'address-field' ),
								'priority' => 65,
							),
							'state'      => array(
								'label'    => __( 'Prefecture', 'woocommerce' ),
								'class'    => array( 'form-row-last', 'address-field' ),
								'priority' => 66,
							),
							'city'       => array(
								'priority' => 67,
							),
							'address_1'  => array(
								'priority' => 68,
							),
							'address_2'  => array(
								'priority' => 69,
							),
						),
						'KN' => array(
							'postcode' => array(
								'required' => false,
								'label'    => __( 'Postal code', 'woocommerce' ),
							),
							'state'    => array(
								'required' => true,
								'label'    => __( 'Parish', 'woocommerce' ),
							),
						),
						'KR' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'KW' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'LV' => array(
							'state' => array(
								'label'    => __( 'Municipality', 'woocommerce' ),
								'required' => false,
							),
						),
						'LB' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'MF' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'MO' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'MQ' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'MT' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'MZ' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'NI' => array(
							'state' => array(
								'label' => __( 'Department', 'woocommerce' ),
							),
						),
						'NL' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'NG' => array(
							'postcode' => array(
								'label'    => __( 'Postcode', 'woocommerce' ),
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'label' => __( 'State', 'woocommerce' ),
							),
						),
						'NZ' => array(
							'postcode' => array(
								'label' => __( 'Postcode', 'woocommerce' ),
							),
							'state'    => array(
								'required' => false,
								'label'    => __( 'Region', 'woocommerce' ),
							),
						),
						'NO' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'NP' => array(
							'state'    => array(
								'label' => __( 'State / Zone', 'woocommerce' ),
							),
							'postcode' => array(
								'required' => false,
							),
						),
						'PA' => array(
							'state' => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'PL' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'PR' => array(
							'city'  => array(
								'label' => __( 'Municipality', 'woocommerce' ),
							),
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'PT' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'PY' => array(
							'state' => array(
								'label' => __( 'Department', 'woocommerce' ),
							),
						),
						'QA' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'required' => false,
							),
						),
						'RE' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'RO' => array(
							'state' => array(
								'label'    => __( 'County', 'woocommerce' ),
								'required' => true,
							),
						),
						'RS' => array(
							'city'     => array(
								'required' => true,
							),
							'postcode' => array(
								'required' => true,
							),
							'state'    => array(
								'label'    => __( 'District', 'woocommerce' ),
								'required' => false,
							),
						),
						'RW' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'SG' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
							'city'  => array(
								'required' => false,
							),
						),
						'SK' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'SI' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'SR' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'SV' => array(
							'state' => array(
								'label' => __( 'Department', 'woocommerce' ),
							),
						),
						'ES' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'LI' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'LK' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'LU' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'MD' => array(
							'state' => array(
								'label' => __( 'Municipality / District', 'woocommerce' ),
							),
						),
						'SE' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'TR' => array(
							'postcode' => array(
								'priority' => 65,
							),
							'state'    => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'UG' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'city'     => array(
								'label'    => __( 'Town / Village', 'woocommerce' ),
								'required' => true,
							),
							'state'    => array(
								'label'    => __( 'District', 'woocommerce' ),
								'required' => true,
							),
						),
						'US' => array(
							'postcode' => array(
								'label' => __( 'ZIP Code', 'woocommerce' ),
							),
							'state'    => array(
								'label' => __( 'State', 'woocommerce' ),
							),
						),
						'UY' => array(
							'state' => array(
								'label' => __( 'Department', 'woocommerce' ),
							),
						),
						'GB' => array(
							'postcode' => array(
								'label' => __( 'Postcode', 'woocommerce' ),
							),
							'state'    => array(
								'label'    => __( 'County', 'woocommerce' ),
								'required' => false,
							),
						),
						'ST' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
							'state'    => array(
								'label' => __( 'District', 'woocommerce' ),
							),
						),
						'VN' => array(
							'state'     => array(
								'required' => false,
								'hidden'   => true,
							),
							'postcode'  => array(
								'priority' => 65,
								'required' => false,
								'hidden'   => false,
							),
							'address_2' => array(
								'required' => false,
								'hidden'   => false,
							),
						),
						'WS' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'YT' => array(
							'state' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
						'ZA' => array(
							'state' => array(
								'label' => __( 'Province', 'woocommerce' ),
							),
						),
						'ZW' => array(
							'postcode' => array(
								'required' => false,
								'hidden'   => true,
							),
						),
					)
				);

				$locale = array_intersect_key( $locale, array_merge( $this->get_allowed_countries(), $this->get_shipping_countries() ) );

				/**
				 * Filters the default address field settings, which get_address_fields() uses for countries without their own.
				 *
				 * @since 1.5.4
				 *
				 * @param array $fields Default address field settings.
				 */
				$locale['default'] = apply_filters( 'woocommerce_get_country_locale_default', $this->get_default_address_fields() );

				// Filter default AND shop base locales to allow overrides via a single function. These will be used when changing countries on the checkout.
				if ( ! isset( $locale[ $this->get_base_country() ] ) ) {
					$locale[ $this->get_base_country() ] = $locale['default'];
				}

				/**
				 * Filters the default and shop base country address field settings, which apply when the checkout country changes.
				 *
				 * @since 1.5.4
				 *
				 * @param array $fields Address field settings.
				 */
				$locale['default'] = apply_filters( 'woocommerce_get_country_locale_base', $locale['default'] );
				/**
				 * Filters the default and shop base country address field settings, which apply when the checkout country changes.
				 *
				 * @since 1.5.4
				 *
				 * @param array $fields Address field settings.
				 */
				$locale[ $this->get_base_country() ] = apply_filters( 'woocommerce_get_country_locale_base', $locale[ $this->get_base_country() ] );

				// Country cannot be hidden or optional via locale — it is the lookup key for locale resolution.
				// Merchants who sell to a single country should use "Sell to specific countries" instead.
				foreach ( $locale as &$locale_entry ) {
					if ( isset( $locale_entry['country'] ) ) {
						$locale_entry['country']['hidden']   = false;
						$locale_entry['country']['required'] = true;
					}
				}
				unset( $locale_entry );

				$this->locale                   = $locale;
				$this->country_locale_built_for = $cache_locale;
			} finally {
				$this->country_locale_building = false;
			}
		}

		return $this->locale;
	}

	/**
	 * Apply locale and get address fields.
	 *
	 * @param  mixed  $country Country.
	 * @param  string $type    Address type, defaults to 'billing_'.
	 * @return array
	 */
	public function get_address_fields( $country = '', $type = 'billing_' ) {
		if ( ! $country ) {
			$country = $this->get_base_country();
		}

		$fields = $this->get_default_address_fields();
		$locale = $this->get_country_locale();

		if ( isset( $locale[ $country ] ) ) {
			// wc_array_overlay() only copies keys that exist in the base array, so seed 'hidden' where the locale defines it.
			foreach ( $locale[ $country ] as $field_key => $locale_field ) {
				if ( isset( $fields[ $field_key ], $locale_field['hidden'] ) && is_array( $fields[ $field_key ] ) ) {
					$fields[ $field_key ]['hidden'] = false;
				}
			}

			$fields = wc_array_overlay( $fields, $locale[ $country ] );
		}

		// Prepend field keys.
		$address_fields = array();

		// Convert type prefix (e.g., 'billing_' or 'shipping_') to address type for autocomplete (e.g., 'billing' or 'shipping').
		$address_type = rtrim( $type, '_' );

		foreach ( $fields as $key => $value ) {
			if ( 'state' === $key ) {
				$value['country_field'] = $type . 'country';
				$value['country']       = $country;
			}
			// Prefix autocomplete value with section and address type per HTML spec.
			// Format: section-<name> [shipping|billing] <autofill-field>
			// e.g., 'address-level1' becomes 'section-billing billing address-level1'.
			if ( ! empty( $value['autocomplete'] ) ) {
				$value['autocomplete'] = 'section-' . $address_type . ' ' . $address_type . ' ' . $value['autocomplete'];
			}
			$address_fields[ $type . $key ] = $value;
		}

		// Add the email field.
		if ( 'billing_' === $type ) {
			$address_fields['billing_email'] = array(
				'label'        => __( 'Email address', 'woocommerce' ),
				'required'     => true,
				'type'         => 'email',
				'class'        => array( 'form-row-wide' ),
				'validate'     => array( 'email' ),
				'autocomplete' => 'section-' . $address_type . ' ' . $address_type . ' email',
				'priority'     => 110,
			);
		}

		/**
		 * Important note on this filter: Changes to address fields can and will be overridden by
		 * the woocommerce_default_address_fields. The locales/default locales apply on top based
		 * on country selection. If you want to change things like the required status of an
		 * address field, filter woocommerce_default_address_fields instead.
		 */
		$address_fields = apply_filters( 'woocommerce_' . $type . 'fields', $address_fields, $country );
		// Sort each of the fields based on priority.
		uasort( $address_fields, 'wc_checkout_fields_uasort_comparison' );

		return $address_fields;
	}
}
