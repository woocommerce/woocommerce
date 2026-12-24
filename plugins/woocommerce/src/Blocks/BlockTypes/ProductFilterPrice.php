<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Blocks\BlockTypes;

use Automattic\WooCommerce\Blocks\BlockTypes\ProductCollection\Utils as ProductCollectionUtils;
use Automattic\WooCommerce\Internal\ProductFilters\FilterDataProvider;
use Automattic\WooCommerce\Internal\ProductFilters\QueryClauses;
use WP_Block;

/**
 * Product Filter: Price Block.
 */
final class ProductFilterPrice extends AbstractBlock {

	use EnableBlockJsonAssetsTrait;

	/**
	 * Block name.
	 *
	 * @var string
	 */
	protected $block_name = 'product-filter-price';

	const MIN_PRICE_QUERY_VAR = 'min_price';
	const MAX_PRICE_QUERY_VAR = 'max_price';

	/**
	 * The most price ranges the shop shows. The editor stops adding ranges at the same number.
	 */
	private const MAX_PRICE_RANGES = 10;

	/**
	 * Initialize this block type.
	 *
	 * - Hook into WP lifecycle.
	 * - Register the block with WordPress.
	 */
	protected function initialize() {
		parent::initialize();

		add_filter( 'woocommerce_blocks_product_filters_selected_items', array( $this, 'prepare_selected_filters' ), 10, 2 );
	}

	/**
	 * Prepare the active filter items.
	 *
	 * @param array $items  The active filter items.
	 * @param array $params The query param parsed from the URL.
	 * @return array Active filters items.
	 */
	public function prepare_selected_filters( $items, $params ) {
		$min_price           = intval( $params[ self::MIN_PRICE_QUERY_VAR ] ?? 0 );
		$max_price           = intval( $params[ self::MAX_PRICE_QUERY_VAR ] ?? 0 );
		$formatted_min_price = $min_price ? html_entity_decode( wp_strip_all_tags( wc_price( $min_price, array( 'decimals' => 0 ) ) ) ) : null;
		$formatted_max_price = $max_price ? html_entity_decode( wp_strip_all_tags( wc_price( $max_price, array( 'decimals' => 0 ) ) ) ) : null;

		if ( ! $formatted_min_price && ! $formatted_max_price ) {
			return $items;
		}

		$item = array(
			'type' => 'price',
		);

		if ( $formatted_min_price && $formatted_max_price ) {
			$item['activeLabel'] = sprintf(
				/* translators: %1$s and %2$s are the formatted minimum and maximum prices respectively. */
				__( 'Price: %1$s - %2$s', 'woocommerce' ),
				$formatted_min_price,
				$formatted_max_price
			);
			$item['value'] = "{$min_price}|{$max_price}";
		}

		if ( ! $formatted_min_price ) {
			/* translators: %s is the formatted maximum price. */
			$item['activeLabel'] = sprintf( __( 'Price: Up to %s', 'woocommerce' ), $formatted_max_price );
			$item['value']       = "|{$max_price}";
		}

		if ( ! $formatted_max_price ) {
			/* translators: %s is the formatted minimum price. */
			$item['activeLabel'] = sprintf( __( 'Price: %s & up', 'woocommerce' ), $formatted_min_price );
			$item['value']       = "{$min_price}|";
		}

		$items[] = $item;

		return $items;
	}



