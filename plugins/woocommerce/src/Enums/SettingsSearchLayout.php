<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum for the possible values of the 'woocommerce_settings_search_layout' option.
 *
 * @since 11.6.0
 */
enum SettingsSearchLayout: string {
	/**
	 * All the results in one list.
	 */
	case FLAT_LIST = 'list';

	/**
	 * The results of each page put together by settings tab, under the name of the tab.
	 */
	case GROUPED_BY_TAB = 'grouped';
}
