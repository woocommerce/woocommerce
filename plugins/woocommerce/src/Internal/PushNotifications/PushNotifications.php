<?php

declare(strict_types=1);

namespace Automattic\WooCommerce\Internal\PushNotifications;

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Internal\PushNotifications\Controllers\NotificationPreferencesRestController;
use Automattic\WooCommerce\Internal\PushNotifications\Controllers\PushNotificationRestController;
use Automattic\WooCommerce\Internal\PushNotifications\Controllers\PushNotificationStatusRestController;
use Automattic\WooCommerce\Internal\PushNotifications\Controllers\PushTokenRestController;
use Automattic\WooCommerce\Internal\PushNotifications\Controllers\StepLogRestController;
use Automattic\WooCommerce\Internal\PushNotifications\Entities\PushToken;
use Automattic\WooCommerce\Internal\PushNotifications\Services\DriverAvailabilityService;
use Automattic\WooCommerce\Internal\PushNotifications\Services\NotificationProcessor;
use Automattic\WooCommerce\Internal\PushNotifications\Services\NotificationRetryHandler;
use Automattic\WooCommerce\Internal\PushNotifications\Services\StaleTokenCleanupService;
use Automattic\WooCommerce\Internal\PushNotifications\Services\UserDataCleanupService;
use Automattic\WooCommerce\Internal\PushNotifications\Services\PendingNotificationStore;
use Automattic\WooCommerce\Internal\PushNotifications\Triggers\NewOrderNotificationTrigger;
use Automattic\WooCommerce\Internal\PushNotifications\Triggers\NewReviewNotificationTrigger;
use Automattic\WooCommerce\Internal\PushNotifications\Triggers\StockNotificationRecoveryHandler;
use Automattic\WooCommerce\Internal\PushNotifications\Triggers\StockNotificationTrigger;

/**
 * WC Push Notifications
 *
 * Class for setting up the WooCommerce-driven push notifications.
 *
 * @since 10.4.0
 */
class PushNotifications {
	/**
	 * Feature name for the push notifications feature.
	 */
	const FEATURE_NAME = 'push_notifications';

	/**
	 * Option holding the Unix timestamp of when push notifications were first
	 * recorded as enabled on this site.
	 *
	 * @since 11.4.0
	 */
	const ENABLED_AT_OPTION = 'woocommerce_push_notifications_enabled_at';

	/**
	 * Roles that can receive push notifications.
	 *
	 * This will be used to gate functionality access to just these roles.
	 */
	const ROLES_WITH_PUSH_NOTIFICATIONS_ENABLED = array(
		'administrator',
		'shop_manager',
	);

	/**
	 * 'Memoized' enablement flag.
	 *
	 * @var bool|null
	 */
	private ?bool $enabled = null;

	/**
	 * Registers initialisation tasks to the `init` hook.
	 *
	 * @return void
	 *
	 * @since 10.4.0
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'on_init' ) );
	}

	/**
	 * Loads the push notifications class.
	 *
	 * @return void
	 *
	 * @since 10.6.0
	 */
	public function on_init(): void {
		// Registered ahead of the enablement check, so the status endpoint stays
		// available when push notifications are disabled and clients can discover
		// the state and fall back if needed.
		wc_get_container()->get( PushNotificationStatusRestController::class )->register();

		// Also registered ahead of the enablement check. Tokens stored while the
		// feature was on stay in the database once it is off, and a user deleted
		// in the meantime must not leave records behind for a later reconnection
		// to start sending against.
		wc_get_container()->get( UserDataCleanupService::class )->register();

		// Also registered ahead of the enablement check: it unschedules the
		// cleanup while the feature is off, and tracks how long it was off.
		wc_get_container()->get( StaleTokenCleanupService::class )->register();

		// Registered ahead of the enablement check so the token list can still be
		// read on a store that has been switched off. The controller registers the
		// write routes only while the module is enabled, like everything below.
		( new PushTokenRestController() )->register();

		// Registered ahead of the enablement check for the same reason: a store
		// is most worth reading the step log for once push notifications have
		// been switched off, which is often why they were switched off.
		wc_get_container()->get( StepLogRestController::class )->register();

		// Also registered ahead of the enablement check. Tokens stay in the
		// database while the feature is off, and the post type's capability
		// rules only apply to them while it is registered.
		$this->register_post_types();

		if ( ! $this->should_be_enabled() ) {
			// Keep marking orders that reach a notifiable status while push
			// notifications are off, so turning them back on does not announce
			// those orders as new.
			( new NewOrderNotificationTrigger() )->register_while_disabled();

			return;
		}

		$this->record_enabled_at();

		wc_get_container()->get( PendingNotificationStore::class )->register();

		( new PushNotificationRestController() )->register();
		( new NotificationPreferencesRestController() )->register();
		( new NewOrderNotificationTrigger() )->register();
		( new NewReviewNotificationTrigger() )->register();
		( new StockNotificationTrigger() )->register();
		( new StockNotificationRecoveryHandler() )->register();

		wc_get_container()->get( NotificationProcessor::class )->register();
		wc_get_container()->get( NotificationRetryHandler::class )->register();
	}

