<?php
/**
 * Tests that day-precision date queries behave identically on both order storage backends.
 *
 * These tests use `date_paid`. The post storage queries for `date_created` and `date_modified`
 * use the local post date instead of a UTC timestamp.
 *
 * @package WooCommerce\Tests\DataStores
 */

declare( strict_types = 1 );

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\Utilities\OrderUtil;

//phpcs:disable Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps -- Legacy class name.

/**
 * Class WC_Order_Date_Query_Test.
 *
 * @group order-query-tests
 */
class WC_Order_Date_Query_Test extends WC_Unit_Test_Case {

	/**
	 * Timestamp of 2026-07-20 21:00:00 -04:00, which falls on 2026-07-21 in UTC. This is the case a
	 * UTC-anchored day boundary gets wrong: the order belongs to the 20th in the site's timezone.
	 */
	private const PAID_AT = 1784595600;

	/**
	 * Timestamp of 1960-01-01 00:00:00 UTC, a date WooCommerce stores as a negative number.
	 */
	private const PAID_BEFORE_EPOCH = -315619200;

	/**
	 * The order storage state before the test.
	 *
	 * @var bool
	 */
	private $previous_cot_state;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		/*
		 * Toggling the authoritative order storage throws when any order is pending sync, and the
		 * HPOS tables outlive the per-test transaction, so a row left by an earlier test would make
		 * this suite fail for a reason unrelated to what it asserts.
		 */
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );

		$this->previous_cot_state = OrderUtil::custom_orders_table_usage_is_enabled();
		OrderHelper::create_order_custom_table_if_not_exist();

		update_option( 'timezone_string', 'America/New_York' );
	}

	/**
	 * Restore the order storage and timezone settings.
	 */
	public function tearDown(): void {
		OrderHelper::toggle_cot_feature_and_usage( $this->previous_cot_state );
		update_option( 'timezone_string', '' );

		parent::tearDown();
	}

	/**
	 * Day-precision `date_paid` queries and whether the payment falls within their bounds.
	 *
	 * @return array
	 */
	public function date_paid_query_provider(): array {
		return array(
			'the local day the order was paid'     => array( '2026-07-20', true ),
			'the following local day'              => array( '2026-07-21', false ),
			'the preceding local day'              => array( '2026-07-19', false ),
			'on or after the local day'            => array( '>=2026-07-20', true ),
			'strictly after the local day'         => array( '>2026-07-20', false ),
			'on or before the local day'           => array( '<=2026-07-20', true ),
			'strictly before the local day'        => array( '<2026-07-20', false ),
			'a range ending on the local day'      => array( '2026-07-19...2026-07-20', true ),
			'a range ending before the local day'  => array( '2026-07-18...2026-07-19', false ),
			'a range starting on the local day'    => array( '2026-07-20...2026-07-21', true ),
			'a range starting after the local day' => array( '2026-07-21...2026-07-22', false ),
			'a single-day range on the local day'  => array( '2026-07-20...2026-07-20', true ),
			'an explicit UTC instant on the day'   => array( '2026-07-20T02:00:00Z', true ),
			'a date the calendar cannot represent' => array( '+8000 years', false ),

			// New York skips an hour in March and repeats one in November.
			'short day excludes next midnight'     => array( '2026-03-08', false, '2026-03-09 00:00:00' ),
			'after a short day'                    => array( '>2026-03-08', true, '2026-03-09 00:30:00' ),
			'through a short day'                  => array( '<=2026-03-08', false, '2026-03-09 00:30:00' ),
			'range ending on a short day'          => array( '2026-03-07...2026-03-08', false, '2026-03-09 00:30:00' ),
			'long day includes its last second'    => array( '2026-11-01', true, '2026-11-01 23:59:59' ),
			'after a long day'                     => array( '>2026-11-01', false, '2026-11-01 23:30:00' ),
			'through a long day'                   => array( '<=2026-11-01', true, '2026-11-01 23:30:00' ),
			'range ending on a long day'           => array( '2026-10-31...2026-11-01', true, '2026-11-01 23:30:00' ),
		);
	}

	/**
	 * @testdox An unrepresentable date should match no orders on either storage backend, including orders paid before 1970.
	 */
	public function test_an_unrepresentable_date_matches_nothing_on_both_backends(): void {
		$results = array();

		$storage_backends = array(
			'posts' => false,
			'hpos'  => true,
		);

		foreach ( $storage_backends as $storage => $use_hpos ) {
			OrderHelper::toggle_cot_feature_and_usage( $use_hpos );

			$this->assertSame(
				$use_hpos,
				OrderUtil::custom_orders_table_usage_is_enabled(),
				"Could not switch order storage to {$storage}"
			);

			// A negative timestamp, which a one-sided lower bound would still match.
			$order = new WC_Order();
			$order->set_date_paid( self::PAID_BEFORE_EPOCH );
			$order->save();

			$results[ $storage ] = in_array(
				$order->get_id(),
				wc_get_orders(
					array(
						'date_paid' => '+8000 years',
						'limit'     => -1,
						'return'    => 'ids',
					)
				),
				true
			);

			$order->delete( true );
		}

		$this->assertSame( $results['posts'], $results['hpos'], 'Post and HPOS storage disagree on an unrepresentable date' );
		$this->assertFalse( $results['posts'], 'An unrepresentable date should match no orders' );
	}

	/**
	 * @testdox Day-precision date_paid queries should match on the local day the order was paid, and agree across order storage backends even when the clocks change.
	 *
	 * @dataProvider date_paid_query_provider
	 *
	 * @param string $date_paid_query The date_paid query var.
	 * @param bool   $should_match    Whether the order is expected to match.
	 * @param string $paid_at         Optional local payment time.
	 */
	public function test_date_paid_day_queries_match_the_local_day( string $date_paid_query, bool $should_match, string $paid_at = '' ): void {
		$timestamp = $paid_at ? ( new DateTimeImmutable( $paid_at, wp_timezone() ) )->getTimestamp() : self::PAID_AT;
		$results   = array();

		$storage_backends = array(
			'posts' => false,
			'hpos'  => true,
		);

		foreach ( $storage_backends as $storage => $use_hpos ) {
			OrderHelper::toggle_cot_feature_and_usage( $use_hpos );

			$this->assertSame(
				$use_hpos,
				OrderUtil::custom_orders_table_usage_is_enabled(),
				"Could not switch order storage to {$storage}"
			);

			$order = new WC_Order();
			$order->set_date_paid( $timestamp );
			$order->save();

			$matched_ids = wc_get_orders(
				array(
					'date_paid' => $date_paid_query,
					'limit'     => -1,
					'return'    => 'ids',
				)
			);

			$results[ $storage ] = in_array( $order->get_id(), $matched_ids, true );

			$order->delete( true );
		}

		$this->assertSame(
			$results['posts'],
			$results['hpos'],
			"Post and HPOS storage disagree on 'date_paid' => '{$date_paid_query}'"
		);
		$this->assertSame(
			$should_match,
			$results['posts'],
			"Wrong result for 'date_paid' => '{$date_paid_query}' on an order paid at timestamp {$timestamp}"
		);
	}

	/**
	 * @testdox Querying orders by a date string raises no deprecation on either storage backend.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $use_hpos Whether orders are stored in the HPOS tables.
	 */
	public function test_date_string_query_raises_no_deprecation( bool $use_hpos ): void {
		OrderHelper::toggle_cot_feature_and_usage( $use_hpos );
		$date_key = $use_hpos ? 'date_paid_gmt' : 'date_paid';

		$deprecations = array();
		// The test bootstrap hides deprecations, and PHP 8.6 deprecates is_a() with a string unless $allow_string is true.
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( int $severity, string $message ) use ( &$deprecations ): bool {
				unset( $severity ); // Avoid parameter not used PHPCS errors.
				$deprecations[] = $message;
				return true;
			},
			E_DEPRECATED
		);

		try {
			wc_get_orders( array( $date_key => '2026-07-20' ) );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( array(), $deprecations );
	}
}
