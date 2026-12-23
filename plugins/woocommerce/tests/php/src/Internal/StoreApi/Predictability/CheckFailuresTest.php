<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability;

use Automattic\WooCommerce\Internal\StoreApi\Predictability\Model;
use Automattic\WooCommerce\Testing\Tools\CodeHacking\CodeHacker;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\BuiltNames;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\Checks;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\ImportedProduct;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\Products\BaseProduct;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\RequestHarness;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\RequiredIdProduct;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\SourceScanner;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\TraceRecorder;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\TracedCarts;

/**
 * Each check fails on each kind of unknown it covers, and its message says what is unknown, where it was seen, and
 * the change to the model that makes it pass. Once the model holds the entry the message proposes, the check no
 * longer names it.
 */
class CheckFailuresTest extends \WC_Unit_Test_Case {

	/**
	 * @testdox The trace check fails on a filter added to code an update runs, naming the filter, the route, the kind and the cart.
	 */
	public function test_trace_check_names_a_new_filter_in_an_update(): void {
		$recorder = $this->trace(
			function () {
				add_action(
					'woocommerce_cart_item_set_quantity',
					function () {
						apply_filters( 'woocommerce_traced_new_filter', 1 );
					}
				);
			},
			array( 'add', 'update' )
		);

		$message = $this->message_about( $this->checks()->trace( $recorder ), 'Hook "woocommerce_traced_new_filter"' );

		$this->assertStringContainsString( 'cart/update-item (update) for the cart "probe"', $message );
		$this->assertTellsHowToFix( $message, "'woocommerce_traced_new_filter' => array( 'in' => array( 'update' ) )" );
		$this->assertPassesWithTheProposedEntry( 'hooks', 'woocommerce_traced_new_filter', $message, fn( $model ) => $this->checks( $model )->trace( $recorder ) );
	}

	/**
	 * @testdox The trace check fails on a setting an add comes to read, naming the setting, the route and the kind.
	 */
	public function test_trace_check_names_a_new_setting_read_in_an_add(): void {
		$recorder = $this->trace(
			function () {
				add_action(
					'woocommerce_add_to_cart',
					function () {
						get_option( 'woocommerce_traced_new_setting' );
					}
				);
			},
			array( 'add' )
		);

		$message = $this->message_about( $this->checks()->trace( $recorder ), 'Setting "woocommerce_traced_new_setting"' );

		$this->assertStringContainsString( 'cart/add-item (add_new)', $message );
		$this->assertTellsHowToFix( $message, "'woocommerce_traced_new_setting' => array( 'in' => array( 'add_new' ) )" );
		$this->assertPassesWithTheProposedEntry( 'settings', 'woocommerce_traced_new_setting', $message, fn( $model ) => $this->checks( $model )->trace( $recorder ) );
	}

	/**
	 * @testdox The trace check fails on a filter added to code only applying a coupon runs, naming the filter and the route.
	 */
	public function test_trace_check_names_a_new_filter_in_another_cart_route(): void {
		$recorder = $this->trace(
			function () {
				add_action(
					'woocommerce_applied_coupon',
					function () {
						apply_filters( 'woocommerce_traced_coupon_filter', 1 );
					}
				);
			},
			array( 'add', 'coupon' )
		);

		$message = $this->message_about( $this->checks()->trace( $recorder ), 'Hook "woocommerce_traced_coupon_filter"' );

		$this->assertStringContainsString( 'fired in cart/apply-coupon for the cart "probe"', $message );
		$this->assertTellsHowToFix( $message, "'woocommerce_traced_coupon_filter' => array( 'in' => array( 'cart/apply-coupon' ) )" );
		$this->assertPassesWithTheProposedEntry( 'hooks', 'woocommerce_traced_coupon_filter', $message, fn( $model ) => $this->checks( $model )->trace( $recorder ) );
	}

	/**
	 * @testdox The trace check fails when a hook the model knows only in update also fires in add_new, naming the hook and add_new.
	 */
	public function test_trace_check_names_a_hook_that_fires_in_another_kind(): void {
		$model = ( new Model() )->get();
		$model['hooks']['woocommerce_add_cart_item']['in'] = array( 'update' );
		$recorder = $this->trace( null, array( 'add' ) );

		$message = $this->message_about( $this->checks( $model )->trace( $recorder ), 'Hook "woocommerce_add_cart_item"' );

		$this->assertStringContainsString( 'cart/add-item (add_new)', $message );
		$this->assertPassesWithTheProposedEntry( 'hooks', 'woocommerce_add_cart_item', $message, fn( $proposed ) => $this->checks( $proposed )->trace( $recorder ), $model );
	}

	/**
	 * @testdox The trace check fails on a hook that fires in only one of the traced carts, naming the hook and that cart.
	 */
	public function test_trace_check_names_a_hook_that_fires_in_one_cart(): void {
		$model = ( new Model() )->get();
		unset( $model['hooks']['woocommerce_remove_cart_item_from_session'] );
		$recorder = $this->trace_carts( array( 'guest, taxes off', 'guest, a line whose product is unpublished' ) );

		$message = $this->message_about( $this->checks( $model )->trace( $recorder ), 'Hook "woocommerce_remove_cart_item_from_session"' );

		$this->assertStringContainsString( 'cart/update-item (update) for the cart "guest, a line whose product is unpublished"', $message );
		$this->assertTellsHowToFix( $message, "'woocommerce_remove_cart_item_from_session' => array( 'in' => array( 'update' ) )" );
		$this->assertPassesWithTheProposedEntry( 'hooks', 'woocommerce_remove_cart_item_from_session', $message, fn( $proposed ) => $this->checks( $proposed )->trace( $recorder ), $model );
	}

