<?php
/**
 * Features query ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\FeatureAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Lists also the features that the Features screen hides, such as those with their setting on another screen.
 */
class FeaturesQuery extends AbstractDomainAbility implements AbilityDefinition {

	use FeatureAbilityTrait;

	private const UPDATABLE_FEATURES = FeatureUpdate::UPDATABLE_FEATURES;

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public static function get_name(): string {
		return 'woocommerce/features-query';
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
			'label'               => __( 'Query features', 'woocommerce' ),
			'description'         => __(
				'List the optional WooCommerce features, such as high-performance order storage (custom_order_tables) or order attribution, with whether each is on and which active plugins are incompatible with it. Change an updatable feature with woocommerce/feature-update.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'include' => array(
						'type'        => 'array',
						'description' => __( 'Return only these feature IDs, up to 50. An empty list applies no filter.', 'woocommerce' ),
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
					'features' => array(
						'type'  => 'array',
						'items' => self::get_feature_output_schema(),
					),
					'total'    => array(
						'type'        => 'integer',
						'description' => __( 'Number of features returned.', 'woocommerce' ),
					),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_read_features' ),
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
	 * List the features.
	 *
	 * @param array $input Ability input.
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function execute( array $input ): array {
		$features = self::get_current_features();
		$include  = $input['include'] ?? array();
		if ( array() !== $include ) {
			$features = array_intersect_key( $features, array_flip( $include ) );
		}

		$items = array();
		foreach ( $features as $id => $feature ) {
			$items[] = self::prepare_feature( (string) $id, $feature );
		}

		return array(
			'features' => $items,
			'total'    => count( $items ),
		);
	}

	/**
	 * Check the same permission as reading settings through the REST API.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_read_features(): bool {
		return (bool) wc_rest_check_manager_permissions( 'settings', 'read' );
	}
}
