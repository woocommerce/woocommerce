<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

use Automattic\WooCommerce\Internal\StoreApi\Predictability\Model;
use Automattic\WooCommerce\StoreApi\Utilities\QuantityLimits;
use PHPUnit\Framework\TestCase;

/**
 * Serves the traced carts and keeps what the checks read: the trace, the callback check's findings at the end of each
 * request, the exchanges, the data of the store's products, and the cart routes the Store API registers.
 *
 * It serves them only in a test that runs in a PHP process of its own, so function statics, caches and callbacks
 * that other tests left behind do not reach the trace. That test exports the run, and the checks import it.
 */
class TracedRun {

	/**
	 * Recorder holding the trace.
	 *
	 * @var TraceRecorder
	 */
	public $recorder;

	/**
	 * Source scanner.
	 *
	 * @var SourceScanner
	 */
	public $scanner;

	/**
	 * The callback check's findings at the end of each request, merged.
	 *
	 * @var array<string, string>
	 */
	public $callback_findings = array();

	/**
	 * Each traced request, with the cart before it and its response, as TracedCarts records them.
	 *
	 * @var array
	 */
	public $exchanges = array();

	/**
	 * The data a client has of each product of the store, by product ID, as the Store API's product data gives it: its
	 * add-to-cart limits, the product it belongs to, for a variation its attributes ("" for any value), and for a
	 * variable product the attributes its variations use (the key a variation's attributes use, the label, the name, and
	 * whether it is a taxonomy) and the variations a shopper can choose, in order.
	 *
	 * @var array<int, array{add_to_cart: array{minimum: int|float, maximum: int|float, multiple_of: int|float}, parent: int, attributes: array<string, string>, variation_attributes: array<int, array{key: string, label: string, name: string, taxonomy: bool}>, variations: int[]}>
	 */
	public $products = array();

	/**
	 * The Store API's cart routes and the batch route that any traced request's REST server held, each with the methods
	 * of each of its handlers: route identifier => list of methods per handler, such as
	 * array( array( 'GET' ), array( 'POST', 'PUT', 'PATCH' ) ).
	 *
	 * @var array<string, string[][]>
	 */
	public $routes = array();

