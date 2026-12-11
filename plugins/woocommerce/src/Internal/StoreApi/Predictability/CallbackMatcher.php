<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\StoreApi\Predictability;

use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\StoreApi\Routes\V1\AbstractRoute;
use Automattic\WooCommerce\StoreApi\StoreApi;

/**
 * Matches the callbacks WordPress holds against the model's reviewed callbacks, by identity.
 *
 * A reviewed callback is a function or static method, matched by its name; a method of an object, matched by the
 * method and the very object; or a closure, matched by the object it is bound to and the class that created it.
 * Objects are found where WooCommerce or WordPress holds them, named by an accessor. A callback whose object
 * cannot be found matches nothing.
 *
 * @internal Just for internal use.
 */
class CallbackMatcher {

	/**
	 * The accessors that hold no class or variable name, each read as what it names and, for a WC() property or a
	 * deprecated-hook handler, which one.
	 *
	 * @var array<string, string[]>
	 */
	private const FIXED_ACCESSORS = array(
		'WC()'                                    => array( 'wc' ),
		'WC()->cart'                              => array( 'wc_property', 'cart' ),
		'WC()->session'                           => array( 'wc_property', 'session' ),
		'WC()->customer'                          => array( 'wc_property', 'customer' ),
		'WC()->countries'                         => array( 'wc_property', 'countries' ),
		'WC()->query'                             => array( 'wc_property', 'query' ),
		'WC()->cart->session'                     => array( 'cart_session' ),
		'WC()->deprecated_hook_handlers[actions]' => array( 'deprecated_hook_handler', 'actions' ),
		'WC()->deprecated_hook_handlers[filters]' => array( 'deprecated_hook_handler', 'filters' ),
		'WC()->shipping()->shipping_methods'      => array( 'shipping_methods' ),
		'WC()->integrations->integrations'        => array( 'integrations' ),
		'Store API routes'                        => array( 'store_api_routes' ),
	);

	/**
	 * Reviewed callbacks by hook and priority: "hook|priority" => list of entries.
	 *
	 * @var array
	 */
	private $reviewed = array();

	/**
	 * Objects found per accessor.
	 *
	 * @var array<string, object[]>
	 */
	private $found = array();

	/**
	 * Constructor.
	 *
	 * @param array $model The model. Of its callbacks, only reviewed entries, which state the values they leave
	 *                     unchanged, are matched; registration entries decide nothing.
	 */
	public function __construct( array $model ) {
		foreach ( $model['callbacks'] ?? array() as $entry ) {
			if ( isset( $entry['unchanged'] ) ) {
				$this->reviewed[ $entry['hook'] . '|' . $entry['priority'] ][] = $entry;
			}
		}
	}

	/**
	 * The values a callback is reviewed as leaving unchanged on a hook at a priority.
	 *
	 * @param string   $hook     Hook name.
	 * @param int      $priority Priority.
	 * @param callable $callback The callback WordPress holds.
	 * @return string[]|null The values, or null when no reviewed callback matches it.
	 */
	public function unchanged( string $hook, $priority, $callback ): ?array {
		$unchanged = null;
		foreach ( $this->reviewed[ $hook . '|' . $priority ] ?? array() as $entry ) {
			if ( $this->matches( $entry, $callback ) ) {
				$unchanged = array_values( array_unique( array_merge( $unchanged ?? array(), $entry['unchanged'] ) ) );
			}
		}
		return $unchanged;
	}

