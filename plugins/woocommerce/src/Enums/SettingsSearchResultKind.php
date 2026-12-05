<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum class for the kinds of things that the settings search finds.
 *
 * @since 11.5.0
 */
final class SettingsSearchResultKind {
	/**
	 * A settings tab.
	 *
	 * @var string
	 */
	public const TAB = 'tab';

	/**
	 * A section of a settings tab.
	 *
	 * @var string
	 */
	public const SECTION = 'section';

	/**
	 * A group of settings, with a heading of its own.
	 *
	 * @var string
	 */
	public const GROUP = 'group';

	/**
	 * A setting.
	 *
	 * @var string
	 */
	public const SETTING = 'setting';

	/**
	 * Anything else on a settings screen, registered by a search provider.
	 *
	 * @var string
	 */
	public const ITEM = 'item';

	/**
	 * Something that a settings screen offers to install, like a payment extension.
	 *
	 * @var string
	 */
	public const SUGGESTION = 'suggestion';
}