	/**
	 * Serves the traced carts in the test's process.
	 *
	 * The run creates its store in the current test's transaction, which the test framework rolls back afterwards.
	 *
	 * @param TestCase $test The test that serves them. It must run in a process of its own: annotate it with
	 *                       "@runInSeparateProcess" and "@preserveGlobalState disabled".
	 * @return TracedRun
	 * @throws \LogicException When the test does not run in a process of its own.
	 */
	public static function serve( TestCase $test ): TracedRun {
		if ( ! $test->isInIsolation() ) {
			throw new \LogicException( sprintf( '%s serves the traced carts, which run only in a process of its own. Annotate it with @runInSeparateProcess and @preserveGlobalState disabled.', esc_html( $test->getName() ) ) );
		}
		// PHPUnit sends a failure back from the process serialized, stack trace included. Without arguments, the
		// trace leaves out the test case, whose saved block types hold closures that cannot be serialized.
		ini_set( 'zend.exception_ignore_args', '1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Only in the test's own process.

		$run           = new self();
		$run->scanner  = new SourceScanner();
		$run->recorder = new TraceRecorder( $run->scanner );
		$carts         = new TracedCarts();
		$carts->create_store();
		// Pretty permalinks, as stores use. WordPress built its permalink structures at bootstrap, before this.
		update_option( 'permalink_structure', '/%postname%/' );
		$GLOBALS['wp_rewrite']->init();
		foreach ( get_post_types( array(), 'objects' ) as $post_type ) {
			$post_type->add_rewrite_rules();
		}
		$run->products = $run->product_data( $carts->products );
		$checks        = new Checks( ( new Model() )->get(), $run->scanner );
		$harness       = new RequestHarness( $run->recorder, true );
		$harness->begin();
		try {
			$carts->run(
				$harness,
				function ( string $cart, string $label ) use ( $run, $checks ) {
					$run->callback_findings += $checks->callbacks( sprintf( 'the request "%s" for the cart "%s" ended', $label, $cart ) );
					// Each request registers the routes again, so a route that only some carts register is kept too.
					foreach ( $run->cart_routes( $GLOBALS['wp_rest_server'] ) as $route => $handlers ) {
						foreach ( $handlers as $methods ) {
							$run->routes[ $route ][ implode( ' ', $methods ) ] = $methods;
						}
					}
				}
			);
		} finally {
			$harness->end();
		}
		$run->routes    = array_map( 'array_values', $run->routes );
		$run->exchanges = $carts->exchanges;
		return $run;
	}

	/**
	 * The run as plain data, which PHPUnit can hand from the test that served it to the tests that depend on it.
	 *
	 * @return array
	 */
	public function export(): array {
		return array(
			'trace'             => array(
				'hooks'     => $this->recorder->hooks,
				'contexts'  => $this->recorder->contexts,
				'functions' => $this->recorder->functions,
				'reached'   => $this->recorder->reached,
				'requests'  => $this->recorder->requests,
			),
			'callback_findings' => $this->callback_findings,
			'exchanges'         => $this->exchanges,
			'products'          => $this->products,
			'routes'            => $this->routes,
		);
	}

	/**
	 * A run from the data export() returned.
	 *
	 * @param array $data Exported run.
	 * @return TracedRun
	 */
	public static function import( array $data ): TracedRun {
		$run           = new self();
		$run->scanner  = new SourceScanner();
		$run->recorder = new TraceRecorder( $run->scanner );
		foreach ( $data['trace'] as $property => $value ) {
			$run->recorder->$property = $value;
		}
		$run->callback_findings = $data['callback_findings'];
		$run->exchanges         = $data['exchanges'];
		$run->products          = $data['products'];
		$run->routes            = $data['routes'];
		return $run;
	}

	/**
	 * The data a client has of each product and variation, as the Store API's product responses give it: the
	 * add-to-cart limits come from the same QuantityLimits the product schema reads.
	 *
	 * @param \WC_Product[] $products The store's products.
	 * @return array
	 */
	private function product_data( array $products ): array {
		$limits = new QuantityLimits();
		$data   = array();
		foreach ( $products as $product ) {
			foreach ( array_merge( array( $product->get_id() ), $product->get_children() ) as $id ) {
				$item                 = wc_get_product( $id );
				$variation_attributes = array();
				foreach ( $item instanceof \WC_Product_Variation ? array() : $item->get_attributes() as $attribute ) {
					if ( $attribute instanceof \WC_Product_Attribute && $attribute->get_variation() ) {
						$variation_attributes[] = array(
							'key'      => sanitize_title( $attribute->get_name() ),
							'label'    => wc_attribute_label( $attribute->get_name() ),
							'name'     => $attribute->get_name(),
							'taxonomy' => $attribute->is_taxonomy(),
						);
					}
				}
				$data[ $id ] = array(
					'add_to_cart'          => $limits->get_add_to_cart_limits( $item ),
					'parent'               => $item->get_parent_id(),
					'attributes'           => $item instanceof \WC_Product_Variation ? $item->get_variation_attributes( false ) : array(),
					'variation_attributes' => $variation_attributes,
					'variations'           => $item instanceof \WC_Product_Variable ? array_map( 'intval', $item->get_visible_children() ) : array(),
				);
			}
		}
		return $data;
	}

	/**
	 * The cart routes and the batch route a REST server holds, with the methods of each handler.
	 *
	 * @param \WP_REST_Server $server REST server.
	 * @return array<string, string[][]> Route identifier, such as "cart/items/{key}" => methods per handler.
	 */
	private function cart_routes( \WP_REST_Server $server ): array {
		$routes = array();
		foreach ( $server->get_routes( 'wc/store/v1' ) as $pattern => $handlers ) {
			$route = trim( (string) preg_replace( array( '#^/wc/store/v1#', '#\(\?P<(\w+)>[^/]*\)#' ), array( '', '{$1}' ), $pattern ), '/' );
			if ( 'batch' !== $route && 0 !== strpos( $route . '/', 'cart/' ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				$routes[ $route ][] = array_keys( $handler['methods'] ?? array() );
			}
		}
		return $routes;
	}
}
