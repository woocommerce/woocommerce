<?php
/**
 * Open Graph description formatting.
 *
 * @package WooCommerce
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\StructuredData;

defined( 'ABSPATH' ) || exit;

/**
 * Cleans text for an Open Graph description.
 *
 * @internal
 */
class OpenGraphDescription {
	/**
	 * Remove markup and normalize whitespace.
	 *
	 * Non-string values are treated as an empty description.
	 *
	 * @since 11.4.0
	 *
	 * @param mixed $description Source text.
	 * @return string
	 */
	public function clean( $description ): string {
		if ( ! is_string( $description ) ) {
			return '';
		}

		$description = wp_strip_all_tags( strip_shortcodes( $description ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', $description ) );
	}
}
