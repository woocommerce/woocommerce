<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

use Automattic\WooCommerce\Testing\Tools\CodeHacking\CodeHacker;

/**
 * Reads WooCommerce's PHP files with the tokenizer.
 *
 * It finds the function that holds a line, the hooks, setting reads and pluggable calls written in a function's body,
 * the pluggable functions WooCommerce defines, and the classes that extend WC_Product.
 */
class SourceScanner {

	/**
	 * Functions that fire a hook whose name is their first argument.
	 *
	 * @var string[]
	 */
	const HOOK_FUNCTIONS = array(
		'apply_filters',
		'apply_filters_ref_array',
		'apply_filters_deprecated',
		'do_action',
		'do_action_ref_array',
		'do_action_deprecated',
		'wc_do_deprecated_action',
	);

	/**
	 * Functions that run a deprecated hook name in place of the hook named by their fourth argument.
	 *
	 * @var string[]
	 */
	const DEPRECATED_FUNCTIONS = array(
		'apply_filters_deprecated',
		'do_action_deprecated',
		'wc_do_deprecated_action',
	);

	/**
	 * Functions that read a setting whose name is their first argument.
	 *
	 * @var string[]
	 */
	const SETTING_FUNCTIONS = array(
		'get_option',
		'get_site_option',
		'get_network_option',
		'get_transient',
		'get_site_transient',
	);

	/**
	 * What PHP's escapes of one character in double quotes stand for, by the character after the backslash.
	 *
	 * @var array<string, string>
	 */
	const ESCAPES = array(
		'n'  => "\n",
		'r'  => "\r",
		't'  => "\t",
		'v'  => "\v",
		'e'  => "\e",
		'f'  => "\f",
		'\\' => '\\',
		'$'  => '$',
		'"'  => '"',
	);

	/**
	 * Parsed files: path => array{ranges: array, tokens: array}.
	 *
	 * @var array
	 */
	private $files = array();

	/**
	 * Function looked up per file and line: "file:line" => function id or ''.
	 *
	 * @var array
	 */
	private $lines = array();

	/**
	 * The calls each file makes, read once: file => lowercase function name => the first and last line of each call.
	 *
	 * @var array<string, array<string, array<int, int[]>>>
	 */
	private $call_spans = array();

	/**
	 * The WooCommerce plugin folder, with a trailing slash.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Constructor.
	 *
	 * @param string|null $root The WooCommerce plugin folder; WC_ABSPATH by default.
	 */
	public function __construct( ?string $root = null ) {
		$this->root = trailingslashit( $root ?? WC_ABSPATH );
	}

	/**
	 * Whether a file is one of WooCommerce's own: in the plugin, outside its tests and third-party libraries.
	 *
	 * @param string $file Absolute path.
	 * @return bool
	 */
	public function is_woocommerce_file( string $file ): bool {
		if ( 0 !== strpos( $file, $this->root ) ) {
			return false;
		}
		$relative = substr( $file, strlen( $this->root ) );
		foreach ( array( 'includes/', 'src/', 'packages/', 'templates/' ) as $folder ) {
			if ( 0 === strpos( $relative, $folder ) ) {
				return false === strpos( $relative, '/vendor/' ) && false === strpos( $relative, '/node_modules/' );
			}
		}
		return 'woocommerce.php' === $relative;
	}

	/**
	 * A path relative to the WooCommerce plugin folder, or the path itself outside it.
	 *
	 * @param string $file Absolute path.
	 * @return string
	 */
	public function relative( string $file ): string {
		return 0 === strpos( $file, $this->root ) ? substr( $file, strlen( $this->root ) ) : $file;
	}

	/**
	 * The innermost function, method or closure of a WooCommerce file that holds a line.
	 *
	 * @param string $file Absolute path.
	 * @param int    $line Line number.
	 * @return string Function id ("file:start-end"), or '' outside any function.
	 */
	public function function_at( string $file, int $line ): string {
		$key = $file . ':' . $line;
		if ( isset( $this->lines[ $key ] ) ) {
			return $this->lines[ $key ];
		}
		$found = '';
		$size  = PHP_INT_MAX;
		foreach ( $this->parse( $file )['ranges'] as $range ) {
			if ( $range['start'] <= $line && $line <= $range['end'] && $range['end'] - $range['start'] < $size ) {
				$found = $range['id'];
				$size  = $range['end'] - $range['start'];
			}
		}
		$this->lines[ $key ] = $found;
		return $found;
	}

