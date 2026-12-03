<?php
/**
 * Plugin Name: WP-CLI Bridge
 * Description: Executes the small set of WP-CLI commands the Woo Core E2E specs issue, over REST, so the same specs run on QIT and on wp-env.
 *
 * WooCommerce Core's suite reaches WP-CLI through `wp-env run cli`. QIT has no
 * wp-env: WP-CLI is only available in `qit-test.json` `phases.globalSetup`, which
 * finishes before Playwright starts, and the Playwright process itself runs on the
 * host rather than inside the container. Rather than fork every spec that needs a
 * CLI call, this exposes the same operations over REST and `utils/cli.ts` speaks
 * to it when `IS_QIT` is `true`, keeping `wpCLI()`'s signature. A string command
 * arrives as `command` and is tokenized here; an argument array arrives as `args`
 * and is used as is, so values with spaces, quotes or JSON keep their meaning.
 *
 * Only the commands the specs actually issue are implemented. Anything else is
 * rejected loudly, so an unported command surfaces as a clear error instead of a
 * silent no-op — and so this stays a bounded surface rather than remote shell
 * execution.
 *
 * @package Automattic\WooCommerce\E2EPlaywright
 */

declare(strict_types=1);

/**
 * Split a command string into argv the way the shell under `wp-env run cli` does: single quotes are literal, and a
 * backslash escapes the next character outside quotes and `"`, `\\`, `$` or a backtick inside double quotes.
 *
 * @param string $command The command string.
 * @return array<int, string>
 * @throws InvalidArgumentException When a quote is left open.
 */
function qit_e2e_cli_tokenize( string $command ): array {
	$tokens  = array();
	$current = '';
	$quote   = null;
	$started = false;

	$length = strlen( $command );

	for ( $i = 0; $i < $length; $i++ ) {
		$char = $command[ $i ];
		$next = $i + 1 < $length ? $command[ $i + 1 ] : null;

		if ( "'" === $quote ) {
			if ( "'" === $char ) {
				$quote = null;
			} else {
				$current .= $char;
			}
			continue;
		}

		if ( '"' === $quote ) {
			if ( '\\' === $char && null !== $next && false !== strpos( '"\\$`', $next ) ) {
				$current .= $next;
				++$i;
			} elseif ( '"' === $char ) {
				$quote = null;
			} else {
				$current .= $char;
			}
			continue;
		}

		if ( '\\' === $char && null !== $next ) {
			$current .= $next;
			$started  = true;
			++$i;
			continue;
		}

		if ( "'" === $char || '"' === $char ) {
			$quote   = $char;
			$started = true;
			continue;
		}

		if ( ' ' === $char || "\t" === $char || "\n" === $char ) {
			if ( '' !== $current || $started ) {
				$tokens[] = $current;
				$current  = '';
				$started  = false;
			}
			continue;
		}

		$current .= $char;
	}

	if ( null !== $quote ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message goes into a JSON REST response, not HTML.
		throw new InvalidArgumentException( sprintf( 'Unterminated %s quote in WP-CLI command: "%s".', $quote, $command ) );
	}

	if ( '' !== $current || $started ) {
		$tokens[] = $current;
	}

	return $tokens;
}

/**
 * Rewrite a hardcoded `wp_` user-meta prefix to this install's real blog prefix.
 *
 * Per-screen preferences like `wp_metaboxhidden_<screen>` are blog-prefixed user
 * meta. WooCommerce Core's specs hardcode the `wp_` prefix because wp-env always
 * uses it; QIT does not provision the environment, so the prefix is not
 * guaranteed. Resolving it here keeps the spec the same for both environments.
 *
 * @param string $key The user meta key.
 * @return string The key with the correct blog prefix.
 */
function qit_e2e_cli_resolve_blog_prefix( string $key ): string {
	global $wpdb;

	$prefix = $wpdb->get_blog_prefix();

	if ( 'wp_' === $prefix || 0 !== strpos( $key, 'wp_' ) ) {
		return $key;
	}

	return $prefix . substr( $key, strlen( 'wp_' ) );
}

/**
 * Build a bridge result in the shape `wp-env run cli` returns.
 *
 * @param string $stdout    Standard output.
 * @param string $stderr    Standard error.
 * @param int    $exit_code Exit code; non-zero makes `wpCLI()` throw.
 * @return array{stdout:string,stderr:string,exit_code:int}
 */
function qit_e2e_cli_result( string $stdout, string $stderr = '', int $exit_code = 0 ): array {
	return array(
		'stdout'    => $stdout,
		'stderr'    => $stderr,
		'exit_code' => $exit_code,
	);
}

/**
 * Find a user the way WP-CLI's user fetcher does: by ID, then login, then email.
 *
 * @param string $user The user ID, login or email.
 * @return WP_User|false
 */
