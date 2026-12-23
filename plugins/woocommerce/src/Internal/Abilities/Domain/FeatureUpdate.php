<?php
/**
 * Feature update ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\FeatureAbilityTrait;
use Automattic\WooCommerce\Internal\Features\FeaturesController;

defined( 'ABSPATH' ) || exit;

/**
 * Turns on or off only the features that a single option switches, without a data migration.
 */
class FeatureUpdate extends AbstractDomainAbility implements AbilityDefinition {

	use FeatureAbilityTrait;

	/**
	 * Feature definitions do not tell which features migrate data, email customers or share data, so each feature is
	 * added here after a review. Never add custom_order_tables: it changes where orders are stored.
	 */
	public const UPDATABLE_FEATURES = array(
		'blueprint',
		'cost_of_goods_sold',
		'order_attribution',
		'order_withdrawal',
		'rate_limit_checkout',
	);

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public static function get_name(): string {
		return 'woocommerce/feature-update';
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
			'label'               => __( 'Update feature', 'woocommerce' ),
			'description'         => __(
				'Turn an optional WooCommerce feature on or off for the whole store, so confirm the change with the merchant first. Changes only the features that woocommerce/features-query returns as updatable. Cannot switch the order storage.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'id'      => array(
						'type'        => 'string',
						'description' => __( 'Feature ID, such as order_attribution.', 'woocommerce' ),
						'minLength'   => 1,
					),
					'enabled' => array(
						'type'        => 'boolean',
						'description' => __( 'True to turn the feature on, false to turn it off.', 'woocommerce' ),
					),
				),
				'required'             => array( 'id', 'enabled' ),
				'additionalProperties' => false,
			),
			'output_schema'       => self::get_entity_output_schema( 'feature', self::get_feature_output_schema() ),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_update_features' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				// Not idempotent: the Abilities API run endpoint demands DELETE for destructive idempotent abilities.
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * Turn the feature on or off. The response has the stored state, which a plugin can keep different from the request.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 *
	 * @since 11.5.0
	 */
	public static function execute( array $input ) {
		$id      = $input['id'];
		$enabled = $input['enabled'];
		$feature = self::get_current_features()[ $id ] ?? null;

		if ( null === $feature ) {
			return new \WP_Error(
				'woocommerce_ability_feature_not_found',
				/* translators: %s: feature ID. */
				sprintf( __( 'There is no feature %s.', 'woocommerce' ), $id ),
				array( 'status' => 404 )
			);
		}

		if ( ! in_array( $id, self::UPDATABLE_FEATURES, true ) ) {
			return self::refuse_not_allowed( $id, $feature );
		}

		if ( $enabled !== $feature['is_enabled'] ) {
			$plugins = $enabled ? self::get_incompatible_plugins( $id ) : null;
			if ( $plugins ) {
				return self::refuse_incompatible_plugins( $id, $plugins );
			}

			wc_get_container()->get( FeaturesController::class )->change_feature_enable( $id, $enabled );

			$feature = self::get_current_features()[ $id ];
		}

		return array( 'feature' => self::prepare_feature( $id, $feature ) );
	}

	/**
	 * Check the same permission as changing settings through the REST API.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_update_features(): bool {
		return (bool) wc_rest_check_manager_permissions( 'settings', 'edit' );
	}

	/**
	 * Point to the Features screen only when the merchant can change the feature there.
	 *
	 * @param string $id      Feature ID.
	 * @param array  $feature Feature definition.
	 * @return \WP_Error
	 */
	private static function refuse_not_allowed( string $id, array $feature ): \WP_Error {
		/* translators: %s: feature ID. */
		$message = sprintf( __( 'The feature %s cannot be changed with this ability. Nothing was changed.', 'woocommerce' ), $id );
		if ( empty( $feature['disable_ui'] ) ) {
			$message .= ' ' . self::get_features_screen_hint();
		}

		return new \WP_Error( 'woocommerce_ability_feature_not_allowed', $message, array( 'status' => 403 ) );
	}

	/**
	 * The Features screen only warns about these plugins, but an agent may not pass a warning on to the merchant.
	 *
	 * @param string   $id      Feature ID.
	 * @param string[] $plugins Names of the incompatible plugins.
	 * @return \WP_Error
	 */
	private static function refuse_incompatible_plugins( string $id, array $plugins ): \WP_Error {
		$message = sprintf(
			/* translators: 1: feature ID, 2: comma-separated plugin names. */
			__( 'The feature %1$s was not turned on, because these active plugins are incompatible with it: %2$s.', 'woocommerce' ),
			$id,
			implode( ', ', $plugins )
		);

		return new \WP_Error(
			'woocommerce_ability_feature_incompatible_plugins',
			$message . ' ' . self::get_features_screen_hint(),
			array( 'status' => 409 )
		);
	}

	/**
	 * Tell the caller where the merchant can make a refused change.
	 *
	 * @return string
	 */
	private static function get_features_screen_hint(): string {
		return sprintf(
			/* translators: %s: URL of the Features screen. */
			__( 'The merchant can review and change it at %s.', 'woocommerce' ),
			wc_get_container()->get( FeaturesController::class )->get_features_page_url()
		);
	}
}
