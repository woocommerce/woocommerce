<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Utilities;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\Logging\RemoteLogger;
use Automattic\WooCommerce\StoreApi\Utilities\UnexpectedErrorResponse;
use Automattic\WooCommerce\RestApi\UnitTests\LoggerSpyTrait;
use WC_Logger_Interface;
use WC_Unit_Test_Case;
use WP_Error;

/**
 * Tests for the UnexpectedErrorResponse class.
 */
class UnexpectedErrorResponseTest extends WC_Unit_Test_Case {
	use LoggerSpyTrait;

	/**
	 * Set up the current user.
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( 0 );
		Constants::set_constant( 'WP_DEBUG', false );
	}

	/**
	 * Restore the current user.
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * @testdox Should disclose engine failure details only to managers in debug mode.
	 * @testWith [null, false, false]
	 *           ["customer", false, false]
	 *           [null, true, false]
	 *           ["administrator", false, false]
	 *           ["administrator", true, true]
	 *
	 * @param string|null $role                Current user's role, or null for a guest.
	 * @param bool        $debug_enabled       Whether debug mode is enabled.
	 * @param bool        $should_show_details Whether error details should be disclosed.
	 */
	public function test_discloses_engine_failure_details_only_to_managers_in_debug_mode( ?string $role, bool $debug_enabled, bool $should_show_details ): void {
		Constants::set_constant( 'WP_DEBUG', $debug_enabled );
		if ( null !== $role ) {
			$this->login_as_role( $role );
		}

		$result = UnexpectedErrorResponse::create( new \TypeError( 'Fixture engine failure.' ), self::class );

		$this->assert_error_response( $result, $should_show_details, 'Engine failure disclosure should require both debug mode and manager capability.' );
	}

	/**
	 * @testdox Should log the engine failure as critical, opted into remote logging, with a bounded backtrace.
	 */
	public function test_logs_engine_failure_as_critical_with_bounded_backtrace(): void {
		$error = new \TypeError( 'Fixture logged engine failure.' );

		UnexpectedErrorResponse::create( $error, self::class );

		$this->assertLogged(
			'critical',
			self::class,
			array(
				'source'         => 'store-api',
				'error'          => array(
					'type' => E_ERROR,
					'file' => $error->getFile(),
					'line' => $error->getLine(),
				),
				'remote-logging' => true,
			)
		);
		$this->assertCount( 1, $this->captured_logs );
		$message = $this->captured_logs[0]['message'];
		$this->assertStringContainsString( \TypeError::class, $message );
		$this->assertStringContainsString( 'Fixture logged engine failure.', $message );

		$context = $this->captured_logs[0]['context'];
		$this->assertArrayNotHasKey( 'exception', $context, 'The error object must not be logged: remote logging would serialise its public properties unredacted.' );

		$backtrace = $context['backtrace'];
		$this->assertIsArray( $backtrace );
		$this->assertGreaterThanOrEqual( 1, count( $backtrace ) );
		$this->assertLessThanOrEqual( 10, count( $backtrace ) );
		$this->assertStringStartsWith( '#0 ', $backtrace[0] );
	}

