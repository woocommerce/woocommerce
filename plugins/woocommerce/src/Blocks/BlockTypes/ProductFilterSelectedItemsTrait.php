<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Blocks\BlockTypes;

/**
 * Keeps every active value of a product filter in the items it passes to its inner blocks.
 *
 * @since 11.5.0
 * @internal
 */
trait ProductFilterSelectedItemsTrait {

	/**
	 * Add the filter's active values that have no option in the list, as selected but hidden items.
	 *
	 * An active value can have no option, for example an attribute term with no products left or a price
	 * that matches no price range. Inner blocks still see it as selected, so "All" isn't shown as selected.
	 *
	 * @param array  $items         Items built from the filter's options.
	 * @param array  $filter_params Filter params from the URL.
	 * @param string $type          The filter type, such as "attribute/color".
	 * @return array Items with the missing active values added at the end.
	 */
	private function add_missing_selected_items( array $items, array $filter_params, string $type ): array {
		$values = array_column( $items, 'value' );

		foreach ( $this->prepare_selected_filters( array(), $filter_params ) as $active_filter ) {
			if ( ( $active_filter['type'] ?? '' ) !== $type || in_array( $active_filter['value'], $values, true ) ) {
				continue;
			}

			$items[] = array(
				'id'       => $type . '-' . $active_filter['value'],
				'label'    => $active_filter['label'] ?? $active_filter['activeLabel'],
				'value'    => $active_filter['value'],
				'selected' => true,
				'hidden'   => true,
				'type'     => $type,
			);
		}

		return $items;
	}
}
