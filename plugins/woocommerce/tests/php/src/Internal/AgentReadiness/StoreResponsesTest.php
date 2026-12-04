<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\AgentReadiness;

use Automattic\WooCommerce\Internal\AgentReadiness\StoreResponses;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for loading the store's own pages.
 */
class StoreResponsesTest extends WC_Unit_Test_Case {

	/**
	 * URLs requested in the current test.
	 *
	 * @var array<int, string>
	 */
	private array $requested = array();

	/**
	 * Answer each request from a map of URL to response, recording the URL.
	 *
	 * @param array<string, array|\WP_Error> $responses Responses by URL; anything else is a WP_Error.
	 */
	private function serve( array $responses ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $responses ) {
				unset( $pre );
				$this->assertSame( 0, $args['redirection'], 'Redirects are followed here, not by the HTTP API' );
				$this->requested[] = $url;
				return $responses[ $url ] ?? new \WP_Error( 'http_request_failed', 'Timed out' );
			},
			10,
			3
		);
	}

	/**
	 * A response in the HTTP API's shape.
	 *
	 * @param int                   $status  Status code.
	 * @param string                $body    Body.
	 * @param array<string, string> $headers Headers.
	 */
	private static function response( int $status, string $body = '', array $headers = array() ): array {
		return array(
			'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers ),
			'body'     => $body,
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * @testdox A path is loaded from the home URL once per scan, with its status and body.
	 */
	public function test_get_path_once(): void {
		$this->serve( array( home_url( '/llms.txt' ) => self::response( 200, '# Store' ) ) );
		$sut = new StoreResponses( true );

		$first  = $sut->get( '/llms.txt' );
		$second = $sut->get( home_url( '/llms.txt' ) );

		$this->assertSame( 200, $first['status'] );
		$this->assertSame( '# Store', $first['body'] );
		$this->assertSame( $first, $second );
		$this->assertCount( 1, $this->requested );
	}

	/**
	 * @testdox A failed request is null, so the check says couldn't check; a 404 is a response. After the home page fails no more requests are made.
	 */
	public function test_failed_request_is_null(): void {
		$this->serve( array( home_url( '/missing' ) => self::response( 404 ) ) );
		$sut = new StoreResponses( true );

		$this->assertSame( 404, $sut->get( '/missing' )['status'] );
		$this->assertNull( $sut->get( '/timeout' ) );
		$this->assertSame( 404, $sut->get( '/missing' )['status'], 'One slow page does not stop the scan' );
		$this->assertNull( $sut->home_page() );
		$this->assertNull( $sut->get( '/other' ) );
		$this->assertNull( $sut->post_json( '/missing-post', array() ) );
		$this->assertSame( array( home_url( '/missing' ), home_url( '/timeout' ), home_url( '/timeout' ), home_url( '/' ) ), $this->requested, 'The first timeout is tried once more' );
	}

	/**
	 * The error WordPress returns when cURL runs out of time.
	 */
	private static function curl_timeout(): \WP_Error {
		return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received' );
	}

	/**
	 * @testdox The first request that times out is sent once more with a longer timeout; after MAX_TIMEOUTS timeouts nothing else is requested, and reads of those pages say they timed out.
	 */
	public function test_timeouts_are_retried_once_then_stop_the_scan(): void {
		$timeouts = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$timeouts ) {
				unset( $pre );
				$this->requested[] = $url;
				$timeouts[]        = $args['timeout'];
				return home_url( '/' ) === $url ? self::response( 200, '<html></html>' ) : self::curl_timeout();
			},
			10,
			3
		);
		$sut = new StoreResponses( true );

		$this->assertSame( 200, $sut->home_page()['status'] );
		$this->assertFalse( $sut->timeout_was_read() );
		$this->assertNull( $sut->get( '/slow-1' ) );
		$this->assertTrue( $sut->timeout_was_read() );
		$sut->forget_timeout_read();
		$this->assertNull( $sut->get( '/slow-1' ), 'Read again from this scan' );
		$this->assertTrue( $sut->timeout_was_read(), 'A page read again from this scan still says it timed out' );
		$this->assertNull( $sut->get( '/slow-2' ) );
		$this->assertNull( $sut->post_json( '/slow-3', array() ) );
		$this->assertFalse( $sut->can_request( '/' ), 'After MAX_TIMEOUTS timeouts the scan makes no more requests' );
		$sut->forget_timeout_read();
		$this->assertNull( $sut->get( '/never' ) );
		$this->assertTrue( $sut->timeout_was_read(), 'A page skipped after the timeouts is counted as timed out' );

		$this->assertSame( array( home_url( '/' ), home_url( '/slow-1' ), home_url( '/slow-1' ), home_url( '/slow-2' ), home_url( '/slow-3' ) ), $this->requested );
		$this->assertSame( array( StoreResponses::TIMEOUT, StoreResponses::TIMEOUT, StoreResponses::RETRY_TIMEOUT, StoreResponses::TIMEOUT, StoreResponses::TIMEOUT ), $timeouts );
		$this->assertSame( 3, StoreResponses::MAX_TIMEOUTS );
	}

	/**
	 * @testdox A retry with the longer timeout that gets an answer keeps it; a request refused for another reason is not retried or counted as a timeout.
	 */
	public function test_retry_answer_is_kept_and_other_errors_are_not_timeouts(): void {
		$tries = 0;
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$tries ) {
				unset( $pre, $args );
				$this->requested[] = $url;
				if ( home_url( '/' ) === $url ) {
					return 1 === ++$tries ? self::curl_timeout() : self::response( 200, 'Home' );
				}
				return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
			},
			10,
			3
		);
		$sut = new StoreResponses( true );

		$this->assertSame( 'Home', $sut->home_page()['body'], 'A home page that was slow once still loads' );
		$this->assertFalse( $sut->timeout_was_read() );
		$this->assertNull( $sut->get( '/refused' ) );
		$this->assertNull( $sut->get( '/refused-too' ) );
		$this->assertNull( $sut->get( '/refused-again' ) );
		$this->assertFalse( $sut->timeout_was_read(), 'A refused connection is not a timeout' );
		$this->assertTrue( $sut->can_request( '/' ), 'Refused requests do not stop the scan' );
		$this->assertSame( array( home_url( '/' ), home_url( '/' ), home_url( '/refused' ), home_url( '/refused-too' ), home_url( '/refused-again' ) ), $this->requested );

		remove_all_filters( 'pre_http_request' );
		$this->serve( array( home_url( '/connect-slow' ) => new \WP_Error( 'http_request_failed', 'cURL error 28: Connection timeout after 5001 ms' ) ) );
		$sut = new StoreResponses( true );
		$this->assertNull( $sut->get( '/connect-slow' ) );
		$this->assertTrue( $sut->timeout_was_read(), 'cURL error 28 is a timeout whatever its text says' );
	}

	/**
	 * @testdox A POST is kept per body: a different body to the same URL is sent, and sending it again replaces only its own answer.
	 */
	public function test_post_json_is_kept_per_body(): void {
		$sent = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( &$sent ) {
				unset( $pre );
				$sent[] = $args['body'];
				return self::response( 200, $args['body'] );
			},
			10,
			2
		);
		$sut = new StoreResponses( true );

		$this->assertSame( '{"a":1}', $sut->post_json( '/echo', array( 'a' => 1 ) )['body'] );
		$this->assertSame( '{"b":2}', $sut->post_json( '/echo', array( 'b' => 2 ) )['body'] );
		$this->assertSame( '{"a":1}', $sut->post_json( '/echo', array( 'a' => 1 ) )['body'], 'An earlier body is still read from this scan' );
		$this->assertSame( '{"b":2}', $sut->post_json_again( '/echo', array( 'b' => 2 ) )['body'] );
		$this->assertSame( '{"a":1}', $sut->post_json( '/echo', array( 'a' => 1 ) )['body'], 'Sending one body again keeps the other' );
		$this->assertSame( array( '{"a":1}', '{"b":2}', '{"b":2}' ), $sent );
	}

	/**
	 * @testdox A failed Markdown request to the home page doesn't stop the scan when the page itself loads.
	 */
	public function test_failed_markdown_request_keeps_the_scan_going(): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args ) {
				unset( $pre );
				return 'text/markdown' === ( $args['headers']['Accept'] ?? '' ) ? new \WP_Error( 'http_request_failed', 'Timed out' ) : self::response( 200, '<html></html>' );
			},
			10,
			2
		);
		$sut = new StoreResponses( true );

		$this->assertNull( $sut->get_as_markdown( '/' ) );
		$this->assertSame( 200, $sut->home_page()['status'] );
		$this->assertSame( 200, $sut->get( '/other' )['status'] );
	}

	/**
	 * @testdox Redirects on the store's host are followed; a redirect to another host is not requested.
	 */
	public function test_redirects_stay_on_the_store_host(): void {
		$this->serve(
			array(
				home_url( '/a' ) => self::response( 301, '', array( 'Location' => '/b' ) ),
				home_url( '/b' ) => self::response( 200, 'B' ),
				home_url( '/c' ) => self::response( 302, '', array( 'Location' => 'https://elsewhere.test/c' ) ),
			)
		);
		$sut = new StoreResponses( true );

		$this->assertSame( 'B', $sut->get( '/a' )['body'] );
		$this->assertNull( $sut->get( '/c' ) );
		$this->assertNull( $sut->get( 'https://elsewhere.test/' ) );
		$this->assertNull( $sut->get( 'http://' . wp_parse_url( home_url(), PHP_URL_HOST ) . ':6379/' ), 'Another port on the store host is not the store' );
		$this->assertNull( $sut->get( 'gopher://' . wp_parse_url( home_url(), PHP_URL_HOST ) . '/' ) );
		$this->assertSame( array( home_url( '/a' ), home_url( '/b' ), home_url( '/c' ) ), $this->requested );
	}

	/**
	 * @testdox A redirect to a query string on the store host is not requested.
	 */
	public function test_redirect_with_query_string_is_not_followed(): void {
		$this->serve( array( home_url( '/go' ) => self::response( 302, '', array( 'Location' => '/?add-to-cart=12' ) ) ) );

		$this->assertNull( ( new StoreResponses( true ) )->get( '/go' ) );
		$this->assertSame( array( home_url( '/go' ) ), $this->requested );
	}

	/**
	 * @testdox A redirect back to a URL already requested stops at once and is named as a loop; a chain past two redirects is not a loop.
	 */
	public function test_redirect_loop_gives_up(): void {
		$this->serve(
			array(
				home_url( '/loop' )           => self::response( 302, '', array( 'Location' => '/loop' ) ),
				home_url( '/sitemap.xml' )    => self::response( 301, '', array( 'Location' => '/wp-sitemap.xml' ) ),
				home_url( '/wp-sitemap.xml' ) => self::response( 301, '', array( 'Location' => home_url( '/sitemap.xml' ) ) ),
				home_url( '/a' )              => self::response( 301, '', array( 'Location' => '/b' ) ),
				home_url( '/b' )              => self::response( 301, '', array( 'Location' => '/c' ) ),
				home_url( '/c' )              => self::response( 301, '', array( 'Location' => '/d' ) ),
			)
		);
		$sut = new StoreResponses( true );

		$this->assertNull( $sut->get( '/loop' ) );
		$this->assertSame( array( home_url( '/loop' ) ), $this->requested );
		$this->assertTrue( $sut->redirects( '/loop' )['loop'] );

		$this->assertNull( $sut->get( '/sitemap.xml' ) );
		$this->assertSame(
			array(
				'stopped_at' => home_url( '/sitemap.xml' ),
				'final_url'  => '',
				'loop'       => true,
			),
			$sut->redirects( '/sitemap.xml' )
		);

		$this->assertNull( $sut->get( '/a' ) );
		$this->assertSame( home_url( '/d' ), $sut->redirects( '/a' )['stopped_at'] );
		$this->assertFalse( $sut->redirects( '/a' )['loop'], 'Too many redirects is not a loop' );
		$this->assertFalse( $sut->redirects( '/never-asked' )['loop'] );
	}

	/**
	 * @testdox A product page is read past the usual cap, so JSON-LD in the footer is still there.
	 */
	public function test_product_page_keeps_footer_past_the_byte_cap(): void {
		$product = WC_Helper_Product::create_simple_product();
		$marker  = '<script type="application/ld+json">{"@type":"Product","name":"Tail"}</script>';
		$body    = str_repeat( 'x', StoreResponses::MAX_BYTES ) . $marker;
		$limit   = null;
		add_filter(
			'pre_http_request',
			static function ( $pre, $args ) use ( &$limit ) {
				$limit = $args['limit_response_size'];
				return $pre;
			},
			9,
			2
		);
		$this->serve( array( (string) $product->get_permalink() => self::response( 200, $body ) ) );

		$page = ( new StoreResponses( true ) )->product_page();

		$this->assertSame( StoreResponses::PRODUCT_PAGE_BYTES, $limit );
		$this->assertNotNull( $page );
		$this->assertStringContainsString( $marker, $page['body'] );
		$this->assertFalse( $page['truncated'] );
	}

	/**
	 * @testdox A product page whose response was cut short is marked truncated.
	 */
	public function test_product_page_cut_short_is_truncated(): void {
		$product = WC_Helper_Product::create_simple_product();
		$this->serve(
			array(
				(string) $product->get_permalink() => self::response( 200, '<html></html>', array( 'content-length' => '99999999' ) ),
			)
		);

		$page = ( new StoreResponses( true ) )->product_page();

		$this->assertNotNull( $page );
		$this->assertTrue( $page['truncated'] );
	}

	/**
	 * @testdox In coming soon mode nothing is requested: visitors would get the coming soon page.
	 */
	public function test_coming_soon_requests_nothing(): void {
		$this->serve( array() );

		$this->assertNull( ( new StoreResponses( false ) )->get( '/' ) );
		$this->assertSame( array(), $this->requested );
	}
}
