<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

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
	 * Describes a function id for messages: its name, file and line.
	 *
	 * @param string $function_id Function id.
	 * @return array{name: string, file: string, line: int}
	 */
	public function describe( string $function_id ): array {
		list( $file, $range ) = $this->split_id( $function_id );
		foreach ( $this->parse( $file )['ranges'] as $candidate ) {
			if ( $candidate['id'] === $function_id ) {
				return array(
					'name' => $candidate['name'],
					'file' => $this->relative( $file ),
					'line' => $candidate['start'],
				);
			}
		}
		return array(
			'name' => $range,
			'file' => $this->relative( $file ),
			'line' => (int) $range,
		);
	}

	/**
	 * The hooks, setting reads and calls written with a literal name in a function's body.
	 *
	 * @param string $function_id Function id.
	 * @return array{hooks: array<string, int[]>, settings: array<string, int[]>, calls: array<string, int[]>} Names, each with the lines that write it.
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
			'hooks'    => array(),
			'settings' => array(),
			'calls'    => array(),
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
			$literal                   = null;
			if ( in_array( $name, self::HOOK_FUNCTIONS, true ) || in_array( $name, self::SETTING_FUNCTIONS, true ) ) {
				$literal = $this->literal_argument( $tokens, $i, 'get_network_option' === $name ? 1 : 0 );
			}
			if ( null === $literal ) {
				continue;
			}
			$group                         = in_array( $name, self::HOOK_FUNCTIONS, true ) ? 'hooks' : 'settings';
			$found[ $group ][ $literal ][] = $line;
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
					$literal = $this->literal_argument( $tokens, $i, 0 );
					if ( null !== $literal ) {
						$guarded[ strtolower( $literal ) ] = true;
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
	 * The classes a set of files declares, with the class each extends.
	 *
	 * @param string[] $files Absolute paths.
	 * @return array<string, array{parent: string, where: string}> Class name => its parent and where it is declared.
	 */
	public function class_parents( array $files ): array {
		$found = array();
		foreach ( $files as $file ) {
			$tokens    = $this->tokens( $file );
			$namespace = '';
			$count     = count( $tokens );
			for ( $i = 0; $i < $count; $i++ ) {
				if ( ! is_array( $tokens[ $i ] ) ) {
					continue;
				}
				if ( T_NAMESPACE === $tokens[ $i ][0] ) {
					$next = $this->next_code_index( $tokens, $i );
					$name = null === $next ? '' : $this->read_name( $tokens, $next );
					if ( '' !== $name ) {
						$namespace = trim( $name, '\\' ) . '\\';
					}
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
				$parent = ltrim( $written, '\\' );
				if ( '' !== $namespace && '\\' !== $written[0] && false === strpos( $parent, '\\' ) && 0 !== strpos( $parent, 'WC_' ) ) {
					$parent = $namespace . $parent;
				}
				$found[ $namespace . $tokens[ $name_index ][1] ] = array(
					'parent' => $parent,
					'where'  => $this->relative( $file ) . ':' . $tokens[ $name_index ][2],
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
		$tokens = $this->tokens( $file );
		$ranges = array();
		$count  = count( $tokens );
		$class  = '';
		$depth  = 0;
		$scopes = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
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
			if ( T_FUNCTION === $token[0] && null !== $name_index && '&' === $tokens[ $name_index ] ) {
				$name_index = $this->next_code_index( $tokens, $name_index );
			}
			$named    = T_FUNCTION === $token[0] && null !== $name_index && is_array( $tokens[ $name_index ] ) && T_STRING === $tokens[ $name_index ][0];
			$name     = $named ? ( '' !== $class ? $class . '::' : '' ) . $tokens[ $name_index ][1] . '()' : 'closure';
			$start    = $token[2];
			$last     = $this->line_of( $tokens, $end );
			$ranges[] = array(
				'id'    => $file . ':' . $start . '-' . $last,
				'name'  => $name,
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local source file.
		return token_get_all( is_readable( $file ) ? (string) file_get_contents( $file ) : '' );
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
	 * The value of a call's argument when it is a single string literal.
	 *
	 * @param array $tokens   Tokens.
	 * @param int   $index    Index of the function name token.
	 * @param int   $position Zero-based position of the argument.
	 * @return string|null
	 */
	private function literal_argument( array $tokens, int $index, int $position ): ?string {
		$open  = $this->next_code_index( $tokens, $index );
		$i     = $open;
		$count = count( $tokens );
		for ( $skipped = 0; $skipped < $position; $skipped++ ) {
			$depth = 0;
			for ( ++$i; $i < $count; $i++ ) {
				if ( in_array( $tokens[ $i ], array( '(', '[', '{' ), true ) ) {
					++$depth;
				} elseif ( in_array( $tokens[ $i ], array( ')', ']', '}' ), true ) ) {
					if ( 0 === $depth ) {
						return null;
					}
					--$depth;
				} elseif ( ',' === $tokens[ $i ] && 0 === $depth ) {
					break;
				}
			}
		}
		$value = $this->next_code_index( $tokens, $i );
		if ( null === $value || ! is_array( $tokens[ $value ] ) || T_CONSTANT_ENCAPSED_STRING !== $tokens[ $value ][0] ) {
			return null;
		}
		$after = $this->next_code_index( $tokens, $value );
		if ( null === $after || ! in_array( $tokens[ $after ], array( ',', ')' ), true ) ) {
			return null;
		}
		return stripslashes( substr( $tokens[ $value ][1], 1, -1 ) );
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
		$kinds = array( T_STRING, T_NS_SEPARATOR );
		foreach ( array( 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE' ) as $constant ) {
			if ( defined( $constant ) ) {
				$kinds[] = constant( $constant );
			}
		}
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
