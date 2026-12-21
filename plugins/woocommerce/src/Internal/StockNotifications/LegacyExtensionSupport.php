<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\StockNotifications;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\DataStores\StockNotifications\StockNotificationsDataStore;
use Automattic\WooCommerce\Internal\RegisterHooksInterface;
use Automattic\WooCommerce\Internal\StockNotifications\Emails\EmailActionController;

/**
 * Transitional support for the Back In Stock Notifications extension.
 *
 * Remove the pause and notice once extension versions below 3.4.0 are unsupported.
 * Remove the link handling once old extension emails are no longer expected to be clicked.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class LegacyExtensionSupport implements RegisterHooksInterface {

	/**
	 * The first extension version that moves its sign-ups to WooCommerce.
	 */
	private const MIN_EXTENSION_VERSION = '3.4.0';

	/**
	 * Meta key prefix the extension adds to each sign-up it moves, followed by its own sign-up id.
	 */
	private const LEGACY_ID_META_KEY_PREFIX = '_wc_bis_core_migration_legacy_id_';

	/**
	 * Register the hooks.
	 *
	 * @internal
	 */
	public function register(): void {
		add_filter( 'sanitize_option_' . StockNotifications::ENABLE_OPTION_NAME, array( $this, 'handle_sanitize_option_feature' ) );
		add_action( 'admin_notices', array( $this, 'handle_admin_notices' ) );
		add_action( 'template_redirect', array( $this, 'handle_template_redirect' ), 9 );
		add_filter( 'woocommerce_admin_shared_settings', array( $this, 'handle_admin_shared_settings' ), 20 );
	}

	/**
	 * Check whether an extension version too old to move its sign-ups is active.
	 *
	 * @internal
	 *
	 * @return bool
	 */
	public static function is_older_extension_active(): bool {
		$extension_version = Constants::get_constant( 'WC_BIS_VERSION' );

		return is_string( $extension_version ) && version_compare( $extension_version, self::MIN_EXTENSION_VERSION, '<' );
	}

	/**
	 * Keep the feature off while an older extension is active.
	 *
	 * Older versions can't move their sign-ups, so turning the feature on would run two sign-up forms
	 * and two senders side by side. Newer versions handle the switch themselves.
	 * The 11.2.0 alpha opt-in migration still saves 'yes', so the opt-in stays paused instead of lost.
	 *
	 * @internal
	 *
	 * @param mixed $value The value about to be saved.
	 * @return mixed
	 */
	public function handle_sanitize_option_feature( $value ) {
		if ( 'yes' !== $value || 'yes' === get_option( StockNotifications::ENABLE_OPTION_NAME, 'no' ) || ! self::is_older_extension_active() ) {
			return $value;
		}

		if ( Constants::is_true( 'WOOCOMMERCE_BIS_ALPHA_ENABLED' ) && version_compare( (string) get_option( 'woocommerce_db_version', '0' ), '11.2.0', '<' ) ) {
			return $value;
		}

		$message = sprintf(
			/* translators: %s: Back In Stock Notifications extension version, e.g. 3.4.0 */
			__( 'To turn on WooCommerce\'s stock notifications, first update Back In Stock Notifications to version %s or later. The update moves your sign-ups to WooCommerce.', 'woocommerce' ),
			self::MIN_EXTENSION_VERSION
		);

		\WC_Admin_Settings::add_error( $message );

		return 'no';
	}

	/**
	 * Report the feature as off to the admin app while it's paused.
	 *
	 * @internal
	 *
	 * @param mixed $settings The admin app settings.
	 * @return mixed
	 */
	public function handle_admin_shared_settings( $settings ) {
		if ( isset( $settings['features']['customer_stock_notifications'] ) && self::is_older_extension_active() ) {
			$settings['features']['customer_stock_notifications']['is_enabled'] = false;
		}

		return $settings;
	}

	/**
	 * Tell the merchant why stock notifications are paused while an older extension is active.
	 *
	 * @internal
	 */
	public function handle_admin_notices(): void {
		if ( 'yes' !== get_option( StockNotifications::ENABLE_OPTION_NAME, 'no' ) || ! self::is_older_extension_active() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: Back In Stock Notifications extension version, e.g. 3.4.0 */
					__( 'WooCommerce\'s stock notifications are paused so shoppers don\'t get emailed twice. Update Back In Stock Notifications to version %s or later to move your sign-ups to WooCommerce, or deactivate it. Restocks during the pause don\'t send notifications, and sign-ups stay active until the product\'s next restock.', 'woocommerce' ),
					self::MIN_EXTENSION_VERSION
				)
			)
		);
	}

	/**
	 * Handle links in the extension's emails, for sign-ups it moved to WooCommerce.
	 *
	 * Runs before the extension's own handlers. Links of sign-ups that weren't moved are left to the extension.
	 *
	 * @internal
	 */
	public function handle_template_redirect(): void {
		if ( ! StockNotifications::is_enabled_before_init() ) {
			return;
		}

		$links = array(
			'bis_ver'   => array( 'bis_ver_id', EmailActionController::ACTION_VERIFY ),
			'bis_unsub' => array( 'bis_unsub_id', EmailActionController::ACTION_UNSUBSCRIBE ),
		);

		foreach ( $links as $key_arg => list( $id_arg, $action ) ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Email links carry a key, not a nonce.
			if ( empty( $_GET[ $key_arg ] ) || empty( $_GET[ $id_arg ] ) ) {
				continue;
			}

			$notification_id = $this->find_moved_notification_id( absint( wp_unslash( $_GET[ $id_arg ] ) ) );
			$encoded_key     = sanitize_text_field( wp_unslash( $_GET[ $key_arg ] ) );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			if ( ! $notification_id ) {
				return;
			}

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The extension's links carry the key base64 encoded.
			$action_key = base64_decode( $encoded_key, true );

			// An undecodable key fails the key check, so it gets the invalid-link notice.
			if ( false === $action_key ) {
				$action_key = $encoded_key;
			}

			wc_get_container()->get( EmailActionController::class )->validate_and_maybe_process_request( $notification_id, $action_key, $action );
			return;
		}
	}

	/**
	 * Find the WooCommerce sign-up the extension moved from one of its own.
	 *
	 * @param int $legacy_id The extension's sign-up id.
	 * @return int The WooCommerce notification id, or 0 when that sign-up wasn't moved.
	 */
	private function find_moved_notification_id( int $legacy_id ): int {
		global $wpdb;

		if ( ! $legacy_id ) {
			return 0;
		}

		$meta_table = wc_get_container()->get( StockNotificationsDataStore::class )->get_meta_table_name();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed lookup per email link click.
			$wpdb->prepare(
				"SELECT notification_id FROM {$meta_table} WHERE meta_key = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the data store.
				self::LEGACY_ID_META_KEY_PREFIX . $legacy_id
			)
		);
	}
}