	/**
	 * @testdox The trace check fails when a traced request ran its route without loading the cart from storage.
	 */
	public function test_trace_check_fails_when_a_request_did_not_load_the_cart(): void {
		$recorder           = new TraceRecorder( new SourceScanner() );
		$recorder->requests = array(
			array(
				'cart'   => 'probe',
				'label'  => 'read the cart',
				'route'  => 'cart',
				'parts'  => array(),
				'ran'    => array( true ),
				'loaded' => array(),
			),
		);

		$message = $this->message_about( $this->checks()->trace( $recorder ), 'The request "read the cart"' );

		$this->assertStringContainsString( 'without loading the cart from storage', $message );
		$this->assertStringContainsString( 'RequestHarness.php', $message );
	}

	/**
	 * @testdox The route check fails on a cart route the Store API registers and no traced cart requests up to its operation, naming the route, its methods and where to add a request; a request WordPress rejects before the route's handler, or the Store API for its nonce, does not count.
	 */
	public function test_route_check_names_a_route_no_traced_cart_requests(): void {
		$registered = array(
			'cart'                      => array( array( 'GET' ) ),
			'cart/new-action'           => array( array( 'POST', 'PUT', 'PATCH' ) ),
			'cart/select-shipping-rate' => array( array( 'POST' ) ),
		);
		$exchanges  = array(
			array(
				'method'   => 'GET',
				'path'     => '/cart',
				'body'     => null,
				'response' => array(
					'dispatched' => array( true ),
					'body'       => array( 'items' => array() ),
				),
			),
			array(
				'method'   => 'POST',
				'path'     => '/cart/select-shipping-rate',
				'body'     => array( 'package_id' => 'not a number' ),
				'response' => array(
					'dispatched' => array(),
					'body'       => array( 'code' => 'rest_invalid_param' ),
				),
			),
			array(
				'method'   => 'POST',
				'path'     => '/batch',
				'body'     => array(
					'requests' => array(
						array(
							'method' => 'POST',
							'path'   => '/wc/store/v1/cart/select-shipping-rate',
						),
					),
				),
				'response' => array(
					'dispatched' => array( true ),
					'body'       => array(
						'responses' => array(
							array( 'body' => array( 'code' => 'woocommerce_rest_missing_nonce' ) ),
						),
					),
				),
			),
		);

		$messages = $this->checks()->routes( $registered, $exchanges );

		$this->assertCount( 2, $messages );
		$this->message_about( $messages, '"cart/select-shipping-rate" for POST' );
		$message = $this->message_about( $messages, '"cart/new-action" for POST or PUT or PATCH' );
		$this->assertStringContainsString( 'Harness/TracedCarts.php', $message );
		$this->assertStringContainsString( 'Routes::PATTERNS', $message );
		$this->assertStringContainsString( Checks::MODEL_FILE, $message );
	}

	/**
	 * @testdox The route check counts a batch part only when WordPress hands it to its route's handler, not when it dispatches the batch: a first part WordPress rejects does not count, and a later part that fails in its operation does.
	 */
	public function test_route_check_counts_a_batch_part_only_when_its_handler_runs(): void {
		$recorder = new TraceRecorder( new SourceScanner() );
		$harness  = new RequestHarness( $recorder );
		$harness->begin();
		try {
			$harness->new_client( 'cookie', 0, 'probe' );
			$harness->request( 'GET', '/cart' );
			$body     = array(
				'requests' => array(
					array(
						'method' => 'POST',
						'path'   => '/wc/store/v1/cart/select-shipping-rate',
						'body'   => array( 'package_id' => 0 ),
					),
					array(
						'method' => 'POST',
						'path'   => '/wc/store/v1/cart/apply-coupon',
						'body'   => array( 'code' => 'nope' ),
					),
				),
			);
			$response = $harness->request( 'POST', '/batch', $body, array( 'parts' => array( null, null ) ) );
		} finally {
			$harness->end();
		}
		$registered = array(
			'batch'                     => array( array( 'POST' ) ),
			'cart/apply-coupon'         => array( array( 'POST' ) ),
			'cart/select-shipping-rate' => array( array( 'POST' ) ),
		);
		$exchange   = array(
			'method'   => 'POST',
			'path'     => '/batch',
			'body'     => $body,
			'response' => $response,
		);

		$messages = $this->checks()->routes( $registered, array( $exchange ) );

		$this->assertSame( 'rest_missing_callback_param', $response['body']['responses'][0]['body']['code'] ?? null, 'WordPress rejects the first part before its handler.' );
		$this->assertSame( 'woocommerce_rest_cart_coupon_error', $response['body']['responses'][1]['body']['code'] ?? null, 'The second part fails in its operation.' );
		$this->assertCount( 1, $messages, implode( "\n", $messages ) );
		$this->message_about( $messages, '"cart/select-shipping-rate" for POST' );
	}

	/**
	 * @testdox The static check fails on a filter on a branch no traced cart takes, naming the filter, the function and where it ran.
	 */
	public function test_static_check_names_a_hook_on_a_branch_no_traced_cart_takes(): void {
		$model = ( new Model() )->get();
		unset( $model['hooks']['woocommerce_before_cart_item_quantity_zero'] );
		$recorder  = $this->trace( null, array( 'add', 'update' ) );
		$pluggable = $this->pluggable();

		$message = $this->message_about( $this->checks( $model )->source( $recorder, $pluggable ), 'Hook "woocommerce_before_cart_item_quantity_zero"' );

		$this->assertStringContainsString( 'WC_Cart::set_quantity() at includes/class-wc-cart.php:', $message );
		$this->assertStringContainsString( 'cart/update-item (update)', $message );
		$this->assertTellsHowToFix( $message, "'woocommerce_before_cart_item_quantity_zero' => array( 'in' => array(" );
		$this->assertPassesWithTheProposedEntry( 'hooks', 'woocommerce_before_cart_item_quantity_zero', $message, fn( $proposed ) => $this->checks( $proposed )->source( $recorder, $pluggable ), $model );
	}

