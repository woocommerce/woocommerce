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
 * Locates the analysed file within src/, so the ability rules leave code that is not ability code alone.
 */
trait AbilitiesPathTrait {

	/**
	 * Path relative to src/, with forward slashes, of the file that holds the node. For trait code that is the trait file, not the file of the class using it.
	 *
	 * @param Scope $scope Scope of the node.
	 * @return string|null Null when the file is outside src/.
	 */
	private static function src_path( Scope $scope ): ?string {
		$trait  = $scope->getTraitReflection();
		$marker = '/src/';
		$file   = str_replace( '\\', '/', (string) ( null !== $trait ? $trait->getFileName() : $scope->getFile() ) );
		$offset = strrpos( $file, $marker );

		return false === $offset ? null : (string) substr( $file, $offset + strlen( $marker ) );
	}

	/**
	 * Whether the file is one of the ability classes in src/Internal/AgentReadiness; the rest of that directory serves wp-admin and REST.
	 *
	 * @param string $path Path relative to src/.
	 * @return bool
	 */
	private static function is_agent_readiness_ability( string $path ): bool {
		return 0 === strpos( $path, 'Internal/AgentReadiness/' ) && 'Ability.php' === substr( $path, -11 );
	}

	/**
	 * Whether the analysed file runs or registers Core abilities: src/Internal/Abilities, the src/Abilities framework, or an agent readiness ability.
	 *
	 * @param Scope $scope Scope of the node.
	 * @return bool
	 */
	private static function is_ability_code( Scope $scope ): bool {
		$path = self::src_path( $scope );

		return null !== $path && ( 0 === strpos( $path, 'Internal/Abilities/' ) || 0 === strpos( $path, 'Abilities/' ) || self::is_agent_readiness_ability( $path ) );
	}

	/**
	 * Whether the analysed file changes store data for a Core ability: src/Internal/Abilities/Domain, the src/Abilities framework, or an agent readiness ability.
	 *
	 * @param Scope $scope Scope of the node.
	 * @return bool
	 */
	private static function is_ability_write_code( Scope $scope ): bool {
		$path = self::src_path( $scope );

		return null !== $path && ( 0 === strpos( $path, 'Internal/Abilities/Domain/' ) || 0 === strpos( $path, 'Abilities/' ) || self::is_agent_readiness_ability( $path ) );
	}
}
