<?php
/**
 * RedundantWordPressGuardRuleTest class file.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Testing\Tools\phpstan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * Tests for RedundantWordPressGuardRule.
 *
 * @extends RuleTestCase<RedundantWordPressGuardRule>
 */
final class RedundantWordPressGuardRuleTest extends RuleTestCase {

	/**
	 * Rule under test.
	 *
	 * @return Rule
	 */
	protected function getRule(): Rule {
		return new RedundantWordPressGuardRule();
	}

	/**
	 * @testdox Guards on always-loaded WordPress functions are reported; on-demand, pluggable, multisite-only, PHP polyfill, non-WordPress and dynamic names are not.
	 */
	public function test_reports_guards_on_always_loaded_functions(): void {
		$this->analyse(
			array( __DIR__ . '/data/redundant-wordpress-guard.php' ),
			array(
				array( 'Redundant guard: WordPress 7.1 defines get_term_meta() before plugins load, so function_exists() is always true.', 4 ),
				array( 'Redundant guard: WordPress 7.1 defines wp_doing_ajax() before plugins load, so function_exists() is always true.', 5 ),
				array( 'Redundant guard: WordPress 7.1 defines WP_Get_Environment_Type() before plugins load, so function_exists() is always true.', 6 ),
				array( 'Redundant guard: WordPress 7.1 defines get_user_locale() before plugins load, so function_exists() is always true.', 8 ),
			)
		);
	}

	/**
	 * @testdox The function list matches the minimum WordPress version in the plugin header.
	 */
	public function test_function_list_matches_minimum_wordpress_version(): void {
		$list   = require __DIR__ . '/always-loaded-wordpress-functions.php';
		$plugin = (string) file_get_contents( dirname( __DIR__, 3 ) . '/woocommerce.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file, WordPress is not loaded in these tests.
		preg_match( '/^\s*\*\s*Requires at least:\s*(\S+)/m', $plugin, $matches );

		$this->assertSame( $matches[1] ?? null, $list['wordpress_version'], 'Regenerate always-loaded-wordpress-functions.php with bin/generate-always-loaded-wordpress-functions.php for the new minimum WordPress version.' );
	}
}
