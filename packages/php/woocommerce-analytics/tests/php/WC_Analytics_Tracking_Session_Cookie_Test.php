<?php
/**
 * Tests for the session cookie a server-side event writes when the request had none.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use WorDBless\BaseTestCase;

/**
 * After the session cookie expired, a server-side event starts a session in the cookie, so the
 * next page continues it instead of starting another one.
 *
 * Each test runs in its own process, so the stand-ins for setrawcookie() and headers_sent() take effect.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WC_Analytics_Tracking_Session_Cookie_Test extends BaseTestCase {

	const VISITOR = 'oEZrV0/o6ozJet++P6UhCuhn';

	const COOKIE_SESSION = 'd58f2527-b6a6-47e3-a27e-95a574a616de';

	const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

	/**
	 * Start each same-origin test over HTTPS, before any output, with a visitor cookie, no session cookie and ClickHouse on.
	 */
	public function set_up(): void {
		parent::set_up();
		require_once __DIR__ . '/mocks/setrawcookie-function.php';
		require_once __DIR__ . '/mocks/headers-sent-function.php';
		$GLOBALS['wc_analytics_sent_cookies'] = array();
		$GLOBALS['wc_analytics_headers_sent'] = false;
		$_SERVER['HTTPS']                      = 'on';
		$_SERVER['HTTP_SEC_FETCH_SITE']        = 'same-origin';
		$_COOKIE['tk_ai']                      = self::VISITOR;
		add_filter( 'woocommerce_analytics_clickhouse_enabled', '__return_true' );
	}

	/**
	 * Clear the request headers the cross-site tests set.
	 */
	public function tear_down(): void {
		unset( $_SERVER['HTTP_SEC_FETCH_DEST'], $_SERVER['REQUEST_METHOD'] );
		parent::tear_down();
	}

	/**
	 * Make the request come from another site, as a browser describes it.
	 *
	 * @param string $method HTTP method.
	 * @param string $dest   `Sec-Fetch-Dest` header.
	 */
	private function come_from_another_site( string $method, string $dest ): void {
		$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
		$_SERVER['HTTP_SEC_FETCH_DEST'] = $dest;
		$_SERVER['REQUEST_METHOD']      = $method;
	}

	/**
	 * Set the session cookie as WordPress hands it over: URL-decoded by PHP, then slashed.
	 *
	 * @param array $data Cookie data, as the client writes it.
	 */
	private function set_session_cookie( array $data ): void {
		$_COOKIE['woocommerceanalytics_session'] = wp_slash( wp_json_encode( $data ) );
	}

	/**
	 * The cookies the request sent.
	 *
	 * @return array[]
	 */
	private function sent_cookies(): array {
		return $GLOBALS['wc_analytics_sent_cookies'];
	}

	/**
	 * Start a new request: no cookie sent yet and no pixels queued.
	 */
	private function start_request(): void {
		foreach ( array( 'written_session_id' => null, 'pixel_batch_queue' => array() ) as $name => $value ) {
			$property = new \ReflectionProperty( WC_Analytics_Tracking::class, $name );
			$property->setAccessible( true );
			$property->setValue( null, $value );
		}
		$GLOBALS['wc_analytics_sent_cookies'] = array();
	}

	/**
	 * The queued ClickHouse pixel URLs.
	 *
	 * @return string[]
	 */
	private function queued_ch_pixels(): array {
		$property = new \ReflectionProperty( WC_Analytics_Tracking::class, 'pixel_batch_queue' );
		$property->setAccessible( true );
		return array_values(
			array_filter(
				$property->getValue(),
				static function ( $url ) {
					return 0 === strpos( $url, Pixel_Builder::CH_PIXEL_URL . '?' );
				}
			)
		);
	}

	/**
	 * Record a server-fired purchase and return the session id of its ClickHouse pixel.
	 *
	 * @return string|null
	 */
	private function record_purchase(): ?string {
		WC_Analytics_Tracking::record_event( 'product_purchase', array( 'pi' => 1 ) );

		$ch = $this->queued_ch_pixels();
		if ( ! $ch ) {
			return null;
		}
		parse_str( (string) wp_parse_url( end( $ch ), PHP_URL_QUERY ), $query );
		return $query['session_id'] ?? null;
	}

	/**
	 * The visitor's daily fallback session id, for events whose session cannot go into the cookie.
	 *
	 * @return string
	 */
	private function daily_fallback(): string {
		$method = new \ReflectionMethod( WC_Analytics_Tracking::class, 'get_fallback_session_id' );
		$method->setAccessible( true );
		return $method->invoke( null, self::VISITOR, null );
	}

	/**
	 * Record a purchase and assert it gets the daily fallback and sends no cookie.
	 */
	private function assertPurchaseKeepsTheDailyFallback(): void {
		$before   = $this->daily_fallback();
		$purchase = $this->record_purchase();

		// The UTC day can change during the event.
		$this->assertContains( $purchase, array( $before, $this->daily_fallback() ) );
		$this->assertSame( array(), $this->sent_cookies() );
	}

	/**
	 * When a session cookie written at a given time expires.
	 *
	 * @param int $now Unix time.
	 * @return int
	 */
	private function cookie_expiry( int $now ): int {
		$method = new \ReflectionMethod( WC_Analytics_Tracking::class, 'get_session_cookie_expiry' );
		$method->setAccessible( true );
		return $method->invoke( null, $now );
	}

	/**
	 * Replace the session id an event-props filter returns.
	 *
	 * @param string $session_id Session id the filter sets.
	 */
	private function filter_session_id( string $session_id ): void {
		add_filter(
			'jetpack_woocommerce_analytics_event_props',
			static function ( $props ) use ( $session_id ) {
				$props['session_id'] = $session_id;
				return $props;
			}
		);
	}

	/**
	 * The purchase starts a session in a cookie the client can read on the next page.
	 */
	public function test_event_without_session_cookie_starts_a_session_in_the_cookie(): void {
		$sent_from = time();
		$purchase  = $this->record_purchase();

		$this->assertMatchesRegularExpression( self::UUID_V4, (string) $purchase );
		$this->assertCount( 1, $this->sent_cookies() );
		$cookie = $this->sent_cookies()[0];
		$this->assertSame( 'woocommerceanalytics_session', $cookie['name'] );
		// The client reads it with decodeURIComponent() and JSON.parse().
		$this->assertSame( array( 'session_id' => $purchase ), json_decode( rawurldecode( $cookie['value'] ), true ) );
		$this->assertSame( '/', $cookie['options']['path'] );
		$this->assertTrue( $cookie['options']['secure'] );
		$this->assertSame( 'Lax', $cookie['options']['samesite'] );
		$this->assertGreaterThanOrEqual( $this->cookie_expiry( $sent_from ), $cookie['options']['expires'] );
		$this->assertLessThanOrEqual( $this->cookie_expiry( time() ), $cookie['options']['expires'] );
	}

	/**
	 * Like the client's, the cookie lasts 30 minutes, past midnight UTC too.
	 */
	public function test_session_cookie_expires_30_minutes_after_it_is_written(): void {
		$this->assertSame( gmmktime( 12, 30, 0, 12, 3, 2026 ), $this->cookie_expiry( gmmktime( 12, 0, 0, 12, 3, 2026 ) ) );
		$this->assertSame( gmmktime( 0, 25, 0, 12, 4, 2026 ), $this->cookie_expiry( gmmktime( 23, 55, 0, 12, 3, 2026 ) ) );
	}

	/**
	 * The ClickHouse filter is read once per event, so the event's session id and the cookie cannot disagree.
	 */
	public function test_clickhouse_filter_is_read_once_per_event(): void {
		$reads = 0;
		add_filter(
			'woocommerce_analytics_clickhouse_enabled',
			static function ( $enabled ) use ( &$reads ) {
				++$reads;
				return $enabled;
			}
		);

		$purchase = $this->record_purchase();

		$this->assertSame( 1, $reads );
		$this->assertSame( array( 'session_id' => $purchase ), json_decode( rawurldecode( $this->sent_cookies()[0]['value'] ), true ) );
	}

	/**
	 * Each item of an order records an event: they share the session, and the cookie is sent once.
	 */
	public function test_events_in_one_request_share_the_session(): void {
		$sessions = array( $this->record_purchase(), $this->record_purchase(), $this->record_purchase() );

		$this->assertCount( 3, $this->queued_ch_pixels() );
		$this->assertCount( 1, array_unique( $sessions ) );
		$this->assertCount( 1, $this->sent_cookies() );
	}

	/**
	 * A visitor's second visit the same day is a separate session, not the first one's.
	 */
	public function test_separate_visits_the_same_day_get_separate_sessions(): void {
		$morning = $this->record_purchase();
		$this->start_request();
		$afternoon = $this->record_purchase();

		$this->assertNotSame( $morning, $afternoon );
		$this->assertNotSame( $this->daily_fallback(), $afternoon );
	}

	/**
	 * A live session belongs to the client, so the server leaves its cookie alone.
	 */
	public function test_valid_session_cookie_is_kept(): void {
		$this->set_session_cookie(
			array(
				'session_id'   => self::COOKIE_SESSION,
				'landing_page' => '["Shop"]',
			)
		);

		$this->assertSame( self::COOKIE_SESSION, $this->record_purchase() );
		$this->assertSame( array(), $this->sent_cookies() );
	}

	/**
	 * A landing page title such as "100%DEAL" must not make a live cookie read as broken.
	 */
	public function test_valid_session_cookie_with_a_percent_sign_is_kept(): void {
		$this->set_session_cookie(
			array(
				'session_id'   => self::COOKIE_SESSION,
				'landing_page' => '["Shop","100%DEAL bundle"]',
			)
		);

		$this->assertSame( self::COOKIE_SESSION, $this->record_purchase() );
		$this->assertSame( array(), $this->sent_cookies() );
	}

	/**
	 * A malformed cookie would carry a broken id onto the next page, so it is replaced.
	 */
	public function test_malformed_session_cookie_is_replaced(): void {
		$this->set_session_cookie( array( 'session_id' => 'not-a-uuid' ) );

		$purchase = $this->record_purchase();

		$this->assertMatchesRegularExpression( self::UUID_V4, (string) $purchase );
		$this->assertCount( 1, $this->sent_cookies() );
	}

	/**
	 * The cookie carries the id the event was sent with, including one a callback such as Woo Ads set.
	 */
	public function test_session_cookie_gets_the_filtered_session_id(): void {
		$this->filter_session_id( self::COOKIE_SESSION );

		$this->assertSame( self::COOKIE_SESSION, $this->record_purchase() );
		$this->assertCount( 1, $this->sent_cookies() );
		$this->assertSame(
			array( 'session_id' => self::COOKIE_SESSION ),
			json_decode( rawurldecode( $this->sent_cookies()[0]['value'] ), true )
		);
	}

	/**
	 * Browsers drop a `secure` cookie sent over HTTP, so the event keeps the daily fallback.
	 */
	public function test_http_request_keeps_the_daily_fallback(): void {
		unset( $_SERVER['HTTPS'] );

		$this->assertPurchaseKeepsTheDailyFallback();
	}

	/**
	 * A page loaded from a link on another site sends the `SameSite=Lax` cookie, so a missing one has expired.
	 */
	public function test_page_load_from_another_site_starts_a_session_in_the_cookie(): void {
		$this->come_from_another_site( 'GET', 'document' );

		$purchase = $this->record_purchase();

		$this->assertMatchesRegularExpression( self::UUID_V4, (string) $purchase );
		$this->assertCount( 1, $this->sent_cookies() );
	}

	/**
	 * A form post from another site, such as a payment page returning, leaves the cookie behind, so the session may still be live.
	 */
	public function test_form_post_from_another_site_keeps_the_daily_fallback(): void {
		$this->come_from_another_site( 'POST', 'document' );

		$this->assertPurchaseKeepsTheDailyFallback();
	}

	/**
	 * A frame on another site leaves the cookie behind.
	 */
	public function test_frame_on_another_site_keeps_the_daily_fallback(): void {
		$this->come_from_another_site( 'GET', 'iframe' );

		$this->assertPurchaseKeepsTheDailyFallback();
	}

	/**
	 * A request another site makes in the background leaves the cookie behind.
	 */
	public function test_background_request_from_another_site_keeps_the_daily_fallback(): void {
		$this->come_from_another_site( 'GET', 'image' );

		$this->assertPurchaseKeepsTheDailyFallback();
	}

	/**
	 * A browser or proxy that leaves out the header may also have dropped a live session cookie.
	 */
	public function test_request_without_fetch_metadata_keeps_the_daily_fallback(): void {
		unset( $_SERVER['HTTP_SEC_FETCH_SITE'] );

		$this->assertPurchaseKeepsTheDailyFallback();
	}

	/**
	 * Only a page load the browser marks as cross-site sends the cookie, not one with no site header.
	 */
	public function test_page_load_without_a_site_header_keeps_the_daily_fallback(): void {
		$this->come_from_another_site( 'GET', 'document' );
		unset( $_SERVER['HTTP_SEC_FETCH_SITE'] );

		$this->assertPurchaseKeepsTheDailyFallback();
	}

	/**
	 * A sibling subdomain, or an address typed or bookmarked, sends the cookie too.
	 *
	 * @dataProvider provide_same_site_requests
	 *
	 * @param string $site `Sec-Fetch-Site` header.
	 */
	public function test_same_site_request_starts_a_session_in_the_cookie( string $site ): void {
		$_SERVER['HTTP_SEC_FETCH_SITE'] = $site;

		$purchase = $this->record_purchase();

		$this->assertMatchesRegularExpression( self::UUID_V4, (string) $purchase );
		$this->assertCount( 1, $this->sent_cookies() );
	}

	/**
	 * `Sec-Fetch-Site` values besides the `same-origin` every test starts with.
	 *
	 * @return array<string, array{string}>
	 */
	public static function provide_same_site_requests(): array {
		return array(
			'sibling subdomain' => array( 'same-site' ),
			'typed or bookmarked' => array( 'none' ),
		);
	}

	/**
	 * After output has started the cookie cannot be written, so the event keeps the daily fallback.
	 */
	public function test_request_after_output_keeps_the_daily_fallback(): void {
		$GLOBALS['wc_analytics_headers_sent'] = true;

		$this->assertPurchaseKeepsTheDailyFallback();
	}

	/**
	 * Without store-wide ClickHouse the client tracks no sessions, so a per-event opt-in writes no cookie.
	 */
	public function test_per_event_clickhouse_opt_in_keeps_the_daily_fallback(): void {
		remove_all_filters( 'woocommerce_analytics_clickhouse_enabled' );
		add_filter(
			'jetpack_woocommerce_analytics_event_props',
			static function ( $props ) {
				$props['ch'] = 1;
				return $props;
			}
		);

		$this->assertPurchaseKeepsTheDailyFallback();
	}

	/**
	 * Events the client sends through the proxy write no cookie, even when the one they carry is malformed.
	 */
	public function test_no_session_cookie_for_client_supplied_events(): void {
		$this->set_session_cookie( array( 'session_id' => 'not-a-uuid' ) );

		WC_Analytics_Tracking::record_event( 'page_view', array(), true );

		$this->assertSame( array(), $this->sent_cookies() );
	}

	/**
	 * A cookie-less visitor that proxy tracking records by IP is usually a crawler, so it gets no session cookie.
	 */
	public function test_no_session_cookie_without_tk_ai_cookie(): void {
		unset( $_COOKIE['tk_ai'] );
		add_filter( 'woocommerce_analytics_experimental_proxy_tracking_enabled', '__return_true' );
		$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
		$this->filter_session_id( self::COOKIE_SESSION );

		$this->record_purchase();

		$this->assertNotEmpty( $this->queued_ch_pixels(), 'Proxy tracking records the event with an IP-hash visitor id.' );
		$this->assertSame( array(), $this->sent_cookies() );
	}

	/**
	 * Consent is checked before the cookie is written, so a shopper who denied it gets none.
	 */
	public function test_no_session_cookie_without_consent(): void {
		require_once __DIR__ . '/mocks/wp-has-consent-function.php';

		$this->record_purchase();

		$this->assertSame( array(), $this->sent_cookies() );
	}

	/**
	 * A consent plugin that sets the consent type in the browser leaves PHP granting consent, so the cookie waits for the shopper to allow statistics.
	 */
	public function test_no_session_cookie_before_the_shopper_allows_statistics(): void {
		require_once __DIR__ . '/mocks/wp-consent-api-cookie-functions.php';
		add_filter( 'wp_consent_api_waitfor_consent_hook', '__return_true' );

		$this->assertPurchaseKeepsTheDailyFallback();
	}

	/**
	 * A shopper who allowed statistics gets the cookie, even before the consent type is set in the browser.
	 */
	public function test_session_cookie_once_the_shopper_allows_statistics(): void {
		require_once __DIR__ . '/mocks/wp-consent-api-cookie-functions.php';
		add_filter( 'wp_consent_api_waitfor_consent_hook', '__return_true' );
		$_COOKIE['wp_consent_statistics'] = 'allow';

		$purchase = $this->record_purchase();

		$this->assertMatchesRegularExpression( self::UUID_V4, (string) $purchase );
		$this->assertCount( 1, $this->sent_cookies() );
	}

	/**
	 * A consent type PHP can read decides on its own: under opt-out, a shopper who has not chosen is tracked and gets the cookie.
	 */
	public function test_session_cookie_under_an_opt_out_consent_type(): void {
		require_once __DIR__ . '/mocks/wp-consent-api-cookie-functions.php';
		$this->filter_consent_type( 'optout' );

		$this->record_purchase();

		$this->assertCount( 1, $this->sent_cookies() );
	}

	/**
	 * When the browser can replace the consent type, an opt-out fallback type does not decide, so the cookie waits for `allow`.
	 */
	public function test_no_session_cookie_under_an_opt_out_fallback_consent_type(): void {
		require_once __DIR__ . '/mocks/wp-consent-api-cookie-functions.php';
		add_filter( 'wp_consent_api_waitfor_consent_hook', '__return_true' );
		$this->filter_consent_type( 'optout' );

		$this->assertPurchaseKeepsTheDailyFallback();
	}

	/**
	 * Return the given consent type from wp_get_consent_type().
	 *
	 * @param string $consent_type Consent type.
	 */
	private function filter_consent_type( string $consent_type ): void {
		add_filter(
			'wp_get_consent_type',
			static function () use ( $consent_type ) {
				return $consent_type;
			}
		);
	}
}