	/**
	 * Render the block.
	 *
	 * @param array    $attributes Block attributes.
	 * @param string   $content    Block content.
	 * @param WP_Block $block      Block instance.
	 * @return string Rendered block type output.
	 */
	protected function render( $attributes, $content, $block ) {
		// don't render if its admin, or ajax in progress.
		if ( is_admin() || wp_doing_ajax() ) {
			return '';
		}

		$price_range   = $this->get_filtered_price( $block );
		$min_range     = $price_range['min_price'] ?? 0;
		$max_range     = $price_range['max_price'] ?? 0;
		$filter_params = $block->context['filterParams'] ?? array();
		$min_price     = intval( $filter_params[ self::MIN_PRICE_QUERY_VAR ] ?? $min_range );
		$max_price     = intval( $filter_params[ self::MAX_PRICE_QUERY_VAR ] ?? $max_range );

		$formatted_min_price = html_entity_decode( wp_strip_all_tags( wc_price( $min_price, array( 'decimals' => 0 ) ) ) );
		$formatted_max_price = html_entity_decode( wp_strip_all_tags( wc_price( $max_price, array( 'decimals' => 0 ) ) ) );

		$filter_context = array(
			'currentMin' => $min_price,
			'currentMax' => $max_price,
			'min'        => $min_range,
			'max'        => $max_range,
		);

		$wrapper_attributes = array(
			'data-wp-interactive' => 'woocommerce/product-filters',
			'data-wp-key'         => wp_unique_prefixed_id( $this->get_full_block_name() ),
		);

		wp_interactivity_config(
			'woocommerce/product-filters',
			array(
				'activePriceLabelTemplates' => array(
					/* translators: {{min}} and {{max}} are the formatted minimum and maximum prices respectively. */
					'minAndMax' => __( 'Price: {{min}} - {{max}}', 'woocommerce' ),
					/* translators: {{max}} is the formatted maximum price. */
					'maxOnly'   => __( 'Price: Up to {{max}}', 'woocommerce' ),
					/* translators: {{min}} is the formatted minimum price. */
					'minOnly'   => __( 'Price: {{min}} & up', 'woocommerce' ),
				),
			)
		);

		wp_interactivity_state(
			'woocommerce/product-filters',
			array(
				'formattedMinPrice' => $formatted_min_price,
				'formattedMaxPrice' => $formatted_max_price,
				'minPrice'          => $min_price,
				'maxPrice'          => $max_price,
			)
		);

		// Build ranges only for a block that reads them, such as a List or Dropdown, so the Slider stays the default.
		$is_range_style = $this->has_items_block( $block->inner_blocks );
		$range_items    = $is_range_style ? $this->get_price_range_items( $attributes, $block, $filter_params ) : array();
		$items_context  = array(
			'items'          => $range_items,
			'selectionMode'  => 'single',
			'storeNamespace' => 'woocommerce/product-filters',
			'groupLabel'     => __( 'Price', 'woocommerce' ),
		);

		$context = array(
			'filterType' => 'price',
			'minRange'   => $min_range,
			'maxRange'   => $max_range,
		);
		if ( $is_range_style ) {
			/* translators: {{label}} is the price range label, such as "$10 - $25". */
			$context['activeLabelTemplate'] = __( 'Price: {{label}}', 'woocommerce' );
			$context['items']               = $range_items;
			$context['selectionMode']       = 'single';
		}
		$wrapper_attributes['data-wp-context'] = wp_json_encode( $context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP );

		$is_empty            = $is_range_style ? empty( $range_items ) : ( $min_range === $max_range || ! $max_range );
		$product_filters_key = $block->context['productFiltersKey'] ?? '';
		if ( is_string( $product_filters_key ) && '' !== $product_filters_key ) {
			$state = wp_interactivity_state( 'woocommerce/product-filters' );
			$state['filterEmptyStates'][ $product_filters_key ][] = $is_empty;
			wp_interactivity_state( 'woocommerce/product-filters', $state );
		}

		if ( $is_empty ) {
			$wrapper_attributes['hidden'] = true;
			$wrapper_attributes['class']  = 'wc-block-product-filter--hidden';
			return sprintf(
				'<div %1$s>%2$s</div>',
				get_block_wrapper_attributes( $wrapper_attributes ),
				array_reduce(
					$block->parsed_block['innerBlocks'],
					function ( $carry, $parsed_block ) {
						$carry .= render_block( $parsed_block );
						return $carry;
					},
					''
				)
			);
		}

		return sprintf(
			'<div %1$s>%2$s</div>',
			get_block_wrapper_attributes( $wrapper_attributes ),
			array_reduce(
				$block->parsed_block['innerBlocks'],
				function ( $carry, $parsed_block ) use ( $filter_context, $items_context ) {
					$carry .= ( new \WP_Block(
						$parsed_block,
						array(
							'woocommerce/rangeInput'      => $filter_context,
							'woocommerce/selectableItems' => $items_context,
						)
					) )->render();
					return $carry;
				},
				''
			)
		);
	}

