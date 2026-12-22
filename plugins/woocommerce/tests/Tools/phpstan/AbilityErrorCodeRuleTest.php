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
	 * @testdox Codes that name no resource, or name one after woocommerce_ability_, are reported in new WP_Error and in code parameters of calls that return a WP_Error.
	 */
	public function test_reports_codes_outside_the_naming_scheme(): void {
		$no_resource = 'Ability error code "%s" starts with neither woocommerce_<resource>_, for a resource of ExtensibleAbilitiesResource, nor woocommerce_ability_.';
		$ability     = 'Ability error code "woocommerce_ability_%1$s" names the %2$s resource after woocommerce_ability_. Name it woocommerce_%1$s.';

		$this->analyse(
			array( __DIR__ . '/data/src/Internal/Abilities/Domain/ErrorCodes.php' ),
			array(
				array( sprintf( $ability, 'product_not_found', 'product' ), 8 ),
				array( sprintf( $no_resource, 'error' ), 10 ),
				array( sprintf( $no_resource, 'woocommerce_payment_gateway_not_found' ), 35 ),
				array( sprintf( $no_resource, 'product_failed' ), 37 ),
				array( sprintf( $no_resource, 'failed' ), 38 ),
				array( sprintf( $ability, 'product_not_found', 'product' ), 48 ),
				array( sprintf( $no_resource, 'woocommerce_concatenated' ), 49 ),
				array( sprintf( $ability, 'product_not_found', 'product' ), 56 ),
				array( sprintf( $ability, 'product_term_not_found', 'product_term' ), 61 ),
				array( sprintf( $no_resource, 'woocommerce_rest_product_invalid_id' ), 63 ),
				array( sprintf( $no_resource, 'woocommerce_products_not_found' ), 64 ),
			)
		);
	}

	/**
	 * @testdox The src/Abilities framework and the agent readiness ability classes are checked.
	 */
	public function test_reports_codes_in_the_framework_and_readiness_abilities(): void {
		$message = 'Ability error code "%s" starts with neither woocommerce_<resource>_, for a resource of ExtensibleAbilitiesResource, nor woocommerce_ability_.';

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
