<?php
/**
 * WooCommerce Analytics Tracking for tracking frontend events
 *
 * This class is designed to work without WooCommerce dependencies,
 * so the proxy speed module can run it before WooCommerce loads.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use Automattic\Jetpack\Device_Detection;
use Automattic\Jetpack\Device_Detection\User_Agent_Info;
use Automattic\Woocommerce_Analytics;
use WP_Error;
use function Automattic\TracksSharedUtils\sanitize_url;
use function Automattic\TracksSharedUtils\url_props;

/**
 * WooCommerce Analytics Tracking class
 */
class WC_Analytics_Tracking {
	/**
	 * Event prefix.
	 *
	 * @var string
	 */
	const PREFIX = 'woocommerceanalytics_';

	/**
	 * Option name for storing daily salt data.
	 *
	 * @var string
	 */
	const DAILY_SALT_OPTION = 'woocommerce_analytics_daily_salt';

	/**
	 * Property names a client is authoritative for on the proxy path.
	 *
	 * The server's own values for these describe the /track request, not the page
	 * the event happened on. `_via_ref` is excluded despite sharing a header with
	 * `_dr`: it records what fired the pixel, and is not used for page attribution.
	 *
	 * @since 0.18.0
	 *
	 * @var string[]
	 */
	const CLIENT_OVERRIDABLE_PROPERTIES = array( '_lg', '_dl', '_dr' );

	/**
	 * Identity and envelope property names a client may never set.
	 *
	 * Each is already protected by merge ordering in `get_properties()` or by
	 * `Pixel_Builder::validate_and_sanitize()`. Listed anyway so that neither is
	 * the only thing standing between a client and the visitor id.
	 *
	 * @since 0.18.0
	 *
	 * @var string[]
	 */
	const RESERVED_IDENTITY_PROPERTIES = array( '_ui', '_ut', '_en', '_ts', 'browser_type', 'visitor_id_source' );

	/**
	 * Event property names only the server sets, such as the order reference on purchase events.
	 *
	 * @since 0.20.0
	 *
	 * @var string[]
	 */
	const SERVER_EVENT_PROPERTIES = array( 'order_id', Found_From::PROPERTY, 'cart_trigger' );

	/**
	 * Maximum number of events a single client request may record.
	 *
	 * Prevents the unauthenticated endpoint from creating unbounded pixel requests.
	 *
	 * @since 0.18.0
	 *
	 * @var int
	 */
	const MAX_CLIENT_EVENTS_PER_REQUEST = 50;

	/**
	 * Maximum number of properties a client may set on one event.
	 *
	 * @since 0.18.0
	 *
	 * @var int
	 */
	const MAX_CLIENT_PROPERTIES_PER_EVENT = 50;

	/**
	 * Maximum length of a single property value bound for the pixel URL.
	 *
	 * The payload limit still caps the full event, while this preserves attribution URLs.
	 *
	 * @since 0.18.0
	 *
	 * @var int
	 */
	const MAX_CLIENT_PROPERTY_LENGTH = 1000;

	/**
	 * Maximum length of a client-supplied event or property name.
	 *
	 * `Pixel_Builder` validates characters but not length.
	 *
	 * @since 0.18.0
	 *
	 * @var int
	 */
	const MAX_CLIENT_NAME_LENGTH = 100;

	/**
	 * Maximum number of members in a client-supplied array value.
	 *
	 * Avoids excessive work while fitting an array into the payload budget.
	 *
	 * @since 0.18.0
	 *
	 * @var int
	 */
	const MAX_CLIENT_ARRAY_MEMBERS = 50;

	/**
	 * Maximum total length of one event's client-supplied properties.
	 *
	 * Counts percent-encoded URL bytes, which can exceed a value's character count.
	 *
	 * @since 0.18.0
	 *
	 * @var int
	 */
	const MAX_CLIENT_PAYLOAD_LENGTH = 4096;

	/**
	 * Maximum length of a pixel URL this package will fire.
	 *
	 * This also bounds properties added after client properties are sanitized.
	 *
	 * @since 0.18.0
	 *
	 * @var int
	 */
	const MAX_PIXEL_URL_LENGTH = 8192;

	/**
	 * Session cookie name, shared with the client's `COOKIE_NAME`.
	 *
	 * @var string
	 */
	private const SESSION_COOKIE = 'woocommerceanalytics_session';

	/**
	 * Event queue.
	 *
	 * @var array
	 */
	protected static $event_queue = array();

	/**
	 * Batch pixel queue for batched requests.
	 *
	 * @var array
	 */
	private static $pixel_batch_queue = array();

	/**
	 * Whether the shutdown hook has been registered.
	 *
	 * @var bool
	 */
	private static $shutdown_hook_registered = false;

	/**
	 * Cached user IP address for the current request.
	 *
	 * @var string|null
	 */
	private static $cached_ip = null;

	/**
	 * Cached visitor ID for the current request.
	 *
	 * @var string|null
	 */
	private static $cached_visitor_id = null;

	/**
	 * Where the cached visitor ID came from: `tk_ai` or `ip_hash`.
	 *
	 * @var string|null
	 */
	private static $cached_visitor_id_source = null;

	/**
	 * Session id this request put in the session cookie. Later events in the request reuse it and
	 * do not write the cookie again.
	 *
	 * @var string|null
	 */
	private static $written_session_id = null;

	/**
	 * Memoized reserved property names for the current request.
	 *
	 * @var string[]|null
	 */
	private static $reserved_property_names = null;

	/**
	 * Whether record_event() sends events for this request: the shopper consented, is not a bot, and has a stable visitor id.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @since 0.20.0
	 *
	 * @return bool
	 */
	public static function can_record_events() {
		if ( ! Consent_Manager::has_analytics_consent() ) {
			return false;
		}

		if ( User_Agent_Info::is_bot() ) {
			return false;
		}

		// No stable visitor id (e.g. no tk_ai cookie); see get_visitor_id().
		return ! empty( self::get_visitor_id() );
	}