	/**
	 * @testdox The static check reads a name held in a class constant, read through self:: or a fully qualified class name, and a name built at run time through a built-name entry for its function and expression, whose names the model must know and, where the name has literal parts, must be families that fit them; a known family alone covers no call.
	 */
	public function test_static_check_reads_names_built_at_run_time(): void {
		$scanner  = new SourceScanner();
		$method   = new \ReflectionMethod( BuiltNames::class, 'read' );
		$function = $scanner->function_at( (string) $method->getFileName(), $method->getStartLine() + 1 );
		$recorder = new TraceRecorder( $scanner );

		$recorder->contexts['probe']      = array(
			'cart'  => 'probe',
			'route' => 'cart/update-item',
			'kind'  => 'update',
			'kinds' => array(),
		);
		$recorder->functions[ $function ] = array( 'probe' => true );

		$messages = $this->checks()->source( $recorder, array() );

		$this->assertStringContainsString( 'cart/update-item (update)', $this->message_about( $messages, 'Setting "woocommerce_traced_constant_setting"' ) );
		$this->assertStringContainsString( 'cart/update-item (update)', $this->message_about( $messages, 'Setting "woocommerce_traced_qualified_setting"' ) );
		$this->assertStringContainsString( "BuiltNames::read', 'expression' => '\\'woocommerce_traced_\\' . \$type . \\'_setting\\'', 'names' => array( '<name or family>' ) ),", $this->message_about( $messages, 'named like "woocommerce_traced_*_setting"' ) );
		$this->assertStringContainsString( "'<name or family>' => array( 'in' => array( 'update' ) )", $this->message_about( $messages, 'named like "woocommerce_traced_*_filter"' ) );
		$this->assertStringContainsString( "BuiltNames::read', 'expression' => '\$type', 'names' => array( '<name or family>' ) ),", $this->message_about( $messages, 'A setting built by the expression "$type", which has no literal part' ) );
		$this->assertCount( 5, $messages );

		$model = ( new Model() )->get();
		$model['settings']['woocommerce_traced_{id}_setting'] = array();

		$this->message_about( $this->checks( $model )->source( $recorder, array() ), 'named like "woocommerce_traced_*_setting"' );

		$model = ( new Model() )->get();
		$model['settings']['woocommerce_traced_{field_type}_setting'] = array();
		$model['hooks']['woocommerce_traced_{field_type}_filter']     = array( 'values' => array() );
		$model['built_names'][]                                       = array(
			'function'   => BuiltNames::class . '::read',
			'expression' => "'woocommerce_traced_' . \$type . '_setting'",
			'names'      => array( 'woocommerce_traced_{field_type}_setting' ),
		);
		$model['built_names'][]                                       = array(
			'function'   => BuiltNames::class . '::read',
			'expression' => '"woocommerce_traced_{$type}_filter"',
			'names'      => array( 'woocommerce_traced_{field_type}_filter' ),
		);
		$model['built_names'][]                                       = array(
			'function'   => BuiltNames::class . '::read',
			'expression' => '$type',
			'names'      => array( 'woocommerce_traced_unknown' ),
		);

		$messages = $this->checks( $model )->source( $recorder, array() );

		$this->assertStringContainsString( 'cart/update-item (update)', $this->message_about( $messages, 'Setting "woocommerce_traced_unknown"' ) );
		$this->assertCount( 1, $messages, 'Entries whose families fit and are known, even one that can change every value, cover their calls, and the family covers the constant settings it fits.' );

		$model['settings']['woocommerce_traced_unknown']                     = array( 'values' => array() );
		$model['settings']['woocommerce_traced_red_setting']                 = array( 'values' => array() );
		$model['built_names'][ count( $model['built_names'] ) - 3 ]['names'] = array( 'woocommerce_traced_red_setting' );

		$messages = $this->checks( $model )->source( $recorder, array() );

		$this->message_about( $messages, 'lists "woocommerce_traced_red_setting", which does not fit "woocommerce_traced_*_setting"' );
		$this->assertCount( 1, $messages, 'A single name covers one name only.' );
	}

	/**
	 * @testdox The static check reads quoted names as PHP does: single quotes keep a backslash, double quotes decode their escapes, around a run-time part too, so only a family that fits the decoded literal parts covers the call; a name with an escape the check does not read needs a built-name entry, and names that differ only in the spaces inside quotes stay apart.
	 */
	public function test_static_check_reads_quoted_names_as_php_does(): void {
		$scanner  = new SourceScanner();
		$method   = new \ReflectionMethod( BuiltNames::class, 'quoted' );
		$recorder = new TraceRecorder( $scanner );

		$recorder->contexts['probe'] = array(
			'cart'  => 'probe',
			'route' => 'cart/update-item',
			'kind'  => 'update',
			'kinds' => array(),
		);
		$recorder->functions[ $scanner->function_at( (string) $method->getFileName(), $method->getStartLine() + 1 ) ] = array( 'probe' => true );

		$messages = $this->checks()->source( $recorder, array() );

		$this->message_about( $messages, 'Setting "woocommerce_traced\kept_setting"' );
		$this->message_about( $messages, 'Setting "woocommerce_traced_escaped_setting"' );
		$this->message_about( $messages, 'Setting "woocommerce_traced_upper_setting"' );
		$this->message_about( $messages, 'named like "woocommerce_traced\limit_*_enabled"' );
		$this->message_about( $messages, 'A setting built by the expression ""woocommerce_traced\u{5F}unicode_setting"", which has no literal part' );
		$this->message_about( $messages, 'named like "woocommerce_traced  *"' );
		$this->message_about( $messages, 'named like "woocommerce_traced *"' );
		$this->assertCount( 7, $messages, implode( "\n", $messages ) );

		foreach ( array(
			'woocommerce_traced\limit_{field_type}_enabled' => true,
			'{field_type}_enabled' => false,
		) as $family => $fits ) {
			$model                        = ( new Model() )->get();
			$model['settings'][ $family ] = array( 'values' => array() );
			$model['built_names'][]       = array(
				'function'   => BuiltNames::class . '::quoted',
				'expression' => '"woocommerce_traced\\\\limit_{$type}_enabled"',
				'names'      => array( $family ),
			);
			$about_the_call               = 'woocommerce_traced\\\\limit_{$type}_enabled';

			$messages = $this->checks( $model )->source( $recorder, array() );

			if ( $fits ) {
				$this->assertNoMessageAbout( $messages, $about_the_call );
			} else {
				$this->assertStringContainsString( 'which does not fit "woocommerce_traced\limit_*_enabled"', $this->message_about( $messages, 'lists "{field_type}_enabled"' ) );
			}
		}
	}

