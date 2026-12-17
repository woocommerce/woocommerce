<?php
/**
 * AbilityErrorCodeRule class file.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Testing\Tools\phpstan;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Reports a literal error code under src/Internal/Abilities that does not start with woocommerce_ability_: the code
 * of a new WP_Error, or a literal passed to a `$code` or `*_code` parameter of a call that can return a WP_Error.
 *
 * @implements Rule<CallLike>
 */
final class AbilityErrorCodeRule implements Rule {

	use AbilitiesPathTrait;

	private const PREFIX = 'woocommerce_ability_';

	/**
	 * Codes that WP_Ability returns itself. Core abilities repeat them so clients see one code per failure.
	 */
	private const WORDPRESS_CODES = array(
		'ability_invalid_input'            => true,
		'ability_invalid_output'           => true,
		'ability_invalid_permissions'      => true,
		'ability_invalid_execute_callback' => true,
		'ability_missing_input_schema'     => true,
	);

	/**
	 * Resolves the functions that calls name.
	 *
	 * @var ReflectionProvider
	 */
	private ReflectionProvider $reflection_provider;

	/**
	 * Takes the reflection provider that PHPStan injects.
	 *
	 * @param ReflectionProvider $reflection_provider Resolves the functions that calls name.
	 */
	public function __construct( ReflectionProvider $reflection_provider ) {
		$this->reflection_provider = $reflection_provider;
	}

	/**
	 * Node type this rule checks.
	 *
	 * @return string
	 */
	public function getNodeType(): string {
		return CallLike::class;
	}

	/**
	 * Report a literal error code that lacks the ability prefix.
	 *
	 * @param Node  $node  Call or instantiation node.
	 * @param Scope $scope Scope of the call.
	 * @return array
	 */
	public function processNode( Node $node, Scope $scope ): array {
		if ( ! $node instanceof CallLike || $node->isFirstClassCallable() || null === self::abilities_path( $scope ) ) {
			return array();
		}

		$errors = array();
		foreach ( $this->code_literals( $node, $scope ) as $literal ) {
			$code = $literal->value;
			if ( 0 === strpos( $code, self::PREFIX ) || isset( self::WORDPRESS_CODES[ $code ] ) ) {
				continue;
			}
			$errors[] = RuleErrorBuilder::message( sprintf( 'Ability error code "%s" does not start with %s. Name it %s<resource>_<reason>.', $code, self::PREFIX, self::PREFIX ) )
				->identifier( 'woocommerce.abilityErrorCode' )
				->line( $literal->getStartLine() )
				->build();
		}

		return $errors;
	}

	/**
	 * The string literals that the call passes as an error code.
	 *
	 * @param CallLike $node  Call or instantiation node.
	 * @param Scope    $scope Scope of the call.
	 * @return String_[]
	 */
	private function code_literals( CallLike $node, Scope $scope ): array {
		$args = $node->getArgs();

		if ( $node instanceof New_ ) {
			$first       = $args[0] ?? null;
			$is_wp_error = $node->class instanceof Name && 'WP_Error' === $scope->resolveName( $node->class );

			return $is_wp_error && $first instanceof Arg && $first->value instanceof String_ ? array( $first->value ) : array();
		}

		$acceptor = $this->parameters_acceptor( $node, $scope );
		if ( null === $acceptor || ( new ObjectType( 'WP_Error' ) )->isSuperTypeOf( $acceptor->getReturnType() )->no() ) {
			return array();
		}

		$parameters = $acceptor->getParameters();
		$literals   = array();
		foreach ( $args as $position => $arg ) {
			$name = null !== $arg->name ? $arg->name->toString() : ( isset( $parameters[ $position ] ) ? $parameters[ $position ]->getName() : '' );
			if ( $arg->value instanceof String_ && ( 'code' === $name || '_code' === substr( $name, -5 ) ) ) {
				$literals[] = $arg->value;
			}
		}

		return $literals;
	}

	/**
	 * The signature of the function or method that the call names.
	 *
	 * @param CallLike $node  Call node.
	 * @param Scope    $scope Scope of the call.
	 * @return ParametersAcceptor|null Null when the callee cannot be resolved.
	 */
	private function parameters_acceptor( CallLike $node, Scope $scope ): ?ParametersAcceptor {
		$variants = null;
		if ( $node instanceof FuncCall && $node->name instanceof Name && $this->reflection_provider->hasFunction( $node->name, $scope ) ) {
			$variants = $this->reflection_provider->getFunction( $node->name, $scope )->getVariants();
		} elseif ( $node instanceof MethodCall && $node->name instanceof Identifier ) {
			$method   = $scope->getMethodReflection( $scope->getType( $node->var ), $node->name->toString() );
			$variants = null !== $method ? $method->getVariants() : null;
		} elseif ( $node instanceof StaticCall && $node->class instanceof Name && $node->name instanceof Identifier ) {
			$method   = $scope->getMethodReflection( $scope->resolveTypeByName( $node->class ), $node->name->toString() );
			$variants = null !== $method ? $method->getVariants() : null;
		}

		return null !== $variants ? ParametersAcceptorSelector::selectFromArgs( $scope, $node->getArgs(), $variants ) : null;
	}
}