	/**
	 * The line a call starts on, from the line a backtrace gives for it, or null when that line could belong to
	 * several calls. PHP 8.2 and later give the line of the function's name, the call's own line. PHP 8.1 and earlier
	 * give a line inside the arguments of a call written over several lines (see only_call_holding()). A line that
	 * starts more than one call to the function is null too, as only one of them may have run.
	 *
	 * @param string $file   File.
	 * @param int    $line   Line the backtrace gives.
	 * @param string $callee Name of the called function.
	 * @return int|null
	 */
	public function call_line( string $file, int $line, string $callee ): ?int {
		$start = PHP_VERSION_ID >= 80200 ? $line : $this->only_call_holding( $file, $line, $callee );
		if ( null === $start ) {
			return null;
		}
		$calls = 0;
		foreach ( $this->spans( $file )[ strtolower( $callee ) ] ?? array() as list( $first ) ) {
			$calls += (int) ( $first === $start );
		}
		return $calls > 1 ? null : $start;
	}

	/**
	 * The first line of the only call to a function whose text holds a line: the line itself when no call holds it,
	 * and null when several do, as a call nested in another's arguments may not have run.
	 *
	 * @param string $file   File.
	 * @param int    $line   Line inside a call.
	 * @param string $callee Name of the called function.
	 * @return int|null
	 */
	public function only_call_holding( string $file, int $line, string $callee ): ?int {
		$starts = array();
		foreach ( $this->spans( $file )[ strtolower( $callee ) ] ?? array() as list( $first, $last ) ) {
			if ( $first <= $line && $line <= $last ) {
				$starts[] = $first;
			}
		}
		if ( count( $starts ) > 1 ) {
			return null;
		}
		return $starts ? $starts[0] : $line;
	}

	/**
	 * The function calls a file makes, read once.
	 *
	 * @param string $file File.
	 * @return array<string, array<int, int[]>> See call_spans_of().
	 */
	private function spans( string $file ): array {
		if ( ! isset( $this->call_spans[ $file ] ) ) {
			$this->call_spans[ $file ] = $this->call_spans_of( $file );
		}
		return $this->call_spans[ $file ];
	}

