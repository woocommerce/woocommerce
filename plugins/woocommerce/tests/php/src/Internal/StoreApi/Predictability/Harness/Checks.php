<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

use Automattic\WooCommerce\Internal\StoreApi\Predictability\CallbackMatcher;
use Automattic\WooCommerce\Internal\StoreApi\Predictability\Model;

/**
 * The checks that keep the model complete. Each returns every unknown it finds as a message that says what the model
 * does not know, where it was seen, and the change to the model that makes the check pass.
 */
class Checks {

	/**
	 * The model file, as messages name it.
	 *
	 * @var string
	 */
	const MODEL_FILE = 'plugins/woocommerce/src/Internal/StoreApi/Predictability/model-data.php';

	/**
	 * The extension registry's endpoints that cart responses run.
	 *
	 * @var string[]
	 */
	const REGISTRY_ENDPOINTS = array( 'cart', 'cart-item' );

	/**
	 * The kinds of line the model's line rules name: a line of another product class, and a line whose product, or
	 * the product it belongs to, is not published.
	 *
	 * @var string[]
	 */
	const LINE_RULES = array( 'other_class', 'unpublished' );

	/**
	 * How to choose values, for messages.
	 *
	 * @var string
	 */
	const VALUES_HELP = 'Without "values", it can change every line value. Read its contract and list only the values its callbacks can change, as \'values\' => array( \'items_count\' ), or say it changes none with \'values\' => array(). A filter can change the value it returns and every line value worked out from it. A hook can change every line value when it hands its callbacks the cart object, fires inside a cart change so callbacks can act on the cart, or hands them the REST request or response. Objects a filter passes only as context for its value do not widen what it can change.';

	/**
	 * The model reader.
	 *
	 * @var Model
	 */
	private $reader;

	/**
	 * The model.
	 *
	 * @var array
	 */
	private $model;

	/**
	 * Source scanner.
	 *
	 * @var SourceScanner
	 */
	private $scanner;

	/**
	 * Constructor.
	 *
	 * @param array         $model   The model, as Model::get() or Model::compile() returns it.
	 * @param SourceScanner $scanner Source scanner.
	 */
	public function __construct( array $model, SourceScanner $scanner ) {
		$this->reader  = new Model();
		$this->model   = isset( $model['families'] ) ? $model : $this->reader->compile( $model );
		$this->scanner = $scanner;
	}

	/**
	 * Joins a check's messages into one failure message.
	 *
	 * @param string   $check    The check's name.
	 * @param string[] $messages Messages.
	 * @return string
	 */
	public static function report( string $check, array $messages ): string {
		return sprintf( "The %s found %d thing(s) the model does not know.\n\n%s", $check, count( $messages ), implode( "\n\n", $messages ) );
	}

	/**
	 * The trace check: every hook a traced request fired, and every setting it read, is known for the request's route,
	 * or for a change, its kind. In each traced request, the first request or batch part whose route handler ran loaded the
	 * cart from storage.
	 *
	 * @param TraceRecorder $recorder Recorder holding the trace.
	 * @return string[]
	 */
	public function trace( TraceRecorder $recorder ): array {
		$unknown = array();
		foreach ( $recorder->hooks as $key => $hooks ) {
			$context = $recorder->contexts[ $key ];
			foreach ( array_keys( $hooks ) as $hook ) {
				$setting = $this->reader->setting_of_hook( $hook );
				if ( null !== $setting ) {
					if ( ! $this->knows( $this->reader->setting_entry( $this->model, $setting ), $context ) ) {
						$unknown[ 'setting|' . $setting ][] = array( $context, $hook );
					}
				} elseif ( ! $this->knows( $this->hook_entry( $hook ), $context ) ) {
					$unknown[ 'hook|' . $hook ][] = array( $context, $hook );
				}
			}
		}

		$messages = array();
		foreach ( $unknown as $id => $sightings ) {
			list( $section, $name ) = explode( '|', $id, 2 );
			$where                  = array();
			$seen                   = array();
			$hooks                  = array();
			foreach ( $sightings as list( $context, $hook ) ) {
				$where          = array_merge( $where, $this->places( $context ) );
				$seen[]         = sprintf( '%s for the cart "%s"', $this->describe_context( $context ), $context['cart'] );
				$hooks[ $hook ] = true;
			}
			$seen       = array_values( array_unique( $seen ) );
			$what       = 'setting' === $section ? sprintf( 'Setting "%s" (read through %s)', $name, implode( ', ', array_keys( $hooks ) ) ) : sprintf( 'Hook "%s"', $name );
			$messages[] = sprintf(
				"%s fired in %s, and the model does not know it there.\n  Add it to \"%s\" in %s, or add these routes and kinds to its entry:\n    '%s' => array( 'in' => %s ),\n  %s",
				$what,
				implode( '; ', $seen ),
				'setting' === $section ? 'settings' : 'hooks',
				self::MODEL_FILE,
				$name,
				$this->php_list( array_values( array_unique( $where ) ) ),
				self::VALUES_HELP
			);
		}

		foreach ( $recorder->requests as $request ) {
			// The first request or batch part whose handler runs loads the cart; later parts find it loaded.
			$first = array_filter( array_keys( $request['ran'] ), fn( $index ) => $index >= 0 );
			if ( $first && empty( $request['loaded'][ min( $first ) ] ) ) {
				$messages[] = sprintf(
					"The request \"%s\" (%s) for the cart \"%s\" ran its route handler without loading the cart from storage: woocommerce_load_cart_from_session did not fire.\n  The trace would miss the hooks of the cart load. Update tests/php/src/Internal/StoreApi/Predictability/Harness/RequestHarness.php to the way WooCommerce now loads the session and the cart.",
					$request['label'],
					$request['route'],
					$request['cart']
				);
			}
		}
		return $messages;
	}

