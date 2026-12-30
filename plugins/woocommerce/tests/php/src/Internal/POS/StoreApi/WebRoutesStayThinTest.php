<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\StoreApi\Routes\V1\CartAddItem;
use Automattic\WooCommerce\StoreApi\Routes\V1\CartApplyCoupon;
use Automattic\WooCommerce\StoreApi\Routes\V1\CartRemoveCoupon;
use Automattic\WooCommerce\StoreApi\Routes\V1\CartRemoveItem;
use Automattic\WooCommerce\StoreApi\Routes\V1\CartUpdateItem;
use Automattic\WooCommerce\StoreApi\Routes\V1\Checkout;

/**
 * Fails when a web route the POS routes mirror gains a method of its own.
 *
 * The POS routes share the web routes' logic through traits. Logic added to a web route's class, and
 * not to a shared trait, does not reach POS. When this test fails, either move the new method to the
 * shared trait, or decide that POS does not need it and add it to the list here.
 */
class WebRoutesStayThinTest extends \WC_Unit_Test_Case {

	/**
	 * @testdox Should find no method in the web $route_class route beyond the known ones.
	 * @dataProvider provide_routes
	 *
	 * @param string   $route_class Web route class.
	 * @param string[] $known       Methods the class is known to declare outside the shared traits.
	 *
	 * @phpstan-param class-string $route_class
	 */
	public function test_web_route_declares_only_known_methods( string $route_class, array $known ): void {
		$route    = new \ReflectionClass( $route_class );
		$declared = array();

		foreach ( $route->getMethods() as $method ) {
			// A method that comes from a trait reports the trait's file.
			if ( $method->getDeclaringClass()->getName() === $route_class && $method->getFileName() === $route->getFileName() ) {
				$declared[] = $method->getName();
			}
		}

		sort( $declared );
		sort( $known );

		$this->assertSame(
			$known,
			$declared,
			"$route_class changed its own methods. Logic the POS routes need belongs in the shared trait; otherwise update the list in this test."
		);
	}

	/**
	 * Web routes and the methods they declare themselves.
	 *
	 * @return array<string, array{class-string, string[]}>
	 */
	public function provide_routes(): array {
		$cart_route_methods = array( 'get_args', 'get_path', 'get_path_regex', 'get_route_post_response' );

		return array(
			'Checkout'         => array(
				Checkout::class,
				array(
					'build_draft_route_response',
					'get_args',
					'get_path',
					'get_path_regex',
					'get_response',
					'get_route_post_response',
					'get_route_response',
					'get_route_update_response',
					'requires_nonce',
					'throw_if_customer_cart_without_customer_login',
					'update_session_from_request',
				),
			),
			'CartAddItem'      => array(
				CartAddItem::class,
				$cart_route_methods,
			),
			'CartUpdateItem'   => array(
				CartUpdateItem::class,
				$cart_route_methods,
			),
			'CartRemoveItem'   => array(
				CartRemoveItem::class,
				$cart_route_methods,
			),
			'CartApplyCoupon'  => array(
				CartApplyCoupon::class,
				$cart_route_methods,
			),
			'CartRemoveCoupon' => array(
				CartRemoveCoupon::class,
				$cart_route_methods,
			),
		);
	}
}
