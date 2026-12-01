<?php
/**
 * Tests for the fallback session id on server-side events.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use WorDBless\BaseTestCase;

/**
 * A server-side event whose request lost the session cookie still carries a session id,
 * because ClickHouse ingestion drops events without one.
 */
class WC_Analytics_Tracking_Session_Fallback_Test extends BaseTestCase {

	const VISITOR = 'oEZrV0/o6ozJet++P6UhCuhn';

	const COOKIE_SESSION = 'd58f2527-b6a6-47e3-a27e-95a574a616de';

	const UUID_V5 = '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

	/**
	 * Start each test with a visitor cookie, no session cookie and ClickHouse on.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_visitor_cache();
		$this->set_pixel_batch_queue( array() );
		$_COOKIE['tk_ai'] = self::VISITOR;
		unset( $_COOKIE['woocommerceanalytics_session'] );
		add_filter( 'woocommerce_analytics_clickhouse_enabled', '__return_true' );
	}

	/**
	 * Clean up cookies, filters and the cached visitor id.
	 */
	public function tear_down(): void {
		unset( $_COOKIE['tk_ai'], $_COOKIE['woocommerceanalytics_session'] );
		remove_all_filters( 'woocommerce_analytics_clickhouse_enabled' );
		remove_all_filters( 'woocommerce_analytics_experimental_proxy_tracking_enabled' );
		remove_all_filters( 'jetpack_woocommerce_analytics_event_props' );
		$this->reset_visitor_cache();
		$this->set_pixel_batch_queue( array() );
		parent::tear_down();
	}

	/**
	 * Clear the memoized visitor id and IP so each test reads its own request.
	 */
	private function reset_visitor_cache(): void {
		foreach ( array( 'cached_visitor_id', 'cached_ip' ) as $name ) {
			$property = new \ReflectionProperty( WC_Analytics_Tracking::class, $name );
			$property->setAccessible( true );
			$property->setValue( null, null );
		}
	}

	/**
	 * Read or replace the pixels queued for shutdown delivery.
	 *
	 * @param array|null $queue Queue to set; null to only read it.
	 * @return array
	 */
	private function set_pixel_batch_queue( ?array $queue = null ): array {
		$property = new \ReflectionProperty( WC_Analytics_Tracking::class, 'pixel_batch_queue' );
		$property->setAccessible( true );
		if ( null !== $queue ) {
			$property->setValue( null, $queue );
		}
		return $property->getValue();
	}

	/**
	 * Set the session cookie the way the client writes it.
	 *
	 * @param string $session_id Session id to store.
	 */
	private function set_session_cookie( string $session_id ): void {
		$_COOKIE['woocommerceanalytics_session'] = rawurlencode( wp_json_encode( array( 'session_id' => $session_id ) ) );
	}

	/**
	 * The fallback session id for a visitor.
	 *
	 * @param string   $visitor_id Visitor id.
	 * @param int|null $now        Unix time.
	 * @return string
	 */
	private function fallback( string $visitor_id, ?int $now = null ): string {
		$method = new \ReflectionMethod( WC_Analytics_Tracking::class, 'get_fallback_session_id' );
		$method->setAccessible( true );
		return $method->invoke( null, $visitor_id, $now );
	}

	/**
	 * Assert the purchase gets the visitor's fallback, whichever side of UTC midnight it was built.
	 */
	private function assertPurchaseGetsFallback(): void {
		$before = $this->fallback( self::VISITOR );
		$actual = $this->purchase_properties()['session_id'];
		$after  = $this->fallback( self::VISITOR );

		$this->assertContains( $actual, array( $before, $after ) );
	}

	/**
	 * Properties of a server-fired purchase event.
	 *
	 * @return array
	 */
	private function purchase_properties(): array {
		return WC_Analytics_Tracking::get_properties( 'woocommerceanalytics_product_purchase', array( 'pi' => 1 ) );
	}

	/**
	 * A purchase after the session cookie expired gets the visitor's fallback session id.
	 */
	public function test_event_without_session_cookie_gets_fallback_session_id(): void {
		$this->assertMatchesRegularExpression( self::UUID_V5, $this->purchase_properties()['session_id'] );
		$this->assertPurchaseGetsFallback();
	}

	/**
	 * The cookie's session id is kept when it is valid.
	 */
	public function test_valid_cookie_session_id_is_kept(): void {
		$this->set_session_cookie( self::COOKIE_SESSION );

		$this->assertSame( self::COOKIE_SESSION, $this->purchase_properties()['session_id'] );
	}

