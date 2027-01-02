<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability;

use Automattic\WooCommerce\Internal\StoreApi\Predictability\Model;
use Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema;
use Automattic\WooCommerce\StoreApi\StoreApi;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\Checks;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\SourceScanner;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\TracedRun;

/**
 * The checks that keep the model of the cart line values complete. They fail when the cart code comes to depend on
 * something the model does not know. The traced carts are served once, in a process of their own, and the checks that
 * read them depend on that test. The line values the routes return are checked against the client cart line logic by
 * CartLineLogicParity, which also keeps the model's formulas table equal to what that logic computes.
 */
class ModelChecksTest extends \WC_Unit_Test_Case {

	/**
	 * @testdox The traced carts are served in a process of their own; no traced request ends in a server error, and only a request marked to fail fails.
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return array The run, exported for the checks that read it.
	 */
	public function test_serves_the_traced_carts(): array {
		$run    = TracedRun::serve( $this );
		$errors = array();
		foreach ( $run->exchanges as $exchange ) {
			$statuses = array_merge( array( $exchange['response']['status'] ), array_column( $exchange['response']['body']['responses'] ?? array(), 'status' ) );
			if ( max( $statuses ) >= 500 || ( max( $statuses ) >= 400 && ! $exchange['fails'] ) ) {
				$errors[] = sprintf( '%s / %s: %s', $exchange['cart'], $exchange['label'], wp_json_encode( $exchange['response']['body'] ) );
			}
		}

		$this->assertSame( array(), $errors, implode( "\n", $errors ) );
		return $run->export();
	}

	/**
	 * @testdox The traced carts request every cart route the Store API registers, with a method of each of its handlers.
	 * @depends test_serves_the_traced_carts
	 *
	 * @param array $traced The traced run.
	 */
	public function test_route_check( array $traced ): void {
		$run      = TracedRun::import( $traced );
		$messages = $this->checks()->routes( $run->routes, $run->exchanges );

		$this->assertNotEmpty( $run->routes, 'The Store API registered its cart routes.' );
		$this->assertSame( array(), $messages, Checks::report( 'route check', $messages ) );
	}

	/**
	 * @testdox Every hook and setting the Store API cart routes run over the traced carts is in the model.
	 * @depends test_serves_the_traced_carts
	 *
	 * @param array $traced The traced run.
	 */
	public function test_trace_check( array $traced ): void {
		$messages = $this->checks()->trace( TracedRun::import( $traced )->recorder );

		$this->assertSame( array(), $messages, Checks::report( 'trace check', $messages ) );
	}

	/**
	 * @testdox Every hook, setting and pluggable function written in the WooCommerce code the cart routes run is in the model.
	 * @depends test_serves_the_traced_carts
	 *
	 * @param array $traced The traced run.
	 */
	public function test_static_check( array $traced ): void {
		$run       = TracedRun::import( $traced );
		$pluggable = $run->scanner->pluggable_functions( $run->scanner->php_files( array( 'includes', 'src' ) ) );
		$messages  = ( new Checks( ( new Model() )->get(), $run->scanner ) )->source( $run->recorder, $pluggable );

		$this->assertSame( array(), $messages, Checks::report( 'static check', $messages ) );
	}

	/**
	 * @testdox Every WooCommerce callback on a hook the model knows is in the model, and every WooCommerce or WordPress callback on one that can change a line value is reviewed.
	 * @depends test_serves_the_traced_carts
	 *
	 * @param array $traced The traced run.
	 */
	public function test_callback_check( array $traced ): void {
		$messages = array_values( TracedRun::import( $traced )->callback_findings );

		$this->assertSame( array(), $messages, Checks::report( 'callback check', $messages ) );
	}

	/**
	 * @testdox Every cart and cart-item registration in the Store API extension registry is in the model.
	 */
	public function test_registry_check(): void {
		$messages = $this->checks()->registry( $this->registrations() );

		$this->assertSame( array(), $messages, Checks::report( 'registry check', $messages ) );
	}

	/**
	 * @testdox Every deprecated name WooCommerce runs in place of a hook the model knows is in the model.
	 */
	public function test_deprecated_names_check(): void {
		$messages = $this->checks()->deprecated( $this->deprecated_maps() );

		$this->assertSame( array(), $messages, Checks::report( 'deprecated-names check', $messages ) );
	}

	/**
	 * @testdox The model lists exactly the product classes WooCommerce declares.
	 */
	public function test_product_class_check(): void {
		$scanner  = new SourceScanner();
		$messages = $this->checks()->product_classes( $scanner->class_parents( $scanner->php_files( array( 'includes', 'src' ) ) ) );

		$this->assertSame( array(), $messages, Checks::report( 'product-class check', $messages ) );
	}

	/**
	 * @testdox Every model entry names only values, kinds, routes, placeholders and identity forms the model defines.
	 */
	public function test_model_check(): void {
		$messages = $this->checks()->model();

		$this->assertSame( array(), $messages, Checks::report( 'model check', $messages ) );
	}

	/**
	 * The checks over the model as it is.
	 *
	 * @return Checks
	 */
	private function checks(): Checks {
		return new Checks( ( new Model() )->get(), new SourceScanner() );
	}

	/**
	 * The registrations the Store API's extension registry holds.
	 *
	 * @return array
	 */
	private function registrations(): array {
		$extend = StoreApi::container()->get( ExtendSchema::class );
		return ( function () {
			return $this->extend_data;
		} )->call( $extend );
	}

	/**
	 * The maps of WooCommerce's deprecated-hook handlers, by handler.
	 *
	 * @return array
	 */
	private function deprecated_maps(): array {
		$maps = array();
		foreach ( WC()->deprecated_hook_handlers as $type => $handler ) {
			$maps[ get_class( $handler ) ] = ( function () {
				return $this->deprecated_hooks;
			} )->call( $handler );
		}
		return $maps;
	}
}
