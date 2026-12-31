<?php
declare( strict_types = 1);

// phpcs:disable Squiz.Classes.ClassFileName.NoMatch -- backcompat nomenclature.

/**
 * Tests for wc-rest-functions.php.
 * Class WC_Rest_Functions_Test.
 */
class WCRestFunctionsTest extends WC_REST_Unit_Test_Case {

	/**
	 * Set up test environment before each test
	 */
	public function setUp(): void {
		parent::setUp();

		$GLOBALS['wp']             = new stdClass(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wp']->query_vars = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Clean up after each test
	 */
	public function tearDown(): void {
		parent::tearDown();

		unset( $GLOBALS['wp'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * @testDox All namespaces are loaded for unknown path.
	 */
	public function test_wc_rest_should_load_namespace_unknown() {
		$this->assertTrue( wc_rest_should_load_namespace( 'wc/v1', 'wc/unknown' ) );
		$this->assertTrue( wc_rest_should_load_namespace( 'wc-analytics', 'wc/unknown' ) );
		$this->assertTrue( wc_rest_should_load_namespace( 'wc-telemetry', 'wc/unknown' ) );
		$this->assertTrue( wc_rest_should_load_namespace( 'wc-random', 'wc/unknown' ) );
	}

	/**
	 * @testDox Only required namespace is loaded for known path.
	 */
	public function test_wc_rest_should_load_namespace_known() {
		$this->assertFalse( wc_rest_should_load_namespace( 'wc/v1', 'wc/v2' ) );
		$this->assertFalse( wc_rest_should_load_namespace( 'wc-analytics', 'wc/v2' ) );
		$this->assertTrue( wc_rest_should_load_namespace( 'wc/v2', 'wc/v2' ) );
	}

	/**
	 * @testdox A request to the internal POS namespace loads that namespace only, and other known namespaces do not load it.
	 */
	public function test_wc_rest_should_load_namespace_pos(): void {
		$this->assertTrue( wc_rest_should_load_namespace( 'wc/internal/pos/v1', 'wc/internal/pos/v1/cart' ) );
		$this->assertFalse( wc_rest_should_load_namespace( 'wc/v3', 'wc/internal/pos/v1/cart' ) );
		$this->assertFalse( wc_rest_should_load_namespace( 'wc/store', 'wc/internal/pos/v1/cart' ) );
		$this->assertFalse( wc_rest_should_load_namespace( 'wc/internal/pos/v1', 'wc/v3/orders' ) );
		$this->assertTrue( wc_rest_should_load_namespace( 'wc/internal/pos/v1', 'wp/v2/posts' ), 'A route outside the known namespaces loads every namespace.' );
	}

	/**
	 * @testDox Test wc_rest_should_load_namespace known works with preload.
	 */
	public function test_wc_rest_should_load_namespace_known_works_with_preload() {
		$memo = rest_preload_api_request( array(), '/wc/store/v1/cart' );
		$this->assertArrayHasKey( '/wc/store/v1/cart', $memo );
	}

	/**
	 * @testDox Test wc_rest_should_load_namespace filter.
	 */
	public function test_wc_rest_should_load_namespace_filter() {
		$this->assertFalse( wc_rest_should_load_namespace( 'wc/v1', 'wc/v2' ) );
		add_filter( 'wc_rest_should_load_namespace', '__return_true' );
		$this->assertTrue( wc_rest_should_load_namespace( 'wc/v1', 'wc/v2' ) );
	}
}
