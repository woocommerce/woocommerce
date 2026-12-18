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
 * Tests for PlaywrightRunner's timeout handling.
 */
class RunPlaywrightTest extends TestCase {
	private const TIMEOUT_SECONDS = 3300;

	/**
	 * Restore the timeout override a test set.
	 */
	protected function tearDown(): void {
		putenv( 'QIT_E2E_TEST_TIMEOUT_SECONDS' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- The runner reads its override from the environment.
		parent::tearDown();
	}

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

	/**
	 * @testdox Should use the default timeout when no override is set.
	 */
	public function test_default_timeout_without_an_override(): void {
		putenv( 'QIT_E2E_TEST_TIMEOUT_SECONDS' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- The runner reads its override from the environment.
		$this->assertSame( PlaywrightRunner::DEFAULT_TIMEOUT_SECONDS, PlaywrightRunner::get_timeout_seconds() );
	}

	/**
	 * @testdox Should accept an override that, with the kill allowance, ends before the manifests' run timeout.
	 */
	public function test_override_ending_before_the_run_timeout_is_accepted(): void {
		putenv( 'QIT_E2E_TEST_TIMEOUT_SECONDS=3359' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- The runner reads its override from the environment.
		$this->assertSame( 3359, PlaywrightRunner::get_timeout_seconds() );
	}

	/**
	 * @testdox Should reject an override that, with the kill allowance, reaches the manifests' run timeout.
	 * @testWith ["3360"]
	 *           ["3600"]
	 *
	 * @param string $value The override.
	 */
	public function test_override_reaching_the_run_timeout_is_rejected( string $value ): void {
		putenv( "QIT_E2E_TEST_TIMEOUT_SECONDS=$value" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- The runner reads its override from the environment.
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'QIT_E2E_TEST_TIMEOUT_SECONDS plus 240 seconds must stay under 3600' );
		PlaywrightRunner::get_timeout_seconds();
	}

	/**
	 * @testdox Should match the run timeout in both manifests.
	 * @testWith ["qit-test.e2e.json"]
	 *           ["qit-test.api.json"]
	 *
	 * @param string $manifest The manifest file name.
	 */
	public function test_run_timeout_matches_the_manifest( string $manifest ): void {
		$json = file_get_contents( dirname( __DIR__ ) . '/' . $manifest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		preg_match_all( '/"timeout":\s*(\d+)/', (string) $json, $matches );
		$this->assertNotEmpty( $matches[1] );
		foreach ( $matches[1] as $timeout ) {
			$this->assertSame( PlaywrightRunner::MANIFEST_RUN_TIMEOUT_SECONDS, (int) $timeout );
		}
	}
}
