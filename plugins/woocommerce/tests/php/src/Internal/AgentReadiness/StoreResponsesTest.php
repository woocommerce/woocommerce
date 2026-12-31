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
	 * @testdox A timed out request is listed in failed_requests once, with status 0 and its error: the retry is the same request, and a retry that gets an answer lists nothing. A request skipped after the timeouts is not listed.
	 */
	public function test_timed_out_requests_are_listed_once(): void {
		$home_tries = 1;
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$home_tries ) {
				unset( $pre, $args );
				$this->requested[] = $url;
				if ( home_url( '/' ) === $url ) {
					return 1 === $home_tries++ ? self::curl_timeout() : self::response( 200, '<html></html>' );
				}
				return self::curl_timeout();
			},
			10,
			3
		);
		$sut = new StoreResponses( true );
		$this->assertSame( 200, $sut->home_page()['status'], 'The home page answered its retry' );
		$this->assertSame( array(), $sut->failed_requests(), 'A retry that gets an answer is not a failed request' );

		$home_tries      = 2;
		$this->requested = array();
		$sut             = new StoreResponses( true );
		$sut->home_page();
		$sut->get( '/slow-1' );
		$sut->get( '/slow-2' );
		$sut->post_json( '/slow-3', array() );
		$sut->get( '/never' );
		$failed = $sut->failed_requests();

		$this->assertSame( array( home_url( '/' ), home_url( '/slow-1' ), home_url( '/slow-1' ), home_url( '/slow-2' ), home_url( '/slow-3' ) ), $this->requested, 'slow-1 was sent twice' );
		$this->assertSame( array( home_url( '/slow-1' ), home_url( '/slow-2' ), home_url( '/slow-3' ) ), array_column( $failed, 'url' ), 'Listed once each; /never was not sent' );
		$this->assertSame( array( 'GET', 'GET', 'POST' ), array_column( $failed, 'method' ) );
		$this->assertSame( array( 0, 0, 0 ), array_column( $failed, 'status' ) );
		$this->assertStringContainsString( 'timed out', $failed[0]['error'] );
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
	 * @testdox A redirect that carries a password in the URL is not requested, and a failed URL keeps neither that password nor its query.
	 */
	public function test_failed_request_drops_userinfo_and_query(): void {
		$secret = home_url( '/private?token=secret' );
		$this->serve(
			array(
				home_url( '/gate' ) => self::response( 302, '', array( 'Location' => 'https://user:secret@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '/session' ) ),
				$secret             => self::response( 403, 'no' ),
			)
		);
		$sut = new StoreResponses( true );

		$this->assertNull( $sut->get( '/gate' ) );
		$this->assertSame( array( home_url( '/gate' ) ), $this->requested, 'The URL with the password is not requested' );
		$sut->get( $secret );

		$failed = $sut->failed_requests();
		$this->assertSame( home_url( '/gate' ), $failed[0]['url'] );
		$this->assertSame( 'https://' . strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '/session', $failed[0]['location'] );
		$this->assertSame( home_url( '/private' ) . ' (query removed)', $failed[1]['url'] );
		$this->assertStringNotContainsString( 'secret', (string) wp_json_encode( $failed ) );
		$this->assertSame( 'https://example.org/wp-login.php', StoreResponses::shareable_url( 'HTTPS://user:secret@Example.ORG/wp-login.php?autologin=1#frag' ) );
		$this->assertSame( 'https://example.org/login', StoreResponses::shareable_url( 'https://example.org/login?next=/, token=secret' ) );
		$this->assertSame( '', StoreResponses::shareable_url( 'https://user:secret@example.org:99999/login' ) );
		$this->assertSame( 'https://example.org/a, https://example.org/b', StoreResponses::shareable_url( 'https://example.org/a, https://user:pw@example.org/b?token=secret#frag' ) );
		$this->assertSame( 'https://example.org/login', StoreResponses::shareable_url( 'https://example.org/login?next=/, https://example.org/reset/secret' ), 'A URL in the query is part of the query' );
		$this->assertSame( 'https://example.org/login', StoreResponses::shareable_url( 'https://example.org/login#a, https://example.org/reset/secret' ), 'A URL in the fragment is part of the fragment' );
		$this->assertSame( '/wp-login.php', StoreResponses::shareable_url( '/wp-login.php?autologin=1' ) );
	}

	/**
	 * @testdox A redirect target is listed as a full URL, says when its query was removed, and reads the same after the download redacts it again.
	 * @dataProvider provide_redirect_targets
	 *
	 * @param string|string[] $location Location header.
	 * @param string          $listed   Listed target; {store} is the store's address.
	 */
	public function test_redirect_target_is_listed( $location, string $listed ): void {
		$this->serve( array( home_url( '/shop/item' ) => self::response( 302, '', array( 'Location' => $location ) ) ) );
		$sut = new StoreResponses( true );
		$sut->get( '/shop/item' );
		$failed = $sut->failed_requests()[0];

		$this->assertSame( str_replace( '{store}', home_url(), $listed ), $failed['location'] );
		$this->assertSame( $failed, StoreResponses::redact_failed_request( $failed ), 'Redacting it again changes nothing' );
	}

	/**
	 * Location headers and the target listed for them.
	 *
	 * @return array<string, array{0:string|string[],1:string}>
	 */
	public function provide_redirect_targets(): array {
		return array(
			'query on the home page'   => array( '/?auto_login=1', '{store}/ (query removed)' ),
			'only a query'             => array( '?x=1', '{store}/shop/item (query removed)' ),
			'relative path'            => array( 'login.php', '{store}/shop/login.php' ),
			'no scheme'                => array( '//elsewhere.test/login', wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://elsewhere.test/login' ),
			'port and no path'         => array( 'https://elsewhere.test:8443?x=1', 'https://elsewhere.test:8443/ (query removed)' ),
			'URL inside the query'     => array( 'https://elsewhere.test/login?next=/, https://elsewhere.test/reset/secret', 'https://elsewhere.test/login (query removed)' ),
			'several Location headers' => array( array( 'https://elsewhere.test/a?next=/, https://elsewhere.test/secret', 'https://user:secret@elsewhere.test/b' ), 'https://elsewhere.test/a (query removed), https://elsewhere.test/b' ),
			'not a web address'        => array( 'javascript:alert(1)', '' ),
		);
	}

	/**
	 * @testdox A redirect the scan follows to a page that loads is listed: a login wall on the store's host does the same.
	 */
	public function test_followed_redirect_is_listed(): void {
		$this->serve(
			array(
				home_url( '/' )       => self::response( 302, '', array( 'Location' => '/login/' ) ),
				home_url( '/login/' ) => self::response( 200, 'Log in' ),
			)
		);
		$sut = new StoreResponses( true );

		$this->assertSame( 200, $sut->home_page()['status'] );
		$this->assertSame( array( home_url( '/login/' ) ), array_column( $sut->failed_requests(), 'location' ) );
	}

	/**
	 * @testdox A store whose own address has a login in it is still requested, and the list leaves the login out.
	 */
	public function test_store_address_with_a_login_is_requested(): void {
		$url = str_replace( '://', '://user:secret@', home_url( '/page' ) );
		$this->serve( array( $url => self::response( 403, 'no' ) ) );
		$sut = new StoreResponses( true );

		$this->assertSame( 403, $sut->get( $url )['status'] );
		$this->assertSame( array( home_url( '/page' ) ), array_column( $sut->failed_requests(), 'url' ) );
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
	 * @testdox Requests with no answer, or one other than 2xx, 404 or 410, are kept for support with their status, redirect target, error and time, up to a limit. The catalog search's JSON 400 is an answer, not a failure.
	 */
	public function test_failed_requests_are_kept_for_support(): void {
		$blocked = array();
		for ( $i = 0; $i < StoreResponses::MAX_FAILED_REQUESTS; $i++ ) {
			// Blocked, not timed out: after MAX_TIMEOUTS timeouts the scan sends nothing more.
			$blocked[ home_url( '/blocked-' . $i ) ] = self::response( 403, 'Forbidden' );
		}
		$this->serve(
			array(
				home_url( '/' )           => self::response( 200, 'Home' ),
				home_url( '/missing' )    => self::response( 404 ),
				home_url( '/login-wall' ) => self::response( 302, '', array( 'Location' => 'https://elsewhere.test/login?next=%2F&token=secret#frag' ) ),
				home_url( '/blocked' )    => self::response( 403, 'Forbidden' ),
				home_url( '/search' )     => self::response( 400, '{"code":"missing_query"}' ),
				home_url( '/search-waf' ) => self::response( 400, '<html>Bad request</html>' ),
			) + $blocked
		);
		$sut = new StoreResponses( true );
		$sut->get( '/' );
		$sut->get( '/missing' );
		$sut->get( '/login-wall' );
		$sut->get( '/blocked' );
		$sut->post_json( '/search', array() );
		$sut->post_json( '/search-waf', array() );
		$sut->get( '/slow' );

		$failed = $sut->failed_requests();
		$this->assertSame( array( home_url( '/login-wall' ), home_url( '/blocked' ), home_url( '/search-waf' ), home_url( '/slow' ) ), array_column( $failed, 'url' ), 'A 200 and a 404 answer whether the page exists, and so does the search\'s JSON 400' );
		$this->assertSame( array( 302, 403, 400, 0 ), array_column( $failed, 'status' ) );
		$this->assertSame( 'https://elsewhere.test/login (query removed)', $failed[0]['location'], 'Without the query, which can carry a token' );
		$this->assertSame( 'Timed out', $failed[3]['error'] );
		$this->assertSame( 'POST', $failed[2]['method'] );
		$this->assertSame( 'GET', $failed[3]['method'] );
		$this->assertIsInt( $failed[3]['ms'] );

		for ( $i = 0; $i < StoreResponses::MAX_FAILED_REQUESTS; $i++ ) {
			$sut->get( '/blocked-' . $i );
		}
		$this->assertCount( StoreResponses::MAX_FAILED_REQUESTS, $sut->failed_requests() );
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
