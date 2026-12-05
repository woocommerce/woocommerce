<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum for the kinds of things that the settings search finds.
 *
 * @since 11.6.0
 */
enum SettingsSearchResultKind: string {
	/**
	 * A settings tab.
	 */
	case TAB = 'tab';

	/**
	 * A section of a settings tab.
	 */
	case SECTION = 'section';

	/**
	 * A group of settings, with a heading of its own.
	 */
	case GROUP = 'group';

	/**
	 * A setting.
	 */
	case SETTING = 'setting';

	/**
	 * Anything else on a settings screen, registered by a search provider.
	 */
	case ITEM = 'item';

	/**
	 * Something that a settings screen offers to install, like a payment extension.
	 */
	case SUGGESTION = 'suggestion';
}
