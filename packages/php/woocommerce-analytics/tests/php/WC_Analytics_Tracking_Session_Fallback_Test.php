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
		remove_all_filters( 'jetpack_woocommerce_analytics_event_props' );
		$this->reset_visitor_cache();
		parent::tear_down();
	}

	/**
	 * Clear the memoized visitor id so each test reads its own cookie.
	 */
	private function reset_visitor_cache(): void {
		$property = new \ReflectionProperty( WC_Analytics_Tracking::class, 'cached_visitor_id' );
		$property->setAccessible( true );
		$property->setValue( null, null );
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
		$props = $this->purchase_properties();

		$this->assertMatchesRegularExpression( self::UUID_V5, $props['session_id'] );
		$this->assertSame( WC_Analytics_Tracking::get_fallback_session_id( self::VISITOR ), $props['session_id'] );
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

		$this->assertSame( WC_Analytics_Tracking::get_fallback_session_id( self::VISITOR ), $this->purchase_properties()['session_id'] );
	}

	/**
	 * Tracks-only stores never write the session cookie; their events stay as they were.
	 */
	public function test_no_fallback_when_clickhouse_is_disabled(): void {
		remove_all_filters( 'woocommerce_analytics_clickhouse_enabled' );

		$this->assertNull( $this->purchase_properties()['session_id'] );
	}

	/**
	 * Events the client sends through the proxy keep their own session handling.
	 */
	public function test_no_fallback_for_client_supplied_events(): void {
		$props = WC_Analytics_Tracking::get_properties( 'woocommerceanalytics_page_view', array(), true );

		$this->assertNull( $props['session_id'] );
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

		$this->purchase_properties();

		$this->assertSame( WC_Analytics_Tracking::get_fallback_session_id( self::VISITOR ), $seen );
	}

	/**
	 * One session per visitor per UTC day.
	 */
	public function test_fallback_session_id_is_stable_per_visitor_and_utc_day(): void {
		$morning = gmmktime( 0, 0, 0, 11, 30, 2026 );
		$night   = gmmktime( 23, 59, 59, 11, 30, 2026 );

		$this->assertSame(
			WC_Analytics_Tracking::get_fallback_session_id( self::VISITOR, $morning ),
			WC_Analytics_Tracking::get_fallback_session_id( self::VISITOR, $night )
		);
		$this->assertNotSame(
			WC_Analytics_Tracking::get_fallback_session_id( self::VISITOR, $night ),
			WC_Analytics_Tracking::get_fallback_session_id( self::VISITOR, $night + 1 ),
			'A new UTC day starts a new session.'
		);
		$this->assertNotSame(
			WC_Analytics_Tracking::get_fallback_session_id( self::VISITOR, $morning ),
			WC_Analytics_Tracking::get_fallback_session_id( 'another-visitor', $morning ),
			'Another visitor gets another session.'
		);
	}
}
