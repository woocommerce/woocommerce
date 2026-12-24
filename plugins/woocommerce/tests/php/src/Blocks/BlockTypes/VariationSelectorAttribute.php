<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Tests\Blocks\Helpers\BlockTypeRegistryTrait;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Blocks\Mocks\AddToCartWithOptionsMocks;
use WC_Unit_Test_Case;

/**
 * Tests for the VariationSelectorAttribute block type.
 */
class VariationSelectorAttribute extends WC_Unit_Test_Case {
	use BlockTypeRegistryTrait;

	/**
	 * Name of the test-only block that reports the attribute terms context it receives.
	 */
	private const ATTRIBUTE_TERMS_PROBE_BLOCK = 'woocommerce-tests/attribute-terms-probe';

	/**
	 * Register blocks required for do_blocks tests.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->replace_block_types(
			AddToCartWithOptionsMocks::get_mock_classes(
				'add-to-cart-with-options-variation-selector-attribute',
				'add-to-cart-with-options-variation-selector-attribute-name'
			)
		);
	}

	/**
	 * Data provider for legacy Attribute Options block replacement styles.
	 *
	 * @return array<string, array{0: array<string, string>, 1: string, 2: string}>
	 */
	public function legacy_attribute_options_block_styles_provider(): array {
		return array(
			'dropdown' => array(
				array( 'optionStyle' => 'dropdown' ),
				'wc-block-dropdown',
				'wc-block-product-filter-chips',
			),
			'pills'    => array(
				array( 'optionStyle' => 'pills' ),
				'wc-block-product-filter-chips',
				'wc-block-dropdown',
			),
			'default'  => array(
				array(),
				'wc-block-product-filter-chips',
				'wc-block-dropdown',
			),
		);
	}

	/**
	 * Tests that the block returns empty string for non-variable products.
	 *
	 * @testdox VariationSelectorAttribute returns an empty string for non-variable products.
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::render
	 */
	public function test_returns_empty_for_non_variable_products(): void {
		global $product;
		$original_product = $product;

		$block_markup = '<!-- wp:woocommerce/add-to-cart-with-options-variation-selector-attribute /-->';

		try {
			$product = null;
			$this->assertSame( '', do_blocks( $block_markup ), 'VariationSelectorAttribute should return empty string when the global product is null.' );

			$product = false;
			$this->assertSame( '', do_blocks( $block_markup ), 'VariationSelectorAttribute should return empty string when the global product is false.' );

			$simple_product = new \WC_Product_Simple();
			$simple_product->set_regular_price( 10 );
			$simple_product->save();

			$product = $simple_product;
			$this->assertSame( '', do_blocks( $block_markup ), 'VariationSelectorAttribute should return empty string for simple products.' );

			$grouped_product = new \WC_Product_Grouped();
			$grouped_product->save();

			$product = $grouped_product;
			$this->assertSame( '', do_blocks( $block_markup ), 'VariationSelectorAttribute should return empty string for grouped products.' );

			$external_product = new \WC_Product_External();
			$external_product->save();

			$product = $external_product;
			$this->assertSame( '', do_blocks( $block_markup ), 'VariationSelectorAttribute should return empty string for external products.' );
		} finally {
			$product = $original_product;
		}
	}

	/**
	 * Tests that legacy Attribute Options blocks are replaced with dropdown or chips blocks when rendered.
	 *
	 * @testdox Legacy Attribute Options block renders with %2$s and not %3$s.
	 * @dataProvider legacy_attribute_options_block_styles_provider
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::replace_legacy_attribute_options_block
	 *
	 * @param array  $options_attrs          Legacy options block attributes.
	 * @param string $expected_output_class  CSS class expected in rendered output.
	 * @param string $unexpected_output_class CSS class that should not appear in rendered output.
	 */
	public function test_replaces_legacy_attribute_options_block_when_rendered( array $options_attrs, string $expected_output_class, string $unexpected_output_class ): void {
		$variable_product = $this->create_variable_product_with_variations();
		$inner_blocks     = $this->get_attribute_name_block_markup() . $this->get_legacy_options_block_markup( $options_attrs );

		$markup = $this->render_variation_selector_attribute( $variable_product, $inner_blocks );

		$this->assertStringContainsString( 'variation-selector-attribute-name', $markup, 'Attribute name block should render.' );
		$this->assertStringContainsString( $expected_output_class, $markup, 'Legacy Attribute Options block should render as the replacement block.' );
		$this->assertStringNotContainsString( $unexpected_output_class, $markup, 'Legacy Attribute Options block should not render as the other option style.' );
	}

	/**
	 * Tests that autoselect and disabledAttributesAction are migrated from legacy Attribute Options blocks.
	 *
	 * @testdox autoselect and disabledAttributesAction are migrated from legacy Attribute Options block.
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::replace_legacy_attribute_options_block
	 */
	public function test_migrates_legacy_attribute_options_settings_when_rendered(): void {
		$variable_product = $this->create_variable_product_with_variations();
		$inner_blocks     = $this->get_attribute_name_block_markup() . $this->get_legacy_options_block_markup(
			array(
				'autoselect'               => true,
				'disabledAttributesAction' => 'hide',
			)
		);

		$markup = $this->render_variation_selector_attribute( $variable_product, $inner_blocks );

		$this->assertStringContainsString( '"autoselect":true', $markup, 'Legacy autoselect should be applied to the interactivity context.' );
		$this->assertStringContainsString( '"disabledAttributesAction":"hide"', $markup, 'Legacy disabledAttributesAction should be applied to the interactivity context.' );
	}