	/**
	 * @testdox On PHP 8.1 and earlier, the trace maps a line inside a call written over several lines to the call's first line when only that call holds it, and to none when a call nested in its arguments holds it too.
	 */
	public function test_a_line_inside_a_call_maps_to_the_only_call_holding_it(): void {
		$scanner = new SourceScanner();
		$spread  = new \ReflectionMethod( BuiltNames::class, 'spread' );
		$nested  = new \ReflectionMethod( BuiltNames::class, 'nested' );
		$file    = (string) $spread->getFileName();
		$call    = $spread->getStartLine() + 1;

		foreach ( range( $call, $spread->getEndLine() - 1 ) as $line ) {
			$this->assertSame( $call, $scanner->only_call_holding( $file, $line, 'apply_filters' ), "Line $line." );
		}
		$this->assertSame( $spread->getStartLine(), $scanner->only_call_holding( $file, $spread->getStartLine(), 'apply_filters' ), 'A line outside every call stays as it is.' );
		$this->assertSame( $nested->getStartLine() + 1, $scanner->only_call_holding( $file, $nested->getStartLine() + 2, 'get_option' ), 'Only the outer call holds its first argument.' );
		$this->assertNull( $scanner->only_call_holding( $file, $nested->getStartLine() + 5, 'get_option' ), 'The inner call holds the line too, and may not have run.' );
	}

	/**
	 * Calls the trace notes as reached from a backtrace line of get_option() that does not tell which of several
	 * setting reads ran.
	 *
	 * @return array[] Fixture method, the backtrace line's offset from the method's first line, and the start of the diagnostic for the read that may not have run.
	 */
	public function ambiguous_reached_lines(): array {
		return array(
			'a read nested in another read\'s arguments, at the line PHP 8.1 and earlier give for the outer read' => array( 'nested', 5, 'Setting "woocommerce_traced_legacy_setting"' ),
			'a second read short-circuited on the line of the first'                                          => array( 'either', 1, 'Setting "woocommerce_traced_second_setting"' ),
			'a network read short-circuited on the line of a read'                                            => array( 'either_network', 1, 'Setting "woocommerce_traced_network_setting"' ),
			'one name read as a network setting or as a site setting'                                         => array( 'network_or_site', 1, 'A setting built by the expression "$key"' ),
		);
	}

	/**
	 * @testdox The static check names a setting read where the trace's line could belong to another read that ran: $_dataName.
	 * @dataProvider ambiguous_reached_lines
	 *
	 * @param string $fixture    BuiltNames method.
	 * @param int    $offset     The backtrace line's offset from the method's first line.
	 * @param string $diagnostic The start of the diagnostic for the read that may not have run.
	 */
	public function test_static_check_names_a_setting_the_trace_cannot_tell_ran( string $fixture, int $offset, string $diagnostic ): void {
		$scanner  = new SourceScanner();
		$method   = new \ReflectionMethod( BuiltNames::class, $fixture );
		$file     = (string) $method->getFileName();
		$recorder = new TraceRecorder( $scanner );

		$recorder->contexts['probe'] = array(
			'cart'  => 'probe',
			'route' => 'cart/update-item',
			'kind'  => 'update',
			'kinds' => array(),
		);
		$recorder->functions[ $scanner->function_at( $file, $method->getStartLine() + 1 ) ] = array( 'probe' => true );
		$recorder->reach( $file, $method->getStartLine() + $offset, 'get_option' );

		$messages = $this->checks()->source( $recorder, array() );

		$this->assertStringContainsString( 'cart/update-item (update)', $this->message_about( $messages, $diagnostic ) );
	}

	/**
	 * @testdox The trace marks no setting read as reached from a method of the same name: a read after a settings object's get_option() on one line stays with the static check.
	 */
	public function test_a_method_of_the_same_name_marks_no_setting_read(): void {
		$recorder = new TraceRecorder( new SourceScanner( WC_ABSPATH . 'tests/php/' ) );

		$recorder->begin( 'probe', 'titled', 'cart/update-item', 'update' );
		( new BuiltNames() )->titled();
		$recorder->end();

		$messages = $this->checks()->source( $recorder, array() );

		$this->assertStringContainsString( 'cart/update-item (update)', $this->message_about( $messages, 'Setting "woocommerce_traced_fallback_setting"' ) );
	}

	/**
	 * @testdox The source scanner reads WooCommerce's files as written while the test suite's code hacker rewrites calls in them, and names a function that returns by reference alike on every PHP version.
	 */
	public function test_scanner_reads_source_as_written(): void {
		$enabled = CodeHacker::is_enabled();
		CodeHacker::enable();
		$method   = new \ReflectionMethod( \WC_Legacy_Cart::class, '__get' );
		$scanner  = new SourceScanner();
		$function = $scanner->function_at( (string) $method->getFileName(), $method->getStartLine() + 1 );
		$calls    = $scanner->references( $function )['calls'];
		if ( ! $enabled ) {
			CodeHacker::disable();
		}

		$this->assertArrayHasKey( 'wc_prices_include_tax', $calls );
		$this->assertSame( 'WC_Legacy_Cart::__get()', $scanner->describe( $function )['name'] );
	}

