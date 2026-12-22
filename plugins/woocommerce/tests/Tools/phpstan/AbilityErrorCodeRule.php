<?php
/**
 * AbilityErrorCodeRule class file.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Testing\Tools\phpstan;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Reports a literal error code in Core ability code that is neither woocommerce_<resource>_<reason>, for a resource
 * of ExtensibleAbilitiesResource, nor woocommerce_ability_<reason> for a failure that names no resource. It checks
 * the code of a new WP_Error, and a literal passed to a `$code` or `*_code` parameter of a call that can return a
 * WP_Error.
 *
 * @implements Rule<CallLike>
 */
final class AbilityErrorCodeRule implements Rule {

	use AbilitiesPathTrait;

	private const PREFIX = 'woocommerce_';

	private const ABILITY_PREFIX = 'woocommerce_ability_';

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
	 * Report a literal error code that names no resource, or names one after the ability prefix.
	 *
	 * @param Node  $node  Call or instantiation node.
	 * @param Scope $scope Scope of the call.
	 * @return array
	 */
	public function processNode( Node $node, Scope $scope ): array {
		if ( ! $node instanceof CallLike || $node->isFirstClassCallable() || ! self::is_ability_code( $scope ) ) {
			return array();
		}

		$errors = array();
		foreach ( $this->code_args( $node, $scope ) as $arg ) {
			foreach ( $scope->getType( $arg->value )->getConstantStrings() as $constant ) {
				$message = self::code_error( $constant->getValue() );
				if ( null === $message ) {
					continue;
				}
				$errors[] = RuleErrorBuilder::message( $message )
					->identifier( 'woocommerce.abilityErrorCode' )
					->line( $arg->getStartLine() )
					->build();
			}
		}

		return $errors;
	}

	/**
	 * Why the code breaks the naming scheme.
	 *
	 * @param string $code Literal error code.
	 * @return string|null Null when the code follows the scheme.
	 */
	private static function code_error( string $code ): ?string {
		if ( isset( self::WORDPRESS_CODES[ $code ] ) ) {
			return null;
		}

		if ( 0 === strpos( $code, self::ABILITY_PREFIX ) ) {
			$reason   = substr( $code, strlen( self::ABILITY_PREFIX ) );
			$resource = self::leading_resource( $reason );

			return null === $resource ? null : sprintf( 'Ability error code "%s" names the %s resource after %s. Name it %s%s.', $code, $resource, self::ABILITY_PREFIX, self::PREFIX, $reason );
		}

		if ( 0 === strpos( $code, self::PREFIX ) && null !== self::leading_resource( substr( $code, strlen( self::PREFIX ) ) ) ) {
			return null;
		}

		return sprintf( 'Ability error code "%s" starts with neither %s<resource>_, for a resource of ExtensibleAbilitiesResource, nor %s.', $code, self::PREFIX, self::ABILITY_PREFIX );
	}

	/**
	 * The longest resource that the code part starts with, so `product_term_` is not read as `product_`.
	 *
	 * @param string $part Code without its prefix.
	 * @return string|null
	 */
	private static function leading_resource( string $part ): ?string {
		$match = null;
		foreach ( ExtensibleAbilitiesResource::get_all() as $resource ) {
			if ( 0 === strpos( $part, $resource . '_' ) && strlen( $resource ) > strlen( (string) $match ) ) {
				$match = $resource;
			}
		}

		return $match;
	}

	/**
	 * The arguments that the call passes as an error code; constants and concatenations resolve through their type.
	 *
	 * @param CallLike $node  Call or instantiation node.
	 * @param Scope    $scope Scope of the call.
	 * @return Arg[]
	 */
	private function code_args( CallLike $node, Scope $scope ): array {
		$args = $node->getArgs();

		if ( $node instanceof New_ ) {
			if ( ! $node->class instanceof Name || 'WP_Error' !== $scope->resolveName( $node->class ) ) {
				return array();
			}
			foreach ( $args as $position => $arg ) {
				if ( null !== $arg->name ? 'code' === $arg->name->toString() : 0 === $position ) {
					return array( $arg );
				}
			}

			return array();
		}

		$acceptor = $this->parameters_acceptor( $node, $scope );
		if ( null === $acceptor || ( new ObjectType( 'WP_Error' ) )->isSuperTypeOf( $acceptor->getReturnType() )->no() ) {
			return array();
		}

		$parameters = $acceptor->getParameters();
		$code_args  = array();
		foreach ( $args as $position => $arg ) {
			$name = null !== $arg->name ? $arg->name->toString() : ( isset( $parameters[ $position ] ) ? $parameters[ $position ]->getName() : '' );
			if ( 'code' === $name || '_code' === substr( $name, -5 ) ) {
				$code_args[] = $arg;
			}
		}

		return $code_args;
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
