<?php
/**
 * Tax class ability trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and describes tax classes for the tax class abilities.
 */
trait TaxClassAbilityTrait {

	/**
	 * Get every tax class. The standard class has no row in the classes table, so it is added first, with the ID 0.
	 *
	 * @return \stdClass[]
	 */
	private static function get_classes(): array {
		$standard = (object) array(
			'tax_rate_class_id' => 0,
			'name'              => __( 'Standard rate', 'woocommerce' ),
			'slug'              => 'standard',
		);

		return array_merge( array( $standard ), \WC_Tax::get_tax_rate_classes() );
	}

	/**
	 * Format a tax class for a response, with its extension fields when it is stored.
	 *
	 * @param \stdClass $tax_class Tax class from get_classes().
	 * @return array|\WP_Error The error of an extension field that failed.
	 */
	private static function format_class( \stdClass $tax_class ) {
		$output = array(
			'slug' => (string) $tax_class->slug,
			'name' => (string) $tax_class->name,
		);

		return 0 === (int) $tax_class->tax_rate_class_id
			? $output
			: ExtensibleAbilitiesRuntime::add_fields_to_object( $output, ExtensibleAbilitiesResource::TAX_CLASS, $tax_class );
	}

	/**
	 * Get the schema of a tax class in a response.
	 *
	 * @return array
	 */
	private static function get_class_output_schema(): array {
		return ExtensibleAbilitiesRuntime::add_fields_schema(
			array(
				'type'                 => 'object',
				'properties'           => array(
					'slug' => array(
						'type'        => 'string',
						'description' => __( 'Send as class to the tax rate abilities.', 'woocommerce' ),
					),
					'name' => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
			),
			ExtensibleAbilitiesResource::TAX_CLASS
		);
	}
}
