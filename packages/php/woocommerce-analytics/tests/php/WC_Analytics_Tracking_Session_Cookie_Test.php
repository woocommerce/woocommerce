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
 * Each test runs in its own process, where no output has been sent yet, so the cookie can be written.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WC_Analytics_Tracking_Session_Cookie_Test extends BaseTestCase {

	const VISITOR = 'oEZrV0/o6ozJet++P6UhCuhn';

	const COOKIE_SESSION = 'd58f2527-b6a6-47e3-a27e-95a574a616de';

	const UUID_V5 = '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

	/**
	 * Start each test over HTTPS with a visitor cookie, no session cookie and ClickHouse on.
	 */
	public function set_up(): void {
		parent::set_up();
		$_SERVER['HTTPS'] = 'on';
		$_COOKIE['tk_ai'] = self::VISITOR;
		add_filter( 'woocommerce_analytics_clickhouse_enabled', '__return_true' );
	}

	/**
	 * The id of the session the request wrote to the cookie, or null.
	 *
	 * @return string|null
	 */
	private function written_session_id(): ?string {
		$property = new \ReflectionProperty( WC_Analytics_Tracking::class, 'written_session_id' );
		$property->setAccessible( true );
		return $property->getValue();
	}

	/**
	 * Start a new request: nothing written yet and no pixels queued.
	 */
	private function start_request(): void {
		foreach ( array( 'written_session_id' => null, 'pixel_batch_queue' => array() ) as $name => $value ) {
			$property = new \ReflectionProperty( WC_Analytics_Tracking::class, $name );
			$property->setAccessible( true );
			$property->setValue( null, $value );
		}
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
	 * The purchase starts a session in the cookie, which the next page continues.
	 */
	public function test_event_without_session_cookie_starts_a_session_in_the_cookie(): void {
		$purchase = $this->record_purchase();

		$this->assertMatchesRegularExpression( self::UUID_V5, (string) $purchase );
		$this->assertSame( $purchase, $this->written_session_id() );
	}

	/**
	 * Each item of an order records an event, and they all share the session.
	 */
	public function test_events_in_one_request_share_the_session(): void {
		$first  = $this->record_purchase();
		$second = $this->record_purchase();

		$this->assertSame( $first, $second );
		$this->assertSame( $first, $this->written_session_id() );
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
		$_COOKIE['woocommerceanalytics_session'] = rawurlencode( wp_json_encode( array( 'session_id' => self::COOKIE_SESSION ) ) );

		$this->assertSame( self::COOKIE_SESSION, $this->record_purchase() );
		$this->assertNull( $this->written_session_id() );
	}

	/**
	 * A malformed cookie would carry a broken id onto the next page, so it is replaced.
	 */
	public function test_malformed_session_cookie_is_replaced(): void {
		$_COOKIE['woocommerceanalytics_session'] = rawurlencode( wp_json_encode( array( 'session_id' => 'not-a-uuid' ) ) );

		$purchase = $this->record_purchase();

		$this->assertMatchesRegularExpression( self::UUID_V5, (string) $purchase );
		$this->assertSame( $purchase, $this->written_session_id() );
	}

	/**
	 * The cookie carries the id the event was sent with, including one a callback such as Woo Ads set.
	 */
	public function test_session_cookie_gets_the_filtered_session_id(): void {
		$this->filter_session_id( self::COOKIE_SESSION );

		$this->assertSame( self::COOKIE_SESSION, $this->record_purchase() );
		$this->assertSame( self::COOKIE_SESSION, $this->written_session_id() );
	}

	/**
	 * Browsers drop a `secure` cookie sent over HTTP, so the event keeps the daily fallback.
	 */
	public function test_http_request_keeps_the_daily_fallback(): void {
		unset( $_SERVER['HTTPS'] );

		$this->assertSame( $this->daily_fallback(), $this->record_purchase() );
		$this->assertNull( $this->written_session_id() );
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

		$this->assertSame( $this->daily_fallback(), $this->record_purchase() );
		$this->assertNull( $this->written_session_id() );
	}

	/**
	 * Events the client sends through the proxy write no cookie, even when the one they carry is malformed.
	 */
	public function test_no_session_cookie_for_client_supplied_events(): void {
		$_COOKIE['woocommerceanalytics_session'] = rawurlencode( wp_json_encode( array( 'session_id' => 'not-a-uuid' ) ) );

		WC_Analytics_Tracking::record_event( 'page_view', array(), true );

		$this->assertNull( $this->written_session_id() );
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
		$this->assertNull( $this->written_session_id() );
	}

	/**
	 * A shopper who denied statistics consent gets no session cookie.
	 */
	public function test_no_session_cookie_without_consent(): void {
		require_once __DIR__ . '/mocks/wp-has-consent-function.php';

		$this->record_purchase();

		$this->assertNull( $this->written_session_id() );
	}

	/**
	 * The client decodes the value with decodeURIComponent() and JSON.parse(); its test reads this same string.
	 */
	public function test_session_cookie_is_written_the_way_the_client_reads_it(): void {
		$method = new \ReflectionMethod( WC_Analytics_Tracking::class, 'get_session_cookie' );
		$method->setAccessible( true );
		$now = gmmktime( 10, 0, 0, 12, 3, 2026 );

		$this->assertSame(
			array(
				'%7B%22session_id%22%3A%22f27a5984-6585-5a86-aa2e-9e55462c9c77%22%7D',
				array(
					'expires'  => $now + 30 * MINUTE_IN_SECONDS,
					'path'     => '/',
					'secure'   => true,
					'samesite' => 'Strict',
				),
			),
			$method->invoke( null, 'f27a5984-6585-5a86-aa2e-9e55462c9c77', $now )
		);
	}
}
