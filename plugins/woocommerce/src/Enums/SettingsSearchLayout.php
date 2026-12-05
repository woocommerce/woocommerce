<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum class for the possible values of the 'woocommerce_settings_search_layout' option.
 *
 * @since 11.5.0
 */
final class SettingsSearchLayout {
	/**
	 * All the results in one list.
	 *
	 * @var string
	 */
	public const FLAT_LIST = 'list';

	/**
	 * The results of each page put together by settings tab, under the name of the tab.
	 *
	 * @var string
	 */
	public const GROUPED_BY_TAB = 'grouped';
}