	/**
	 * The route check: the traced carts request every cart route the Store API registers, and the batch route, with a
	 * method of each of its handlers, so the trace check sees what each one runs. A request counts once it reaches
	 * the route's operation: a request WordPress does not hand to the route's handler, or whose nonce the Store API
	 * rejects, does not. A request that fails inside the operation counts.
	 *
	 * @param array<string, string[][]> $registered Route identifier => methods of each handler.
	 * @param array                     $exchanges  The traced requests, as TracedCarts records them.
	 * @return string[]
	 */
	public function routes( array $registered, array $exchanges ): array {
		$traced = array();
		foreach ( $exchanges as $exchange ) {
			$dispatched = $exchange['response']['dispatched'] ?? array();
			$route      = Routes::identify( $exchange['path'] );
			if ( $this->reaches_operation( $dispatched[ 'batch' === $route ? -1 : 0 ] ?? false, $exchange['response']['body'] ?? null ) ) {
				$traced[ $route ][ strtoupper( $exchange['method'] ) ] = true;
			}
			foreach ( $exchange['body']['requests'] ?? array() as $index => $part ) {
				if ( $this->reaches_operation( $dispatched[ $index ] ?? false, $exchange['response']['body']['responses'][ $index ]['body'] ?? null ) ) {
					$traced[ Routes::identify( (string) ( $part['path'] ?? '' ) ) ][ strtoupper( $part['method'] ?? 'POST' ) ] = true;
				}
			}
		}
		$messages = array();
		foreach ( $registered as $route => $handlers ) {
			foreach ( $handlers as $methods ) {
				if ( array_intersect_key( $traced[ $route ] ?? array(), array_flip( $methods ) ) ) {
					continue;
				}
				$messages[] = sprintf(
					"The Store API registers the cart route \"%s\" for %s, and no traced cart requests it, so the trace check cannot see what it runs.\n  Add a request for it to a cart in tests/php/src/Internal/StoreApi/Predictability/Harness/TracedCarts.php. For a new route, also add its path to Routes::PATTERNS in tests/php/src/Internal/StoreApi/Predictability/Harness/Routes.php and the route to \"routes\" in %s.",
					$route,
					implode( ' or ', $methods ),
					self::MODEL_FILE
				);
			}
		}
		return $messages;
	}

	/**
	 * Whether a traced request, or a batch part, reached its route's operation: WordPress handed it to the route's
	 * handler, and the Store API did not reject its nonce, which it checks before the operation.
	 *
	 * @param bool  $dispatched Whether WordPress handed it to the route's handler.
	 * @param mixed $body       Its response body.
	 * @return bool
	 */
	private function reaches_operation( bool $dispatched, $body ): bool {
		$code = is_array( $body ) ? ( $body['code'] ?? null ) : null;
		return $dispatched && ! in_array( $code, array( 'woocommerce_rest_missing_nonce', 'woocommerce_rest_invalid_nonce' ), true );
	}

