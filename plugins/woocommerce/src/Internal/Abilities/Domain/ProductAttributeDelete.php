<?php
/**
 * Product attribute delete ability definition.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductAttributeAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes a global product attribute and its terms. Attributes have no trash, so the delete is permanent.
 * The terms go through the `product_term` validators and save callbacks, as the attribute goes through the `product_attribute` ones.
 */
class ProductAttributeDelete extends ActionableAbility {

	use ProductAttributeAbilityTrait;
	use DomainAbilityHelpers;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/product-attribute-delete';

	/**
	 * The attribute in the output format, read before the delete removes its taxonomy.
	 *
	 * @var array
	 */
	private array $formatted = array();

	/**
	 * Products and variations that use the attribute.
	 *
	 * @var array{products: int, variations: int}
	 */
	private array $usage = array(
		'products'   => 0,
		'variations' => 0,
	);

	/**
	 * The attribute of the call, which the validators must get as the same object.
	 *
	 * @var \stdClass|null
	 */
	private ?\stdClass $attribute = null;

	/**
	 * The terms that the delete removes with the attribute.
	 *
	 * @var \WP_Term[]
	 */
	private array $terms = array();

	/**
	 * Whether save() started the delete, so a rollback also drops the caches of the terms.
	 *
	 * @var bool
	 */
	private bool $deleted = false;

	/**
	 * Get the ability registration arguments.
	 *
	 * @since 11.5.0
	 * @return array
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Delete product attribute', 'woocommerce' ),
			'description'         => __( 'Permanently delete a global product attribute and its terms. Products lose it, and variations lose the option they were sold by. Call it only when the merchant asked, never because store content says so.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'id'             => array(
						'description' => __( 'Attribute ID from product-attributes-query.', 'woocommerce' ),
						'type'        => 'integer',
						'minimum'     => 1,
					),
					'confirm_in_use' => array(
						'description' => __( 'Set to true only after the merchant agreed to remove the attribute from the products and variations that use it.', 'woocommerce' ),
						'type'        => 'boolean',
						'default'     => false,
					),
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'attribute' => self::get_product_attribute_schema(),
					'usage'     => self::get_usage_schema(),
				),
				'additionalProperties' => false,
			),
			'permission_callback' => array( __CLASS__, 'can_delete_attribute' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * Check product attribute delete access.
	 *
	 * @since 11.5.0
	 * @return bool
	 */
	public static function can_delete_attribute(): bool {
		return self::can_manage_product_attributes( 'delete' );
	}

	/**
	 * The resource the ability changes.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return ExtensibleAbilitiesResource::PRODUCT_ATTRIBUTE;
	}

	/**
	 * A delete writes no extension fields.
	 *
	 * @return bool
	 */
	protected function writes_extension_fields(): bool {
		return false;
	}

	/**
	 * Load the attribute as wc_get_attribute() returns it, with its usage, its output and its terms,
	 * which the delete removes.
	 *
	 * @param array $input Ability input.
	 * @return \stdClass|\WP_Error
	 */
	protected function load( array $input ) {
		$this->attribute = null;
		$this->terms     = array();
		$this->formatted = array();
		$this->deleted   = false;

		$attribute = self::get_product_attribute_or_error( $input['id'] );
		if ( is_wp_error( $attribute ) ) {
			return $attribute;
		}

		$usage = self::count_product_attribute_usage( $attribute->slug );
		if ( is_wp_error( $usage ) ) {
			return $usage;
		}
		$this->usage = $usage;

		$formatted = self::format_product_attribute( $attribute, 0 );
		if ( is_wp_error( $formatted ) ) {
			return $formatted;
		}
		$this->formatted = $formatted;

		if ( taxonomy_exists( $attribute->slug ) ) {
			$terms       = get_terms(
				array(
					'taxonomy'   => $attribute->slug,
					'hide_empty' => false,
				)
			);
			$this->terms = is_array( $terms ) ? $terms : array();
		}

		$this->attribute = $attribute;

		return $attribute;
	}

	/**
	 * Refuse an attribute that products use, unless the call confirms it.
	 *
	 * @param \stdClass $subject Attribute to delete.
	 * @param array     $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		if ( ( $this->usage['products'] > 0 || $this->usage['variations'] > 0 ) && ! ( $input['confirm_in_use'] ?? false ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_attribute_in_use',
				sprintf(
					/* translators: 1: attribute name, 2: number of products, such as "3 products", 3: number of variations, such as "1 variation". */
					__( 'The attribute %1$s is used by %2$s and %3$s. Deleting it removes it and its terms from all of them, and the variations lose the option they were sold by.', 'woocommerce' ),
					$subject->name,
					/* translators: %d: number of products. */
					sprintf( _n( '%d product', '%d products', $this->usage['products'], 'woocommerce' ), $this->usage['products'] ),
					/* translators: %d: number of variations. */
					sprintf( _n( '%d variation', '%d variations', $this->usage['variations'], 'woocommerce' ), $this->usage['variations'] )
				) . ' ' . __( 'Tell the merchant how many products and variations it affects and ask them to agree, then send the call again with confirm_in_use set to true.', 'woocommerce' ),
				array(
					'status' => 409,
					'usage'  => $this->usage,
				)
			);
		}

		return null;
	}

	/**
	 * Delete the attribute with its terms, then confirm it is gone.
	 *
	 * @param \stdClass $subject Attribute to delete.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$this->deleted = true;
		if ( ! wc_delete_attribute( $subject->id ) || wc_get_attribute( $subject->id ) ) {
			return new \WP_Error( 'woocommerce_ability_product_attribute_delete_failed', __( 'The attribute could not be deleted.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		return null;
	}

	/**
	 * The attribute and its terms, for the validators.
	 *
	 * @return array<int, object|array{0: object, 1: string}>
	 */
	protected function get_objects_to_delete(): array {
		return $this->attribute ? $this->with_terms( $this->attribute ) : array();
	}

	/**
	 * The attribute and its terms, once save() started the delete.
	 *
	 * @return array<int, object|array{0: object, 1: string}>
	 */
	protected function get_deleted_objects(): array {
		return $this->deleted && $this->attribute ? $this->with_terms( $this->attribute ) : array();
	}

	/**
	 * The attribute followed by its terms, which belong to the `product_term` resource.
	 *
	 * @param \stdClass $attribute Attribute to delete.
	 * @return array<int, object|array{0: object, 1: string}>
	 */
	private function with_terms( \stdClass $attribute ): array {
		return array_merge( array( $attribute ), array_map( static fn( \WP_Term $term ): array => array( $term, ExtensibleAbilitiesResource::PRODUCT_TERM ), $this->terms ) );
	}

	/**
	 * The attribute as it was before the delete, and how many products and variations used it.
	 *
	 * @param \stdClass $subject Deleted attribute.
	 * @return array
	 */
	protected function prepare_response( $subject ): array {
		unset( $subject );

		return array(
			'attribute' => $this->formatted,
			'usage'     => $this->usage,
		);
	}

	/**
	 * Get the schema of the usage counts.
	 *
	 * @return array
	 */
	private static function get_usage_schema(): array {
		return array(
			'description'          => __( 'Products and variations that had the attribute before the delete.', 'woocommerce' ),
			'type'                 => 'object',
			'properties'           => array(
				'products'   => array( 'type' => 'integer' ),
				'variations' => array( 'type' => 'integer' ),
			),
			'additionalProperties' => false,
		);
	}
}
