<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Utilities;

use Automattic\WooCommerce\Internal\Utilities\CurrencyUtil;
use WC_Unit_Test_Case;

/** Tests for order currency precision. */
class CurrencyUtilTest extends WC_Unit_Test_Case {
	/**
	 * @testdox Currency metadata can increase precision without reducing the store setting.
	 * @param string $store Store currency.
	 * @param int    $decimals Store decimals.
	 * @param mixed  $currency Requested currency.
	 * @param int    $expected Expected precision.
	 * @testWith ["JPY", 0, "USD", 2]
	 *           ["JPY", 0, "EUR", 2]
	 *           ["JPY", 0, "KWD", 3]
	 *           ["JPY", 0, "JPY", 0]
	 *           ["USD", 0, "USD", 0]
	 *           ["USD", 0, "JPY", 0]
	 *           ["USD", 4, "JPY", 4]
	 *           ["JPY", 0, "UNKNOWN", 0]
	 *           ["JPY", 0, "", 0]
	 *           ["JPY", 0, null, 0]
	 *           ["JPY", 0, [], 0]
	 */
	public function test_price_decimals( string $store, int $decimals, $currency, int $expected ): void {
		update_option( 'woocommerce_currency', $store );
		update_option( 'woocommerce_price_num_decimals', $decimals );
		$this->assertSame( $expected, CurrencyUtil::get_price_decimals( $currency ) );
	}

	/**
	 * @testdox An order is refunded at its currency's precision only when its total was calculated at it.
	 * @param string $currency Order currency, on a JPY store with 0 decimals.
	 * @param float  $net      Line total before tax.
	 * @param float  $tax      Line tax.
	 * @param float  $total    Order total.
	 * @param int    $expected Expected precision.
	 * @testWith ["USD", 20, 0, 9.75, 2]
	 *           ["USD", 9.09, 0.91, 10, 2]
	 *           ["USD", 9.0909, 0.9091, 10, 0]
	 *           ["USD", 9, 0.9, 10, 0]
	 *           ["JPY", 9, 0.9, 10, 0]
	 */
	public function test_refund_price_decimals( string $currency, float $net, float $tax, float $total, int $expected ): void {
		update_option( 'woocommerce_currency', 'JPY' );
		update_option( 'woocommerce_price_num_decimals', 0 );
		$order = new \WC_Order();
		$order->set_currency( $currency );
		$item = new \WC_Order_Item_Product();
		$item->set_total( (string) $net );
		$item->set_taxes(
			array(
				'total'    => array( 1 => $tax ),
				'subtotal' => array( 1 => $tax ),
			)
		);
		$order->add_item( $item );
		$order->set_total( $total );

		$this->assertSame( $expected, CurrencyUtil::get_refund_price_decimals( $order ) );
	}

	/**
	 * @testdox A filtered store currency neither changes the result nor runs its callbacks.
	 */
	public function test_price_decimals_ignore_filtered_store_currency(): void {
		update_option( 'woocommerce_currency', 'JPY' );
		update_option( 'woocommerce_price_num_decimals', 0 );
		$calls  = 0;
		$filter = static function () use ( &$calls ) {
			++$calls;
			return 'USD';
		};
		add_filter( 'woocommerce_currency', $filter );

		$decimals = CurrencyUtil::get_price_decimals( 'USD' );

		$this->assertSame( 2, $decimals );
		$this->assertSame( 0, $calls );
	}
}