	/**
	 * The static check: every hook and setting whose name the source gives, as a literal or a class constant, in a
	 * WooCommerce function that the traced requests ran, at a call site no traced request reached, is known in every
	 * route and kind in which the function ran. A name built at run time needs a built-name entry, matched by the
	 * function and the name expression, whose names and families are known there; when the name has literal parts,
	 * each must be a family that fits them. A deprecated name such a function runs in place of a hook the model knows
	 * is listed with that hook in "deprecated_calls", and its own entry takes out at least that hook's values there.
	 * Every pluggable function WooCommerce defines that such a function calls is known there too.
	 *
	 * @param TraceRecorder $recorder  Recorder holding the trace.
	 * @param array         $pluggable The pluggable functions WooCommerce defines: name => "file:line".
	 * @return string[]
	 */
	public function source( TraceRecorder $recorder, array $pluggable ): array {
		$unknown = array();
		foreach ( $recorder->functions as $function => $keys ) {
			$contexts   = array_intersect_key( $recorder->contexts, $keys );
			$references = $this->scanner->references( $function );
			$file       = substr( $function, 0, strrpos( $function, ':' ) );
			$groups     = array(
				'hooks'    => $references['hooks'],
				'settings' => $references['settings'],
			);
			foreach ( $groups as $group => $names ) {
				foreach ( $names as $name => $lines ) {
					$unreached = $this->unreached( $recorder, $file, $lines );
					if ( ! $unreached ) {
						continue;
					}
					$entry = 'hooks' === $group ? $this->hook_entry( (string) $name ) : $this->reader->setting_entry( $this->model, (string) $name );
					foreach ( $contexts as $context ) {
						if ( ! $this->knows( $entry, $context ) ) {
							$unknown[ $group . '|' . $name ][ $function ]['lines']      = $unreached;
							$unknown[ $group . '|' . $name ][ $function ]['contexts'][] = $context;
						}
					}
				}
			}
			foreach ( $references['built'] as $group => $expressions ) {
				foreach ( $expressions as $expression => $call ) {
					$unreached = $this->unreached( $recorder, $file, $call['lines'] );
					if ( ! $unreached ) {
						continue;
					}
					$names = $this->built_names( $this->scanner->describe( $function )['key'], (string) $expression );
					if ( null === $names ) {
						$unknown[ 'built ' . $group . '|' . $expression ][ $function ]['lines']    = $unreached;
						$unknown[ 'built ' . $group . '|' . $expression ][ $function ]['contexts'] = array_values( $contexts );
						$unknown[ 'built ' . $group . '|' . $expression ][ $function ]['pattern']  = $call['pattern'];
						continue;
					}
					foreach ( $names as $name ) {
						if ( null !== $call['pattern'] && preg_replace( '/\{[a-z_]+\}/', '*', (string) $name ) !== $call['pattern'] ) {
							$unknown[ 'unfit ' . $group . '|' . $name ][ $function ]['lines']      = $unreached;
							$unknown[ 'unfit ' . $group . '|' . $name ][ $function ]['contexts']   = array_values( $contexts );
							$unknown[ 'unfit ' . $group . '|' . $name ][ $function ]['pattern']    = $call['pattern'];
							$unknown[ 'unfit ' . $group . '|' . $name ][ $function ]['expression'] = $expression;
							continue;
						}
						$entry = 'hooks' === $group ? $this->hook_entry( (string) $name ) : $this->reader->setting_entry( $this->model, (string) $name );
						foreach ( $contexts as $context ) {
							if ( ! $this->knows( $entry, $context ) ) {
								$unknown[ $group . '|' . $name ][ $function ]['lines']      = $unreached;
								$unknown[ $group . '|' . $name ][ $function ]['contexts'][] = $context;
							}
						}
					}
				}
			}
			foreach ( $references['deprecated'] as $name => $call ) {
				$replacement = $call['replacement'];
				$hook        = null === $replacement ? null : $this->reader->hook_entry( $this->model, $replacement );
				if ( null === $hook ) {
					continue;
				}
				if ( ( $this->model['deprecated_calls'][ $name ] ?? null ) !== $replacement ) {
					$unknown[ 'deprecated|' . $name ][ $function ]['lines']       = $call['lines'];
					$unknown[ 'deprecated|' . $name ][ $function ]['replacement'] = $replacement;
					$unknown[ 'deprecated|' . $name ][ $function ]['contexts']    = array_values( $contexts );
					continue;
				}
				$own = $this->reader->hook_entry( $this->model, (string) $name );
				foreach ( $contexts as $context ) {
					if ( ! $this->knows( $hook, $context ) ) {
						continue;
					}
					$taken_out = null !== $own && $this->knows( $own, $context ) ? $this->reader->values_of( $this->model, $own ) : array();
					$missing   = array_diff( $this->reader->values_of( $this->model, $hook ), $taken_out );
					if ( ! $missing ) {
						continue;
					}
					$unknown[ 'narrower|' . $name ][ $function ]['lines']       = $call['lines'];
					$unknown[ 'narrower|' . $name ][ $function ]['replacement'] = $replacement;
					$unknown[ 'narrower|' . $name ][ $function ]['contexts'][]  = $context;
					$unknown[ 'narrower|' . $name ][ $function ]['missing']     = array_merge( $unknown[ 'narrower|' . $name ][ $function ]['missing'] ?? array(), $missing );
				}
			}
			foreach ( $references['calls'] as $name => $lines ) {
				if ( ! isset( $pluggable[ $name ] ) ) {
					continue;
				}
				$entry = $this->model['pluggable'][ $name ] ?? null;
				foreach ( $contexts as $context ) {
					if ( ! $this->knows( $entry, $context ) ) {
						$unknown[ 'pluggable|' . $name ][ $function ]['lines']      = $lines;
						$unknown[ 'pluggable|' . $name ][ $function ]['contexts'][] = $context;
					}
				}
			}
		}

		$messages = array();
		foreach ( $unknown as $id => $functions ) {
			list( $group, $name ) = explode( '|', $id, 2 );
			$seen                 = array();
			$where                = array();
			foreach ( $functions as $function => $sighting ) {
				$described = $this->scanner->describe( $function );
				$ran       = array();
				foreach ( $sighting['contexts'] as $context ) {
					$where = array_merge( $where, $this->places( $context ) );
					$ran[] = $this->describe_context( $context );
				}
				$seen[] = sprintf( '%s at %s:%s, which ran in %s', $described['name'], $described['file'], implode( ',', array_unique( $sighting['lines'] ) ), implode( ', ', array_unique( $ran ) ) );
			}
			$where = array_values( array_unique( $where ) );
			if ( 'pluggable' === $group ) {
				$messages[] = sprintf(
					"Pluggable function \"%s\" (defined at %s) is called in %s, and the model does not know it there.\n  Add it to \"pluggable\" in %s, or add these routes and kinds to its entry:\n    '%s' => array( 'file' => '%s', 'in' => %s ),\n  Without \"values\", a site that defines its own version takes every line value out. List the values its result feeds, or none with 'values' => array().",
					$name,
					$pluggable[ $name ],
					implode( '; ', $seen ),
					self::MODEL_FILE,
					$name,
					substr( $pluggable[ $name ], 0, (int) strrpos( $pluggable[ $name ], ':' ) ),
					$this->php_list( $where )
				);
				continue;
			}
			if ( 'deprecated' === $group ) {
				$replacement = current( $functions )['replacement'];
				$messages[]  = sprintf(
					"WooCommerce runs the deprecated name \"%s\" in place of \"%s\", a hook the model knows, in %s, and the model does not list it with that hook.\n  Add it to \"deprecated_calls\" in %s:\n    '%s' => '%s',\n  The name takes values out through its own entry in \"hooks\", which must take out at least what \"%s\"'s entry does wherever its call runs.",
					$name,
					$replacement,
					implode( '; ', $seen ),
					self::MODEL_FILE,
					$name,
					$replacement,
					$replacement
				);
				continue;
			}
			if ( 'narrower' === $group ) {
				$replacement = current( $functions )['replacement'];
				$missing     = array();
				foreach ( $functions as $sighting ) {
					$missing = array_merge( $missing, $sighting['missing'] );
				}
				$messages[] = sprintf(
					"WooCommerce runs the deprecated name \"%s\" in place of \"%s\" in %s, and the name's entry takes out less than \"%s\"'s entry there: it misses %s.\n  Give \"%s\" in \"hooks\" in %s at least those values in these routes and kinds:\n    '%s' => array( 'in' => %s ),",
					$name,
					$replacement,
					implode( '; ', $seen ),
					$replacement,
					implode( ', ', array_unique( $missing ) ),
					$name,
					self::MODEL_FILE,
					$name,
					$this->php_list( $where )
				);
				continue;
			}
			if ( 0 === strpos( $group, 'built ' ) ) {
				$group   = substr( $group, 6 );
				$pattern = current( $functions )['pattern'];
				$entries = array();
				foreach ( array_keys( $functions ) as $function ) {
					$entries[] = sprintf( "    array( 'function' => '%s', 'expression' => '%s', 'names' => array( '<name or family>' ) ),", addcslashes( $this->scanner->describe( $function )['key'], "'\\" ), addcslashes( $name, "'\\" ) );
				}
				$messages[] = sprintf(
					"%s built by the expression \"%s\", %s, is written in %s. No traced request reached it there, and the model has no built-name entry for it.\n  Add an entry to \"built_names\" in %s that lists every %s name or family the expression can build%s:\n%s\n  Each must be in \"%s\" with these routes and kinds:\n    '<name or family>' => array( 'in' => %s ),\n  %s",
					'hooks' === $group ? 'A hook' : 'A setting',
					$name,
					null === $pattern ? 'which has no literal part' : sprintf( 'named like "%s" ("*" is a part only known at run time)', $pattern ),
					implode( '; ', $seen ),
					self::MODEL_FILE,
					'hooks' === $group ? 'hook' : 'setting',
					null === $pattern ? '' : sprintf( '; each must be a family that fits "%s", with a placeholder where each "*" is', $pattern ),
					implode( "\n", $entries ),
					$group,
					$this->php_list( $where ),
					self::VALUES_HELP
				);
				continue;
			}
			if ( 0 === strpos( $group, 'unfit ' ) ) {
				$sighting   = current( $functions );
				$messages[] = sprintf(
					"The built-name entry for the expression \"%s\" in %s lists \"%s\", which does not fit \"%s\", the name's literal parts with \"*\" for each part only known at run time.\n  In \"built_names\" in %s, list families with a placeholder where each \"*\" is. A name without a placeholder covers one name only.",
					$sighting['expression'],
					implode( '; ', $seen ),
					$name,
					$sighting['pattern'],
					self::MODEL_FILE
				);
				continue;
			}
			$messages[] = sprintf(
				"%s \"%s\" is written in %s. No traced request reached it there, and the model does not know it in those routes and kinds.\n  Add it to \"%s\" in %s, or add these routes and kinds to its entry:\n    '%s' => array( 'in' => %s ),\n  %s",
				'hooks' === $group ? 'Hook' : 'Setting',
				$name,
				implode( '; ', $seen ),
				$group,
				self::MODEL_FILE,
				$name,
				$this->php_list( $where ),
				self::VALUES_HELP
			);
		}
		return $messages;
	}

