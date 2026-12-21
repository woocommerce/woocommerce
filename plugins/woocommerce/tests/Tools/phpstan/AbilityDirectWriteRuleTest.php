<?php
/**
 * AbilityDirectWriteRuleTest class file.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Testing\Tools\phpstan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * Tests for AbilityDirectWriteRule.
 *
 * @extends RuleTestCase<AbilityDirectWriteRule>
 */
final class AbilityDirectWriteRuleTest extends RuleTestCase {

	/**
	 * Rule under test.
	 *
	 * @return Rule
	 */
	protected function getRule(): Rule {
		return new AbilityDirectWriteRule();
	}

	/**
	 * @testdox Meta, post and wpdb writes are reported; options, reads and WC_Data calls are not.
	 */
	public function test_reports_direct_writes(): void {
		$message = 'Ability writes with %s. Write through the WC_Data object or WooCommerce function that owns the data, so its hooks fire.';

		$this->analyse(
			array( __DIR__ . '/data/src/Internal/Abilities/Domain/DirectWrites.php' ),
			array(
				array( sprintf( $message, 'update_post_meta()' ), 8 ),
				array( sprintf( $message, 'delete_user_meta()' ), 9 ),
				array( sprintf( $message, 'wp_update_post()' ), 10 ),
				array( sprintf( $message, '$wpdb->query()' ), 11 ),
				array( sprintf( $message, '$wpdb->insert()' ), 12 ),
				array( sprintf( $message, 'wp_delete_post()' ), 18 ),
				array( sprintf( $message, 'wp_trash_post()' ), 19 ),
				array( sprintf( $message, 'update_metadata()' ), 20 ),
				array( sprintf( $message, '$wpdb->delete()' ), 32 ),
			)
		);
	}

	/**
	 * @testdox A write in a trait is reported once, in the trait file.
	 */
	public function test_reports_trait_writes_in_the_trait_file(): void {
		$files = array(
			__DIR__ . '/data/src/Internal/Abilities/Domain/Traits/WritesTrait.php',
			__DIR__ . '/data/src/Internal/Abilities/Domain/WritesTraitUser.php',
		);

		$this->analyse(
			$files,
			array(
				array( 'Ability writes with update_post_meta(). Write through the WC_Data object or WooCommerce function that owns the data, so its hooks fire.', 7 ),
			)
		);
	}

	/**
	 * @testdox The src/Abilities framework and the agent readiness ability classes are checked.
	 */
	public function test_reports_writes_in_the_framework_and_readiness_abilities(): void {
		$message = 'Ability writes with update_post_meta(). Write through the WC_Data object or WooCommerce function that owns the data, so its hooks fire.';

		$this->analyse(
			array(
				__DIR__ . '/data/src/Abilities/FrameworkRules.php',
				__DIR__ . '/data/src/Internal/AgentReadiness/ReadinessRulesAbility.php',
			),
			array(
				array( $message, 8 ),
				array( $message, 8 ),
			)
		);
	}

	/**
	 * @testdox Code outside ability write code, including agent readiness classes that are not abilities, is not checked.
	 */
	public function test_ignores_code_outside_domain(): void {
		$this->analyse(
			array(
				__DIR__ . '/data/outside/ability-rules.php',
				__DIR__ . '/data/src/Internal/AgentReadiness/ReadinessRulesController.php',
			),
			array()
		);
	}
}
