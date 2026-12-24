<?php
declare(strict_types=1);

namespace Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions;

use Automattic\WooCommerce\Blocks\BlockTypes\AbstractBlock;
use Automattic\WooCommerce\Blocks\BlockTypes\EnableBlockJsonAssetsTrait;
use Automattic\WooCommerce\Internal\ProductAttributes\VisualAttributeTermMeta;
use WP_Block;

/**
 * Block type for Variation Selector in the Add to Cart + Options block.
 */
class VariationSelectorAttribute extends AbstractBlock {
	use EnableBlockJsonAssetsTrait;

	/**
	 * Block name.
	 *
	 * @var string
	 */
	protected $block_name = 'add-to-cart-with-options-variation-selector-attribute';

	/**
	 * Extra data passed through from server to client for block.
	 *
	 * @param array $attributes  Any attributes that currently are available from the block.
	 *                           Note, this will be empty in the editor context when the block is
	 *                           not in the post content on editor load.
	 * @return void
	 */
	protected function enqueue_data( array $attributes = array() ): void {
		parent::enqueue_data( $attributes );

		if ( is_admin() ) {
			$this->asset_data_registry->add(
				'experimentalVisualAttributes',
				array_key_exists( 'wc-visual', wc_get_attribute_types() )
			);
		}
	}

	/**
	 * Render the block.
	 *
	 * @param array    $attributes Block attributes.
	 * @param string   $content Block content.
	 * @param WP_Block $block Block instance.
	 * @return string Rendered block output.
	 */
	protected function render( $attributes, $content, $block ) {
		global $product;

		if ( ! $product instanceof \WC_Product_Variable ) {
			return '';
		}

		$inner_blocks = $block->parsed_block['innerBlocks'] ?? array();

		if ( empty( $inner_blocks ) ) {
			return '';
		}

		$product_attributes = $product->get_variation_attributes();
		$variation_maps     = $this->get_variation_attribute_maps( $product->get_available_variations( 'objects' ) );

		$available_values_by_attribute = $this->get_available_variation_values_by_attribute_slug( $variation_maps );

		// Build the terms of every row before choosing any starting value, so the
		// starting values can be resolved across all rows together.
		$rows = array();
		foreach ( $product_attributes as $product_attribute_name => $product_attribute_terms ) {
			$attribute_slug = wc_variation_attribute_name( $product_attribute_name );
			$rows[]         = array(
				'name'  => $product_attribute_name,
				'slug'  => $attribute_slug,
				'terms' => $this->get_filtered_attribute_terms(
					$product_attribute_name,
					$product_attribute_terms,
					$available_values_by_attribute[ $attribute_slug ] ?? array()
				),
			);
		}

		$selected_values = $this->get_initial_selected_values( $rows, $variation_maps );

		$content = '';
		foreach ( $rows as $row ) {
			$selected_value = $selected_values[ $row['slug'] ];

			// The terms carry the product default in `isSelected` so the resolver
			// above can read it. Replace it with the value that was actually kept
			// before the terms reach the block context, so inner blocks never see
			// a selection the shopper does not have.
			$row['terms'] = $this->mark_selected_term( $row['terms'], $selected_value );

			$content .= $this->render_attribute_row( $row, $selected_value, $inner_blocks, $attributes );
		}

		return $content;
	}

	/**
	 * Get attribute row HTML.
	 *
	 * @param array       $row Row with its attribute name, slug and filtered terms.
	 * @param string|null $default_selected Starting value for this row, or null when none is selected.
	 * @param array       $inner_blocks Parsed inner blocks of the template block.
	 * @param array       $attributes Template block attributes (displayStyle, autoselect, etc.).
	 * @return string Row HTML
	 */
	private function render_attribute_row( array $row, ?string $default_selected, array $inner_blocks, array $attributes ): string {
		$attribute_terms = $row['terms'];

		if ( empty( $attribute_terms ) ) {
			return '';
		}

		$attribute_name  = $row['name'];
		$attribute_slug  = $row['slug'];
		$variation_items = $this->build_variation_selectable_items( $attribute_name, $attribute_slug, $attribute_terms, $default_selected );
		$attribute_label = wc_attribute_label( $attribute_name );
		$attribute_id    = 'wc_product_attribute_' . uniqid();
		$context         = array(
			'woocommerce/attributeId'     => $attribute_id,
			'woocommerce/attributeName'   => $attribute_name,
			'woocommerce/attributeTerms'  => $attribute_terms,
			'woocommerce/selectableItems' => array(
				'items'          => $variation_items,
				'selectionMode'  => 'single',
				'storeNamespace' => 'woocommerce/add-to-cart-with-options',
				'groupLabel'     => $attribute_label,
			),
		);

		$inner_html = '';

		foreach ( $inner_blocks as $inner_block ) {
			$inner_block = $this->replace_legacy_attribute_options_block( $inner_block, $attributes );
			$inner_html .= ( new WP_Block( $inner_block, $context ) )->render();
		}

		$interactive_context = array(
			'name'                      => $attribute_label,
			'variationAttributeOptions' => $variation_items,
			'selectedValue'             => $default_selected,
			'autoselect'                => $attributes['autoselect'] ?? false,
			'disabledAttributesAction'  => $attributes['disabledAttributesAction'] ?? 'disable',
		);

		$interactive_attributes = array(
			'role'                => 'listitem',
			'data-wp-interactive' => 'woocommerce/add-to-cart-with-options',
			'data-wp-init'        => 'callbacks.setDefaultSelectedAttribute',
		);

		// Hidden input for legacy form POST submissions (page refresh). Chips and
		// dropdown UI elements do not include name="attribute_*" fields.
		$hidden_attribute_input = sprintf(
			'<input type="hidden" name="%1$s" value="%2$s" data-wp-bind--value="context.selectedValue" />',
			esc_attr( $attribute_slug ),
			esc_attr( $default_selected ?? '' )
		);

		return sprintf(
			'<div %s %s>%s%s</div>',
			get_block_wrapper_attributes( $interactive_attributes ),
			wp_interactivity_data_wp_context( $interactive_context ),
			$inner_html,
			$hidden_attribute_input
		);
	}

