<?php
/**
 * AbilityErrorCodeRuleTest class file.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Testing\Tools\phpstan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * Tests for AbilityErrorCodeRule.
 *
 * @extends RuleTestCase<AbilityErrorCodeRule>
 */
final class AbilityErrorCodeRuleTest extends RuleTestCase {

	/**
	 * Rule under test.
	 *
	 * @return Rule
	 */
	protected function getRule(): Rule {
		return new AbilityErrorCodeRule( self::createReflectionProvider() );
	}

	/**
	 * @testdox Literal codes without the ability prefix are reported in new WP_Error and in code parameters of calls that return a WP_Error.
	 */
	public function test_reports_codes_without_prefix(): void {
		$message = 'Ability error code "%s" does not start with woocommerce_ability_. Name it woocommerce_ability_<resource>_<reason>.';

		$this->analyse(
			array( __DIR__ . '/data/src/Internal/Abilities/Domain/ErrorCodes.php' ),
			array(
				array( sprintf( $message, 'woocommerce_product_not_found' ), 9 ),
				array( sprintf( $message, 'error' ), 10 ),
				array( sprintf( $message, 'woocommerce_payment_gateway_not_found' ), 35 ),
				array( sprintf( $message, 'woocommerce_product_create_failed' ), 36 ),
				array( sprintf( $message, 'product_failed' ), 37 ),
				array( sprintf( $message, 'failed' ), 38 ),
				array( sprintf( $message, 'woocommerce_product_not_found' ), 48 ),
				array( sprintf( $message, 'woocommerce_concatenated' ), 49 ),
				array( sprintf( $message, 'woocommerce_product_not_found' ), 56 ),
			)
		);
	}

	/**
	 * @testdox The src/Abilities framework and the agent readiness ability classes are checked.
	 */
	public function test_reports_codes_in_the_framework_and_readiness_abilities(): void {
		$message = 'Ability error code "%s" does not start with woocommerce_ability_. Name it woocommerce_ability_<resource>_<reason>.';

		$this->analyse(
			array(
				__DIR__ . '/data/src/Abilities/FrameworkRules.php',
				__DIR__ . '/data/src/Internal/AgentReadiness/ReadinessRulesAbility.php',
			),
			array(
				array( sprintf( $message, 'woocommerce_after_complete_failed' ), 7 ),
				array( sprintf( $message, 'woocommerce_agent_readiness_product_not_found' ), 7 ),
			)
		);
	}

	/**
	 * @testdox Code outside ability code, including agent readiness classes that are not abilities, is not checked.
	 */
	public function test_ignores_code_outside_abilities(): void {
		$this->analyse(
			array(
				__DIR__ . '/data/outside/ability-rules.php',
				__DIR__ . '/data/src/Internal/AgentReadiness/ReadinessRulesController.php',
			),
			array()
		);
	}
}
