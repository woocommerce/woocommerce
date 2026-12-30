<?php
/**
 * Class WC_REST_Tax_Classes_Controller_Test file.
 *
 * @package WooCommerce\Tests\RestApi
 */

declare( strict_types=1 );

/**
 * Tax Classes Controller tests for the V3 REST API.
 */
class WC_REST_Tax_Classes_Controller_Test extends WC_REST_Unit_Test_Case {

	/**
	 * Administrator making the requests.
	 *
	 * @var int
	 */
	protected $user;

	/**
	 * Runs before any test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->user = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->user );
	}

	/**
	 * @testdox A tax class with a non-Latin name can be read by its percent-encoded slug.
	 */
	public function test_can_get_non_latin_tax_class_by_slug(): void {
		$slug = WC_Tax::create_tax_class( 'Εσόδων' )['slug'];

		$response = $this->do_rest_get_request( 'taxes/classes/' . $slug );

		$this->assertEquals( 200, $response->get_status(), 'A percent-encoded slug should reach the route.' );
		$this->assertSame( $slug, $response->get_data()[0]['slug'], 'The class read back should be the one asked for.' );
	}

	/**
	 * @testdox A tax class with a non-Latin name can be read by that name unencoded.
	 */
	public function test_can_get_non_latin_tax_class_by_unencoded_name(): void {
		$name = 'Εσόδων';
		$slug = WC_Tax::create_tax_class( $name )['slug'];

		$response = $this->do_rest_get_request( 'taxes/classes/' . $name );

		$this->assertEquals( 200, $response->get_status(), 'An unencoded class name should reach the route.' );
		$this->assertSame( $slug, $response->get_data()[0]['slug'], 'The name should resolve to the stored slug.' );
	}

	/**
	 * @testdox A tax class can be read when the client percent-encodes the slug for the URL.
	 *
	 * WordPress does not decode the REST path, so a client that encodes the stored slug sends
	 * its percent signs doubled.
	 */
	public function test_can_get_non_latin_tax_class_by_client_encoded_slug(): void {
		$slug = WC_Tax::create_tax_class( 'Εσόδων' )['slug'];

		$response = $this->do_rest_get_request( 'taxes/classes/' . rawurlencode( $slug ) );

		$this->assertEquals( 200, $response->get_status(), 'An encoded slug should reach the class.' );
		$this->assertSame( $slug, $response->get_data()[0]['slug'], 'The encoded slug should resolve to the stored one.' );
	}

	/**
	 * @testdox A tax class whose name has Latin accents can be read by that name.
	 */
	public function test_can_get_accented_tax_class_by_name(): void {
		$slug = WC_Tax::create_tax_class( 'Café' )['slug'];

		$response = $this->do_rest_get_request( 'taxes/classes/Café' );

		$this->assertEquals( 200, $response->get_status(), 'An accented class name should reach the route.' );
		$this->assertSame( $slug, $response->get_data()[0]['slug'], 'The accented name should resolve to the stored slug.' );
	}

	/**
	 * @testdox A tax class with a non-Latin name can be deleted by its percent-encoded slug.
	 */
	public function test_can_delete_non_latin_tax_class_by_slug(): void {
		$slug = WC_Tax::create_tax_class( 'Εσόδων' )['slug'];

		$response = $this->do_rest_request( 'taxes/classes/' . $slug, 'DELETE', null, array( 'force' => true ) );

		$this->assertEquals( 200, $response->get_status(), 'A percent-encoded slug should be deletable.' );
		$this->assertFalse( WC_Tax::get_tax_class_by( 'slug', $slug ), 'The class should no longer exist.' );
	}