	/**
	 * Replace legacy Attribute Options block and apply its settings to the parent attributes.
	 *
	 * @param array $inner_block  The inner block to replace.
	 * @param array $attributes   Parent block attributes, updated when attributes in the legacy Attribute Options block are found.
	 * @return array The replaced inner block.
	 */
	private function replace_legacy_attribute_options_block( array $inner_block, array &$attributes ): array {
		if ( 'woocommerce/add-to-cart-with-options-variation-selector-attribute-options' === $inner_block['blockName'] ) {
			$legacy_attrs = $inner_block['attrs'] ?? array();

			if ( array_key_exists( 'autoselect', $legacy_attrs ) && true === $legacy_attrs['autoselect'] ) {
				$attributes['autoselect'] = true;
			}

			if ( array_key_exists( 'disabledAttributesAction', $legacy_attrs ) && 'hide' === $legacy_attrs['disabledAttributesAction'] ) {
				$attributes['disabledAttributesAction'] = 'hide';
			}

			if ( array_key_exists( 'optionStyle', $legacy_attrs ) && 'dropdown' === $legacy_attrs['optionStyle'] ) {
				$attributes['displayStyle'] = 'woocommerce/dropdown';
			}

			return array(
				'blockName'    => 'woocommerce/dropdown' === $attributes['displayStyle'] ? 'woocommerce/dropdown' : 'woocommerce/product-filter-chips',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			);
		} elseif ( isset( $inner_block['innerBlocks'] ) && is_array( $inner_block['innerBlocks'] ) && ! empty( $inner_block['innerBlocks'] ) ) {
			foreach ( $inner_block['innerBlocks'] as $key => $child_inner_block ) {
				$inner_block['innerBlocks'][ $key ] = $this->replace_legacy_attribute_options_block( $child_inner_block, $attributes );
			}
		}

		return $inner_block;
	}

	/**
	 * Build filtered attribute term options for the variation selector.
	 *
	 * @param string $attribute_name Product attribute name.
	 * @param array  $product_attribute_terms Custom attribute terms when not a taxonomy.
	 * @param array  $available_values Available variation values for this attribute (value => true).
	 * @return array Attribute terms, or empty string when none match.
	 */
	private function get_filtered_attribute_terms( string $attribute_name, array $product_attribute_terms, array $available_values ) {
		global $product;

		$selected_attribute = $product->get_variation_default_attribute( $attribute_name );
		$terms              = taxonomy_exists( $attribute_name )
			? wc_get_product_terms( $product->get_id(), $attribute_name, array( 'fields' => 'all' ) )
			: $product_attribute_terms;

		$attribute_terms = array();
		if ( ! empty( $available_values ) ) {
			$allows_any_value = isset( $available_values[''] );

			foreach ( $terms as $term ) {
				$option = $this->map_term_to_option( $term, $attribute_name, $product, $selected_attribute );

				if ( ! isset( $option['value'] ) ) {
					continue;
				}

				if ( $allows_any_value || isset( $available_values[ $option['value'] ] ) ) {
					$attribute_terms[] = $option;
				}
			}
		}

		return $attribute_terms;
	}

