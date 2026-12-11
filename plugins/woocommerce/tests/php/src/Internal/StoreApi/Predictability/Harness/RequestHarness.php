<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\StoreApi\Predictability\Model;

/**
 * Serves Store API requests in-process the way a real HTTP request runs them.
 *
 * Each request starts from the site's state after bootstrap: the callbacks the site registered, no cart, session or
 * customer loaded, and an empty object cache. The REST server is created again, so callbacks that plugins register
 * when REST requests start are registered again. The request then goes through the REST server's whole serving path,
 * loads the session and cart from storage, and saves them at its end, as WooCommerce does on shutdown.
 *
 * In a PHP process of its own, the harness also defines REST_REQUEST, so code that reads the constant, such as
 * wp_is_serving_rest_request(), sees a REST request. Elsewhere it sets the constant only through Constants, because a
 * PHP constant would stay defined for every later test in the process.
 *
 * A client keeps what a browser or a headless client keeps between requests: cookies, the Store API nonce or the cart
 * token, and the logged-in user.
 */
class RequestHarness {

	/**
	 * Recorder that traces the requests, if any.
	 *
	 * @var TraceRecorder|null
	 */
	private $recorder;

	/**
	 * The site's state after bootstrap, which every request starts from.
	 *
	 * @var array
	 */
	private $baseline = array();

	/**
	 * What begin() changed, restored by end().
	 *
	 * @var array
	 */
	private $saved = array();

	/**
	 * Singleton classes whose instance each request starts without, as a new PHP process does.
	 *
	 * @var string[]
	 */
	const SINGLETONS = array( \WC_Shipping::class, \WC_Payment_Gateways::class );

	/**
	 * Code the site runs on every request before serving it, as plugins do when they load.
	 *
	 * @var callable[]
	 */
	private $site_code = array();

	/**
	 * The client making the requests.
	 *
	 * @var array{mode: string, user_id: int, cookies: array, nonce: string, cart_token: string, cart: string}
	 */
	private $client;

	/**
	 * Classes whose container instance begin() set, which end() unsets.
	 *
	 * @var string[]
	 */
	private $replaced = array();

	/**
	 * Cookies set while serving the current request.
	 *
	 * @var array
	 */
	private $cookies = array();

	/**
	 * Whether the harness runs in a PHP process of its own.
	 *
	 * @var bool
	 */
	private $own_process;

	/**
	 * Constructor.
	 *
	 * @param TraceRecorder|null $recorder    Recorder that traces the requests.
	 * @param bool               $own_process Whether the harness runs in a PHP process of its own, which nothing
	 *                                        else uses after it.
	 */
	public function __construct( ?TraceRecorder $recorder = null, bool $own_process = false ) {
		$this->recorder    = $recorder;
		$this->own_process = $own_process;
		$this->new_client( 'none' );
	}

	/**
	 * Captures the site's state after bootstrap. A REST request starts without the cart, session and customer that
	 * the test bootstrap loaded, so those and their callbacks are set aside. In a process of its own, it defines
	 * REST_REQUEST, which WordPress defines before it serves a REST request.
	 */
	public function begin(): void {
		global $wp_filter, $wp_actions, $wp_filters;

		$this->saved = array(
			'filters'     => $this->clone_hooks( $wp_filter ),
			'actions'     => $wp_actions,
			'filter_runs' => $wp_filters,
			'cart'        => WC()->cart,
			'session'     => WC()->session,
			'customer'    => WC()->customer,
			'server'      => $_SERVER,
			'cookie'      => $_COOKIE,
			'get'         => $_GET, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'post'        => $_POST, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'user'        => get_current_user_id(),
			'rest_server' => $GLOBALS['wp_rest_server'] ?? null,
			'rest_route'  => $GLOBALS['wp']->query_vars['rest_route'] ?? null,
			'raw'         => $GLOBALS['HTTP_RAW_POST_DATA'] ?? null,
			'singletons'  => array(),
		);
		foreach ( self::SINGLETONS as $singleton ) {
			$this->saved['singletons'][ $singleton ] = $this->singleton_instance( $singleton )->getValue();
		}

		if ( $this->own_process && ! defined( 'REST_REQUEST' ) ) {
			define( 'REST_REQUEST', true );
		}
		$this->remove_request_objects_callbacks();
		$this->restore_wc_objects();
		$this->remove_test_callbacks();
		$this->restore_container_instances();
		WC()->cart     = null;
		WC()->session  = null;
		WC()->customer = null;

		$actions = $wp_actions;
		foreach ( array_keys( $actions ) as $action ) {
			if ( false !== strpos( $action, 'cart' ) || false !== strpos( $action, 'calculate_totals' ) || in_array( $action, array( 'wp', 'template_redirect', 'shutdown' ), true ) ) {
				unset( $actions[ $action ] );
			}
		}
		$this->baseline = array(
			'filters'     => $this->clone_hooks( $wp_filter ),
			'actions'     => $actions,
			'filter_runs' => $wp_filters,
		);
	}

