<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Utilities\RouteUtils;
use WC_Unit_Test_Case;

/**
 * Tests for Store API route identification.
 */
class RouteUtilsTest extends WC_Unit_Test_Case {
	/**
	 * @testdox Should identify only paths starting with the Store API namespace.
	 * @dataProvider store_api_route_provider
	 *
	 * @param string $route Route to check.
	 * @param bool   $expected Whether the route belongs to the Store API.
	 */
	public function test_is_store_api_route( string $route, bool $expected ): void {
		$this->assertSame( $expected, RouteUtils::is_store_api_route( $route ), 'Unexpected Store API classification for: ' . $route );
	}

	/**
	 * Provides routes and inputs that must not spoof the namespace.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public function store_api_route_provider(): array {
		return array(
			'cart'                     => array( '/wc/store/v1/cart', true ),
			'batch'                    => array( '/wc/store/v1/batch', true ),
			'unversioned'              => array( '/wc/store/cart', true ),
			'mixed case'               => array( '/WC/STORE/v1/cart', true ),
			'query on Store API route' => array( '/wc/store/v1/cart?redirect=/wp/v2/posts', true ),
			'fragment on Store route'  => array( '/wc/store/v1/cart#/wp/v2/posts', true ),
			'empty'                    => array( '', false ),
			'other namespace'          => array( '/wp/v2/posts', false ),
			'UCP'                      => array( '/wc/ucp/v1/catalog/search', false ),
			'namespace in query'       => array( '/wp/v2/posts?route=/wc/store/v1/cart', false ),
			'query only'               => array( '?rest_route=/wc/store/v1/cart', false ),
			'namespace in fragment'    => array( '/wp/v2/posts#/wc/store/v1/cart', false ),
			'fragment only'            => array( '#/wc/store/v1/cart', false ),
			'namespace later in path'  => array( '/other/wc/store/v1/cart', false ),
			'REST URL prefix'          => array( '/wp-json/wc/store/v1/cart', false ),
			'relative path'            => array( 'wc/store/v1/cart', false ),
			'partial namespace'        => array( '/wc/storefront/v1/cart', false ),
			'missing boundary'         => array( '/wc/store', false ),
			'absolute URL'             => array( 'https://example.com/wc/store/v1/cart', false ),
			'protocol-relative URL'    => array( '//example.com/wc/store/v1/cart', false ),
			'host resembling route'    => array( '//wc/store/v1/cart', false ),
			'encoded separators'       => array( '/wc%2fstore%2fv1/cart', false ),
			'encoded namespace query'  => array( '/other?route=%2fwc%2fstore%2fv1/cart', false ),
			'malformed URL'            => array( 'http://[', false ),
		);
	}
}