	/**
	 * Build a lookup of attribute values used by available variations.
	 *
	 * @param array $variation_maps Attribute value maps, one per available variation.
	 * @return array Map of attribute slug to set of values (keys are values).
	 */
	private function get_available_variation_values_by_attribute_slug( array $variation_maps ): array {
		$available_by_slug = array();

		foreach ( $variation_maps as $variation_values ) {
			foreach ( $variation_values as $attribute_slug => $value ) {
				$available_by_slug[ $attribute_slug ][ $value ] = true;
			}
		}

		return $available_by_slug;
	}

	/**
	 * Replace the product default in `isSelected` with the value that was kept for this row.
	 *
	 * @param array       $attribute_terms Filtered attribute terms for one row.
	 * @param string|null $selected_value  Value kept for this row, or null when none is selected.
	 * @return array Terms with `isSelected` matching the kept value.
	 */
	private function mark_selected_term( array $attribute_terms, ?string $selected_value ): array {
		foreach ( $attribute_terms as $index => $attribute_term ) {
			$attribute_terms[ $index ]['isSelected'] = null !== $selected_value && isset( $attribute_term['value'] ) && $selected_value === $attribute_term['value'];
		}

		return $attribute_terms;
	}

	/**
	 * Resolve the starting value of every attribute row together.
	 *
	 * Link values are considered before product defaults. Any value, from the
	 * link or a default, is kept only when at least one available variation
	 * matches it together with the values already kept, so the block never
	 * starts on a combination that does not exist. An attribute with a link
	 * value never falls back to its default.
	 *
	 * When two requested values cannot be kept together, the first wins and the
	 * second is dropped, where "first" follows the order the attributes appear
	 * on the page. Reordering the attributes therefore changes which value
	 * survives. That is the deliberate tie-break: it is stable for a given
	 * product and it keeps the attribute a shopper reads first.
	 *
	 * @param array $rows           Rows with their slug and filtered terms.
	 * @param array $variation_maps Attribute value maps, one per available variation.
	 * @return array<string, string|null> Selected value keyed by attribute slug.
	 */
	private function get_initial_selected_values( array $rows, array $variation_maps ): array {
		$selected       = array();
		$link_values    = array();
		$default_values = array();

		foreach ( $rows as $row ) {
			$slug              = $row['slug'];
			$selected[ $slug ] = null;

			// A present query argument is a link value; its attribute never falls
			// back to the product default, even when the link value is unknown.
			if ( $this->has_link_value( $slug ) ) {
				$link_values[ $slug ] = $this->get_link_value( $slug, $row['terms'] );
			} else {
				$default_values[ $slug ] = $this->get_default_value( $row['terms'] );
			}
		}

		// Link values come before defaults. A value is kept only when an
		// available variation matches it together with the values already kept.
		$chosen = array();
		foreach ( array( $link_values, $default_values ) as $candidate_values ) {
			foreach ( $candidate_values as $slug => $value ) {
				if ( null === $value ) {
					continue;
				}

				$candidate          = $chosen;
				$candidate[ $slug ] = $value;

				if ( $this->variation_exists_for_values( $variation_maps, $candidate ) ) {
					$selected[ $slug ] = $value;
					$chosen[ $slug ]   = $value;
				}
			}
		}

		return $selected;
	}

	/**
	 * Build a list of attribute value maps, one per available variation.
	 *
	 * @param array $available_variations Available variation objects.
	 * @return array<int, array<string, string>> Attribute values keyed by slug for each variation.
	 */
	private function get_variation_attribute_maps( array $available_variations ): array {
		$maps = array();

		foreach ( $available_variations as $variation ) {
			$map = array();
			foreach ( $variation->get_variation_attributes() as $attribute_slug => $value ) {
				$map[ $attribute_slug ] = (string) $value;
			}
			$maps[] = $map;
		}

		return $maps;
	}

