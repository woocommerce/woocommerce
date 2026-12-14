<?php

declare(strict_types=1);

namespace Automattic\WooCommerce\Blocks\Utils;

use Automattic\WooCommerce\StoreApi\SchemaController;
use Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use Automattic\WooCommerce\StoreApi\StoreApi;
use InvalidArgumentException;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Blocks\Domain\Services\Hydration;
use Automattic\WooCommerce\Enums\DefaultCustomerAddress;
use Automattic\WooCommerce\Internal\Utilities\CurrencySymbol;
use Automattic\WooCommerce\Internal\Utilities\PriceSeparators;

/**
 * Manages the registration of interactivity config and state that is commonly shared by WooCommerce blocks.
 * Initialization only happens on the first call to load_store_config.
 *
 * This is a private API and may change in future versions.
 */
class BlocksSharedState {

	/**
	 * The consent statement for using private APIs of this class.
	 *
	 * @var string
	 */
	private static string $consent_statement = 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce';

	/**
	 * The namespace for interactivity config and state.
	 *
	 * @var string
	 */
	private static string $settings_namespace = 'woocommerce';

	/**
	 * Whether the core config has been registered.
	 *
	 * @var bool
	 */
	private static bool $core_config_registered = false;

	/**
	 * Cart state.
	 *
	 * @var array|null
	 */
	private static ?array $blocks_shared_cart_state = null;

	/**
	 * Prevent caching on certain pages.
	 *
	 * @return void
	 */
	private static function prevent_cache(): void {
		\WC_Cache_Helper::set_nocache_constants();
		nocache_headers();
	}

	/**
	 * Check that the consent statement was passed.
	 *
	 * @param string $consent_statement The consent statement string.
	 * @return true
	 * @throws InvalidArgumentException If the statement does not match.
	 */
	private static function check_consent( string $consent_statement ): bool {
		if ( $consent_statement !== self::$consent_statement ) {
			throw new InvalidArgumentException( 'This method cannot be called without consenting the API may change.' );
		}

		return true;
	}

	/**
	 * Load store config (currency, locale, core data) into interactivity config.
	 *
	 * @param string $consent_statement The consent statement string.
	 * @return void
	 * @throws InvalidArgumentException If consent statement doesn't match.
	 */
	public static function load_store_config( string $consent_statement ): void {
		self::check_consent( $consent_statement );

		if ( self::$core_config_registered ) {
			return;
		}

		self::$core_config_registered = true;

		wp_interactivity_config( self::$settings_namespace, self::get_currency_data() );
		wp_interactivity_config( self::$settings_namespace, self::get_locale_data() );
	}

	/**
	 * Load cart state into interactivity state.
	 *
	 * @param string $consent_statement The consent statement string.
	 * @return void
	 * @throws InvalidArgumentException If consent statement doesn't match.
	 */
	public static function load_cart_state( string $consent_statement ): void {
		self::check_consent( $consent_statement );

		if ( null === self::$blocks_shared_cart_state ) {
			$cart_exists       = isset( WC()->cart );
			$cart_has_contents = $cart_exists && ! WC()->cart->is_empty();

			if ( $cart_exists ) {
				// Performance note: cache empty cart data for guest users (15-minute caching timeframe similar to active user tracking).
				$cached_state                   = null; //( ! $cart_has_contents && ! is_user_logged_in() && wp_using_ext_object_cache() ) ? self::maybe_load_empty_cart_state() : null;
				self::$blocks_shared_cart_state = $cached_state ?? Package::container()->get( Hydration::class )->get_rest_api_response_data( '/wc/store/v1/cart' )['body'] ?? array();
			} else {
				self::$blocks_shared_cart_state = array();
			}

			if ( $cart_has_contents ) {
				self::prevent_cache();
			}

			wp_interactivity_config(
				self::$settings_namespace,
				array( 'nonOptimisticProperties' => self::get_non_optimistic_properties() )
			);

			wp_interactivity_state(
				self::$settings_namespace,
				array(
					'cart'     => self::$blocks_shared_cart_state,
					'noticeId' => '',
					'restUrl'  => get_rest_url(),
				)
			);
		}
	}

