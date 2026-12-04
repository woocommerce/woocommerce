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
}
