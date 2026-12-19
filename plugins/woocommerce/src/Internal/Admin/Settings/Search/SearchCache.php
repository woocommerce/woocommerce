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
 * What is collected depends on the language of the request, since the texts are translated, and on the
 * capabilities of the user, since settings screens can show different things to different users. So each
 * language and set of capabilities has its own items. Capabilities granted on the fly by a user_has_cap filter
 * are not part of the set.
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
	 * Prefix of the names of the options used as locks.
	 */
	private const LOCK_PREFIX = 'wc_settings_search_lock_';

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
		if ( ! is_array( $item ) || ( $item['key'] ?? null ) !== $key ) {
			return null;
		}

		$data = is_string( $item['compressed'] ?? null ) ? $this->uncompress( $item['compressed'] ) : ( $item['data'] ?? null );

		return is_array( $data ) ? $data : null;
	}

	/**
	 * Check if an item is stored with a given key, without uncompressing it.
	 *
	 * @since 11.6.0
	 *
	 * @param string $name The name of the item.
	 * @param string $key  The key.
	 * @return bool
	 */
	public function has( string $name, string $key ): bool {
		$item = get_transient( $this->get_transient_name( $name ) );

		return is_array( $item ) && ( $item['key'] ?? null ) === $key;
	}

	/**
	 * Take a lock, so that only one request does a piece of work at a time.
	 *
	 * The lock is an option, since adding an option that exists fails in the database itself. A lock that was
	 * not released expires after the given time, so a request that dies can't block the work forever.
	 *
	 * @since 11.6.0
	 *
	 * @param string $name    The name of the lock.
	 * @param int    $seconds How long the lock lasts at most.
	 * @return bool Whether the lock was taken.
	 */
	public function lock( string $name, int $seconds ): bool {
		$option = $this->get_lock_name( $name );
		if ( add_option( $option, time() + $seconds, '', false ) ) {
			return true;
		}

		if ( (int) get_option( $option, 0 ) > time() ) {
			return false;
		}

		update_option( $option, time() + $seconds, false );
		return true;
	}

	/**
	 * Release a lock taken with lock().
	 *
	 * @since 11.6.0
	 *
	 * @param string $name The name of the lock.
	 */
	public function unlock( string $name ): void {
		delete_option( $this->get_lock_name( $name ) );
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
		$compressed = $this->compress( $data );
		set_transient(
			$this->get_transient_name( $name ),
			is_null( $compressed ) ? array(
				'key'  => $key,
				'data' => $data,
			) : array(
				'key'        => $key,
				'compressed' => $compressed,
			),
			$expiration
		);
	}

	/**
	 * Compress data to store it. The collected settings of a store with many extensions can pass the size limit of
	 * some object caches (1 MB in memcached), and compressed they are about twelve times smaller.
	 *
	 * @param array $data The data.
	 * @return string|null The compressed data as text, which the options table accepts; null if zlib is not available.
	 */
	private function compress( array $data ): ?string {
		if ( ! function_exists( 'gzcompress' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Same as WordPress does with the value of a transient.
		$compressed = gzcompress( serialize( $data ), 1 );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary data can't go in a text column.
		return false === $compressed ? null : base64_encode( $compressed );
	}

	/**
	 * Uncompress data stored by compress().
	 *
	 * @param string $compressed The compressed data.
	 * @return mixed The data, or null if it can't be uncompressed.
	 */
	private function uncompress( string $compressed ): mixed {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- See compress().
		$binary = base64_decode( $compressed, true );
		$raw    = false;
		if ( false !== $binary && function_exists( 'gzuncompress' ) ) {
			// Corrupt data makes gzuncompress() raise a warning besides returning false, and false is enough here.
			set_error_handler( fn() => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			try {
				$raw = gzuncompress( $binary );
			} finally {
				restore_error_handler();
			}
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Only arrays and scalars are stored, and objects are refused.
		return false === $raw ? null : unserialize( $raw, array( 'allowed_classes' => false ) );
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
					// Each tax class has its own section in the Tax tab, and classes can be added through the REST API.
					wc_tax_enabled() ? \WC_Tax::get_tax_class_slugs() : array(),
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
	 * Get the name of the transient of an item, for the language of the request and the capabilities of the current user.
	 *
	 * @param string $name The name of the item.
	 * @return string
	 */
	private function get_transient_name( string $name ): string {
		return self::TRANSIENT_PREFIX . md5( $this->get_context() . '|' . $name );
	}

	/**
	 * Get the name of the option of a lock, for the same context as the transients.
	 *
	 * @param string $name The name of the lock.
	 * @return string
	 */
	private function get_lock_name( string $name ): string {
		return self::LOCK_PREFIX . md5( $this->get_context() . '|' . $name );
	}

	/**
	 * Get what the collected settings depend on besides the store: the language the texts are collected in, which
	 * can be the user's or the site's depending on the request, and the capabilities of the user, roles included.
	 *
	 * @since 11.6.0
	 *
	 * @return string
	 */
	public function get_context(): string {
		$user         = wp_get_current_user();
		$capabilities = array_keys( array_filter( $user->allcaps ) );
		sort( $capabilities );

		return determine_locale() . '|' . md5( implode( ',', $capabilities ) ) . '|' . ( is_super_admin( $user->ID ) ? '1' : '0' );
	}
}
