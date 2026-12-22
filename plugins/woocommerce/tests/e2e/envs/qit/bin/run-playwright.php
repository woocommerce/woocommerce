<?php
/**
 * Runs one of the QIT Playwright projects (`qit-e2e` or `qit-api`) against the QIT site.
 *
 * Usage: php envs/qit/bin/run-playwright.php <project> [playwright arguments]
 *
 * @package Automattic\WooCommerce\E2EPlaywright
 */

declare(strict_types=1);

namespace Automattic\WooCommerce\E2EPlaywright\Qit;

// A CLI script QIT runs on the host, outside WordPress: it writes plain text to stdout, sets the
// environment of the Playwright process it starts, and reads and writes a local report file.
// phpcs:disable WordPress.Security.EscapeOutput, WordPress.PHP.DiscouragedPHPFunctions, WordPress.WP.AlternativeFunctions

/**
 * Runs Playwright for one QIT project with a soft timeout.
 */
final class PlaywrightRunner {
	// The run `timeout` in both manifests. A timeout plus KILL_AFTER_SECONDS must end before it, so the report is written before QIT stops the run.
	const MANIFEST_RUN_TIMEOUT_SECONDS = 3600;
	const DEFAULT_TIMEOUT_SECONDS      = 3300;
	const KILL_AFTER_SECONDS           = 240;
	const TIMEOUT_EXIT_CODE            = 124;
	const KILLED_EXIT_CODE             = 137;
	const TIMEOUT_TEST_NAME            = 'WooCommerce core test suite exceeded its execution limit';
	const PROJECTS                     = array( 'qit-e2e', 'qit-api' );

	/**
	 * Run Playwright with a soft timeout that leaves time for QIT to collect and report results.
	 *
	 * @param array<string> $arguments The project, then additional Playwright arguments.
	 * @return int
	 * @throws \InvalidArgumentException When the project is not a QIT project.
	 */
	public static function run( array $arguments ): int {
		$project = (string) array_shift( $arguments );
		if ( ! in_array( $project, self::PROJECTS, true ) ) {
			throw new \InvalidArgumentException( 'The first argument must be one of: ' . implode( ', ', self::PROJECTS ) . '.' );
		}

		self::use_qit_site();
		array_unshift( $arguments, '--config=' . dirname( __DIR__ ) . '/playwright.config.ts', '--project=' . $project );

		// The package root, where QIT installed node_modules.
		chdir( dirname( __DIR__, 3 ) );

		$timeout_seconds = self::get_timeout_seconds();
		$timeout_binary  = getenv( 'QIT_TIMEOUT_BINARY' );
		if ( false === $timeout_binary || '' === $timeout_binary ) {
			$timeout_binary = '/usr/bin/timeout';
		}
		$execution_plan = self::create_execution_plan( $arguments, $timeout_seconds, $timeout_binary );
		$command        = $execution_plan['command'];

		if ( ! $execution_plan['soft_timeout'] ) {
			echo "Soft timeout binary not found at {$timeout_binary}; running Playwright without a soft timeout.\n";
		}

		echo "Running command: {$command}\n";

		$started_at = time();
		passthru( $command, $exit_code );

		if ( $execution_plan['soft_timeout'] && self::is_timeout( $exit_code, time() - $started_at, $timeout_seconds ) ) {
			$ctrf_path = dirname( __DIR__, 3 ) . '/test-results/ctrf-report.json';
			self::mark_timeout( $ctrf_path, $timeout_seconds );
			printf(
				"WooCommerce core test suite timed out after %d minutes. Partial results were preserved for reporting.\n",
				(int) ceil( $timeout_seconds / 60 )
			);
		}

		return $exit_code;
	}

	/**
	 * Whether `timeout` stopped Playwright: 124 after SIGINT, or 137 when Playwright ignored it and `--kill-after`
	 * sent SIGKILL. A 137 before the limit is some other kill, such as the OOM killer, not a timeout.
	 *
	 * @param int $exit_code       Exit code of the `timeout` command.
	 * @param int $elapsed_seconds Seconds the command ran.
	 * @param int $timeout_seconds Seconds before the soft timeout stops Playwright.
	 * @return bool
	 */
	public static function is_timeout( int $exit_code, int $elapsed_seconds, int $timeout_seconds ): bool {
		return self::TIMEOUT_EXIT_CODE === $exit_code
			|| ( self::KILLED_EXIT_CODE === $exit_code && $elapsed_seconds >= $timeout_seconds );
	}