	/**
	 * @testdox A non-Latin class reads and deletes by its decoded slug.
	 *
	 * WordPress decodes a ?rest_route= path once before matching, so on a plain-permalink store the
	 * advertised slug arrives as the characters it encodes. Those are lower case where the class name
	 * is not, so the name lookup cannot answer for them.
	 */
	public function test_can_read_and_delete_non_latin_tax_class_by_decoded_slug(): void {
		$slug    = WC_Tax::create_tax_class( 'Εσόδων' )['slug'];
		$decoded = rawurldecode( $slug );

		$read = $this->do_rest_get_request( 'taxes/classes/' . $decoded );

		$this->assertEquals( 200, $read->get_status(), 'A decoded slug should reach the route.' );
		$this->assertSame( $slug, $read->get_data()[0]['slug'], 'The decoded slug should resolve to the stored one.' );

		$deleted = $this->do_rest_request( 'taxes/classes/' . $decoded, 'DELETE', null, array( 'force' => true ) );

		$this->assertEquals( 200, $deleted->get_status(), 'A decoded slug should be deletable.' );
		$this->assertFalse( WC_Tax::get_tax_class_by( 'slug', $slug ), 'The class should no longer exist.' );
	}

	/**
	 * @testdox A stored slug that sanitize_title() would alter still reads and deletes its own class.
	 *
	 * The handlers used to sanitize the slug again, which turned 'a+b' into another class's slug.
	 */
	public function test_stored_slug_sanitize_title_would_alter_is_not_rewritten(): void {
		WC_Tax::create_tax_class( 'Plus class', 'a+b' );
		WC_Tax::create_tax_class( 'Plain class', 'ab' );

		$read = $this->do_rest_get_request( 'taxes/classes/a+b' );

		$this->assertEquals( 200, $read->get_status(), 'The stored slug should reach its own class.' );
		$this->assertSame( 'a+b', $read->get_data()[0]['slug'], 'The class read back should be the one asked for.' );

		$deleted = $this->do_rest_request( 'taxes/classes/a+b', 'DELETE', null, array( 'force' => true ) );

		$this->assertEquals( 200, $deleted->get_status(), 'The stored slug should be deletable.' );
		$this->assertFalse( WC_Tax::get_tax_class_by( 'slug', 'a+b' ), 'The named class should be gone.' );
		$this->assertNotFalse( WC_Tax::get_tax_class_by( 'slug', 'ab' ), 'The other class should be untouched.' );
	}

	/**
	 * @testdox A slug no tax class has reports a missing class rather than a missing route.
	 */
	public function test_unknown_slug_reports_a_missing_class(): void {
		$response = $this->do_rest_get_request( 'taxes/classes/no-such-class' );

		$this->assertEquals( 404, $response->get_status(), 'An unknown tax class should be a 404.' );
		$this->assertSame(
			'woocommerce_rest_tax_class_invalid_slug',
			$response->get_data()['code'],
			'The route should be reached, so the handler reports the missing class instead of rest_no_route.'
		);
	}