	/**
	 * Record an event in Tracks and ClickHouse (If enabled).
	 *
	 * @since 0.18.0 Added the `$is_client_supplied` parameter.
	 *
	 * @param string $event_name The name of the event.
	 * @param array  $event_properties Custom properties to send with the event.
	 * @param bool   $is_client_supplied Whether $event_properties came from an untrusted
	 *                                   client. Reserved property names are stripped and the
	 *                                   rest are bounded when true. Defaults to false for
	 *                                   server-side callers.
	 *
	 * @return bool|WP_Error True on emit or deliberate skip (no consent, bot UA, or
	 *                       cookie-less context); WP_Error for an unusable client
	 *                       event name, or if the pixel could not be built or fired.
	 */
	public static function record_event( $event_name, $event_properties = array(), $is_client_supplied = false ) {
		if ( ! self::can_record_events() ) {
			return true; // Skip recording.
		}

		if ( $is_client_supplied ) {
			// Report invalid names because they cannot produce an event.
			if ( ! self::is_valid_client_name( $event_name ) ) {
				return new WP_Error( 'invalid_event_name', 'the event name is empty, too long, or not a string', 400 );
			}

			$event_properties = self::sanitize_client_properties( $event_properties );
		}

		$prefixed_event_name = self::PREFIX . $event_name;
		$properties          = self::get_properties( $prefixed_event_name, $event_properties, $is_client_supplied );

		// Record Tracks event.
		$tracks_error  = null;
		$tracks_result = self::record_tracks_event( $properties );
		if ( is_wp_error( $tracks_result ) ) {
			$tracks_error = $tracks_result;
		}

		// Record ClickHouse event, if applicable.
		$ch_error           = null;
		$clickhouse_enabled = Features::is_clickhouse_enabled();
		if ( $clickhouse_enabled || ( isset( $properties['ch'] ) && 1 === (int) $properties['ch'] ) ) {
			$properties['ch'] = 1;
			// Decided once, so the session id the event gets is the one the cookie carries.
			$write_cookie = self::needs_session_cookie( $is_client_supplied, $clickhouse_enabled );
			// Ingestion drops an event without a session id. Set after the event-props filter, so a
			// callback's own valid id wins and the Tracks pixel stays as it was.
			if ( self::needs_fallback_session_id( $properties, $is_client_supplied ) ) {
				$properties['session_id'] = self::get_server_session_id( $write_cookie );
			}
			if ( $write_cookie ) {
				self::write_session_cookie( $properties['session_id'] );
			}
			$ch_result = self::record_ch_event( $properties );
			if ( is_wp_error( $ch_result ) ) {
				$ch_error = $ch_result;
			}
		}

		// If both failed, return the Tracks error (primary), else the CH error, else true.
		if ( $tracks_error ) {
			return $tracks_error;
		}
		if ( $ch_error ) {
			return $ch_error;
		}

		return true;
	}

	/**
	 * Record an event whose properties came from an untrusted client.
	 *
	 * The entry point for the tracking proxy, through record_client_events(). A distinct
	 * method rather than a sanitizer callers must remember to invoke, so a wrong choice is
	 * visible at the call site.
	 *
	 * @since 0.18.0
	 *
	 * @param string $event_name The name of the event.
	 * @param array  $event_properties Client-supplied properties.
	 *
	 * @return bool|WP_Error True on emit or deliberate skip; WP_Error if pixel firing failed.
	 */
	public static function record_client_event( $event_name, $event_properties = array() ) {
		return self::record_event( $event_name, $event_properties, true );
	}

	/**
	 * Record a batch of events posted to the tracking proxy, shared by the REST route and the speed module.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 * @since 0.19.0
	 *
	 * @param mixed $events Decoded request body: a list of events, or a single event.
	 * @return array{success: bool, results: array} Per-event results; `success` is false when any event failed.
	 */
	public static function record_client_events( $events ) {
		if ( ! is_array( $events ) || isset( $events['event_name'] ) ) {
			$events = array( $events );
		}

		// Every event becomes an outbound pixel, so bound what an unauthenticated caller can fan out.
		if ( count( $events ) > self::MAX_CLIENT_EVENTS_PER_REQUEST ) {
			$events = array_slice( $events, 0, self::MAX_CLIENT_EVENTS_PER_REQUEST, true );
		}

		$results    = array();
		$has_errors = false;

		foreach ( $events as $index => $event ) {
			if ( empty( $event ) || ! is_array( $event ) ) {
				$results[ $index ] = array(
					'success' => false,
					'error'   => 'Invalid event format',
				);
				$has_errors        = true;
				continue;
			}

			$event_name = $event['event_name'] ?? null;
			$properties = $event['properties'] ?? array();
			if ( ! $event_name || ! is_string( $event_name ) || ! is_array( $properties ) ) {
				$results[ $index ] = array(
					'success' => false,
					'error'   => 'Missing event_name or invalid properties',
				);
				$has_errors        = true;
				continue;
			}

			$result = self::record_client_event( $event_name, $properties );

			if ( is_wp_error( $result ) ) {
				$results[ $index ] = array(
					'success' => false,
					'error'   => $result->get_error_message(),
				);
				$has_errors        = true;
				continue;
			}

			$results[ $index ] = array( 'success' => true );
		}

		return array(
			'success' => ! $has_errors,
			'results' => $results,
		);
	}

