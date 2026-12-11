<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

/**
 * Records every hook WordPress fires while Store API cart requests are served, with the route, the kind and the cart
 * of the request, and the WooCommerce functions that were running when each hook fired.
 */
class TraceRecorder {

	/**
	 * Functions whose calls the recorder notes as reached: those that fire a hook or read a setting.
	 *
	 * @var array<string, true>
	 */
	const CALLS = array(
		'apply_filters'            => true,
		'apply_filters_ref_array'  => true,
		'apply_filters_deprecated' => true,
		'do_action'                => true,
		'do_action_ref_array'      => true,
		'do_action_deprecated'     => true,
		'wc_do_deprecated_action'  => true,
		'get_option'               => true,
		'get_site_option'          => true,
		'get_network_option'       => true,
		'get_transient'            => true,
		'get_site_transient'       => true,
	);

	/**
	 * Hooks fired per context: context key => hook name => true.
	 *
	 * @var array
	 */
	public $hooks = array();

	/**
	 * Contexts: context key => array{route: string, kind: string|null, kinds: string[], cart: string}.
	 *
	 * For a batch envelope, the route is "batch" and kinds lists the kind of every change the batch carries.
	 *
	 * @var array
	 */
	public $contexts = array();

	/**
	 * WooCommerce functions running when hooks fired: function id => context key => true.
	 *
	 * @var array
	 */
	public $functions = array();

	/**
	 * Calls of hook and setting functions that ran in WooCommerce's files: "file:line:function" => true, by the line
	 * the call starts on.
	 *
	 * @var array
	 */
	public $reached = array();

	/**
	 * Traced requests: each with its label, cart, route, and in "ran" and "loaded", by index, where WordPress handed
	 * the request to its route's handler and where the cart loaded. The index is 0 for a request; for a batch, -1 is
	 * the batch request itself and each part has its own index from 0.
	 *
	 * @var array
	 */
	public $requests = array();

	/**
	 * Source scanner, to find the function that holds a line.
	 *
	 * @var SourceScanner
	 */
	private $scanner;

	/**
	 * Whether a file is WooCommerce's: path => bool.
	 *
	 * @var array
	 */
	private $woocommerce_files = array();

	/**
	 * The request being traced, or null between requests.
	 *
	 * @var array|null
	 */
	private $request = null;

	/**
	 * The key of the context hooks are attributed to now.
	 *
	 * @var string
	 */
	private $current = '';

	/**
	 * Index of the batch part being served, or -1 for the envelope.
	 *
	 * @var int
	 */
	private $part = -1;

	/**
	 * Constructor.
	 *
	 * @param SourceScanner $scanner Source scanner.
	 */
	public function __construct( SourceScanner $scanner ) {
		$this->scanner = $scanner;
	}

	/**
	 * Starts tracing a request.
	 *
	 * @param string      $cart  Name of the cart the request runs on.
	 * @param string      $label Label of the request, for messages.
	 * @param string      $route Route identifier, such as "cart/add-item" or "batch".
	 * @param string|null $kind  The kind of change, or null.
	 * @param array       $parts For a batch, each part's route and kind, in order.
	 */
	public function begin( string $cart, string $label, string $route, ?string $kind, array $parts = array() ): void {
		$this->request = array(
			'cart'   => $cart,
			'label'  => $label,
			'route'  => $route,
			'parts'  => $parts,
			'ran'    => array(),
			'loaded' => array(),
		);
		$this->part    = -1;
		$kinds         = 'batch' === $route ? array_values( array_unique( array_filter( array_column( $parts, 'kind' ) ) ) ) : array();
		$this->current = $this->context( $route, $kind, $kinds, $cart );
		add_action( 'all', array( $this, 'record' ) );
	}

	/**
	 * Stops tracing the request.
	 */
	public function end(): void {
		remove_action( 'all', array( $this, 'record' ) );
		if ( $this->request ) {
			$this->requests[] = $this->request;
		}
		$this->request = null;
	}