	/**
	 * @testdox The static check fails on a deprecated name WooCommerce runs in place of a known hook when the model does not list it with that hook, or when the name's own entry takes out less than the hook's where its call runs.
	 */
	public function test_static_check_names_a_deprecated_name_run_in_place_of_a_known_hook(): void {
		$model = ( new Model() )->get();
		unset( $model['deprecated_calls']['wooocommerce_store_api_validate_add_to_cart'] );
		$recorder = $this->trace( null, array( 'add' ) );

		$message = $this->message_about( $this->checks( $model )->source( $recorder, $this->pluggable() ), 'deprecated name "wooocommerce_store_api_validate_add_to_cart"' );

		$this->assertStringContainsString( 'in place of "woocommerce_store_api_validate_add_to_cart"', $message );
		$this->assertStringContainsString( "'wooocommerce_store_api_validate_add_to_cart' => 'woocommerce_store_api_validate_add_to_cart',", $message );
		$this->assertStringContainsString( 'cart/add-item (add_new)', $message );

		$model['deprecated_calls']['wooocommerce_store_api_validate_add_to_cart'] = 'woocommerce_store_api_validate_add_to_cart';
		$model['hooks']['wooocommerce_store_api_validate_add_to_cart']            = array(
			'in'     => array( 'add_new', 'add_existing', 'cart/items' ),
			'values' => array( 'items_count' ),
		);

		$message = $this->message_about( $this->checks( $model )->source( $recorder, $this->pluggable() ), 'takes out less than "woocommerce_store_api_validate_add_to_cart"' );

		$this->assertStringContainsString( 'it misses items, items.*.quantity, items.*.parent_item_key', $message );
		$this->assertStringContainsString( 'cart/add-item (add_new)', $message );

		$model['hooks']['wooocommerce_store_api_validate_add_to_cart']['values'] = array( 'items', 'items.*.quantity', 'items_count', 'items.*.parent_item_key' );

		$this->assertNoMessageAbout( $this->checks( $model )->source( $recorder, $this->pluggable() ), '"wooocommerce_store_api_validate_add_to_cart"' );
	}

	/**
	 * @testdox The static check fails on a pluggable function the model does not know, naming the function.
	 */
	public function test_static_check_names_a_pluggable_function(): void {
		$model = ( new Model() )->get();
		unset( $model['pluggable']['wc_tax_enabled'] );
		$recorder  = $this->trace( null, array( 'add' ) );
		$pluggable = $this->pluggable();

		$message = $this->message_about( $this->checks( $model )->source( $recorder, $pluggable ), 'Pluggable function "wc_tax_enabled"' );

		$this->assertStringContainsString( 'includes/wc-conditional-functions.php', $message );
		$this->assertStringContainsString( "'wc_tax_enabled' => array( 'file' => 'includes/wc-conditional-functions.php', 'in' => array(", $message );
		$this->assertStringContainsString( Checks::MODEL_FILE, $message );
		$this->assertPassesWithTheProposedEntry( 'pluggable', 'wc_tax_enabled', $message, fn( $proposed ) => $this->checks( $proposed )->source( $recorder, $pluggable ), $model );
	}

	/**
	 * @testdox The callback check fails on a WooCommerce callback that is not reviewed, naming the callback, its hook and its priority.
	 */
	public function test_callback_check_names_an_unreviewed_woocommerce_callback(): void {
		$model                   = ( new Model() )->get();
		$model['callbacks']      = array_values(
			array_filter(
				$model['callbacks'],
				function ( $entry ) {
					return 'woocommerce_stock_amount' !== $entry['hook'];
				}
			)
		);
		$proposed                = $model;
		$proposed['callbacks'][] = array(
			'hook'      => 'woocommerce_stock_amount',
			'priority'  => 10,
			'function'  => 'intval',
			'unchanged' => array( 'items.*.quantity', 'items_count' ),
		);
		$messages                = array();
		$with_entry              = array();
		$this->trace(
			null,
			array( 'add' ),
			function () use ( $model, $proposed, &$messages, &$with_entry ) {
				$messages   = $this->checks( $model )->callbacks( 'the request ended' );
				$with_entry = $this->checks( $proposed )->callbacks( 'the request ended' );
			}
		);

		$message = $this->message_about( $messages, 'callback intval' );

		$this->assertStringContainsString( 'on "woocommerce_stock_amount" at priority 10 matches no reviewed callback', $message );
		$this->assertStringContainsString( "array( 'hook' => 'woocommerce_stock_amount', 'priority' => 10, 'function' => 'intval', 'unchanged' => array( 'items.*.quantity', 'items_count' ) )", $message );
		$this->assertStringContainsString( Checks::MODEL_FILE, $message );
		$this->assertNoMessageAbout( $with_entry, 'callback intval' );
	}

	/**
	 * @testdox The callback check fails on a WordPress callback that is not reviewed on a hook that can change a line value, naming the callback, its hook and its priority.
	 */
	public function test_callback_check_names_an_unreviewed_wordpress_callback(): void {
		$proposed                = ( new Model() )->get();
		$proposed['callbacks'][] = array(
			'hook'      => 'rest_post_dispatch',
			'priority'  => 20,
			'function'  => 'rest_ensure_response',
			'unchanged' => array( 'items', 'items.*.quantity', 'items_count', 'items.*.parent_item_key' ),
		);
		$messages                = array();
		$with_entry              = array();
		$this->trace(
			function () {
				add_filter( 'rest_post_dispatch', 'rest_ensure_response', 20 );
			},
			array( 'add' ),
			function () use ( $proposed, &$messages, &$with_entry ) {
				$messages   = $this->checks()->callbacks( 'the request ended' );
				$with_entry = $this->checks( $proposed )->callbacks( 'the request ended' );
			}
		);

		$message = $this->message_about( $messages, 'WordPress callback rest_ensure_response' );

		$this->assertStringContainsString( 'on "rest_post_dispatch" at priority 20 matches no reviewed callback', $message );
		$this->assertStringContainsString( "array( 'hook' => 'rest_post_dispatch', 'priority' => 20, 'function' => 'rest_ensure_response', 'unchanged' => array( 'items', 'items.*.quantity', 'items_count', 'items.*.parent_item_key' ) )", $message );
		$this->assertNoMessageAbout( $with_entry, 'callback rest_ensure_response' );
	}