	/**
	 * @testdox An array sent as the slug is refused rather than raising an error.
	 *
	 * A query parameter takes precedence over the same name in the path, so the slug can
	 * arrive as an array even though the route captured a string.
	 */
	public function test_array_sent_as_slug_is_refused(): void {
		$request = new WP_REST_Request( 'GET', '/wc/v3/taxes/classes/reduced-rate' );
		$request->set_query_params( array( 'slug' => array( 'x' ) ) );

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status(), 'An array does not name a tax class.' );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'], 'The refusal should name the invalid parameter.' );
	}

	/**
	 * @testdox A name that sanitizes to another class's slug does not delete that class.
	 *
	 * The widened route reaches the handler for values the old pattern excluded, so an
	 * unresolved slug has to report a missing class rather than a sanitized guess.
	 */
	public function test_ambiguous_name_does_not_delete_another_class(): void {
		WC_Tax::create_tax_class( 'Digital.goods', 'digital' );
		WC_Tax::create_tax_class( 'Digital Goods' );

		$response = $this->do_rest_request( 'taxes/classes/Digital.goods', 'DELETE', null, array( 'force' => true ) );

		$this->assertEquals( 404, $response->get_status(), 'An ambiguous name should not name a class to delete.' );
		$this->assertSame( 'woocommerce_rest_tax_class_invalid_slug', $response->get_data()['code'], 'The handler should report a missing class.' );
		$this->assertNotFalse( WC_Tax::get_tax_class_by( 'slug', 'digital-goods' ), 'The class the value sanitizes to should still exist.' );
		$this->assertNotFalse( WC_Tax::get_tax_class_by( 'slug', 'digital' ), 'The named class should still exist too.' );
	}

	/**
	 * @testdox A slug-shaped class name still reads the class it sanitizes to.
	 *
	 * The route this replaced matched such a segment and sanitized it, so the request keeps
	 * working even though the value also names another class.
	 */
	public function test_name_that_sanitizes_to_another_slug_still_reads_that_class(): void {
		WC_Tax::create_tax_class( 'Digital-goods', 'digital' );
		WC_Tax::create_tax_class( 'Digital Goods' );

		$response = $this->do_rest_get_request( 'taxes/classes/Digital-goods' );

		$this->assertEquals( 200, $response->get_status(), 'A segment the old route matched should still be found.' );
		$this->assertSame( 'digital-goods', $response->get_data()[0]['slug'], 'The class read back should be the one the segment sanitizes to.' );
	}

	/**
	 * @testdox A slug carrying HTML is normalized before the handler reads it, and is not echoed back.
	 */
	public function test_slug_carrying_html_is_normalized(): void {
		$response = $this->do_rest_get_request( 'taxes/classes/<script>x' );

		$this->assertEquals( 404, $response->get_status(), 'HTML does not name a tax class.' );
		$this->assertSame(
			'woocommerce_rest_tax_class_invalid_slug',
			$response->get_data()['code'],
			'The route should be reached, so the handler reports the missing class instead of rest_no_route.'
		);
		$this->assertStringNotContainsString(
			'<script',
			(string) wp_json_encode( $response->get_data() ),
			'The response should not echo the HTML that was sent.'
		);
	}

	/**
	 * @testdox A name whose space arrives percent-encoded in the path does not delete the class it sanitizes to.
	 *
	 * The route this replaced could not match a percent escape. The literal spelling still
	 * resolves to that class on purpose, and is what a plain-permalink store receives, since
	 * ?rest_route= decodes the segment before the route matches it.
	 */
	public function test_encoded_ambiguous_name_does_not_delete_another_class(): void {
		WC_Tax::create_tax_class( 'Digital goods', 'digital' );
		$target  = WC_Tax::create_tax_class( 'Digital Goods' )['slug'];
		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_class' => $target,
				'tax_rate'       => '9.0000',
			)
		);

		$this->assertSame( 'digital', WC_Tax::get_tax_class_by( 'name', 'Digital goods' )['slug'], 'The named class should hold a slug its name does not sanitize to.' );

		$read = $this->do_rest_get_request( 'taxes/classes/Digital%20goods' );

		$this->assertEquals( 404, $read->get_status(), 'An encoded ambiguous name should not read that class either.' );

		$response = $this->do_rest_request( 'taxes/classes/Digital%20goods', 'DELETE', null, array( 'force' => true ) );

		$this->assertEquals( 404, $response->get_status(), 'An encoded ambiguous name should not name a class to delete.' );
		$this->assertSame( 'woocommerce_rest_tax_class_invalid_slug', $response->get_data()['code'], 'The handler should report a missing class.' );
		$this->assertNotFalse( WC_Tax::get_tax_class_by( 'slug', $target ), 'The class the decoded name sanitizes to should still exist.' );
		$this->assertNotFalse( WC_Tax::get_tax_class_by( 'slug', 'digital' ), 'The named class should still exist too.' );
		$this->assertSame( $target, WC_Tax::_get_tax_rate( $rate_id )['tax_rate_class'], 'The other class should keep its rate.' );
	}

	/**
	 * @testdox Deleting a numeric slug deletes that class and its rates, not one that merely compares equal to it.
	 *
	 * PHP compares two numeric strings numerically, so '1' == '01'. The class row, the class named in
	 * the response and the rates removed must all belong to '1'. The digit is sent percent-encoded,
	 * because a plain '1' reaches the same class on the route this replaced and so would test nothing.
	 */
	public function test_delete_uses_the_resolved_slug_rather_than_a_loose_match(): void {
		WC_Tax::create_tax_class( '01' );
		WC_Tax::create_tax_class( '1' );
		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'US',
				'tax_rate'         => '10.0000',
				'tax_rate_name'    => 'Tax 01',
				'tax_rate_class'   => '01',
			)
		);

		$response = $this->do_rest_request( 'taxes/classes/%31', 'DELETE', null, array( 'force' => true ) );

		$slugs      = WC_Tax::get_tax_class_slugs();
		$kept_equal = in_array( '01', $slugs, true );
		$kept_named = in_array( '1', $slugs, true );

		$this->assertEquals( 200, $response->get_status(), 'The class the request names should be deletable.' );
		$this->assertSame( '1', $response->get_data()['slug'], 'The response should name the deleted class.' );
		$this->assertTrue( $kept_equal, 'The class that merely compares equal should survive.' );
		$this->assertFalse( $kept_named, 'The class the request named should be gone.' );
		$this->assertSame( '01', WC_Tax::_get_tax_rate( $rate_id )['tax_rate_class'] ?? null, 'The rate of the class that merely compares equal should survive.' );
	}

	/**
	 * @testdox A handler called directly still normalizes a slug the route would have resolved.
	 *
	 * The handlers are public, and they sanitized the slug themselves before the route resolved it.
	 */
	public function test_handler_called_directly_normalizes_a_legacy_slug(): void {
		$slug = WC_Tax::create_tax_class( 'Legacy class' )['slug'];
		$sut  = new WC_REST_Tax_Classes_Controller();

		$read = new WP_REST_Request( 'GET', '/wc/v3/taxes/classes/LEGACY-CLASS' );
		$read->set_url_params( array( 'slug' => 'LEGACY-CLASS' ) );

		$response = $sut->get_item( $read );

		$this->assertNotWPError( $response, 'A direct read with a legacy slug should find the class.' );
		$this->assertSame( $slug, $response->get_data()[0]['slug'], 'The class read back should be the one the slug normalizes to.' );

		$delete = new WP_REST_Request( 'DELETE', '/wc/v3/taxes/classes/LEGACY-CLASS' );
		$delete->set_url_params( array( 'slug' => 'LEGACY-CLASS' ) );
		$delete->set_param( 'force', true );

		$deleted = $sut->delete_item( $delete );

		$this->assertNotWPError( $deleted, 'A direct delete with a legacy slug should find the class.' );
		$this->assertFalse( WC_Tax::get_tax_class_by( 'slug', $slug ), 'The class should be gone.' );
	}

	/**
	 * @testdox A slug repeated as a query parameter reaches the handler unnormalized, like a direct call.
	 *
	 * WordPress gives a query parameter precedence over the matched path segment, so this value
	 * stands in for the path. The route this replaced had the handler sanitize it, which answered
	 * for whichever class the stripped value reached.
	 */
	public function test_slug_query_parameter_needing_punctuation_stripped_is_refused(): void {
		$slug = WC_Tax::create_tax_class( 'Lowered rate' )['slug'];

		$read = $this->do_rest_request( 'taxes/classes/' . $slug, 'GET', null, array( 'slug' => 'Lowered.rate' ) );

		$this->assertEquals( 404, $read->get_status(), 'A query override reaching the slug only through sanitize_title() should report a missing class.' );

		$delete = $this->do_rest_request(
			'taxes/classes/' . $slug,
			'DELETE',
			null,
			array(
				'slug'  => 'Lowered.rate',
				'force' => true,
			)
		);

		$this->assertEquals( 404, $delete->get_status(), 'The delete path should refuse it the same way.' );
		$this->assertSame( $slug, WC_Tax::get_tax_class_by( 'slug', $slug )['slug'], 'The class named in the path should survive.' );
	}
}
