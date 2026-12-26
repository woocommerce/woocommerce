<?php
/**
 * Writes the list of WordPress functions that are defined before any plugin file is included.
 *
 * Usage: php generate-always-loaded-wordpress-functions.php <path to the root of a WordPress X.Y.0 release, holding wp-settings.php>
 *
 * Only `require`/`include` statements outside any block count, so files WordPress loads only on
 * multisite, on demand, or after plugins (pluggable.php) stay out of the list. The compat files are
 * skipped too: they polyfill PHP functions, which PHPStan resolves against the analysed PHP version.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

if ( 'cli' !== PHP_SAPI || 2 !== count( $argv ) ) {
	fwrite( STDERR, "Usage: php {$argv[0]} <wordpress-root>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI script, WordPress is not loaded.
	exit( 1 );
}

$wordpress_root = rtrim( $argv[1], '/' );
$output_file    = dirname( __DIR__ ) . '/always-loaded-wordpress-functions.php';

// Point releases add functions that X.Y.0 sites lack, and pre-releases are not a supported minimum.
$version_file = (string) file_get_contents( $wordpress_root . '/wp-includes/version.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI script, WordPress is not loaded.
if ( 1 !== preg_match( '/^\$wp_version = \'(\d+\.\d+)(?:\.0)?(?:-src)?\';$/m', $version_file, $matches ) ) {
	fwrite( STDERR, "Generate the list from an X.Y.0 release of WordPress, not a point release or pre-release.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI script, WordPress is not loaded.
	exit( 1 );
}
$version = $matches[1];

/**
 * Returns the files a PHP file loads at its top level, as paths relative to the WordPress root.
 * When $stop_at is given, scanning ends at the first call to that function.
 */
$top_level_includes = static function ( string $file, ?string $stop_at = null ) use ( $wordpress_root ): array {
	$tokens   = token_get_all( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI script, WordPress is not loaded.
	$includes = array();
	$depth    = 0;
	$count    = count( $tokens );

	for ( $i = 0; $i < $count; $i++ ) {
		$token = $tokens[ $i ];
		if ( '{' === $token || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			++$depth;
			continue;
		}
		if ( '}' === $token ) {
			--$depth;
			continue;
		}
		if ( ! is_array( $token ) ) {
			continue;
		}
		if ( null !== $stop_at && T_STRING === $token[0] && $stop_at === $token[1] ) {
			break;
		}
		if ( 0 !== $depth || ! in_array( $token[0], array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) ) {
			continue;
		}

		$statement = '';
		for ( $j = $i + 1; $j < $count && ';' !== $tokens[ $j ]; $j++ ) {
			$statement .= is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ];
		}

		// Only paths WordPress builds from ABSPATH . WPINC or __DIR__ can be resolved without running it.
		if ( preg_match( "/^\s*ABSPATH\s*\.\s*WPINC\s*\.\s*'([^']+)'\s*$/", $statement, $matches ) ) {
			$includes[] = 'wp-includes' . $matches[1];
		} elseif ( preg_match( "/^\s*ABSPATH\s*\.\s*'([^']+)'\s*$/", $statement, $matches ) ) {
			$includes[] = ltrim( $matches[1], '/' );
		} elseif ( preg_match( "/^\s*__DIR__\s*\.\s*'([^']+)'\s*$/", $statement, $matches ) ) {
			$includes[] = substr( dirname( $file ) . $matches[1], strlen( $wordpress_root ) + 1 );
		}
	}

	return $includes;
};

/**
 * Returns the names of the functions a PHP file declares outside of classes, lowercased.
 */
$declared_functions = static function ( string $file ): array {
	$tokens          = token_get_all( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI script, WordPress is not loaded.
	$functions       = array();
	$depth           = 0;
	$class_depths    = array();
	$expecting_class = false;
	$count           = count( $tokens );

	for ( $i = 0; $i < $count; $i++ ) {
		$token = $tokens[ $i ];
		if ( '{' === $token || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			++$depth;
			if ( $expecting_class ) {
				$class_depths[]  = $depth;
				$expecting_class = false;
			}
			continue;
		}
		if ( '}' === $token ) {
			if ( array() !== $class_depths && end( $class_depths ) === $depth ) {
				array_pop( $class_depths );
			}
			--$depth;
			continue;
		}
		if ( ! is_array( $token ) ) {
			continue;
		}
		if ( in_array( $token[0], array( T_CLASS, T_INTERFACE, T_TRAIT ), true ) || ( defined( 'T_ENUM' ) && T_ENUM === $token[0] ) ) {
			$expecting_class = true;
			continue;
		}
		if ( T_FUNCTION !== $token[0] || array() !== $class_depths ) {
			continue;
		}

		$next = $i + 1;
		while ( $next < $count && is_array( $tokens[ $next ] ) && in_array( $tokens[ $next ][0], array( T_WHITESPACE, T_COMMENT ), true ) ) {
			++$next;
		}
		if ( $next < $count && is_array( $tokens[ $next ] ) && T_STRING === $tokens[ $next ][0] ) {
			$functions[] = strtolower( $tokens[ $next ][1] );
		}
	}

	return $functions;
};

$queue     = $top_level_includes( $wordpress_root . '/wp-settings.php', 'wp_get_mu_plugins' );
$visited   = array();
$functions = array();

while ( array() !== $queue ) {
	$relative = array_shift( $queue );
	if ( isset( $visited[ $relative ] ) ) {
		continue;
	}
	$visited[ $relative ] = true;
	if ( 0 === strpos( $relative, 'wp-includes/compat' ) ) {
		continue;
	}

	$file_path = $wordpress_root . '/' . $relative;
	if ( ! is_file( $file_path ) ) {
		fwrite( STDERR, "Skipping missing file: {$relative}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI script, WordPress is not loaded.
		continue;
	}

	array_push( $functions, ...$declared_functions( $file_path ) );
	array_push( $queue, ...$top_level_includes( $file_path ) );
}

$functions = array_values( array_unique( $functions ) );
sort( $functions );

$lines = array_map(
	static function ( string $name ): string {
		return "\t\t'{$name}',";
	},
	$functions
);

$contents = <<<PHP
<?php
/**
 * WordPress functions defined before any plugin file is included, as of WordPress {$version}.
 *
 * Generated by bin/generate-always-loaded-wordpress-functions.php; regenerate it when the minimum WordPress version changes.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

return array(
	'wordpress_version' => '{$version}',
	'functions'         => array(

PHP;

$contents .= implode( "\n", $lines ) . "\n\t),\n);\n";

file_put_contents( $output_file, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI script, WordPress is not loaded.
echo count( $functions ) . ' functions from ' . count( $visited ) . " files written to {$output_file}\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.
