<?php

/**
 * class WC_REST_Taxes_Controller_Tests.
 * Taxes Controller tests for V3 REST API.
 */
class WC_REST_Taxes_Controller_Tests extends WC_REST_Unit_Test_Case {

	/**
	 * Route args list the tax classes that exist at registration, and tests create new ones.
	 *
	 * @var bool
	 */
	protected static $reuse_rest_server = false;

	/**
	 * Runs before any test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->user = $this->factory->user->create(
			array(
				'role' => 'administrator',
			)
		);
	}

	/**
	 * @testdox A tax class completes its V3 create, read, list, unsupported update, and delete lifecycle.
	 */
	public function test_tax_class_crud_lifecycle(): void {
		wp_set_current_user( $this->user );

		$class_name = 'Lifecycle Class';
		$class_slug = sanitize_title( $class_name );
		$expected   = array(
			'name' => $class_name,
			'slug' => $class_slug,
		);

		$response = $this->do_rest_request( 'taxes/classes', 'POST', array( 'name' => $class_name ) );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( $expected, $response->get_data() );
		$this->assertSame( $expected, WC_Tax::get_tax_class_by( 'slug', $class_slug ) );

		$response = $this->do_rest_get_request( 'taxes/classes/' . $class_slug );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $response->get_data() );
		$this->assertSame( $expected, array_intersect_key( $response->get_data()[0], $expected ) );

		$response = $this->do_rest_get_request( 'taxes/classes' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $class_slug, wp_list_pluck( $response->get_data(), 'slug' ) );

