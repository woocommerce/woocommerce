<?php
/**
 * Product attribute write helpers.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;

defined( 'ABSPATH' ) || exit;

/**
 * Saves the attribute of the product attribute create and update abilities, which extend ActionableAbility.
 * The attribute is the object wc_get_attribute() returns, with the `pa_` taxonomy as slug.
 */
trait ProductAttributeWriteTrait {

	/**
	 * Whether the input changed an attribute field, so save() writes the attribute.
	 *
	 * @var bool
	 */
	private bool $changed_by_input = false;

	/**
	 * Resource being changed.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return ExtensibleAbilitiesResource::PRODUCT_ATTRIBUTE;
	}

	/**
	 * Set checked attribute fields on the attribute in memory, so validators see the change and save() writes it.
	 *
	 * @param \stdClass                                                                                  $attribute Attribute.
	 * @param array{name?: string, slug?: string, type?: string, order_by?: string, has_archives?: bool} $fields    Checked fields, with the slug as `pa_` taxonomy.
	 */
	private function stage_attribute_fields( \stdClass $attribute, array $fields ): void {
		$this->changed_by_input = ! empty( $fields );
		foreach ( $fields as $field => $value ) {
			$attribute->$field = $value;
		}
	}

	/**
	 * The attribute as stored after the save, which an after-save callback may have changed.
	 *
	 * @param \stdClass $subject Saved attribute.
	 * @return \stdClass|\WP_Error
	 */
	private function read_back_attribute( \stdClass $subject ) {
		return wc_get_attribute( $subject->id ) ?? ExtensibleAbilitiesRuntime::saved_write_error(
			new \WP_Error( 'woocommerce_ability_product_attribute_not_read_back', __( 'The attribute was saved but could not be read back.', 'woocommerce' ), array( 'status' => 500 ) ),
			ExtensibleAbilitiesResource::PRODUCT_ATTRIBUTE,
			$subject->id
		);
	}

	/**
	 * Create the attribute, or write the whole attribute when the input or a field's `stage_callback` changed it,
	 * then give the object its stored values, so the after-save callbacks get the ID and the final slug.
	 *
	 * @param \stdClass $subject Attribute.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$creating = 0 === $subject->id;
		if ( ! $creating && ! $this->changed_by_input && ! $this->has_staged_fields( $subject ) ) {
			// Nothing changed the attribute, so only the after-save callbacks write.
			return null;
		}

		// wc_create_attribute() saves a type that no active plugin registers as select, which drops the display it chose.
		if ( ! $creating && ! array_key_exists( $subject->type, wc_get_attribute_types() ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_attribute_type_unavailable',
				/* translators: %s: attribute type, such as color. */
				sprintf( __( 'The attribute has the type "%s", which no active plugin provides. Saving it would change the type to select, and products would lose the way that type shows the terms.', 'woocommerce' ), $subject->type ),
				array( 'status' => 409 )
			);
		}

		$args = array(
			'name'         => $subject->name,
			'slug'         => wc_attribute_taxonomy_slug( $subject->slug ),
			'type'         => $subject->type,
			'order_by'     => $subject->order_by,
			'has_archives' => $subject->has_archives,
		);
		// Core unslashes its arguments, which would drop backslashes from the name.
		$args = wp_slash( $args );
		$id   = $creating ? wc_create_attribute( $args ) : wc_update_attribute( $subject->id, $args );
		if ( is_wp_error( $id ) ) {
			return $creating
				? new \WP_Error( 'woocommerce_ability_product_attribute_create_failed', $id->get_error_message(), $id->get_error_data() )
				: new \WP_Error( 'woocommerce_ability_product_attribute_update_failed', $id->get_error_message(), $id->get_error_data() );
		}
		if ( 0 === $id ) {
			return new \WP_Error( 'woocommerce_ability_product_attribute_create_failed', __( 'The attribute could not be saved.', 'woocommerce' ), array( 'status' => 500 ) );
		}
		$subject->id = (int) $id;

		$stored = wc_get_attribute( $subject->id );
		if ( ! $stored ) {
			return new \WP_Error( 'woocommerce_ability_product_attribute_not_read_back', __( 'The attribute was saved but could not be read back.', 'woocommerce' ), array( 'status' => 500 ) );
		}
		foreach ( get_object_vars( $stored ) as $field => $value ) {
			$subject->$field = $value;
		}

		return null;
	}
}