	/**
	 * Restores what begin() and the requests changed.
	 */
	public function end(): void {
		global $wp_filter, $wp_actions, $wp_filters;

		$wp_filter  = $this->clone_hooks( $this->saved['filters'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_actions = $this->saved['actions']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_filters = $this->saved['filter_runs']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		WC()->cart     = $this->saved['cart'];
		WC()->session  = $this->saved['session'];
		WC()->customer = $this->saved['customer'];
		$_SERVER       = $this->saved['server'];
		$_COOKIE       = $this->saved['cookie'];
		$_GET          = $this->saved['get'];
		$_POST         = $this->saved['post'];

		foreach ( $this->saved['wc_objects'] as $property => $value ) {
			WC()->$property = $value;
		}
		foreach ( $this->saved['singletons'] as $singleton => $instance ) {
			// The instances the requests created hold the traced store's settings, which the test's rollback undoes.
			$this->singleton_instance( $singleton )->setValue( null, $instance );
		}
		wp_set_current_user( $this->saved['user'] );
		$GLOBALS['wp_rest_server'] = $this->saved['rest_server'];
		$this->set_rest_route( $this->saved['rest_route'] );
		if ( null === $this->saved['raw'] ) {
			unset( $GLOBALS['HTTP_RAW_POST_DATA'] );
		} else {
			$GLOBALS['HTTP_RAW_POST_DATA'] = $this->saved['raw']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the raw body as it was before the requests.
		}
		unset( $GLOBALS['wp_rest_auth_cookie'] );
		Constants::clear_single_constant( 'REST_REQUEST' );
		foreach ( $this->replaced as $class ) {
			$GLOBALS['wc_container']->reset_replacement( $class );
		}
		wp_cache_flush();
	}

	/**
	 * Adds code the site runs on every request before serving it, as a plugin does when it loads.
	 *
	 * @param callable $code Code to run.
	 * @return int Index to remove it with remove_site_code().
	 */
	public function add_site_code( callable $code ): int {
		$this->site_code[] = $code;
		return (int) array_key_last( $this->site_code );
	}

	/**
	 * Stops running code added with add_site_code().
	 *
	 * @param int $index Index add_site_code() returned.
	 */
	public function remove_site_code( int $index ): void {
		unset( $this->site_code[ $index ] );
	}

	/**
	 * Starts a new client, with no cookies, nonce or cart token.
	 *
	 * @param string $mode    "cookie" for the session cookie and nonce the store uses, "token" for the cart token
	 *                        headless clients send, or "none".
	 * @param int    $user_id The logged-in user, or 0 for a guest.
	 * @param string $cart    Name of the cart the client's requests run on, for traces.
	 */
	public function new_client( string $mode, int $user_id = 0, string $cart = '' ): void {
		$this->client = array(
			'mode'       => $mode,
			'user_id'    => $user_id,
			'cookies'    => array(),
			'nonce'      => '',
			'cart_token' => '',
			'cart'       => $cart,
		);
	}

	/**
	 * Serves a Store API request.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path under /wc/store/v1, such as "/cart/add-item".
	 * @param array|null $body    JSON body.
	 * @param array      $options Optional: "label" and "kind" for the trace, "parts" with each batch part's kind, and
	 *                            "after", called once the response is served and before the request ends.
	 * @return array{status: int, headers: array, body: mixed, dispatched: array<int, bool>} When the requests are
	 *         traced, "dispatched" holds true, by index, for what WordPress handed to its route's handler: 0 for the
	 *         request, or for a batch -1 for the batch request and each part's index from 0; otherwise it is empty.
	 */
	public function request( string $method, string $path, ?array $body = null, array $options = array() ): array {
		$route = '/wc/store/v1' . $path;
		$this->start_request();

		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['REQUEST_URI']    = '/wp-json' . $route;
		$_SERVER['CONTENT_TYPE']   = 'application/json';
		foreach ( $this->site_code as $code ) {
			$code();
		}

		if ( '' !== $this->client['nonce'] ) {
			$_SERVER['HTTP_NONCE'] = $this->client['nonce'];
		}
		if ( '' !== $this->client['cart_token'] ) {
			$_SERVER['HTTP_CART_TOKEN'] = $this->client['cart_token'];
		}
		if ( $this->client['user_id'] ) {
			wp_set_current_user( $this->client['user_id'] );
			$GLOBALS['wp_rest_auth_cookie'] = true;
			$_SERVER['HTTP_X_WP_NONCE']     = wp_create_nonce( 'wp_rest' );
		}
		if ( '/batch' === $path && '' !== $this->client['nonce'] ) {
			// The store sends its nonce with every request of a batch, and the Store API checks each one.
			foreach ( $body['requests'] ?? array() as $index => $part ) {
				$body['requests'][ $index ]['headers']['Nonce'] = $this->client['nonce'];
			}
		}
		$_COOKIE                       = $this->client['cookies'];
		$GLOBALS['HTTP_RAW_POST_DATA'] = null === $body ? '' : wp_json_encode( $body ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The REST server reads a request's raw body from it.
		$this->set_rest_route( $route );
		Constants::set_constant( 'REST_REQUEST', true );

		$server                    = new TracedRestServer();
		$GLOBALS['wp_rest_server'] = $server;
		do_action( 'rest_api_init', $server );

		if ( $this->recorder ) {
			$parts = array();
			foreach ( $options['parts'] ?? array() as $index => $kind ) {
				$parts[] = array(
					'route' => Routes::identify( $body['requests'][ $index ]['path'] ?? '' ),
					'kind'  => $kind,
				);
			}
			$this->recorder->begin( $this->client['cart'], $options['label'] ?? $method . ' ' . $path, Routes::identify( $path ), $options['kind'] ?? null, $parts );
		}
		add_action( 'all', array( $this, 'set_cart_cookies' ) );
		try {
			$server->serve_request( $route );
		} finally {
			remove_action( 'all', array( $this, 'set_cart_cookies' ) );
			if ( $this->recorder ) {
				$this->recorder->end();
			}
		}

		if ( isset( $options['after'] ) ) {
			( $options['after'] )();
		}

		$this->finish_request();

		$headers = $server->sent_headers;
		$this->remember( $headers );

		return array(
			'status'     => (int) ( $server->status ?? 200 ),
			'headers'    => $headers,
			'body'       => json_decode( $server->sent_body, true ),
			'dispatched' => $this->recorder ? end( $this->recorder->requests )['ran'] : array(),
		);
	}

	/**
	 * Captures a cookie WooCommerce sets. Hooked to woocommerce_set_cookie_enabled. Where no output was sent yet, as
	 * in a process of its own, WooCommerce goes on to set it as in a request; elsewhere it stops there, since PHPUnit
	 * has sent output.
	 *
	 * @param bool   $enabled Whether to set the cookie.
	 * @param string $name    Cookie name.
	 * @param string $value   Cookie value.
	 * @param int    $expire  Expiry time.
	 * @return bool
	 */
	public function capture_cookie( $enabled, $name, $value, $expire = 0 ) {
		$this->cookies[ $name ] = ( '' === $value || ( $expire && $expire < time() ) ) ? null : $value;
		return $enabled && ! headers_sent();
	}

	/**
	 * Sets the cart cookies when an item is added, as WC_Cart_Session::maybe_set_cart_cookies() does while a real
	 * response's headers are not sent yet. Where PHPUnit has sent output, that method returns early. Hooked to "all",
	 * so that no callback on the hook itself stands for WooCommerce's.
	 *
	 * @param string $hook Hook being fired.
	 */
	public function set_cart_cookies( $hook ): void {
		if ( 'woocommerce_add_to_cart' !== $hook || ! headers_sent() || ! WC()->cart instanceof \WC_Cart || WC()->cart->is_empty() || ! \WC_Cart_Session::are_updates_enabled_for_cart( WC()->cart ) ) {
			return;
		}
		$method = new \ReflectionMethod( \WC_Cart_Session::class, 'set_cart_cookies' );
		$method->setAccessible( true );
		$method->invoke( $this->cart_session( WC()->cart ), true );
	}

	/**
	 * Resets the state a new request starts from.
	 */
	private function start_request(): void {
		global $wp_filter, $wp_actions, $wp_filters;

		$wp_filter  = $this->clone_hooks( $this->baseline['filters'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_actions = $this->baseline['actions']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_filters = $this->baseline['filter_runs']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		WC()->cart      = null;
		WC()->session   = null;
		WC()->customer  = null;
		WC()->countries = new \WC_Countries();
		foreach ( self::SINGLETONS as $singleton ) {
			$this->singleton_instance( $singleton )->setValue( null, null );
		}

		foreach ( array_keys( $_SERVER ) as $key ) {
			if ( 0 === strpos( $key, 'HTTP_' ) ) {
				unset( $_SERVER[ $key ] );
			}
		}
		$_GET  = array();
		$_POST = array();
		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_auth_cookie'] );

		wp_cache_flush();
		wp_load_alloptions();

		$this->cookies = array();
		add_filter( 'woocommerce_set_cookie_enabled', array( $this, 'capture_cookie' ), 10, 4 );
	}

	/**
	 * Ends the request as WooCommerce does on shutdown: it saves the customer and the session, and sets the cart
	 * cookies.
	 */
	private function finish_request(): void {
		global $wp_filter;

		$owners = array_filter( array( WC()->session, WC()->customer, WC()->cart instanceof \WC_Cart ? $this->cart_session( WC()->cart ) : null ) );
		if ( isset( $wp_filter['shutdown'] ) ) {
			$callbacks = $wp_filter['shutdown']->callbacks;
			ksort( $callbacks );
			foreach ( $callbacks as $priority_callbacks ) {
				foreach ( $priority_callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && is_object( $function[0] ) && in_array( $function[0], $owners, true ) ) {
						call_user_func( $function );
					}
				}
			}
		}

		Constants::clear_single_constant( 'REST_REQUEST' );
		$this->set_rest_route( null );
	}

	/**
	 * Keeps what the client keeps from a response: cookies, the nonce and the cart token.
	 *
	 * @param array $headers Response headers.
	 */
	private function remember( array $headers ): void {
		foreach ( $this->cookies as $name => $value ) {
			if ( null === $value ) {
				unset( $this->client['cookies'][ $name ] );
			} else {
				$this->client['cookies'][ $name ] = $value;
			}
		}
		if ( 'cookie' === $this->client['mode'] && isset( $headers['Nonce'] ) ) {
			$this->client['nonce'] = (string) $headers['Nonce'];
		}
		if ( 'token' === $this->client['mode'] && isset( $headers['Cart-Token'] ) ) {
			$this->client['cart_token'] = (string) $headers['Cart-Token'];
		}
	}

	/**
	 * Sets or clears the REST route WordPress parsed from the request.
	 *
	 * @param string|null $route Route, or null to clear it.
	 */
	private function set_rest_route( ?string $route ): void {
		if ( ! isset( $GLOBALS['wp'] ) || ! is_object( $GLOBALS['wp'] ) ) {
			return;
		}
		if ( null === $route ) {
			unset( $GLOBALS['wp']->query_vars['rest_route'] );
		} else {
			$GLOBALS['wp']->query_vars['rest_route'] = $route;
		}
	}

	/**
	 * The static property a singleton class keeps its instance in.
	 *
	 * @param string $singleton Class.
	 * @return \ReflectionProperty
	 */
	private function singleton_instance( string $singleton ): \ReflectionProperty {
		$instance = new \ReflectionProperty( $singleton, '_instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$instance->setAccessible( true );
		}
		return $instance;
	}

	/**
	 * The session object a cart holds.
	 *
	 * @param \WC_Cart $cart Cart.
	 * @return object|null
	 */
	private function cart_session( \WC_Cart $cart ) {
		$property = new \ReflectionProperty( \WC_Cart::class, 'session' );
		$property->setAccessible( true );
		return $property->getValue( $cart );
	}

	/**
	 * Removes the callbacks of every cart, cart session, session and customer object. A REST request creates its own
	 * when it loads the cart, so none of the objects an earlier load created, such as the test bootstrap's or those a
	 * test that fires init again creates, has callbacks then.
	 */
	private function remove_request_objects_callbacks(): void {
		global $wp_filter;
		$classes = array( \WC_Cart::class, \WC_Cart_Session::class, \WC_Session::class, \WC_Customer::class );
		foreach ( $wp_filter as $hook_name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( ! is_array( $function ) || ! isset( $function[0] ) || ! is_object( $function[0] ) ) {
						continue;
					}
					foreach ( $classes as $class ) {
						if ( $function[0] instanceof $class ) {
							$hook->remove_filter( $hook_name, $function, $priority );
							break;
						}
					}
				}
			}
		}
	}

	/**
	 * Makes WC() hold the hooked object of each class it holds, as in a request, and drops the callbacks of any other
	 * object of those classes. Tests that fire init again or replace WC()'s objects, such as its query with a mock of a
	 * subclass, leave the earlier objects hooked: the test framework restores its hook backup afterwards, while WC()
	 * holds the new ones. The cart, session and customer are left out: each request loads its own.
	 */
	private function restore_wc_objects(): void {
		global $wp_filter;
		$wc     = WC();
		$hooked = array();
		foreach ( $wp_filter as $hook ) {
			foreach ( $hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && isset( $function[0] ) && is_object( $function[0] ) ) {
						$hooked[ get_class( $function[0] ) ][ spl_object_id( $function[0] ) ] = $function[0];
					}
				}
			}
		}
		$pick = function ( $held ) use ( $hooked ) {
			$instances = array();
			foreach ( is_object( $held ) ? $hooked : array() as $class => $objects ) {
				if ( $held instanceof $class || is_subclass_of( $class, get_class( $held ) ) ) {
					$instances = array_merge( $instances, array_values( $objects ) );
				}
			}
			if ( 1 === count( $instances ) ) {
				return $instances[0];
			}
			$this->remove_callbacks_of( array_filter( $instances, fn( $instance ) => $instance !== $held ) );
			return $held;
		};

		$this->saved['wc_objects'] = array();
		foreach ( get_object_vars( $wc ) as $property => $value ) {
			if ( in_array( $property, array( 'cart', 'session', 'customer' ), true ) || ( ! is_object( $value ) && ! is_array( $value ) ) ) {
				continue;
			}
			$this->saved['wc_objects'][ $property ] = $value;
			$wc->$property                          = is_object( $value ) ? $pick( $value ) : array_map( $pick, $value );
		}
	}