	/**
	 * The function calls a file makes, by lowercase function name, each as the line of its name and the line of its
	 * closing parenthesis.
	 *
	 * @param string $file File.
	 * @return array<string, array<int, int[]>>
	 */
	private function call_spans_of( string $file ): array {
		$tokens = $this->parse( $file )['tokens'];
		$kinds  = array( T_STRING, defined( 'T_NAME_FULLY_QUALIFIED' ) ? constant( 'T_NAME_FULLY_QUALIFIED' ) : T_STRING );
		$count  = count( $tokens );
		$spans  = array();
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || ! in_array( $tokens[ $i ][0], $kinds, true ) || ! $this->is_function_call( $tokens, $i ) ) {
				continue;
			}
			$depth = 0;
			for ( $j = (int) $this->next_code_index( $tokens, $i ); $j < $count; $j++ ) {
				if ( $this->opens( $tokens[ $j ] ) ) {
					++$depth;
				} elseif ( in_array( $tokens[ $j ], array( ')', ']', '}' ), true ) && 0 === --$depth ) {
					break;
				}
			}
			$spans[ strtolower( ltrim( $tokens[ $i ][1], '\\' ) ) ][] = array( $tokens[ $i ][2], $this->line_of( $tokens, min( $j, $count - 1 ) ) );
		}
		return $spans;
	}

	/**
	 * Describes a function id: its name for messages, its key for the model (the fully qualified class and method, or
	 * function name), its file and its line.
	 *
	 * @param string $function_id Function id.
	 * @return array{name: string, key: string, file: string, line: int}
	 */
	public function describe( string $function_id ): array {
		list( $file, $range ) = $this->split_id( $function_id );
		foreach ( $this->parse( $file )['ranges'] as $candidate ) {
			if ( $candidate['id'] === $function_id ) {
				return array(
					'name' => $candidate['name'],
					'key'  => $candidate['key'],
					'file' => $this->relative( $file ),
					'line' => $candidate['start'],
				);
			}
		}
		return array(
			'name' => $range,
			'key'  => $range,
			'file' => $this->relative( $file ),
			'line' => (int) $range,
		);
	}

	/**
	 * The hooks, setting reads and calls in a function's body. A hook or setting whose name is a literal or a class
	 * constant is listed by name. One whose name is built at run time is listed under "built", by its name expression
	 * as written, such as "$this->get_option_key()", with the pattern of its literal parts, with "*" for each other
	 * part, such as "woocommerce_*_settings", or null when it has no literal part. Each is listed with the lines that
	 * write it, each with the functions called there, such as "get_option".
	 *
	 * A call that runs a deprecated name in place of a hook is also listed under "deprecated", with the hook named as
	 * its replacement when that is a literal.
	 *
	 * @param string $function_id Function id.
	 * @return array{hooks: array<string, array<int, string[]>>, settings: array<string, array<int, string[]>>, built: array{hooks: array<string, array{pattern: string|null, lines: array<int, string[]>}>, settings: array<string, array{pattern: string|null, lines: array<int, string[]>}>}, deprecated: array<string, array{replacement: string|null, lines: int[]}>, calls: array<string, int[]>} Names and expressions, each with its lines (line => called functions), and calls by function with their lines.
	 */
	public function references( string $function_id ): array {
		list( $file ) = $this->split_id( $function_id );
		$parsed       = $this->parse( $file );
		$range        = null;
		foreach ( $parsed['ranges'] as $candidate ) {
			if ( $candidate['id'] === $function_id ) {
				$range = $candidate;
				break;
			}
		}
		$found = array(
			'hooks'      => array(),
			'settings'   => array(),
			'built'      => array(
				'hooks'    => array(),
				'settings' => array(),
			),
			'deprecated' => array(),
			'calls'      => array(),
		);
		if ( ! $range ) {
			return $found;
		}
		$tokens          = $parsed['tokens'];
		$fully_qualified = defined( 'T_NAME_FULLY_QUALIFIED' ) ? constant( 'T_NAME_FULLY_QUALIFIED' ) : T_STRING;
		for ( $i = $range['first']; $i <= $range['last']; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || ! in_array( $tokens[ $i ][0], array( T_STRING, $fully_qualified ), true ) || ! $this->is_function_call( $tokens, $i ) ) {
				continue;
			}
			$name = strtolower( ltrim( $tokens[ $i ][1], '\\' ) );
			if ( false !== strpos( $name, '\\' ) ) {
				continue;
			}
			$line                      = $tokens[ $i ][2];
			$found['calls'][ $name ][] = $line;
			if ( ! in_array( $name, self::HOOK_FUNCTIONS, true ) && ! in_array( $name, self::SETTING_FUNCTIONS, true ) ) {
				continue;
			}
			$argument = $this->argument_tokens( $tokens, $i, 'get_network_option' === $name ? 1 : 0 );
			$parts    = null === $argument ? null : $this->argument_parts( $argument, $range['class'] );
			if ( null === $parts ) {
				continue;
			}
			$group = in_array( $name, self::HOOK_FUNCTIONS, true ) ? 'hooks' : 'settings';
			if ( in_array( null, $parts, true ) ) {
				$expression = $this->expression( $argument );
				$found['built'][ $group ][ $expression ]['pattern']          = array_filter( $parts, 'is_string' ) ? implode( '', array_map( fn( $part ) => $part ?? '*', $parts ) ) : null;
				$found['built'][ $group ][ $expression ]['lines'][ $line ][] = $name;
			} else {
				$found[ $group ][ implode( '', $parts ) ][ $line ][] = $name;
			}
			if ( in_array( $name, self::DEPRECATED_FUNCTIONS, true ) && ! in_array( null, $parts, true ) ) {
				$replacement_argument                              = $this->argument_tokens( $tokens, $i, 3 );
				$replacement                                       = null === $replacement_argument ? null : $this->argument_parts( $replacement_argument, $range['class'] );
				$deprecated                                        = implode( '', $parts );
				$found['deprecated'][ $deprecated ]['replacement'] = $replacement && ! in_array( null, $replacement, true ) ? implode( '', $replacement ) : null;
				$found['deprecated'][ $deprecated ]['lines'][]     = $line;
			}
		}
		return $found;
	}

	/**
	 * The pluggable functions a set of files defines: functions declared only when no function of that name exists.
	 *
	 * @param string[] $files Absolute paths.
	 * @return array<string, string> Function name => file and line of its definition.
	 */
	public function pluggable_functions( array $files ): array {
		$found = array();
		foreach ( $files as $file ) {
			$tokens   = $this->tokens( $file );
			$guarded  = array();
			$declared = array();
			$count    = count( $tokens );
			for ( $i = 0; $i < $count; $i++ ) {
				if ( ! is_array( $tokens[ $i ] ) ) {
					continue;
				}
				if ( T_STRING === $tokens[ $i ][0] && 'function_exists' === strtolower( $tokens[ $i ][1] ) && '!' === $this->previous_code( $tokens, $i ) ) {
					$argument = $this->argument_tokens( $tokens, $i, 0 );
					$parts    = null === $argument ? null : $this->argument_parts( $argument, '' );
					if ( $parts && ! in_array( null, $parts, true ) ) {
						$guarded[ strtolower( implode( '', $parts ) ) ] = true;
					}
				}
				if ( T_FUNCTION === $tokens[ $i ][0] ) {
					$next = $this->next_code_index( $tokens, $i );
					if ( null !== $next && is_array( $tokens[ $next ] ) && T_STRING === $tokens[ $next ][0] ) {
						$declared[ strtolower( $tokens[ $next ][1] ) ] = $this->relative( $file ) . ':' . $tokens[ $next ][2];
					}
				}
			}
			foreach ( $declared as $name => $where ) {
				if ( isset( $guarded[ $name ] ) ) {
					$found[ $name ] = $where;
				}
			}
		}
		ksort( $found );
		return $found;
	}

	/**
	 * The classes a use statement imports, by the name the file gives each, in lower case: its alias or the last part
	 * of its name. A use statement of functions or constants imports no class.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $index  Index of the use keyword.
	 * @return array<string, string> Name in the file => fully qualified class name.
	 */
	private function imports( array $tokens, int $index ): array {
		$text  = '';
		$count = count( $tokens );
		for ( $i = $index + 1; $i < $count && ';' !== $tokens[ $i ]; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || ! in_array( $tokens[ $i ][0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$text .= is_array( $tokens[ $i ] ) ? $tokens[ $i ][1] : $tokens[ $i ];
			}
		}
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );
		if ( '' === $text || '(' === $text[0] || preg_match( '/^(function|const) /i', $text ) ) {
			return array();
		}
		$prefix = '';
		$group  = strpos( $text, '{' );
		if ( false !== $group ) {
			$prefix = substr( $text, 0, $group );
			$text   = trim( substr( $text, $group + 1 ), ' }' );
		}
		$imports = array();
		foreach ( explode( ',', $text ) as $clause ) {
			$parts = (array) preg_split( '/ as /i', trim( $clause ) );
			$name  = trim( $prefix . $parts[0], '\\ ' );
			if ( '' !== $name ) {
				$imports[ strtolower( trim( (string) ( $parts[1] ?? substr( (string) strrchr( '\\' . $name, '\\' ), 1 ) ) ) ) ] = $name;
			}
		}
		return $imports;
	}

	/**
	 * The fully qualified name of a class as a file writes it, as PHP resolves it: through the file's imports, or in
	 * its namespace.
	 *
	 * @param string                $written The name as written.
	 * @param string                $prefix  The file's namespace, with a trailing separator, or ''.
	 * @param array<string, string> $imports The file's imports, as imports() reads them.
	 * @return string
	 */
	private function resolve_class( string $written, string $prefix, array $imports ): string {
		if ( '\\' === $written[0] ) {
			return ltrim( $written, '\\' );
		}
		$parts = explode( '\\', $written );
		$first = strtolower( $parts[0] );
		if ( isset( $imports[ $first ] ) ) {
			$parts[0] = $imports[ $first ];
			return implode( '\\', $parts );
		}
		return $prefix . $written;
	}

	/**
	 * Whether the class keyword at an index declares an abstract class.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $index  Index of the class keyword.
	 * @return bool
	 */
	private function is_abstract( array $tokens, int $index ): bool {
		for ( $i = $index - 1; $i >= 0; $i-- ) {
			if ( is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_FINAL ), true ) ) {
				continue;
			}
			if ( is_array( $tokens[ $i ] ) && 'readonly' === strtolower( $tokens[ $i ][1] ) ) {
				continue;
			}
			return is_array( $tokens[ $i ] ) && T_ABSTRACT === $tokens[ $i ][0];
		}
		return false;
	}

	/**
	 * The classes a set of files declares, with the class each extends and whether it is abstract.
	 *
	 * @param string[] $files Absolute paths.
	 * @return array<string, array{parent: string, where: string, abstract: bool}> Class name => its parent, where it is
	 *                                                                             declared, and whether it is abstract.
	 */
	public function class_parents( array $files ): array {
		$found = array();
		foreach ( $files as $file ) {
			$tokens    = $this->tokens( $file );
			$namespace = '';
			$imports   = array();
			$depth     = 0;
			$count     = count( $tokens );
			for ( $i = 0; $i < $count; $i++ ) {
				if ( $this->opens( $tokens[ $i ] ) && '(' !== $tokens[ $i ] && '[' !== $tokens[ $i ] ) {
					++$depth;
					continue;
				}
				if ( '}' === $tokens[ $i ] ) {
					--$depth;
					continue;
				}
				if ( ! is_array( $tokens[ $i ] ) ) {
					continue;
				}
				if ( T_NAMESPACE === $tokens[ $i ][0] ) {
					$next = $this->next_code_index( $tokens, $i );
					$name = null === $next ? '' : $this->read_name( $tokens, $next );
					if ( '' !== $name ) {
						$namespace = trim( $name, '\\' ) . '\\';
						$imports   = array();
					}
					continue;
				}
				if ( T_USE === $tokens[ $i ][0] && 0 === $depth ) {
					$imports = array_merge( $imports, $this->imports( $tokens, $i ) );
					continue;
				}
				if ( T_CLASS !== $tokens[ $i ][0] || in_array( $this->previous_code( $tokens, $i ), array( '::', 'new' ), true ) ) {
					continue;
				}
				$name_index = $this->next_code_index( $tokens, $i );
				if ( null === $name_index || ! is_array( $tokens[ $name_index ] ) || T_STRING !== $tokens[ $name_index ][0] ) {
					continue;
				}
				$extends = $this->next_code_index( $tokens, $name_index );
				if ( null === $extends || ! is_array( $tokens[ $extends ] ) || T_EXTENDS !== $tokens[ $extends ][0] ) {
					continue;
				}
				$parent_index = $this->next_code_index( $tokens, $extends );
				$written      = null === $parent_index ? '' : $this->read_name( $tokens, $parent_index );
				if ( '' === $written ) {
					continue;
				}
				$found[ $namespace . $tokens[ $name_index ][1] ] = array(
					'parent'   => $this->resolve_class( $written, $namespace, $imports ),
					'where'    => $this->relative( $file ) . ':' . $tokens[ $name_index ][2],
					'abstract' => $this->is_abstract( $tokens, $i ),
				);
			}
		}
		return $found;
	}

	/**
	 * Every PHP file of WooCommerce's own under some folders of the plugin.
	 *
	 * @param string[] $folders Folders relative to the plugin, such as "includes".
	 * @return string[] Absolute paths.
	 */
	public function php_files( array $folders ): array {
		$files = array();
		foreach ( $folders as $folder ) {
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root . $folder, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				$path = $file->getPathname();
				if ( '.php' === substr( $path, -4 ) && $this->is_woocommerce_file( $path ) ) {
					$files[] = $path;
				}
			}
		}
		sort( $files );
		return $files;
	}

	/**
	 * Tokenizes a file once and finds its functions, methods and closures.
	 *
	 * @param string $file Absolute path.
	 * @return array{ranges: array, tokens: array}
	 */
	private function parse( string $file ): array {
		if ( isset( $this->files[ $file ] ) ) {
			return $this->files[ $file ];
		}
		$tokens    = $this->tokens( $file );
		$ranges    = array();
		$count     = count( $tokens );
		$class     = '';
		$namespace = '';
		$depth     = 0;
		$scopes    = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( is_array( $token ) && T_NAMESPACE === $token[0] && 0 === $depth ) {
				$name_index = $this->next_code_index( $tokens, $i );
				$namespace  = null !== $name_index && is_array( $tokens[ $name_index ] ) ? ltrim( $this->read_name( $tokens, $name_index ), '\\' ) : '';
				continue;
			}
			if ( '{' === $token || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
				continue;
			}
			if ( '}' === $token ) {
				foreach ( $scopes as $index => $scope ) {
					if ( $scope === $depth ) {
						unset( $scopes[ $index ] );
						$class = '';
					}
				}
				--$depth;
				continue;
			}
			if ( ! is_array( $token ) ) {
				continue;
			}
			if ( in_array( $token[0], array( T_CLASS, T_TRAIT, T_INTERFACE ), true ) && ! in_array( $this->previous_code( $tokens, $i ), array( '::', 'new' ), true ) ) {
				$name_index = $this->next_code_index( $tokens, $i );
				if ( null !== $name_index && is_array( $tokens[ $name_index ] ) && T_STRING === $tokens[ $name_index ][0] ) {
					$class    = $tokens[ $name_index ][1];
					$scopes[] = $depth + 1;
				}
				continue;
			}
			if ( T_FUNCTION !== $token[0] && T_FN !== $token[0] ) {
				continue;
			}
			$end = $this->body_end( $tokens, $i );
			if ( null === $end ) {
				continue;
			}
			$name_index = $this->next_code_index( $tokens, $i );
			// A function that returns by reference: PHP 8.1 and later give its "&" as a token of its own kind.
			if ( T_FUNCTION === $token[0] && null !== $name_index && '&' === ( is_array( $tokens[ $name_index ] ) ? $tokens[ $name_index ][1] : $tokens[ $name_index ] ) ) {
				$name_index = $this->next_code_index( $tokens, $name_index );
			}
			$named    = T_FUNCTION === $token[0] && null !== $name_index && is_array( $tokens[ $name_index ] ) && T_STRING === $tokens[ $name_index ][0];
			$name     = $named ? ( '' !== $class ? $class . '::' : '' ) . $tokens[ $name_index ][1] . '()' : 'closure';
			$start    = $token[2];
			$last     = $this->line_of( $tokens, $end );
			$owner    = '' !== $class ? ( '' !== $namespace ? $namespace . '\\' : '' ) . $class : '';
			$ranges[] = array(
				'id'    => $file . ':' . $start . '-' . $last,
				'name'  => $name,
				'key'   => $named ? ( '' !== $owner ? $owner . '::' : ( '' !== $namespace ? $namespace . '\\' : '' ) ) . $tokens[ $name_index ][1] : 'closure',
				'class' => $owner,
				'start' => $start,
				'end'   => $last,
				'first' => $i,
				'last'  => $end,
			);
		}
		$this->files[ $file ] = array(
			'ranges' => $ranges,
			'tokens' => $tokens,
		);
		return $this->files[ $file ];
	}

	/**
	 * Tokenizes a file.
	 *
	 * @param string $file Absolute path.
	 * @return array
	 */
	private function tokens( string $file ): array {
		// The test suite's code hacker rewrites calls in WooCommerce's files as they are read; read them as written.
		$hacked = class_exists( CodeHacker::class ) && CodeHacker::is_enabled();
		if ( $hacked ) {
			CodeHacker::disable();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local source file.
		$code = is_readable( $file ) ? (string) file_get_contents( $file ) : '';
		if ( $hacked ) {
			CodeHacker::enable();
		}
		return token_get_all( $code );
	}

	/**
	 * The index of the token that ends a function's body: its closing brace, or for an arrow function the end of its
	 * expression.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $index  Index of the function token.
	 * @return int|null
	 */
	private function body_end( array $tokens, int $index ): ?int {
		$count = count( $tokens );
		if ( T_FN === $tokens[ $index ][0] ) {
			$depth = 0;
			for ( $i = $index + 1; $i < $count; $i++ ) {
				$token = $tokens[ $i ];
				if ( in_array( $token, array( '(', '[', '{' ), true ) ) {
					++$depth;
				} elseif ( in_array( $token, array( ')', ']', '}' ), true ) ) {
					if ( 0 === $depth ) {
						return $i - 1;
					}
					--$depth;
				} elseif ( ( ';' === $token || ',' === $token ) && 0 === $depth ) {
					return $i - 1;
				}
			}
			return null;
		}
		$parens = 0;
		for ( $i = $index + 1; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( '(' === $token ) {
				++$parens;
			} elseif ( ')' === $token ) {
				--$parens;
			} elseif ( ';' === $token && 0 === $parens ) {
				return null;
			} elseif ( '{' === $token && 0 === $parens ) {
				break;
			}
		}
		$depth = 0;
		for ( ; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( '{' === $token || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
			} elseif ( '}' === $token ) {
				--$depth;
				if ( 0 === $depth ) {
					return $i;
				}
			}
		}
		return null;
	}

	/**
	 * Whether the name token at an index is a call of a global function, not a method, a static call or a
	 * declaration.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $index  Index of the name token.
	 * @return bool
	 */
	private function is_function_call( array $tokens, int $index ): bool {
		$next = $this->next_code_index( $tokens, $index );
		if ( null === $next || '(' !== $tokens[ $next ] ) {
			return false;
		}
		return ! in_array( $this->previous_code( $tokens, $index ), array( '->', '?->', '::', 'function', 'new', 'const' ), true );
	}

	/**
	 * The tokens of a call's argument, whitespace and comments included.
	 *
	 * @param array $tokens   Tokens.
	 * @param int   $index    Index of the function name token.
	 * @param int   $position Position of the argument, from 0.
	 * @return array|null The argument's tokens, or null when there is no such argument.
	 */
	private function argument_tokens( array $tokens, int $index, int $position ): ?array {
		$i        = $this->next_code_index( $tokens, $index );
		$count    = count( $tokens );
		$argument = array();
		$depth    = 0;
		$found    = 0;
		for ( ++$i; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( $this->opens( $token ) ) {
				++$depth;
			} elseif ( in_array( $token, array( ')', ']', '}' ), true ) ) {
				if ( 0 === $depth ) {
					break;
				}
				--$depth;
			} elseif ( ',' === $token && 0 === $depth ) {
				if ( $found === $position ) {
					break;
				}
				++$found;
				continue;
			}
			if ( $found === $position ) {
				$argument[] = $token;
			}
		}
		return $found === $position ? $argument : null;
	}

	/**
	 * The parts of an argument that names a hook or setting: a string for each literal part, and null for each part
	 * only known at run time, in order. A quoted string or a class constant is one literal part. Parts joined with "."
	 * and the pieces of an interpolated string are read one by one.
	 *
	 * @param array  $argument The argument's tokens.
	 * @param string $owner    The class whose method holds the call, for self:: and static::.
	 * @return array|null The parts, or null when the argument is empty.
	 */
	private function argument_parts( array $argument, string $owner ): ?array {
		$parts = array( array() );
		$depth = 0;
		foreach ( $argument as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			if ( $this->opens( $token ) ) {
				++$depth;
			} elseif ( in_array( $token, array( ')', ']', '}' ), true ) ) {
				--$depth;
			} elseif ( '.' === $token && 0 === $depth ) {
				$parts[] = array();
				continue;
			}
			$parts[ count( $parts ) - 1 ][] = $token;
		}
		if ( array( array() ) === $parts ) {
			return null;
		}

		$read = array();
		foreach ( $parts as $part ) {
			$pieces = $this->read_part( $part, $owner );
			if ( null === $pieces ) {
				// A part the check cannot read makes the whole name known only at run time.
				return array( null );
			}
			foreach ( $pieces as $piece ) {
				if ( null === $piece && $read && null === end( $read ) ) {
					continue;
				}
				$read[] = $piece;
			}
		}
		return $read;
	}

	/**
	 * Whether a token opens a bracket, a brace or an interpolation.
	 *
	 * @param array|string $token Token.
	 * @return bool
	 */
	private function opens( $token ): bool {
		return in_array( $token, array( '(', '[', '{' ), true ) || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) );
	}

	/**
	 * An argument as written, without comments, and with the whitespace between its tokens read as one space. Text
	 * inside quotes stays as written.
	 *
	 * @param array $argument The argument's tokens.
	 * @return string
	 */
	private function expression( array $argument ): string {
		$text = '';
		$gap  = false;
		foreach ( $argument as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			if ( is_array( $token ) && T_WHITESPACE === $token[0] ) {
				$gap = true;
				continue;
			}
			$text .= ( $gap && '' !== $text ? ' ' : '' ) . ( is_array( $token ) ? $token[1] : $token );
			$gap   = false;
		}
		return $text;
	}

	/**
	 * Reads one part of a name: a quoted string, a class constant that holds a string, an interpolated string, or
	 * anything else, which is only known at run time.
	 *
	 * @param array  $part  The part's tokens, without whitespace.
	 * @param string $owner The class whose method holds the call.
	 * @return array|null Strings for literal pieces, null for pieces known only at run time; or null when the part
	 *                    holds an escape the check does not read.
	 */
	private function read_part( array $part, string $owner ): ?array {
		if ( 1 === count( $part ) && is_array( $part[0] ) && T_CONSTANT_ENCAPSED_STRING === $part[0][0] ) {
			$literal = $this->literal( $part[0][1] );
			return null === $literal ? null : array( $literal );
		}
		$last = count( $part ) - 1;
		if ( $last >= 2 && '::' === ( is_array( $part[ $last - 1 ] ) ? $part[ $last - 1 ][1] : $part[ $last - 1 ] ) && is_array( $part[ $last ] ) && T_STRING === $part[ $last ][0] ) {
			// PHP 7.4 splits a qualified class name into name parts and separators; PHP 8 gives one name token.
			$written = '';
			foreach ( array_slice( $part, 0, $last - 1 ) as $token ) {
				if ( ! is_array( $token ) || ! in_array( $token[0], array_merge( $this->name_kinds(), array( T_STATIC ) ), true ) ) {
					return array( null );
				}
				$written .= $token[1];
			}
			$holder = in_array( strtolower( $written ), array( 'self', 'static' ), true ) ? $owner : ltrim( $written, '\\' );
			$name   = $holder . '::' . $part[ $last ][1];
			if ( '' !== $holder && defined( $name ) && is_string( constant( $name ) ) ) {
				return array( constant( $name ) );
			}
			return array( null );
		}
		if ( $part && '"' === $part[0] ) {
			$pieces = array();
			foreach ( array_slice( $part, 1, -1 ) as $token ) {
				$piece = null;
				if ( is_array( $token ) && T_ENCAPSED_AND_WHITESPACE === $token[0] ) {
					$piece = $this->unescape( $token[1] );
					if ( null === $piece ) {
						return null;
					}
				}
				if ( null !== $piece || ! $pieces || null !== end( $pieces ) ) {
					$pieces[] = $piece;
				}
			}
			return $pieces;
		}
		return array( null );
	}

	/**
	 * Text in double quotes with its escapes decoded as PHP decodes them: \n, \t, \r, \v, \e, \f, \\, \$, \", octal
	 * codes, and hexadecimal codes after \x or \X; any other backslash stays. Text with a \u{...} escape, which the
	 * check does not read, gives null.
	 *
	 * @param string $text Text as written between double quotes.
	 * @return string|null
	 */
	private function unescape( string $text ): ?string {
		if ( false !== strpos( $text, '\\u{' ) ) {
			return null;
		}
		return (string) preg_replace_callback(
			'/\\\\(?:([nrtvef\\\\$"])|([0-7]{1,3})|[xX]([0-9A-Fa-f]{1,2}))/',
			function ( array $escape ): string {
				if ( isset( $escape[3] ) ) {
					return chr( (int) hexdec( $escape[3] ) );
				}
				if ( isset( $escape[2] ) && '' !== $escape[2] ) {
					return chr( (int) octdec( $escape[2] ) & 255 );
				}
				return self::ESCAPES[ $escape[1] ];
			},
			$text
		);
	}

	/**
	 * The string a quoted literal holds, as PHP reads it. In single quotes, only \\ and \' are escapes; in double
	 * quotes, those unescape() decodes.
	 *
	 * @param string $written The literal as written, quotes included.
	 * @return string|null The string, or null when it holds an escape the check does not read.
	 */
	private function literal( string $written ): ?string {
		$inner = substr( $written, 1, -1 );
		if ( "'" === $written[0] ) {
			return strtr(
				$inner,
				array(
					'\\\\' => '\\',
					"\\'"  => "'",
				)
			);
		}
		return '"' === $written[0] ? $this->unescape( $inner ) : null;
	}

	/**
	 * The index of the next token that is not whitespace or a comment.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $index  Index to start after.
	 * @return int|null
	 */
	private function next_code_index( array $tokens, int $index ): ?int {
		$count = count( $tokens );
		for ( $i = $index + 1; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || ! in_array( $tokens[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * The text of the previous token that is not whitespace or a comment.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $index  Index to start before.
	 * @return string
	 */
	private function previous_code( array $tokens, int $index ): string {
		for ( $i = $index - 1; $i >= 0; $i-- ) {
			if ( ! is_array( $tokens[ $i ] ) ) {
				return $tokens[ $i ];
			}
			if ( ! in_array( $tokens[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				return strtolower( $tokens[ $i ][1] );
			}
		}
		return '';
	}

	/**
	 * The line of a token, looking back when it carries none.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $index  Token index.
	 * @return int
	 */
	private function line_of( array $tokens, int $index ): int {
		for ( $i = $index; $i >= 0; $i-- ) {
			if ( is_array( $tokens[ $i ] ) ) {
				return $tokens[ $i ][2] + substr_count( $tokens[ $i ][1], "\n" );
			}
		}
		return 0;
	}

	/**
	 * The name written from a token on, as PHP 7.4 (name parts and separators) or PHP 8 (one name token) tokenizes it.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $index  Index of the first token of the name.
	 * @return string The name, or '' when no name starts there.
	 */
	private function read_name( array $tokens, int $index ): string {
		$kinds = $this->name_kinds();
		$name  = '';
		$count = count( $tokens );
		for ( $i = $index; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || ! in_array( $tokens[ $i ][0], $kinds, true ) ) {
				break;
			}
			$name .= $tokens[ $i ][1];
		}
		return $name;
	}

	/**
	 * The kinds of token a name is written with: name parts and separators on PHP 7.4, and name tokens on PHP 8.
	 *
	 * @return int[]
	 */
	private function name_kinds(): array {
		$kinds = array( T_STRING, T_NS_SEPARATOR );
		foreach ( array( 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE' ) as $constant ) {
			if ( defined( $constant ) ) {
				$kinds[] = constant( $constant );
			}
		}
		return $kinds;
	}

	/**
	 * Splits a function id into its file and line range.
	 *
	 * @param string $function_id Function id.
	 * @return string[]
	 */
	private function split_id( string $function_id ): array {
		$colon = strrpos( $function_id, ':' );
		return array( substr( $function_id, 0, $colon ), substr( $function_id, $colon + 1 ) );
	}
}