	/**
	 * @testdox Should omit payment arguments from local and remote error logs.
	 */
	public function test_omits_payment_arguments_from_error_logs(): void {
		$previous_ignore_args = ini_set( 'zend.exception_ignore_args', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Exercise PHP traces that contain arguments.
		try {
			$customer = 'Žluťoučký kôň – العربية – 日本語 – 🛒';
			$error    = ( static function ( $number, $expiry, $cvc, $name ) {
				$error = new \TypeError( 'Fixture payment failure.' );
				unset( $number, $expiry, $cvc, $name );
				return $error;
			} )( '378282246310005', '12 / 30', '2440', $customer );
		} finally {
			ini_set( 'zend.exception_ignore_args', $previous_ignore_args ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore the process setting.
		}

		$this->assertStringContainsString( '378282246310005', $error->getTraceAsString(), 'The fixture must capture payment arguments.' );
		$this->assertSame( $customer, $error->getTrace()[0]['args'][3], 'The fixture must capture multilingual customer data.' );
		UnexpectedErrorResponse::create( $error, self::class );
		// The store ID is a random UUID that can contain a fixture value such as the CVC by chance.
		update_option( \WC_Install::STORE_ID_OPTION, 'fixture-store-id' );

		$logged = $this->captured_logs[0];
		$record = wc_get_container()->get( RemoteLogger::class )->get_formatted_log( 'critical', $logged['message'], $logged['context'] );
		foreach ( array( '378282246310005', '12 / 30', '2440', $customer ) as $secret ) {
			$this->assertStringNotContainsString( $secret, wp_json_encode( $logged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 'Local logs must omit call arguments.' );
			$this->assertStringNotContainsString( $secret, wp_json_encode( $record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 'Remote logs must omit call arguments.' );
		}
		$this->assertStringContainsString( basename( __FILE__ ), $logged['context']['backtrace'][0], 'The trace must retain the call site.' );
		$this->assertStringStartsWith( '#0 ', $record['trace'], 'Remote logs must retain their existing trace format.' );
	}

	/**
	 * @testdox Should log anonymous class frames without the hidden declaring path.
	 */
	public function test_logs_anonymous_class_frames_without_hidden_path(): void {
		$thrower = new class() {
			/**
			 * Create a failure from inside an anonymous class method.
			 *
			 * @return \TypeError
			 */
			public function fail(): \TypeError {
				return new \TypeError( 'Fixture anonymous failure.' );
			}
		};

		UnexpectedErrorResponse::create( $thrower->fail(), self::class );

		$frame = $this->captured_logs[0]['context']['backtrace'][0];
		$this->assertStringContainsString( 'class@anonymous->fail()', $frame, 'The frame must keep the call site.' );
		$this->assertStringNotContainsString( "\0", $frame, 'The frame must not contain the NUL byte or the path after it.' );
	}

	/**
	 * @testdox Should log the PHP error type the failure would have produced if uncaught.
	 * @dataProvider uncaught_error_type_provider
	 *
	 * @param \Throwable $error         Caught failure.
	 * @param int        $expected_type Native uncaught error type.
	 */
	public function test_logs_uncaught_error_type( \Throwable $error, int $expected_type ): void {
		UnexpectedErrorResponse::create( $error, self::class );

		$this->assertSame( $expected_type, $this->captured_logs[0]['context']['error']['type'] ?? null );
	}

	/**
	 * Error types reported by PHP for uncaught throwables.
	 *
	 * @return array
	 */
	public function uncaught_error_type_provider(): array {
		return array(
			'type error with unrelated code' => array( new \TypeError( 'Fixture failure.', E_PARSE ), E_ERROR ),
			'parse error'                    => array( new \ParseError( 'Fixture failure.' ), E_PARSE ),
			'compile error'                  => array( new \CompileError( 'Fixture failure.' ), E_COMPILE_ERROR ),
			'exception with unrelated code'  => array( new \RuntimeException( 'Fixture failure.', E_PARSE ), E_ERROR ),
			'converted warning'              => array( new \ErrorException( 'Fixture failure.', 0, E_WARNING ), E_ERROR ),
			'parse error subclass'           => array( new class() extends \ParseError {}, E_ERROR ),
			'compile error subclass'         => array( new class() extends \CompileError {}, E_ERROR ),
		);
	}

	/**
	 * @testdox Should preserve a legacy remote logging override that reads the PHP error type.
	 */
	public function test_logged_context_preserves_legacy_error_type_override(): void {
		UnexpectedErrorResponse::create( new \TypeError( 'Fixture extension failure.' ), self::class );
		$context              = $this->captured_logs[0]['context'];
		$context['backtrace'] = array( '#0 ' . WP_PLUGIN_DIR . '/fixture-extension/error.php(1): fail()' );
		$filter_calls         = 0;
		add_filter(
			'woocommerce_remote_logging_is_third_party_error',
			static function ( $is_third_party, $message, $context ) use ( &$filter_calls ) {
				unset( $is_third_party, $message );
				++$filter_calls;
				return E_ERROR !== $context['error']['type'];
			},
			10,
			3
		);

		$classify = new \ReflectionMethod( RemoteLogger::class, 'is_third_party_error' );
		$classify->setAccessible( true );
		$result = $classify->invoke(
			wc_get_container()->get( RemoteLogger::class ),
			'Fixture extension failure.',
			$context
		);

		$this->assertSame( 1, $filter_calls );
		$this->assertFalse( $result, 'The existing callback must still allow E_ERROR records.' );
	}

	/**
	 * @testdox Should produce a remote log record that keeps the file and leaks nothing from the error object.
	 */
	public function test_logged_context_formats_into_a_remote_record(): void {
		$error = new class('Fixture engine failure with state.') extends \TypeError {
			/**
			 * Public state a third-party error class might carry.
			 *
			 * @var string
			 */
			public $token = 'fixture-secret-token';
		};

		UnexpectedErrorResponse::create( $error, self::class );

		$logged        = $this->captured_logs[0];
		$remote_logger = wc_get_container()->get( RemoteLogger::class );
		$record        = $remote_logger->get_formatted_log( 'critical', $logged['message'], $logged['context'] );

		$this->assertSame( 'store-api', $record['extra']['source'] );
		$this->assertSame( E_ERROR, $record['extra']['error']['type'] ?? null );
		$this->assertStringContainsString( basename( __FILE__ ), $record['file'], 'The remote record must carry the file the error was raised in.' );
		$this->assertStringStartsWith( '#0 ', $record['trace'] );
		$this->assertStringNotContainsString( 'fixture-secret-token', wp_json_encode( $record ), 'Error object state must not reach the remote record.' );
	}

	/**
	 * @testdox Should return a safe response and fall back to the PHP error log when logging fails.
	 */
	public function test_returns_safe_response_when_logging_fails(): void {
		$logger = $this->createMock( WC_Logger_Interface::class );
		$logger
			->method( 'critical' )
			->willThrowException( new \RuntimeException( 'Fixture logger failure.' ) );
		add_filter( 'woocommerce_logging_class', fn() => $logger );

		$error_log          = tempnam( sys_get_temp_dir(), 'wc-store-api-error-log' );
		$previous_error_log = ini_set( 'error_log', $error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		try {
			$result = UnexpectedErrorResponse::create( new \TypeError( 'Fixture engine failure.' ), self::class );
		} finally {
			ini_set( 'error_log', $previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		$this->assert_error_response( $result, false, 'A logging failure must not change the safe response.' );

		$fallback = file_get_contents( $error_log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Fixture engine failure.', $fallback, 'The original failure must reach the PHP error log when the logger fails.' );
		$this->assertStringContainsString( 'Fixture logger failure.', $fallback, 'The logging failure itself must be recorded alongside the original failure.' );
	}

	/**
	 * @testdox Should let the disclosure filter override debug mode but never the capability check.
	 * @testWith ["administrator", false, true, true]
	 *           ["customer", false, true, false]
	 *           ["administrator", true, false, false]
	 *
	 * @param string $role                Current user's role.
	 * @param bool   $debug_enabled       Whether debug mode is enabled.
	 * @param bool   $filter_value        Value returned by the disclosure filter.
	 * @param bool   $should_show_details Whether error details should be disclosed.
	 */
	public function test_filter_overrides_debug_mode_but_not_capability( string $role, bool $debug_enabled, bool $filter_value, bool $should_show_details ): void {
		Constants::set_constant( 'WP_DEBUG', $debug_enabled );
		$this->login_as_role( $role );

		$received_default = null;
		add_filter(
			'woocommerce_store_api_expose_error_details',
			static function ( $expose ) use ( $filter_value, &$received_default ) {
				$received_default = $expose;
				return $filter_value;
			}
		);

		$result = UnexpectedErrorResponse::create( new \TypeError( 'Fixture engine failure.' ), self::class );

		$this->assertSame( $debug_enabled, $received_default, 'The filter default must be the debug mode state.' );
		$this->assert_error_response( $result, $should_show_details, 'Disclosure must require the capability even when the filter allows it.' );
	}

	/**
	 * Assert the error response for a fixture engine failure, masked or disclosed.
	 *
	 * @param WP_Error $result          Response created for the fixture failure.
	 * @param bool     $details_shown   Whether the message and exception class should be disclosed.
	 * @param string   $failure_message Assertion message.
	 */
	private function assert_error_response( WP_Error $result, bool $details_shown, string $failure_message ): void {
		$expected_message = $details_shown ? 'Fixture engine failure.' : __( 'Internal server error', 'woocommerce' );
		$expected_data    = array( 'status' => 500 );
		if ( $details_shown ) {
			$expected_data['exception_class'] = \TypeError::class;
		}

		$this->assertSame( 'woocommerce_rest_unknown_server_error', $result->get_error_code(), 'Engine failures should use the established error code.' );
		$this->assertSame( $expected_message, $result->get_error_message(), $failure_message );
		$this->assertSame( $expected_data, $result->get_error_data(), 'Response data must follow the same gate as the message.' );
	}
}
