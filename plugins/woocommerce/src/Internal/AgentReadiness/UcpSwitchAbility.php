<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\AgentReadiness;

use Automattic\WooCommerce\Abilities\AbilityDefinition;

defined( 'ABSPATH' ) || exit;

/**
 * Ability that turns AI shopping (UCP) on or off, for AbilitiesLoader.
 *
 * @since 11.5.0
 */
class UcpSwitchAbility implements AbilityDefinition {

	use ReadinessAbility;

	public const NAME = 'woocommerce/set-ai-shopping';

	/**
	 * Ability name.
	 *
	 * @since 11.5.0
	 *
	 * @return string
	 */
	public static function get_name(): string {
		return self::NAME;
	}

	/**
	 * Registration arguments.
	 *
	 * @since 11.5.0
	 *
	 * @return array<string, mixed>
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Turn AI shopping on or off', 'woocommerce' ),
			'description'         => __( 'Turn "Allow AI assistants to shop your store" on or off. When on, any AI assistant can search the products and build carts through the public UCP endpoints, so confirm with the merchant first. When status is needs_attention, failing_checks names the setup checks to fix; woocommerce/get-agent-readiness has the details.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'enabled' => array(
						'type'        => 'boolean',
						'description' => __( 'Whether AI assistants can shop the store.', 'woocommerce' ),
					),
				),
				'required'             => array( 'enabled' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'enabled'        => array( 'type' => 'boolean' ),
					'status'         => array(
						'type'        => 'string',
						'description' => __( 'active, off, or needs_attention when AI shopping is on but a required setup check fails.', 'woocommerce' ),
						'enum'        => array( UcpSwitch::STATUS_ACTIVE, UcpSwitch::STATUS_OFF, UcpSwitch::STATUS_NEEDS_ATTENTION ),
					),
					'failing_checks' => array(
						'type'        => 'array',
						'description' => __( 'Ids of the required setup checks that fail.', 'woocommerce' ),
						'items'       => array( 'type' => 'string' ),
					),
				),
			),
			'execute_callback'    => array( self::class, 'execute' ),
			'permission_callback' => array( self::class, 'can_manage' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * Turn AI shopping on or off.
	 *
	 * @since 11.5.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function execute( array $input ) {
		$enable = $input['enabled'];
		$result = wc_get_container()->get( UcpSwitch::class )->set_enabled( $enable );
		if ( $result['enabled'] !== $enable ) {
			$message = $enable
				? __( 'AI shopping could not be turned on. Try again.', 'woocommerce' )
				: __( 'AI shopping could not be turned off. Try again.', 'woocommerce' );
			return new \WP_Error( 'woocommerce_ability_ai_shopping_not_changed', $message, array( 'status' => 500 ) );
		}
		return $result;
	}
}
