<?php
/**
 * Shipping method write helpers.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the zone and the checked changes of the shipping method create and update abilities, which extend ActionableAbility.
 */
trait ShippingMethodWriteTrait {

	use ShippingZoneAbilityTrait;

	/**
	 * Zone of the method.
	 *
	 * @var \WC_Shipping_Zone
	 */
	private \WC_Shipping_Zone $zone;

	/**
	 * The method changes that change() checked and save() writes.
	 *
	 * @var array{enabled?: bool, order?: int, settings?: array}
	 */
	private array $method_changes = array();

	/**
	 * Resource being changed.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'shipping_method';
	}

	/**
	 * Keep the checked changes for save(), and set them on the method in memory, so validators see them.
	 * Only Core methods take settings, since an extension keeps its own in fields.
	 *
	 * @param \WC_Shipping_Method $method Method.
	 * @param array               $input  Ability input with optional `enabled`, `order` and `settings`.
	 * @return null|\WP_Error
	 */
	private function stage_method_changes( \WC_Shipping_Method $method, array $input ): ?\WP_Error {
		if ( isset( $input['settings'] ) && ! self::is_core_method( $method ) ) {
			return self::get_unsupported_settings_error( $method->id );
		}

		$changes = self::prepare_method_changes( $method, $input );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}

		$this->method_changes = $changes;
		return null;
	}
}
