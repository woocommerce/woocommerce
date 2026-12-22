<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Blocks\BlockTypes;

/**
 * Gives a product filter block the selected items it passes to its inner blocks.
 *
 * @since 11.5.0
 * @internal
 */
trait ProductFilterSelectedItemsTrait {

	/**
	 * Get the filter's active values from the URL as selected items.
	 *
	 * Inner blocks use them to know what is selected, even when an active value has no option in the list,
	 * for example an attribute term with no products left.
	 *
	 * @param array  $filter_params Filter params from the URL.
	 * @param string $type          The filter type, such as "attribute/color".
	 * @return array Selected items.
	 */
	private function get_selected_items( array $filter_params, string $type ): array {
		$selected_items = array();

		foreach ( $this->prepare_selected_filters( array(), $filter_params ) as $active_filter ) {
			if ( ( $active_filter['type'] ?? '' ) !== $type ) {
				continue;
			}

			$selected_items[] = array(
				'id'       => $type . '-' . $active_filter['value'],
				'label'    => $active_filter['label'] ?? $active_filter['activeLabel'],
				'value'    => $active_filter['value'],
				'type'     => $type,
				'selected' => true,
			);
		}

		return $selected_items;
	}
}
