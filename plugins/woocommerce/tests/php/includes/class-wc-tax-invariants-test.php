<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\TaxBasedOn;
use Automattic\WooCommerce\Internal\Orders\CouponsController;
use Automattic\WooCommerce\Internal\Orders\TaxesController;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\Utilities\NumberUtil;

/**
 * Property test for tax rounding invariants.
 *
 * Each seed builds a random store, customer and cart. The test runs it through the cart, classic and block checkout,
 * order recalculation, the order screen, an order created on the order screen, a quantity change and an address change,
 * and checks the invariants in INVARIANTS at each step. Invariants in ENFORCED, and in ENFORCED_FOR for the stores it
 * names, fail the test; the others are only reported.
 *
 * Environment variables:
 * - WC_TAX_INVARIANTS_SCENARIOS: number of seeds (default DEFAULT_SCENARIOS).
 * - WC_TAX_INVARIANTS_SEED: run this seed only.
 * - WC_TAX_INVARIANTS_REPORT: write a JSON report of all violations to this path.
 *
 * wp-env doesn't pass host variables to PHPUnit, so set them with `env` in the container. A relative report path is
 * written to the plugin folder, which is mounted from the host:
 * pnpm wp-env:test run --env-cwd='wp-content/plugins/woocommerce' cli env WC_TAX_INVARIANTS_SEED=29 WC_TAX_INVARIANTS_REPORT=tax-report.json tests/php/bin/run-phpunit.sh -c phpunit.xml --filter WC_Tax_Invariants_Test
 */
class WC_Tax_Invariants_Test extends WC_Unit_Test_Case {

	/**
	 * Number of seeds to run when WC_TAX_INVARIANTS_SCENARIOS is not set.
	 */
	private const DEFAULT_SCENARIOS = 40;

	/**
	 * Invariant IDs and what each one says.
	 */
	private const INVARIANTS = array(
		'INV-PAY'            => 'A customer who should pay the entered price pays the entered price × quantity for each line.',
		'INV-EXEMPT'         => 'A VAT-exempt customer pays no tax.',
		'INV-NONNEG'         => 'No line net or tax is negative.',
		'INV-NONNEG-TOTAL'   => 'No cart or order total is negative.',
		'INV-TOTALS'         => 'Subtotal − discount + shipping + fees + tax = total.',
		'INV-TAX-ROWS'       => 'Each tax row equals the sum of that rate\'s line taxes, and the rows add up to the total tax.',
		'INV-WHOLE-NET'      => 'Each stored product line net is a whole amount.',
		'INV-WHOLE-TAX'      => 'Each stored product line tax, for each rate, is a whole amount.',
		'INV-PARTS'          => 'On each line, the net + each tax, each rounded, = the line price charged.',
		'INV-DISPLAY'        => 'The product price helpers, as the display paths call them, give the same line price as the cart.',
		'INV-DISCOUNT-SUM'   => 'The coupon lines add up to the order discount and discount tax.',
		'INV-DISCOUNT-LINES' => 'Items subtotal − discount = items total, for the net and for the tax.',
		'INV-DISCOUNT-GROSS' => 'A discount never raises a line price.',
		'INV-DISCOUNT-NET'   => 'A discount never raises a line net (depends on decision D1).',
		'INV-CHECKOUT'       => 'The classic and block checkout orders have the same amounts as the cart.',
		'INV-RECALC'         => 'Recalculating a checkout order at the same address changes no shown amount.',
		'INV-SCREEN'         => 'The order screen Recalculate, with no edits, changes no shown amount.',
		'INV-IDEMPOTENT'     => 'Recalculating an order a second time changes nothing.',
		'INV-ADMIN'          => 'An order created on the order screen has the same amounts as the cart.',
		'INV-REST'           => 'An order created through the REST API has the same amounts as the cart.',
		'INV-REFUND'         => 'Refunding a line one unit at a time, as the order screen does, refunds the line price exactly.',
		'INV-QTY'            => 'A quantity change on the order screen gives the same amounts as the cart at that quantity.',
		'INV-MOVE'           => 'An address change on the order screen gives the same amounts as a cart for that address.',
		'INV-MOVE-BACK'      => 'Moving an order to another country and back gives the amounts it had.',
		'RULE-HALF-UP'       => 'The tax on a single-rate line is the line price × rate ÷ (1 + rate), rounded half up.',
		'CORE-WARNING'       => 'WooCommerce raised a PHP warning or notice.',
		'HARNESS-ERROR'      => 'The scenario threw an error.',
	);

	/**
	 * Invariants that fail the test: they held for all of 1,000 seeds. The others are reported only. This list only grows.
	 * INV-DISCOUNT-NET holds too, but decision D1 allows a small line with several rates to break it, so it is not here.
	 */
	private const ENFORCED = array(
		'INV-EXEMPT',
		'INV-NONNEG',
		'INV-DISCOUNT-GROSS',
		'INV-IDEMPOTENT',
		'INV-MOVE-BACK',
		'INV-TOTALS',
		'INV-WHOLE-NET',
		'INV-PARTS',
		'RULE-HALF-UP',
		'INV-TAX-ROWS',
		'INV-RECALC',
		'INV-SCREEN',
		'INV-DISPLAY',
		'CORE-WARNING',
		'HARNESS-ERROR',
	);

	/**
	 * Invariants that fail the test only in some stores, where they held for all of 1,000 seeds: `line` (tax rounded per
	 * line), `incl` (prices include tax), `incl-line` (both), or `incl-line-cart-coupon-order` (both, with coupons added in
	 * the order the cart applies them; orders apply coupons as added). Elsewhere they are reported only, until the
	 * follow-up work for those stores. Move an invariant to ENFORCED once it holds everywhere.
	 */
	private const ENFORCED_FOR = array(
		'INV-PAY'            => 'line',
		'INV-CHECKOUT'       => 'line',
		'INV-QTY'            => 'line',
		'INV-MOVE'           => 'line',
		'INV-NONNEG-TOTAL'   => 'line',
		'INV-WHOLE-TAX'      => 'incl',
		'INV-DISCOUNT-LINES' => 'incl',
		'INV-DISCOUNT-SUM'   => 'incl-line',
		'INV-ADMIN'          => 'incl-line-cart-coupon-order',
		'INV-REST'           => 'incl-line-cart-coupon-order',
		'INV-REFUND'         => 'incl-line',
	);

	/**
	 * The store's base tax rates for the standard class: percentage and whether the rate is compound.
	 */
	private const RATE_SETS = array(
		'single'   => array(
			'20%'    => array( array( '20', false ) ),
			'21%'    => array( array( '21', false ) ),
			'19%'    => array( array( '19', false ) ),
			'10%'    => array( array( '10', false ) ),
			'8.875%' => array( array( '8.875', false ) ),
			'7.7%'   => array( array( '7.7', false ) ),
			'5%'     => array( array( '5', false ) ),
		),
		'two'      => array(
			'9%+9%'     => array( array( '9', false ), array( '9', false ) ),
			'5%+9.975%' => array( array( '5', false ), array( '9.975', false ) ),
		),
		'compound' => array(
			'10%+5%c' => array( array( '10', false ), array( '5', true ) ),
		),
		'three'    => array(
			'10%+10%+10%' => array( array( '10', false ), array( '10', false ), array( '10', false ) ),
			'5%+7%+0.5%'  => array( array( '5', false ), array( '7', false ), array( '0.5', false ) ),
		),
	);

	/**
	 * Single rates by tax class slug and country, besides the store's standard rates. The US has no rate.
	 */
	private const OTHER_RATES = array(
		''             => array(
			'NL' => '21',
			'JE' => '0',
		),
		'reduced-rate' => array(
			'GB' => '5',
			'NL' => '9',
			'JE' => '0',
		),
	);

	/**
	 * Amounts to pick from, in minor units, by price decimals.
	 */
	private const AMOUNTS = array(
		'shipping'      => array(
			0 => array( 499, 350, 50, 203, 110, 25 ),
			2 => array( 499, 350, 50, 203, 110, 25 ),
			3 => array( 4990, 3500, 505, 2030, 1105, 255 ),
		),
		'fee'           => array(
			0 => array( 50, 200, 199, -50 ),
			2 => array( 50, 200, 199, -50 ),
			3 => array( 500, 2000, 1995, -500 ),
		),
		'fixed_cart'    => array(
			0 => array( 1, 50, 100, 333, 500, 100000 ),
			2 => array( 1, 50, 100, 333, 500, 100000 ),
			3 => array( 1, 500, 1000, 3333, 5000, 1000000 ),
		),
		'fixed_product' => array(
			0 => array( 1, 25, 100, 200 ),
			2 => array( 1, 25, 100, 200 ),
			3 => array( 1, 250, 1000, 2000 ),
		),
	);

	/**
	 * Violations of all seeds so far, for the report.
	 *
	 * @var array
	 */
	private static $report = array();

	/**
	 * State of the random number generator.
	 *
	 * @var int
	 */
	private $rng = 1;

	/**
	 * Violations found in the current seed: ID, step and details.
	 *
	 * @var array
	 */
	private $violations = array();