	/**
	 * Build the command available on the current host.
	 *
	 * @param array<string> $arguments       Additional Playwright arguments.
	 * @param int           $timeout_seconds Seconds before the soft timeout stops Playwright.
	 * @param string        $timeout_binary  Path to the `timeout` binary.
	 * @return array{command:string,soft_timeout:bool}
	 */
	public static function create_execution_plan( array $arguments, int $timeout_seconds, string $timeout_binary = '/usr/bin/timeout' ): array {
		if ( ! is_file( $timeout_binary ) || ! is_executable( $timeout_binary ) ) {
			return array(
				'command'      => self::build_playwright_command( $arguments ),
				'soft_timeout' => false,
			);
		}

		return array(
			'command'      => self::build_command( $arguments, $timeout_seconds, $timeout_binary ),
			'soft_timeout' => true,
		);
	}

	/**
	 * Point the suite at the QIT site: `playwright.config.ts` and `test-data/data.ts` read
	 * BASE_URL, ADMIN_USER and ADMIN_PASSWORD, and `utils/cli.ts` reads IS_QIT.
	 *
	 * @throws \RuntimeException When a QIT site setting is missing.
	 */
	private static function use_qit_site(): void {
		$sources = array(
			'BASE_URL'       => 'QIT_SITE_URL (or QIT_BASE_URL)',
			'ADMIN_USER'     => 'QIT_WP_USERNAME',
			'ADMIN_PASSWORD' => 'QIT_WP_PASSWORD',
		);
		$values  = array(
			'BASE_URL'       => getenv( 'QIT_SITE_URL' ) ? getenv( 'QIT_SITE_URL' ) : getenv( 'QIT_BASE_URL' ),
			'ADMIN_USER'     => getenv( 'QIT_WP_USERNAME' ),
			'ADMIN_PASSWORD' => getenv( 'QIT_WP_PASSWORD' ),
		);

		$missing = array_filter( $values, static fn( $value ) => false === $value || '' === $value );
		if ( $missing ) {
			throw new \RuntimeException( 'Missing QIT site settings: ' . implode( ', ', array_intersect_key( $sources, $missing ) ) . '.' );
		}

		$values['IS_QIT'] = 'true';
		foreach ( $values as $name => $value ) {
			putenv( "{$name}={$value}" );
		}
	}

	/**
	 * Wrap the Playwright command in `timeout`, which interrupts it so the reporters still write their results.
	 *
	 * @param array<string> $arguments       Additional Playwright arguments.
	 * @param int           $timeout_seconds Seconds before the soft timeout stops Playwright.
	 * @param string        $timeout_binary  Path to the `timeout` binary.
	 * @return string
	 * @throws \InvalidArgumentException When the timeout is not positive.
	 */
	public static function build_command( array $arguments, int $timeout_seconds, string $timeout_binary = '/usr/bin/timeout' ): string {
		if ( $timeout_seconds < 1 ) {
			throw new \InvalidArgumentException( 'The test suite timeout must be greater than zero.' );
		}

		$command = array(
			escapeshellarg( $timeout_binary ),
			'--signal=INT',
			'--kill-after=' . self::KILL_AFTER_SECONDS . 's',
			escapeshellarg( $timeout_seconds . 's' ),
			self::build_playwright_command( $arguments ),
		);

		return implode( ' ', $command );
	}

	/**
	 * Build the Playwright command line.
	 *
	 * @param array<string> $arguments Additional Playwright arguments.
	 * @return string
	 */
	public static function build_playwright_command( array $arguments ): string {
		$command = array(
			'npx',
			'playwright',
			'test',
		);

		foreach ( $arguments as $argument ) {
			$command[] = escapeshellarg( $argument );
		}

		return implode( ' ', $command );
	}

	/**
	 * Add a failed test for the timeout to the CTRF report, so QIT reports the run as timed out.
	 *
	 * @param string $ctrf_path       Path to the CTRF report.
	 * @param int    $timeout_seconds Seconds the suite ran before the timeout.
	 * @return void
	 * @throws \RuntimeException When the report cannot be written.
	 */
	public static function mark_timeout( string $ctrf_path, int $timeout_seconds ): void {
		$report = self::read_ctrf_report( $ctrf_path );
		$tests  = $report['results']['tests'];

		$tests = array_values(
			array_filter(
				$tests,
				static function ( array $test ): bool {
					return self::TIMEOUT_TEST_NAME !== ( $test['name'] ?? '' );
				}
			)
		);

		$stop_time = (int) round( microtime( true ) * 1000 );
		$tests[]   = array(
			'name'      => self::TIMEOUT_TEST_NAME,
			'status'    => 'failed',
			'duration'  => $timeout_seconds * 1000,
			'start'     => $stop_time - ( $timeout_seconds * 1000 ),
			'stop'      => $stop_time,
			'rawStatus' => 'timedout',
			'type'      => 'e2e',
			'filePath'  => 'qit-test.json',
			'message'   => sprintf(
				'The WooCommerce core test suite timed out after %d minutes. Results completed before the timeout are included in this report.',
				(int) ceil( $timeout_seconds / 60 )
			),
			'extra'     => array(
				'timeout'        => true,
				'timeoutSeconds' => $timeout_seconds,
			),
		);

		$existing_summary = $report['results']['summary'] ?? array();
		if ( ! isset( $existing_summary['start'] ) ) {
			$existing_summary['start'] = $stop_time - ( $timeout_seconds * 1000 );
		}

		$report['results']['tests']   = $tests;
		$report['results']['summary'] = self::summarize( $tests, $existing_summary, $stop_time );

		$encoded = json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			throw new \RuntimeException( "Could not encode the timeout result for {$ctrf_path}." );
		}

