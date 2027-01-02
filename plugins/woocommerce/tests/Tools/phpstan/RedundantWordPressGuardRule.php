<?php
/**
 * RedundantWordPressGuardRule class file.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Testing\Tools\phpstan;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports function_exists() checks on WordPress functions that the minimum supported WordPress
 * version defines before any plugin file is included, so the check is always true.
 *
 * Functions WordPress loads only on demand (wp-admin/includes), after plugins (pluggable.php) or
 * only on multisite are not in the list, so guards on them are left alone.
 *
 * @implements Rule<FuncCall>
 */
final class RedundantWordPressGuardRule implements Rule {

	/**
	 * Lowercased function names, as keys.
	 *
	 * @var array<string, true>
	 */
	private array $functions;

	/**
	 * WordPress version the function list was generated from.
	 *
	 * @var string
	 */
	private string $wordpress_version;

	/**
	 * Load the generated list of always-loaded WordPress functions.
	 *
	 * @param string|null $list_file List file; defaults to the generated one next to this class.
	 */
	public function __construct( ?string $list_file = null ) {
		$list = require $list_file ?? __DIR__ . '/always-loaded-wordpress-functions.php';

		$this->functions         = array_fill_keys( $list['functions'], true );
		$this->wordpress_version = $list['wordpress_version'];
	}

	/**
	 * Node type this rule checks.
	 *
	 * @return string
	 */
	public function getNodeType(): string {
		return FuncCall::class;
	}

	/**
	 * Report the call when it is a function_exists() check on an always-loaded WordPress function.
	 *
	 * @param Node  $node  Function call node.
	 * @param Scope $scope Scope of the call.
	 * @return array
	 */
	public function processNode( Node $node, Scope $scope ): array {
		if ( ! $node->name instanceof Name || 'function_exists' !== $node->name->toLowerString() ) {
			return array();
		}

		$args = $node->getArgs();
		if ( array() === $args ) {
			return array();
		}

		$names = $scope->getType( $args[0]->value )->getConstantStrings();
		if ( 1 !== count( $names ) ) {
			return array();
		}

		$function = ltrim( $names[0]->getValue(), '\\' );
		if ( ! isset( $this->functions[ strtolower( $function ) ] ) ) {
			return array();
		}

		return array(
			RuleErrorBuilder::message( sprintf( 'Redundant guard: WordPress %1$s defines %2$s() before plugins load, so function_exists() is always true.', $this->wordpress_version, $function ) )
				->identifier( 'woocommerce.redundantWordPressGuard' )
				->build(),
		);
	}
}
