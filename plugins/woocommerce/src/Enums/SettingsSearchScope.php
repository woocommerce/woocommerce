<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum class for the parts of the settings that a settings search can be limited to.
 *
 * @since 11.5.0
 */
final class SettingsSearchScope {
	/**
	 * Everything.
	 *
	 * @var string
	 */
	public const ALL = 'all';

	/**
	 * The names of the settings tabs.
	 *
	 * @var string
	 */
	public const TAB = 'tab';

	/**
	 * The names of the sections.
	 *
	 * @var string
	 */
	public const SECTION = 'section';

	/**
	 * The names of the groups of settings.
	 *
	 * @var string
	 */
	public const GROUP = 'group';

	/**
	 * The titles of the settings.
	 *
	 * @var string
	 */
	public const TITLE = 'title';

	/**
	 * The descriptions of settings and groups.
	 *
	 * @var string
	 */
	public const DESCRIPTION = 'description';
}
