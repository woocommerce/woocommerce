<?php
/**
 * Tax classes query ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\TaxClassAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;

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
			'description'         => __( 'List tax classes, including standard. Use tax-rates-query for their rates.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'include' => array(
						'type'        => 'array',
						'description' => __( 'Up to 50 slugs. Empty applies no filter.', 'woocommerce' ),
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
	 * @return array|\WP_Error
	 *
	 * @since 11.5.0
	 */
	public static function execute( array $input ) {
		$classes = self::get_classes();
		$include = array_map( array( \WC_Tax::class, 'resolve_tax_class' ), $input['include'] ?? array() );
		if ( $include ) {
			$classes = array_values(
				array_filter(
					$classes,
					static fn ( \stdClass $tax_class ): bool => in_array( $tax_class->slug, $include, true )
				)
			);
		}

		ExtensibleAbilitiesRuntime::prime(
			ExtensibleAbilitiesResource::TAX_CLASS,
			array_filter( $classes, static fn ( \stdClass $tax_class ): bool => (int) $tax_class->tax_rate_class_id > 0 )
		);
		$formatted = array();
		foreach ( $classes as $tax_class ) {
			$data = self::format_class( $tax_class );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$formatted[] = $data;
		}

		return array(
			'classes' => $formatted,
			'total'   => count( $formatted ),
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