	/**
	 * Whether a callback is the one a reviewed entry names.
	 *
	 * @param array $entry    Reviewed callback.
	 * @param mixed $callback The callback WordPress holds.
	 * @return bool
	 */
	public function matches( array $entry, $callback ): bool {
		if ( isset( $entry['function'] ) ) {
			$name = $this->function_name( $callback );
			return null !== $name && strtolower( $name ) === strtolower( $entry['function'] );
		}
		if ( isset( $entry['object'], $entry['method'] ) ) {
			if ( ! is_array( $callback ) || ! isset( $callback[0], $callback[1] ) || ! is_object( $callback[0] ) || $callback[1] !== $entry['method'] ) {
				return false;
			}
			return in_array( $callback[0], $this->objects( $entry['object'], $callback[0] ), true );
		}
		if ( isset( $entry['closure'], $entry['class'] ) && $callback instanceof \Closure ) {
			$reflection = new \ReflectionFunction( $callback );
			$scope      = $reflection->getClosureScopeClass();
			$bound      = $reflection->getClosureThis();
			if ( ! $scope || $scope->getName() !== $entry['class'] || ! $bound ) {
				return false;
			}
			return in_array( $bound, $this->objects( $entry['closure'], $bound ), true );
		}
		return false;
	}

	/**
	 * The name of a function or static method callback, as "function" or "Class::method".
	 *
	 * @param mixed $callback Callback.
	 * @return string|null
	 */
	private function function_name( $callback ): ?string {
		if ( is_string( $callback ) ) {
			return ltrim( $callback, '\\' );
		}
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && is_string( $callback[0] ) && is_string( $callback[1] ) ) {
			return ltrim( $callback[0], '\\' ) . '::' . $callback[1];
		}
		return null;
	}

	/**
	 * The objects an accessor names. Accessors that would create an object resolve only when the candidate is an
	 * instance of the class they hold, so a match never creates one.
	 *
	 * @param string $accessor  Accessor, such as "WC()->cart" or "wc_get_container()->get(Class)".
	 * @param object $candidate The object a callback is bound to.
	 * @return object[]
	 */
	private function objects( string $accessor, $candidate ): array {
		if ( ! isset( $this->found[ $accessor ] ) ) {
			$objects = $this->resolve( $accessor, $candidate );
			if ( null === $objects ) {
				return array();
			}
			$this->found[ $accessor ] = $objects;
		}
		return $this->found[ $accessor ];
	}

	/**
	 * Whether a string is an accessor this class can resolve.
	 *
	 * @param string $accessor Accessor.
	 * @return bool
	 */
	public static function is_accessor( string $accessor ): bool {
		return null !== self::parse( $accessor );
	}

	/**
	 * Reads an accessor, which names where an object is held:
	 * - WC() and its cart, session, customer, countries and query, the cart's session, and the deprecated-hook handlers;
	 * - WC()->shipping()->shipping_methods and WC()->integrations->integrations, for the objects of those lists;
	 * - $name, for a global variable;
	 * - wc_get_container()->get(Class), StoreApi::container()->get(Class) and Package::container()->get(Class);
	 * - Class::instance(), Class::init() and Class::get_instance(), for the object a singleton keeps in its class;
	 * - "Store API routes", for the route objects of the current REST server.
	 *
	 * @param string $accessor Accessor.
	 * @return string[]|null What it names, then its arguments, or null when it is not an accessor.
	 */
	private static function parse( string $accessor ): ?array {
		if ( isset( self::FIXED_ACCESSORS[ $accessor ] ) ) {
			return self::FIXED_ACCESSORS[ $accessor ];
		}
		if ( preg_match( '/^\$(\w+)$/', $accessor, $match ) ) {
			return array( 'global', $match[1] );
		}
		if ( preg_match( '/^(wc_get_container|StoreApi::container|Package::container)\(\)->get\(([\w\\\\]+)\)$/', $accessor, $match ) ) {
			return array( 'container', $match[1], $match[2] );
		}
		if ( preg_match( '/^([\w\\\\]+)::(instance|init|get_instance)\(\)$/', $accessor, $match ) ) {
			return array( 'singleton', $match[1], $match[2] );
		}
		return null;
	}

	/**
	 * Resolves an accessor.
	 *
	 * @param string $accessor  Accessor.
	 * @param object $candidate The object a callback is bound to.
	 * @return object[]|null The objects, or null when they cannot be found without creating one.
	 */
	private function resolve( string $accessor, $candidate ): ?array {
		$wc     = function_exists( 'WC' ) ? WC() : null;
		$parsed = self::parse( $accessor );
		switch ( $parsed[0] ?? null ) {
			case 'wc':
				return $wc ? array( $wc ) : array();
			case 'wc_property':
				return $wc && is_object( $wc->{$parsed[1]} ) ? array( $wc->{$parsed[1]} ) : array();
			case 'cart_session':
				if ( ! $wc || ! $wc->cart instanceof \WC_Cart ) {
					return array();
				}
				$session = ( function () {
					return $this->session;
				} )->call( $wc->cart );
				return is_object( $session ) ? array( $session ) : array();
			case 'deprecated_hook_handler':
				return $wc && isset( $wc->deprecated_hook_handlers[ $parsed[1] ] ) ? array( $wc->deprecated_hook_handlers[ $parsed[1] ] ) : array();
			case 'shipping_methods':
				if ( ! $wc || ! $candidate instanceof \WC_Shipping_Method ) {
					return null;
				}
				return array_values( array_filter( (array) $wc->shipping()->shipping_methods, 'is_object' ) );
			case 'integrations':
				return $wc && $wc->integrations instanceof \WC_Integrations ? array_values( array_filter( $wc->integrations->integrations, 'is_object' ) ) : array();
			case 'store_api_routes':
				return $this->store_api_routes();
			case 'global':
				return isset( $GLOBALS[ $parsed[1] ] ) && is_object( $GLOBALS[ $parsed[1] ] ) ? array( $GLOBALS[ $parsed[1] ] ) : array();
			case 'container':
				list( , $container, $class ) = $parsed;
				if ( ! class_exists( $class ) || ! $candidate instanceof $class ) {
					return null;
				}
				if ( 'wc_get_container' === $container ) {
					return array( wc_get_container()->get( $class ) );
				}
				return array( 'StoreApi::container' === $container ? StoreApi::container()->get( $class ) : Package::container()->get( $class ) );
			case 'singleton':
				if ( ! class_exists( $parsed[1] ) || ! $candidate instanceof $parsed[1] ) {
					return null;
				}
				return $this->held_by_singleton( $parsed[1], $parsed[2] );
		}
		return array();
	}

	/**
	 * The objects of a class that its singleton keeps: in the class's static properties, or in the static variables of
	 * its accessor method. They are read without calling the accessor, which would create the instance when there is
	 * none.
	 *
	 * @param class-string $class_name Class, which exists.
	 * @param string       $method     The singleton's accessor method.
	 * @return object[]
	 */
	private function held_by_singleton( string $class_name, string $method ): array {
		$class  = new \ReflectionClass( $class_name );
		$values = $class->hasMethod( $method ) ? array_values( (array) $class->getMethod( $method )->getStaticVariables() ) : array();
		foreach ( $class->getProperties( \ReflectionProperty::IS_STATIC ) as $property ) {
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$values[] = $property->getValue();
		}
		return array_values(
			array_filter(
				$values,
				function ( $value ) use ( $class_name ) {
					return $value instanceof $class_name;
				}
			)
		);
	}

	/**
	 * The Store API route objects the current REST server holds.
	 *
	 * @return object[]
	 */
	private function store_api_routes(): array {
		$server = $GLOBALS['wp_rest_server'] ?? null;
		if ( ! $server instanceof \WP_REST_Server ) {
			return array();
		}
		$routes = array();
		foreach ( $server->get_routes( 'wc/store/v1' ) as $handlers ) {
			foreach ( $handlers as $handler ) {
				$callback = $handler['callback'] ?? null;
				if ( is_array( $callback ) && isset( $callback[0] ) && $callback[0] instanceof AbstractRoute ) {
					$routes[] = $callback[0];
				}
			}
		}
		return $routes;
	}
}
