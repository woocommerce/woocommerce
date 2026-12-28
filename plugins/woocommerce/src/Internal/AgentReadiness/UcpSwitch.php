<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\AgentReadiness;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\Ucp\UcpDiscovery;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Utils as UcpUtils;

defined( 'ABSPATH' ) || exit;

/**
 * Turns UCP on or off from the Agentic commerce settings page, and follows up on every change to the feature.
 * It turns on even while a required setup check fails; it then shows as Needs attention.
 *
 * @since 11.4.0
 */
class UcpSwitch {

	public const STATUS_ACTIVE = 'active';

	public const STATUS_OFF = 'off';

	public const STATUS_NEEDS_ATTENTION = 'needs_attention';

	/**
	 * Features controller.
	 *
	 * @var FeaturesController
	 */
	private FeaturesController $features_controller;

	/**
	 * Store conditions.
	 *
	 * @var StoreConditions
	 */
	private StoreConditions $store_conditions;

	/**
	 * UCP discovery file.
	 *
	 * @var UcpDiscovery
	 */
	private UcpDiscovery $ucp_discovery;

	/**
	 * Initialize dependencies.
	 *
	 * @internal
	 *
	 * @param FeaturesController $features_controller Features controller.
	 * @param StoreConditions    $store_conditions    Store conditions.
	 * @param UcpDiscovery       $ucp_discovery       UCP discovery file.
	 */
	final public function init( FeaturesController $features_controller, StoreConditions $store_conditions, UcpDiscovery $ucp_discovery ): void {
		$this->features_controller = $features_controller;
		$this->store_conditions    = $store_conditions;
		$this->ucp_discovery       = $ucp_discovery;
	}

	/**
	 * Register hooks.
	 *
	 * @internal
	 */
	public function register(): void {
		add_action( FeaturesController::FEATURE_ENABLED_CHANGED_ACTION, array( $this, 'handle_feature_change' ), 10, 2 );
	}

	/**
	 * Follow up on UCP being turned on or off, whichever way: this switch, woocommerce/feature-update or the option itself.
	 *
	 * @internal
	 *
	 * @param string $feature_id Feature being toggled.
	 * @param bool   $is_enabled Whether the feature is now enabled.
	 */
	public function handle_feature_change( $feature_id, $is_enabled = true ): void {
		if ( UcpUtils::FEATURE_ID !== (string) $feature_id ) {
			return;
		}
		// Plain and index.php permalinks are served from the static file. Write it now so the address exists as soon as UCP is on.
		if ( $is_enabled ) {
			$this->ucp_discovery->maybe_sync_file();
		}
	}

	/**
	 * Turn UCP on or off.
	 *
	 * @param bool $enable Whether to turn UCP on.
	 * @return array{enabled:bool,status:string,failing_checks:array<int,string>}
	 */
	public function set_enabled( bool $enable ): array {
		$failing = $this->store_conditions->failing_required();

		if ( UcpUtils::is_enabled() !== $enable ) {
			$this->features_controller->change_feature_enable( UcpUtils::FEATURE_ID, $enable );
			// Checked again: handle_feature_change() has written the file, and the address is only known to load once it is.
			if ( $enable ) {
				$failing = $this->store_conditions->failing_required();
			}
			// Only this switch sends the event; every other change has woocommerce_feature_enabled_changed.
			if ( UcpUtils::is_enabled() === $enable ) {
				\WC_Tracks::record_event( 'agentic_commerce_ucp_toggled', array( 'enabled' => $enable ? 'yes' : 'no' ) );
			}
		}

		return array(
			'enabled'        => UcpUtils::is_enabled(),
			'status'         => $this->status( $failing ),
			'failing_checks' => $failing,
		);
	}

	/**
	 * Active, off, or needs attention when UCP is on but a required check fails.
	 *
	 * @param array<int, string>|null $failing Failing required check ids, or null to run the checks.
	 */
	public function status( ?array $failing = null ): string {
		if ( ! UcpUtils::is_enabled() ) {
			return self::STATUS_OFF;
		}
		$failing = $failing ?? $this->store_conditions->failing_required();
		return empty( $failing ) ? self::STATUS_ACTIVE : self::STATUS_NEEDS_ATTENTION;
	}
}
