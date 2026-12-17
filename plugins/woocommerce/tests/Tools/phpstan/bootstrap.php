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
		$files = array(
			'WC_Data_Store'                           => '/data/stubs.php',
			'Fixtures\\AbilityRules\\WritesTrait'     => '/data/src/Internal/Abilities/Domain/Traits/WritesTrait.php',
			'Fixtures\\AbilityRules\\WritesTraitUser' => '/data/src/Internal/Abilities/Domain/WritesTraitUser.php',
			'Fixtures\\AbilityRules\\ErrorHelpers'    => '/data/src/Internal/Abilities/Domain/ErrorCodes.php',
		);
		if ( isset( $files[ $class_name ] ) ) {
			require_once __DIR__ . $files[ $class_name ];
		}
	}
);