	/**
	 * @testdox The callback check fails on a WooCommerce callback that no entry names on a hook that changes no value, proposing a registration entry.
	 */
	public function test_callback_check_names_an_unlisted_woocommerce_callback_on_a_hook_that_changes_no_value(): void {
		$model              = ( new Model() )->get();
		$model['callbacks'] = array_values(
			array_filter(
				$model['callbacks'],
				function ( $entry ) {
					return 'woocommerce_coupon_is_valid' !== $entry['hook'];
				}
			)
		);

		$message = $this->message_about( $this->checks( $model )->callbacks( 'the test ran' ), 'callback WC_Brands_Coupons->is_coupon_valid' );

		$this->assertStringContainsString( 'on "woocommerce_coupon_is_valid" at priority 10 matches no entry', $message );
		$this->assertStringContainsString( "array( 'hook' => 'woocommerce_coupon_is_valid', 'priority' => 10, 'class' => 'WC_Brands_Coupons', 'method' => 'is_coupon_valid' )", $message );
		$this->assertStringContainsString( Checks::MODEL_FILE, $message );

		$model['callbacks'][] = array(
			'hook'     => 'woocommerce_coupon_is_valid',
			'priority' => 10,
			'class'    => 'WC_Brands_Coupons',
			'method'   => 'is_coupon_valid',
		);

		$this->assertNoMessageAbout( $this->checks( $model )->callbacks( 'the test ran' ), 'callback WC_Brands_Coupons->is_coupon_valid' );
	}

	/**
	 * @testdox The registry check fails on a WooCommerce registration in the extension registry, naming the endpoint and namespace.
	 */
	public function test_registry_check_names_a_woocommerce_registration(): void {
		$registrations = array(
			'cart-item' => array(
				'traced-woocommerce' => array(
					'data_callback'   => 'wc_tax_enabled',
					'schema_callback' => null,
				),
			),
		);

		$message = $this->message_about( $this->checks()->registry( $registrations ), '"traced-woocommerce"' );

		$this->assertStringContainsString( 'the "cart-item" endpoint', $message );
		$this->assertStringContainsString( "array( 'endpoint' => 'cart-item', 'namespace' => 'traced-woocommerce' )", $message );

		$model                                = ( new Model() )->get();
		$model['registry']['registrations'][] = array(
			'endpoint'  => 'cart-item',
			'namespace' => 'traced-woocommerce',
		);

		$this->assertSame( array(), $this->checks( $model )->registry( $registrations ) );
	}

	/**
	 * @testdox The deprecated-names check fails on a deprecated name WooCommerce runs in place of a known hook, naming both.
	 */
	public function test_deprecated_names_check_names_a_deprecated_name(): void {
		$model = ( new Model() )->get();
		unset( $model['deprecated']['woocommerce_get_stock_quantity'] );
		$maps = array(
			'WC_Deprecated_Filter_Hooks' => array( 'woocommerce_product_get_stock_quantity' => 'woocommerce_get_stock_quantity' ),
		);

		$message = $this->message_about( $this->checks( $model )->deprecated( $maps ), '"woocommerce_get_stock_quantity"' );

		$this->assertStringContainsString( 'in place of "woocommerce_product_get_stock_quantity"', $message );
		$this->assertStringContainsString( "'woocommerce_get_stock_quantity' => 'woocommerce_product_get_stock_quantity',", $message );

		$model['deprecated']['woocommerce_get_stock_quantity'] = 'woocommerce_product_get_stock_quantity';

		$this->assertSame( array(), $this->checks( $model )->deprecated( $maps ) );
	}

	/**
	 * @testdox The product-class check fails on a WooCommerce product class the model does not list, naming the class.
	 */
	public function test_product_class_check_names_a_product_class(): void {
		$model = ( new Model() )->get();
		unset( $model['product_classes']['WC_Product_Grouped'] );
		$scanner  = new SourceScanner();
		$declared = $scanner->class_parents( $scanner->php_files( array( 'includes', 'src' ) ) );

		$message = $this->message_about( $this->checks( $model )->product_classes( $declared ), 'product class WC_Product_Grouped' );

		$this->assertStringContainsString( "'WC_Product_Grouped' => 'grouped',", $message );

		$model['product_classes']['WC_Product_Grouped'] = 'grouped';

		$this->assertSame( array(), $this->checks( $model )->product_classes( $declared ) );
	}

	/**
	 * @testdox The product-class check names a class that extends a product class through an imported name, and leaves out an abstract class, of which no product is an instance.
	 */
	public function test_product_class_check_reads_imported_parents_and_leaves_out_abstract_classes(): void {
		$scanner  = new SourceScanner();
		$fixtures = array( ( new \ReflectionClass( BaseProduct::class ) )->getFileName(), ( new \ReflectionClass( ImportedProduct::class ) )->getFileName() );

		$messages = $this->checks()->product_classes( $scanner->class_parents( array_merge( $scanner->php_files( array( 'includes', 'src' ) ), $fixtures ) ) );

		$this->assertStringContainsString( "'" . ImportedProduct::class . "' => 'traced_imported',", $this->message_about( $messages, 'product class ' . ImportedProduct::class ) );
		$this->assertCount( 1, $messages, 'No message names the abstract class.' );
	}

