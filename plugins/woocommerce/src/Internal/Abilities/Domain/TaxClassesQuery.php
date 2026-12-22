<?php
/**
 * Tax classes query ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\TaxClassAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the ability that lists tax classes. A store has few of them, so there is no paging.
 */
class TaxClassesQuery extends AbstractDomainAbility implements AbilityDefinition {

	use TaxClassAbilityTrait;

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public static function get_name(): string {
		return 'woocommerce/tax-classes-query';
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Query tax classes', 'woocommerce' ),
			'description'         => __( 'List the tax classes of the store, including the standard class. Use tax-rates-query for the rates in a class.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'include' => array(
						'type'        => 'array',
						'description' => __( 'Return only these tax class slugs, up to 50. An empty list applies no filter.', 'woocommerce' ),
						'maxItems'    => 50,
						'items'       => array(
							'type'      => 'string',
							'minLength' => 1,
						),
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'classes' => array(
						'type'  => 'array',
						'items' => self::get_class_output_schema(),
					),
					'total'   => array(
						'type'        => 'integer',
						'description' => __( 'Number of returned tax classes.', 'woocommerce' ),
					),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_query_tax_classes' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * List tax classes.
	 *
	 * @param array $input Ability input.
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function execute( array $input ): array {
		$classes = self::get_classes();
		$include = $input['include'] ?? array();
		if ( $include ) {
			$classes = array_values(
				array_filter(
					$classes,
					static fn ( array $tax_class ): bool => in_array( $tax_class['slug'], $include, true )
				)
			);
		}

		return array(
			'classes' => $classes,
			'total'   => count( $classes ),
		);
	}

	/**
	 * Check tax settings read access, as the REST tax classes endpoint does.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_query_tax_classes(): bool {
		return (bool) wc_rest_check_manager_permissions( 'settings', 'read' );
	}
}