	/**
	 * A malformed cookie session id would be dropped by ingestion too, so it is replaced.
	 */
	public function test_malformed_cookie_session_id_is_replaced(): void {
		$this->set_session_cookie( 'not-a-uuid' );

		$this->assertPurchaseGetsFallback();
	}

	/**
	 * Tracks-only stores never write the session cookie; their events stay as they were.
	 */
	public function test_no_fallback_when_clickhouse_is_disabled(): void {
		remove_all_filters( 'woocommerce_analytics_clickhouse_enabled' );

		$this->assertNull( $this->purchase_properties()['session_id'] );
	}

	/**
	 * Events the client sends through the proxy are left as they were.
	 */
	public function test_no_fallback_for_client_supplied_events(): void {
		$props = WC_Analytics_Tracking::get_properties( 'woocommerceanalytics_page_view', array(), true );

		$this->assertNull( $props['session_id'] );
	}

	/**
	 * A cookie-less request with an IP-hash visitor id (proxy tracking) is usually a crawler.
	 */
	public function test_no_fallback_without_tk_ai_cookie(): void {
		unset( $_COOKIE['tk_ai'] );
		add_filter( 'woocommerce_analytics_experimental_proxy_tracking_enabled', '__return_true' );
		$server              = $_SERVER;
		$_SERVER['REMOTE_ADDR']     = '8.8.8.8';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

		try {
			$props = $this->purchase_properties();
		} finally {
			$_SERVER = $server;
		}

		$this->assertNotEmpty( $props['_ui'], 'Proxy tracking gives the request an IP-hash visitor id.' );
		$this->assertNull( $props['session_id'] );
	}

	/**
	 * Common properties built without an event name are not stamped with one visitor's session.
	 */
	public function test_no_fallback_without_event_name(): void {
		$this->assertNull( WC_Analytics_Tracking::get_properties( '', array() )['session_id'] );
	}

	/**
	 * The event-props filter sees the fallback, so a callback that keeps a valid id defers to it.
	 */
	public function test_filter_receives_fallback_session_id(): void {
		$seen = null;
		add_filter(
			'jetpack_woocommerce_analytics_event_props',
			static function ( $props ) use ( &$seen ) {
				$seen = $props['session_id'] ?? null;
				return $props;
			}
		);

		$props = $this->purchase_properties();

		$this->assertMatchesRegularExpression( self::UUID_V5, $seen );
		$this->assertSame( $props['session_id'], $seen );
	}

	/**
	 * An event a filter opts into ClickHouse on a store with ClickHouse off still gets a session id there.
	 */
	public function test_per_event_clickhouse_opt_in_gets_fallback_session_id(): void {
		remove_all_filters( 'woocommerce_analytics_clickhouse_enabled' );
		add_filter(
			'jetpack_woocommerce_analytics_event_props',
			static function ( $props ) {
				$props['ch'] = 1;
				return $props;
			}
		);

		WC_Analytics_Tracking::record_event( 'product_purchase' );

		$ch_pixels = array_values(
			array_filter(
				$this->set_pixel_batch_queue(),
				static function ( $url ) {
					return 0 === strpos( $url, Pixel_Builder::CH_PIXEL_URL );
				}
			)
		);
		$this->assertCount( 1, $ch_pixels );
		parse_str( (string) wp_parse_url( $ch_pixels[0], PHP_URL_QUERY ), $query );
		$this->assertMatchesRegularExpression( self::UUID_V5, $query['session_id'] ?? '' );
	}

	/**
	 * One session per visitor per UTC day.
	 */
	public function test_fallback_session_id_is_stable_per_visitor_and_utc_day(): void {
		$morning = gmmktime( 0, 0, 0, 11, 30, 2026 );
		$night   = gmmktime( 23, 59, 59, 11, 30, 2026 );

		$this->assertSame(
			$this->fallback( self::VISITOR, $morning ),
			$this->fallback( self::VISITOR, $night )
		);
		$this->assertNotSame(
			$this->fallback( self::VISITOR, $night ),
			$this->fallback( self::VISITOR, $night + 1 ),
			'A new UTC day starts a new session.'
		);
		$this->assertNotSame(
			$this->fallback( self::VISITOR, $morning ),
			$this->fallback( 'another-visitor', $morning ),
			'Another visitor gets another session.'
		);
	}
}
