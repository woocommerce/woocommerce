<?php
/**
 * Checks both built QIT package manifests with the QIT CLI's own parser, the schema check `package:publish` runs,
 * and that each names the package and test type it is published as.
 *
 * Usage: php validate-manifests.php <qit-cli-src-dir> <packages-dir>
 * where <qit-cli-src-dir> is the QIT CLI repository's `src/` directory after `composer install --no-dev`.
 *
 * @package Automattic\WooCommerce\E2EPlaywright
 */

declare(strict_types=1);

namespace Automattic\WooCommerce\E2EPlaywright\Qit;

// A CLI script CI runs outside WordPress: it writes plain text to stdout and stderr.
// phpcs:disable WordPress.Security.EscapeOutput, WordPress.WP.AlternativeFunctions

/**
 * Validates the built `core-e2e-tests` and `core-api-tests` manifests.
 */
final class ManifestValidator {
	const NAMESPACE_NAME = 'woocommerce';
	const PACKAGES       = array(
		'core-e2e-tests' => 'e2e',
		'core-api-tests' => 'api',
	);

	/**
	 * Check every package and report each problem, so one run shows them all.
	 *
	 * @param string $qit_cli_src_path The QIT CLI's `src/` directory.
	 * @param string $packages_path    The directory build-packages.mjs wrote the packages to.
	 * @return int The exit code: 0 when both manifests pass.
	 */
	public static function run( string $qit_cli_src_path, string $packages_path ): int {
		$autoload_path = $qit_cli_src_path . '/vendor/autoload.php';
		if ( ! is_file( $autoload_path ) ) {
			fwrite( STDERR, "validate-manifests: {$autoload_path} not found; run `composer install --no-dev` in the QIT CLI's src/ first.\n" );
			return 1;
		}
		// The CLI's pinned dependencies raise deprecations on newer PHP, which would bury the result.
		error_reporting( E_ALL & ~E_DEPRECATED ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting
		require_once $autoload_path;
		// The parser reads its schema from the CLI's `src_dir`, which the CLI's own bootstrap would set.
		\QIT_CLI\App::setVar( 'src_dir', $qit_cli_src_path . '/src' );

		$failed = false;
		foreach ( self::PACKAGES as $package_name => $test_type ) {
			$problem = self::check_package( $packages_path . '/' . $package_name . '/qit-test.json', $package_name, $test_type );
			if ( null === $problem ) {
				echo "{$package_name}: " . self::NAMESPACE_NAME . "/{$package_name}, {$test_type}\n";
			} else {
				fwrite( STDERR, "{$package_name}: {$problem}\n" );
				$failed = true;
			}
		}

		return $failed ? 1 : 0;
	}

	/**
	 * Parse one manifest and compare its identity with what it is published as.
	 *
	 * @param string $manifest_path The package's `qit-test.json`.
	 * @param string $package_name  The expected package name.
	 * @param string $test_type     The expected test type.
	 * @return string|null The problems found, or null when there are none.
	 */
	private static function check_package( string $manifest_path, string $package_name, string $test_type ): ?string {
		try {
			$manifest = ( new \QIT_CLI\PreCommand\Configuration\Parser\TestPackageManifestParser() )->parse( $manifest_path );
		} catch ( \Throwable $error ) {
			return $error->getMessage();
		}

		$expected = array(
			'namespace'    => array( $manifest->get_namespace(), self::NAMESPACE_NAME ),
			'package name' => array( $manifest->get_package_name(), $package_name ),
			'test type'    => array( $manifest->get_test_type(), $test_type ),
		);
		$problems = array();
		foreach ( $expected as $field => list( $actual, $wanted ) ) {
			if ( $actual !== $wanted ) {
				$problems[] = sprintf( '%s is "%s", expected "%s"', $field, $actual, $wanted );
			}
		}

		return $problems ? implode( '; ', $problems ) : null;
	}
}

if (
	PHP_SAPI === 'cli' &&
	isset( $argv[0] ) &&
	realpath( (string) $argv[0] ) === __FILE__
) {
	if ( 3 !== count( $argv ) ) {
		fwrite( STDERR, "Usage: php validate-manifests.php <qit-cli-src-dir> <packages-dir>\n" );
		exit( 1 );
	}
	exit( ManifestValidator::run( $argv[1], $argv[2] ) );
}
