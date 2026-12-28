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
	 * PHP raises these itself, with messages that name code rather than data. Extension code can throw them
	 * with its own text too, so their message is kept only when they come from WooCommerce or WordPress files.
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
		'UnhandledMatchError',
	);

	/**
	 * Starts of fatal error messages that PHP writes itself and that carry no location. Any other fatal error
	 * without a location, such as trigger_error() text or an entry an extension logged, keeps no message.
	 *
	 * @var string[]
	 */
	private const ENGINE_FATAL_PREFIXES = array(
		'Allowed memory size of ',
		'Out of memory',
		'Maximum execution time of ',
		'syntax error, ',
		'Cannot redeclare ',
		'Cannot declare class ',
		'Declaration of ',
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
		// Windows paths get forward slashes, so the rules below shorten them as well. Only backslashes change, so reading past the path is harmless.
		$message = (string) preg_replace_callback( '#(?<![\w\\\\])[A-Za-z]:\\\\[^\n\'"()?&=,;:]*#', static fn( array $path ): string => wp_normalize_path( $path[0] ), $message );
		if ( $is_fatal_error ) {
			$message = $this->summarize_fatal_error( $message );
		}

		$message = str_replace(
			array( untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ), untrailingslashit( wp_normalize_path( ABSPATH ) ) . '/' ),
			array( 'wp-content', '' ),
			$message
		);
		$rules   = array(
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
			array( '#(?<![A-Za-z0-9+/=-])(?=[A-Za-z0-9+/=-]*\d)(?=[A-Za-z0-9+/=-]*[A-Za-z])[A-Za-z0-9+/=-]{24,}#', '[redacted]' ),
		);

		$masked = preg_replace( array_column( $rules, 0 ), array_column( $rules, 1 ), $message );
		if ( null === $masked ) {
			return __( '[The message is not returned because it could not be masked.]', 'woocommerce' );
		}

		return mb_strlen( $masked ) > self::MAX_MESSAGE_LENGTH ? mb_substr( $masked, 0, self::MAX_MESSAGE_LENGTH ) . '…' : $masked;
	}

	/**
	 * Keep the message of a fatal error only when PHP wrote it about WooCommerce or WordPress code; otherwise keep
	 * only its type and location. Extensions can forge any of these shapes, so this guards against careless logging only.
	 *
	 * @param string $message Fatal error message, with server paths not yet shortened.
	 * @return string
	 */
	private function summarize_fatal_error( string $message ): string {
		// The greedy start finds the last " in ", and the path may contain spaces, as in Local's "Local Sites".
		$has_location = (bool) preg_match( '#^.* in ((/[^\n]*|[A-Za-z]:/[^\n]*):\d+)\s*$#s', $message, $in );
		$location     = $has_location ? ' in ' . $in[1] : '';
		$file         = $has_location ? $in[2] : '';

		if ( ! preg_match( '/^Uncaught ([\w\\\\]+): /', $message, $uncaught ) ) {
			foreach ( self::ENGINE_FATAL_PREFIXES as $prefix ) {
				if ( 0 === strpos( $message, $prefix ) ) {
					return $message;
				}
			}
			/* translators: %s: " in <file>:<line>" or an empty string. */
			return sprintf( __( 'Fatal error%s (message not returned: it may contain text written by an extension)', 'woocommerce' ), $location );
		}

		$class = ltrim( $uncaught[1], '\\' );
		if ( in_array( $class, self::ENGINE_ERROR_CLASSES, true ) && $this->is_core_file( $file ) ) {
			return $message;
		}

		return sprintf(
			/* translators: 1: Exception class name, 2: " in <file>:<line>" or an empty string. */
			__( 'Uncaught %1$s%2$s (message not returned: it may contain text written by an extension)', 'woocommerce' ),
			$class,
			$location
		);
	}

	/**
	 * Whether a file belongs to WooCommerce or to WordPress outside wp-content.
	 *
	 * @param string $file Absolute file path.
	 * @return bool
	 */
	private function is_core_file( string $file ): bool {
		if ( '' === $file ) {
			return false;
		}
		foreach ( array( WC_ABSPATH, ABSPATH . 'wp-includes/', ABSPATH . 'wp-admin/' ) as $directory ) {
			$directory = wp_normalize_path( $directory );
			if ( 0 === strpos( $file, $directory ) ) {
				return true;
			}
		}
		return false;
	}
}