		$response = $this->do_rest_request( 'taxes/classes/' . $class_slug, 'PUT', array( 'name' => 'Unsupported update' ) );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'rest_no_route', $response->get_data()['code'] );

		$response = $this->do_rest_request( 'taxes/classes/' . $class_slug, 'DELETE', array( 'force' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $class_slug, $response->get_data()['slug'] );
		$this->assertFalse( WC_Tax::get_tax_class_by( 'slug', $class_slug ) );

		$response = $this->do_rest_get_request( 'taxes/classes/' . $class_slug );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_tax_class_invalid_slug', $response->get_data()['code'] );
	}

	/**
	 * @testdox A tax rate completes its V3 CRUD lifecycle and every read reflects the persisted rate.
	 */
	public function test_tax_rate_crud_lifecycle(): void {
		global $wpdb;

		wp_set_current_user( $this->user );

		$class_slug = WC_Tax::create_tax_class( 'Lifecycle Rate Class' )['slug'];

		$response = $this->do_rest_request(
			'taxes',
			'POST',
			array(
				'country'   => 'US',
				'state'     => 'CA',
				'cities'    => array( 'Los Angeles' ),
				'postcodes' => array( '90001' ),
				'rate'      => '4.25',
				'name'      => 'State Tax',
				'shipping'  => false,
				'order'     => 3,
				'class'     => $class_slug,
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$data     = $response->get_data();
		$rate_id  = $data['id'];
		$expected = array(
			'id'        => $rate_id,
			'country'   => 'US',
			'state'     => 'CA',
			'postcode'  => '90001',
			'city'      => 'LOS ANGELES',
			'rate'      => '4.2500',
			'name'      => 'State Tax',
			'priority'  => 1,
			'compound'  => false,
			'shipping'  => false,
			'order'     => 3,
			'class'     => $class_slug,
			'postcodes' => array( '90001' ),
			'cities'    => array( 'LOS ANGELES' ),
		);
		$this->assertIsInt( $rate_id );
		$this->assertSame( $expected, array_intersect_key( $data, $expected ) );

		$response = $this->do_rest_get_request( 'taxes/' . $rate_id );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, array_intersect_key( $response->get_data(), $expected ) );

		$response = $this->do_rest_get_request( 'taxes' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $rate_id, wp_list_pluck( $response->get_data(), 'id' ) );

		$response = $this->do_rest_request(
			'taxes/' . $rate_id,
			'PUT',
			array(
				'rate'     => '5.5',
				'name'     => 'Updated Tax',
				'priority' => 2,
				'compound' => true,
				'shipping' => true,
				'order'    => 8,
			)
		);
		$expected = array(
			'id'       => $rate_id,
			'rate'     => '5.5000',
			'name'     => 'Updated Tax',
			'priority' => 2,
			'compound' => true,
			'shipping' => true,
			'order'    => 8,
			'class'    => $class_slug,
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, array_intersect_key( $response->get_data(), $expected ) );

		$response = $this->do_rest_get_request( 'taxes/' . $rate_id );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, array_intersect_key( $response->get_data(), $expected ) );

		$response = $this->do_rest_request( 'taxes/' . $rate_id, 'DELETE', array( 'force' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $rate_id, $response->get_data()['id'] );
		$this->assertNull( WC_Tax::_get_tax_rate( $rate_id ) );
		$remaining_locations = $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rate_locations WHERE tax_rate_id = %d", $rate_id )
		);
		$this->assertSame( '0', $remaining_locations );

		$response = $this->do_rest_get_request( 'taxes/' . $rate_id );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_id', $response->get_data()['code'] );
	}

	/**
	 * @testdox Two tax rates complete V3 batch create, update, and delete lifecycles in order.
	 */
	public function test_tax_rate_batch_lifecycle(): void {
		wp_set_current_user( $this->user );

		$class_slug = WC_Tax::create_tax_class( 'Batch Class' )['slug'];

		$response = $this->do_rest_request(
			'taxes/batch',
			'POST',
			array(
				'create' => array(
					array(
						'country' => 'US',
						'state'   => 'NY',
						'rate'    => '4.1',
						'name'    => 'Batch One',
						'order'   => 1,
						'class'   => $class_slug,
					),
					array(
						'country' => 'CA',
						'state'   => 'BC',
						'rate'    => '6.2',
						'name'    => 'Batch Two',
						'order'   => 2,
						'class'   => $class_slug,
					),
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$created  = $response->get_data()['create'];
		$rate_ids = wp_list_pluck( $created, 'id' );
		$this->assertCount( 2, array_unique( $rate_ids ) );
		$this->assertContainsOnly( 'int', $rate_ids );
		$this->assertSame( array( 'Batch One', 'Batch Two' ), wp_list_pluck( $created, 'name' ) );
		$this->assertSame( array( '4.1000', '6.2000' ), wp_list_pluck( $created, 'rate' ) );
		$this->assertSame( array( $class_slug, $class_slug ), wp_list_pluck( $created, 'class' ) );

		$response = $this->do_rest_request(
			'taxes/batch',
			'POST',
			array(
				'update' => array(
					array(
						'id'    => $rate_ids[0],
						'rate'  => '4.1111',
						'name'  => 'Batch One Updated',
						'order' => 7,
					),
					array(
						'id'       => $rate_ids[1],
						'rate'     => '6.2222',
						'name'     => 'Batch Two Updated',
						'priority' => 3,
					),
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$updated = $response->get_data()['update'];
		$this->assertSame( $rate_ids, wp_list_pluck( $updated, 'id' ) );
		$this->assertSame( array( '4.1111', '6.2222' ), wp_list_pluck( $updated, 'rate' ) );
		$this->assertSame( array( 'Batch One Updated', 'Batch Two Updated' ), wp_list_pluck( $updated, 'name' ) );
		$this->assertSame( 7, $updated[0]['order'] );
		$this->assertSame( 3, $updated[1]['priority'] );

		foreach ( $rate_ids as $index => $rate_id ) {
			$response = $this->do_rest_get_request( 'taxes/' . $rate_id );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $updated[ $index ]['rate'], $response->get_data()['rate'] );
			$this->assertSame( $updated[ $index ]['name'], $response->get_data()['name'] );
		}

		$response = $this->do_rest_request( 'taxes/batch', 'POST', array( 'delete' => $rate_ids ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $rate_ids, wp_list_pluck( $response->get_data()['delete'], 'id' ) );

		foreach ( $rate_ids as $rate_id ) {
			$this->assertNull( WC_Tax::_get_tax_rate( $rate_id ) );
			$this->assertSame( 404, $this->do_rest_get_request( 'taxes/' . $rate_id )->get_status() );
		}
	}

	/**
	 * Data provider for test_can_create_and_update_tax_rates_with_multiple_cities_and_postcodes.
	 *
	 * @return array
	 */
	public function data_provider_for_test_can_create_and_update_tax_rates_with_multiple_cities_and_postcodes() {
		return array(
			array(
				array(
					'city'     => 'Osaka;Kyoto;Kobe',
					'postcode' => '5555;7777;8888',
				),
				'create',
			),
			array(
				array(
					'cities'    => array(
						'Osaka',
						'Kyoto',
						'Kobe',
					),
					'postcodes' => array(
						'5555',
						'7777',
						'8888',
					),
				),
				'create',
			),
			array(
				array(
					'city'     => 'Osaka;Kyoto;Kobe',
					'postcode' => '5555;7777;8888',
				),
				'update',
			),
			array(
				array(
					'cities'    => array(
						'Osaka',
						'Kyoto',
						'Kobe',
					),
					'postcodes' => array(
						'5555',
						'7777',
						'8888',
					),
				),
				'update',
			),
		);
	}

	/**
	 * @testdox It is possible to create or update a tax rate passing either "city"/"postcode" (strings) or "cities"/"postcodes" (arrays) fields.
	 *
	 * @dataProvider data_provider_for_test_can_create_and_update_tax_rates_with_multiple_cities_and_postcodes
	 *
	 * @param array  $request_body The body for the REST request.
	 * @param string $action The action to perform, 'create' or 'update'.
	 */
	public function test_can_create_and_update_tax_rates_with_multiple_cities_and_postcodes( $request_body, $action ) {
		global $wpdb;

		wp_set_current_user( $this->user );

		if ( 'create' === $action ) {
			$tax_rate_id = null;

			$request_body = array_merge(
				$request_body,
				array(
					'country' => 'JP',
					'rate'    => '1',
					'name'    => 'Fake Tax',
				)
			);

			$verb           = 'POST';
			$url            = 'taxes';
			$success_status = 201;
		} else {
			$tax_rate_id = WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country' => 'JP',
					'tax_rate'         => '1',
					'tax_rate_name'    => 'Fake Tax',
				)
			);

			WC_Tax::_update_tax_rate_cities( $tax_rate_id, 'Tokyo' );
			WC_Tax::_update_tax_rate_postcodes( $tax_rate_id, '0000' );

			$verb           = 'PUT';
			$url            = 'taxes/' . $tax_rate_id;
			$success_status = 200;
		}

		$response = $this->do_rest_request( $url, $verb, $request_body );
		$this->assertEquals( $success_status, $response->get_status() );
		if ( ! $tax_rate_id ) {
			$tax_rate_id = $response->get_data()['id'];
		}

		$data = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT location_type, GROUP_CONCAT(location_code SEPARATOR ';') as items
						FROM {$wpdb->prefix}woocommerce_tax_rate_locations
						WHERE tax_rate_id=%d
						GROUP BY location_type",
				$tax_rate_id
			),
			OBJECT_K
		);

		$this->assertEquals( 'OSAKA;KYOTO;KOBE', $data['city']->items );
		$this->assertEquals( '5555;7777;8888', $data['postcode']->items );
	}

	/**
	 * @testdox The response for tax rate(s) includes the "city"/"postcode" (strings) and "cities"/"postcodes" (arrays) fields.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $request_one True to request only one tax, false to request all the taxes.
	 */
	public function test_get_tax_response_includes_cities_and_postcodes_as_arrays( $request_one ) {
		wp_set_current_user( $this->user );

		$tax_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'JP',
				'tax_rate'         => '1',
				'tax_rate_name'    => 'Fake Tax',
			)
		);

		WC_Tax::_update_tax_rate_cities( $tax_id, 'Osaka;Kyoto;Kobe' );
		WC_Tax::_update_tax_rate_postcodes( $tax_id, '5555;7777;8888' );

		if ( $request_one ) {
			$response = $this->do_rest_get_request( 'taxes/' . $tax_id );
		} else {
			$response = $this->do_rest_get_request( 'taxes' );
		}

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		if ( ! $request_one ) {
			$data = current( $data );
		}

		$this->assertEquals( 'KOBE', $data['city'] );
		$this->assertEquals( '8888', $data['postcode'] );
		$this->assertEquals( array( 'OSAKA', 'KYOTO', 'KOBE' ), $data['cities'] );
		$this->assertEquals( array( '5555', '7777', '8888' ), $data['postcodes'] );
	}

	/**
	 * @testdox The response of a REST API request for taxes can be sorted by priority.
	 *
	 * @testWith ["asc"]
	 *           ["desc"]
	 *
	 * @param string $order_type Sort type, 'asc' or 'desc'.
	 */
	public function test_get_tax_response_can_be_sorted_by_priority( $order_type ) {
		wp_set_current_user( $this->user );

		$tax_id_1 = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'JP',
				'tax_rate'          => '1',
				'tax_rate_priority' => 1,
				'tax_rate_name'     => 'Fake Tax 1',
			)
		);
		$tax_id_3 = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'JP',
				'tax_rate'          => '1',
				'tax_rate_priority' => 3,
				'tax_rate_name'     => 'Fake Tax 3',
			)
		);
		$tax_id_2 = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'JP',
				'tax_rate'          => '1',
				'tax_rate_priority' => 2,
				'tax_rate_name'     => 'Fake Tax 2',
			)
		);

		$response = $this->do_rest_get_request(
			'taxes',
			array(
				'orderby' => 'priority',
				'order'   => $order_type,
			)
		);

		$this->assertEquals( 200, $response->get_status() );
		$data = array_values( $response->get_data() );
		$ids  = array_map(
			function ( $item ) {
				return $item['id'];
			},
			$data
		);

		if ( 'asc' === $order_type ) {
			$expected = array( $tax_id_1, $tax_id_2, $tax_id_3 );
		} else {
			$expected = array( $tax_id_3, $tax_id_2, $tax_id_1 );
		}
		$this->assertEquals( $expected, $ids );
	}

	/**
	 * @testdox Tax rates can be queries filtering by tax class.
	 *
	 * @testWith ["standard"]
	 *           ["reduced-rate"]
	 *           ["zero-rate"]
	 *
	 * @param string $class The tax class name to try getting the taxes for.
	 */
	public function test_can_get_taxes_filtering_by_class( $class ) {
		wp_set_current_user( $this->user );

		$classes = array( 'standard', 'reduced-rate', 'zero-rate' );

		$tax_ids_by_class = array();
		foreach ( $classes as $class ) {
			$tax_id                     = WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'JP',
					'tax_rate'          => '1',
					'tax_rate_priority' => 1,
					'tax_rate_name'     => 'Fake Tax',
					'tax_rate_class'    => $class,
				)
			);
			$tax_ids_by_class[ $class ] = $tax_id;
		}

		$response = $this->do_rest_get_request(
			'taxes',
			array(
				'class' => $class,
			)
		);

		$this->assertEquals( 200, $response->get_status() );
		$data = array_values( $response->get_data() );
		$ids  = array_map(
			function ( $item ) {
				return $item['id'];
			},
			$data
		);

		$this->assertEquals( array( $tax_ids_by_class[ $class ] ), $ids );
	}

	/**
	 * @testdox Tax rates with non-Latin characters in tax class names are properly created and associated with the correct class.
	 */
	public function test_can_create_tax_rate_with_non_latin_tax_class() {
		wp_set_current_user( $this->user );

		$tax_class_name = '∑';
		$tax_class_slug = WC_Tax::create_tax_class( $tax_class_name )['slug'];

		$controller = new WC_REST_Taxes_V1_Controller();
		$request    = new WP_REST_Request( 'POST', '/wc/v1/taxes' );
		$request->set_body_params(
			array(
				'class' => $tax_class_slug,
			)
		);

		$response    = $controller->create_item( $request );
		$tax_rate_id = $response->get_data()['id'];

		$tax_rate = WC_Tax::_get_tax_rate( $tax_rate_id );
		$this->assertEquals( $tax_class_slug, $tax_rate['tax_rate_class'] );

		WC_Tax::_delete_tax_rate( $tax_rate_id );
		WC_Tax::delete_tax_class_by( 'slug', $tax_class_slug );
	}

	/**
	 * @testdox A tax rate takes its class as the stored slug or as the unencoded class name.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $send_name Send the class name instead of its stored slug.
	 */
	public function test_can_create_tax_rate_with_either_form_of_tax_class( bool $send_name ) {
		wp_set_current_user( $this->user );

		$name = 'Εσόδων';
		$slug = WC_Tax::create_tax_class( $name )['slug'];

		$response = $this->do_rest_post_request(
			'taxes',
			array(
				'country' => 'GR',
				'rate'    => '24',
				'name'    => 'VAT',
				'class'   => $send_name ? $name : $slug,
			)
		);

		$this->assertEquals( 201, $response->get_status(), 'Both forms of the tax class should be accepted.' );
		$this->assertSame(
			$slug,
			WC_Tax::_get_tax_rate( $response->get_data()['id'] )['tax_rate_class'],
			'The rate should be stored in that class rather than falling back to standard.'
		);
	}

	/**
	 * @testdox An update moves a rate into the class named by its slug, its name or its encoded name.
	 *
	 * @testWith ["slug"]
	 *           ["name"]
	 *           ["encoded"]
	 *
	 * @param string $form Which spelling of the class to send.
	 */
	public function test_can_update_tax_rate_with_either_form_of_tax_class( string $form ) {
		wp_set_current_user( $this->user );

		$name = 'Εσόδων';
		$slug = WC_Tax::create_tax_class( $name )['slug'];
		$map  = array(
			'slug'    => $slug,
			'name'    => $name,
			'encoded' => rawurlencode( $name ),
		);

		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'GR',
				'tax_rate'         => '24.0000',
				'tax_rate_name'    => 'VAT',
				'tax_rate_class'   => '',
			)
		);

		$response = $this->do_rest_request( 'taxes/' . $rate_id, 'PUT', array( 'class' => $map[ $form ] ) );

		$this->assertEquals( 200, $response->get_status(), 'The update should be accepted.' );
		$this->assertSame(
			$slug,
			WC_Tax::_get_tax_rate( $rate_id )['tax_rate_class'],
			'The rate should move into that class rather than falling back to standard.'
		);
	}

	/**
	 * @testdox A batch create files a rate under the class named by its slug, its name or its encoded name.
	 *
	 * The batch handler calls the create handler itself, so none of the argument callbacks the
	 * single routes rely on have run by the time the class is stored. Batch stays looser than a
	 * single request for a value that names no class, which this does not cover.
	 *
	 * @testWith ["slug"]
	 *           ["name"]
	 *           ["encoded"]
	 *
	 * @param string $form Which spelling of the class to send.
	 */
	public function test_batch_create_files_a_rate_under_the_named_tax_class( string $form ) {
		wp_set_current_user( $this->user );

		$name = 'Εσόδων';
		$slug = WC_Tax::create_tax_class( $name )['slug'];
		$map  = array(
			'slug'    => $slug,
			'name'    => $name,
			'encoded' => rawurlencode( $name ),
		);

		$response = $this->do_rest_post_request(
			'taxes/batch',
			array(
				'create' => array(
					array(
						'country' => 'GR',
						'rate'    => '24',
						'name'    => 'VAT',
						'class'   => $map[ $form ],
					),
					array(
						'country' => 'CY',
						'rate'    => '19',
						'name'    => 'VAT',
						'class'   => $map[ $form ],
					),
				),
			)
		);

		$this->assertEquals( 200, $response->get_status(), 'The batch request should succeed.' );

		foreach ( $response->get_data()['create'] as $created ) {
			$this->assertArrayNotHasKey( 'error', $created, 'The item should be created rather than refused.' );
			$this->assertSame(
				$slug,
				WC_Tax::_get_tax_rate( $created['id'] )['tax_rate_class'],
				'Batch should file every rate under the named class, as a single request does.'
			);
		}
	}

	/**
	 * @testdox A batch update moves a rate into the class named by its encoded name.
	 */
	public function test_batch_update_moves_a_rate_into_the_named_tax_class() {
		wp_set_current_user( $this->user );

		$name    = 'Εσόδων';
		$slug    = WC_Tax::create_tax_class( $name )['slug'];
		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'GR',
				'tax_rate'         => '24.0000',
				'tax_rate_name'    => 'VAT',
				'tax_rate_class'   => '',
			)
		);

		$response = $this->do_rest_post_request(
			'taxes/batch',
			array(
				'update' => array(
					array(
						'id'    => $rate_id,
						'class' => rawurlencode( $name ),
					),
				),
			)
		);

		$this->assertEquals( 200, $response->get_status(), 'The batch request should succeed.' );
		$this->assertArrayNotHasKey( 'error', $response->get_data()['update'][0], 'The item should be updated rather than refused.' );
		$this->assertSame(
			$slug,
			WC_Tax::_get_tax_rate( $rate_id )['tax_rate_class'],
			'A batch update should move the rate into the named class too.'
		);
	}

	/**
	 * @testdox A tax rate takes a tax class name with Latin accents, instead of falling back to standard.
	 */
	public function test_can_create_tax_rate_with_accented_tax_class_name() {
		wp_set_current_user( $this->user );

		$slug = WC_Tax::create_tax_class( 'Café' )['slug'];
		$this->assertSame( 'cafe', $slug, 'An accented Latin name loses its accents in the slug.' );

		$response = $this->do_rest_post_request(
			'taxes',
			array(
				'country' => 'FR',
				'rate'    => '20',
				'name'    => 'TVA',
				'class'   => 'Café',
			)
		);

		$this->assertEquals( 201, $response->get_status(), 'An accented class name should be accepted.' );
		$this->assertSame(
			'cafe',
			WC_Tax::_get_tax_rate( $response->get_data()['id'] )['tax_rate_class'],
			'The rate should land in that class rather than falling back to standard.'
		);
	}

	/**
	 * @testdox A tax rate refuses a tax class the store does not have.
	 */
	public function test_cannot_create_tax_rate_with_unknown_tax_class() {
		wp_set_current_user( $this->user );

		$response = $this->do_rest_post_request(
			'taxes',
			array(
				'country' => 'GR',
				'rate'    => '24',
				'name'    => 'VAT',
				'class'   => 'no-such-class',
			)
		);

		$this->assertEquals( 400, $response->get_status(), 'An unknown tax class should be refused.' );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'], 'The refusal should name the invalid parameter.' );
		$this->assertStringContainsString( 'Use one of:', $response->get_data()['data']['params']['class'], 'The refusal should name the classes the store has.' );
	}

	/**
	 * @testdox An array sent as the tax class is refused rather than raising an error.
	 */
	public function test_array_sent_as_tax_class_is_refused() {
		wp_set_current_user( $this->user );

		$response = $this->do_rest_post_request(
			'taxes',
			array(
				'country' => 'GR',
				'rate'    => '24',
				'name'    => 'VAT',
				'class'   => array( 'reduced-rate' ),
			)
		);

		$this->assertEquals( 400, $response->get_status(), 'An array does not name a tax class.' );
	}

	/**
	 * @testdox A tax class sent as a list in the query string is refused, even when the body sends a valid one.
	 *
	 * REST resolves one value to validate, but sanitizes the value from every source it arrived in.
	 */
	public function test_tax_class_list_in_the_query_string_is_refused() {
		wp_set_current_user( $this->user );

		$request = new WP_REST_Request( 'POST', '/wc/v3/taxes' );
		$request->set_query_params( array( 'class' => array( 'x' ) ) );
		$request->set_body_params(
			array(
				'country' => 'GR',
				'rate'    => '24',
				'name'    => 'VAT',
				'class'   => 'standard',
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status(), 'A list from any source should be refused rather than raising an error.' );
	}

	/**
	 * @testdox A null tax class is taken as absent, so the rate lands in the standard class.
	 *
	 * Core casts a null to '' for a string argument, and clients that marshal an unset optional
	 * field as an explicit null rely on that.
	 */
	public function test_null_tax_class_in_the_body_is_taken_as_absent() {
		wp_set_current_user( $this->user );

		$request = new WP_REST_Request( 'POST', '/wc/v3/taxes' );
		$request->set_query_params( array( 'class' => 'Reduced rate' ) );
		$request->add_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'country' => 'GR',
					'rate'    => '24',
					'name'    => 'VAT',
					'class'   => null,
				)
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 201, $response->get_status(), 'A null should be taken as absent rather than refused.' );
		$this->assertSame(
			'',
			WC_Tax::_get_tax_rate( $response->get_data()['id'] )['tax_rate_class'],
			'The rate should land in the standard class, as it does without this change.'
		);
	}

	/**
	 * @testdox The published enum lists the stored slugs, and a class name outside it is still accepted.
	 *
	 * Dropping the explicit sanitize callback would let WordPress re-validate the argument against
	 * the schema and enforce the enum again, which would undo support for class names.
	 */
	public function test_tax_class_outside_the_published_enum_is_accepted() {
		wp_set_current_user( $this->user );

		$name = 'Εσόδων';
		$slug = WC_Tax::create_tax_class( $name )['slug'];

		$schema = $this->server->dispatch( new WP_REST_Request( 'OPTIONS', '/wc/v3/taxes' ) )->get_data();
		$enum   = $schema['schema']['properties']['class']['enum'];

		$this->assertContains( $slug, $enum, 'The enum should publish the stored slug.' );
		$this->assertNotContains( $name, $enum, 'The enum should publish slugs only, not class names.' );

		$response = $this->do_rest_post_request(
			'taxes',
			array(
				'country' => 'GR',
				'rate'    => '24',
				'name'    => 'VAT',
				'class'   => $name,
			)
		);

		$this->assertEquals( 201, $response->get_status(), 'A class name outside the enum should still be accepted.' );
		$this->assertSame(
			$slug,
			WC_Tax::_get_tax_rate( $response->get_data()['id'] )['tax_rate_class'],
			'The rate should land in that class.'
		);

		// The item schema and the collection parameter keep the enum inert by different means.
		$filter = $this->do_rest_get_request( 'taxes', array( 'class' => $name ) );

		$this->assertEquals( 200, $filter->get_status(), 'The filter should take a class name outside the enum too.' );
	}

	/**
	 * @testdox A class name whose sanitized form is another class's slug writes to that other class.
	 *
	 * The tax class routes have always resolved such a value that way, so the rate routes take it
	 * too rather than refusing what reading a class accepts.
	 */
	public function test_a_name_that_sanitizes_to_another_slug_writes_to_that_class() {
		wp_set_current_user( $this->user );

		WC_Tax::create_tax_class( 'Digital goods', 'digital' );
		WC_Tax::create_tax_class( 'Digital Goods' );

		$response = $this->do_rest_post_request(
			'taxes',
			array(
				'country' => 'US',
				'rate'    => '5',
				'name'    => 'Goods',
				'class'   => 'Digital goods',
			)
		);

		$this->assertEquals( 201, $response->get_status(), 'The value should be accepted.' );
		$this->assertSame(
			'digital-goods',
			WC_Tax::_get_tax_rate( $response->get_data()['id'] )['tax_rate_class'],
			'The rate should land in the class the value sanitizes to, as reading one does.'
		);
	}

	/**
	 * @testdox A rate can be filtered by the same class value that wrote it.
	 *
	 * Writing normalizes the class, so the filter normalizes the slug it resolves the same way.
	 * Otherwise a slug such as 'a+b' writes a rate the same slug cannot find.
	 */
	public function test_a_rate_can_be_filtered_by_the_class_that_wrote_it() {
		wp_set_current_user( $this->user );

		WC_Tax::create_tax_class( 'Ab' );
		WC_Tax::create_tax_class( 'Aplusb', 'a+b' );

		$written = $this->do_rest_post_request(
			'taxes',
			array(
				'country' => 'US',
				'rate'    => '3',
				'name'    => 'Plus',
				'class'   => 'a+b',
			)
		);

		$this->assertEquals( 201, $written->get_status(), 'The rate should be written.' );
		$this->assertSame(
			'ab',
			WC_Tax::_get_tax_rate( $written->get_data()['id'] )['tax_rate_class'],
			'Writing normalizes the class.'
		);

		foreach ( array( 'a+b', rawurlencode( 'a+b' ) ) as $filter ) {
			$response = $this->do_rest_get_request( 'taxes', array( 'class' => $filter ) );

			$this->assertEquals( 200, $response->get_status(), sprintf( '"%s" should be accepted as a filter.', $filter ) );
			$this->assertSame(
				array( $written->get_data()['id'] ),
				array_column( array_values( $response->get_data() ), 'id' ),
				sprintf( '"%s" should find the rate it wrote.', $filter )
			);
		}
	}

	/**
	 * @testdox A tax class an extension sets through woocommerce_rest_tax_query is resolved too.
	 *
	 * The argument callbacks have already run by then, so the filtered value is resolved where it
	 * is used rather than trusted.
	 */
	public function test_tax_class_replaced_by_a_filter_is_resolved() {
		wp_set_current_user( $this->user );

		$in_class = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'GR',
				'tax_rate'         => '24',
				'tax_rate_name'    => 'Reduced',
				'tax_rate_class'   => 'reduced-rate',
			)
		);
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'GR',
				'tax_rate'         => '1',
				'tax_rate_name'    => 'Standard',
				'tax_rate_class'   => '',
			)
		);

		// Encoded, because the normalization this replaced would have turned an unencoded name
		// into the same slug and the test would pass either way.
		$replace_with_a_name = function ( $args ) {
			$args['class'] = rawurlencode( 'Reduced rate' );
			return $args;
		};

		add_filter( 'woocommerce_rest_tax_query', $replace_with_a_name );

		try {
			$response = $this->do_rest_get_request( 'taxes' );
		} finally {
			remove_filter( 'woocommerce_rest_tax_query', $replace_with_a_name );
		}

		$this->assertEquals( 200, $response->get_status(), 'A filtered class name should be accepted.' );
		$this->assertSame(
			array( $in_class ),
			array_column( array_values( $response->get_data() ), 'id' ),
			'Only the rate in that class should come back.'
		);
	}

	/**
	 * @testdox A class an extension sets through woocommerce_rest_tax_query that resolves to nothing is still normalized.
	 *
	 * The Analytics taxes endpoint normalizes the same filter's output, so both agree for a value
	 * that names no class.
	 */
	public function test_unresolvable_tax_class_from_a_filter_is_still_normalized() {
		wp_set_current_user( $this->user );

		$in_class = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'GR',
				'tax_rate'         => '24',
				'tax_rate_name'    => 'Reduced',
				'tax_rate_class'   => 'reduced-rate',
			)
		);
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'GR',
				'tax_rate'         => '1',
				'tax_rate_name'    => 'Standard',
				'tax_rate_class'   => '',
			)
		);

		$replace_with_punctuation = function ( $args ) {
			$args['class'] = 'Reduced rate!';
			return $args;
		};

		add_filter( 'woocommerce_rest_tax_query', $replace_with_punctuation );

		try {
			$response = $this->do_rest_get_request( 'taxes' );
		} finally {
			remove_filter( 'woocommerce_rest_tax_query', $replace_with_punctuation );
		}

		$this->assertEquals( 200, $response->get_status(), 'A filtered value that names no class should still be accepted.' );
		$this->assertNull( WC_Tax::resolve_tax_class( 'Reduced rate!' ), 'The value should name no class on its own.' );
		$this->assertSame(
			array( $in_class ),
			array_column( array_values( $response->get_data() ), 'id' ),
			'Only the rate the normalization points at should come back.'
		);
	}

	/**
	 * @testdox A non-scalar class set by the tax query filter reads the standard rates rather than failing.
	 *
	 * The filter runs after the argument callbacks, so this is the only way a non-scalar reaches
	 * the query. Sanitizing one would be a fatal, so it names no class.
	 */
	public function test_non_scalar_tax_class_from_a_filter_reads_the_standard_rates() {
		wp_set_current_user( $this->user );

		$standard = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'GR',
				'tax_rate'         => '1',
				'tax_rate_name'    => 'Standard',
				'tax_rate_class'   => '',
			)
		);
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'GR',
				'tax_rate'         => '24',
				'tax_rate_name'    => 'Reduced',
				'tax_rate_class'   => 'reduced-rate',
			)
		);

		$replace_with_an_array = function ( $args ) {
			$args['class'] = array( 'reduced-rate' );
			return $args;
		};

		add_filter( 'woocommerce_rest_tax_query', $replace_with_an_array );

		try {
			$response = $this->do_rest_get_request( 'taxes' );
		} finally {
			remove_filter( 'woocommerce_rest_tax_query', $replace_with_an_array );
		}

		$this->assertEquals( 200, $response->get_status(), 'A non-scalar should not fail the request.' );
		$this->assertSame(
			array( $standard ),
			array_column( array_values( $response->get_data() ), 'id' ),
			'Only the rate in the standard class should come back.'
		);
	}

	/**
	 * @testdox A rate written with an encoded slug sanitize_title would rewrite lands where the literal spelling lands.
	 *
	 * A class whose stored slug sanitize_title() rewrites is an alias of the sanitized class,
	 * when that class exists, because get_rates() and get_matched_tax_rates() sanitize the class
	 * before looking rates up. Storing the rate under the unsanitized slug would put it where no
	 * tax calculation can find it.
	 */
	public function test_rate_written_with_a_non_canonical_slug_lands_in_the_sanitized_class() {
		wp_set_current_user( $this->user );

		WC_Tax::create_tax_class( 'Ab' );
		WC_Tax::create_tax_class( 'Aplusb', 'a+b' );

		$response = $this->do_rest_post_request(
			'taxes',
			array(
				'country' => 'US',
				'rate'    => '3',
				'name'    => 'Encoded',
				'class'   => rawurlencode( 'a+b' ),
			)
		);

		$this->assertEquals( 201, $response->get_status(), 'An encoded stored slug should be accepted.' );
		$this->assertSame(
			'ab',
			WC_Tax::_get_tax_rate( $response->get_data()['id'] )['tax_rate_class'],
			'The rate should be stored where the tax calculation looks for it.'
		);
	}

	/**
	 * @testdox A class whose sanitized slug names no class reports the standard class it is stored in.
	 *
	 * Writing such a class falls back to the standard rates, so the response says so and the
	 * filter finds nothing under the class that was asked for.
	 */
	public function test_a_rate_written_to_a_class_with_no_sanitized_counterpart_becomes_standard() {
		wp_set_current_user( $this->user );

		WC_Tax::create_tax_class( 'Aplusb', 'a+b' );

		$written = $this->do_rest_post_request(
			'taxes',
			array(
				'country' => 'US',
				'rate'    => '3',
				'name'    => 'Plus',
				'class'   => 'a+b',
			)
		);

		$this->assertEquals( 201, $written->get_status(), 'The rate should be written.' );
		$this->assertSame( 'standard', $written->get_data()['class'], 'The response should report the class the rate actually went to.' );

		$response = $this->do_rest_get_request( 'taxes', array( 'class' => 'a+b' ) );

		$this->assertEquals( 200, $response->get_status(), 'The stored slug should still be accepted as a filter.' );
		$this->assertSame( array(), array_values( $response->get_data() ), 'No rate is stored in that class, so none should come back.' );
	}

	/**
	 * @testdox Tax rates can be filtered by a tax class given as the unencoded class name.
	 */
	public function test_can_get_taxes_filtering_by_unencoded_tax_class_name() {
		wp_set_current_user( $this->user );

		$name = 'Εσόδων';
		$slug = WC_Tax::create_tax_class( $name )['slug'];

		$in_class = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'GR',
				'tax_rate'         => '24',
				'tax_rate_name'    => 'In the Greek class',
				'tax_rate_class'   => $slug,
			)
		);
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'GR',
				'tax_rate'         => '1',
				'tax_rate_name'    => 'Standard',
				'tax_rate_class'   => '',
			)
		);

		$response = $this->do_rest_get_request( 'taxes', array( 'class' => $name ) );

		$this->assertEquals( 200, $response->get_status(), 'An unencoded class name should be accepted as a filter.' );
		$this->assertSame(
			array( $in_class ),
			array_column( array_values( $response->get_data() ), 'id' ),
			'Only the rate in the Greek class should come back.'
		);
	}
}
