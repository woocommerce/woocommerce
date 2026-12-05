<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum for the possible values of the 'woocommerce_settings_search_filter_links' option.
 *
 * @since 11.6.0
 */
enum SettingsSearchFilterLinks: string {
	/**
	 * Links that narrow down the results to one settings tab.
	 */
	case BY_TAB = 'tab';

	/**
	 * Links that narrow down the results to one kind of result.
	 */
	case BY_KIND = 'kind';

	/**
	 * No filter links.
	 */
	case NONE = 'none';
}