	/**
	 * Queue an event in the event queue which will be processed on the page load in client-side analytics.
	 *
	 * @param string $event_name The name of the event.
	 * @param array  $properties The event properties.
	 */
	public static function add_event_to_queue( $event_name, $properties = array() ) {
		self::$event_queue[] = array(
			'eventName' => $event_name,
			'props'     => $properties,
		);
	}

	/**
	 * Get the event queue.
	 *
	 * @return array The event queue.
	 */
	public static function get_event_queue() {
		return self::$event_queue;
	}

	/**
	 * Record an event in Tracks.
	 *
	 * @param array $properties Properties to send with the event.
	 * @return bool|WP_Error True for success or WP_Error if the event pixel could not be fired.
	 */
	private static function record_tracks_event( $properties = array() ) {
		$pixel_url = Pixel_Builder::build_tracks_url( $properties );

		if ( is_wp_error( $pixel_url ) ) {
			return $pixel_url;
		}

		return self::record_pixel_url( $pixel_url );
	}

	/**
	 * Record a ClickHouse event.
	 *
	 * @param array $properties The event properties.
	 * @return bool|WP_Error True for success or WP_Error if the event pixel could not be fired.
	 */
	private static function record_ch_event( $properties ) {
		$pixel_url = Pixel_Builder::build_ch_url( $properties );

		if ( is_wp_error( $pixel_url ) ) {
			return $pixel_url;
		}

		return self::record_pixel_url( $pixel_url );
	}

	/**
	 * Record a pixel URL using batching.
	 *
	 * @param string $pixel_url The pixel URL to record.
	 * @return bool|WP_Error True for success or WP_Error if the event pixel could not be fired.
	 */
	private static function record_pixel_url( $pixel_url ) {
		if ( empty( $pixel_url ) ) {
			return new WP_Error( 'invalid_pixel', 'cannot generate tracks pixel for given input', 400 );
		}

		if ( strlen( $pixel_url ) > self::MAX_PIXEL_URL_LENGTH ) {
			// The proxy endpoint reports this error back to its caller, but no
			// first-party call site checks the return value, so for those events the
			// log line is the only signal that one was dropped.
			$error_message = sprintf(
				'WooCommerce Analytics: dropped a %d byte pixel, over the %d byte limit.',
				strlen( $pixel_url ),
				self::MAX_PIXEL_URL_LENGTH
			);
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning( $error_message, array( 'source' => 'woocommerce-analytics' ) );
			} else {
				// Fallback for MU-plugin stage when WooCommerce logger is not available.
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( $error_message );
			}

			return new WP_Error( 'pixel_too_long', 'tracks pixel URL exceeds the maximum length', 400 );
		}

		// Check if batching is supported.
		$can_batch = ( class_exists( 'WpOrg\Requests\Requests' ) && method_exists( 'WpOrg\Requests\Requests', 'request_multiple' ) )
			|| ( class_exists( 'Requests' ) && method_exists( 'Requests', 'request_multiple' ) );

		if ( $can_batch ) {
			// Queue the pixel and send on shutdown.
			self::queue_pixel_for_batch( $pixel_url );
		} else {
			// Send immediately as batching is not supported.
			Pixel_Builder::send_pixel( $pixel_url );
		}

