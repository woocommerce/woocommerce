<?php
/**
 * Tax class ability trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and describes tax classes for the tax class abilities.
 */
trait TaxClassAbilityTrait {

	/**
	 * Get every tax class. The standard class has no row in the classes table, so it is added first.
	 *
	 * @return array<int, array{slug: string, name: string}>
	 */
	private static function get_classes(): array {
		$standard = array(
			'slug' => 'standard',
			'name' => __( 'Standard rate', 'woocommerce' ),
		);

		return array_merge( array( $standard ), array_map( array( self::class, 'format_class' ), \WC_Tax::get_tax_rate_classes() ) );
	}

	/**
	 * Get a stored tax class by its exact slug. WC_Tax::get_tax_class_by() compares loosely and would take the class 07 for 7.
	 *
	 * @param string $slug Tax class slug.
	 * @return \stdClass|null
	 */
	private static function get_stored_class( string $slug ): ?\stdClass {
		return array_column( \WC_Tax::get_tax_rate_classes(), null, 'slug' )[ $slug ] ?? null;
	}

	/**
	 * Format a stored tax class for a response.
	 *
	 * @param \stdClass $tax_class Tax class from WC_Tax::get_tax_rate_classes().
	 * @return array{slug: string, name: string}
	 */
	private static function format_class( \stdClass $tax_class ): array {
		return array(
			'slug' => (string) $tax_class->slug,
			'name' => (string) $tax_class->name,
		);
	}

	/**
	 * Get the schema of a tax class in a response.
	 *
	 * @return array
	 */
	private static function get_class_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'slug' => array(
					'type'        => 'string',
					'description' => __( 'Send as class to the tax rate abilities.', 'woocommerce' ),
				),
				'name' => array( 'type' => 'string' ),
			),
			'additionalProperties' => false,
		);
	}
}
