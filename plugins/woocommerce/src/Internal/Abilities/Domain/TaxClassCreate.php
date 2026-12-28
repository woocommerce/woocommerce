<?php
/**
 * Tax class create ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\TaxClassAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the ability that creates a tax class.
 */
class TaxClassCreate extends AbstractDomainAbility implements AbilityDefinition {

	use TaxClassAbilityTrait;

	/**
	 * Slugs that already have a meaning: the standard rates, the class of the parent product
	 * on a variation, and the class of the cart items in the shipping tax setting.
	 */
	private const RESERVED_SLUGS = array( 'standard', 'parent', 'inherit' );

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public static function get_name(): string {
		return 'woocommerce/tax-class-create';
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
			'label'               => __( 'Create tax class', 'woocommerce' ),
			'description'         => __( 'Add a tax class. It has no rates until you add them with tax-rate-create. Products that still have its slug from a deleted class use it right away, and are charged no tax until then.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'name' => array(
						'type'        => 'string',
						'description' => __( 'Up to 200 characters.', 'woocommerce' ),
						'pattern'     => '\S',
						'maxLength'   => 200,
					),
				),
				'required'             => array( 'name' ),
				'additionalProperties' => false,
			),
			'output_schema'       => self::get_entity_output_schema( 'class', self::get_class_output_schema() ),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_create_tax_classes' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * Add the class, unless WooCommerce uses its slug itself.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 *
	 * @since 11.5.0
	 */
	public static function execute( array $input ) {
		$name = sanitize_text_field( $input['name'] );

		// Products and imports can set a class by name, so a class named like the built-in one would take its products.
		$reserved = array_merge( self::RESERVED_SLUGS, array( sanitize_title( __( 'Standard rate', 'woocommerce' ) ) ) );
		if ( in_array( sanitize_title( $name ), $reserved, true ) ) {
			return new \WP_Error(
				'woocommerce_tax_class_name_reserved',
				/* translators: %s: tax class name. */
				sprintf( __( 'WooCommerce uses the name %s itself, so a tax class cannot have it.', 'woocommerce' ), $name ),
				array( 'status' => 400 )
			);
		}

		$created = \WC_Tax::create_tax_class( $name );
		if ( is_wp_error( $created ) ) {
			return self::get_create_error( $created );
		}

		// WC_Tax also reports success when the insert failed, so only a stored class counts.
		$stored = self::get_stored_class( $created['slug'] );
		if ( ! $stored ) {
			return new \WP_Error( 'woocommerce_tax_class_create_failed', __( 'The tax class could not be saved.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		return array( 'class' => self::format_class( $stored ) );
	}

	/**
	 * Get the ability error for a class that WC_Tax refused.
	 *
	 * @param \WP_Error $error Error from WC_Tax.
	 * @return \WP_Error
	 */
	private static function get_create_error( \WP_Error $error ): \WP_Error {
		switch ( $error->get_error_code() ) {
			case 'tax_class_exists':
			case 'tax_class_slug_exists':
				return new \WP_Error( 'woocommerce_tax_class_exists', $error->get_error_message(), array( 'status' => 400 ) );
			case 'tax_class_invalid_name':
			case 'tax_class_slug_invalid':
				return new \WP_Error( 'woocommerce_tax_class_name_invalid', $error->get_error_message(), array( 'status' => 400 ) );
			default:
				return new \WP_Error( 'woocommerce_tax_class_create_failed', $error->get_error_message(), array( 'status' => 500 ) );
		}
	}

	/**
	 * Check tax settings create access, as the REST tax classes endpoint does.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_create_tax_classes(): bool {
		return (bool) wc_rest_check_manager_permissions( 'settings', 'create' );
	}
}
