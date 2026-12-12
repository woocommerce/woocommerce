<?php
/**
 * Bootstrap for the PHPStan extension tests. PHPStan reflects test fixtures only through registered autoloaders.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/../../../vendor/autoload.php';

spl_autoload_register(
	function ( string $class_name ): void {
		if ( 'WC_Data_Store' === $class_name ) {
			require_once __DIR__ . '/data/stubs.php';
		}
	}
);
