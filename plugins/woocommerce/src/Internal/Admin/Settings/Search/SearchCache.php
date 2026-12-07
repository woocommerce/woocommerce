<?php
/**
 * SearchCache class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\Features\FeaturesController;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps what the settings search collects between requests, in transients.
 *
 * Each item is stored with a key that describes what it was built from. An item is only used while the key
 * it's read with is the one it was stored with, and until it expires.
 *
 * What is collected depends on the language of the user, since the texts are translated, and on their roles,
 * since settings screens can show different things to different users. So each language and set of roles
 * has its own items.
 */
class SearchCache {

	/**
	 * Option with a value that changes whenever what the settings screens show may have changed.
	 */
	public const GENERATION_OPTION = 'woocommerce_settings_search_cache_generation';

	/**
	 * Prefix of the names of the transients.
	 */
	private const TRANSIENT_PREFIX = 'wc_settings_search_';

	/**
	 * Hook the events that can change what the settings screens show.
	 *
	 * Activating or deactivating plugins, switching themes, and turning taxes or shipping on or off change the key
	 * of the collected settings instead.
	 */
	public function __construct() {
		add_action( 'woocommerce_settings_saved', array( $this, 'handle_woocommerce_settings_saved' ) );
		add_action( 'upgrader_process_complete', array( $this, 'handle_upgrader_process_complete' ) );
		add_action( FeaturesController::FEATURE_ENABLED_CHANGED_ACTION, array( $this, 'handle_woocommerce_feature_enabled_changed' ) );
	}

	/**
	 * Get a stored item.
	 *
	 * @since 11.6.0
	 *
	 * @param string $name The name of the item.
	 * @param string $key  The key the item must have been stored with.
	 * @return array|null The stored data, or null if there is no item with that key.
	 */
	public function get( string $name, string $key ): ?array {
		$item = get_transient( $this->get_transient_name( $name ) );

		return is_array( $item ) && ( $item['key'] ?? null ) === $key && is_array( $item['data'] ?? null ) ? $item['data'] : null;
	}

	/**
	 * Check if an item is stored with a given key, without reading the item itself.
	 *
	 * @since 11.6.0
	 *
	 * @param string $name The name of the item.
	 * @param string $key  The key.
	 * @return bool
	 */
	public function has( string $name, string $key ): bool {
		return get_transient( $this->get_transient_name( $name . '|key' ) ) === $key;
	}

	/**
	 * Store an item.
	 *
	 * @since 11.6.0
	 *
	 * @param string $name       The name of the item.
	 * @param string $key        What the data was built from: get() only returns the data when given the same key.
	 * @param array  $data       The data to store.
	 * @param int    $expiration Seconds until the item expires.
	 */
	public function set( string $name, string $key, array $data, int $expiration ): void {
		set_transient(
			$this->get_transient_name( $name ),
			array(
				'key'  => $key,
				'data' => $data,
			),
			$expiration
		);
		// A copy of the key alone, so that has() doesn't need to read the whole item.
		set_transient( $this->get_transient_name( $name . '|key' ), $key, $expiration );
	}

	/**
	 * Get the key for the collected settings screens: it changes when what they show may have changed.
	 *
	 * Besides versions, plugins and theme, it includes the options that add or remove whole tabs, since they
	 * can be changed without saving a settings screen: through the REST API, for example.
	 *
	 * @since 11.6.0
	 *
	 * @return string
	 */
	public function get_settings_key(): string {
		return md5(
			(string) wp_json_encode(
				array(
					Constants::get_constant( 'WC_VERSION' ),
					get_option( self::GENERATION_OPTION, '' ),
					get_option( 'active_plugins', array() ),
					is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array(),
					get_stylesheet(),
					wc_tax_enabled(),
					wc_shipping_enabled(),
				)
			)
		);
	}

	/**
	 * Make the stored settings screens out of date, so that they are collected again.
	 *
	 * @since 11.6.0
	 */
	public function invalidate(): void {
		update_option( self::GENERATION_OPTION, uniqid( '', true ), true );
	}

	/**
	 * Handle the woocommerce_settings_saved hook.
	 *
	 * @internal
	 */
	public function handle_woocommerce_settings_saved(): void {
		$this->invalidate_if_enabled();
	}

	/**
	 * Handle the upgrader_process_complete hook: updated plugins, themes and translations can change the settings screens.
	 *
	 * @internal
	 */
	public function handle_upgrader_process_complete(): void {
		$this->invalidate_if_enabled();
	}

	/**
	 * Handle the woocommerce_feature_enabled_changed hook: features can add, change or remove settings.
	 *
	 * It fires however the feature is switched, also through the REST API. While the search is disabled nothing
	 * makes the stored items out of date, so switching the search itself always does.
	 *
	 * @internal
	 *
	 * @param mixed $feature_id The id of the feature.
	 */
	public function handle_woocommerce_feature_enabled_changed( $feature_id ): void {
		if ( SettingsSearch::FEATURE_ID === $feature_id ) {
			$this->invalidate();
		} else {
			$this->invalidate_if_enabled();
		}
	}

	/**
	 * Make the stored settings screens out of date, only while the search is enabled.
	 */
	private function invalidate_if_enabled(): void {
		if ( SettingsSearch::is_enabled() ) {
			$this->invalidate();
		}
	}

	/**
	 * Get the name of the transient of an item, for the language and roles of the current user.
	 *
	 * @param string $name The name of the item.
	 * @return string
	 */
	private function get_transient_name( string $name ): string {
		$user  = wp_get_current_user();
		$roles = $user->roles;
		sort( $roles );
		// The language the texts are collected in, which can be the user's or the site's depending on the request.
		$context = determine_locale() . '|' . implode( ',', $roles ) . '|' . ( is_super_admin( $user->ID ) ? '1' : '0' );

		return self::TRANSIENT_PREFIX . md5( $context . '|' . $name );
	}
}
