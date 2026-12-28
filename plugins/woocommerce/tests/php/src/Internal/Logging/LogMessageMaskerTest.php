<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Logging;

use Automattic\WooCommerce\Internal\Logging\LogMessageMasker;
use WC_Unit_Test_Case;

/**
 * Tests for LogMessageMasker.
 */
class LogMessageMaskerTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var LogMessageMasker
	 */
	private LogMessageMasker $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new LogMessageMasker();
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public function provider_messages(): array {
		return array(
			'email'                            => array( 'Sync failed for jane.doe@example.com', 'Sync failed for [redacted]' ),
			'email with unicode and localhost' => array( 'Mail to jürgen@bücher.de and root@localhost failed', 'Mail to [redacted] and [redacted] failed' ),
			'quoted values'                    => array( 'VALUES (\'Jane\', "Doe")', 'VALUES (\'[redacted]\', \'[redacted]\')' ),
			'apostrophes and dates stay'       => array( "Can't run the action scheduled for 2026-12-17 13:16:28", "Can't run the action scheduled for 2026-12-17 13:16:28" ),
			'unclosed quote masks the rest'    => array( "Lookup for 'Jane Doe failed, see 'other'", "Lookup for '[redacted]'" ),
			'key and value pairs'              => array( 'Retry with password=hunter2, [billing_email] => x, token: abc', 'Retry with password=[redacted], [billing_email] => [redacted], token: [redacted]' ),
			'class constants stay'             => array( 'Called Foo::bar() at 13:16:28', 'Called Foo::bar() at 13:16:28' ),
			'bearer token'                     => array( 'Authorization: Bearer eyJhbGciOiJIUzI1NiJ9', 'Authorization: [redacted]' ),
			'url query string and path'        => array( 'GET https://api.example.com/v1/customers?email=a&token=b failed', 'GET https://…/customers?[redacted] failed' ),
			'ipv4 and ipv6'                    => array( 'From 203.0.113.7 and 2001:db8::1', 'From [redacted] and [redacted]' ),
			'card and phone numbers'           => array( 'Card 4111 1111 1111 1111, phone 555-123-4567, ref 4242.4242.4242', 'Card [redacted], phone [redacted], ref [redacted]' ),
			'short numbers and bytes stay'     => array( 'Order 1234 used 134217728 bytes', 'Order 1234 used 134217728 bytes' ),
			'long key-like strings'            => array( 'Key a1b2c3d4e5f6g7h8i9j0k1l2m3 rejected', 'Key [redacted] rejected' ),
			'paths outside WordPress'          => array( 'Cannot read /home/jsmith/site/config.php', 'Cannot read /…/config.php' ),
			'context is dropped'               => array( 'Payment failed CONTEXT: {"email":"jane@example.com"}', 'Payment failed' ),
		);
	}

	/**
	 * @testdox Should mask $_dataName.
	 * @dataProvider provider_messages
	 *
	 * @param string $message  Log entry text.
	 * @param string $expected Masked text.
	 */
	public function test_masks( string $message, string $expected ): void {
		$this->assertSame( $expected, $this->sut->mask( $message ) );
	}

	/**
	 * @testdox Should shorten paths inside WordPress to wp-content.
	 */
	public function test_shortens_wordpress_paths(): void {
		$this->assertSame(
			'Failed in wp-content/plugins/acme/acme.php:15',
			$this->sut->mask( 'Failed in ' . ABSPATH . 'wp-content/plugins/acme/acme.php:15' )
		);
	}

	/**
	 * @testdox Should shorten Windows paths like other paths.
	 */
	public function test_shortens_windows_paths(): void {
		$this->assertSame(
			'Failed in C:/…/acme.php:15',
			$this->sut->mask( 'Failed in C:\\Users\\jsmith\\site\\plugins\\acme\\acme.php:15' )
		);
	}

	/**
	 * @testdox Should keep the location of a fatal error in a path with spaces.
	 */
	public function test_keeps_fatal_error_locations_with_spaces(): void {
		$summary = $this->sut->mask_fatal_error( 'Uncaught Error: Could not sync John Smith in /Users/jsmith/Local Sites/shop/app/public/wp-content/plugins/acme/acme.php:15' );

		$this->assertStringStartsWith( 'Uncaught Error in ', $summary );
		$this->assertStringContainsString( 'acme.php:15 (message not returned', $summary );
		$this->assertStringNotContainsString( 'jsmith', $summary );
	}

	/**
	 * @testdox Should keep only the class and location of an exception that PHP did not raise itself.
	 */
	public function test_summarizes_exceptions_thrown_by_code(): void {
		$this->assertSame(
			'Uncaught WC_Data_Exception in wp-content/plugins/acme/acme.php:15 (message not returned: it may contain text written by an extension)',
			$this->sut->mask_fatal_error( 'Uncaught WC_Data_Exception: Could not sync John Smith in ' . ABSPATH . 'wp-content/plugins/acme/acme.php:15' )
		);
		$this->assertSame(
			'Uncaught Acme\\SyncException (message not returned: it may contain text written by an extension)',
			$this->sut->mask_fatal_error( 'Uncaught \\Acme\\SyncException: token=abc' ),
			'A namespaced exception without a location should keep its class.'
		);
	}

	/**
	 * @testdox Should keep the message of an error that PHP raised in WooCommerce or WordPress code.
	 */
	public function test_keeps_engine_errors_in_core_files(): void {
		$in_woocommerce = $this->sut->mask_fatal_error( 'Uncaught TypeError: count(): Argument #1 ($value) must be of type Countable|array, null given in ' . WC_ABSPATH . 'includes/class-wc-cart.php:20' );
		$in_wordpress   = $this->sut->mask_fatal_error( 'Uncaught Error: Call to undefined function foo() in ' . ABSPATH . 'wp-includes/plugin.php:324' );

		$this->assertStringStartsWith( 'Uncaught TypeError: count(): Argument #1 ($value) must be of type Countable|array, null given in ', $in_woocommerce );
		$this->assertStringEndsWith( 'class-wc-cart.php:20', $in_woocommerce );
		$this->assertSame( 'Uncaught Error: Call to undefined function foo() in wp-includes/plugin.php:324', $in_wordpress );
	}

	/**
	 * @testdox Should keep only the class and location of an error that PHP raised in extension code, or of one without a location.
	 */
	public function test_summarizes_engine_errors_outside_core_files(): void {
		$this->assertSame(
			'Uncaught Error in wp-content/plugins/acme/acme.php:15 (message not returned: it may contain text written by an extension)',
			$this->sut->mask_fatal_error( 'Uncaught Error: Could not sync John Smith in ' . ABSPATH . 'wp-content/plugins/acme/acme.php:15' )
		);
		$this->assertSame(
			'Uncaught Error (message not returned: it may contain text written by an extension)',
			$this->sut->mask_fatal_error( 'Uncaught Error: Could not sync John Smith' )
		);
	}

	/**
	 * @testdox Should keep PHP's own fatal messages without a location, and withhold any other fatal error text.
	 */
	public function test_keeps_only_engine_fatal_messages_without_a_location(): void {
		$memory = 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)';

		$this->assertSame( $memory, $this->sut->mask_fatal_error( $memory ) );
		$this->assertSame(
			'Fatal error (message not returned: it may contain text written by an extension)',
			$this->sut->mask_fatal_error( 'Sync failed for customer John Smith' ),
			'Text from trigger_error() or a direct log call should not be returned.'
		);
	}

	/**
	 * @testdox Should not summarize exceptions outside fatal error entries.
	 */
	public function test_mask_keeps_exception_messages(): void {
		$this->assertSame(
			'Uncaught WC_Data_Exception: Could not sync for [redacted]',
			$this->sut->mask( 'Uncaught WC_Data_Exception: Could not sync for jane@example.com' )
		);
	}

	/**
	 * @testdox Should cut long messages and replace invalid UTF-8.
	 */
	public function test_cuts_long_messages_and_replaces_invalid_utf8(): void {
		$long = $this->sut->mask( str_repeat( 'a ', 2000 ) );

		$this->assertSame( 1001, mb_strlen( $long ) );
		$this->assertStringEndsWith( '…', $long );
		$this->assertSame( "ok \u{FFFD}\u{FFFD} end", $this->sut->mask( "ok \xff\xfe end" ) );
	}

	/**
	 * @testdox Should withhold a message that the patterns cannot process, instead of returning it unmasked or empty.
	 */
	public function test_withholds_message_when_masking_fails(): void {
		$jit       = ini_get( 'pcre.jit' );
		$backtrack = ini_get( 'pcre.backtrack_limit' );
		ini_set( 'pcre.jit', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		ini_set( 'pcre.backtrack_limit', '1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		try {
			$masked = $this->sut->mask( "Lookup for 'Jane' failed" );
		} finally {
			ini_set( 'pcre.jit', (string) $jit ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			ini_set( 'pcre.backtrack_limit', (string) $backtrack ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		$this->assertSame( '[The message is not returned because it could not be masked.]', $masked );
	}
}
