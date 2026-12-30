<?php
/**
 * Class WC_Tax_Class_Lookup_Test file.
 *
 * @package WooCommerce\Tests\Includes
 */

declare( strict_types=1 );

/**
 * Tests for looking up and deleting tax classes by exact name, slug or ID.
 *
 * @see https://github.com/woocommerce/woocommerce/issues/71840
 */
class WC_Tax_Class_Lookup_Test extends WC_Unit_Test_Case {

	/**
	 * Set up test.
	 */
	public function setUp(): void {
		parent::setUp();

		WC_Tax::create_tax_class( '001' );
		WC_Tax::create_tax_class( '1' );
	}

	/**
	 * @testdox get_tax_class_by() matches names and slugs exactly, not as numbers.
	 *
	 * @testWith ["name"]
	 *           ["slug"]
	 *
	 * @param string $field The field to look up by.
	 */
	public function test_get_tax_class_by_matches_exactly( string $field ): void {
		$tax_class = WC_Tax::get_tax_class_by( $field, '1' );

		$this->assertIsArray( $tax_class, 'The class should be found.' );
		$this->assertSame( '1', $tax_class['slug'] );
	}

	/**
	 * @testdox get_tax_class_by() returns false when only a numerically equal class exists.
	 */
	public function test_get_tax_class_by_does_not_match_numerically_equal_value(): void {
		$this->assertFalse( WC_Tax::get_tax_class_by( 'name', '01' ) );
		$this->assertFalse( WC_Tax::get_tax_class_by( 'slug', '01' ) );
	}

	/**
	 * @testdox get_tax_class_by() still finds a class by its ID given as a number or a numeric string.
	 */
	public function test_get_tax_class_by_id_accepts_numeric_string(): void {
		$id = $this->get_tax_class_id( '1' );

		$by_int    = WC_Tax::get_tax_class_by( 'id', $id );
		$by_string = WC_Tax::get_tax_class_by( 'id', (string) $id );

		$this->assertIsArray( $by_int, 'The class should be found by an integer ID.' );
		$this->assertIsArray( $by_string, 'The class should be found by a numeric string ID.' );
		$this->assertSame( '1', $by_int['slug'] );
		$this->assertSame( '1', $by_string['slug'] );
	}

	/**
	 * @testdox A fractional ID matches no tax class, so nothing is deleted.
	 */
	public function test_fractional_id_matches_no_tax_class(): void {
		$id = $this->get_tax_class_id( '1' );

		$this->assertFalse( WC_Tax::get_tax_class_by( 'id', $id . '.9' ) );
		$this->assertWPError( WC_Tax::delete_tax_class_by( 'id', $id . '.9' ) );
		$this->assertContains( '1', WC_Tax::get_tax_class_slugs(), 'The class should not be deleted.' );
	}

	/**
	 * @testdox An ID that is not a whole number written in digits matches no tax class.
	 *
	 * @testWith ["%dE0"]
	 *           ["+%d"]
	 *           [" %d"]
	 *           ["%d "]
	 *           ["%d.0"]
	 *           ["-%d"]
	 *           [""]
	 *
	 * @param string $format sprintf() format applied to the ID.
	 */
	public function test_id_that_is_not_digits_matches_no_tax_class( string $format ): void {
		$id = sprintf( $format, $this->get_tax_class_id( '1' ) );

		$this->assertFalse( WC_Tax::get_tax_class_by( 'id', $id ) );
		$this->assertWPError( WC_Tax::delete_tax_class_by( 'id', $id ) );
		$this->assertContains( '1', WC_Tax::get_tax_class_slugs(), 'The class should not be deleted.' );
	}

	/**
	 * @testdox An ID with leading zeros still finds its tax class.
	 */
	public function test_id_with_leading_zeros_finds_its_tax_class(): void {
		$tax_class = WC_Tax::get_tax_class_by( 'id', '00' . $this->get_tax_class_id( '1' ) );

		$this->assertIsArray( $tax_class, 'The class should be found.' );
		$this->assertSame( '1', $tax_class['slug'] );
	}

	/**
	 * @testdox IDs made only of zeros match no tax class, not even a cached row without an ID.
	 *
	 * @testWith ["0"]
	 *           ["00"]
	 *           [0]
	 *
	 * @param string|int $id The ID to look up.
	 */
	public function test_zero_id_matches_no_tax_class( $id ): void {
		$row                    = new stdClass();
		$row->tax_rate_class_id = '';
		$row->name              = 'No ID';
		$row->slug              = 'no-id';
		wp_cache_set( 'tax-rate-classes', array( $row ), 'taxes' );

		$this->assertFalse( WC_Tax::get_tax_class_by( 'id', $id ) );
	}

	/**
	 * @testdox A cached row whose ID is an integer is found by its ID.
	 */
	public function test_cached_row_with_integer_id_is_found(): void {
		$row                    = new stdClass();
		$row->tax_rate_class_id = 42;
		$row->name              = 'Integer ID';
		$row->slug              = 'integer-id';
		wp_cache_set( 'tax-rate-classes', array( $row ), 'taxes' );

		$by_string = WC_Tax::get_tax_class_by( 'id', '42' );
		$by_int    = WC_Tax::get_tax_class_by( 'id', 42 );

		$this->assertIsArray( $by_string, 'The class should be found by a string ID.' );
		$this->assertIsArray( $by_int, 'The class should be found by an integer ID.' );
		$this->assertSame( 'integer-id', $by_string['slug'] );
		$this->assertSame( 'integer-id', $by_int['slug'] );
	}

