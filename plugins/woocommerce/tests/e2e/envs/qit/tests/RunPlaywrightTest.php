<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase -- PHPUnit loads a test file by its class name.
/**
 * Tests for the QIT Playwright runner.
 *
 * Usage, from plugins/woocommerce: vendor/bin/phpunit --no-configuration tests/e2e/envs/qit/tests/RunPlaywrightTest.php
 *
 * @package Automattic\WooCommerce\E2EPlaywright
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\E2EPlaywright\Qit\Tests;

use Automattic\WooCommerce\E2EPlaywright\Qit\PlaywrightRunner;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/bin/run-playwright.php';

/**
 * Tests for PlaywrightRunner::is_timeout().
 */
class RunPlaywrightTest extends TestCase {
	private const TIMEOUT_SECONDS = 3300;

	/**
	 * @testdox Should treat exit 124 as a timeout, whenever it happens.
	 */
	public function test_exit_124_is_a_timeout(): void {
		$this->assertTrue( PlaywrightRunner::is_timeout( 124, self::TIMEOUT_SECONDS, self::TIMEOUT_SECONDS ) );
		$this->assertTrue( PlaywrightRunner::is_timeout( 124, 10, self::TIMEOUT_SECONDS ) );
	}

	/**
	 * @testdox Should not treat exit 137 before the deadline as a timeout.
	 */
	public function test_exit_137_before_the_deadline_is_not_a_timeout(): void {
		$this->assertFalse( PlaywrightRunner::is_timeout( 137, self::TIMEOUT_SECONDS - 1, self::TIMEOUT_SECONDS ) );
	}

	/**
	 * @testdox Should treat exit 137 at or after the deadline as a timeout.
	 */
	public function test_exit_137_at_the_deadline_is_a_timeout(): void {
		$this->assertTrue( PlaywrightRunner::is_timeout( 137, self::TIMEOUT_SECONDS, self::TIMEOUT_SECONDS ) );
		$this->assertTrue( PlaywrightRunner::is_timeout( 137, self::TIMEOUT_SECONDS + 240, self::TIMEOUT_SECONDS ) );
	}

	/**
	 * @testdox Should not treat an unrelated exit as a timeout, even after the deadline.
	 */
	public function test_unrelated_exit_is_not_a_timeout(): void {
		$this->assertFalse( PlaywrightRunner::is_timeout( 1, self::TIMEOUT_SECONDS + 240, self::TIMEOUT_SECONDS ) );
		$this->assertFalse( PlaywrightRunner::is_timeout( 0, self::TIMEOUT_SECONDS, self::TIMEOUT_SECONDS ) );
	}
}