	/**
	 * Whether any available variation matches all of the given attribute values.
	 *
	 * @param array $variation_maps  Attribute value maps, one per variation.
	 * @param array $required_values Required attribute values keyed by slug.
	 * @return bool
	 */
	private function variation_exists_for_values( array $variation_maps, array $required_values ): bool {
		foreach ( $variation_maps as $variation_values ) {
			if ( $this->variation_matches_values( $variation_values, $required_values ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether one variation matches all of the given attribute values.
	 *
	 * An empty value on the variation, or no value at all, means "Any" and
	 * matches everything.
	 *
	 * @param array $variation_values Attribute values of the variation keyed by slug.
	 * @param array $required_values  Required attribute values keyed by slug.
	 * @return bool
	 */
	private function variation_matches_values( array $variation_values, array $required_values ): bool {
		foreach ( $required_values as $slug => $value ) {
			// An attribute the variation does not store, or stores empty, places no
			// constraint on the match, as in
			// WC_Product_Data_Store_CPT::find_matching_product_variation().
			if ( ! array_key_exists( $slug, $variation_values ) || '' === $variation_values[ $slug ] ) {
				continue;
			}

			if ( $variation_values[ $slug ] !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the request asks for a value for this attribute.
	 *
	 * @param string $attribute_slug The attribute's slug.
	 * @return bool
	 */
	private function has_link_value( string $attribute_slug ): bool {
		return isset( $_GET[ $attribute_slug ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Get the term the request asks for, when it is one of this attribute's terms.
	 *
	 * @param string $attribute_slug The attribute's slug.
	 * @param array  $attribute_terms The attribute's terms.
	 * @return string|null The requested value, or null when the request asks for an unknown one.
	 */
	private function get_link_value( string $attribute_slug, array $attribute_terms ): ?string {
		$raw = wp_unslash( $_GET[ $attribute_slug ] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! is_string( $raw ) ) {
			return null;
		}

		$requested_value = sanitize_title( $raw );

		foreach ( $attribute_terms as $attribute_term ) {
			if ( sanitize_title( $attribute_term['value'] ) === $requested_value ) {
				return $attribute_term['value'];
			}
		}

		return null;
	}

	/**
	 * Get the product default for this attribute.
	 *
	 * @param array $attribute_terms The attribute's terms, carrying the product default in `isSelected`.
	 * @return string|null The default value, or null when the product sets none.
	 */
	private function get_default_value( array $attribute_terms ): ?string {
		foreach ( $attribute_terms as $attribute_term ) {
			if ( $attribute_term['isSelected'] ) {
				return $attribute_term['value'];
			}
		}

		return null;
	}

	/**
	 * Build selectable items for the inner block protocol and client context.
	 *
	 * @param string      $attribute_name Product attribute name.
	 * @param string      $attribute_slug Attribute slug.
	 * @param array       $attribute_terms Terms from context.
	 * @param string|null $default_selected Default selected attribute value.
	 * @return array
	 */
	private function build_variation_selectable_items( string $attribute_name, string $attribute_slug, array $attribute_terms, ?string $default_selected ): array {
		$id_prefix    = sanitize_title( $attribute_slug );
		$items        = array();
		$term_visuals = VisualAttributeTermMeta::is_visual_attribute_taxonomy( $attribute_name )
			? VisualAttributeTermMeta::get_term_visuals( wp_list_pluck( $attribute_terms, 'term_id' ) )
			: array();

		foreach ( $attribute_terms as $attribute_term ) {
			if ( ! is_array( $attribute_term ) || ! isset( $attribute_term['value'], $attribute_term['label'] ) ) {
				continue;
			}
			$value     = (string) $attribute_term['value'];
			$term_name = wp_specialchars_decode( $attribute_term['label'], ENT_QUOTES );
			$slug      = sanitize_title( $value );
			$item      = array(
				'id'        => $id_prefix . '-' . $slug,
				'label'     => $term_name,
				'value'     => $value,
				'ariaLabel' => $term_name,
				'selected'  => $default_selected === $value,
			);

			if ( isset( $attribute_term['term_id'], $term_visuals[ $attribute_term['term_id'] ] ) ) {
				$item['visual'] = $term_visuals[ $attribute_term['term_id'] ];
			}

			$items[] = $item;
		}

		return $items;
	}

	/**
	 * Map a taxonomy term or custom attribute option to the variation row option shape.
	 *
	 * @param \WP_Term|string $term Term object for taxonomies, option string for custom attributes.
	 * @param string          $attribute_name Name of the attribute.
	 * @param \WC_Product     $product Product object.
	 * @param string          $selected_attribute Default selected attribute value.
	 * @return array
	 */
	private function map_term_to_option( $term, string $attribute_name, \WC_Product $product, string $selected_attribute ): array {
		if ( $term instanceof \WP_Term ) {
			$value       = $term->slug;
			$label       = $term->name;
			$filter_item = $term;
		} elseif ( is_string( $term ) ) {
			$value       = $term;
			$label       = $term;
			$filter_item = null;
		} else {
			return array();
		}

		$option = array(
			'value'      => $value,
			/**
			 * Filter the variation option name.
			 *
			 * @since 9.7.0
			 *
			 * @param string                $option_label   The option label.
			 * @param \WP_Term|string|null $item            Term object for taxonomies, option string for custom attributes.
			 * @param string                $attribute_name Name of the attribute.
			 * @param \WC_Product           $product        Product object.
			 */
			'label'      => apply_filters(
				'woocommerce_variation_option_name',
				$label,
				$filter_item,
				$attribute_name,
				$product
			),
			'isSelected' => $selected_attribute === $value,
		);

		if ( $term instanceof \WP_Term ) {
			$option['term_id'] = $term->term_id;
		}

		return $option;
	}
}