function qit_e2e_cli_find_user( string $user ) {
	if ( ctype_digit( $user ) ) {
		return get_userdata( (int) $user );
	}

	$found = get_user_by( 'login', $user );

	return $found ? $found : get_user_by( 'email', $user );
}

/**
 * Run one of the supported WP-CLI commands, with WP-CLI's arity, flags, messages and exit codes.
 *
 * @param array<int, string> $argv The command's arguments, e.g. `[ 'wp', 'user', 'meta', 'delete', '1', 'foo' ]`.
 * @return array{stdout:string,stderr:string,exit_code:int}
 * @throws InvalidArgumentException When the command, its arity or one of its flags is not supported.
 */
function qit_e2e_cli_execute( array $argv ): array {
	$unsupported = new InvalidArgumentException(
		sprintf(
			'Unsupported WP-CLI command: "%s". Add it to envs/qit/mu-plugins/wp-cli-bridge.php if a QIT spec needs it.',
			implode( ' ', $argv )
		)
	);

	if ( isset( $argv[0] ) && 'wp' === $argv[0] ) {
		array_shift( $argv );
	}

	$json_format = false;
	$positional  = array();

	foreach ( $argv as $arg ) {
		if ( '--format=json' === $arg ) {
			$json_format = true;
		} elseif ( 0 === strpos( $arg, '--' ) ) {
			// `--skip-plugins`, `--skip-themes` and `--user=` only shape a real WP-CLI bootstrap, which is not
			// what runs here; any other flag would change the command's meaning, so it is refused.
			if ( ! in_array( $arg, array( '--skip-plugins', '--skip-themes' ), true ) && 0 !== strpos( $arg, '--user=' ) ) {
				throw $unsupported;
			}
		} else {
			$positional[] = $arg;
		}
	}

	$subcommand = implode( ' ', array_slice( $positional, 0, 3 ) );

	if ( array( 'core', 'version' ) === $positional && ! $json_format ) {
		return qit_e2e_cli_result( get_bloginfo( 'version' ) . "\n" );
	}

	if ( 'user meta update' === $subcommand && 6 === count( $positional ) ) {
		list( , , , $user_arg, $key, $value ) = $positional;
	} elseif ( 'user meta delete' === $subcommand && 5 === count( $positional ) && ! $json_format ) {
		list( , , , $user_arg, $key ) = $positional;
	} else {
		throw $unsupported;
	}

	$user = qit_e2e_cli_find_user( $user_arg );

	if ( ! $user ) {
		return qit_e2e_cli_result( '', sprintf( "Error: Invalid user ID, email or login: '%s'\n", $user_arg ), 1 );
	}

	$key = qit_e2e_cli_resolve_blog_prefix( $key );

	if ( 'user meta delete' === $subcommand ) {
		if ( ! delete_user_meta( $user->ID, wp_slash( $key ) ) ) {
			return qit_e2e_cli_result( '', "Error: Failed to delete custom field.\n", 1 );
		}

		return qit_e2e_cli_result( sprintf( "Success: Deleted custom field '%s'.\n", $key ) );
	}

	if ( $json_format ) {
		$value = json_decode( $value, true );

		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return qit_e2e_cli_result( '', sprintf( "Error: Invalid JSON: %s\n", json_last_error_msg() ), 1 );
		}
	}

	// WordPress unslashes meta on write, so WP-CLI slashes it first; without this, backslashes are lost.
	if ( update_user_meta( $user->ID, wp_slash( $key ), wp_slash( $value ) ) ) {
		return qit_e2e_cli_result( sprintf( "Success: Updated custom field '%s'.\n", $key ) );
	}

	if ( get_user_meta( $user->ID, $key, true ) === $value ) {
		return qit_e2e_cli_result( sprintf( "Success: Value passed for custom field '%s' is unchanged.\n", $key ) );
	}

	return qit_e2e_cli_result( '', sprintf( "Error: Failed to update custom field '%s'.\n", $key ), 1 );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'e2e-cli',
			'/run',
			array(
				'methods'             => 'POST',
				'callback'            => function ( WP_REST_Request $request ) {
					$args = $request['args'];

					if ( null !== $args && ( ! is_array( $args ) || array_filter( $args, 'is_string' ) !== $args ) ) {
						return new WP_REST_Response( array( 'message' => '`args` must be an array of strings.' ), 400 );
					}

					try {
						$result = qit_e2e_cli_execute( null !== $args ? array_values( $args ) : qit_e2e_cli_tokenize( (string) $request['command'] ) );
					} catch ( InvalidArgumentException $e ) {
						return new WP_REST_Response( array( 'message' => $e->getMessage() ), 400 );
					}

					return new WP_REST_Response( $result, 200 );
				},
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);
	}
);