	/**
	 * Serve a cached empty-cart hydration response for guest users when feasible.
	 *
	 * @return array|null
	 */
	private static function maybe_load_empty_cart_state(): ?array {
		// Skip dirty state: residue customer and cart data, third-party extensions session data disqualifies caching eligibility.
		$session        = WC()->session;
		$is_dirty_state = $session && ( ! ( $session instanceof \WC_Session_Handler ) || ! empty( $session->get_session_data() ) );
		if ( $is_dirty_state ) {
			return null;
		}

		// Skip if detected possible geolocation invariants: built-in and via wc_get_customer_default_location's filters.
		$geolocation_inactive = in_array( get_option( 'woocommerce_default_customer_address' ), array( DefaultCustomerAddress::NO_DEFAULT, DefaultCustomerAddress::BASE ), true );
		$location_mutators    = array( 'woocommerce_customer_default_location', 'woocommerce_customer_default_location_array' );
		$geolocation_inactive = $geolocation_inactive && empty( array_filter( $location_mutators, 'has_filter' ) );
		if ( ! $geolocation_inactive ) {
			return null;
		}

			// TBD: get_option( 'woocommerce_default_country', 'US:CA' )
			$cache_key    = sprintf( 'woocommerce_shared_cart_empty_state_%s_%s', WC_VERSION, get_woocommerce_currency() );
			$cached_state = wp_cache_get( $cache_key, 'woocommerce' );
			if ( false === $cached_state ) {
				$cached_state = Package::container()->get( Hydration::class )->get_rest_api_response_data( '/wc/store/v1/cart' )['body'] ?? array();
				// Personal data, cart errors and extensions data (can carry translatable strings, session-based values, configs and more) are not cacheable.
				if ( empty( $cached_state['errors'] ) && empty( array_filter( (array) $cached_state['extensions'] ) ) ) {
					$cacheable = true;

					/** @var CartSchema $schema */
					/** @var ExtendSchema $extend */
					$container        = StoreApi::container();
					$schema           = $container->get( SchemaController::class )->get( CartSchema::IDENTIFIER );
					$extend           = $container->get( ExtendSchema::class );

					$extend->get_endpoint_data( 'cart' );

					$properties       = $schema->get_properties();
					$default_location = wc_get_customer_default_location();
					foreach ( $cached_state as $key => $value ) {
						if ( ! isset( $properties[ $key ] ) ) {
							$cacheable = false;
							break;
						}

						$definition = $properties[ $key ];


						// billing_address, shipping_address: reset and inject $default_location
					}

					if ( $cacheable ) {
						// wp_cache_set( $cache_key, $cached_state, 'woocommerce', 15 * MINUTE_IN_SECONDS );
					}
				}
			} else {
				// payment_methods, payment_requirements: repopulate
			}

			// Cache hit or hydrated-but-not-cacheable: return whatever we have.
			return is_array( $cached_state ) ? $cached_state : null;
	}

	/**
	 * Build a blank empty-cart snapshot from CartSchema::get_properties(), bypassing cart instantiation
	 * and the full REST/Hydration stack entirely.
	 *
	 * Derives the blank state from the schema definition: booleans default to false, arrays to [],
	 * objects to empty stdClass. Properties that need real values (totals, addresses, payment_methods,
	 * extensions) are left for a follow-up once this approach is validated.
	 *
	 * NOT WIRED YET — exploratory code block.
	 *
	 * @return array The empty cart response shaped by the schema property types.
	 */
	private static function build_empty_cart_snapshot(): array {

		$snapshot    = array();
		foreach ( $cart_schema->get_properties() as $key => $definition ) {
			$type = $definition['type'] ?? 'string';

			// Normalize union types like ['string', 'null'] to the first non-null type.
			if ( is_array( $type ) ) {
				$type = in_array( 'null', $type, true ) ? 'null' : $type[0];
			}

			switch ( $type ) {
				case 'boolean':
					$snapshot[ $key ] = false;
					break;
				case 'integer':
					$snapshot[ $key ] = 0;
					break;
				case 'number':
					$snapshot[ $key ] = 0.0;
					break;
				case 'array':
					$snapshot[ $key ] = array();
					break;
				case 'object':
					$snapshot[ $key ] = (object) array();
					break;
				case 'null':
					$snapshot[ $key ] = null;
					break;
				default: // string and anything unexpected.
					$snapshot[ $key ] = '';
					break;
			}
		}

		return $snapshot;
	}

