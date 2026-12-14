<?php
namespace Automattic\WooCommerce\SubscriptionsEngine\Api;

defined( 'ABSPATH' ) || exit;

/** Remove a consumer's records when the consumer explicitly requests erasure. */
final class OwnerData {
	public static function is_installed(): bool {
		return \Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\OwnerData::tables_exist();
	}

	public static function delete( string $extension_slug ): void {
		if ( '' === $extension_slug || sanitize_key( $extension_slug ) !== $extension_slug ) {
			throw new \InvalidArgumentException( 'A valid extension slug is required.' );
		}
		\Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\OwnerData::delete( $extension_slug );
	}
}
