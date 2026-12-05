<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum for the parts of the settings that a settings search can be limited to.
 *
 * @since 11.6.0
 */
enum SettingsSearchScope: string {
	/**
	 * Everything.
	 */
	case ALL = 'all';

	/**
	 * The names of the settings tabs.
	 */
	case TAB = 'tab';

	/**
	 * The names of the sections.
	 */
	case SECTION = 'section';

	/**
	 * The names of the groups of settings.
	 */
	case GROUP = 'group';

	/**
	 * The titles of the settings.
	 */
	case TITLE = 'title';

	/**
	 * The descriptions of settings and groups.
	 */
	case DESCRIPTION = 'description';
}
