<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum class for the possible values of the 'woocommerce_settings_search_filter_links' option.
 *
 * @since 11.5.0
 */
final class SettingsSearchFilterLinks {
	/**
	 * Links that narrow down the results to one settings tab.
	 *
	 * @var string
	 */
	public const BY_TAB = 'tab';

	/**
	 * Links that narrow down the results to one kind of result.
	 *
	 * @var string
	 */
	public const BY_KIND = 'kind';

	/**
	 * No filter links.
	 *
	 * @var string
	 */
	public const NONE = 'none';
}