	/**
	 * Check whether any of the blocks, or the blocks inside them, reads the selectable items.
	 * It skips other filters, found by the filterParams context they read, because their blocks belong to them.
	 *
	 * @param iterable $blocks Blocks to check.
	 * @return bool
	 */
	private function has_items_block( iterable $blocks ): bool {
		foreach ( $blocks as $inner_block ) {
			$uses_context = $inner_block->block_type ? $inner_block->block_type->uses_context : array();
			if ( in_array( 'woocommerce/selectableItems', $uses_context, true ) ) {
				return true;
			}
			if ( ! in_array( 'filterParams', $uses_context, true ) && $this->has_items_block( $inner_block->inner_blocks ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build the list of price ranges shoppers can select.
	 *
	 * A range with no products is hidden, unless the shopper selected it.
	 *
	 * @param array    $attributes    Block attributes.
	 * @param WP_Block $block         Block instance.
	 * @param array    $filter_params Filter params from the URL.
	 * @return array Selectable items.
	 */
	private function get_price_range_items( array $attributes, WP_Block $block, array $filter_params ): array {
		$ranges = self::get_price_ranges( $attributes['priceRanges'] ?? array() );
		if ( empty( $ranges ) || ! isset( $block->context['filterParams'] ) ) {
			return array();
		}

		$container   = wc_get_container();
		$counts      = $container->get( FilterDataProvider::class )->with( $container->get( QueryClauses::class ) )->get_price_range_counts( $this->get_query_vars_without_price( $block ), $ranges );
		$current     = self::get_price_range_value( intval( $filter_params[ self::MIN_PRICE_QUERY_VAR ] ?? 0 ), intval( $filter_params[ self::MAX_PRICE_QUERY_VAR ] ?? 0 ) );
		$show_counts = ! empty( $attributes['showCounts'] );
		$items       = array();

		foreach ( $ranges as $index => $range ) {
			$value    = self::get_price_range_value( $range['min'], $range['max'] );
			$selected = $value === $current;
			$count    = $counts[ $index ] ?? 0;

			if ( ! $count && ! $selected ) {
				continue;
			}

			$label = self::get_price_range_label( $range['min'], $range['max'] );
			$item  = array(
				'id'        => 'price-' . str_replace( '|', '-', $value ),
				'label'     => $label,
				'ariaLabel' => $label,
				'value'     => $value,
				'selected'  => $selected,
				'type'      => 'price',
			);

			if ( $show_counts ) {
				$item['count'] = $count;
			}

			$items[] = $item;
		}

		return $items;
	}

	/**
	 * Turn the prices where ranges end, such as [10, 25, 50], into ranges: up to 10, 10 to 25, 25 to 50, and 50 and up.
	 *
	 * @param mixed $split_points Prices where each range ends, saved in the block.
	 * @return array List of ranges with int `min` and `max` keys, where 0 means no limit.
	 */
	private static function get_price_ranges( $split_points ): array {
		$points = array_filter( is_array( $split_points ) ? $split_points : array(), 'is_numeric' );
		$points = array_values( array_unique( array_filter( array_map( 'intval', $points ), fn( int $point ): bool => $point > 0 ) ) );
		sort( $points );
		$points = array_slice( $points, 0, self::MAX_PRICE_RANGES - 1 );

		if ( empty( $points ) ) {
			return array();
		}

		$ranges = array();
		$min    = 0;
		foreach ( $points as $point ) {
			$ranges[] = array(
				'min' => $min,
				'max' => $point,
			);
			$min      = $point;
		}
		$ranges[] = array(
			'min' => $min,
			'max' => 0,
		);

		return $ranges;
	}

	/**
	 * Get the value of a range, such as "10|25". The active price filter uses the same form, so the selected range can be found.
	 *
	 * @param int $min Minimum price, 0 for none.
	 * @param int $max Maximum price, 0 for none.
	 * @return string
	 */
	private static function get_price_range_value( int $min, int $max ): string {
		if ( ! $min && ! $max ) {
			return '';
		}

		return ( $min ? $min : '' ) . '|' . ( $max ? $max : '' );
	}

	/**
	 * Get a range's label, such as "$10 - $25". The active filter chip uses the same words.
	 *
	 * @param int $min Minimum price, 0 for none.
	 * @param int $max Maximum price, 0 for none.
	 * @return string
	 */
	private static function get_price_range_label( int $min, int $max ): string {
		$format = fn( int $price ): string => html_entity_decode( wp_strip_all_tags( wc_price( $price, array( 'decimals' => 0 ) ) ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );

		if ( ! $min ) {
			/* translators: %s is the formatted maximum price. */
			return sprintf( __( 'Up to %s', 'woocommerce' ), $format( $max ) );
		}

		if ( ! $max ) {
			/* translators: %s is the formatted minimum price. */
			return sprintf( __( '%s & up', 'woocommerce' ), $format( $min ) );
		}

		/* translators: %1$s and %2$s are the formatted minimum and maximum prices respectively. */
		return sprintf( __( '%1$s - %2$s', 'woocommerce' ), $format( $min ), $format( $max ) );
	}

	/**
	 * Retrieve the price filter data for current block.
	 *
	 * @param WP_Block $block Block instance.
	 */
	private function get_filtered_price( $block ) {
		if ( ! isset( $block->context['filterParams'] ) ) {
			return array();
		}

		$container     = wc_get_container();
		$price_results = $container->get( FilterDataProvider::class )->with( $container->get( QueryClauses::class ) )->get_filtered_price( $this->get_query_vars_without_price( $block ) );

		return array(
			'min_price' => intval( floor( floatval( $price_results['min_price'] ?? 0 ) ) ),
			'max_price' => intval( ceil( floatval( $price_results['max_price'] ?? 0 ) ) ),
		);
	}

	/**
	 * Get the products this block shows, ignoring the price the shopper selected, so the slider and the range counts cover every price.
	 *
	 * @param WP_Block $block Block instance.
	 * @return array
	 */
	private function get_query_vars_without_price( WP_Block $block ): array {
		$query_vars = ProductCollectionUtils::get_query_vars( $block, 1 );

		unset( $query_vars['min_price'], $query_vars['max_price'] );

		if ( ! empty( $query_vars['meta_query'] ) ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$query_vars['meta_query'] = ProductCollectionUtils::remove_query_array( $query_vars['meta_query'], 'key', '_price' );
		}

		if ( isset( $query_vars['taxonomy'] ) && false !== strpos( $query_vars['taxonomy'], 'pa_' ) ) {
			unset(
				$query_vars['taxonomy'],
				$query_vars['term']
			);
		}

		return $query_vars;
	}
}