	/**
	 * Get currency data to include in settings.
	 *
	 * @return array
	 */
	private static function get_currency_data(): array {
		$currency = get_woocommerce_currency();

		return array(
			'currency' => array(
				'code'              => $currency,
				'precision'         => wc_get_price_decimals(),
				'symbol'            => CurrencySymbol::get_symbol(),
				'symbolPosition'    => CurrencySymbol::get_position(),
				'decimalSeparator'  => PriceSeparators::get_decimal(),
				'thousandSeparator' => PriceSeparators::get_thousand(),
				'priceFormat'       => html_entity_decode( get_woocommerce_price_format() ),
			),
		);
	}

	/**
	 * Get locale data to include in settings.
	 *
	 * @return array
	 */
	private static function get_locale_data(): array {
		global $wp_locale;

		return array(
			'locale' => array(
				'siteLocale'    => get_locale(),
				'userLocale'    => get_user_locale(),
				'weekdaysShort' => array_values( $wp_locale->weekday_abbrev ),
			),
		);
	}

	/**
	 * Get cart properties that cannot use optimistic UI on the frontend.
	 *
	 * Detects whether third-party code has registered callbacks on filters that
	 * modify cart property values. When callbacks are present, the corresponding
	 * property must use the server-computed value instead of a client-side
	 * optimistic computation.
	 *
	 * `@return` string[] List of cart property paths (dot-delimited) that cannot be optimistic.
	 *
	 * @return string[] List of cart property paths (dot-delimited) that cannot be optimistic.
	 */
	private static function get_non_optimistic_properties(): array {
		$properties = array();

		if ( has_filter( 'woocommerce_cart_contents_count' ) ) {
			$properties[] = 'cart.items_count';
		}

		return $properties;
	}

	/**
	 * Load placeholder image into interactivity config.
	 *
	 * @param string $consent_statement The consent statement string.
	 * @return void
	 * @throws InvalidArgumentException If consent statement doesn't match.
	 */
	public static function load_placeholder_image( string $consent_statement ): void {
		self::check_consent( $consent_statement );

		wp_interactivity_config(
			self::$settings_namespace,
			array( 'placeholderImgSrc' => wc_placeholder_img_src() )
		);
	}

	/**
	 * Get cart errors formatted as notices for the store-notices interactivity store.
	 *
	 * Returns errors from the hydrated cart state in the format expected by
	 * the store-notices store context.
	 *
	 * @param string $consent_statement The consent statement string.
	 * @return array Array of notices with id, notice, type, and dismissible keys.
	 * @throws InvalidArgumentException If consent statement doesn't match.
	 */
	public static function get_cart_error_notices( string $consent_statement ): array {
		self::check_consent( $consent_statement );

		// Ensure cart state is loaded so this method works independently.
		if ( null === self::$blocks_shared_cart_state ) {
			self::load_cart_state( $consent_statement );
		}

		$errors  = self::$blocks_shared_cart_state['errors'] ?? array();
		$notices = array();

		foreach ( $errors as $error ) {
			$notices[] = array(
				'id'          => wp_unique_id( 'store-notice-' ),
				'notice'      => $error['message'] ?? '',
				'type'        => 'error',
				'dismissible' => true,
			);
		}

		return $notices;
	}
}