	/**
	 * Records a fired hook. Hooked to WordPress's "all" hook.
	 *
	 * @param mixed ...$args The hook name and the hook's arguments.
	 */
	public function record( ...$args ): void {
		if ( ! $this->request ) {
			return;
		}
		$hook = (string) $args[0];
		if ( 0 === strpos( $hook, 'rest_' ) ) {
			$this->follow_batch( $hook, $args );
		}
		$this->hooks[ $this->current ][ $hook ] = true;
		$part                                   = 'batch' === $this->request['route'] ? $this->part : 0;
		if ( 'rest_dispatch_request' === $hook ) {
			$this->request['ran'][ $part ] = true;
		}
		if ( 'woocommerce_load_cart_from_session' === $hook ) {
			$this->request['loaded'][ $part ] = true;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- The trace records the running functions.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			if ( ! isset( $frame['file'], $frame['line'] ) ) {
				continue;
			}
			$file = $frame['file'];
			if ( ! isset( $this->woocommerce_files[ $file ] ) ) {
				$this->woocommerce_files[ $file ] = $this->scanner->is_woocommerce_file( $file );
			}
			if ( ! $this->woocommerce_files[ $file ] ) {
				continue;
			}
			// A method of the same name, such as a settings API object's get_option(), is not the function.
			if ( isset( self::CALLS[ $frame['function'] ] ) && ! isset( $frame['class'] ) ) {
				$this->reach( $file, (int) $frame['line'], $frame['function'] );
			}
			$function = $this->scanner->function_at( $file, (int) $frame['line'] );
			if ( '' !== $function ) {
				$this->functions[ $function ][ $this->current ] = true;
			}
		}
	}

	/**
	 * Notes a hook call or setting read as reached, by its line and the function called, from the line a backtrace
	 * gives for it. A line that could belong to several calls to that function notes none, so they stay with the
	 * static check.
	 *
	 * @param string $file   File.
	 * @param int    $line   Line the backtrace gives.
	 * @param string $callee Name of the called function.
	 */
	public function reach( string $file, int $line, string $callee ): void {
		$call = $this->scanner->call_line( $file, $line, $callee );
		if ( null !== $call ) {
			$this->reached[ $file . ':' . $call . ':' . strtolower( $callee ) ] = true;
		}
	}

	/**
	 * Inside a batch, attributes hooks to the part being served: each part starts with its own rest_pre_dispatch, and
	 * REST hooks that carry the batch request return to the envelope.
	 *
	 * @param string $hook Hook name.
	 * @param array  $args The hook name and its arguments.
	 */
	private function follow_batch( string $hook, array $args ): void {
		if ( 'batch' !== $this->request['route'] ) {
			return;
		}
		$rest_request = null;
		foreach ( $args as $arg ) {
			if ( $arg instanceof \WP_REST_Request ) {
				$rest_request = $arg;
				break;
			}
		}
		if ( ! $rest_request ) {
			return;
		}
		if ( '/wc/store/v1/batch' === untrailingslashit( $rest_request->get_route() ) ) {
			$this->part    = -1;
			$kinds         = array_values( array_unique( array_filter( array_column( $this->request['parts'], 'kind' ) ) ) );
			$this->current = $this->context( 'batch', null, $kinds, $this->request['cart'] );
			return;
		}
		if ( 'rest_pre_dispatch' === $hook ) {
			++$this->part;
		}
		$part          = $this->request['parts'][ max( 0, $this->part ) ] ?? array(
			'route' => Routes::identify( $rest_request->get_route() ),
			'kind'  => null,
		);
		$this->current = $this->context( $part['route'], $part['kind'], array(), $this->request['cart'] );
	}

	/**
	 * Registers a context and returns its key.
	 *
	 * @param string      $route Route identifier.
	 * @param string|null $kind  Kind, or null.
	 * @param string[]    $kinds For a batch envelope, the kinds it carries.
	 * @param string      $cart  Cart name.
	 * @return string
	 */
	private function context( string $route, ?string $kind, array $kinds, string $cart ): string {
		$key = $route . '|' . (string) $kind . '|' . implode( ',', $kinds ) . '|' . $cart;
		if ( ! isset( $this->contexts[ $key ] ) ) {
			$this->contexts[ $key ] = array(
				'route' => $route,
				'kind'  => $kind,
				'kinds' => $kinds,
				'cart'  => $cart,
			);
		}
		return $key;
	}
}
