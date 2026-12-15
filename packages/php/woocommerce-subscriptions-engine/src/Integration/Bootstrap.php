<?php
/**
 * Bootstrap - wires the engine's integration layer into WordPress.
 *
 * The engine is bundled rather than independently activated, so it cannot rely
 * on a plugin activation hook to install its schema. Instead it performs a
 * version-gated install check on boot: cheap in the common case (a single
 * option read) and self-healing if the tables are missing or behind.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Integration
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Integration;

use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractEvents;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Rest\ContractsController;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Dispatch\DueDispatcher;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership\ContractCapabilities;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Rest\PlansController;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;

defined( 'ABSPATH' ) || exit;

/**
 * Integration-layer bootstrap.
 */
final class Bootstrap {

	/**
	 * Whether hooks have already been registered, to keep init idempotent when
	 * more than one consumer boots the engine in the same request.
	 *
	 * @var bool
	 */
	private static $initialized = false;

	/**
	 * Register the engine's WordPress hooks.
	 */
	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}

		self::$initialized = true;

		ContractCapabilities::register_hooks();
		add_action( ContractEvents::REFRESH_HOOK, array( ContractEvents::class, 'process_refresh' ), 10, 3 );
		PlansController::register_hooks();
		ContractsController::register_hooks();
		( new DueDispatcher() )->register_hooks();
		( new DueDispatcher( true ) )->register_hooks();
		add_action( DueDispatcher::EVENT_HOOK, array( ContractEvents::class, 'resume' ), 20 );

		// Deferred boot work, each on the moment it needs: the schema install reads options
		// and runs dbDelta, so it waits for `init`; the recurring-scan check waits for
		// `wp_loaded`, when Action Scheduler is up and consumers registering on `init` have
		// registered their due handlers (one registered later schedules the scan itself).
		// Run immediately when a consumer boots the engine after a hook already fired.
		if ( did_action( 'init' ) ) {
			SchemaInstaller::maybe_install();
		} else {
			add_action( 'init', array( SchemaInstaller::class, 'maybe_install' ) );
		}

		if ( did_action( 'wp_loaded' ) ) {
			DueDispatcher::ensure_scheduled();
		} else {
			add_action( 'wp_loaded', array( DueDispatcher::class, 'ensure_scheduled' ) );
		}
	}
}
