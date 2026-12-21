<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum for how a settings search returns the places where the searched words were found.
 *
 * @since 11.6.0
 */
enum SettingsSearchHighlights: string {
	/**
	 * They are not returned.
	 */
	case NONE = 'none';

	/**
	 * As offsets in UTF-16 code units, the ones that strings use in JavaScript.
	 */
	case UTF16_CODE_UNITS = 'utf16-code-units';

	/**
	 * As offsets in characters (Unicode code points), the ones that the mb_* functions use in PHP.
	 */
	case CHARACTERS = 'characters';
}