	/**
	 * The callback check, on the callbacks registered now. On a known hook that can change a line value, every
	 * WooCommerce and WordPress callback matches, by identity, a reviewed callback reviewed for every value that hook
	 * can change. On a known hook that changes no value, every WooCommerce callback matches a reviewed callback or a
	 * registration entry. Callbacks the test environment defines are left out.
	 *
	 * @param string $seen Where the callbacks are registered, for messages, such as the request just served.
	 * @return array<string, string> Messages keyed by hook, priority and callback, so repeated checks can be merged.
	 */
	public function callbacks( string $seen ): array {
		global $wp_filter;
		$matcher  = new CallbackMatcher( $this->model );
		$messages = array();
		foreach ( $wp_filter as $hook_name => $hook ) {
			$hook_name = (string) $hook_name;
			$values    = $this->hook_values( $hook_name );
			if ( null === $values ) {
				continue;
			}
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					list( $origin, $description, $definition ) = $this->describe_callback( $callback['function'] );
					if ( 'woocommerce' !== $origin && ( 'wp' !== $origin || ! $values ) ) {
						continue;
					}
					$unchanged = $matcher->unchanged( $hook_name, $priority, $callback['function'] );
					$missing   = array_values( array_diff( $values, $unchanged ?? array() ) );
					if ( null !== $unchanged && ! $missing ) {
						continue;
					}
					if ( ! $values ) {
						if ( ! $this->registered( $hook_name, (int) $priority, $callback['function'] ) ) {
							$messages[ $hook_name . '|' . $priority . '|' . $description ] = sprintf(
								"WooCommerce callback %s (defined at %s) on \"%s\" at priority %d matches no entry; it was registered when %s.\n  Add it to \"callbacks\" in %s:\n    array( 'hook' => '%s', 'priority' => %d, %s ),\n  The model says this hook changes no line value, so the entry only records that WooCommerce registers this callback there. If the callback can change a line value, list those values in the hook's entry under \"hooks\" instead; its callbacks then need reviewed entries.",
								$description,
								$definition,
								$hook_name,
								$priority,
								$seen,
								self::MODEL_FILE,
								$hook_name,
								$priority,
								$this->registration_form( $callback['function'] )
							);
						}
						continue;
					}
					$messages[ $hook_name . '|' . $priority . '|' . $description ] = sprintf(
						"%s callback %s (defined at %s) on \"%s\" at priority %d %s; it was registered when %s.\n  Review it, and add it to \"callbacks\" in %s with the values it leaves unchanged:\n    array( 'hook' => '%s', 'priority' => %d, %s, 'unchanged' => %s ),\n  A method of an object is named by an \"object\" accessor where WooCommerce holds the object, such as 'WC()->cart' or 'wc_get_container()->get(Class)', and its \"method\". A closure is named by the \"closure\" accessor of the object it is bound to and the \"class\" whose method creates it. Leave out of \"unchanged\" any value the callback can change: then the hook's values are taken out on every store, as for a third-party callback.",
						'woocommerce' === $origin ? 'WooCommerce' : 'WordPress',
						$description,
						$definition,
						$hook_name,
						$priority,
						null === $unchanged ? 'matches no reviewed callback' : 'is not reviewed for ' . implode( ', ', $missing ),
						$seen,
						self::MODEL_FILE,
						$hook_name,
						$priority,
						$this->identity_form( $callback['function'] ),
						$this->php_list( $values )
					);
				}
			}
		}
		return $messages;
	}

	/**
	 * The registry check: every cart or cart-item registration in the Store API's extension registry, other than the
	 * test environment's, is in the model.
	 *
	 * @param array $registrations Endpoint => namespace => registration, as ExtendSchema holds them.
	 * @return string[]
	 */
	public function registry( array $registrations ): array {
		$messages = array();
		foreach ( self::REGISTRY_ENDPOINTS as $endpoint ) {
			foreach ( $registrations[ $endpoint ] ?? array() as $namespace => $registration ) {
				$callbacks = array_filter( array( $registration['data_callback'] ?? null, $registration['schema_callback'] ?? null ) );
				$origins   = array_map(
					function ( $callback ) {
						return $this->describe_callback( $callback )[0];
					},
					$callbacks
				);
				if ( $callbacks && ! array_diff( $origins, array( 'test' ) ) ) {
					continue;
				}
				foreach ( $this->model['registry']['registrations'] as $known ) {
					if ( $known['endpoint'] === $endpoint && $known['namespace'] === $namespace ) {
						continue 2;
					}
				}
				$messages[] = sprintf(
					"WooCommerce registers data for the \"%s\" endpoint of the Store API's extension registry under the namespace \"%s\", and the model does not list it.\n  Add it to \"registry\" \"registrations\" in %s:\n    array( 'endpoint' => '%s', 'namespace' => '%s' ),\n  Its callbacks feed only the \"extensions\" field, which no list holds.",
					$endpoint,
					$namespace,
					self::MODEL_FILE,
					$endpoint,
					$namespace
				);
			}
		}
		return $messages;
	}

	/**
	 * The deprecated-names check: every name WooCommerce's deprecated-hook handlers run in place of a hook the model
	 * knows is in the model with that hook.
	 *
	 * @param array $maps Handler name => array of new hook => old name or names, as the handlers hold them.
	 * @return string[]
	 */
	public function deprecated( array $maps ): array {
		$messages = array();
		foreach ( $maps as $handler => $map ) {
			foreach ( $map as $new => $old_names ) {
				if ( null === $this->hook_entry( (string) $new ) ) {
					continue;
				}
				foreach ( (array) $old_names as $old ) {
					if ( ( $this->model['deprecated'][ $old ] ?? null ) === $new ) {
						continue;
					}
					$messages[] = sprintf(
						"WooCommerce's %s handler runs the deprecated name \"%s\" in place of \"%s\", a hook the model knows, and the model does not list it with that hook.\n  Add it to \"deprecated\" in %s:\n    '%s' => '%s',\n  A callback on the deprecated name then takes out what a callback on \"%s\" would.",
						$handler,
						$old,
						$new,
						self::MODEL_FILE,
						$old,
						$new,
						$new
					);
				}
			}
		}
		return $messages;
	}

	/**
	 * The product-class check: the classes WooCommerce's files declare that extend WC_Product, directly or not, are
	 * exactly the model's product classes, and each reports the type the model gives it. An abstract class is left out:
	 * no product is an instance of it alone.
	 *
	 * @param array $declared Class => array{parent: string, where: string, abstract: bool}, as
	 *                        SourceScanner::class_parents() finds them.
	 * @return string[]
	 */
	public function product_classes( array $declared ): array {
		$products = array();
		foreach ( array_keys( $declared ) as $class ) {
			if ( ! empty( $declared[ $class ]['abstract'] ) ) {
				continue;
			}
			$ancestor = $class;
			for ( $depth = 0; isset( $declared[ $ancestor ] ) && $depth < 20; $depth++ ) {
				$ancestor = $declared[ $ancestor ]['parent'];
				if ( 'WC_Product' === $ancestor ) {
					$products[ $class ] = $declared[ $class ]['where'];
					break;
				}
			}
		}

		$messages = array();
		foreach ( $products as $class => $where ) {
			if ( isset( $this->model['product_classes'][ $class ] ) ) {
				continue;
			}
			$type       = $this->product_type( $class ) ?? '<type>';
			$messages[] = sprintf(
				"WooCommerce declares the product class %s (%s), and the model does not list it.\n  Add it to \"product_classes\" in %s:\n    '%s' => '%s',\n  Lines and adds of products of this class are then predicted as WooCommerce's own: check that the client cart line logic's parity cases (CartLineLogicParity) cover them.",
				$class,
				$where,
				self::MODEL_FILE,
				$class,
				$type
			);
		}
		foreach ( $this->model['product_classes'] as $class => $type ) {
			if ( ! isset( $products[ $class ] ) ) {
				$messages[] = sprintf( "The model lists the product class %s, which WooCommerce no longer declares.\n  Remove it from \"product_classes\" in %s.", $class, self::MODEL_FILE );
				continue;
			}
			$reported = $this->product_type( (string) $class );
			if ( null !== $reported && $reported !== $type ) {
				$messages[] = sprintf( "The product class %s reports the type \"%s\", and the model gives it \"%s\".\n  Set its type in \"product_classes\" in %s.", $class, $reported, $type, self::MODEL_FILE );
			}
		}
		return $messages;
	}

	/**
	 * The type a product of a class reports, from a product created without arguments, or null when the class does not
	 * exist or its constructor needs the product, which WC_Product_Factory always passes.
	 *
	 * @param string $class_name Class.
	 * @return string|null
	 */
	private function product_type( string $class_name ): ?string {
		if ( ! class_exists( $class_name ) ) {
			return null;
		}
		$class       = new \ReflectionClass( $class_name );
		$constructor = $class->getConstructor();
		if ( ! $class->isInstantiable() || ( $constructor && $constructor->getNumberOfRequiredParameters() > 0 ) ) {
			return null;
		}
		return ( new $class_name() )->get_type();
	}

	/**
	 * The model check: every entry names only values, kinds, routes and placeholders of the vocabulary, every pluggable
	 * function's entry names the file WooCommerce defines it in, every reviewed callback uses one identity form, every registration entry names one callback on a hook that changes no value,
	 * every deprecated name points to a hook in the model and every deprecated name WooCommerce fires itself also has an
	 * entry of its own, every built-name entry lists names or families the model knows, and the line rules are the two
	 * the answer applies.
	 *
	 * @return string[]
	 */
	public function model(): array {
		$model        = $this->model;
		$values       = $model['values'];
		$where        = array_merge( $model['routes'], array_keys( $model['kinds'] ) );
		$messages     = array();
		$bad          = function ( string $section, string $name, string $problem ) use ( &$messages ) {
			$messages[] = sprintf( "In %s, \"%s\" entry \"%s\" %s.\n  Fix the entry. The check rejects entries it cannot read rather than skip them, so a mistake never keeps a value listed.", self::MODEL_FILE, $section, $name, $problem );
		};
		$check_values = function ( string $section, string $name, $names ) use ( $values, $bad ) {
			if ( ! is_array( $names ) ) {
				$bad( $section, $name, 'has values that are not a list' );
				return;
			}
			foreach ( array_diff( $names, $values ) as $value ) {
				$bad( $section, $name, sprintf( 'names the value "%s", which is not one of %s', $value, implode( ', ', $values ) ) );
			}
		};

		foreach ( $model['kinds'] as $kind => $route ) {
			if ( ! in_array( $route, $model['routes'], true ) ) {
				$bad( 'kinds', $kind, sprintf( 'belongs to the route "%s", which is not in "routes"', $route ) );
			}
		}
		foreach ( $model['formulas'] as $kind => $names ) {
			if ( ! isset( $model['kinds'][ $kind ] ) ) {
				$bad( 'formulas', $kind, 'is not a kind' );
			}
			$check_values( 'formulas', $kind, $names );
		}
		foreach ( array( 'hooks', 'settings', 'pluggable' ) as $section ) {
			foreach ( $model[ $section ] as $name => $entry ) {
				$name    = (string) $name;
				$allowed = 'pluggable' === $section ? array( 'in', 'values', 'file' ) : array( 'in', 'values', 'every_setting' );
				foreach ( array_diff( array_keys( $entry ), $allowed ) as $key ) {
					$bad( $section, $name, sprintf( 'has the field "%s", which entries of this section do not have', $key ) );
				}
				if ( array_key_exists( 'values', $entry ) ) {
					$check_values( $section, $name, $entry['values'] );
				}
				if ( ! empty( $entry['every_setting'] ) && array_key_exists( 'values', $entry ) ) {
					$bad( $section, $name, 'applies to every setting and also states values; its values are those of the settings known in each kind' );
				}
				// As Model::takes_part() reads it: a present "in", even null, is the list of routes and kinds.
				$in = array_key_exists( 'in', $entry ) ? $entry['in'] : array();
				if ( ! is_array( $in ) ) {
					$bad( $section, $name, 'has an "in" that is not a list' );
					$in = array();
				}
				foreach ( $in as $place ) {
					if ( ! in_array( $place, $where, true ) ) {
						$bad( $section, $name, sprintf( 'names "%s" in "in", which is neither a route nor a kind', $place ) );
					}
				}
				preg_match_all( '/\{[^}]*\}/', $name, $placeholders );
				foreach ( $placeholders[0] as $placeholder ) {
					if ( ! isset( $model['placeholders'][ $placeholder ] ) ) {
						$bad( $section, $name, sprintf( 'uses the placeholder "%s", which is not one of %s', $placeholder, implode( ', ', array_keys( $model['placeholders'] ) ) ) );
					}
				}
				if ( 'pluggable' === $section ) {
					// The answer counts the function as replaced wherever it is not defined in that file.
					$defined = function_exists( $name ) ? (string) ( new \ReflectionFunction( $name ) )->getFileName() : '';
					if ( ! isset( $entry['file'] ) || '' === $defined || realpath( WC_ABSPATH . $entry['file'] ) !== realpath( $defined ) ) {
						$bad( $section, $name, sprintf( 'does not name the file of WooCommerce\'s definition%s', '' === $defined ? '' : sprintf( '; WooCommerce defines it in %s', $this->scanner->relative( $defined ) ) ) );
					}
				}
			}
		}
		foreach ( $model['deprecated'] as $old => $new ) {
			if ( ! isset( $model['hooks'][ $new ] ) ) {
				$bad( 'deprecated', (string) $old, sprintf( 'stands in for "%s", which is not in "hooks"', $new ) );
			}
		}
		foreach ( $model['deprecated_calls'] as $old => $new ) {
			if ( ! isset( $model['hooks'][ $new ] ) ) {
				$bad( 'deprecated_calls', (string) $old, sprintf( 'stands in for "%s", which is not in "hooks"', $new ) );
			}
			if ( ! isset( $model['hooks'][ $old ] ) ) {
				$bad( 'deprecated_calls', (string) $old, 'has no entry of its own in "hooks", which is what takes its values out' );
			}
		}
		foreach ( $model['built_names'] as $index => $entry ) {
			$name   = sprintf( '#%d (%s in %s)', $index, $entry['expression'] ?? '?', $entry['function'] ?? '?' );
			$fields = array_keys( $entry );
			sort( $fields );
			if ( array( 'expression', 'function', 'names' ) !== $fields ) {
				$bad( 'built_names', $name, 'needs exactly a "function", an "expression" and "names"' );
				continue;
			}
			if ( ! is_array( $entry['names'] ) || ! $entry['names'] ) {
				$bad( 'built_names', $name, 'lists no names or families' );
				continue;
			}
			foreach ( $entry['names'] as $built ) {
				if ( null === $this->reader->hook_entry( $model, (string) $built ) && null === $this->reader->setting_entry( $model, (string) $built ) ) {
					$bad( 'built_names', $name, sprintf( 'names "%s", which is neither in "hooks" nor in "settings"', $built ) );
				}
			}
		}
		foreach ( $model['callbacks'] as $index => $entry ) {
			$name = sprintf( '#%d (%s at %s)', $index, $entry['hook'] ?? '?', $entry['priority'] ?? '?' );
			if ( ! isset( $entry['hook'], $entry['priority'] ) || ! is_int( $entry['priority'] ) ) {
				$bad( 'callbacks', $name, 'needs a hook and an integer priority' );
				continue;
			}
			$hook_values = $this->hook_values( $entry['hook'] );
			if ( null === $hook_values ) {
				$bad( 'callbacks', $name, 'is on a hook the model does not know' );
			}
			if ( ! array_key_exists( 'unchanged', $entry ) ) {
				if ( isset( $entry['object'] ) || isset( $entry['closure'] ) || isset( $entry['function'] ) === isset( $entry['class'] ) || ( isset( $entry['method'] ) && ! isset( $entry['class'] ) ) ) {
					$bad( 'callbacks', $name, 'is a registration entry, as it has no "unchanged", and needs exactly one name: a "function"; a "class" and a "method"; or the "class" that declares a closure' );
				}
				if ( $hook_values ) {
					$bad( 'callbacks', $name, sprintf( 'is a registration entry on a hook that can change %s. Callbacks there need a reviewed entry, with an identity and the values it leaves unchanged', implode( ', ', $hook_values ) ) );
				}
				continue;
			}
			$forms = array_filter(
				array(
					isset( $entry['function'] ),
					isset( $entry['object'] ) || isset( $entry['method'] ),
					isset( $entry['closure'] ) || isset( $entry['class'] ),
				)
			);
			if ( isset( $entry['object'] ) !== isset( $entry['method'] ) || isset( $entry['closure'] ) !== isset( $entry['class'] ) ) {
				$forms[] = true;
			}
			if ( 1 !== count( $forms ) ) {
				$bad( 'callbacks', $name, 'needs exactly one identity: a "function"; an "object" accessor and a "method"; or a "closure" accessor and a "class"' );
			}
			$accessor = $entry['object'] ?? ( $entry['closure'] ?? null );
			if ( null !== $accessor && ! CallbackMatcher::is_accessor( $accessor ) ) {
				$bad( 'callbacks', $name, sprintf( 'names the accessor "%s", which is not one of CallbackMatcher\'s', $accessor ) );
			}
			$check_values( 'callbacks', $name, $entry['unchanged'] );
		}
		foreach ( $model['product_classes'] as $class => $type ) {
			if ( ! is_string( $type ) || '' === $type ) {
				$bad( 'product_classes', (string) $class, 'needs the product type it reports' );
			}
		}
		foreach ( $model['registry']['registrations'] as $index => $registration ) {
			if ( ! isset( $registration['endpoint'], $registration['namespace'] ) || ! in_array( $registration['endpoint'], self::REGISTRY_ENDPOINTS, true ) ) {
				$bad( 'registry', 'registration #' . $index, sprintf( 'needs an endpoint, one of %s, and a namespace', implode( ', ', self::REGISTRY_ENDPOINTS ) ) );
			}
		}
		foreach ( array_merge( array_keys( $model['line_rules'] ), self::LINE_RULES ) as $rule ) {
			if ( ! in_array( $rule, self::LINE_RULES, true ) || ! isset( $model['line_rules'][ $rule ] ) ) {
				$bad( 'line_rules', (string) $rule, sprintf( 'is not one of the line rules %s, or is missing', implode( ', ', self::LINE_RULES ) ) );
				continue;
			}
			$check_values( 'line_rules', (string) $rule, $model['line_rules'][ $rule ] );
		}
		return $messages;
	}

	/**
	 * The lines of a file with a call no traced request reached, from the lines and the functions each calls.
	 *
	 * @param TraceRecorder        $recorder Recorder holding the trace.
	 * @param string               $file     File.
	 * @param array<int, string[]> $lines    Line => called functions.
	 * @return int[]
	 */
	private function unreached( TraceRecorder $recorder, string $file, array $lines ): array {
		$unreached = array();
		foreach ( $lines as $line => $callees ) {
			foreach ( $callees as $callee ) {
				if ( ! isset( $recorder->reached[ $file . ':' . $line . ':' . $callee ] ) ) {
					$unreached[] = (int) $line;
					break;
				}
			}
		}
		return $unreached;
	}

	/**
	 * The names and families a built-name entry says a call can build, or null when the model has no entry for the
	 * call.
	 *
	 * @param string $holder     The function that holds the call, as the scanner keys it.
	 * @param string $expression The name expression as written.
	 * @return string[]|null
	 */
	private function built_names( string $holder, string $expression ): ?array {
		foreach ( $this->model['built_names'] as $entry ) {
			if ( $holder === $entry['function'] && $expression === $entry['expression'] ) {
				return $entry['names'];
			}
		}
		return null;
	}

	/**
	 * The entry for a hook name: its own, and for a deprecated name the entry of the hook it stands in for, united as
	 * the answer unites them. The routes and kinds are those of either, and so are the values.
	 *
	 * @param string $hook Hook name.
	 * @return array|null
	 */
	private function hook_entry( string $hook ): ?array {
		$entry       = $this->reader->hook_entry( $this->model, $hook );
		$replacement = isset( $this->model['deprecated'][ $hook ] ) ? $this->reader->hook_entry( $this->model, $this->model['deprecated'][ $hook ] ) : null;
		if ( null === $entry || null === $replacement ) {
			return $entry ?? $replacement;
		}
		foreach ( array( 'values', 'in' ) as $field ) {
			if ( ! array_key_exists( $field, $entry ) || ! array_key_exists( $field, $replacement ) ) {
				unset( $entry[ $field ] );
			} else {
				$entry[ $field ] = array_values( array_unique( array_merge( $entry[ $field ], $replacement[ $field ] ) ) );
			}
		}
		return $entry;
	}

	/**
	 * The values the callbacks of a hook name can change, in any kind, or null when the model does not know it.
	 *
	 * @param string $hook Hook name.
	 * @return string[]|null
	 */
	private function hook_values( string $hook ): ?array {
		$values = null;
		$entry  = $this->hook_entry( $hook );
		if ( null !== $entry ) {
			if ( ! empty( $entry['every_setting'] ) ) {
				$values = array();
				foreach ( $this->model['settings'] as $setting ) {
					$values = array_merge( $values, $this->reader->values_of( $this->model, $setting ) );
				}
			} else {
				$values = $this->reader->values_of( $this->model, $entry );
			}
		}
		$setting = $this->reader->setting_of_hook( $hook );
		if ( null !== $setting ) {
			$setting_entry = $this->reader->setting_entry( $this->model, $setting );
			if ( null !== $setting_entry ) {
				$values = array_merge( $values ?? array(), $this->reader->values_of( $this->model, $setting_entry ) );
			}
		}
		return null === $values ? null : array_values( array_intersect( $this->model['values'], $values ) );
	}

	/**
	 * Whether an entry takes part where a traced context ran: its kind, its route, or for a batch envelope, the batch
	 * route and every kind it carries.
	 *
	 * @param array|null $entry   Entry, or null.
	 * @param array      $context Context.
	 * @return bool
	 */
	private function knows( ?array $entry, array $context ): bool {
		if ( null === $entry ) {
			return false;
		}
		foreach ( $this->places( $context ) as $place ) {
			if ( ! $this->reader->takes_part( $this->model, $entry, $place ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The routes and kinds a context stands for.
	 *
	 * @param array $context Context.
	 * @return string[]
	 */
	private function places( array $context ): array {
		if ( null !== $context['kind'] ) {
			return array( $context['kind'] );
		}
		return array_merge( array( $context['route'] ), $context['kinds'] );
	}

	/**
	 * A context in words, such as "cart/update-item (update)".
	 *
	 * @param array $context Context.
	 * @return string
	 */
	private function describe_context( array $context ): string {
		if ( null !== $context['kind'] ) {
			return sprintf( '%s (%s)', $context['route'], $context['kind'] );
		}
		return $context['kinds'] ? sprintf( '%s (carrying %s)', $context['route'], implode( ', ', $context['kinds'] ) ) : $context['route'];
	}

	/**
	 * Who defines a callback, how to name it, and where it is defined.
	 *
	 * @param mixed $callback Callback.
	 * @return string[] Origin ("woocommerce", "wp" for WordPress, "test" or "other"), description, definition.
	 */
	private function describe_callback( $callback ): array {
		$reflection = null;
		try {
			if ( is_string( $callback ) ) {
				$description = $callback;
				$reflection  = false !== strpos( $callback, '::' ) ? new \ReflectionMethod( $callback ) : new \ReflectionFunction( $callback );
			} elseif ( $callback instanceof \Closure ) {
				$reflection  = new \ReflectionFunction( $callback );
				$bound       = $reflection->getClosureThis();
				$description = sprintf( 'closure bound to %s', $bound ? get_class( $bound ) : 'nothing' );
			} elseif ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
				$description = is_object( $callback[0] ) ? get_class( $callback[0] ) . '->' . $callback[1] : $callback[0] . '::' . $callback[1];
				$reflection  = new \ReflectionMethod( $callback[0], $callback[1] );
			} elseif ( is_object( $callback ) ) {
				$description = get_class( $callback ) . '->__invoke';
				$reflection  = new \ReflectionMethod( $callback, '__invoke' );
			} else {
				return array( 'other', 'unknown callback', 'unknown' );
			}
		} catch ( \ReflectionException $error ) {
			return array( 'other', $description ?? 'unknown callback', 'unknown' );
		}
		$file = (string) $reflection->getFileName();
		if ( '' === $file ) {
			return array( 'woocommerce', $description, 'PHP' );
		}
		$definition = $this->scanner->relative( $file ) . ':' . $reflection->getStartLine();
		$root       = trailingslashit( WC_ABSPATH );
		if ( 0 === strpos( $file, $root ) ) {
			return array( 0 === strpos( $file, $root . 'tests/' ) ? 'test' : 'woocommerce', $description, $definition );
		}
		if ( 0 === strpos( $file, ABSPATH . WPINC ) || 0 === strpos( $file, ABSPATH . 'wp-admin' ) ) {
			return array( 'wp', $description, $definition );
		}
		$tests = getenv( 'WP_TESTS_DIR' );
		return array( $tests && 0 === strpos( $file, (string) $tests ) ? 'test' : 'other', $description, $definition );
	}

	/**
	 * Whether a callback is named by a registration entry at a hook and priority: a function or static method by its
	 * name, a method of an object by the object's class and the method, a closure by the class that declares it.
	 *
	 * @param string $hook     Hook name.
	 * @param int    $priority Priority.
	 * @param mixed  $callback The callback WordPress holds.
	 * @return bool
	 */
	private function registered( string $hook, int $priority, $callback ): bool {
		$name = $this->registration_name( $callback );
		if ( null === $name ) {
			return false;
		}
		$name = array_map( 'strtolower', $name );
		ksort( $name );
		foreach ( $this->model['callbacks'] as $entry ) {
			if ( array_key_exists( 'unchanged', $entry ) || ( $entry['hook'] ?? null ) !== $hook || ( $entry['priority'] ?? null ) !== $priority ) {
				continue;
			}
			$entry_name = array_map( 'strtolower', array_intersect_key( $entry, array_flip( array( 'function', 'class', 'method' ) ) ) );
			ksort( $entry_name );
			if ( $entry_name === $name ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * How a registration entry names a callback: "function", "class" and "method", or the "class" that declares a
	 * closure.
	 *
	 * @param mixed $callback Callback.
	 * @return array<string, string>|null The name's fields, in the order an entry has them, or null for a closure
	 *                                    declared outside a class.
	 */
	private function registration_name( $callback ): ?array {
		if ( is_string( $callback ) ) {
			return array( 'function' => ltrim( $callback, '\\' ) );
		}
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && is_string( $callback[1] ) ) {
			if ( is_string( $callback[0] ) ) {
				return array( 'function' => ltrim( $callback[0], '\\' ) . '::' . $callback[1] );
			}
			return array(
				'class'  => get_class( $callback[0] ),
				'method' => $callback[1],
			);
		}
		if ( $callback instanceof \Closure ) {
			$scope = ( new \ReflectionFunction( $callback ) )->getClosureScopeClass();
			return $scope ? array( 'class' => $scope->getName() ) : null;
		}
		if ( is_object( $callback ) ) {
			return array(
				'class'  => get_class( $callback ),
				'method' => '__invoke',
			);
		}
		return null;
	}

	/**
	 * The registration entry's name a message proposes for a callback.
	 *
	 * @param mixed $callback Callback.
	 * @return string
	 */
	private function registration_form( $callback ): string {
		$name = $this->registration_name( $callback );
		if ( null === $name ) {
			return "'function' => '<a named function in place of the closure>'";
		}
		$fields = array();
		foreach ( $name as $field => $value ) {
			$fields[] = sprintf( "'%s' => '%s'", $field, $value );
		}
		return implode( ', ', $fields );
	}

	/**
	 * The identity form a message proposes for a callback.
	 *
	 * @param mixed $callback Callback.
	 * @return string
	 */
	private function identity_form( $callback ): string {
		if ( is_string( $callback ) ) {
			return sprintf( "'function' => '%s'", $callback );
		}
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && is_string( $callback[0] ) ) {
			return sprintf( "'function' => '%s::%s'", $callback[0], $callback[1] );
		}
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
			return sprintf( "'object' => '<accessor of the %s object>', 'method' => '%s'", get_class( $callback[0] ), $callback[1] );
		}
		if ( $callback instanceof \Closure ) {
			$reflection = new \ReflectionFunction( $callback );
			$bound      = $reflection->getClosureThis();
			$scope      = $reflection->getClosureScopeClass();
			return sprintf( "'closure' => '<accessor of the %s object>', 'class' => '%s'", $bound ? get_class( $bound ) : 'bound', $scope ? $scope->getName() : '' );
		}
		return "'function' => '<name>'";
	}

	/**
	 * A PHP array literal of strings.
	 *
	 * @param string[] $names Strings.
	 * @return string
	 */
	private function php_list( array $names ): string {
		return $names ? "array( '" . implode( "', '", $names ) . "' )" : 'array()';
	}
}