	/**
	 * Write the report if WC_TAX_INVARIANTS_REPORT is set.
	 */
	public static function tearDownAfterClass(): void {
		try {
			$path = getenv( 'WC_TAX_INVARIANTS_REPORT' );

			if ( is_string( $path ) && '' !== $path && self::$report ) {
				self::$report['invariants'] = self::INVARIANTS;
				self::$report['enforced']   = array_merge( self::ENFORCED, array_map( fn( $id, $scope ) => "$id ($scope)", array_keys( self::ENFORCED_FOR ), self::ENFORCED_FOR ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes a local test report, not a site file.
				file_put_contents( $path, wp_json_encode( self::$report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
			}
		} finally {
			parent::tearDownAfterClass();
		}
	}

	/**
	 * @testdox Should keep the tax invariants for seed $seed.
	 *
	 * @dataProvider seed_provider
	 *
	 * @param int $seed Seed of the scenario.
	 */
	public function test_tax_invariants( int $seed ): void {
		$scenario         = $this->make_scenario( $seed );
		$this->violations = array();
		$warnings         = array();

		// Record PHP warnings from core and keep going, so one warning does not hide the rest of the scenario.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Test-only handler, restored below.
		set_error_handler(
			function ( $errno, $errstr, $errfile, $errline ) use ( &$warnings ) {
				// Leave warnings silenced with @ to PHP, as PHPUnit does.
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Reads the level only.
				if ( ! ( error_reporting() & $errno ) ) {
					return false;
				}

				// Known trunk bug: a negative fee splits its tax over the product tax classes, and with no taxable product an
				// inherited shipping tax class has none to use. Remove this when get_tax_class_costs() guards it.
				$is_known = 'Undefined array key 0' === $errstr && in_array( basename( $errfile ), array( 'class-wc-order-item-fee.php', 'class-wc-cart-totals.php' ), true );

				if ( ! $is_known ) {
					$warnings[ "$errstr at " . basename( $errfile ) . ":$errline" ] = true;
				}

				return true;
			},
			E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE
		);

		try {
			$this->run_scenario( $scenario );
		} catch ( Throwable $e ) {
			$this->violation( 'HARNESS-ERROR', 'scenario', get_class( $e ) . ': ' . $e->getMessage() . ' at ' . basename( $e->getFile() ) . ':' . $e->getLine() );
		} finally {
			restore_error_handler();
		}

		foreach ( array_keys( $warnings ) as $warning ) {
			$this->violation( 'CORE-WARNING', 'php', $warning );
		}

		$this->add_to_report( $scenario );

		$messages = array();

		foreach ( $this->violations as list( $id, $step, $details ) ) {
			if ( $this->is_enforced( $id, $scenario ) ) {
				$messages[] = "$id [$step] $details";
			}
		}

		$this->assertSame( array(), $messages, 'Seed ' . $seed . ': ' . $this->describe( $scenario ) );
	}

	/**
	 * Whether a violation of an invariant fails the test for a scenario.
	 *
	 * @param string $id       Invariant ID.
	 * @param array  $scenario Scenario.
	 * @return bool
	 */
	private function is_enforced( string $id, array $scenario ): bool {
		if ( in_array( $id, self::ENFORCED, true ) ) {
			return true;
		}

		$scope = self::ENFORCED_FOR[ $id ] ?? null;

		$incl_line = $scenario['prices_include_tax'] && ! $scenario['round_at_subtotal'];

		return ( 'line' === $scope && ! $scenario['round_at_subtotal'] )
			|| ( 'incl' === $scope && $scenario['prices_include_tax'] )
			|| ( 'incl-line' === $scope && $incl_line )
			|| ( 'incl-line-cart-coupon-order' === $scope && $incl_line && $this->has_coupons_in_cart_order( $scenario ) );
	}

	/**
	 * Whether a scenario lists its coupons in the order the cart applies them: fixed product, then percent, then fixed cart.
	 *
	 * @param array $scenario Scenario.
	 * @return bool
	 */
	private function has_coupons_in_cart_order( array $scenario ): bool {
		$ranks = array_map(
			fn( $coupon ) => array_search( $coupon[0], array( 'fixed_product', 'percent', 'fixed_cart' ), true ),
			array_values( $scenario['coupons'] )
		);

		$sorted = $ranks;
		sort( $sorted );

		return $ranks === $sorted;
	}

	/**
	 * Seeds to run.
	 *
	 * @return array
	 */
	public function seed_provider(): array {
		$single = getenv( 'WC_TAX_INVARIANTS_SEED' );

		if ( is_string( $single ) && '' !== $single ) {
			if ( ! ctype_digit( $single ) || 1 > (int) $single ) {
				throw new InvalidArgumentException( 'WC_TAX_INVARIANTS_SEED must be a whole number from 1, got "' . esc_html( $single ) . '".' );
			}

			return array( "seed $single" => array( (int) $single ) );
		}

		$count = getenv( 'WC_TAX_INVARIANTS_SCENARIOS' );
		$count = is_string( $count ) && '' !== $count ? (int) $count : self::DEFAULT_SCENARIOS;
		$seeds = array();

		for ( $seed = 1; $seed <= $count; $seed++ ) {
			$seeds[ "seed $seed" ] = array( $seed );
		}

		return $seeds;
	}

	/**
	 * Run a scenario through every step and check the invariants at each one.
	 *
	 * @param array $scenario Scenario from make_scenario().
	 */
	private function run_scenario( array $scenario ): void {
		$this->set_up_store( $scenario );
		$products  = $this->fill_cart( $scenario );
		$country   = $scenario['customer'];
		$no_coupon = ! $scenario['coupons'];
		$cart      = $this->snapshot_cart();

		$this->check_snapshot( 'cart', $cart, $scenario, $country );
		$this->check_display( $cart, $scenario, $products );

		$checkout_id = $this->create_checkout_order( $country );
		$screen_id   = $this->create_checkout_order( $country );
		$qty_id      = $no_coupon ? $this->create_checkout_order( $country ) : 0;
		$move_id     = $no_coupon ? $this->create_checkout_order( $country ) : 0;
		$block_id    = ( new OrderController() )->create_order_from_cart()->get_id();
		$refund_id   = $this->create_checkout_order( $country );

		$checkout = $this->snapshot_order( $checkout_id );
		$this->check_snapshot( 'checkout', $checkout, $scenario, $country );
		$this->compare( 'INV-CHECKOUT', 'checkout', $cart, $checkout );

		$block = $this->snapshot_order( $block_id );
		$this->check_snapshot( 'block-checkout', $block, $scenario, $country );
		$this->compare( 'INV-CHECKOUT', 'block-checkout', $cart, $block );

		wc_get_order( $checkout_id )->calculate_totals( true );
		$recalc = $this->snapshot_order( $checkout_id );
		$this->check_snapshot( 'recalc', $recalc, $scenario, $country );
		$this->compare( 'INV-RECALC', 'recalc', $checkout, $recalc );

		wc_get_order( $checkout_id )->calculate_totals( true );
		$this->compare_raw( 'INV-IDEMPOTENT', 'recalc2', $recalc, $this->snapshot_order( $checkout_id ) );

		$before_screen = $this->snapshot_order( $screen_id );
		$this->recalculate_on_screen( $screen_id, $country );
		$screen = $this->snapshot_order( $screen_id );
		$this->check_snapshot( 'screen', $screen, $scenario, $country );
		$this->compare( 'INV-SCREEN', 'screen', $before_screen, $screen );

		$this->recalculate_on_screen( $screen_id, $country );
		$this->compare_raw( 'INV-IDEMPOTENT', 'screen2', $screen, $this->snapshot_order( $screen_id ) );

		$admin = $this->snapshot_order( $this->create_admin_order( $scenario, $products ) );
		$this->check_snapshot( 'admin', $admin, $scenario, $country );
		$this->compare( 'INV-ADMIN', 'admin', $cart, $admin );

		$rest = $this->snapshot_order( $this->create_rest_order( $scenario, $products ) );
		$this->check_snapshot( 'rest', $rest, $scenario, $country );
		$this->compare( 'INV-REST', 'rest', $cart, $rest );

		$this->run_unit_refunds( $refund_id );

		if ( $no_coupon ) {
			$this->run_quantity_change( $scenario, $qty_id );
			$this->run_address_change( $scenario, $move_id );
		}
	}

	/**
	 * Refund each product line one unit at a time, with the amounts the order screen sends.
	 *
	 * The order screen (meta-boxes-order.js, refund_quantity_changed) refunds each part of a line as the share of all
	 * units refunded so far less the share of those already refunded, in whole minor units. With prices including tax
	 * and a whole line price, the price before tax is the share of the line price less the tax shares. The refund amount
	 * is the sum of the fields, each rounded to the price decimals unless tax is rounded at subtotal level (input_changed).
	 *
	 * An order with a negative fee is skipped: the fee lowers the order total, so refunding every line in full asks for
	 * more than the order has left, and WooCommerce rightly refuses.
	 *
	 * @param int $order_id Checkout order ID.
	 */
	private function run_unit_refunds( int $order_id ): void {
		$order = wc_get_order( $order_id );

		foreach ( $order->get_fees() as $fee ) {
			if ( 0 > (float) $fee->get_total() ) {
				return;
			}
		}

		$decimals     = wc_get_price_decimals();
		$precision    = wc_get_rounding_precision();
		$per_line     = 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' );
		$money_power  = 10 ** $decimals;
		$tax_power    = $per_line ? $money_power : 10 ** $precision;
		$includes_tax = $order->get_prices_include_tax();
		$js_round     = fn( float $value ): float => floor( $value + 0.5 ); // JavaScript's Math.round().
		$round_tax    = 2 === wc_get_tax_rounding_mode() ? fn( float $value ): float => ceil( $value - 0.5 ) : $js_round;

		foreach ( $order->get_items() as $item_id => $item ) {
			$quantity   = (int) $item->get_quantity();
			$line_total = (float) $item->get_total();
			$taxes      = (array) ( $item->get_taxes()['total'] ?? array() );
			$refunded   = 0;

			for ( $unit = 1; $unit <= $quantity; $unit++ ) {
				$done  = $unit - 1;
				$share = function ( float $amount, int $power, callable $round ) use ( $done, $quantity, $js_round ): float {
					$units = $round( round( $amount * $power, 4 ) );

					return ( $js_round( $units * ( $done + 1 ) / $quantity ) - $js_round( $units * $done / $quantity ) ) / $power;
				};

				$unit_taxes = array_map( fn( $tax ) => 0 < (float) $tax ? $share( (float) $tax, $tax_power, $round_tax ) : 0.0, $taxes );
				$line_price = $line_total + NumberUtil::array_sum( $taxes );
				$is_whole   = abs( round( $line_price * $money_power, 4 ) - round( $line_price * $money_power ) ) < 0.00001;
				$net        = $includes_tax && $is_whole
					? $share( $line_price, $money_power, $js_round ) - array_sum( $unit_taxes )
					: $share( $line_total, $tax_power, $js_round );
				$net        = round( $net, $precision );
				$fields     = array_merge( array( $net ), array_values( $unit_taxes ) );
				$amount     = round( array_sum( array_map( fn( $field ) => $per_line ? round( $field, $decimals ) : $field, $fields ) ), $decimals );

				$refund = wc_create_refund(
					array(
						'order_id'   => $order_id,
						'amount'     => wc_format_decimal( $amount, $decimals ),
						'line_items' => array(
							$item_id => array(
								'qty'          => 1,
								'refund_total' => $net,
								'refund_tax'   => $unit_taxes,
							),
						),
					)
				);

				if ( is_wp_error( $refund ) ) {
					$this->violation( 'INV-REFUND', "refund line $item_id", "unit $unit of $quantity rejected: " . $refund->get_error_message() );
					continue 2;
				}

				$refunded += $this->to_minor( $amount );
			}

			$price = $this->to_minor( $line_total + NumberUtil::array_sum( $taxes ) );

			if ( $refunded !== $price ) {
				$this->violation( 'INV-REFUND', "refund line $item_id", 'refunded ' . $this->format_minor( $refunded ) . ' ≠ line price ' . $this->format_minor( $price ) . " ($quantity units)" );
			}
		}
	}

	/**
	 * Change the first line's quantity on the order screen, then compare with the cart at that quantity.
	 *
	 * @param array $scenario Scenario.
	 * @param int   $order_id Checkout order ID.
	 */
	private function run_quantity_change( array $scenario, int $order_id ): void {
		$item     = current( wc_get_order( $order_id )->get_items() );
		$quantity = (int) $item->get_quantity() + 1;

		$this->recalculate_on_screen( $order_id, $scenario['customer'], array( $item->get_id() => $quantity ) );

		$cart_key = key( WC()->cart->get_cart() );
		WC()->cart->set_quantity( $cart_key, $quantity );
		WC()->cart->calculate_totals();

		$changed                         = $scenario;
		$changed['lines'][0]['quantity'] = $quantity;
		$cart                            = $this->snapshot_cart();
		$order                           = $this->snapshot_order( $order_id );

		$this->check_snapshot( 'qty', $order, $changed, $scenario['customer'] );
		$this->compare( 'INV-QTY', 'qty', $cart, $order );

		WC()->cart->set_quantity( $cart_key, $scenario['lines'][0]['quantity'] );
		WC()->cart->calculate_totals();
	}

	/**
	 * Move an order to another country on the order screen and compare with a cart there, then move it back.
	 *
	 * @param array $scenario Scenario.
	 * @param int   $order_id Checkout order ID.
	 */
	private function run_address_change( array $scenario, int $order_id ): void {
		$home    = $scenario['customer'];
		$country = $scenario['move_to'];

		// Start from a recalculated order, so INV-MOVE-BACK measures the round trip and not INV-SCREEN.
		$this->recalculate_on_screen( $order_id, $home );
		$before = $this->snapshot_order( $order_id );

		$this->move_order( $order_id, $country );

		WC()->customer->set_billing_country( $country );
		WC()->customer->set_shipping_country( $country );
		WC()->cart->calculate_totals();

		$cart  = $this->snapshot_cart();
		$moved = $this->snapshot_order( $order_id );

		$this->check_snapshot( 'move', $moved, $scenario, $country );
		$this->compare( 'INV-MOVE', 'move', $cart, $moved );

		$this->move_order( $order_id, $home );
		$this->compare( 'INV-MOVE-BACK', 'move-back', $before, $this->snapshot_order( $order_id ) );

		WC()->customer->set_billing_country( $home );
		WC()->customer->set_shipping_country( $home );
		WC()->cart->calculate_totals();
	}

	/**
	 * Change an order's billing and shipping country, then Recalculate on the order screen.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $country  Country code.
	 */
	private function move_order( int $order_id, string $country ): void {
		$order = wc_get_order( $order_id );
		$order->set_billing_country( $country );
		$order->set_shipping_country( $country );
		$order->save();

		$this->recalculate_on_screen( $order_id, $country );
	}

	/**
	 * Check the invariants that apply to one snapshot of a cart or an order.
	 *
	 * @param string $step     Step name.
	 * @param array  $snapshot Snapshot from snapshot_cart() or snapshot_order().
	 * @param array  $scenario Scenario, with the quantities of this step.
	 * @param string $country  Customer country at this step.
	 */
	private function check_snapshot( string $step, array $snapshot, array $scenario, string $country ): void {
		$per_line = ! $scenario['round_at_subtotal'];
		$t        = $snapshot['totals'];

		foreach ( $snapshot['lines'] as $index => $line ) {
			$this->check_line( "$step line $index", $line, $scenario, $scenario['lines'][ $index ] ?? null, $country );
		}

		if ( $scenario['exempt'] ) {
			$this->check_exempt( $step, $snapshot );
		}

		if ( $t['total'] < -0.000001 ) {
			$this->violation( 'INV-NONNEG-TOTAL', $step, 'total ' . $this->raw( $t['total'] ) );
		}

		if ( $per_line ) {
			$sum = $this->to_minor( $t['subtotal'] ) - $this->to_minor( $t['discount'] ) + $this->to_minor( $t['shipping'] ) + $this->to_minor( $t['fees'] ) + $this->to_minor( $t['total_tax'] );

			if ( $sum !== $this->to_minor( $t['total'] ) ) {
				$this->violation( 'INV-TOTALS', $step, 'parts ' . $this->format_minor( $sum ) . ' ≠ total ' . $this->raw( $t['total'] ) . ' ' . $this->describe_totals( $t ) );
			}

			if ( $this->to_minor( $t['subtotal'] ) - $this->to_minor( $t['discount'] ) !== $this->to_minor( $t['items_total'] ) ) {
				$this->violation( 'INV-DISCOUNT-LINES', $step, 'net ' . $this->raw( $t['subtotal'] ) . ' − ' . $this->raw( $t['discount'] ) . ' ≠ ' . $this->raw( $t['items_total'] ) );
			}

			if ( $this->to_minor( $t['subtotal_tax'] ) - $this->to_minor( $t['discount_tax'] ) !== $this->to_minor( $t['items_tax'] ) ) {
				$this->violation( 'INV-DISCOUNT-LINES', $step, 'tax ' . $this->raw( $t['subtotal_tax'] ) . ' − ' . $this->raw( $t['discount_tax'] ) . ' ≠ ' . $this->raw( $t['items_tax'] ) );
			}
		}

		if ( ! isset( $snapshot['rows'] ) ) {
			return;
		}

		$this->check_tax_rows( $step, $snapshot, $per_line );

		foreach ( array( 'discount', 'discount_tax' ) as $field ) {
			$amounts = array_column( $snapshot['coupons'], $field );
			$sum     = $per_line ? array_sum( array_map( array( $this, 'to_minor' ), $amounts ) ) : $this->to_minor( array_sum( $amounts ) );

			if ( $sum !== $this->to_minor( $t[ $field ] ) ) {
				$this->violation( 'INV-DISCOUNT-SUM', $step, "$field coupon lines " . $this->raw_list( $amounts ) . ' ≠ order ' . $this->raw( $t[ $field ] ) );
			}
		}
	}

	/**
	 * Check that a VAT-exempt customer pays no tax at all: no line, shipping, fee or order tax.
	 *
	 * @param string $step     Step name.
	 * @param array  $snapshot Snapshot.
	 */
	private function check_exempt( string $step, array $snapshot ): void {
		$taxes = array(
			'shipping tax' => $snapshot['totals']['shipping_tax'],
			'fee tax'      => $snapshot['totals']['fee_tax'],
			'total tax'    => $snapshot['totals']['total_tax'],
		);

		foreach ( $snapshot['lines'] as $index => $line ) {
			$taxes[ "line $index subtotal tax" ] = $line['subtotal_tax'];
			$taxes[ "line $index total tax" ]    = $line['total_tax'];

			foreach ( array_merge( array_values( $line['subtotal_taxes'] ), array_values( $line['total_taxes'] ) ) as $tax ) {
				$taxes[ "line $index rate tax" ] = ( $taxes[ "line $index rate tax" ] ?? 0.0 ) + abs( $tax );
			}
		}

		foreach ( $snapshot['rows'] ?? array() as $rate_id => $row ) {
			$taxes[ "rate $rate_id tax row" ]      = $row['tax'];
			$taxes[ "rate $rate_id shipping row" ] = $row['shipping'];
		}

		$found = array_filter( $taxes, fn( $tax ) => abs( $tax ) > 0.000001 );

		if ( $found ) {
			$this->violation( 'INV-EXEMPT', $step, implode( ', ', array_map( fn( $name, $tax ) => "$name " . $this->raw( $tax ), array_keys( $found ), $found ) ) );
		}
	}

	/**
	 * Check the invariants that apply to one product line.
	 *
	 * @param string     $where    Step and line.
	 * @param array      $line     Line amounts.
	 * @param array      $scenario Scenario.
	 * @param array|null $input    The scenario's line: price, quantity and tax kind.
	 * @param string     $country  Customer country at this step.
	 */
	private function check_line( string $where, array $line, array $scenario, ?array $input, string $country ): void {
		$per_line = ! $scenario['round_at_subtotal'];

		if ( $input && $this->pays_entered_price( $scenario, $input, $country ) ) {
			$entered = $this->to_minor( $input['price'] ) * $input['quantity'];

			foreach ( array( 'subtotal', 'total' ) as $field ) {
				$paid = $this->to_minor( $line[ $field ] + $line[ "{$field}_tax" ] );

				if ( $paid !== $entered ) {
					$this->violation( 'INV-PAY', $where, "$field " . $this->format_minor( $paid ) . ' ≠ entered ' . $this->format_minor( $entered ) );
				}
			}
		}

		if ( $input && $this->is_half_up_case( $scenario, $input, $country ) ) {
			$rate     = (int) round( (float) $this->get_line_rates( $scenario, $input )[0][0] * 10000 );
			$price    = $this->to_minor( $input['price'] ) * $input['quantity'];
			$divisor  = 1000000 + $rate;
			$expected = intdiv( 2 * $price * $rate + $divisor, 2 * $divisor );
			$actual   = $this->to_minor( $line['subtotal_tax'] );

			if ( $expected !== $actual ) {
				$this->violation( 'RULE-HALF-UP', $where, 'tax ' . $this->format_minor( $actual ) . ' ≠ ' . $this->format_minor( $expected ) . ' for ' . $this->format_minor( $price ) );
			}
		}

		foreach ( array( 'subtotal', 'total' ) as $field ) {
			if ( $line[ $field ] < -0.000001 || min( array_merge( array( 0.0 ), $line[ "{$field}_taxes" ] ) ) < -0.000001 ) {
				$this->violation( 'INV-NONNEG', $where, "$field net " . $this->raw( $line[ $field ] ) . ', taxes ' . $this->raw_list( $line[ "{$field}_taxes" ] ) );
			}

			if ( ! $per_line ) {
				continue;
			}

			if ( ! $this->is_whole( $line[ $field ] ) ) {
				$this->violation( 'INV-WHOLE-NET', $where, "$field net " . $this->raw( $line[ $field ] ) );
			}

			foreach ( $line[ "{$field}_taxes" ] as $rate_id => $tax ) {
				if ( ! $this->is_whole( $tax ) ) {
					$this->violation( 'INV-WHOLE-TAX', $where, "$field tax rate $rate_id " . $this->raw( $tax ) );
				}
			}

			$parts = $this->to_minor( $line[ $field ] ) + array_sum( array_map( array( $this, 'to_minor' ), $line[ "{$field}_taxes" ] ) );
			$price = $this->to_minor( $line[ $field ] + $line[ "{$field}_tax" ] );

			if ( $parts !== $price ) {
				$this->violation( 'INV-PARTS', $where, "$field parts " . $this->format_minor( $parts ) . ' ≠ line ' . $this->format_minor( $price ) . ' (net ' . $this->raw( $line[ $field ] ) . ', taxes ' . $this->raw_list( $line[ "{$field}_taxes" ] ) . ')' );
			}
		}

		$before = $this->to_minor( $line['subtotal'] + $line['subtotal_tax'] );
		$after  = $this->to_minor( $line['total'] + $line['total_tax'] );

		if ( $after > $before ) {
			$this->violation( 'INV-DISCOUNT-GROSS', $where, 'line price ' . $this->format_minor( $before ) . ' → ' . $this->format_minor( $after ) );
		}

		if ( $this->to_minor( $line['total'] ) > $this->to_minor( $line['subtotal'] ) ) {
			$this->violation( 'INV-DISCOUNT-NET', $where, 'net ' . $this->raw( $line['subtotal'] ) . ' → ' . $this->raw( $line['total'] ) );
		}
	}

	/**
	 * Check that each tax row is the sum of its line taxes, and that the rows add up to the order's tax.
	 *
	 * @param string $step     Step name.
	 * @param array  $snapshot Order snapshot.
	 * @param bool   $per_line Whether tax is rounded per line. If not, each row is its line taxes' sum, rounded once.
	 */
	private function check_tax_rows( string $step, array $snapshot, bool $per_line ): void {
		// Product line taxes are shown as the REST API shows them. Fee and shipping line taxes are rounded by WooCommerce's
		// own rule: whether they should be whole amounts is a separate question, so this check covers only how rows add up.
		$sources  = array(
			'tax'      => array(
				array( $snapshot['lines'], fn( $tax ) => $this->to_minor( $tax ) ),
				array( $snapshot['fee_lines'], fn( $tax ) => $this->to_minor( wc_round_tax_total( $tax ) ) ),
			),
			'shipping' => array(
				array( $snapshot['shipping_lines'], fn( $tax ) => $this->to_minor( wc_round_tax_total( $tax ) ) ),
			),
		);
		$expected = array();
		$raw      = array();

		foreach ( $sources as $kind => $groups ) {
			foreach ( $groups as list( $lines, $round ) ) {
				foreach ( $lines as $line ) {
					foreach ( $line['total_taxes'] as $rate_id => $tax ) {
						$expected[ $kind ][ $rate_id ] = ( $expected[ $kind ][ $rate_id ] ?? 0 ) + $round( $tax );
						$raw[ $kind ][ $rate_id ]      = ( $raw[ $kind ][ $rate_id ] ?? 0.0 ) + $tax;
					}
				}
			}
		}

		$row_sum  = 0;
		$amounts  = 0;
		$rate_ids = array_unique( array_merge( array_keys( $snapshot['rows'] ), array_keys( $raw['tax'] ?? array() ), array_keys( $raw['shipping'] ?? array() ) ) );

		foreach ( $rate_ids as $rate_id ) {
			foreach ( array( 'tax', 'shipping' ) as $kind ) {
				$want     = $per_line ? ( $expected[ $kind ][ $rate_id ] ?? 0 ) : $this->to_minor( $raw[ $kind ][ $rate_id ] ?? 0 );
				$got      = $this->to_minor( $snapshot['rows'][ $rate_id ][ $kind ] ?? 0 );
				$row_sum += $got;
				$amounts += abs( $raw[ $kind ][ $rate_id ] ?? 0.0 ) > 0.000001 ? 1 : 0;

				if ( $want !== $got ) {
					$this->violation( 'INV-TAX-ROWS', $step, "rate $rate_id $kind lines " . $this->format_minor( $want ) . ' ≠ row ' . $this->format_minor( $got ) );
				}
			}
		}

		// With subtotal rounding, each row amount rounds on its own, so rows can differ from the total tax unless the lines have
		// tax for only one of them.
		if ( ( $per_line || 1 === $amounts ) && $row_sum !== $this->to_minor( $snapshot['totals']['total_tax'] ) ) {
			$this->violation( 'INV-TAX-ROWS', $step, 'rows ' . $this->format_minor( $row_sum ) . ' ≠ total tax ' . $this->raw( $snapshot['totals']['total_tax'] ) );
		}
	}

	/**
	 * Check that the product price helpers, called with `round_tax` as the display paths call them, give the same line
	 * prices as the cart, before discounts.
	 *
	 * @param array        $cart     Cart snapshot.
	 * @param array        $scenario Scenario.
	 * @param WC_Product[] $products Products, one per line.
	 */
	private function check_display( array $cart, array $scenario, array $products ): void {
		foreach ( $products as $index => $product ) {
			$args  = array(
				'qty'       => $scenario['lines'][ $index ]['quantity'],
				'round_tax' => true,
			);
			$line  = $cart['lines'][ $index ];
			$net   = $this->to_minor( wc_get_price_excluding_tax( $product, $args ) );
			$gross = $this->to_minor( wc_get_price_including_tax( $product, $args ) );

			if ( $net !== $this->to_minor( $line['subtotal'] ) ) {
				$this->violation( 'INV-DISPLAY', "cart line $index", 'excluding tax ' . $this->format_minor( $net ) . ' ≠ cart ' . $this->raw( $line['subtotal'] ) );
			}

			if ( $gross !== $this->to_minor( $line['subtotal'] + $line['subtotal_tax'] ) ) {
				$this->violation( 'INV-DISPLAY', "cart line $index", 'including tax ' . $this->format_minor( $gross ) . ' ≠ cart ' . $this->format_minor( $this->to_minor( $line['subtotal'] + $line['subtotal_tax'] ) ) );
			}
		}
	}

	/**
	 * Whether a line should cost exactly the entered price × quantity at this step.
	 *
	 * That is true when prices include tax, there is no coupon, and the customer is not VAT exempt and is either at the
	 * store's location or in a store whose prices don't change by location. Untaxed lines always cost the entered price.
	 *
	 * @param array  $scenario Scenario.
	 * @param array  $input    The scenario's line.
	 * @param string $country  Customer country at this step.
	 * @return bool
	 */
	private function pays_entered_price( array $scenario, array $input, string $country ): bool {
		if ( $scenario['coupons'] ) {
			return false;
		}

		if ( 'none' === $input['tax'] ) {
			return true;
		}

		return $scenario['prices_include_tax'] && ! $scenario['exempt'] && ( 'GB' === $country || ! $scenario['adjust'] );
	}

	/**
	 * Whether RULE-HALF-UP applies to a line at this step.
	 *
	 * @param array  $scenario Scenario.
	 * @param array  $input    The scenario's line.
	 * @param string $country  Customer country at this step.
	 * @return bool
	 */
	private function is_half_up_case( array $scenario, array $input, string $country ): bool {
		return $scenario['prices_include_tax'] && ! $scenario['round_at_subtotal'] && ! $scenario['coupons'] && ! $scenario['exempt']
			&& 'GB' === $country && 1 === count( $this->get_line_rates( $scenario, $input ) );
	}

	/**
	 * Get the store's base rates for a line's tax kind.
	 *
	 * @param array $scenario Scenario.
	 * @param array $input    The scenario's line.
	 * @return array Rates: percentage and whether the rate is compound.
	 */
	private function get_line_rates( array $scenario, array $input ): array {
		if ( 'none' === $input['tax'] ) {
			return array();
		}

		return 'reduced' === $input['tax'] ? array( array( self::OTHER_RATES['reduced-rate']['GB'], false ) ) : $scenario['store_rates'];
	}

	/**
	 * Compare the shown amounts of two snapshots.
	 *
	 * @param string $id    Invariant ID.
	 * @param string $step  Step name.
	 * @param array  $left  Expected snapshot.
	 * @param array  $right Actual snapshot.
	 */
	private function compare( string $id, string $step, array $left, array $right ): void {
		$differences = array();

		foreach ( array( 'subtotal', 'discount', 'discount_tax', 'shipping', 'shipping_tax', 'fees', 'total_tax', 'total' ) as $key ) {
			$a = $this->to_minor( $left['totals'][ $key ] );
			$b = $this->to_minor( $right['totals'][ $key ] );

			if ( $a !== $b ) {
				$differences[] = "$key " . $this->format_minor( $a ) . ' → ' . $this->format_minor( $b );
			}
		}

		if ( count( $left['lines'] ) !== count( $right['lines'] ) ) {
			$differences[] = 'line count ' . count( $left['lines'] ) . ' → ' . count( $right['lines'] );
		} else {
			foreach ( $left['lines'] as $index => $line ) {
				foreach ( array( 'subtotal', 'subtotal_tax', 'total', 'total_tax' ) as $key ) {
					if ( $this->to_minor( $line[ $key ] ) !== $this->to_minor( $right['lines'][ $index ][ $key ] ) ) {
						$differences[] = "line $index $key " . $this->raw( $line[ $key ] ) . ' → ' . $this->raw( $right['lines'][ $index ][ $key ] );
					}
				}

				foreach ( array( 'subtotal_taxes', 'total_taxes' ) as $key ) {
					$this->compare_map( "line $index $key", $line[ $key ], $right['lines'][ $index ][ $key ], $differences );
				}
			}
		}

		if ( isset( $left['rows'], $right['rows'] ) ) {
			$this->compare_map( 'tax rows', array_map( fn( $row ) => $row['tax'] + $row['shipping'], $left['rows'] ), array_map( fn( $row ) => $row['tax'] + $row['shipping'], $right['rows'] ), $differences );
			$this->compare_map( 'coupon lines', array_column( $left['coupons'], 'discount' ), array_column( $right['coupons'], 'discount' ), $differences );
		}

		if ( $differences ) {
			$this->violation( $id, $step, implode( '; ', $differences ) );
		}
	}

	/**
	 * Compare two maps of amounts by their shown values, and add any differences to a list.
	 *
	 * @param string $label       Label for the differences.
	 * @param array  $left        Expected amounts.
	 * @param array  $right       Actual amounts.
	 * @param array  $differences Differences found so far.
	 */
	private function compare_map( string $label, array $left, array $right, array &$differences ): void {
		foreach ( array_unique( array_merge( array_keys( $left ), array_keys( $right ) ) ) as $key ) {
			if ( $this->to_minor( $left[ $key ] ?? 0 ) !== $this->to_minor( $right[ $key ] ?? 0 ) ) {
				$differences[] = "$label [$key] " . $this->raw( $left[ $key ] ?? 0 ) . ' → ' . $this->raw( $right[ $key ] ?? 0 );
			}
		}
	}

	/**
	 * Compare two order snapshots exactly, without rounding.
	 *
	 * @param string $id    Invariant ID.
	 * @param string $step  Step name.
	 * @param array  $left  Expected snapshot.
	 * @param array  $right Actual snapshot.
	 */
	private function compare_raw( string $id, string $step, array $left, array $right ): void {
		$flatten = static function ( array $values, string $prefix = '' ) use ( &$flatten ): array {
			$flat = array();
			foreach ( $values as $key => $value ) {
				$path = '' === $prefix ? (string) $key : "$prefix.$key";
				$flat = is_array( $value ) ? $flat + $flatten( $value, $path ) : $flat + array( $path => (float) $value );
			}
			return $flat;
		};
		$a       = $flatten( $left );
		$b       = $flatten( $right );

		foreach ( array_keys( $a + $b ) as $path ) {
			if ( ! isset( $a[ $path ], $b[ $path ] ) ) {
				$this->violation( $id, $step, "$path " . ( isset( $a[ $path ] ) ? 'removed' : 'added' ) );
				return;
			}

			if ( abs( $a[ $path ] - $b[ $path ] ) > 0.0000001 ) {
				$this->violation( $id, $step, "$path " . $this->raw( $a[ $path ] ) . ' → ' . $this->raw( $b[ $path ] ) );
				return;
			}
		}
	}

	/**
	 * Record a violation of an invariant.
	 *
	 * @param string $id      Invariant ID.
	 * @param string $step    Step and line.
	 * @param string $details What differs.
	 */
	private function violation( string $id, string $step, string $details ): void {
		$this->violations[] = array( $id, $step, $details );
	}

	/**
	 * Add the current seed's violations to the report.
	 *
	 * @param array $scenario Scenario.
	 */
	private function add_to_report( array $scenario ): void {
		$dimensions = $this->get_dimensions( $scenario );

		if ( ! self::$report ) {
			self::$report = array(
				'scenarios'  => 0,
				'seeds_with' => array(),
				'violations' => array(),
				'by_step'    => array(),
				'dimensions' => array(),
				'by_value'   => array(),
				'examples'   => array(),
				'failures'   => array(),
			);
		}

		++self::$report['scenarios'];

		foreach ( $dimensions as $dimension => $value ) {
			self::$report['dimensions'][ $dimension ][ $value ] = ( self::$report['dimensions'][ $dimension ][ $value ] ?? 0 ) + 1;
		}

		$seen       = array();
		$seen_steps = array();

		foreach ( $this->violations as list( $id, $step, $details ) ) {
			$step_name = (string) strtok( $step, ' ' );

			self::$report['violations'][ $id ]            = ( self::$report['violations'][ $id ] ?? 0 ) + 1;
			self::$report['by_step'][ $id ][ $step_name ] = ( self::$report['by_step'][ $id ][ $step_name ] ?? 0 ) + 1;

			if ( ! isset( $seen_steps[ "$id $step_name" ] ) && count( self::$report['examples'][ $id ][ $step_name ] ?? array() ) < 4 ) {
				self::$report['examples'][ $id ][ $step_name ][] = "seed {$scenario['seed']} [$step] $details | " . $this->describe( $scenario );
			}

			if ( ! isset( $seen[ $id ] ) ) {
				self::$report['failures'][ $id ][ $scenario['seed'] ] = "[$step] $details | " . $this->describe( $scenario );
			}

			$seen[ $id ]                    = true;
			$seen_steps[ "$id $step_name" ] = true;
		}

		foreach ( array_keys( $seen ) as $id ) {
			self::$report['seeds_with'][ $id ] = ( self::$report['seeds_with'][ $id ] ?? 0 ) + 1;

			foreach ( $dimensions as $dimension => $value ) {
				self::$report['by_value'][ $id ][ $dimension ][ $value ] = ( self::$report['by_value'][ $id ][ $dimension ][ $value ] ?? 0 ) + 1;
			}
		}
	}

	/**
	 * Make a scenario from a seed.
	 *
	 * @param int $seed Seed.
	 * @return array Scenario: `seed`, `prices_include_tax`, `round_at_subtotal`, `decimals`, `rates_label`, `store_rates`,
	 *               `customer`, `exempt`, `adjust`, `lines` (price, quantity, tax), `coupons` (type, amount), `shipping`,
	 *               `fee` and `move_to` (country for the address change).
	 */
	private function make_scenario( int $seed ): array {
		$this->rng = ( $seed * 7919 + 104729 ) % 2147483646 + 1;
		$this->rand_int( 0, 1 );

		$decimals = (int) $this->pick_weighted(
			array(
				2 => 85,
				0 => 8,
				3 => 7,
			)
		);
		$group    = $this->pick_weighted(
			array(
				'single'   => 55,
				'two'      => 20,
				'compound' => 10,
				'three'    => 15,
			)
		);
		$label    = $this->pick( array_keys( self::RATE_SETS[ $group ] ) );
		$customer = $this->pick_weighted(
			array(
				'GB'        => 55,
				'NL'        => 12,
				'JE'        => 8,
				'US'        => 8,
				'GB-exempt' => 12,
				'NL-exempt' => 5,
			)
		);
		$lines    = array();
		$count    = (int) $this->pick_weighted( array( 50, 30, 20 ) ) + 1;

		for ( $index = 0; $index < $count; $index++ ) {
			$lines[] = array(
				'price'    => $this->format_minor( $this->make_price( $decimals ), $decimals ),
				'quantity' => $this->pick( array( 1, 1, 1, 2, 2, 3, 4, 5 ) ),
				'tax'      => $this->pick_weighted(
					array(
						'standard' => 75,
						'reduced'  => 15,
						'none'     => 10,
					)
				),
			);
		}

		$coupons = array();
		$total   = (int) $this->pick_weighted( array( 50, 40, 10 ) );

		for ( $index = 0; $index < $total; $index++ ) {
			$type      = $this->pick_weighted(
				array(
					'percent'       => 40,
					'fixed_cart'    => 30,
					'fixed_product' => 30,
				)
			);
			$amount    = 'percent' === $type ? $this->pick( array( '5', '10', '12.5', '15', '33', '50', '100' ) ) : $this->format_minor( $this->pick( self::AMOUNTS[ $type ][ $decimals ] ), $decimals );
			$coupons[] = array( $type, $amount );
		}

		return array(
			'seed'               => $seed,
			'prices_include_tax' => $this->chance( 80 ),
			'round_at_subtotal'  => $this->chance( 20 ),
			'decimals'           => $decimals,
			'rates_label'        => $label,
			'store_rates'        => self::RATE_SETS[ $group ][ $label ],
			'customer'           => substr( $customer, 0, 2 ),
			'exempt'             => false !== strpos( $customer, 'exempt' ),
			'adjust'             => $this->chance( 80 ),
			'lines'              => $lines,
			'coupons'            => $coupons,
			'shipping'           => $this->chance( 35 ) ? $this->format_minor( $this->pick( self::AMOUNTS['shipping'][ $decimals ] ), $decimals ) : null,
			'fee'                => $this->chance( 10 ) ? $this->format_minor( $this->pick( self::AMOUNTS['fee'][ $decimals ] ), $decimals ) : null,
			'move_to'            => 'GB' === substr( $customer, 0, 2 ) ? $this->pick( array( 'NL', 'NL', 'JE', 'US' ) ) : 'GB',
		);
	}

	/**
	 * Make a unit price in minor units: small, typical (a round amount, or ending in 99, 95, 49 or 50) or any amount.
	 *
	 * @param int $decimals Price decimals.
	 * @return int
	 */
	private function make_price( int $decimals ): int {
		$unit = 10 ** $decimals;
		$kind = $this->pick_weighted(
			array(
				'small'   => 30,
				'typical' => 50,
				'any'     => 20,
			)
		);

		if ( 'small' === $kind ) {
			return $this->rand_int( 1, max( 99, $unit - 1 ) );
		}

		if ( 'any' === $kind ) {
			return $this->rand_int( 1, 1000 * max( 100, $unit ) );
		}

		$whole = $this->rand_int( 1, 99 ) * max( 100, $unit );

		return $whole + (int) round( $this->pick( array( 0.99, 0.95, 0.49, 0.5, 0.0 ) ) * max( 100, $unit ) );
	}

	/**
	 * Set up the store options, tax rates and customer.
	 *
	 * @param array $scenario Scenario.
	 */
	private function set_up_store( array $scenario ): void {
		$currencies = array(
			0 => 'JPY',
			2 => 'GBP',
			3 => 'KWD',
		);

		update_option( 'woocommerce_default_country', 'GB' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', wc_bool_to_string( $scenario['prices_include_tax'] ) );
		update_option( 'woocommerce_tax_round_at_subtotal', wc_bool_to_string( $scenario['round_at_subtotal'] ) );
		update_option( 'woocommerce_tax_based_on', TaxBasedOn::BILLING );
		update_option( 'woocommerce_price_num_decimals', (string) $scenario['decimals'] );
		update_option( 'woocommerce_currency', $currencies[ $scenario['decimals'] ] );

		if ( ! in_array( 'reduced-rate', WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::create_tax_class( 'Reduced rate', 'reduced-rate' );
		}

		foreach ( $scenario['store_rates'] as $index => list( $rate, $compound ) ) {
			$this->insert_rate( 'GB', $rate, $index + 1, $compound, '' );
		}

		foreach ( self::OTHER_RATES as $tax_class => $rates ) {
			foreach ( $rates as $country => $rate ) {
				$this->insert_rate( $country, $rate, 1, false, $tax_class );
			}
		}

		if ( ! $scenario['adjust'] ) {
			add_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false' );
		}

		WC()->customer->set_billing_country( $scenario['customer'] );
		WC()->customer->set_shipping_country( $scenario['customer'] );
		WC()->customer->set_is_vat_exempt( $scenario['exempt'] );
	}

	/**
	 * Fill the cart with the scenario's lines, coupons, shipping and fee, and calculate its totals.
	 *
	 * @param array $scenario Scenario.
	 * @return WC_Product[] One product per line.
	 */
	private function fill_cart( array $scenario ): array {
		$products = array();

		foreach ( $scenario['lines'] as $line ) {
			$props = array( 'regular_price' => $line['price'] );

			if ( 'reduced' === $line['tax'] ) {
				$props['tax_class'] = 'reduced-rate';
			} elseif ( 'none' === $line['tax'] ) {
				$props['tax_status'] = 'none';
			}

			$product    = WC_Helper_Product::create_simple_product( true, $props );
			$products[] = $product;
			WC()->cart->add_to_cart( $product->get_id(), $line['quantity'] );
		}

		foreach ( $scenario['coupons'] as $index => list( $type, $amount ) ) {
			WC_Helper_Coupon::create_coupon(
				"harness-coupon-$index",
				array(
					'discount_type' => $type,
					'coupon_amount' => $amount,
				)
			);
			if ( ! WC()->cart->apply_coupon( "harness-coupon-$index" ) ) {
				throw new RuntimeException( esc_html( "Cart rejected coupon $index" ) );
			}
		}

		if ( null !== $scenario['shipping'] ) {
			WC_Helper_Shipping::create_simple_flat_rate( $scenario['shipping'] );
			WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate' ) );
		}

		if ( null !== $scenario['fee'] ) {
			$amount = (float) $scenario['fee'];
			add_action(
				'woocommerce_cart_calculate_fees',
				function ( $cart ) use ( $amount ) {
					$cart->add_fee( 'Harness fee', $amount, true );
				}
			);
		}

		WC()->cart->calculate_totals();

		return $products;
	}

	/**
	 * Create an order from the cart, as classic checkout does.
	 *
	 * @param string $country Billing and shipping country.
	 * @return int Order ID.
	 */
	private function create_checkout_order( string $country ): int {
		WC()->session->set( 'order_awaiting_payment', 0 );

		$order_id = WC()->checkout()->create_order(
			array(
				'billing_country'  => $country,
				'shipping_country' => $country,
				'payment_method'   => '',
			)
		);

		if ( is_wp_error( $order_id ) ) {
			throw new RuntimeException( 'Checkout failed: ' . esc_html( $order_id->get_error_message() ) );
		}

		return (int) $order_id;
	}

	/**
	 * Create the scenario's order through the REST API (`POST /wc/v3/orders`), with its lines, shipping, fee and coupons.
	 *
	 * @param array        $scenario Scenario.
	 * @param WC_Product[] $products Products, one per line.
	 * @return int Order ID.
	 */
	private function create_rest_order( array $scenario, array $products ): int {
		$body = array(
			'billing'      => array( 'country' => $scenario['customer'] ),
			'shipping'     => array( 'country' => $scenario['customer'] ),
			'meta_data'    => array(
				array(
					'key'   => 'is_vat_exempt',
					'value' => $scenario['exempt'] ? 'yes' : 'no',
				),
			),
			'line_items'   => array(),
			'coupon_lines' => array(),
		);

		foreach ( $products as $index => $product ) {
			$body['line_items'][] = array(
				'product_id' => $product->get_id(),
				'quantity'   => $scenario['lines'][ $index ]['quantity'],
			);
		}

		if ( null !== $scenario['shipping'] ) {
			$body['shipping_lines'] = array(
				array(
					'method_id'    => 'flat_rate',
					'method_title' => 'Flat rate',
					'total'        => (string) $scenario['shipping'],
				),
			);
		}

		if ( null !== $scenario['fee'] ) {
			$body['fee_lines'] = array(
				array(
					'name'       => 'Harness fee',
					'total'      => (string) $scenario['fee'],
					'tax_status' => 'taxable',
				),
			);
		}

		foreach ( array_keys( $scenario['coupons'] ) as $index ) {
			$body['coupon_lines'][] = array( 'code' => "harness-coupon-$index" );
		}

		$user = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		try {
			$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
			$request->set_body_params( $body );
			$response = rest_do_request( $request );
		} finally {
			wp_set_current_user( $user );
		}

		if ( 201 !== $response->get_status() ) {
			throw new RuntimeException( 'REST order create failed: ' . wp_json_encode( $response->get_data() ) );
		}

		return (int) $response->get_data()['id'];
	}

	/**
	 * Create the scenario's order on the order screen: add the products, shipping and fee, Recalculate, then apply the
	 * coupons.
	 *
	 * @param array        $scenario Scenario.
	 * @param WC_Product[] $products Products, one per line.
	 * @return int Order ID.
	 */
	private function create_admin_order( array $scenario, array $products ): int {
		$country  = $scenario['customer'];
		$location = array(
			'country'  => $country,
			'state'    => '',
			'postcode' => '',
			'city'     => '',
		);
		$order    = wc_create_order();
		$order->set_billing_country( $country );
		$order->set_shipping_country( $country );
		$order->update_meta_data( 'is_vat_exempt', $scenario['exempt'] ? 'yes' : 'no' );
		$order->save();

		// As WC_AJAX::maybe_add_order_item() adds a product.
		foreach ( $products as $index => $product ) {
			$order->add_product(
				$product,
				$scenario['lines'][ $index ]['quantity'],
				array(
					'order'        => $order,
					'tax_location' => $location,
				)
			);
		}

		if ( null !== $scenario['shipping'] ) {
			$shipping = new WC_Order_Item_Shipping();
			$shipping->set_method_id( 'flat_rate' );
			$shipping->set_method_title( 'Flat rate' );
			$shipping->set_total( $scenario['shipping'] );
			$order->add_item( $shipping );
		}

		if ( null !== $scenario['fee'] ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_name( 'Harness fee' );
			$fee->set_amount( $scenario['fee'] );
			$fee->set_total( $scenario['fee'] );
			$fee->set_tax_status( 'taxable' );
			$order->add_item( $fee );
		}

		$order->save();
		$this->recalculate_on_screen( $order->get_id(), $country );

		// As the order screen's coupon button does. It throws if the coupon is rejected.
		foreach ( array_keys( $scenario['coupons'] ) as $index ) {
			wc_get_container()->get( CouponsController::class )->add_coupon_discount(
				array_merge(
					$location,
					array(
						'order_id' => $order->get_id(),
						'coupon'   => "harness-coupon-$index",
					)
				)
			);
		}

		return $order->get_id();
	}

	/**
	 * Run the order screen's Recalculate: post the items as the screen shows them, then recalculate.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $country    Country the screen posts.
	 * @param array  $quantities New quantities keyed by item ID. The screen scales a changed line's amounts.
	 */
	private function recalculate_on_screen( int $order_id, string $country, array $quantities = array() ): void {
		wc_get_container()->get( TaxesController::class )->calc_line_taxes(
			array(
				'order_id' => $order_id,
				'country'  => $country,
				'state'    => '',
				'postcode' => '',
				'city'     => '',
				'items'    => http_build_query( $this->get_posted_items( wc_get_order( $order_id ), $quantities ) ),
			)
		);
	}

	/**
	 * Get an order's items as the order screen posts them.
	 *
	 * The screen posts every tax column for every line, empty where the line has no tax at that rate. Unchanged amounts
	 * are posted as stored. A changed quantity's amounts are scaled and rounded to the rounding precision, as
	 * meta-boxes-order.js does.
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $quantities New quantities keyed by item ID.
	 * @return array
	 */
	private function get_posted_items( WC_Order $order, array $quantities ): array {
		$rate_ids  = array_map( fn( $tax ) => $tax->get_rate_id(), array_values( $order->get_taxes() ) );
		$precision = wc_get_rounding_precision();
		$items     = array( 'order_item_id' => array() );

		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $id => $item ) {
			$is_product = 'line_item' === $item->get_type();
			$old        = $is_product ? (float) $item->get_quantity() : 1.0;
			$new        = (float) ( $quantities[ $id ] ?? $old );
			$scale      = static fn( $value ) => $new === $old ? (string) $value : (string) round( (float) $value / $old * $new, $precision );
			$scale_tax  = static fn( $value ) => 0 < (float) $value ? $scale( $value ) : (string) $value;
			$taxes      = $item->get_taxes();

			$items['order_item_id'][]             = $id;
			$items['order_item_tax_class'][ $id ] = $item->get_tax_class();
			$items['line_total'][ $id ]           = $scale( $item->get_total() );
			$items['line_tax'][ $id ]             = array();

			if ( ! $is_product ) {
				$items['order_item_name'][ $id ] = $item->get_name();
			} else {
				$items['order_item_qty'][ $id ]    = (string) $new;
				$items['line_subtotal'][ $id ]     = $scale( $item->get_subtotal() );
				$items['line_subtotal_tax'][ $id ] = array();
			}

			foreach ( $rate_ids as $rate_id ) {
				$items['line_tax'][ $id ][ $rate_id ] = isset( $taxes['total'][ $rate_id ] ) ? $scale_tax( $taxes['total'][ $rate_id ] ) : '';

				if ( $is_product ) {
					$items['line_subtotal_tax'][ $id ][ $rate_id ] = isset( $taxes['subtotal'][ $rate_id ] ) ? $scale_tax( $taxes['subtotal'][ $rate_id ] ) : '';
				}
			}
		}

		foreach ( $order->get_shipping_methods() as $id => $item ) {
			$taxes = $item->get_taxes();

			$items['shipping_method_id'][]         = $id;
			$items['shipping_method_title'][ $id ] = $item->get_method_title();
			$items['shipping_method'][ $id ]       = $item->get_method_id();
			$items['shipping_cost'][ $id ]         = (string) $item->get_total();
			$items['shipping_taxes'][ $id ]        = array();

			foreach ( $rate_ids as $rate_id ) {
				$items['shipping_taxes'][ $id ][ $rate_id ] = isset( $taxes['total'][ $rate_id ] ) ? (string) $taxes['total'][ $rate_id ] : '';
			}
		}

		return $items;
	}

	/**
	 * Get the cart's line amounts and totals.
	 *
	 * @return array `lines` and `totals`.
	 */
	private function snapshot_cart(): array {
		$cart  = WC()->cart;
		$lines = array();

		foreach ( $cart->get_cart() as $item ) {
			$tax_data = $item['line_tax_data'] ?? array();
			$lines[]  = array(
				'subtotal'       => (float) $item['line_subtotal'],
				'subtotal_tax'   => (float) $item['line_subtotal_tax'],
				'subtotal_taxes' => array_map( 'floatval', (array) ( $tax_data['subtotal'] ?? array() ) ),
				'total'          => (float) $item['line_total'],
				'total_tax'      => (float) $item['line_tax'],
				'total_taxes'    => array_map( 'floatval', (array) ( $tax_data['total'] ?? array() ) ),
			);
		}

		return array(
			'lines'  => $lines,
			'totals' => array(
				'subtotal'     => (float) $cart->get_subtotal(),
				'subtotal_tax' => (float) $cart->get_subtotal_tax(),
				'discount'     => (float) $cart->get_discount_total(),
				'discount_tax' => (float) $cart->get_discount_tax(),
				'items_total'  => (float) $cart->get_cart_contents_total(),
				'items_tax'    => (float) $cart->get_cart_contents_tax(),
				'shipping'     => (float) $cart->get_shipping_total(),
				'shipping_tax' => (float) $cart->get_shipping_tax(),
				'fees'         => (float) $cart->get_fee_total(),
				'fee_tax'      => (float) $cart->get_fee_tax(),
				'total_tax'    => (float) $cart->get_total_tax(),
				'total'        => (float) $cart->get_total( 'edit' ),
			),
		);
	}

	/**
	 * Get a stored order's line amounts, totals, tax rows and coupon lines.
	 *
	 * @param int $order_id Order ID.
	 * @return array `lines`, `fee_lines`, `shipping_lines`, `totals`, `rows` and `coupons`.
	 */
	private function snapshot_order( int $order_id ): array {
		$order        = wc_get_order( $order_id );
		$lines        = array();
		$fee_lines    = array();
		$subtotal_tax = 0.0;
		$items_total  = 0.0;
		$items_tax    = 0.0;
		$fees         = 0.0;
		$fee_tax      = 0.0;
		$per_line     = 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' );

		foreach ( $order->get_items() as $item ) {
			$taxes         = $item->get_taxes();
			$lines[]       = array(
				'subtotal'       => (float) $item->get_subtotal(),
				'subtotal_tax'   => (float) $item->get_subtotal_tax(),
				'subtotal_taxes' => array_map( 'floatval', $taxes['subtotal'] ),
				'total'          => (float) $item->get_total(),
				'total_tax'      => (float) $item->get_total_tax(),
				'total_taxes'    => array_map( 'floatval', $taxes['total'] ),
			);
			$subtotal_tax += (float) $item->get_subtotal_tax();
			// Add up line totals the way the order adds up its subtotal: each line rounded first, unless tax is rounded at subtotal level.
			$items_total += $per_line ? NumberUtil::round( (float) $item->get_total(), wc_get_price_decimals() ) : (float) $item->get_total();
			$items_tax   += (float) $item->get_total_tax();
		}

		foreach ( $order->get_fees() as $fee ) {
			$taxes       = $fee->get_taxes();
			$fee_lines[] = array( 'total_taxes' => array_map( 'floatval', $taxes['total'] ?? array() ) );
			$fees       += (float) $fee->get_total();
			$fee_tax    += (float) $fee->get_total_tax();
		}

		$shipping_lines = array();

		foreach ( $order->get_shipping_methods() as $shipping ) {
			$taxes            = $shipping->get_taxes();
			$shipping_lines[] = array( 'total_taxes' => array_map( 'floatval', $taxes['total'] ?? array() ) );
		}

		$rows = array();

		foreach ( $order->get_taxes() as $tax ) {
			$rows[ $tax->get_rate_id() ] = array(
				'tax'      => (float) $tax->get_tax_total(),
				'shipping' => (float) $tax->get_shipping_tax_total(),
			);
		}

		$coupons = array();

		foreach ( $order->get_coupons() as $coupon ) {
			$coupons[] = array(
				'discount'     => (float) $coupon->get_discount(),
				'discount_tax' => (float) $coupon->get_discount_tax(),
			);
		}

		return array(
			'lines'          => $lines,
			'fee_lines'      => $fee_lines,
			'shipping_lines' => $shipping_lines,
			'rows'           => $rows,
			'coupons'        => $coupons,
			'totals'         => array(
				'subtotal'     => (float) $order->get_subtotal(),
				'subtotal_tax' => $subtotal_tax,
				'discount'     => (float) $order->get_discount_total(),
				'discount_tax' => (float) $order->get_discount_tax(),
				'items_total'  => $items_total,
				'items_tax'    => $items_tax,
				'shipping'     => (float) $order->get_shipping_total(),
				'shipping_tax' => (float) $order->get_shipping_tax(),
				'fees'         => $fees,
				'fee_tax'      => $fee_tax,
				'total_tax'    => (float) $order->get_total_tax(),
				'total'        => (float) $order->get_total(),
			),
		);
	}

	/**
	 * Get the scenario's value for each input dimension, for the report.
	 *
	 * @param array $scenario Scenario.
	 * @return array
	 */
	private function get_dimensions( array $scenario ): array {
		$kinds = array_unique( array_column( $scenario['lines'], 'tax' ) );
		sort( $kinds );

		return array(
			'prices'    => $scenario['prices_include_tax'] ? 'incl' : 'excl',
			'rounding'  => $scenario['round_at_subtotal'] ? 'subtotal' : 'line',
			'decimals'  => (string) $scenario['decimals'],
			'rates'     => $scenario['rates_label'],
			'customer'  => $scenario['customer'] . ( $scenario['exempt'] ? '-exempt' : '' ),
			'adjust'    => $scenario['adjust'] ? 'on' : 'off',
			'lines'     => (string) count( $scenario['lines'] ),
			'tax_kinds' => implode( '+', $kinds ),
			'coupons'   => $scenario['coupons'] ? implode( '+', array_column( $scenario['coupons'], 0 ) ) : 'none',
			'shipping'  => null === $scenario['shipping'] ? 'no' : 'yes',
			'fee'       => null === $scenario['fee'] ? 'no' : ( (float) $scenario['fee'] < 0 ? 'negative' : 'yes' ),
		);
	}

	/**
	 * Describe a scenario on one line.
	 *
	 * @param array $scenario Scenario.
	 * @return string
	 */
	private function describe( array $scenario ): string {
		$suffixes = array(
			'standard' => '',
			'reduced'  => '(reduced)',
			'none'     => '(untaxed)',
		);
		$lines    = implode( ', ', array_map( fn( $line ) => "{$line['price']}×{$line['quantity']}{$suffixes[ $line['tax'] ]}", $scenario['lines'] ) );
		$coupons  = implode( ',', array_map( fn( $coupon ) => implode( ':', $coupon ), $scenario['coupons'] ) );

		return sprintf(
			'%s %s dp%d GB[%s] customer=%s%s adjust=%s lines=[%s] coupons=%s shipping=%s fee=%s move=%s',
			$scenario['prices_include_tax'] ? 'incl' : 'excl',
			$scenario['round_at_subtotal'] ? 'subtotal-rounding' : 'line-rounding',
			$scenario['decimals'],
			$scenario['rates_label'],
			$scenario['customer'],
			$scenario['exempt'] ? '(exempt)' : '',
			$scenario['adjust'] ? 'on' : 'off',
			$lines,
			'' === $coupons ? '-' : $coupons,
			$scenario['shipping'] ?? '-',
			$scenario['fee'] ?? '-',
			$scenario['move_to']
		);
	}

	/**
	 * Describe a snapshot's totals on one line.
	 *
	 * @param array $totals Totals.
	 * @return string
	 */
	private function describe_totals( array $totals ): string {
		return sprintf(
			'(subtotal %s, discount %s, shipping %s, fees %s, tax %s)',
			$this->raw( $totals['subtotal'] ),
			$this->raw( $totals['discount'] ),
			$this->raw( $totals['shipping'] ),
			$this->raw( $totals['fees'] ),
			$this->raw( $totals['total_tax'] )
		);
	}

	/**
	 * Insert a tax rate that applies to shipping too.
	 *
	 * @param string $country   Country code.
	 * @param string $rate      Percentage.
	 * @param int    $priority  Priority. Rates with different priorities stack.
	 * @param bool   $compound  Whether the rate is compound.
	 * @param string $tax_class Tax class slug, empty for the standard class.
	 */
	private function insert_rate( string $country, string $rate, int $priority, bool $compound, string $tax_class ): void {
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => $country,
				'tax_rate'          => $rate,
				'tax_rate_name'     => "Tax $country $priority",
				'tax_rate_priority' => (string) $priority,
				'tax_rate_compound' => $compound ? '1' : '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => (string) $priority,
				'tax_rate_class'    => $tax_class,
			)
		);
	}

	/**
	 * Round an amount half up to the price decimals and return it in minor units, as the REST API shows it.
	 *
	 * @param mixed $amount Amount.
	 * @return int
	 */
	private function to_minor( $amount ): int {
		$decimals = wc_get_price_decimals();

		return (int) round( round( (float) $amount, $decimals ) * ( 10 ** $decimals ) );
	}

	/**
	 * Format minor units as an amount.
	 *
	 * @param int      $minor    Amount in minor units.
	 * @param int|null $decimals Decimals, or null for the store's price decimals.
	 * @return string
	 */
	private function format_minor( int $minor, ?int $decimals = null ): string {
		$decimals = $decimals ?? wc_get_price_decimals();

		return number_format( $minor / ( 10 ** $decimals ), $decimals, '.', '' );
	}

	/**
	 * Whether an amount has no more decimals than the price decimals.
	 *
	 * @param mixed $amount Amount.
	 * @return bool
	 */
	private function is_whole( $amount ): bool {
		$scaled = (float) $amount * ( 10 ** wc_get_price_decimals() );

		return abs( $scaled - round( $scaled ) ) < 0.000001;
	}

	/**
	 * Format an amount as stored, without rounding.
	 *
	 * @param mixed $amount Amount.
	 * @return string
	 */
	private function raw( $amount ): string {
		return wc_format_decimal( $amount );
	}

	/**
	 * Format amounts keyed by tax rate ID, without rounding.
	 *
	 * @param array $amounts Amounts.
	 * @return string
	 */
	private function raw_list( array $amounts ): string {
		return implode( ' + ', array_map( array( $this, 'raw' ), $amounts ) );
	}

	/**
	 * Get a random integer from the seeded generator.
	 *
	 * @param int $min Lowest value.
	 * @param int $max Highest value.
	 * @return int
	 */
	private function rand_int( int $min, int $max ): int {
		$this->rng = ( $this->rng * 48271 ) % 2147483647;

		return $min + $this->rng % ( $max - $min + 1 );
	}

	/**
	 * Whether a random event with this chance happens.
	 *
	 * @param int $percent Chance in percent.
	 * @return bool
	 */
	private function chance( int $percent ): bool {
		return $this->rand_int( 1, 100 ) <= $percent;
	}

	/**
	 * Pick a random value.
	 *
	 * @param array $values Values.
	 * @return mixed
	 */
	private function pick( array $values ) {
		return $values[ $this->rand_int( 0, count( $values ) - 1 ) ];
	}

	/**
	 * Pick a random key, with the chance of each key given by its weight.
	 *
	 * @param array $weights Weights keyed by value.
	 * @return mixed
	 */
	private function pick_weighted( array $weights ) {
		$roll = $this->rand_int( 1, (int) array_sum( $weights ) );

		foreach ( $weights as $key => $weight ) {
			$roll -= $weight;

			if ( $roll <= 0 ) {
				return $key;
			}
		}

		return array_key_last( $weights );
	}
}