	/**
	 * Registers the push token custom post type.
	 *
	 * @since 10.5.0
	 * @return void
	 */
	public function register_post_types(): void {
		register_post_type(
			PushToken::POST_TYPE,
			array(
				'labels'             => array(
					'name'          => __( 'Push Tokens', 'woocommerce' ),
					'singular_name' => __( 'Push Token', 'woocommerce' ),
				),
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => false,
				'show_in_menu'       => false,
				'query_var'          => false,
				'rewrite'            => false,
				// The data store writes tokens with wp_insert_post() and wp_delete_post(),
				// which check no capabilities, so no user needs any on this post type.
				'map_meta_cap'       => false,
				'capabilities'       => array_fill_keys(
					array(
						'edit_post',
						'read_post',
						'delete_post',
						'edit_posts',
						'edit_others_posts',
						'delete_posts',
						'publish_posts',
						'read_private_posts',
						'read',
						'delete_private_posts',
						'delete_published_posts',
						'delete_others_posts',
						'edit_private_posts',
						'edit_published_posts',
						'create_posts',
					),
					'do_not_allow'
				),
				'has_archive'        => false,
				'hierarchical'       => false,
				'supports'           => array( 'author' ),
				'can_export'         => false,
				'delete_with_user'   => true,
			)
		);
	}

	/**
	 * Determines if local push notification functionality should be enabled.
	 * The module runs on the remote proxy driver, so it is enabled exactly when
	 * that driver can send (feature not disabled and Jetpack connected). Memoize
	 * the value so we only check once per request.
	 *
	 * @return bool
	 *
	 * @since 10.4.0
	 */
	public function should_be_enabled(): bool {
		if ( null !== $this->enabled ) {
			return $this->enabled;
		}

		$this->enabled = wc_get_container()->get( DriverAvailabilityService::class )->is_remote_proxy_available();

		return $this->enabled;
	}

	/**
	 * Returns when push notifications were first recorded as enabled on this site.
	 *
	 * @since 11.4.0
	 *
	 * @return int|null Unix timestamp, or null when it has not been recorded.
	 */
	public function get_enabled_at(): ?int {
		$enabled_at = (int) get_option( self::ENABLED_AT_OPTION, 0 );

		return $enabled_at > 0 ? $enabled_at : null;
	}

	/**
	 * Records the first time push notifications are enabled. Never updated
	 * afterwards, so switching the module off and on keeps the original date.
	 *
	 * Autoloaded because the order trigger reads it whenever an order moves
	 * into a notifiable status.
	 *
	 * @return void
	 */
	private function record_enabled_at(): void {
		if ( false === get_option( self::ENABLED_AT_OPTION ) ) {
			add_option( self::ENABLED_AT_OPTION, time(), '', true );
		}
	}
}
