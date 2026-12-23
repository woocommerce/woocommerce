<?php
/**
 * Shipping zone delete ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ShippingZoneAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes a shipping zone with its methods. Validators of the shipping zone and shipping method resources can refuse
 * the delete, and their after-save callbacks get the deleted zone and methods.
 */
class ShippingZoneDelete extends ActionableAbility {

	use DomainAbilityHelpers;
	use ShippingZoneAbilityTrait;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/shipping-zone-delete';

	/**
	 * The zone as formatted before the delete, which removes its methods and their settings.
	 *
	 * @var array
	 */
	private array $removed = array();

	/**
	 * The zone and its methods, each with its resource.
	 *
	 * @var array<int, array{0: object, 1: string}>
	 */
	private array $deleting = array();

	/**
	 * What save() deleted. The zone is a copy, because WC_Data::delete() clears the ID.
	 *
	 * @var array<int, array{0: object, 1: string}>
	 */
	private array $deleted = array();

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Delete shipping zone', 'woocommerce' ),
			'description'         => __( 'Permanently delete a shipping zone and all its methods. Get the id from shipping-zones-query. Customers in its regions then get the next zone that matches their address, or the "Locations not covered by your other zones" zone. Returns the deleted zone with its regions and methods.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => self::get_entity_output_schema( 'zone', self::get_zone_output_schema() ),
			'permission_callback' => array( __CLASS__, 'can_delete_shipping' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * The resource the ability changes.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return ExtensibleAbilitiesResource::SHIPPING_ZONE;
	}

	/**
	 * A delete writes no extension fields.
	 *
	 * @return bool
	 */
	protected function writes_extension_fields(): bool {
		return false;
	}

	/**
	 * Find the zone. The "Locations not covered by your other zones" zone cannot be deleted.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Shipping_Zone|\WP_Error
	 */
	protected function load( array $input ) {
		$this->removed  = array();
		$this->deleting = array();
		$this->deleted  = array();

		$disabled = self::get_shipping_disabled_error( __( 'Shipping is turned off, so shipping zones cannot be deleted.', 'woocommerce' ) );
		if ( null !== $disabled ) {
			return $disabled;
		}

		return self::get_changeable_zone_or_error(
			$input['id'],
			__( 'The "Locations not covered by your other zones" zone cannot be deleted. It applies to every address no other zone matches.', 'woocommerce' )
		);
	}

	/**
	 * Format the zone while its methods and their settings can still be read. Nothing changes in memory.
	 *
	 * @param \WC_Shipping_Zone $subject Zone to delete.
	 * @param array             $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		unset( $input );

		$formatted = self::format_zone_for_response( $subject );
		if ( is_wp_error( $formatted ) ) {
			return $formatted;
		}

		$this->removed  = $formatted;
		$this->deleting = array( array( $subject, ExtensibleAbilitiesResource::SHIPPING_ZONE ) );
		foreach ( $subject->get_shipping_methods() as $method ) {
			$this->deleting[] = array( $method, ExtensibleAbilitiesResource::SHIPPING_METHOD );
		}

		return null;
	}

	/**
	 * Delete the zone with its methods, and fail when it is still there afterwards. The deleted objects are
	 * recorded first, so a rollback cleans their caches also when the delete hook throws.
	 *
	 * @param \WC_Shipping_Zone $subject Zone to delete.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$removed          = clone $subject;
		$this->deleted    = $this->deleting;
		$this->deleted[0] = array( $removed, ExtensibleAbilitiesResource::SHIPPING_ZONE );
		$subject->delete();

		if ( ! is_wp_error( self::get_zone_or_error( $removed->get_id() ) ) ) {
			return new \WP_Error( 'woocommerce_ability_shipping_zone_delete_failed', __( 'The shipping zone could not be deleted.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		return null;
	}

	/**
	 * The zone and its methods, for the validators.
	 *
	 * @return array<int, array{0: object, 1: string}>
	 */
	protected function get_objects_to_delete(): array {
		return $this->deleting;
	}

	/**
	 * The zone and the methods save() deleted, for the save callbacks.
	 *
	 * @return array<int, array{0: object, 1: string}>
	 */
	protected function get_deleted_objects(): array {
		return $this->deleted;
	}

	/**
	 * Report the zone as it was before the delete.
	 *
	 * @param \WC_Shipping_Zone $subject Deleted zone.
	 * @return array
	 */
	protected function prepare_response( $subject ): array {
		unset( $subject );

		return array( 'zone' => $this->removed );
	}
}