	/**
	 * Tests that non-visual attribute terms do not render swatch markup.
	 *
	 * @testdox VariationSelectorAttribute does not render swatches for non-visual attributes.
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::build_variation_selectable_items
	 */
	public function test_does_not_render_swatches_for_non_visual_attribute(): void {
		$variable_product = $this->create_variable_product_with_variations();
		$inner_blocks     = $this->get_attribute_name_block_markup() . $this->get_chips_block_markup();

		$markup = $this->render_variation_selector_attribute( $variable_product, $inner_blocks );

		$this->assertStringNotContainsString( 'is-style-swatch', $markup, 'Chips wrapper should not use swatch style for non-visual attributes.' );
		$this->assertStringNotContainsString( 'wc-block-product-filter-chips__swatch', $markup, 'Swatch elements should not be rendered for non-visual attributes.' );
	}

	/**
	 * Tests that wc-visual attribute terms render chips with swatch markup and classes.
	 *
	 * @testdox VariationSelectorAttribute renders wc-visual attribute options with swatch classes and colors.
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::build_variation_selectable_items
	 */
	public function test_renders_wc_visual_attribute_with_swatch_classes(): void {
		global $wpdb;

		$fixtures     = new FixtureData();
		$attribute    = FixtureData::get_product_attribute(
			'vswatch',
			array( 'Tone A', 'Tone B' )
		);
		$attribute_id = $attribute['attribute_id'];
		$taxonomy     = $attribute['attribute_taxonomy'];
		$term_ids     = $attribute['term_ids'];
		$term_a       = get_term( $term_ids[0] );
		$term_b       = get_term( $term_ids[1] );
		$this->assertInstanceOf( \WP_Term::class, $term_a );
		$this->assertInstanceOf( \WP_Term::class, $term_b );

		$wpdb->update(
			$wpdb->prefix . 'woocommerce_attribute_taxonomies',
			array( 'attribute_type' => 'wc-visual' ),
			array( 'attribute_id' => $attribute_id ),
			array( '%s' ),
			array( '%d' )
		);
		delete_transient( 'wc_attribute_taxonomies' );
		\WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );

		$image_id = wp_insert_attachment(
			array(
				'post_title'     => 'Variation selector swatch image',
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
			)
		);
		update_post_meta( $image_id, '_wp_attached_file', 'variation-selector-swatch-image.jpg' );
		update_term_meta( $term_a->term_id, 'image', $image_id );
		update_term_meta( $term_b->term_id, 'color', '#0000aa' );

