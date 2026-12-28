<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\StockNotifications;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\DataStores\StockNotifications\StockNotificationsDataStore;
use Automattic\WooCommerce\Internal\RegisterHooksInterface;
use Automattic\WooCommerce\Internal\StockNotifications\Emails\EmailActionController;
use Automattic\WooCommerce\Internal\StockNotifications\Enums\NotificationCancellationSource;
use Automattic\WooCommerce\Internal\StockNotifications\Enums\NotificationStatus;
use Automattic\WooCommerce\Internal\StockNotifications\Frontend\MyAccountEndpoint;

/**
 * Transitional support for the Back In Stock Notifications extension.
 *
 * Remove the pause and notice once extension versions below 3.4.0 are unsupported.
 * Remove the link handling once old extension emails are no longer expected to be clicked.
 * Remove the template handling once themes are no longer expected to carry the extension's form template.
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
		add_filter( 'woocommerce_admin_shared_settings', array( $this, 'handle_admin_shared_settings' ), 20 );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Email links carry a key, not a nonce.
		if ( isset( $_GET['bis_ver'] ) || isset( $_GET['bis_unsub'] ) ) {
			add_action( 'template_redirect', array( $this, 'handle_template_redirect' ), 9 );
		}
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
			$unsubscribe_all = 'bis_unsub' === $key_arg && isset( $_GET['bis_unsub_ref'] ) && 'notification' === $_GET['bis_unsub_ref'];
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

			if ( $unsubscribe_all ) {
				$this->maybe_unsubscribe_from_all( $notification_id, $action_key );
			}

			wc_get_container()->get( EmailActionController::class )->validate_and_maybe_process_request( $notification_id, $action_key, $action );
			return;
		}
	}

	/**
	 * Use WooCommerce's sign-up form when the theme still has the extension's copy of the template.
	 *
	 * Both use the same override path, and the extension's copy can't run without the extension.
	 * A file without WooCommerce's wc_bis_register field is replaced only if the extension was ever installed, or the file uses the extension's names.
	 * A caller with its own default path, such as the extension or the system status report, is left alone.
	 *
	 * @internal
	 *
	 * @param mixed $template      The template file about to be loaded.
	 * @param mixed $template_name The template name.
	 * @param mixed $args          The template arguments. Unused.
	 * @param mixed $template_path The template path. Unused.
	 * @param mixed $default_path  The default path the caller passed, if any.
	 * @return mixed
	 */
	public function handle_wc_get_template( $template, $template_name = '', $args = array(), $template_path = '', $default_path = '' ) {
		if ( 'single-product/back-in-stock-form.php' !== $template_name || $default_path || ! is_string( $template ) || ! StockNotifications::is_enabled_before_init() ) {
			return $template;
		}

		$default = WC()->plugin_path() . '/templates/' . $template_name;
		if ( $default === $template || ! is_readable( $template ) ) {
			return $template;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local template file.
		$contents = (string) file_get_contents( $template );
		if ( false !== strpos( $contents, 'wc_bis_register' ) ) {
			return $template;
		}

		// The extension saves this option when it's installed, and it stays after the extension is removed.
		$was_installed = false !== get_option( 'wc_bis_version' );

		return $was_installed || preg_match( '/wc_bis_(product|send)_form|woocommerce_bis_/', $contents ) ? $default : $template;
	}

	/**
	 * Handle the unsubscribe link of the extension's restock emails, as the extension did.
	 *
	 * Guests are unsubscribed from everything, and customers with an account are sent to manage their sign-ups.
	 * Returns when the key doesn't match or the sign-up has no email, to leave it to the regular handler.
	 *
	 * @param int    $notification_id The WooCommerce notification id.
	 * @param string $action_key      The key from the link.
	 */
	private function maybe_unsubscribe_from_all( int $notification_id, string $action_key ): void {
		$notification = Factory::get_notification( $notification_id );
		$email        = $notification instanceof Notification && $notification->check_unsubscribe_key( $action_key ) ? (string) $notification->get_user_email() : '';

		// An empty email would match every sign-up in the store.
		if ( '' === $email ) {
			return;
		}

		if ( get_user_by( 'email', $email ) ) {
			wp_safe_redirect( MyAccountEndpoint::get_endpoint_url() );
			exit;
		}

		$signups = NotificationQuery::get_notifications(
			array(
				'user_email' => $email,
				'status'     => array( NotificationStatus::ACTIVE, NotificationStatus::PENDING ),
				'return'     => 'objects',
			)
		);

		foreach ( $signups as $signup ) {
			$signup->set_status( NotificationStatus::CANCELLED );
			$signup->set_cancellation_source( NotificationCancellationSource::USER );
			$signup->set_date_cancelled( time() );
			$signup->save();
		}

		// Notices need a session to survive the redirect.
		if ( WC()->session instanceof \WC_Session_Handler && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		/* translators: %s: email address */
		wc_add_notice( sprintf( esc_html__( 'Successfully unsubscribed %s from all stock notifications.', 'woocommerce' ), esc_html( $email ) ) );
		wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
		exit;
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
