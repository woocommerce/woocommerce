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
		$classes = array(
			array(
				'slug' => 'standard',
				'name' => __( 'Standard rate', 'woocommerce' ),
			),
		);
		foreach ( \WC_Tax::get_tax_rate_classes() as $tax_class ) {
			$classes[] = array(
				'slug' => (string) $tax_class->slug,
				'name' => (string) $tax_class->name,
			);
		}

		return $classes;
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
					'description' => __( 'Slug to send as class to the tax rate abilities.', 'woocommerce' ),
				),
				'name' => array( 'type' => 'string' ),
			),
			'additionalProperties' => false,
		);
	}
}