		try {
			$variable_product = $fixtures->get_variable_product(
				array(),
				array( $attribute )
			);

			$product_id = $variable_product->get_id();

			$fixtures->get_variation_product(
				$product_id,
				array( $taxonomy => $term_a->slug ),
				array(
					'regular_price' => 10,
					'stock_status'  => ProductStockStatus::IN_STOCK,
				)
			);

			$fixtures->get_variation_product(
				$product_id,
				array( $taxonomy => $term_b->slug ),
				array(
					'regular_price' => 12,
					'stock_status'  => ProductStockStatus::IN_STOCK,
				)
			);

			\WC_Product_Variable::sync( $product_id );

			$variable_product = wc_get_product( $product_id );
			$this->assertInstanceOf( \WC_Product_Variable::class, $variable_product );

			$inner_blocks = $this->get_attribute_name_block_markup() . $this->get_chips_block_markup();
			$markup       = $this->render_variation_selector_attribute( $variable_product, $inner_blocks );

			$this->assertStringContainsString( 'is-style-swatch', $markup, 'Chips wrapper should use swatch style when colors are present.' );
			$this->assertStringContainsString( 'wc-block-product-filter-chips__swatch', $markup, 'Swatch elements should be rendered for wc-visual terms.' );
			$this->assertStringContainsString( 'background-image:url(', $markup, 'First term swatch should use its term image meta.' );
			$this->assertStringContainsString( 'background-color:#0000aa', $markup, 'Second term swatch should use its term color meta.' );
		} finally {
			delete_term_meta( $term_a->term_id, 'image' );
			delete_term_meta( $term_b->term_id, 'color' );
			if ( $image_id ) {
				wp_delete_attachment( $image_id, true );
			}
			$wpdb->update(
				$wpdb->prefix . 'woocommerce_attribute_taxonomies',
				array( 'attribute_type' => 'select' ),
				array( 'attribute_id' => $attribute_id ),
				array( '%s' ),
				array( '%d' )
			);
			delete_transient( 'wc_attribute_taxonomies' );
			\WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
		}
	}

	/**
	 * Tests that legacy Attribute Options blocks nested in a group are replaced when rendered.
	 *
	 * @testdox Legacy Attribute Options block nested in a group is replaced with a dropdown when rendered.
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::replace_legacy_attribute_options_block
	 */
	public function test_replaces_nested_legacy_attribute_options_block_when_rendered(): void {
		$variable_product = $this->create_variable_product_with_variations();
		$inner_blocks     = sprintf(
			'<!-- wp:group -->%s%s<!-- /wp:group -->',
			$this->get_attribute_name_block_markup(),
			$this->get_legacy_options_block_markup( array( 'optionStyle' => 'dropdown' ) )
		);

		$markup = $this->render_variation_selector_attribute( $variable_product, $inner_blocks );

		$this->assertStringContainsString( 'variation-selector-attribute-name', $markup, 'Attribute name block should render.' );
		$this->assertStringContainsString( 'wc-block-dropdown', $markup, 'Nested legacy Attribute Options block should render as a dropdown.' );
		$this->assertStringNotContainsString( 'wc-block-product-filter-chips', $markup, 'Nested legacy Attribute Options block should not render as chips.' );
	}

	/**
	 * Data provider for the initial selected variation tests.
	 *
	 * The product has Size (s, m, l) and Color (blue, red) with only the
	 * S/Blue, M/Blue and L/Red variations available.
	 *
	 * @return array<string, array{0: array<string, string>, 1: array<string, string>, 2: string, 3: string}>
	 */
	public function initial_selected_variation_provider(): array {
		$default_blue = array(
			'pa_size'  => 's-slug',
			'pa_color' => 'blue-slug',
		);

		return array(
			'default S/Blue, no link, selects S and Blue' => array(
				$default_blue,
				array(),
				's-slug',
				'blue-slug',
			),
			'default S/Blue, link Size L, selects L and no Color' => array(
				$default_blue,
				array( 'attribute_pa_size' => 'l-slug' ),
				'l-slug',
				'',
			),
			'default S/Blue, link Color Red, selects Red and no Size' => array(
				$default_blue,
				array( 'attribute_pa_color' => 'red-slug' ),
				'',
				'red-slug',
			),
			'default S/Blue, link Size M, selects M and Blue' => array(
				$default_blue,
				array( 'attribute_pa_size' => 'm-slug' ),
				'm-slug',
				'blue-slug',
			),
			'default S/Blue, link Size L and Color Blue, selects L and no Color' => array(
				$default_blue,
				array(
					'attribute_pa_size'  => 'l-slug',
					'attribute_pa_color' => 'blue-slug',
				),
				'l-slug',
				'',
			),
			'default S/Red, no link, selects S and no Color' => array(
				array(
					'pa_size'  => 's-slug',
					'pa_color' => 'red-slug',
				),
				array(),
				's-slug',
				'',
			),
			'default S/Blue, link unknown Size, selects Blue and no Size' => array(
				$default_blue,
				array( 'attribute_pa_size' => 'unknown-slug' ),
				'',
				'blue-slug',
			),
		);
	}

	/**
	 * Tests that the initial selection keeps link values and skips defaults that do not form an available variation.
	 *
	 * @testdox Initial selection keeps link values and skips defaults that do not form an available variation.
	 * @dataProvider initial_selected_variation_provider
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::render
	 *
	 * @param array  $default_attributes Default attributes to set on the product.
	 * @param array  $query              Query string values to place in $_GET.
	 * @param string $expected_size      Expected value of the Size hidden input.
	 * @param string $expected_color     Expected value of the Color hidden input.
	 */
	public function test_initial_selected_variation( array $default_attributes, array $query, string $expected_size, string $expected_color ): void {
		$variable_product = $this->create_size_color_product( $default_attributes );

		$this->assert_selected_values(
			$variable_product,
			$query,
			array(
				'attribute_pa_size'  => $expected_size,
				'attribute_pa_color' => $expected_color,
			)
		);
	}

	/**
	 * Tests that the rendered chips mark the option that was kept.
	 *
	 * @testdox Initial selection marks the kept option in the rendered chips, and marks none when the row starts empty.
	 * @dataProvider initial_selected_variation_provider
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::render
	 *
	 * @param array  $default_attributes Default attributes to set on the product.
	 * @param array  $query              Query string values to place in $_GET.
	 * @param string $expected_size      Expected selected Size option, empty string when none.
	 * @param string $expected_color     Expected selected Color option, empty string when none.
	 */
	public function test_initial_selection_marks_the_kept_option_in_the_chips( array $default_attributes, array $query, string $expected_size, string $expected_color ): void {
		$variable_product = $this->create_size_color_product( $default_attributes );
		$selected_chips   = $this->parse_selected_chip_values( $this->render_with_query( $variable_product, $query ) );

		$expected = array(
			'attribute_pa_size'  => $expected_size,
			'attribute_pa_color' => $expected_color,
		);

		foreach ( $expected as $attribute_slug => $expected_value ) {
			$this->assertArrayHasKey( $attribute_slug, $selected_chips, sprintf( 'The %s row should render its chips.', $attribute_slug ) );
			$this->assertSame(
				'' === $expected_value ? array() : array( $expected_value ),
				$selected_chips[ $attribute_slug ],
				sprintf( 'The %s chips should mark the kept option, and only that one, as selected.', $attribute_slug )
			);
		}
	}

	/**
	 * Tests that the attribute terms context marks the value that was kept, not the saved default.
	 *
	 * @testdox Initial selection marks the kept value as isSelected in the attribute terms context.
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::render
	 */
	public function test_initial_selection_marks_the_kept_value_in_the_attribute_terms_context(): void {
		$this->register_attribute_terms_probe();

		$variable_product = $this->create_size_color_product(
			array(
				'pa_size'  => 's-slug',
				'pa_color' => 'blue-slug',
			)
		);

		// Size L is only available in Red, so the saved Blue default is dropped.
		$markup = $this->render_with_query(
			$variable_product,
			array( 'attribute_pa_size' => 'l-slug' ),
			$this->get_attribute_terms_probe_block_markup()
		);

		$selected_terms = $this->parse_selected_attribute_terms( $markup );

		$this->assertArrayHasKey( 'attribute_pa_size', $selected_terms, 'The Size row should expose its attribute terms.' );
		$this->assertSame( array( 'l-slug' ), $selected_terms['attribute_pa_size'], 'The Size terms should mark the link value as selected.' );

		$this->assertArrayHasKey( 'attribute_pa_color', $selected_terms, 'The Color row should expose its attribute terms.' );
		$this->assertSame( array(), $selected_terms['attribute_pa_color'], 'The Color terms should mark no value as selected once the default is dropped.' );
	}

	/**
	 * Tests that a default is kept when it fits an "Any" variation.
	 *
	 * @testdox Initial selection keeps a default when an available variation accepts any value for the other attribute.
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::render
	 */
	public function test_initial_selection_keeps_default_matching_any_variation(): void {
		$fixtures = new FixtureData();
		$size     = $fixtures->get_product_attribute( 'size', array( 's', 'l' ) );
		$color    = $fixtures->get_product_attribute( 'color', array( 'blue', 'red' ) );

		$product    = $fixtures->get_variable_product( array(), array( $size, $color ) );
		$product_id = $product->get_id();

		$fixtures->get_variation_product(
			$product_id,
			array(
				'pa_size'  => 'l-slug',
				'pa_color' => '',
			),
			array(
				'regular_price' => 10,
				'stock_status'  => ProductStockStatus::IN_STOCK,
			)
		);
		$fixtures->get_variation_product(
			$product_id,
			array(
				'pa_size'  => 's-slug',
				'pa_color' => 'red-slug',
			),
			array(
				'regular_price' => 10,
				'stock_status'  => ProductStockStatus::IN_STOCK,
			)
		);

		$product->set_default_attributes(
			array(
				'pa_size'  => 's-slug',
				'pa_color' => 'blue-slug',
			)
		);
		$product->save();
		\WC_Product_Variable::sync( $product_id );

		$variable_product = wc_get_product( $product_id );
		$this->assertInstanceOf( \WC_Product_Variable::class, $variable_product );

		// Link size L, and the default color stays because the L variation accepts any color.
		$this->assert_selected_values(
			$variable_product,
			array( 'attribute_pa_size' => 'l-slug' ),
			array(
				'attribute_pa_size'  => 'l-slug',
				'attribute_pa_color' => 'blue-slug',
			)
		);
	}

	/**
	 * Data provider for the three attribute initial selection tests.
	 *
	 * The product has Size (s, l), Color (blue, red) and Fit (slim) with only the
	 * L/Red/Slim and S/Blue/Slim variations available, and the S/Blue/Slim default.
	 *
	 * @return array<string, array{0: array<string, string>, 1: array<string, string>}>
	 */
	public function three_attribute_initial_selection_provider(): array {
		return array(
			'link Size L skips only the Color default' => array(
				array( 'attribute_pa_size' => 'l-slug' ),
				array(
					'attribute_pa_size'  => 'l-slug',
					'attribute_pa_color' => '',
					'attribute_pa_fit'   => 'slim-slug',
				),
			),
			'link Size L and Color Blue skips the Color link value' => array(
				array(
					'attribute_pa_size'  => 'l-slug',
					'attribute_pa_color' => 'blue-slug',
				),
				array(
					'attribute_pa_size'  => 'l-slug',
					'attribute_pa_color' => '',
					'attribute_pa_fit'   => 'slim-slug',
				),
			),
			'no link keeps every default'              => array(
				array(),
				array(
					'attribute_pa_size'  => 's-slug',
					'attribute_pa_color' => 'blue-slug',
					'attribute_pa_fit'   => 'slim-slug',
				),
			),
		);
	}

	/**
	 * Tests that only the values that do not fit are skipped when a product has three attributes.
	 *
	 * @testdox Initial selection skips only the values that do not fit and keeps the others for a three attribute product.
	 * @dataProvider three_attribute_initial_selection_provider
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::render
	 *
	 * @param array $query    Query string values to place in $_GET.
	 * @param array $expected Expected selected value keyed by hidden input name.
	 */
	public function test_initial_selection_with_three_attributes( array $query, array $expected ): void {
		$variable_product = $this->create_three_attribute_product();

		$this->assert_selected_values( $variable_product, $query, $expected );
	}

	/**
	 * Data provider for the custom attribute initial selection tests.
	 *
	 * Custom attributes are not taxonomies, so their values are the option text
	 * rather than a term slug. The digit only sets cover values such as a waist
	 * size, which PHP turns into integer keys when they index an array.
	 *
	 * @return array<string, array{0: array<string, array>, 1: array<string, string>, 2: array<string, string>}>
	 */
	public function custom_attribute_initial_selection_provider(): array {
		$text = array(
			'attributes' => array(
				'Fabric' => array( 'Cotton', 'Linen' ),
				'Length' => array( 'Short', 'Long' ),
			),
			'variations' => array(
				array(
					'fabric' => 'Cotton',
					'length' => 'Short',
				),
				array(
					'fabric' => 'Linen',
					'length' => 'Long',
				),
			),
			'defaults'   => array(
				'fabric' => 'Cotton',
				'length' => 'Short',
			),
		);

		$digits = array(
			'attributes' => array(
				'Waist' => array( '42', '44' ),
				'Leg'   => array( '30', '32' ),
			),
			'variations' => array(
				array(
					'waist' => '42',
					'leg'   => '30',
				),
				array(
					'waist' => '44',
					'leg'   => '32',
				),
			),
			'defaults'   => array(
				'waist' => '42',
				'leg'   => '30',
			),
		);

		return array(
			'text values, no link, keeps both defaults' => array(
				$text,
				array(),
				array(
					'attribute_fabric' => 'Cotton',
					'attribute_length' => 'Short',
				),
			),
			'text values, link Fabric Linen, skips the Length default' => array(
				$text,
				array( 'attribute_fabric' => 'linen' ),
				array(
					'attribute_fabric' => 'Linen',
					'attribute_length' => '',
				),
			),
			'digit only values, no link, keeps both defaults' => array(
				$digits,
				array(),
				array(
					'attribute_waist' => '42',
					'attribute_leg'   => '30',
				),
			),
			'digit only values, link Waist 44, skips the Leg default' => array(
				$digits,
				array( 'attribute_waist' => '44' ),
				array(
					'attribute_waist' => '44',
					'attribute_leg'   => '',
				),
			),
		);
	}

	/**
	 * Tests that the initial selection resolves custom attributes, whose values are text rather than term slugs.
	 *
	 * @testdox Initial selection resolves custom attributes that are not taxonomies.
	 * @dataProvider custom_attribute_initial_selection_provider
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\VariationSelectorAttribute::render
	 *
	 * @param array $product_spec Attributes, variations and default attributes of the product to create.
	 * @param array $query        Query string values to place in $_GET.
	 * @param array $expected     Expected selected value keyed by hidden input name.
	 */
	public function test_initial_selection_with_custom_attributes( array $product_spec, array $query, array $expected ): void {
		$variable_product = $this->create_custom_attribute_product( $product_spec );

		$this->assert_selected_values( $variable_product, $query, $expected );
	}

	/**
	 * Create a variable product with Size and Color and only the S/Blue, M/Blue and L/Red variations.
	 *
	 * @param array $default_attributes Default attributes to set on the product.
	 * @return \WC_Product_Variable
	 */
	private function create_size_color_product( array $default_attributes ): \WC_Product_Variable {
		$fixtures = new FixtureData();
		$size     = $fixtures->get_product_attribute( 'size', array( 's', 'm', 'l' ) );
		$color    = $fixtures->get_product_attribute( 'color', array( 'blue', 'red' ) );

		$product    = $fixtures->get_variable_product( array(), array( $size, $color ) );
		$product_id = $product->get_id();

		$variations = array(
			array(
				'pa_size'  => 's-slug',
				'pa_color' => 'blue-slug',
			),
			array(
				'pa_size'  => 'm-slug',
				'pa_color' => 'blue-slug',
			),
			array(
				'pa_size'  => 'l-slug',
				'pa_color' => 'red-slug',
			),
		);

		foreach ( $variations as $variation_attributes ) {
			$fixtures->get_variation_product(
				$product_id,
				$variation_attributes,
				array(
					'regular_price' => 10,
					'stock_status'  => ProductStockStatus::IN_STOCK,
				)
			);
		}

		$product->set_default_attributes( $default_attributes );
		$product->save();
		\WC_Product_Variable::sync( $product_id );

		$variable_product = wc_get_product( $product_id );
		$this->assertInstanceOf( \WC_Product_Variable::class, $variable_product );

		return $variable_product;
	}

	/**
	 * Create a variable product with Size, Color and Fit and only the L/Red/Slim and S/Blue/Slim variations.
	 *
	 * The S/Blue/Slim default fits on its own, so asking for size L through the
	 * link leaves the Color default unusable while the Fit default still fits.
	 *
	 * @return \WC_Product_Variable
	 */
	private function create_three_attribute_product(): \WC_Product_Variable {
		$fixtures = new FixtureData();
		$size     = $fixtures->get_product_attribute( 'size', array( 's', 'l' ) );
		$color    = $fixtures->get_product_attribute( 'color', array( 'blue', 'red' ) );
		$fit      = $fixtures->get_product_attribute( 'fit', array( 'slim' ) );

		$product    = $fixtures->get_variable_product( array(), array( $size, $color, $fit ) );
		$product_id = $product->get_id();

		$variations = array(
			array(
				'pa_size'  => 'l-slug',
				'pa_color' => 'red-slug',
				'pa_fit'   => 'slim-slug',
			),
			array(
				'pa_size'  => 's-slug',
				'pa_color' => 'blue-slug',
				'pa_fit'   => 'slim-slug',
			),
		);

		foreach ( $variations as $variation_attributes ) {
			$fixtures->get_variation_product(
				$product_id,
				$variation_attributes,
				array(
					'regular_price' => 10,
					'stock_status'  => ProductStockStatus::IN_STOCK,
				)
			);
		}

		$product->set_default_attributes(
			array(
				'pa_size'  => 's-slug',
				'pa_color' => 'blue-slug',
				'pa_fit'   => 'slim-slug',
			)
		);
		$product->save();
		\WC_Product_Variable::sync( $product_id );

		$variable_product = wc_get_product( $product_id );
		$this->assertInstanceOf( \WC_Product_Variable::class, $variable_product );

		return $variable_product;
	}

	/**
	 * Create a variable product that uses custom attributes rather than taxonomies.
	 *
	 * Custom attribute values are the option text ("Cotton"), not a term slug,
	 * both on the product and in the variation meta.
	 *
	 * @param array $product_spec Attributes keyed by name, variations and default attributes.
	 * @return \WC_Product_Variable
	 */
	private function create_custom_attribute_product( array $product_spec ): \WC_Product_Variable {
		$product = new \WC_Product_Variable();
		$product->set_name( 'Custom attribute product' );
		$product->save();

		$product_attributes = array();

		foreach ( $product_spec['attributes'] as $attribute_name => $options ) {
			$product_attribute = new \WC_Product_Attribute();
			$product_attribute->set_name( $attribute_name );
			$product_attribute->set_options( $options );
			$product_attribute->set_position( count( $product_attributes ) );
			$product_attribute->set_visible( true );
			$product_attribute->set_variation( true );
			$product_attributes[] = $product_attribute;
		}

		$product->set_attributes( $product_attributes );
		$product->set_default_attributes( $product_spec['defaults'] );
		$product->save();

		$product_id = $product->get_id();
		$fixtures   = new FixtureData();

		foreach ( $product_spec['variations'] as $variation_attributes ) {
			$fixtures->get_variation_product(
				$product_id,
				$variation_attributes,
				array(
					'regular_price' => 10,
					'stock_status'  => ProductStockStatus::IN_STOCK,
				)
			);
		}

		\WC_Product_Variable::sync( $product_id );

		$variable_product = wc_get_product( $product_id );
		$this->assertInstanceOf( \WC_Product_Variable::class, $variable_product );

		return $variable_product;
	}

	/**
	 * Assert the starting selection of every named attribute, in the hidden input and in the block context.
	 *
	 * Both are checked because the hidden input carries the selection into a
	 * legacy form POST while the context `selectedValue` is what seeds the
	 * client store, so the two have to agree.
	 *
	 * @param \WC_Product_Variable $variable_product Variable product to use as context.
	 * @param array                $query            Query string values to place in $_GET.
	 * @param array                $expected         Expected selected value keyed by hidden input name, empty string when none.
	 */
	private function assert_selected_values( \WC_Product_Variable $variable_product, array $query, array $expected ): void {
		$markup         = $this->render_with_query( $variable_product, $query );
		$hidden_values  = $this->parse_hidden_attribute_values( $markup );
		$context_values = $this->parse_context_selected_values( $markup );

		foreach ( $expected as $attribute_slug => $expected_value ) {
			$this->assertArrayHasKey( $attribute_slug, $hidden_values, sprintf( 'The %s hidden input should render.', $attribute_slug ) );
			$this->assertSame( $expected_value, $hidden_values[ $attribute_slug ], sprintf( 'The %s hidden input should hold the expected value.', $attribute_slug ) );

			$this->assertArrayHasKey( $attribute_slug, $context_values, sprintf( 'The %s row should expose a selectedValue in its context.', $attribute_slug ) );
			$this->assertSame(
				'' === $expected_value ? null : $expected_value,
				$context_values[ $attribute_slug ],
				sprintf( 'The %s context selectedValue should match the hidden input.', $attribute_slug )
			);
		}
	}

	/**
	 * Render the block for the given product with the given query string values in place.
	 *
	 * @param \WC_Product_Variable $variable_product   Variable product to use as context.
	 * @param array                $query              Query string values to place in $_GET.
	 * @param string               $extra_inner_blocks Markup of further inner blocks to render in every row.
	 * @return string Rendered block output.
	 */
	private function render_with_query( \WC_Product_Variable $variable_product, array $query, string $extra_inner_blocks = '' ): string {
		$original_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		try {
			$_GET         = $query; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$inner_blocks = $this->get_attribute_name_block_markup() . $this->get_chips_block_markup() . $extra_inner_blocks;

			return $this->render_variation_selector_attribute( $variable_product, $inner_blocks );
		} finally {
			$_GET = $original_get; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}

	/**
	 * Read the `selectedValue` of every attribute row from rendered block markup.
	 *
	 * @param string $markup Rendered block output.
	 * @return array<string, string|null> Context selectedValue keyed by hidden input name.
	 */
	private function parse_context_selected_values( string $markup ): array {
		$values = array();

		foreach ( $this->split_attribute_rows( $markup ) as $row_markup ) {
			$attribute_slug = $this->parse_row_attribute_slug( $row_markup );

			if ( null === $attribute_slug || ! preg_match( '/data-wp-context=\'([^\']*)\'/', $row_markup, $context_match ) ) {
				continue;
			}

			$context = json_decode( html_entity_decode( $context_match[1], ENT_QUOTES ), true );

			if ( ! is_array( $context ) || ! array_key_exists( 'selectedValue', $context ) ) {
				continue;
			}

			$values[ $attribute_slug ] = $context['selectedValue'];
		}

		return $values;
	}

	/**
	 * Read the chip options marked as selected in every attribute row.
	 *
	 * @param string $markup Rendered block output.
	 * @return array<string, array<int, string>> Values of the chips marked as selected, keyed by hidden input name.
	 */
	private function parse_selected_chip_values( string $markup ): array {
		$selected = array();

		foreach ( $this->split_attribute_rows( $markup ) as $row_markup ) {
			$attribute_slug = $this->parse_row_attribute_slug( $row_markup );

			if ( null === $attribute_slug ) {
				continue;
			}

			$values = array();

			if ( preg_match_all( '/<button\b[^>]*>/', $row_markup, $buttons ) ) {
				foreach ( $buttons[0] as $button ) {
					// The chips template holds a button with no rendered value, so skip it.
					if ( ! preg_match( '/\svalue="([^"]*)"/', $button, $value_match ) || ! preg_match( '/\saria-checked="([^"]*)"/', $button, $checked_match ) ) {
						continue;
					}

					if ( 'true' === $checked_match[1] ) {
						$values[] = $value_match[1];
					}
				}
			}

			$selected[ $attribute_slug ] = $values;
		}

		return $selected;
	}

	/**
	 * Read the attribute terms marked as selected in the context of every attribute row.
	 *
	 * Needs the attribute terms probe inner block to be registered and rendered.
	 *
	 * @param string $markup Rendered block output.
	 * @return array<string, array<int, string>> Values of the terms with `isSelected`, keyed by hidden input name.
	 */
	private function parse_selected_attribute_terms( string $markup ): array {
		$selected = array();

		foreach ( $this->split_attribute_rows( $markup ) as $row_markup ) {
			$attribute_slug = $this->parse_row_attribute_slug( $row_markup );

			if ( null === $attribute_slug || ! preg_match( '/data-attribute-terms="([^"]*)"/', $row_markup, $terms_match ) ) {
				continue;
			}

			$terms  = json_decode( html_entity_decode( $terms_match[1], ENT_QUOTES ), true );
			$values = array();

			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( is_array( $term ) && isset( $term['value'] ) && ! empty( $term['isSelected'] ) ) {
					$values[] = (string) $term['value'];
				}
			}

			$selected[ $attribute_slug ] = $values;
		}

		return $selected;
	}

	/**
	 * Split rendered block output into one chunk per attribute row.
	 *
	 * The rows are siblings, so a chunk runs from one row wrapper to the next.
	 * Reading a row on its own keeps it from being paired with another row's markup.
	 *
	 * @param string $markup Rendered block output.
	 * @return array<int, string> Markup of each attribute row, in render order.
	 */
	private function split_attribute_rows( string $markup ): array {
		if ( ! preg_match_all( '/<div\b[^>]*data-wp-init="callbacks\.setDefaultSelectedAttribute"/', $markup, $matches, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}

		$starts = array_column( $matches[0], 1 );
		$rows   = array();

		foreach ( $starts as $index => $start ) {
			$end    = $starts[ $index + 1 ] ?? strlen( $markup );
			$rows[] = substr( $markup, $start, $end - $start );
		}

		return $rows;
	}

	/**
	 * Read the attribute an already split row belongs to, from its hidden input.
	 *
	 * @param string $row_markup Markup of one attribute row.
	 * @return string|null Hidden input name, or null when the row holds none.
	 */
	private function parse_row_attribute_slug( string $row_markup ): ?string {
		$pattern = '/<input[^>]*\sname="(attribute_[^"]+)"[^>]*data-wp-bind--value="context\.selectedValue"/';

		return preg_match( $pattern, $row_markup, $name_match ) ? $name_match[1] : null;
	}

	/**
	 * Read the hidden attribute input values from rendered block markup.
	 *
	 * @param string $markup Rendered block output.
	 * @return array<string, string> Hidden input values keyed by input name.
	 */
	private function parse_hidden_attribute_values( string $markup ): array {
		$values = array();

		if ( ! preg_match_all( '/<input\b[^>]*\/>/', $markup, $inputs ) ) {
			return $values;
		}

		foreach ( $inputs[0] as $input ) {
			if ( false === strpos( $input, 'type="hidden"' ) || ! preg_match( '/\sname="(attribute_[^"]+)"/', $input, $name_match ) ) {
				continue;
			}

			// The Interactivity API drops the "value" attribute when the selection
			// is empty, so a missing attribute means no value is selected.
			$value = preg_match( '/\svalue="([^"]*)"/', $input, $value_match ) ? $value_match[1] : '';

			$values[ $name_match[1] ] = $value;
		}

		return $values;
	}

	/**
	 * Create a variable product with color variations for rendering tests.
	 *
	 * @return \WC_Product_Variable
	 */
	private function create_variable_product_with_variations(): \WC_Product_Variable {
		$fixtures = new FixtureData();

		$product = $fixtures->get_variable_product(
			array(),
			array(
				$fixtures->get_product_attribute( 'color', array( 'red', 'blue' ) ),
			)
		);

		$product_id = $product->get_id();

		$fixtures->get_variation_product(
			$product_id,
			array(
				'pa_color' => 'red-slug',
			),
			array(
				'regular_price' => 10,
				'stock_status'  => ProductStockStatus::IN_STOCK,
			)
		);

		$fixtures->get_variation_product(
			$product_id,
			array(
				'pa_color' => 'blue-slug',
			),
			array(
				'regular_price' => 10,
				'stock_status'  => ProductStockStatus::IN_STOCK,
			)
		);

		\WC_Product_Variable::sync( $product_id );

		$variable_product = wc_get_product( $product_id );

		$this->assertInstanceOf( \WC_Product_Variable::class, $variable_product );

		return $variable_product;
	}

	/**
	 * Render the variation selector attribute block with the given inner block markup.
	 *
	 * @param \WC_Product_Variable $variable_product  Variable product to use as context.
	 * @param string               $inner_blocks_markup Inner blocks markup.
	 * @return string Rendered block output.
	 */
	private function render_variation_selector_attribute( \WC_Product_Variable $variable_product, string $inner_blocks_markup ): string {
		global $product;

		$original_product = $product;
		$product          = $variable_product;

		$block_markup = sprintf(
			'<!-- wp:woocommerce/add-to-cart-with-options-variation-selector-attribute -->%s<!-- /wp:woocommerce/add-to-cart-with-options-variation-selector-attribute -->',
			$inner_blocks_markup
		);

		try {
			return do_blocks( $block_markup );
		} finally {
			$product = $original_product;
		}
	}

	/**
	 * Get block markup for the attribute name inner block.
	 *
	 * @return string
	 */
	private function get_attribute_name_block_markup(): string {
		return '<!-- wp:woocommerce/add-to-cart-with-options-variation-selector-attribute-name /-->';
	}

	/**
	 * Block markup for the Chips inner block (variation selector default).
	 *
	 * @return string
	 */
	private function get_chips_block_markup(): string {
		return '<!-- wp:woocommerce/product-filter-chips /-->';
	}

	/**
	 * Register an inner block that writes the attribute terms context it receives into the markup.
	 *
	 * WC_Unit_Test_Case restores the block type registry after each test.
	 */
	private function register_attribute_terms_probe(): void {
		$this->replace_block_type(
			self::ATTRIBUTE_TERMS_PROBE_BLOCK,
			static fn () => register_block_type(
				self::ATTRIBUTE_TERMS_PROBE_BLOCK,
				array(
					'uses_context'    => array( 'woocommerce/attributeTerms' ),
					'render_callback' => static function ( $attributes, $content, $block ) {
						unset( $attributes, $content ); // Avoid parameter not used PHPCS errors.

						return sprintf(
							'<span data-attribute-terms="%s"></span>',
							esc_attr( (string) wp_json_encode( $block->context['woocommerce/attributeTerms'] ?? array() ) )
						);
					},
				)
			)
		);
	}

	/**
	 * Block markup for the attribute terms probe inner block.
	 *
	 * @return string
	 */
	private function get_attribute_terms_probe_block_markup(): string {
		return sprintf( '<!-- wp:%s /-->', self::ATTRIBUTE_TERMS_PROBE_BLOCK );
	}

	/**
	 * Get block markup for the legacy Attribute Options inner block.
	 *
	 * @param array $attrs Legacy options block attributes.
	 * @return string
	 */
	private function get_legacy_options_block_markup( array $attrs ): string {
		if ( empty( $attrs ) ) {
			return '<!-- wp:woocommerce/add-to-cart-with-options-variation-selector-attribute-options /-->';
		}

		return sprintf(
			'<!-- wp:woocommerce/add-to-cart-with-options-variation-selector-attribute-options %s /-->',
			wp_json_encode( $attrs )
		);
	}
}