	/**
	 * @testdox Values that are neither strings nor integers match no tax class.
	 *
	 * @testWith ["name", true]
	 *           ["slug", true]
	 *           ["id", true]
	 *           ["name", 1.0]
	 *           ["name", null]
	 *
	 * @param string $field The field to look up by.
	 * @param mixed  $item  The value to look up.
	 */
	public function test_value_that_is_not_string_or_int_matches_no_tax_class( string $field, $item ): void {
		$this->assertFalse( WC_Tax::get_tax_class_by( $field, $item ) );
	}

	/**
	 * @testdox Deleting a class by name leaves a class whose name differs only in case, and its rates, alone.
	 */
	public function test_delete_by_name_keeps_class_differing_in_case(): void {
		global $wpdb;

		WC_Tax::create_tax_class( 'Reduced', 'reduced-upper' );
		WC_Tax::create_tax_class( 'reduced', 'reduced-lower' );
		$rate_upper = $this->insert_rate( 'reduced-upper' );
		$rate_lower = $this->insert_rate( 'reduced-lower' );

		$this->assertTrue( WC_Tax::delete_tax_class_by( 'name', 'reduced' ) );

		$slugs           = WC_Tax::get_tax_class_slugs();
		$remaining_rates = $wpdb->get_col( "SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates" );
		$this->assertContains( 'reduced-upper', $slugs, 'The class named Reduced should be kept.' );
		$this->assertNotContains( 'reduced-lower', $slugs, 'The class named reduced should be deleted.' );
		$this->assertContains( (string) $rate_upper, $remaining_rates, 'The rate of the class named Reduced should be kept.' );
		$this->assertNotContains( (string) $rate_lower, $remaining_rates, 'The rate of the deleted class should be removed.' );
	}

	/**
	 * @testdox Large neighbouring IDs each find their own tax class.
	 *
	 * Guards against comparing IDs as floats, which cannot tell these two apart. The rows are seeded
	 * into the cache rather than the table, because InnoDB does not roll back AUTO_INCREMENT, and
	 * IDs this large would carry over into every later test.
	 */
	public function test_large_adjacent_ids_find_their_own_tax_class(): void {
		$ids  = array(
			'a' => '9007199254740992',
			'b' => '9007199254740993',
		);
		$rows = array();
		foreach ( $ids as $suffix => $id ) {
			$row                    = new stdClass();
			$row->tax_rate_class_id = $id;
			$row->name              = 'Large ' . $suffix;
			$row->slug              = 'large-' . $suffix;
			$rows[]                 = $row;
		}
		wp_cache_set( 'tax-rate-classes', $rows, 'taxes' );

		$first  = WC_Tax::get_tax_class_by( 'id', '9007199254740992' );
		$second = WC_Tax::get_tax_class_by( 'id', '9007199254740993' );

		$this->assertIsArray( $first, 'The first class should be found.' );
		$this->assertIsArray( $second, 'The second class should be found.' );
		$this->assertSame( 'large-a', $first['slug'] );
		$this->assertSame( 'large-b', $second['slug'] );
	}

	/**
	 * @testdox Deleting a tax class removes its own rates and leaves a numerically equal class and its rates alone.
	 *
	 * @testWith ["name"]
	 *           ["slug"]
	 *           ["id"]
	 *
	 * @param string $field The field to delete by.
	 */
	public function test_delete_tax_class_by_removes_only_its_own_rates( string $field ): void {
		global $wpdb;

		$rate_001 = $this->insert_rate( '001' );
		$rate_1   = $this->insert_rate( '1' );
		$item     = 'id' === $field ? $this->get_tax_class_id( '1' ) : '1';

		$this->assertTrue( WC_Tax::delete_tax_class_by( $field, $item ) );

		$remaining_rates = $wpdb->get_col( "SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates" );
		$this->assertContains( (string) $rate_001, $remaining_rates, 'The rate of the class named 001 should be kept.' );
		$this->assertNotContains( (string) $rate_1, $remaining_rates, 'The rate of the deleted class should be removed.' );
		$this->assertContains( '001', WC_Tax::get_tax_class_slugs(), 'The class named 001 should be kept.' );
		$this->assertNotContains( '1', WC_Tax::get_tax_class_slugs(), 'The class named 1 should be deleted.' );
	}

	/**
	 * Insert a tax rate in a tax class.
	 *
	 * @param string $slug The tax class slug.
	 *
	 * @return int The tax rate ID.
	 */
	private function insert_rate( string $slug ): int {
		return WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Tax ' . $slug,
				'tax_rate_priority' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => $slug,
			)
		);
	}

	/**
	 * Get the ID of a tax class.
	 *
	 * @param string $slug The tax class slug.
	 *
	 * @return int The tax class ID.
	 */
	private function get_tax_class_id( string $slug ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT tax_rate_class_id FROM {$wpdb->wc_tax_rate_classes} WHERE slug = %s", $slug ) );
	}
}
