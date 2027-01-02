<?php
/**
 * SplObjectStorageMethodRuleTest class file.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Testing\Tools\phpstan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * Tests for SplObjectStorageMethodRule.
 *
 * @extends RuleTestCase<SplObjectStorageMethodRule>
 */
final class SplObjectStorageMethodRuleTest extends RuleTestCase {

	/**
	 * Rule under test.
	 *
	 * @return Rule
	 */
	protected function getRule(): Rule {
		return new SplObjectStorageMethodRule();
	}

	/**
	 * @testdox The deprecated SplObjectStorage methods are reported with their replacement, and other calls are not.
	 */
	public function test_reports_deprecated_methods(): void {
		$this->analyse(
			array( __DIR__ . '/data/spl-object-storage.php' ),
			array(
				array( 'SplObjectStorage::contains() is deprecated in PHP 8.5. Call offsetExists() instead.', 4 ),
				array( 'SplObjectStorage::attach() is deprecated in PHP 8.5. Call offsetSet() instead.', 5 ),
				array( 'SplObjectStorage::detach() is deprecated in PHP 8.5. Call offsetUnset() instead.', 6 ),
				array( 'SplObjectStorage::detach() is deprecated in PHP 8.5. Call offsetUnset() instead.', 7 ),
				array( 'SplObjectStorage::attach() is deprecated in PHP 8.5. Call offsetSet() instead.', 14 ),
			)
		);
	}
}
