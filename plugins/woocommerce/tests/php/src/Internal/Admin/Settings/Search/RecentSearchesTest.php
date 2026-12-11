<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Internal\Admin\Settings\Search\RecentSearches;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchOptions;
use WC_Unit_Test_Case;

/**
 * Tests for the RecentSearches class.
 */
class RecentSearchesTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var RecentSearches
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->sut = new RecentSearches();
		$this->sut->init( new SearchOptions() );
	}

	/**
	 * Add several searches.
	 *
	 * @param string ...$searches The searches, oldest first.
	 */
	private function add( string ...$searches ): void {
		foreach ( $searches as $search ) {
			$this->sut->add( $search );
		}
	}

	/**
	 * @testdox Should keep the most recent searches first, without repeating them.
	 */
	public function test_order_and_repeats(): void {
		$this->add( 'tax', 'shipping', 'Tax', 'emails' );

		$this->assertSame( array( 'emails', 'Tax', 'shipping' ), $this->sut->get() );
	}

	/**
	 * @testdox Should keep only as many searches as the option says.
	 */
	public function test_limit(): void {
		update_option( SearchOptions::RECENT_SEARCHES_OPTION, '2' );

		$this->add( 'tax', 'shipping', 'emails' );
		update_option( SearchOptions::RECENT_SEARCHES_OPTION, '5' );

		$this->assertSame( array( 'emails', 'shipping' ), $this->sut->get() );
	}

	/**
	 * @testdox Should neither keep nor return searches when the option is zero.
	 */
	public function test_turned_off(): void {
		$this->add( 'tax' );
		update_option( SearchOptions::RECENT_SEARCHES_OPTION, '0' );
		$this->add( 'shipping' );

		$this->assertSame( array(), $this->sut->get() );
		update_option( SearchOptions::RECENT_SEARCHES_OPTION, '5' );
		$this->assertSame( array( 'tax' ), $this->sut->get() );
	}

	/**
	 * @testdox Should tidy the spaces of a search, and leave out empty and very long ones.
	 */
	public function test_cleaning(): void {
		$this->add( "  lost \t password ", '   ', str_repeat( 'a', 101 ) );

		$this->assertSame( array( 'lost password' ), $this->sut->get() );
	}

	/**
	 * @testdox Should forget the searches of the current user when cleared.
	 */
	public function test_clear(): void {
		$this->add( 'tax', 'shipping' );

		$this->sut->clear();

		$this->assertSame( array(), $this->sut->get() );
	}

	/**
	 * @testdox Should keep separate searches for each user.
	 */
	public function test_per_user(): void {
		$this->add( 'tax' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( array(), $this->sut->get() );
	}

	/**
	 * @testdox Should take searches that only differ in the case of accented letters as the same one.
	 */
	public function test_accented_repeats(): void {
		$this->add( 'ENVÍO', 'tax', 'envío' );

		$this->assertSame( array( 'envío', 'tax' ), $this->sut->get() );
	}
}
