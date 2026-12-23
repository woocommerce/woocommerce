<?php
/**
 * Tax class create ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\TaxClassAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a tax class. The class is an object as WC_Tax::get_tax_rate_classes() returns it.
 */
class TaxClassCreate extends ActionableAbility {

	use DomainAbilityHelpers;
	use TaxClassAbilityTrait;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/tax-class-create';

	/**
	 * Slugs that already have a meaning: the standard rates, the class of the parent product
	 * on a variation, and the class of the cart items in the shipping tax setting.
	 */
	private const RESERVED_SLUGS = array( 'standard', 'parent', 'inherit' );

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
			'description'         => __( 'Add a tax class. It has no rates until you add them with tax-rate-create.', 'woocommerce' ),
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
	 * Resource being changed.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public function get_resource(): string {
		return ExtensibleAbilitiesResource::TAX_CLASS;
	}

	/**
	 * A new tax class, without an ID until it is saved.
	 *
	 * @param array $input Ability input.
	 * @return \stdClass
	 */
	protected function load( array $input ) {
		unset( $input );

		return (object) array(
			'tax_rate_class_id' => 0,
			'name'              => '',
			'slug'              => '',
		);
	}

	/**
	 * Set the name and its slug, unless WooCommerce uses the slug itself.
	 *
	 * @param \stdClass $subject New tax class.
	 * @param array     $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		$subject->name = sanitize_text_field( $input['name'] );
		$subject->slug = sanitize_title( $subject->name );

		// Products and imports can set a class by name, so a class named like the built-in one would take its products.
		$reserved = array_merge( self::RESERVED_SLUGS, array( sanitize_title( __( 'Standard rate', 'woocommerce' ) ) ) );
		if ( in_array( $subject->slug, $reserved, true ) ) {
			return new \WP_Error(
				'woocommerce_tax_class_name_reserved',
				/* translators: %s: tax class name. */
				sprintf( __( 'WooCommerce uses the name %s itself, so a tax class cannot have it.', 'woocommerce' ), $subject->name ),
				array( 'status' => 400 )
			);
		}

		return null;
	}

	/**
	 * Create the class, then give the object its stored values, so the after-save callbacks get the ID.
	 *
	 * @param \stdClass $subject New tax class.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$created = \WC_Tax::create_tax_class( $subject->name, $subject->slug );
		if ( is_wp_error( $created ) ) {
			return self::get_create_error( $created );
		}

		// WC_Tax also reports success when the insert failed, so only a stored class counts.
		// wp_list_filter() compares loosely and would take the class 07 for 7.
		$stored = array_column( \WC_Tax::get_tax_rate_classes(), null, 'slug' )[ $created['slug'] ] ?? null;
		if ( ! $stored ) {
			return new \WP_Error( 'woocommerce_tax_class_create_failed', __( 'The tax class could not be saved.', 'woocommerce' ), array( 'status' => 500 ) );
		}
		foreach ( get_object_vars( $stored ) as $field => $value ) {
			$subject->$field = $value;
		}

		return null;
	}

	/**
	 * Return the class as stored after the save, which an after-save callback may have changed.
	 *
	 * @param \stdClass $subject Created tax class.
	 * @return array|\WP_Error
	 */
	protected function prepare_response( $subject ) {
		$stored = current( wp_list_filter( \WC_Tax::get_tax_rate_classes(), array( 'tax_rate_class_id' => $subject->tax_rate_class_id ) ) );
		if ( ! $stored ) {
			return new \WP_Error( 'woocommerce_tax_class_not_read_back', __( 'The tax class was saved but could not be read back.', 'woocommerce' ), array( 'status' => 500 ) );
		}
		$tax_class = self::format_class( $stored );

		return is_wp_error( $tax_class ) ? $tax_class : array( 'class' => $tax_class );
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