		$report_directory = dirname( $ctrf_path );
		if (
			! is_dir( $report_directory )
			&& ! mkdir( $report_directory, 0755, true )
			&& ! is_dir( $report_directory )
		) {
			throw new \RuntimeException( "Could not create the CTRF report directory {$report_directory}." );
		}

		if ( false === file_put_contents( $ctrf_path, $encoded . "\n" ) ) {
			throw new \RuntimeException( "Could not write the timeout result to {$ctrf_path}." );
		}
	}

	/**
	 * Read the suite timeout from QIT_E2E_TEST_TIMEOUT_SECONDS.
	 *
	 * @return int
	 * @throws \InvalidArgumentException When the value is not a positive integer, or would end at or after the manifests' run timeout.
	 */
	public static function get_timeout_seconds(): int {
		$value = getenv( 'QIT_E2E_TEST_TIMEOUT_SECONDS' );
		if ( false === $value || '' === $value ) {
			return self::DEFAULT_TIMEOUT_SECONDS;
		}

		if ( ! ctype_digit( $value ) || (int) $value < 1 ) {
			throw new \InvalidArgumentException( 'QIT_E2E_TEST_TIMEOUT_SECONDS must be a positive integer.' );
		}

		if ( (int) $value + self::KILL_AFTER_SECONDS >= self::MANIFEST_RUN_TIMEOUT_SECONDS ) {
			throw new \InvalidArgumentException(
				sprintf(
					'QIT_E2E_TEST_TIMEOUT_SECONDS plus %d seconds must stay under %d, the manifests\' run timeout.',
					self::KILL_AFTER_SECONDS,
					self::MANIFEST_RUN_TIMEOUT_SECONDS
				)
			);
		}

		return (int) $value;
	}

	/**
	 * Read the CTRF report Playwright wrote, or start an empty one.
	 *
	 * @param string $ctrf_path Path to the CTRF report.
	 * @return array{results:array{tool:array{name:string},summary:array<string,mixed>,tests:array<int,array<string,mixed>>}}
	 */
	private static function read_ctrf_report( string $ctrf_path ): array {
		if ( is_readable( $ctrf_path ) ) {
			$decoded = json_decode( (string) file_get_contents( $ctrf_path ), true );
			if (
				is_array( $decoded ) &&
				isset( $decoded['results'] ) &&
				is_array( $decoded['results'] ) &&
				isset( $decoded['results']['tests'] ) &&
				is_array( $decoded['results']['tests'] )
			) {
				if ( ! isset( $decoded['results']['tool'] ) || ! is_array( $decoded['results']['tool'] ) ) {
					$decoded['results']['tool'] = array( 'name' => 'playwright' );
				}

				return $decoded;
			}
		}

		return array(
			'results' => array(
				'tool'    => array( 'name' => 'playwright' ),
				'summary' => array(),
				'tests'   => array(),
			),
		);
	}

	/**
	 * Recount the report summary after the timeout test is added.
	 *
	 * @param array<int,array<string,mixed>> $tests            The report's tests.
	 * @param array<string,mixed>            $existing_summary The summary Playwright wrote.
	 * @param int                            $stop_time        When the suite stopped, in milliseconds.
	 * @return array<string,mixed>
	 */
	private static function summarize( array $tests, array $existing_summary, int $stop_time ): array {
		$summary = array_merge(
			$existing_summary,
			array(
				'tests'   => count( $tests ),
				'passed'  => 0,
				'failed'  => 0,
				'pending' => 0,
				'skipped' => 0,
				'other'   => 0,
				'start'   => isset( $existing_summary['start'] ) ? (int) $existing_summary['start'] : $stop_time,
				'stop'    => $stop_time,
			)
		);

		foreach ( $tests as $test ) {
			$status = $test['status'] ?? 'other';
			if ( isset( $summary[ $status ] ) && in_array( $status, array( 'passed', 'failed', 'pending', 'skipped', 'other' ), true ) ) {
				++$summary[ $status ];
			} else {
				++$summary['other'];
			}
		}

		return $summary;
	}
}

if (
	PHP_SAPI === 'cli' &&
	isset( $argv[0] ) &&
	realpath( (string) $argv[0] ) === __FILE__
) {
	exit( PlaywrightRunner::run( array_slice( $argv, 1 ) ) );
}