	/**
	 * Removes every callback that is a method of one of some objects.
	 *
	 * @param object[] $objects Objects.
	 */
	private function remove_callbacks_of( array $objects ): void {
		global $wp_filter;
		foreach ( $wp_filter as $hook_name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && is_object( $function[0] ) && in_array( $function[0], $objects, true ) ) {
						$hook->remove_filter( $hook_name, $function, $priority );
					}
				}
			}
		}
	}

	/**
	 * Removes the callbacks the test environment registered on hooks the model knows, such as WC_Unit_Test_Case's mock
	 * session handler, so requests run with WordPress's and WooCommerce's callbacks alone.
	 */
	private function remove_test_callbacks(): void {
		global $wp_filter;
		$reader = new Model();
		$model  = $reader->get();
		$tests  = array_filter( array( trailingslashit( WC_ABSPATH ) . 'tests/', getenv( 'WP_TESTS_DIR' ) ? trailingslashit( (string) getenv( 'WP_TESTS_DIR' ) ) : '' ) );
		foreach ( $wp_filter as $hook_name => $hook ) {
			$hook_name = (string) $hook_name;
			$setting   = $reader->setting_of_hook( $hook_name );
			if ( null === $reader->hook_entry( $model, $hook_name ) && ( null === $setting || null === $reader->setting_entry( $model, $setting ) ) ) {
				continue;
			}
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$file = $this->definition_file( $callback['function'] );
					foreach ( $tests as $folder ) {
						if ( 0 === strpos( $file, $folder ) ) {
							$hook->remove_filter( $hook_name, $callback['function'], $priority );
						}
					}
				}
			}
		}
	}

	/**
	 * The file that defines a callback, or '' when it has none.
	 *
	 * @param mixed $callback Callback.
	 * @return string
	 */
	private function definition_file( $callback ): string {
		try {
			if ( is_string( $callback ) && false === strpos( $callback, '::' ) ) {
				return (string) ( new \ReflectionFunction( $callback ) )->getFileName();
			}
			if ( is_string( $callback ) ) {
				return (string) ( new \ReflectionMethod( $callback ) )->getFileName();
			}
			if ( $callback instanceof \Closure ) {
				return (string) ( new \ReflectionFunction( $callback ) )->getFileName();
			}
			if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
				return (string) ( new \ReflectionMethod( $callback[0], $callback[1] ) )->getFileName();
			}
		} catch ( \ReflectionException $error ) {
			return '';
		}
		return '';
	}

	/**
	 * Makes wc_get_container() return the services WooCommerce hooked while it loaded, as it does in production.
	 *
	 * The test bootstrap replaces WooCommerce's container with a TestingContainer after WooCommerce has loaded, so the
	 * container would otherwise create new instances of the services whose callbacks are hooked. For each class under
	 * WooCommerce's namespace that has exactly one hooked object, that object is set as the container's instance.
	 */
	private function restore_container_instances(): void {
		global $wp_filter;
		$container = $GLOBALS['wc_container'] ?? null;
		if ( ! $container instanceof \Automattic\WooCommerce\Testing\Tools\TestingContainer ) {
			return;
		}
		$objects = array();
		foreach ( $wp_filter as $hook ) {
			foreach ( $hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					$object   = is_array( $function ) && isset( $function[0] ) && is_object( $function[0] ) ? $function[0] : null;
					if ( $function instanceof \Closure ) {
						$object = ( new \ReflectionFunction( $function ) )->getClosureThis();
					}
					if ( $object ) {
						$objects[ get_class( $object ) ][ spl_object_id( $object ) ] = $object;
					}
				}
			}
		}
		$resolved       = ( function () {
			return $this->resolved_cache;
		} )->call( $container );
		$this->replaced = array();
		foreach ( $objects as $class => $instances ) {
			if ( 0 !== strpos( $class, 'Automattic\\WooCommerce\\' ) || 0 === strpos( $class, 'Automattic\\WooCommerce\\Blocks\\' ) || 0 === strpos( $class, 'Automattic\\WooCommerce\\StoreApi\\' ) ) {
				continue;
			}
			if ( count( $instances ) > 1 && isset( $resolved[ $class ] ) && in_array( $resolved[ $class ], $instances, true ) ) {
				// Tests that resolved the service again hooked a second instance, which production never creates.
				$this->remove_callbacks_of( array_values( array_filter( $instances, fn( $instance ) => $instance !== $resolved[ $class ] ) ) );
				continue;
			}
			if ( 1 === count( $instances ) ) {
				$container->replace( $class, reset( $instances ) );
				$this->replaced[] = $class;
			}
		}
	}

	/**
	 * Copies a set of WP_Hook objects, so changes to one do not reach the other.
	 *
	 * @param \WP_Hook[] $hooks Hooks by name.
	 * @return \WP_Hook[]
	 */
	private function clone_hooks( array $hooks ): array {
		$copy = array();
		foreach ( $hooks as $name => $hook ) {
			$copy[ $name ] = clone $hook;
		}
		return $copy;
	}
}
