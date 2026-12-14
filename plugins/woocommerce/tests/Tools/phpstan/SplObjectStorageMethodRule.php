<?php
/**
 * SplObjectStorageMethodRule class file.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Testing\Tools\phpstan;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Reports calls to the SplObjectStorage methods that PHP 8.5 deprecates, and names the ArrayAccess
 * method to call instead.
 *
 * @implements Rule<MethodCall>
 */
final class SplObjectStorageMethodRule implements Rule {

	private const REPLACEMENTS = array(
		'contains' => 'offsetExists',
		'attach'   => 'offsetSet',
		'detach'   => 'offsetUnset',
	);

	/**
	 * Node type this rule checks.
	 *
	 * @return string
	 */
	public function getNodeType(): string {
		return MethodCall::class;
	}

	/**
	 * Report the call when it is a deprecated method of an SplObjectStorage.
	 *
	 * @param MethodCall $node  Method call node.
	 * @param Scope      $scope Scope of the call.
	 * @return array
	 */
	public function processNode( Node $node, Scope $scope ): array {
		if ( ! $node->name instanceof Identifier ) {
			return array();
		}

		$method = $node->name->toLowerString();
		if ( ! isset( self::REPLACEMENTS[ $method ] ) ) {
			return array();
		}

		$storage = new ObjectType( \SplObjectStorage::class );
		if ( ! $storage->isSuperTypeOf( $scope->getType( $node->var ) )->yes() ) {
			return array();
		}

		return array(
			RuleErrorBuilder::message( sprintf( 'SplObjectStorage::%1$s() is deprecated in PHP 8.5. Call %2$s() instead.', $method, self::REPLACEMENTS[ $method ] ) )
				->identifier( 'woocommerce.splObjectStorageMethod' )
				->build(),
		);
	}
}
