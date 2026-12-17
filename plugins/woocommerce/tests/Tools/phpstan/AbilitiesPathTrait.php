<?php
/**
 * AbilitiesPathTrait trait file.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Testing\Tools\phpstan;

use PHPStan\Analyser\Scope;

/**
 * Locates the analysed file within src/Internal/Abilities, so the ability rules leave other code alone.
 */
trait AbilitiesPathTrait {

	/**
	 * Path relative to src/Internal/Abilities, with forward slashes, of the file that holds the node. For trait code that is the trait file, not the file of the class using it.
	 *
	 * @param Scope $scope Scope of the node.
	 * @return string|null Null when the file is outside src/Internal/Abilities.
	 */
	private static function abilities_path( Scope $scope ): ?string {
		$trait  = $scope->getTraitReflection();
		$marker = '/src/Internal/Abilities/';
		$file   = str_replace( '\\', '/', (string) ( null !== $trait ? $trait->getFileName() : $scope->getFile() ) );
		$offset = strrpos( $file, $marker );

		return false === $offset ? null : (string) substr( $file, $offset + strlen( $marker ) );
	}

	/**
	 * Whether the analysed file is in src/Internal/Abilities/Domain, where the Core abilities live.
	 *
	 * @param Scope $scope Scope of the node.
	 * @return bool
	 */
	private static function is_in_domain( Scope $scope ): bool {
		$path = self::abilities_path( $scope );

		return null !== $path && 0 === strpos( $path, 'Domain/' );
	}
}