	/**
	 * @testdox The product-class check fails on a listed class that is not a WooCommerce product class, without creating one.
	 */
	public function test_product_class_check_names_a_listed_class_that_is_not_a_product_class(): void {
		$model = ( new Model() )->get();
		$model['product_classes']['WC_Product_Attribute'] = 'simple';
		$scanner = new SourceScanner();

		$messages = $this->checks( $model )->product_classes( $scanner->class_parents( $scanner->php_files( array( 'includes', 'src' ) ) ) );

		$this->assertStringContainsString( 'which WooCommerce no longer declares', $this->message_about( $messages, 'product class WC_Product_Attribute' ) );
	}

	/**
	 * @testdox The product-class check names a product class whose constructor needs the product without creating one, proposing an entry whose type the contributor fills in, and accepts it once listed.
	 */
	public function test_product_class_check_names_a_class_it_cannot_create_without_a_product(): void {
		$scanner  = new SourceScanner();
		$fixtures = array( ( new \ReflectionClass( RequiredIdProduct::class ) )->getFileName() );
		$declared = $scanner->class_parents( array_merge( $scanner->php_files( array( 'includes', 'src' ) ), $fixtures ) );

		$message = $this->message_about( $this->checks()->product_classes( $declared ), 'product class ' . RequiredIdProduct::class );

		$this->assertStringContainsString( "'" . RequiredIdProduct::class . "' => '<type>',", $message );

		$model = ( new Model() )->get();
		$model['product_classes'][ RequiredIdProduct::class ] = 'traced_required_id';

		$this->assertSame( array(), $this->checks( $model )->product_classes( $declared ) );
	}

	/**
	 * @testdox The model check fails on entries that name a value, kind, route, placeholder or identity outside the vocabulary or give their routes and kinds other than as a list, on a pluggable function's entry that names a file other than WooCommerce's definition, on registration entries on hooks that can change a value, on deprecated names of unknown hooks or, when WooCommerce fires them itself, without an entry of their own, and on built-name entries that name what the model does not know.
	 */
	public function test_model_check_names_entries_it_cannot_read(): void {
		$model                                        = ( new Model() )->get();
		$model['hooks']['woocommerce_traced_value']   = array( 'values' => array( 'items_total' ) );
		$model['hooks']['woocommerce_traced_route']   = array( 'in' => array( 'checkout' ) );
		$model['hooks']['woocommerce_traced_{nope}']  = array();
		$model['hooks']['woocommerce_traced_scalar']  = array( 'in' => 'update' );
		$model['hooks']['woocommerce_traced_null']    = array( 'in' => null );
		$model['hooks']['woocommerce_traced_nowhere'] = array( 'in' => array() );
		$model['pluggable']['wc_tax_enabled']['file'] = 'woocommerce.php';
		$model['deprecated']['woocommerce_traced_old']         = 'woocommerce_traced_missing';
		$model['deprecated_calls']['woocommerce_traced_fired'] = 'woocommerce_traced_missing';
		$model['built_names'][]                                = array(
			'function'   => 'WC_Traced::read',
			'expression' => '$key',
			'names'      => array( 'woocommerce_traced_unknown' ),
		);
		$model['callbacks'][]                                  = array(
			'hook'      => 'woocommerce_stock_amount',
			'priority'  => 10,
			'function'  => 'intval',
			'object'    => 'WC()',
			'method'    => 'intval',
			'unchanged' => array(),
		);
		$model['callbacks'][]                                  = array(
			'hook'      => 'woocommerce_stock_amount',
			'priority'  => 10,
			'object'    => 'somewhere',
			'method'    => 'intval',
			'unchanged' => array(),
		);
		$model['callbacks'][]                                  = array(
			'hook'     => 'woocommerce_stock_amount',
			'priority' => 10,
			'function' => 'floatval',
		);

		$messages = $this->checks( $model )->model();

		$this->assertStringContainsString( 'names the value "items_total"', $this->message_about( $messages, '"woocommerce_traced_value"' ) );
		$this->assertStringContainsString( 'names "checkout" in "in"', $this->message_about( $messages, '"woocommerce_traced_route"' ) );
		$this->assertStringContainsString( 'uses the placeholder "{nope}"', $this->message_about( $messages, '"woocommerce_traced_{nope}"' ) );
		$this->assertStringContainsString( 'has an "in" that is not a list', $this->message_about( $messages, '"woocommerce_traced_scalar"' ) );
		$this->assertStringContainsString( 'has an "in" that is not a list', $this->message_about( $messages, '"woocommerce_traced_null"' ) );
		$this->assertNoMessageAbout( $messages, '"woocommerce_traced_nowhere"' );
		$this->assertStringContainsString( 'WooCommerce defines it in includes/wc-conditional-functions.php', $this->message_about( $messages, '"wc_tax_enabled"' ) );
		$this->assertStringContainsString( 'stands in for "woocommerce_traced_missing"', $this->message_about( $messages, '"woocommerce_traced_old"' ) );
		$this->assertStringContainsString( 'stands in for "woocommerce_traced_missing"', $this->message_about( $messages, '"deprecated_calls" entry "woocommerce_traced_fired" stands' ) );
		$this->message_about( $messages, '"deprecated_calls" entry "woocommerce_traced_fired" has no entry of its own' );
		$this->assertStringContainsString( 'names "woocommerce_traced_unknown", which is neither in "hooks" nor in "settings"', $this->message_about( $messages, '($key in WC_Traced::read)' ) );
		$this->assertStringContainsString( 'needs exactly one identity', implode( "\n", $messages ) );
		$this->assertStringContainsString( 'names the accessor "somewhere"', implode( "\n", $messages ) );
		$this->assertStringContainsString( 'is a registration entry on a hook that can change items.*.quantity, items_count', implode( "\n", $messages ) );
	}

