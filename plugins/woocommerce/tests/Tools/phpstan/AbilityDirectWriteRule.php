<?php
/**
 * AbilityDirectWriteRule class file.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Testing\Tools\phpstan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Reports a Core ability that writes post, user or term meta, posts, or tables directly, which skips the
 * hooks that WC_Data objects and WooCommerce functions fire. Options are left alone.
 *
 * @implements Rule<CallLike>
 */
final class AbilityDirectWriteRule implements Rule {

	use AbilitiesPathTrait;

	private const FUNCTIONS = array(
		'add_post_meta'    => true,
		'update_post_meta' => true,
		'delete_post_meta' => true,
		'add_user_meta'    => true,
		'update_user_meta' => true,
		'delete_user_meta' => true,
		'add_term_meta'    => true,
		'update_term_meta' => true,
		'delete_term_meta' => true,
		'wp_insert_post'   => true,
		'wp_update_post'   => true,
		'wp_delete_post'   => true,
		'wp_trash_post'    => true,
		'add_metadata'     => true,
		'update_metadata'  => true,
		'delete_metadata'  => true,
	);

	private const WPDB_METHODS = array(
		'insert'  => true,
		'update'  => true,
		'delete'  => true,
		'replace' => true,
		'query'   => true,
	);

	/**
	 * Node type this rule checks.
	 *
	 * @return string
	 */
	public function getNodeType(): string {
		return CallLike::class;
	}

	/**
	 * Report a direct write function or wpdb write in an ability.
	 *
	 * @param Node  $node  Call node.
	 * @param Scope $scope Scope of the call.
	 * @return array
	 */
	public function processNode( Node $node, Scope $scope ): array {
		if ( ! self::is_ability_write_code( $scope ) ) {
			return array();
		}

		$call = $this->direct_write( $node, $scope );
		if ( null === $call ) {
			return array();
		}

		return array(
			RuleErrorBuilder::message( sprintf( 'Ability writes with %s. Write through the WC_Data object or WooCommerce function that owns the data, so its hooks fire.', $call ) )
				->identifier( 'woocommerce.abilityDirectWrite' )
				->build(),
		);
	}

	/**
	 * The name of the write the call makes.
	 *
	 * @param Node  $node  Call node.
	 * @param Scope $scope Scope of the call.
	 * @return string|null Null when the call does not write directly.
	 */
	private function direct_write( Node $node, Scope $scope ): ?string {
		if ( $node instanceof FuncCall && $node->name instanceof Name ) {
			$name = $node->name->toLowerString();
			return isset( self::FUNCTIONS[ $name ] ) ? $name . '()' : null;
		}

		if ( $node instanceof MethodCall && $node->name instanceof Identifier ) {
			$method = $node->name->toLowerString();
			if ( isset( self::WPDB_METHODS[ $method ] ) && self::is_wpdb( $node->var, $scope ) ) {
				return '$wpdb->' . $method . '()';
			}
		}

		return null;
	}

	/**
	 * Whether the expression is the database object. PHPStan types a `global $wpdb` as mixed, so the name counts unless the type is a known object.
	 *
	 * @param Expr  $expr  Object the method is called on.
	 * @param Scope $scope Scope of the call.
	 * @return bool
	 */
	private static function is_wpdb( Expr $expr, Scope $scope ): bool {
		$type = $scope->getType( $expr );
		if ( ( new ObjectType( 'wpdb' ) )->isSuperTypeOf( $type )->yes() || in_array( 'wpdb', array_map( 'strtolower', $type->getObjectClassNames() ), true ) ) {
			return true;
		}

		return ! $type->isObject()->yes() && $expr instanceof Variable && 'wpdb' === $expr->name;
	}
}