		return true;
	}

	/**
	 * Queue a pixel URL for batch sending.
	 *
	 * @param string $pixel The pixel URL to queue.
	 */
	private static function queue_pixel_for_batch( $pixel ) {
		self::$pixel_batch_queue[] = $pixel;

		// Register shutdown hook once.
		if ( ! self::$shutdown_hook_registered ) {
			add_action( 'shutdown', array( __CLASS__, 'send_batched_pixels' ), 20 );
			self::$shutdown_hook_registered = true;
		}
	}

	/**
	 * Send all queued pixels using batched non-blocking requests.
	 * This runs on the shutdown hook to batch all requests together.
	 *
	 * Uses Pixel_Builder for the actual sending via Requests library.
	 */
	public static function send_batched_pixels() {
		if ( empty( self::$pixel_batch_queue ) ) {
			return;
		}

		// Delegate to Pixel_Builder for batched sending.
		Pixel_Builder::send_pixels_batched( self::$pixel_batch_queue );

		// Clear the queue.
		self::$pixel_batch_queue = array();
	}

	/**
	 * Request-scoped — not for page output, see `get_page_common_properties()`.
	 *
	 * Includes the session cookie and `get_server_details()`, so this is only safe
	 * for events the server fires itself on an uncached request, which includes the
	 * proxy tracking endpoint.
	 *
	 * @return array The common properties.
	 */
	public static function get_common_properties() {
		return array_merge(
			self::get_session_properties(),
			self::get_page_common_properties(),
			self::get_server_details()
		);
	}

	/**
	 * Get the visitor's session properties from the session cookie.
	 *
	 * Request-derived, so these are for the server-fired path only. The client's
	 * SessionManager supplies these properties directly on events it sends. A cookie
	 * from write_session_cookie() has only the session id.
	 *
	 * @since 0.16.7
	 *
	 * @return array The session properties.
	 */
	private static function get_session_properties() {
		$session_details = self::get_session_details();

		// The client-writable cookie also affects first-party events.
		return array(
			'session_id'   => self::cap_property_value( $session_details['session_id'] ?? null ),
			'landing_page' => self::cap_json_list_value( $session_details['landing_page'] ?? null ),
			'is_engaged'   => self::cap_property_value( $session_details['is_engaged'] ?? null ),
		);
	}

	/**
	 * Get the common properties that are safe to embed in cacheable page HTML.
	 *
	 * Request headers and cookies are not part of the CDN cache key, so a property
	 * derived from one is attributed to every later visitor of the cached page.
	 * Anything request-derived belongs in `get_session_properties()` or
	 * `get_server_details()`, which only reach the server-fired path.
	 *
	 * Two exceptions, neither of them licence to add a third: `device` is
	 * User-Agent derived and a known gap, tracked for a client-side follow-up;
	 * `ui`, `is_guest` and `store_admin` are safe only because caches bypass
	 * logged-in requests.
	 *
	 * @since 0.16.7
	 *
	 * @return array The common properties.
	 */
	public static function get_page_common_properties() {
		$blog_user_id = self::get_blog_user_id();
		$blog_details = self::get_blog_details();

		return array(
			'ui'              => $blog_user_id,
			'blog_id'         => $blog_details['blog_id'] ?? null,
			'store_id'        => $blog_details['store_id'] ?? null,
			'url'             => $blog_details['url'] ?? null,
			'woo_version'     => $blog_details['wc_version'] ?? null,
			'wp_version'      => get_bloginfo( 'version' ),
			'store_admin'     => count( array_intersect( array( 'administrator', 'shop_manager' ), wp_get_current_user()->roles ) ) > 0 ? 1 : 0,
			'device'          => self::get_device_type(),
			'store_currency'  => $blog_details['store_currency'] ?? null,
			'timezone'        => wp_timezone_string(),
			'is_guest'        => ( $blog_user_id === null || $blog_user_id === 0 ) ? 1 : 0,
			'package_version' => Woocommerce_Analytics::PACKAGE_VERSION,
		);
	}

	/**
	 * Get all properties for the event including filtered and identity properties.
	 *
	 * @since 0.18.0 Added the `$is_client_supplied` parameter.
	 *
	 * @param string $event_name Event name.
	 * @param array  $event_properties Event specific properties.
	 * @param bool   $is_client_supplied Whether $event_properties came from an untrusted client.
	 * @return array
	 */
	public static function get_properties( $event_name, $event_properties, $is_client_supplied = false ) {
		$common_properties = self::get_common_properties();

		/**
		 * Allow defining custom event properties in WooCommerce Analytics.
		 *
		 * On the proxy path (`$is_client_supplied`) a reserved name a callback returns
		 * is discarded, because the server re-asserts its own value below. Names a
		 * callback introduces are not reserved and are kept.
		 *
		 * It also runs hourly from cron with an empty `$event_name`, and the scalar properties it adds
		 * then are replayed on every event the proxy speed module records, for all visitors.
		 * So for an empty `$event_name`, leave out any property meant only for some events or visitors.
		 *
		 * @module woocommerce-analytics
		 *
		 * @since 12.5
		 * @since 0.18.0 Added the `$is_client_supplied` parameter.
		 *
		 * @param array  $all_props Array of event props to be filtered.
		 * @param string $event_name Event name.
		 * @param bool   $is_client_supplied Whether the props came from an untrusted client.
		 */
		$properties = apply_filters(
			'jetpack_woocommerce_analytics_event_props',
			array_merge( $common_properties, $event_properties ),
			$event_name,
			$is_client_supplied
		);

		if ( $is_client_supplied ) {
			// A callback that defers to an existing value hands a reserved property
			// back to the client, which supplied it. Re-assert the server's own.
			$properties = array_merge(
				$properties,
				array_intersect_key( $common_properties, array_flip( self::get_reserved_property_names() ) )
			);
		}

		$required_properties = $event_name
			? array(
				'_en'               => $event_name,
				'_ts'               => Pixel_Builder::build_timestamp(),
				'_ut'               => 'anon',
				'_ui'               => self::get_visitor_id(),
				'visitor_id_source' => self::get_visitor_id_source(),
			)
			: array();

		$all_properties = array_merge( $properties, $required_properties );

		foreach ( $all_properties as $key => $value ) {
			$all_properties[ $key ] = Pixel_Builder::flatten_property_value( $value );
		}

		return $all_properties;
	}

	/**
	 * Session id for a server-side event without a session when it cannot go into the cookie (see
	 * needs_session_cookie()). Same for a visitor all UTC day, so those late events count as one
	 * session. Same shape as Woo Ads' `ServerPixel::fallback_session_id()`.
	 *
	 * @since 0.19.2
	 *
	 * @param string   $visitor_id The event's visitor id (`_ui`).
	 * @param int|null $now        Unix time; now by default.
	 * @return string A UUID v5-shaped id.
	 */
	private static function get_fallback_session_id( $visitor_id, $now = null ) {
		$hash = sha1( 'woocommerce-analytics-session:' . $visitor_id . ':' . gmdate( 'Y-m-d', $now ?? time() ) );

		return sprintf(
			'%s-%s-5%s-%s-%s',
			substr( $hash, 0, 8 ),
			substr( $hash, 8, 4 ),
			substr( $hash, 13, 3 ),
			dechex( 0x8 | ( hexdec( $hash[16] ) & 0x3 ) ) . substr( $hash, 17, 3 ),
			substr( $hash, 20, 12 )
		);
	}

	/**
	 * Session id for a server-side event that lacks one. A new id for each visit when it can go into
	 * the session cookie: the daily fallback would merge a visitor's separate visits that day.
	 *
	 * Later events in the same request reuse the id already written.
	 *
	 * @param bool $write_cookie Whether this event writes the session cookie.
	 * @return string A UUID.
	 */
	private static function get_server_session_id( $write_cookie ) {
		if ( null !== self::$written_session_id ) {
			return self::$written_session_id;
		}

		if ( $write_cookie ) {
			return wp_generate_uuid4();
		}

		return self::get_fallback_session_id( self::get_visitor_id() );
	}

	/**
	 * Whether a server-side event lacks a valid session id. Only for a browser that ran the
	 * client (`tk_ai`): an IP-hash visitor with no cookies is usually a crawler.
	 *
	 * @param array $properties         Event properties.
	 * @param bool  $is_client_supplied Whether the properties came from an untrusted client.
	 * @return bool
	 */
	private static function needs_fallback_session_id( $properties, $is_client_supplied ) {
		return ! $is_client_supplied && ! empty( $_COOKIE['tk_ai'] ) && ! self::is_uuid( $properties['session_id'] ?? null );
	}

	/**
	 * Whether a server-side event's session id should go into the session cookie, so the next page
	 * continues that session. Only once per request, for a browser that ran the client (`tk_ai`, not
	 * a crawler) and sent no valid session cookie, and when the browser will keep the cookie.
	 *
	 * @param bool $is_client_supplied Whether the properties came from an untrusted client.
	 * @param bool $clickhouse_enabled Whether ClickHouse is on store-wide; the client tracks sessions only then.
	 * @return bool
	 */
	private static function needs_session_cookie( $is_client_supplied, $clickhouse_enabled ) {
		return ! $is_client_supplied
			&& null === self::$written_session_id
			&& $clickhouse_enabled
			&& ! empty( $_COOKIE['tk_ai'] )
			&& is_ssl() // The cookie is `secure`, like the client's.
			&& ! headers_sent()
			&& ! Consent_Manager::is_waiting_for_statistics_consent()
			// Where the browser leaves out the cookie, a live session can look expired.
			&& self::is_session_cookie_sent()
			&& ! self::is_uuid( self::get_session_details()['session_id'] ?? null );
	}

	/**
	 * Whether the browser sends the `SameSite=Lax` session cookie with this request, when it has one: on a
	 * same-site request, or a GET page load from a link on another site. A request without the header may be cross-site.
	 *
	 * @return bool
	 */
	private static function is_session_cookie_sent() {
		$fetch = static function ( $header ) {
			return sanitize_text_field( wp_unslash( $_SERVER[ $header ] ?? '' ) );
		};
		$site  = $fetch( 'HTTP_SEC_FETCH_SITE' );

		if ( in_array( $site, array( 'same-origin', 'same-site', 'none' ), true ) ) {
			return true;
		}

		return 'cross-site' === $site
			&& 'document' === $fetch( 'HTTP_SEC_FETCH_DEST' )
			&& 'GET' === strtoupper( $fetch( 'REQUEST_METHOD' ) );
	}

	/**
	 * Write a session cookie the client adopts on the next page. It has no landing page, which tells
	 * the client to start the session there.
	 *
	 * @param string $session_id Session id.
	 */
	private static function write_session_cookie( $session_id ) {
		self::$written_session_id = $session_id;

		// Encoded the way the client's `setSessionCookie()` writes it, with the same attributes.
		setrawcookie(
			self::SESSION_COOKIE,
			rawurlencode( (string) wp_json_encode( array( 'session_id' => $session_id ) ) ),
			array(
				'expires'  => self::get_session_cookie_expiry(),
				'path'     => '/',
				'secure'   => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * When a session cookie expires: like the client's, 30 minutes from now.
	 *
	 * @param int|null $now Unix time; now by default.
	 * @return int Unix time.
	 */
	private static function get_session_cookie_expiry( $now = null ) {
		return ( $now ?? time() ) + 30 * MINUTE_IN_SECONDS;
	}

	/**
	 * Whether a value is a UUID string.
	 *
	 * @param mixed $value Value to check.
	 * @return bool
	 */
	private static function is_uuid( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value );
	}

	/**
	 * Get the property names a client may not set.
	 *
	 * Derived from `get_common_properties()` rather than restated as a literal, so a
	 * newly added common property is protected with no edit here. The pinned list in
	 * `WC_Analytics_Tracking_Reserved_Props_Test` still fails on the addition, on
	 * purpose: protection is automatic, granting an exemption is not. Memoized because
	 * a batch would otherwise recompute the common properties once per event.
	 *
	 * @since 0.18.0
	 *
	 * @return string[] Reserved property names.
	 */
	public static function get_reserved_property_names() {
		if ( null !== self::$reserved_property_names ) {
			return self::$reserved_property_names;
		}

		$server_owned = array_diff(
			array_keys( self::get_common_properties() ),
			self::CLIENT_OVERRIDABLE_PROPERTIES
		);

		self::$reserved_property_names = array_values(
			array_unique( array_merge( $server_owned, self::RESERVED_IDENTITY_PROPERTIES, self::SERVER_EVENT_PROPERTIES ) )
		);

		return self::$reserved_property_names;
	}

	/**
	 * Remove server-owned properties from a client-supplied property array.
	 *
	 * Stripping is silent and the event still records: rejecting it would turn the
	 * endpoint into an oracle for probing the reserved list.
	 *
	 * @since 0.18.0
	 *
	 * @param array $event_properties Client-supplied properties. A non-array is
	 *                                tolerated, since the REST body is attacker-shaped.
	 * @return array Properties with reserved names removed; empty array for empty or
	 *               non-array input.
	 */
	public static function strip_reserved_properties( $event_properties ) {
		if ( ! is_array( $event_properties ) || empty( $event_properties ) ) {
			return array();
		}

		return array_diff_key(
			$event_properties,
			array_flip( self::get_reserved_property_names() )
		);
	}

	/**
	 * Strip and bound a client-supplied property array.
	 *
	 * Keep rejected properties silent so the unauthenticated endpoint cannot expose its limits.
	 *
	 * @since 0.18.0
	 *
	 * @param array $event_properties Client-supplied properties.
	 * @return array Sanitized properties.
	 */
	public static function sanitize_client_properties( $event_properties ) {
		$event_properties = self::strip_reserved_properties( $event_properties );

		if ( count( $event_properties ) > self::MAX_CLIENT_PROPERTIES_PER_EVENT ) {
			$event_properties = array_slice( $event_properties, 0, self::MAX_CLIENT_PROPERTIES_PER_EVENT, true );
		}

		$values         = array();
		$costs          = array();
		$url_properties = array_fill_keys( url_props(), true );

		foreach ( $event_properties as $key => $value ) {
			// Dropped, not truncated: two long names could truncate to the same key.
			if ( ! self::is_valid_client_name( $key ) || ! Pixel_Builder::prop_name_is_valid( $key ) ) {
				continue;
			}

			if ( isset( $url_properties[ $key ] ) ) {
				if ( ! is_string( $value ) ) {
					continue;
				}
				$value = sanitize_url( $value );
			}

			// Arrays are flattened later by get_properties(); bound their members too.
			if ( is_array( $value ) ) {
				$value = array_map(
					array( __CLASS__, 'cap_property_value' ),
					array_slice( $value, 0, self::MAX_CLIENT_ARRAY_MEMBERS, true )
				);
			} else {
				$value = self::cap_property_value( $value );
			}

			$values[ $key ] = $value;
			$costs[ $key ]  = strlen( $key ) + self::measure_client_value( $value );
		}

		// Preserve more properties by fitting the cheapest values first.
		asort( $costs );

		$budget = self::MAX_CLIENT_PAYLOAD_LENGTH;
		$kept   = array();

		foreach ( $costs as $key => $cost ) {
			$value = $values[ $key ];

			// Trim values to keep them when their encoded form exceeds the remaining budget.
			if ( $cost > $budget ) {
				$room = $budget - strlen( $key );

				$value = is_array( $value )
					? self::fit_client_array( $value, $room )
					: self::fit_client_string( (string) $value, $room );

				if ( array() === $value || '' === $value ) {
					continue;
				}

				$cost = strlen( $key ) + self::measure_client_value( $value );
			}

			$budget      -= $cost;
			$kept[ $key ] = $value;
		}

		// Back into the order the caller sent, so the pixel is not reordered by cost.
		return array_replace( array_intersect_key( $values, $kept ), $kept );
	}

	/**
	 * Whether a client-supplied event or property name is usable.
	 *
	 * Without the type check an array name reaches `PREFIX . $event_name` and writes
	 * a PHP warning to the log, unauthenticated.
	 *
	 * @since 0.18.0
	 *
	 * @param mixed $name Client-supplied name.
	 * @return bool True when the name is a non-empty string within the length bound.
	 */
	private static function is_valid_client_name( $name ) {
		return is_string( $name )
			&& '' !== $name
			&& mb_strlen( $name ) <= self::MAX_CLIENT_NAME_LENGTH;
	}

	/**
	 * Bytes one value contributes to the pixel URL.
	 *
	 * @since 0.18.0
	 *
	 * @param mixed $value Already-capped client value.
	 * @return int Byte count after `Pixel_Builder::flatten_property_value()` and the encoding
	 *             `http_build_query()` applies on top of it.
	 */
	private static function measure_client_value( $value ) {
		// Match http_build_query()'s RFC1738 encoding.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- Deliberate: mirrors http_build_query()'s RFC1738 encoding so the budget measures the bytes the finished URL carries.
		return strlen( urlencode( (string) Pixel_Builder::flatten_property_value( $value ) ) );
	}

	/**
	 * Trim a string value until it fits the remaining budget.
	 *
	 * Uses binary search because each candidate must be encoded again.
	 *
	 * @since 0.18.0
	 *
	 * @param string $value Already-capped value.
	 * @param int    $budget Bytes still available for this value.
	 * @return string The longest prefix that fits, with an ellipsis; empty when
	 *                even one character does not.
	 */
	private static function fit_client_string( $value, $budget ) {
		if ( $budget <= 0 ) {
			return '';
		}

		$low  = 0;
		$high = mb_strlen( $value );

		while ( $low < $high ) {
			$mid = (int) ceil( ( $low + $high ) / 2 );

			if ( self::measure_client_value( self::truncate_value( $value, $mid ) ) <= $budget ) {
				$low = $mid;
			} else {
				$high = $mid - 1;
			}
		}

		return self::truncate_value( $value, $low );
	}

	/**
	 * Drop trailing members until an array value fits the remaining budget.
	 *
	 * @since 0.18.0
	 *
	 * @param array $members Already-capped members.
	 * @param int   $budget Bytes still available for this value.
	 * @return array Members that fit; empty when even one does not.
	 */
	private static function fit_client_array( $members, $budget ) {
		while ( ! empty( $members ) && self::measure_client_value( $members ) > $budget ) {
			array_pop( $members );
		}

		return $members;
	}

	/**
	 * Bound a value that carries a JSON list, without invalidating the JSON.
	 *
	 * Preserve valid JSON by removing trailing list entries instead of cutting text.
	 *
	 * @since 0.18.0
	 *
	 * @param mixed $value Caller-influenced value.
	 * @return mixed Bounded value, still valid JSON when it arrived as JSON.
	 */
	private static function cap_json_list_value( $value ) {
		if ( ! is_string( $value ) || mb_strlen( $value ) <= self::MAX_CLIENT_PROPERTY_LENGTH ) {
			return self::cap_property_value( $value );
		}

		$decoded = json_decode( $value, true );
		if ( ! is_array( $decoded ) ) {
			return self::cap_property_value( $value );
		}

		while ( ! empty( $decoded ) ) {
			$encoded = wp_json_encode( $decoded );

			if ( is_string( $encoded ) && mb_strlen( $encoded ) <= self::MAX_CLIENT_PROPERTY_LENGTH ) {
				return $encoded;
			}

			array_pop( $decoded );
		}

		return '[]';
	}

	/**
	 * Bound one value on its way to the pixel URL.
	 *
	 * Arrays and objects become empty strings to avoid warnings during flattening.
	 *
	 * @since 0.18.0
	 *
	 * @param mixed $value Caller-influenced value.
	 * @return mixed Bounded value.
	 */
	private static function cap_property_value( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			return '';
		}

		if ( ! is_string( $value ) ) {
			return $value;
		}

		if ( mb_strlen( $value ) <= self::MAX_CLIENT_PROPERTY_LENGTH ) {
			return $value;
		}

		return self::truncate_value( $value, self::MAX_CLIENT_PROPERTY_LENGTH );
	}

	/**
	 * Cut a value to a character count, marking that it was cut.
	 *
	 * @since 0.18.0
	 *
	 * @param string $value  Value to cut.
	 * @param int    $length Characters the result may occupy, ellipsis included.
	 * @return string The cut value, or an empty string when nothing fits.
	 */
	private static function truncate_value( $value, $length ) {
		if ( $length <= 0 ) {
			return '';
		}

		return mb_substr( $value, 0, $length - 1 ) . '…';
	}

	/**
	 * Get the current user id.
	 *
	 * @return int The user ID, or 0 if not logged in.
	 */
	private static function get_blog_user_id() {
		// Ensure cookie constants are defined.
		if ( ! defined( 'LOGGED_IN_COOKIE' ) ) {
			if ( function_exists( 'wp_cookie_constants' ) ) {
				wp_cookie_constants();
			} else {
				require_once ABSPATH . WPINC . '/default-constants.php';
				wp_cookie_constants();
			}
		}

		if ( function_exists( 'get_current_user_id' ) && get_current_user_id() ) {
			return get_current_user_id();
		}

		// Manually validate the logged_in cookie
		if ( ! function_exists( 'wp_validate_auth_cookie' ) ) {
			require_once ABSPATH . WPINC . '/pluggable.php';
		}

		$user_id = wp_validate_auth_cookie( '', 'logged_in' );

		return $user_id ? (int) $user_id : 0;
	}

	/**
	 * Gather details from the request to the server.
	 *
	 * This method is now standalone and doesn't rely on WC_Tracks parent class.
	 *
	 * @return array Server details.
	 */
	public static function get_server_details() {
		// Sanitization helper - use wc_clean if available, otherwise sanitize_text_field.
		$clean = function_exists( 'wc_clean' ) ? 'wc_clean' : 'sanitize_text_field';

		$data = array(
			'_via_ua' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? $clean( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'_via_ip' => self::get_user_ip_address(),
			'_lg'     => isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ), 0, 5 ) : '',
			'_dr'     => isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ? sanitize_url( sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);

		// Build the document location URL. Some hosts never set REQUEST_SCHEME, so fall back to home_url(), which also covers TLS ended at a proxy.
		$uri         = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$host        = isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$scheme      = isset( $_SERVER['REQUEST_SCHEME'] ) && is_string( $_SERVER['REQUEST_SCHEME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_SCHEME'] ) ) : wp_parse_url( home_url(), PHP_URL_SCHEME ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$data['_dl'] = '' !== $host ? sanitize_url( $scheme . '://' . $host . $uri ) : '';

		// Add _via_ref (referrer) for backward compatibility.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$data['_via_ref'] = isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ? sanitize_url( sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) ) : '';

		// Headers are caller-supplied, and the referer lands here twice. Uncapped, one
		// long Referer pushes the finished URL past MAX_PIXEL_URL_LENGTH and costs the
		// whole event; capped, it costs the tail of one value. `_lg` is already bounded
		// above and `_via_ip` is validated by get_user_ip_address().
		foreach ( array( '_via_ua', '_dr', '_dl', '_via_ref' ) as $key ) {
			$data[ $key ] = self::cap_property_value( $data[ $key ] );
		}

		return $data;
	}

	/**
	 * Get the blog details.
	 *
	 * This method is now standalone and doesn't rely on WC_Tracks parent class.
	 * It still works with WooCommerce when available for additional details.
	 *
	 * @return array The blog details.
	 */
	public static function get_blog_details() {
		// Try to get cached blog details.
		$blog_details = get_transient( 'wc_analytics_blog_details' );

		if ( false !== $blog_details ) {
			return $blog_details;
		}

		// Get Jetpack blog ID if available.
		$jetpack_blog_id = null;
		if ( class_exists( 'Jetpack_Options' ) ) {
			$jetpack_blog_id = \Jetpack_Options::get_option( 'id' );
		}

		// Get WooCommerce version if available.
		// Check WC_VERSION constant first (most reliable), then fall back to option.
		if ( defined( 'WC_VERSION' ) ) {
			$wc_version = WC_VERSION;
		} else {
			$wc_version = get_option( 'woocommerce_version', '' );
		}

		// Get store ID from known option name.
		$store_id = get_option( 'woocommerce_store_id', null );

		// Get store currency - use WC function if available, otherwise fall back to option.
		$store_currency = function_exists( 'get_woocommerce_currency' )
		? get_woocommerce_currency()
		: get_option( 'woocommerce_currency', 'USD' );

		$blog_details = array(
			'url'            => home_url(),
			'blog_lang'      => get_locale(),
			'blog_id'        => $jetpack_blog_id,
			'store_id'       => $store_id,
			'wc_version'     => $wc_version,
			'store_currency' => $store_currency,
		);

		// Cache for 1 day.
		set_transient( 'wc_analytics_blog_details', $blog_details, DAY_IN_SECONDS );

		return $blog_details;
	}

	/**
	 * Get the session details as an array
	 *
	 * @return array
	 */
	private static function get_session_details() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded and validated below. We don't need to sanitize the cookie value because we're not outputting it but decoding it as JSON. Sanitization might break the JSON.
		$raw_cookie = isset( $_COOKIE[ self::SESSION_COOKIE ] ) ? wp_unslash( $_COOKIE[ self::SESSION_COOKIE ] ) : '';

		if ( ! $raw_cookie ) {
			return array();
		}

		// PHP has already URL-decoded the cookie. Decoding it again breaks a landing page title such as "100%DEAL".
		$decoded = json_decode( $raw_cookie, true );
		if ( ! is_array( $decoded ) ) {
			$decoded = json_decode( rawurldecode( $raw_cookie ), true );
		}
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Get the existing stable visitor id: the `tk_ai` cookie, or an IP-based hash when
	 * proxy tracking is enabled. Returns null otherwise so the caller skips the event.
	 *
	 * We never mint a new id here: attributing an event to a brand-new id creates a
	 * throwaway one-event "visitor" (mostly cookie-less crawlers) that inflates session
	 * counts. Real browsers already have a `tk_ai` cookie by the time an event fires.
	 *
	 * @return string|null Stable visitor id, or null when none is available.
	 */
	private static function get_visitor_id() {
		// Return cached result if available.
		if ( null !== self::$cached_visitor_id ) {
			return self::$cached_visitor_id;
		}

		// Prefer the tk_ai cookie if present.
		if ( ! empty( $_COOKIE['tk_ai'] ) ) {
			self::$cached_visitor_id        = sanitize_text_field( wp_unslash( $_COOKIE['tk_ai'] ) );
			self::$cached_visitor_id_source = 'tk_ai';
			return self::$cached_visitor_id;
		}

		// Cron and WP-CLI have no real visitor; never attribute background activity to one.
		if ( ( defined( 'DOING_CRON' ) && DOING_CRON )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
		) {
			return null;
		}

		// Proxy tracking provides a stable id from daily_salt + domain + ip + user_agent.
		if ( Features::is_proxy_tracking_enabled() ) {
			self::$cached_visitor_id        = self::get_ip_based_visitor_id();
			self::$cached_visitor_id_source = 'ip_hash';
			return self::$cached_visitor_id;
		}

		// No stable id arrived with the request. Do not mint one (see method doc).
		return null;
	}

	/**
	 * Where get_visitor_id() took the visitor id from: `tk_ai` (the cookie) or `ip_hash` (proxy tracking).
	 *
	 * @since 0.20.0
	 *
	 * @return string|null Null when there is no visitor id.
	 */
	private static function get_visitor_id_source() {
		return empty( self::get_visitor_id() ) ? null : self::$cached_visitor_id_source;
	}

	/**
	 * Get the user's IP address.
	 *
	 * @return string The user's IP address. An empty string if no valid IP address is found.
	 */
	private static function get_user_ip_address() {
		// Return cached IP if available
		if ( null !== self::$cached_ip ) {
			return self::$cached_ip;
		}

		$ip_headers = array(
			'HTTP_CF_CONNECTING_IP', // Cloudflare specific header.
			'HTTP_X_FORWARDED_FOR',
			'REMOTE_ADDR',
			'HTTP_CLIENT_IP',
		);

		foreach ( $ip_headers as $header ) {
			if ( isset( $_SERVER[ $header ] ) ) {
				$ip_list = explode( ',', wp_unslash( $_SERVER[ $header ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				foreach ( $ip_list as $ip_candidate ) {
					$ip_candidate = trim( $ip_candidate );
					if ( filter_var(
						$ip_candidate,
						FILTER_VALIDATE_IP,
						array( FILTER_FLAG_NO_RES_RANGE, FILTER_FLAG_IPV6 )
					) ) {
						// Cache the resolved IP
						self::$cached_ip = $ip_candidate;
						return self::$cached_ip;
					}
				}
			}
		}

		// Cache empty result
		self::$cached_ip = '';
		return self::$cached_ip;
	}

	/**
	 * Get IP-based visitor ID for proxy tracking mode.
	 *
	 * @return string|null
	 */
	private static function get_ip_based_visitor_id() {
		$ip = self::get_user_ip_address();
		if ( empty( $ip ) ) {
			return null;
		}

		$salt       = self::get_daily_salt();
		$url_parts  = wp_parse_url( home_url() );
		$domain     = $url_parts['host'] ?? '';
		$user_agent = sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) );

		// Create hash from: daily_salt + domain + ip + user_agent
		$hash_input = $salt . $domain . $ip . $user_agent;

		return substr( hash( 'sha256', $hash_input ), 0, 16 );
	}

	/**
	 * Get or generate daily salt for visitor ID hashing.
	 * Creates a new salt value each day (UTC) for privacy protection.
	 *
	 * @return string The daily salt.
	 */
	private static function get_daily_salt() {
		$today = gmdate( 'Y-m-d' ); // UTC date

		$salt_data = get_option( self::DAILY_SALT_OPTION );

		// Check if salt exists and is still valid for today
		if (
			is_array( $salt_data )
			&& isset( $salt_data['date'] )
			&& isset( $salt_data['salt'] )
			&& $salt_data['date'] === $today
		) {
			return $salt_data['salt'];
		}

		// Not wp_generate_password(): the speed module can get here before pluggable.php loads.
		$new_salt = bin2hex( random_bytes( 16 ) );

		// Store salt with date (no expiration time needed)
		$salt_data = array(
			'date' => $today,
			'salt' => $new_salt,
		);

		update_option( self::DAILY_SALT_OPTION, $salt_data );
		return $new_salt;
	}

	/**
	 * Get the device type for the current request.
	 *
	 * Uses Jetpack Device Detection to distinguish between mobile phones, tablets, and desktop devices.
	 *
	 * @return string 'mobile' for phones, 'tablet' for tablets, 'desktop' otherwise.
	 */
	private static function get_device_type() {
		if ( Device_Detection::is_phone() ) {
			return 'mobile';
		}

		if ( Device_Detection::is_tablet() ) {
			return 'tablet';
		}

		return 'desktop';
	}
}
