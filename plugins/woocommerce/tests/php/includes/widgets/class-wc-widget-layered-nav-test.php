<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Widgets;

use ReflectionMethod;
use WC_Unit_Test_Case;
use WC_Widget_Layered_Nav;

/**
 * Tests for WC_Widget_Layered_Nav queried-term helpers.
 *
 * @package WooCommerce\Tests\Widgets
 */
class WC_Widget_Layered_Nav_Test extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var WC_Widget_Layered_Nav
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new WC_Widget_Layered_Nav();
	}

	/**
	 * Invoke a protected widget method.
	 *
	 * @param string $method Method name.
	 * @return mixed
	 */
	private function invoke( string $method ) {
		$reflection = new ReflectionMethod( $this->sut, $method );
		$reflection->setAccessible( true );
		return $reflection->invoke( $this->sut );
	}

	/**
	 * @testdox Should return the queried term taxonomy, ID, and slug.
	 */
	public function test_current_term_getters_return_queried_term_values(): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'name'     => 'Shirts',
				'slug'     => '42',
			)
		);

		$this->go_to( home_url( '/?product_cat=42' ) );

		$this->assertSame( 'product_cat', $this->invoke( 'get_current_taxonomy' ), 'A valid term archive should return its taxonomy.' );
		$this->assertSame( $term_id, $this->invoke( 'get_current_term_id' ), 'A valid term archive should return its term ID.' );
		$this->assertSame( 42, $this->invoke( 'get_current_term_slug' ), 'A valid term archive should return its term slug.' );
	}

	/**
	 * @testdox Should return empty values when the queried taxonomy term does not exist.
	 */
	public function test_current_term_getters_return_empty_values_for_missing_term(): void {
		$this->go_to( home_url( '/?s=shirt&product_cat=fake-category&post_type=product' ) );

		$this->assertSame( '', $this->invoke( 'get_current_taxonomy' ), 'A missing term should return an empty taxonomy.' );
		$this->assertSame( 0, $this->invoke( 'get_current_term_id' ), 'A missing term should return a zero term ID.' );
		$this->assertSame( 0, $this->invoke( 'get_current_term_slug' ), 'A missing term should return a zero term slug.' );
	}
}
