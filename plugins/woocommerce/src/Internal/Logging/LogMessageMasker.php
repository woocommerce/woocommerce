<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * Masks log entry text that may identify a person, a secret or the server, before it leaves the store.
 * Masking is pattern based and best effort: it can miss a value or over-mask a harmless one.
 *
 * @since 11.5.0
 */
class LogMessageMasker {

	/**
	 * PHP raises these itself, with messages that name code rather than data. Messages of other
	 * uncaught exceptions are written by the code that throws them, so only their class and location are kept.
	 *
	 * @var string[]
	 */
	private const ENGINE_ERROR_CLASSES = array(
		'Error',
		'TypeError',
		'ArgumentCountError',
		'ValueError',
		'ArithmeticError',
		'DivisionByZeroError',
		'ParseError',
		'CompileError',
		'UnhandledMatchError',
	);

	/**
	 * Text kept from one entry before masking; a longer entry is cut before the regular expressions run.
	 */
	public const MAX_INPUT_BYTES = 8 * KB_IN_BYTES;

	/**
	 * Long messages, such as fatal errors from deep call chains, are cut to this many characters.
	 */
	private const MAX_MESSAGE_LENGTH = 1000;

	/**
	 * Drop the context and mask the rest. A quote right after a letter is read as an apostrophe,
	 * and a quote that is never closed masks the rest of the message.
	 *
	 * @param string $message Log entry text, as the handler wrote it.
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public function mask( string $message ): string {
		return $this->mask_entry( $message, false );
	}

	/**
	 * Like mask(), but an uncaught exception that PHP did not raise itself keeps only its class and location.
	 *
	 * @param string $message Fatal error entry text, as the shutdown handler wrote it.
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public function mask_fatal_error( string $message ): string {
		return $this->mask_entry( $message, true );
	}

	/**
	 * Apply the masking rules, and the exception summary when asked.
	 *
	 * @param string $message        Log entry text.
	 * @param bool   $is_fatal_error Whether to summarize an uncaught exception.
	 * @return string
	 */
	private function mask_entry( string $message, bool $is_fatal_error ): string {
		$context_at = strpos( $message, ' CONTEXT: ' );
		if ( false !== $context_at ) {
			$message = substr( $message, 0, $context_at );
		}
		$message = wp_check_invalid_utf8( substr( $message, 0, self::MAX_INPUT_BYTES ), true );

		$message = str_replace(
			array( untrailingslashit( WP_CONTENT_DIR ), untrailingslashit( ABSPATH ) . '/' ),
			array( 'wp-content', '' ),
			$message
		);
		if ( $is_fatal_error ) {
			$message = $this->summarize_uncaught_exception( $message );
		}

		$rules = array(
			// Absolute paths and URL paths keep only their last segment.
			array( '#(?<![\w.~/-])(/{1,3})(?:[^\s/:\'"()?&=,;]+/)+([^\s/:\'"()?&=,;]+)#', '$1…/$2' ),
			array( '#\?[^\s\'"<>]*=[^\s\'"<>]*#', '?[redacted]' ),
			array( '/\bBearer\s+[\w\-.~+\/]+=*/i', 'Bearer [redacted]' ),
			// Values after keys such as password=, [billing_email] => or token:.
			array( '/(\[?["\']?\b[\w-]*(?:pass(?:word|wd)?|pwd|token|secret|(?:api|private|access|consumer)[_-]?key|auth\w*|cookie|session\w*|e-?mail|phone|tel|name|address\w*|street|postcode|zip|city)["\']?\]?\s*(?:=>|=|:(?!:))\s*)[^\n\r,;&]+/i', '$1[redacted]' ),
			array( '/[\p{L}\p{N}._%+-]+@(?:localhost\b|[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,})/u', '[redacted]' ),
			array( '/(?<![\p{L}\p{N})])(?:\'(?:[^\'\\\\]++|\\\\.|\'(?=[\p{L}\p{N}]))*+(?:\'|$)|"(?:[^"\\\\]++|\\\\.)*+(?:"|$)|`[^`]*+(?:`|$)|[“‘][^”’]*+(?:[”’]|$))/u', '\'[redacted]\'' ),
			// IPv6 needs a digit and either "::" or six groups, so times and Class::method() stay.
			array( '/(?<![\w:])(?=[0-9a-f:]*\d)(?=[0-9a-f:]*::|(?:[0-9a-f]{1,4}:){5})[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7}(?![\w:])/i', '[redacted]' ),
			array( '/\b\d{1,3}(?:\.\d{1,3}){3}\b/', '[redacted]' ),
			// Seven or more digits with single separators, except YYYY-MM-DD dates and byte counts.
			array( '/(?<![\w+-])\+?(?!\d{4}-\d{2}-\d{2}(?!\d))\d(?:[ \-._]?(?!\d{4}-\d{2}-\d{2}(?!\d))\d){6,}(?!\d)(?!\s*bytes\b)/', '[redacted]' ),
			// Keys, hashes and base64 data: long runs that mix letters and digits.
			array( '#(?=[A-Za-z0-9+/=-]*\d)(?=[A-Za-z0-9+/=-]*[A-Za-z])(?<![A-Za-z0-9+/=-])[A-Za-z0-9+/=-]{24,}#', '[redacted]' ),
		);

		$masked = preg_replace( array_column( $rules, 0 ), array_column( $rules, 1 ), $message );
		if ( null === $masked ) {
			return __( '[The message is not returned because it could not be masked.]', 'woocommerce' );
		}

		return mb_strlen( $masked ) > self::MAX_MESSAGE_LENGTH ? mb_substr( $masked, 0, self::MAX_MESSAGE_LENGTH ) . '…' : $masked;
	}

	/**
	 * Keep only the class and location of an uncaught exception that PHP did not raise itself.
	 *
	 * @param string $message Fatal error message, with server paths already shortened.
	 * @return string
	 */
	private function summarize_uncaught_exception( string $message ): string {
		if ( ! preg_match( '/^Uncaught ([\w\\\\]+): /', $message, $uncaught ) ) {
			return $message;
		}

		$class = ltrim( $uncaught[1], '\\' );
		if ( in_array( $class, self::ENGINE_ERROR_CLASSES, true ) ) {
			return $message;
		}

		$location = preg_match( '/ in (\S+:\d+)\s*$/', $message, $in ) ? ' in ' . $in[1] : '';
		return sprintf(
			/* translators: 1: Exception class name, 2: " in <file>:<line>" or an empty string. */
			__( 'Uncaught %1$s%2$s (message not returned: it was written by the code that threw it)', 'woocommerce' ),
			$class,
			$location
		);
	}
}