	/**
	 * Serves a cart read, then some changes of a simple product's line, through a traced harness.
	 *
	 * @param callable|null $site_code Code the site runs on every request.
	 * @param string[]      $changes   Changes: "add", "update" or "coupon".
	 * @param callable|null $after     Called at the end of the last request.
	 * @return TraceRecorder
	 */
	private function trace( ?callable $site_code, array $changes, ?callable $after = null ): TraceRecorder {
		$product  = \WC_Helper_Product::create_simple_product();
		$coupon   = in_array( 'coupon', $changes, true ) ? \WC_Helper_Coupon::create_coupon( 'tracedcoupon' )->get_code() : '';
		$recorder = new TraceRecorder( new SourceScanner() );
		$harness  = new RequestHarness( $recorder );
		$harness->begin();
		try {
			if ( $site_code ) {
				$harness->add_site_code( $site_code );
			}
			$harness->new_client( 'cookie', 0, 'probe' );
			$cart = $harness->request( 'GET', '/cart' )['body'];
			foreach ( $changes as $index => $change ) {
				$options = array(
					'after' => count( $changes ) - 1 === $index ? $after : null,
				);
				if ( 'add' === $change ) {
					$cart = $harness->request(
						'POST',
						'/cart/add-item',
						array(
							'id'       => $product->get_id(),
							'quantity' => 1,
						),
						$options + array( 'kind' => 'add_new' )
					)['body'];
				} elseif ( 'update' === $change ) {
					$cart = $harness->request(
						'POST',
						'/cart/update-item',
						array(
							'key'      => ( new TracedCarts() )->key_of( $cart, $product->get_id() ),
							'quantity' => 3,
						),
						$options + array( 'kind' => 'update' )
					)['body'];
				} else {
					$harness->request( 'POST', '/cart/apply-coupon', array( 'code' => $coupon ), $options );
				}
			}
		} finally {
			$harness->end();
		}
		return $recorder;
	}

	/**
	 * Serves some of the traced carts through a traced harness.
	 *
	 * @param string[] $names The names of the carts.
	 * @return TraceRecorder
	 */
	private function trace_carts( array $names ): TraceRecorder {
		$store = new TracedCarts();
		$store->create_store();
		$recorder = new TraceRecorder( new SourceScanner() );
		$harness  = new RequestHarness( $recorder );
		$harness->begin();
		try {
			$store->run( $harness, null, $names );
		} finally {
			$harness->end();
		}
		return $recorder;
	}

	/**
	 * The checks over a model.
	 *
	 * @param array|null $model The model; the model file by default.
	 * @return Checks
	 */
	private function checks( ?array $model = null ): Checks {
		return new Checks( ( new Model() )->compile( $model ?? ( new Model() )->get() ), new SourceScanner() );
	}

	/**
	 * The pluggable functions WooCommerce defines.
	 *
	 * @return array
	 */
	private function pluggable(): array {
		$scanner = new SourceScanner();
		return $scanner->pluggable_functions( $scanner->php_files( array( 'includes', 'src' ) ) );
	}

	/**
	 * The message that mentions something, failing when there is none.
	 *
	 * @param string[] $messages Messages.
	 * @param string   $needle   What the message mentions.
	 * @return string
	 */
	private function message_about( array $messages, string $needle ): string {
		foreach ( $messages as $message ) {
			if ( false !== strpos( $message, $needle ) ) {
				return $message;
			}
		}
		$this->fail( sprintf( "No message mentions %s. Messages:\n%s", $needle, implode( "\n\n", $messages ) ) );
	}

	/**
	 * Asserts that once the model holds the entry a message proposes for a hook, setting or pluggable function, adding
	 * its routes and kinds to an existing entry, the check no longer names it.
	 *
	 * @param string     $section "hooks", "settings" or "pluggable".
	 * @param string     $name    The name the message proposes an entry for.
	 * @param string     $message The message.
	 * @param callable   $check   Runs the check over a model and returns its messages.
	 * @param array|null $model   The model the check failed with; the model file by default.
	 */
	private function assertPassesWithTheProposedEntry( string $section, string $name, string $message, callable $check, ?array $model = null ): void {
		$found = preg_match( "/'" . preg_quote( $name, '/' ) . "' => array\\( (?:'file' => '([^']*)', )?'in' => array\\(([^)]*)\\) \\)/", $message, $proposal );
		$this->assertSame( 1, $found, "The message proposes an entry for $name." );
		preg_match_all( "/'([^']*)'/", $proposal[2], $places );
		$model = $model ?? ( new Model() )->get();
		$entry = $model[ $section ][ $name ] ?? array();
		if ( '' !== $proposal[1] ) {
			$entry['file'] = $proposal[1];
		}
		$entry['in']                = array_values( array_unique( array_merge( $entry['in'] ?? array(), $places[1] ) ) );
		$model[ $section ][ $name ] = $entry;

		$this->assertNoMessageAbout( $check( $model ), '"' . $name . '"' );
	}

	/**
	 * Asserts that no message mentions something.
	 *
	 * @param string[] $messages Messages.
	 * @param string   $needle   What no message may mention.
	 */
	private function assertNoMessageAbout( array $messages, string $needle ): void {
		foreach ( $messages as $message ) {
			$this->assertStringNotContainsString( $needle, $message );
		}
	}

	/**
	 * Asserts that a message proposes an entry for the model file and tells how to choose its values.
	 *
	 * @param string $message Message.
	 * @param string $entry   The entry it proposes.
	 */
	private function assertTellsHowToFix( string $message, string $entry ): void {
		$this->assertStringContainsString( Checks::MODEL_FILE, $message );
		$this->assertStringContainsString( $entry, $message );
		$this->assertStringContainsString( "say it changes none with 'values' => array()", $message );
	}
}
