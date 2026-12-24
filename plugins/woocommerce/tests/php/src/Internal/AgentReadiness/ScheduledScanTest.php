<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\AgentReadiness;

use Automattic\WooCommerce\Internal\AgentReadiness\AgentReadiness;
use Automattic\WooCommerce\Internal\AgentReadiness\ProductFailures;
use Automattic\WooCommerce\Internal\AgentReadiness\ProductScan;
use Automattic\WooCommerce\Internal\AgentReadiness\RemoteRules;
use Automattic\WooCommerce\Internal\AgentReadiness\ScheduledScan;
use Automattic\WooCommerce\Internal\Caches\ProductCache;
use WC_Helper_Product;

/**
 * Tests for the background readiness scan.
 */
class ScheduledScanTest extends ScheduledScanTestCase {

	/**
	 * Ids of the pending actions for a hook.
	 *
	 * @param string $hook Action hook.
	 * @return array<int, int>
	 */
	private function pending( string $hook ): array {
		return as_get_scheduled_actions(
			array(
				'hook'   => $hook,
				'status' => 'pending',
			),
			'ids'
		);
	}

	/**
	 * Waiting first-scan actions.
	 *
	 * @return array<int, int>
	 */
	private function waiting_scans(): array {
		return as_get_scheduled_actions(
			array(
				'hook'   => ScheduledScan::RUN_NOW_HOOK,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
	}

	/**
	 * @testdox A first scan Action Scheduler refused is not reported as queued or marked as done, so the next visit queues it.
	 */
	public function test_queue_first_retries_when_the_scan_was_not_queued(): void {
		delete_option( AgentReadiness::REPORT_OPTION );
		$not_queued = static function ( $pre, $timestamp, $hook ) {
			unset( $timestamp ); // Avoid parameter not used PHPCS errors.
			return ScheduledScan::RUN_NOW_HOOK === $hook ? 0 : $pre;
		};
		add_filter( 'pre_as_schedule_single_action', $not_queued, 10, 3 );
		try {
			$this->assertFalse( $this->sut->queue_first() );
		} finally {
			remove_filter( 'pre_as_schedule_single_action', $not_queued, 10 );
		}
		$this->assertFalse( get_option( ScheduledScan::FIRST_SCAN_OPTION ) );

		$this->assertTrue( $this->sut->queue_first() );
		$this->assertCount( 1, $this->waiting_scans() );
	}

	/**
	 * @testdox A first scan the queue runner finishes before queue_first() returns still counts as queued, so one that gave up is not queued again on the next visit.
	 */
	public function test_queue_first_counts_a_scan_that_finished_at_once(): void {
		delete_option( AgentReadiness::REPORT_OPTION );
		$finish = static function ( $action_id ) {
			\ActionScheduler::store()->mark_complete( $action_id );
		};
		add_action( 'action_scheduler_stored_action', $finish );
		try {
			$this->assertTrue( $this->sut->queue_first() );
		} finally {
			remove_action( 'action_scheduler_stored_action', $finish );
		}
		$this->assertSame( 'yes', get_option( ScheduledScan::FIRST_SCAN_OPTION ) );

		$this->assertFalse( $this->sut->queue_first() );
		$this->assertSame( array(), $this->waiting_scans() );
	}

	/**
	 * @testdox The first scan is queued once on a store never checked, not again after one gave up, and not on a store already checked or with a scan waiting.
	 */
	public function test_queue_first_only_before_the_first_report(): void {
		delete_option( AgentReadiness::REPORT_OPTION );

		$this->assertTrue( $this->sut->queue_first() );
		$this->assertFalse( $this->sut->queue_first() );
		$this->assertCount( 1, $this->waiting_scans(), 'One first scan, however often the page is opened' );
		$this->assertSame( 'yes', get_option( ScheduledScan::FIRST_SCAN_OPTION ) );

		as_unschedule_all_actions( ScheduledScan::RUN_NOW_HOOK );
		$this->assertFalse( $this->sut->queue_first() );
		$this->assertSame( array(), $this->waiting_scans(), 'A first scan that gave up without a report is not queued again on every visit' );

		delete_option( ScheduledScan::FIRST_SCAN_OPTION );
		$this->sut->queue();
		$this->assertFalse( $this->sut->queue_first(), 'A scan already waiting is not queued twice' );
		$this->assertCount( 1, $this->waiting_scans() );

		as_unschedule_all_actions( ScheduledScan::RUN_NOW_HOOK );
		delete_option( ScheduledScan::FIRST_SCAN_OPTION );
		update_option( AgentReadiness::REPORT_OPTION, array( 'store_checks' => array() ), false );
		$this->assertFalse( $this->sut->queue_first(), 'A checked store waits for the daily run or a manual check' );
		$this->assertSame( array(), $this->waiting_scans() );
	}

	/**
	 * @testdox Queueing twice before the scan runs leaves one pending scan.
	 */
	public function test_queue_once(): void {
		$this->assertFalse( $this->sut->is_pending() );

		$this->sut->queue();
		$this->sut->queue();

		$this->assertTrue( $this->sut->is_pending() );
		$this->assertCount( 1, $this->pending( ScheduledScan::RUN_NOW_HOOK ) );
	}

	/**
	 * @testdox A scan requested by a merchant logged in by cookie starts Action Scheduler's async queue runner at once, and a second click sends no loopback.
	 */
	public function test_queue_starts_the_queue_runner(): void {
		global $wp_filter;
		$this->log_in_by_cookie();
		$handlers = count( $wp_filter['wp_ajax_as_async_request_queue_runner']->callbacks[10] ?? array() );

		$dispatched = $this->dispatches_while(
			function () {
				$this->sut->queue();
				$this->sut->queue();
			}
		);

		$this->assertSame( array( false ), $dispatched, 'One loopback request, which the click does not wait for, and none for a second click' );
		$this->assertCount( $handlers, $wp_filter['wp_ajax_as_async_request_queue_runner']->callbacks[10] ?? array(), 'Adds no second handler for the loopback request' );
		$this->assertTrue( \ActionScheduler::lock()->is_locked( 'async-request-runner' ), 'Sets the lock Action Scheduler checks before it starts another runner' );
	}

	/**
	 * @testdox A scan requested just after an idle admin page still starts the queue runner.
	 *
	 * Action Scheduler sets the async runner lock on admin shutdown before it looks for due actions,
	 * so a page with nothing to run leaves the lock held and sends no loopback.
	 */
	public function test_queue_starts_after_an_idle_admin_page(): void {
		$this->log_in_by_cookie();
		$screen = get_current_screen();
		set_current_screen( 'dashboard' );
		// The same early return as an idle queue: the lock is taken, then allow() declines.
		add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );
		try {
			$during_page_load = $this->dispatches_while(
				static function () {
					\ActionScheduler_QueueRunner::instance()->maybe_dispatch_async_request();
				},
				false
			);
		} finally {
			remove_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );
			set_current_screen( $screen ? $screen->id : 'front' );
		}

		$this->assertSame( array(), $during_page_load, 'An idle admin page does not start a runner' );
		$this->assertTrue( \ActionScheduler::lock()->is_locked( 'async-request-runner' ), 'It still leaves the throttle lock set' );

		$dispatched = $this->dispatches_while( array( $this->sut, 'queue' ) );

		$this->assertSame( array( false ), $dispatched, 'The scan starts even though that lock is held' );
		$this->assertCount( 1, $this->pending( ScheduledScan::RUN_NOW_HOOK ) );
	}

	/**
	 * @testdox A requested scan sends no loopback while the queue is already at its batch limit, and stays queued.
	 */
	public function test_queue_sends_no_loopback_at_the_batch_limit(): void {
		$this->log_in_by_cookie();
		add_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero' );
		try {
			$this->assertTrue( \ActionScheduler::runner()->has_maximum_concurrent_batches() );
			$dispatched = $this->dispatches_while( array( $this->sut, 'queue' ), false );
		} finally {
			remove_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero' );
		}

		$this->assertSame( array(), $dispatched );
		$this->assertCount( 1, $this->pending( ScheduledScan::RUN_NOW_HOOK ) );
	}

	/**
	 * @testdox A requested scan sends no loopback when Action Scheduler's runner filter disallows it.
	 */
	public function test_queue_sends_no_loopback_when_the_runner_is_disallowed(): void {
		$this->log_in_by_cookie();
		add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', 11 );
		try {
			$dispatched = $this->dispatches_while( array( $this->sut, 'queue' ) );
		} finally {
			remove_filter( 'action_scheduler_allow_async_request_runner', '__return_false', 11 );
		}

		$this->assertSame( array(), $dispatched );
		$this->assertCount( 1, $this->pending( ScheduledScan::RUN_NOW_HOOK ) );
	}

	/**
	 * @testdox A scan requested without a login cookie, as over an application password, sends no loopback its nonce check would reject.
	 */
	public function test_queue_without_login_cookie_sends_no_loopback(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$dispatched = $this->dispatches_while( array( $this->sut, 'queue' ) );

		$this->assertSame( array(), $dispatched );
		$this->assertCount( 1, $this->pending( ScheduledScan::RUN_NOW_HOOK ) );
	}

	/**
	 * @testdox A request whose scan Action Scheduler did not queue, as when another request queued the same unique scan first, sends no loopback.
	 */
	public function test_queue_sends_no_loopback_when_nothing_was_queued(): void {
		$this->log_in_by_cookie();
		$not_queued = static function ( $pre, $timestamp, $hook ) {
			unset( $timestamp ); // Avoid parameter not used PHPCS errors.
			return ScheduledScan::RUN_NOW_HOOK === $hook ? 0 : $pre;
		};
		add_filter( 'pre_as_schedule_single_action', $not_queued, 10, 3 );
		try {
			$dispatched = $this->dispatches_while( array( $this->sut, 'queue' ) );
		} finally {
			remove_filter( 'pre_as_schedule_single_action', $not_queued, 10 );
		}

		$this->assertSame( array(), $dispatched );
	}

	/**
	 * Log in an administrator with a logged-in cookie, as in wp-admin.
	 */
	private function log_in_by_cookie(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, time() + HOUR_IN_SECONDS, 'logged_in' );
	}

	/**
	 * Run a callback and record the loopback requests it sends.
	 *
	 * @param callable $callback     What to run.
	 * @param bool     $allow_runner Whether to let the runner filter allow a loopback. Tests of that filter pass false.
	 * @return array The blocking argument of each loopback request.
	 */
	private function dispatches_while( callable $callback, bool $allow_runner = true ): array {
		$dispatched = array();
		$record     = static function ( $preempt, $args, $url ) use ( &$dispatched ) {
			if ( is_string( $url ) && str_contains( $url, 'as_async_request_queue_runner' ) ) {
				$dispatched[] = $args['blocking'] ?? null;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '',
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $record, 10, 3 );
		if ( $allow_runner ) {
			add_filter( 'action_scheduler_allow_async_request_runner', '__return_true' );
		}
		try {
			$callback();
		} finally {
			remove_filter( 'pre_http_request', $record, 10 );
			if ( $allow_runner ) {
				remove_filter( 'action_scheduler_allow_async_request_runner', '__return_true' );
			}
		}
		return $dispatched;
	}

	/**
	 * @testdox A requested scan, its batches and a retry are claimed before older actions of other plugins, so a long queue doesn't hold the scan back; the daily scan waits its turn.
	 */
	public function test_scan_runs_ahead_of_a_queue_of_other_actions(): void {
		$claim_next = static function (): string {
			$claim = \ActionScheduler::store()->stake_claim( 1 );
			$ids   = $claim->get_actions();
			\ActionScheduler::store()->release_claim( $claim );
			return array() === $ids ? '' : \ActionScheduler::store()->fetch_action( (int) $ids[0] )->get_hook();
		};
		foreach ( array( 3, 2, 1 ) as $hours ) {
			as_schedule_single_action( time() - $hours * HOUR_IN_SECONDS, 'woocommerce_test_backlog_job', array( $hours ), 'test-backlog' );
		}
		// A leftover default-priority action older than the backlog would be claimed first.
		as_unschedule_all_actions( 'action_scheduler/migration_hook' );

		try {
			$this->sut->queue();
			$this->assertSame( ScheduledScan::RUN_NOW_HOOK, $claim_next(), 'The requested scan is claimed first' );

			as_unschedule_all_actions( ScheduledScan::RUN_NOW_HOOK );
			WC_Helper_Product::create_simple_product();
			$this->sut->run();
			$this->assertSame( ScheduledScan::NEXT_HOOK, $claim_next(), 'and so are its batches' );

			$chain = get_option( AgentReadiness::SCAN_OPTION )['id'];
			$crash = static function (): void {
				throw new \RuntimeException( 'Timed out' );
			};
			add_action( 'woocommerce_agent_readiness_scan_batch', $crash );
			as_unschedule_all_actions( ScheduledScan::NEXT_HOOK );
			try {
				$this->sut->run_batch( $chain );
				$this->fail( 'The batch should have stopped' );
			} catch ( \RuntimeException $e ) {
				unset( $e );
			} finally {
				remove_action( 'woocommerce_agent_readiness_scan_batch', $crash );
			}
			$retry_ids = as_get_scheduled_actions(
				array(
					'hook'   => ScheduledScan::NEXT_HOOK,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
					'group'  => ScheduledScan::GROUP,
				),
				'ids'
			);
			$this->assertNotEmpty( $retry_ids, 'A retry is queued' );
			global $wpdb;
			$due_gmt = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
			foreach ( $retry_ids as $retry_id ) {
				$wpdb->update(
					$wpdb->prefix . 'actionscheduler_actions',
					array(
						'scheduled_date_gmt'   => $due_gmt,
						'scheduled_date_local' => get_date_from_gmt( $due_gmt ),
					),
					array( 'action_id' => (int) $retry_id ),
					array( '%s', '%s' ),
					array( '%d' )
				);
			}
			$this->assertSame( ScheduledScan::NEXT_HOOK, $claim_next(), 'and so is a retry once it is due' );

			as_unschedule_all_actions( ScheduledScan::NEXT_HOOK );
			$daily_ids = $this->pending( ScheduledScan::DAILY_HOOK );
			$this->assertNotEmpty( $daily_ids, 'The scan queued the next daily run' );
			foreach ( $daily_ids as $daily_id ) {
				$wpdb->update(
					$wpdb->prefix . 'actionscheduler_actions',
					array(
						'scheduled_date_gmt'   => $due_gmt,
						'scheduled_date_local' => get_date_from_gmt( $due_gmt ),
					),
					array( 'action_id' => (int) $daily_id ),
					array( '%s', '%s' ),
					array( '%d' )
				);
			}
			$this->assertSame( 'woocommerce_test_backlog_job', $claim_next(), 'The daily scan keeps the default priority, so older actions go first' );
		} finally {
			as_unschedule_all_actions( 'woocommerce_test_backlog_job' );
		}
	}

	/**
	 * @testdox Two requests that both see no pending scan, as when they run at the same time, still queue one scan.
	 */
	public function test_racing_requests_queue_once(): void {
		$racing = new class() extends ScheduledScan {
			/**
			 * Each request checked before the other's scan was saved.
			 */
			public function is_pending(): bool {
				return false;
			}
		};

		$racing->queue();
		$racing->queue();

		$this->assertCount( 1, $this->pending( ScheduledScan::RUN_NOW_HOOK ) );
	}

	/**
	 * @testdox A running daily scan counts as pending, so Run check queues nothing; the next daily scan, not yet due, doesn't.
	 */
	public function test_running_daily_scan_is_pending(): void {
		as_schedule_single_action( time() + DAY_IN_SECONDS, ScheduledScan::DAILY_HOOK, array(), ScheduledScan::GROUP );
		$this->assertFalse( $this->sut->is_pending(), 'A daily scan waiting for tomorrow is not pending' );

		$running = as_schedule_single_action( time(), ScheduledScan::DAILY_HOOK, array(), ScheduledScan::GROUP );
		\ActionScheduler::store()->log_execution( $running );

		$this->assertTrue( $this->sut->is_pending(), 'A running daily scan is pending' );
		$this->sut->queue();
		$this->assertCount( 0, $this->pending( ScheduledScan::RUN_NOW_HOOK ) );
	}

	/**
	 * @testdox A daily scan left running for over RUNNING_FOR, as when its process was killed, no longer blocks Run check.
	 */
	public function test_abandoned_daily_scan_is_not_pending(): void {
		global $wpdb;
		$running = as_schedule_single_action( time(), ScheduledScan::DAILY_HOOK, array(), ScheduledScan::GROUP );
		\ActionScheduler::store()->log_execution( $running );
		$wpdb->update(
			$wpdb->actionscheduler_actions,
			array( 'last_attempt_gmt' => gmdate( 'Y-m-d H:i:s', time() - ScheduledScan::RUNNING_FOR - 60 ) ),
			array( 'action_id' => $running )
		);

		$this->assertFalse( $this->sut->is_pending() );
		$this->sut->queue();
		$this->assertCount( 1, $this->pending( ScheduledScan::RUN_NOW_HOOK ), 'Run check queues a scan' );
	}

	/**
	 * @testdox A scan still waiting past STALLED_AFTER stays queued: a new request neither runs it nor queues another.
	 */
	public function test_stalled_scan_stays_queued(): void {
		delete_option( AgentReadiness::REPORT_OPTION );
		$this->age_finished_actions();
		as_schedule_single_action( time() - ScheduledScan::STALLED_AFTER - 60, ScheduledScan::RUN_NOW_HOOK, array(), ScheduledScan::GROUP );
		$this->assertTrue( $this->sut->is_stalled() );

		$this->sut->queue();

		$this->assertNull( wc_get_container()->get( AgentReadiness::class )->get_cached_report(), 'The scan must not run in the request.' );
		$this->assertCount( 1, $this->pending( ScheduledScan::RUN_NOW_HOOK ) );
	}

	/**
	 * @testdox A late scan on a queue that is still finishing other actions stays queued.
	 */
	public function test_late_scan_on_a_busy_queue_is_not_stalled(): void {
		$this->age_finished_actions();
		as_schedule_single_action( time() - ScheduledScan::STALLED_AFTER - 60, ScheduledScan::RUN_NOW_HOOK, array(), ScheduledScan::GROUP );
		$other = as_schedule_single_action( time() - 60, 'woocommerce_agent_readiness_test_other' );
		\ActionScheduler::store()->mark_complete( $other );

		$this->assertFalse( $this->sut->is_stalled() );
		as_unschedule_all_actions( 'woocommerce_agent_readiness_test_other' );
	}

	/**
	 * @testdox A late scan on a queue that recently failed or started another action is not stalled.
	 * @testWith ["failed"]
	 *           ["running"]
	 *
	 * @param string $state What happened to the other action.
	 */
	public function test_late_scan_on_a_queue_running_other_actions_is_not_stalled( string $state ): void {
		$this->age_finished_actions();
		as_schedule_single_action( time() - ScheduledScan::STALLED_AFTER - 60, ScheduledScan::RUN_NOW_HOOK, array(), ScheduledScan::GROUP );
		$other = as_schedule_single_action( time() - 60, 'woocommerce_agent_readiness_test_other' );
		if ( 'failed' === $state ) {
			\ActionScheduler::store()->mark_failure( $other );
		} else {
			\ActionScheduler::store()->log_execution( $other );
		}

		$this->assertFalse( $this->sut->is_stalled() );
		as_unschedule_all_actions( 'woocommerce_agent_readiness_test_other' );
	}

	/**
	 * @testdox A scan queued just now is pending, not stalled, and has a due date.
	 */
	public function test_fresh_scan_is_not_stalled(): void {
		$this->sut->queue();

		$this->assertTrue( $this->sut->is_pending() );
		$this->assertFalse( $this->sut->is_stalled() );
		$this->assertIsInt( as_next_scheduled_action( ScheduledScan::RUN_NOW_HOOK, array(), ScheduledScan::GROUP ), 'The queued scan has a due date to tell a stall by.' );
	}

	/**
	 * @testdox A run stores the report and leaves exactly one daily run scheduled.
	 */
	public function test_run_stores_report_and_schedules_daily_run(): void {
		WC_Helper_Product::create_simple_product();

		$this->sut->run();
		$this->sut->run();
		$this->run_batches();

		$report = wc_get_container()->get( AgentReadiness::class )->get_cached_report();
		$this->assertSame( 1, $report['products'] );
		$this->assertCount( 1, $this->pending( ScheduledScan::DAILY_HOOK ) );
	}

	/**
	 * @testdox The daily run is scheduled for the store's night slot: within a day, between 1:00 and 5:00 on the store's clock, at the same minute each time.
	 */
	public function test_daily_run_is_scheduled_at_night_in_site_time(): void {
		try {
			update_option( 'timezone_string', 'Pacific/Auckland' );

			$this->sut->run();
			$next = as_next_scheduled_action( ScheduledScan::DAILY_HOOK, array(), ScheduledScan::GROUP );

			$this->assertIsInt( $next );
			$this->assertSame( ScheduledScan::next_daily_run(), $next );
			foreach ( array( '2026-11-25 10:00', '2026-11-25 23:30', '2026-11-26 00:30', '2026-11-26 04:59' ) as $local ) {
				$now  = ( new \DateTimeImmutable( $local, wp_timezone() ) )->getTimestamp();
				$slot = ScheduledScan::next_daily_run( $now );
				$hour = (int) wp_date( 'G', $slot );
				$this->assertGreaterThanOrEqual( ScheduledScan::NIGHT_FROM, $hour, $local );
				$this->assertLessThan( ScheduledScan::NIGHT_TO, $hour, $local );
				$this->assertGreaterThanOrEqual( $now + ScheduledScan::MIN_GAP, $slot, 'A check late at night is not followed by another within hours: ' . $local );
				$this->assertLessThanOrEqual( $now + DAY_IN_SECONDS + ScheduledScan::MIN_GAP, $slot, $local );
				$this->assertSame( wp_date( 'H:i', ScheduledScan::next_daily_run() ), wp_date( 'H:i', $slot ), 'The same minute each night' );
			}
		} finally {
			delete_option( 'timezone_string' );
		}
	}

	/**
	 * @testdox A catalog over the limit lists its best sellers first, most sales first, then the newest changes; one that fits keeps the newest change first.
	 */
	public function test_catalog_over_the_limit_lists_best_sellers_first(): void {
		$ids    = self::create_products( 3 );
		$hidden = WC_Helper_Product::create_simple_product();
		$hidden->set_catalog_visibility( 'hidden' );
		$hidden->save();
		$by_change = ( new ProductScan() )->start();
		$sellers   = array( $ids[1], $hidden->get_id(), $ids[0] );

		$this->assertSame( $by_change, ( new ProductScan() )->start_best_sellers_first( $sellers ), 'Every product is checked, so the order stays' );

		$recent = range( 900001, 900001 + ProductScan::PRODUCT_LIMIT );
		$many   = static function ( $posts, $query ) use ( $recent ) {
			return ProductScan::PRODUCT_LIMIT + 1 === (int) $query->get( 'posts_per_page' ) ? $recent : $posts;
		};
		add_filter( 'posts_pre_query', $many, 10, 2 );
		try {
			$scan   = new ProductScan();
			$listed = $scan->start_best_sellers_first( $sellers );
			$plain  = ( new ProductScan() )->start();
			$unseen = new ProductScan();
			$unseen->start_best_sellers_first( array( $hidden->get_id() ) );
		} finally {
			remove_filter( 'posts_pre_query', $many, 10 );
		}

		$this->assertTrue( $scan->truncated() );
		$this->assertTrue( $scan->best_sellers_first() );
		$this->assertSame( 2, $scan->bestsellers_count() );
		$this->assertCount( ProductScan::PRODUCT_LIMIT, $listed );
		$this->assertSame( array( $ids[1], $ids[0], 900001 ), array_slice( $listed, 0, 3 ), 'Best sellers in sales order, without the hidden one, then the newest changes' );
		$this->assertSame( array_slice( $recent, 0, ProductScan::PRODUCT_LIMIT ), $plain, 'Without sales to rank by, the newest changes only' );
		$this->assertFalse( $unseen->best_sellers_first(), 'No best seller the scan checks, so the list is the newest changes' );
		$this->assertSame( 0, $unseen->bestsellers_count() );
	}

	/**
	 * @testdox A full page of sellers the scan cannot check is followed by the next page, which then leads the list.
	 */
	public function test_next_seller_page_leads_when_the_first_page_is_ineligible(): void {
		$seller = WC_Helper_Product::create_simple_product();
		$recent = range( 900001, 900001 + ProductScan::PRODUCT_LIMIT );
		$first  = range( 8000001, 8000001 + ProductScan::PRODUCT_LIMIT - 1 );
		$many   = static function ( $posts, $query ) use ( $recent ) {
			return ProductScan::PRODUCT_LIMIT + 1 === (int) $query->get( 'posts_per_page' ) ? $recent : $posts;
		};
		$offset = 0;
		$more   = static function ( int $next_offset, int $limit ) use ( $seller, &$offset ): array {
			unset( $limit );
			$offset = $next_offset;
			return array( $seller->get_id() );
		};
		add_filter( 'posts_pre_query', $many, 10, 2 );
		try {
			$scan   = new ProductScan();
			$listed = $scan->start_best_sellers_first( $first, $more );
		} finally {
			remove_filter( 'posts_pre_query', $many, 10 );
		}

		$this->assertSame( ProductScan::PRODUCT_LIMIT, $offset );
		$this->assertTrue( $scan->best_sellers_first() );
		$this->assertSame( 1, $scan->bestsellers_count() );
		$this->assertSame( array( $seller->get_id(), 900001 ), array_slice( $listed, 0, 2 ) );
	}

	/**
	 * @testdox A run fetches the rules file before scanning, so the new rules shape the report.
	 */
	public function test_run_fetches_rules_before_scanning(): void {
		add_filter(
			'woocommerce_agent_readiness_rules_url',
			static function () {
				return 'https://rules.example/agent-readiness.json';
			}
		);
		$answer = static function () {
			return array(
				'headers'  => array(),
				'body'     => '{"version":"2026-11-01","checks":{"missing_brand":{"channels":{"google":{"field":"brand","effect":"not_listable"}}}}}',
				'response' => array(
					'code'    => 200,
					'message' => '',
				),
				'cookies'  => array(),
			);
		};
		add_filter( 'pre_http_request', $answer );
		WC_Helper_Product::create_simple_product();

		$this->sut->run();
		$this->run_batches();
		remove_filter( 'pre_http_request', $answer );
		delete_option( RemoteRules::OPTION );

		$report = wc_get_container()->get( AgentReadiness::class )->get_cached_report();
		$this->assertSame( 1, $report['channels']['google']['not_listable'] );
	}

	/**
	 * @testdox A failed rules fetch still stores a report from the bundled checks and leaves one daily run scheduled.
	 */
	public function test_run_with_failed_fetch_uses_bundled_checks(): void {
		add_filter(
			'woocommerce_agent_readiness_rules_url',
			static function () {
				return 'https://rules.example/agent-readiness.json';
			}
		);
		$fail = static function () {
			return new \WP_Error( 'http_request_failed', 'Operation timed out' );
		};
		add_filter( 'pre_http_request', $fail );
		WC_Helper_Product::create_simple_product();

		$this->sut->run();
		$this->run_batches();
		remove_filter( 'pre_http_request', $fail );

		$report = wc_get_container()->get( AgentReadiness::class )->get_cached_report();
		$this->assertIsArray( $report );
		$this->assertSame( 1, $report['products'] );
		$this->assertContains( 'missing_images', array_column( $report['checks'], 'id' ), 'The bundled checks ran' );
		$this->assertCount( 1, $this->pending( ScheduledScan::DAILY_HOOK ) );
	}

	/**
	 * @testdox A scan that throws still leaves the next daily run scheduled.
	 */
	public function test_failed_scan_keeps_daily_run(): void {
		add_filter(
			'woocommerce_agent_readiness_rules',
			static function () {
				throw new \RuntimeException( 'Rules callback failed' );
			}
		);

		try {
			$this->sut->run();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}

		$this->assertCount( 1, $this->pending( ScheduledScan::DAILY_HOOK ) );
	}

	/**
	 * @testdox A daily run does not scan when the saved switch is off, even while this request still has the old value cached.
	 */
	public function test_daily_run_skips_when_the_saved_switch_is_off(): void {
		update_option( ScheduledScan::DAILY_OPTION, 'no', false );
		$this->cache_daily_checks_as_on();
		$this->assertTrue( ScheduledScan::daily_enabled(), 'This request still has daily checks cached as on' );

		$this->run_daily_hook();

		$this->assertFalse( as_has_scheduled_action( ScheduledScan::NEXT_HOOK, null, ScheduledScan::GROUP ) );
		$this->assertFalse( as_has_scheduled_action( ScheduledScan::DAILY_HOOK, array(), ScheduledScan::GROUP ) );
		$this->assertNull( wc_get_container()->get( AgentReadiness::class )->get_cached_report() );
	}

	/**
	 * @testdox The daily run still scans when the switch is on.
	 */
	public function test_daily_run_scans_when_the_switch_is_on(): void {
		WC_Helper_Product::create_simple_product();

		$this->run_daily_hook();

		$this->assertTrue( $this->sut->is_pending() );
		$this->assertCount( 1, $this->pending( ScheduledScan::DAILY_HOOK ) );
	}

	/**
	 * @testdox A next run queued as the switch is turned off is dropped, even when this request cached the old value during the queue.
	 */
	public function test_daily_run_queued_as_the_switch_turns_off_is_dropped(): void {
		update_option( ScheduledScan::DAILY_OPTION, 'yes', false );
		WC_Helper_Product::create_simple_product();
		$flipped = false;
		$flip    = function ( $action_id ) use ( &$flipped ) {
			if ( $flipped ) {
				return;
			}
			$action = \ActionScheduler::store()->fetch_action( (int) $action_id );
			if ( ScheduledScan::DAILY_HOOK !== $action->get_hook() ) {
				return;
			}
			$flipped = true;
			update_option( ScheduledScan::DAILY_OPTION, 'no', false );
			$this->cache_daily_checks_as_on();
		};
		add_action( 'action_scheduler_stored_action', $flip );

		try {
			$this->sut->run();
		} finally {
			remove_action( 'action_scheduler_stored_action', $flip );
		}

		$this->assertTrue( $flipped, 'The switch turned off while the next run was queued' );
		$this->assertTrue( ScheduledScan::daily_enabled(), 'This request still has daily checks cached as on' );
		$this->assertFalse( as_has_scheduled_action( ScheduledScan::DAILY_HOOK, array(), ScheduledScan::GROUP ) );
	}

	/**
	 * @testdox Turning daily checks on while the first check is running keeps the next run that check already queued.
	 */
	public function test_enabling_daily_checks_during_the_first_scan_keeps_its_next_run(): void {
		delete_option( AgentReadiness::REPORT_OPTION );
		WC_Helper_Product::create_simple_product();

		$this->sut->run();
		$queued = as_next_scheduled_action( ScheduledScan::DAILY_HOOK, array(), ScheduledScan::GROUP );

		$this->assertNull( wc_get_container()->get( AgentReadiness::class )->get_cached_report() );
		$this->assertTrue( $this->sut->is_pending() );
		$this->assertIsInt( $queued );
		$this->sut->set_daily_enabled( true );

		$this->assertSame( $queued, as_next_scheduled_action( ScheduledScan::DAILY_HOOK, array(), ScheduledScan::GROUP ) );
	}

	/**
	 * Run the daily scan the way Action Scheduler does, so the callback can tell it from a check run by hand.
	 */
	private function run_daily_hook(): void {
		$callback = array( $this->sut, 'run' );
		$added    = false === has_action( ScheduledScan::DAILY_HOOK, $callback );
		if ( $added ) {
			add_action( ScheduledScan::DAILY_HOOK, $callback );
		}
		try {
			do_action( ScheduledScan::DAILY_HOOK );
		} finally {
			if ( $added ) {
				remove_action( ScheduledScan::DAILY_HOOK, $callback );
			}
		}
	}

	/**
	 * Leave this request's option caches saying daily checks are on, whatever the database row says.
	 */
	private function cache_daily_checks_as_on(): void {
		wp_cache_set( ScheduledScan::DAILY_OPTION, 'yes', 'options' );

		$alloptions = wp_cache_get( 'alloptions', 'options' );
		if ( ! is_array( $alloptions ) ) {
			$alloptions = array();
		}
		$alloptions[ ScheduledScan::DAILY_OPTION ] = 'yes';
		wp_cache_set( 'alloptions', $alloptions, 'options' );

		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( ! is_array( $notoptions ) ) {
			$notoptions = array();
		}
		$notoptions[ ScheduledScan::DAILY_OPTION ] = true;
		wp_cache_set( 'notoptions', $notoptions, 'options' );
	}

	/**
	 * @testdox A batch that fails every time ends the scan after MAX_ATTEMPTS, keeping the last report.
	 */
	public function test_batch_that_always_fails_gives_up(): void {
		self::create_products( 1 );
		update_option( AgentReadiness::REPORT_OPTION, array( 'products' => 7 ) );
		$this->sut->run();
		$crash = static function (): void {
			throw new \RuntimeException( 'Fatal on this product' );
		};
		add_action( 'woocommerce_agent_readiness_scan_batch', $crash );
		$chain = get_option( AgentReadiness::SCAN_OPTION )['id'];

		for ( $i = 0; $i < AgentReadiness::MAX_ATTEMPTS; $i++ ) {
			try {
				$this->sut->run_batch( $chain );
			} catch ( \RuntimeException $e ) {
				unset( $e );
			}
		}
		remove_action( 'woocommerce_agent_readiness_scan_batch', $crash );
		$this->sut->run_batch( $chain );

		$this->assertFalse( get_option( AgentReadiness::SCAN_OPTION ) );
		$this->assertFalse( as_has_scheduled_action( ScheduledScan::NEXT_HOOK, array( $chain ) ), 'No retry is left behind' );
		$this->assertSame( 7, get_option( AgentReadiness::REPORT_OPTION )['products'] );
	}

	/**
	 * @testdox A scan that finds nothing changed writes no product meta.
	 */
	public function test_unchanged_scan_writes_no_product_meta(): void {
		$ids = self::create_products( 2 );
		$this->sut->run();
		$this->run_batches();
		$this->assertSame( '', get_post_meta( $ids[0], ProductFailures::WRITTEN_META, true ), 'The scan records no write time' );

		$writes = 0;
		$count  = static function ( $meta_id, $object_id, $meta_key ) use ( &$writes ): void {
			unset( $meta_id, $object_id );
			if ( in_array( $meta_key, array( ProductFailures::META_KEY, ProductFailures::WRITTEN_META ), true ) ) {
				++$writes;
			}
		};
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, $count, 10, 3 );
		}
		try {
			$this->sut->run();
			$this->run_batches();
		} finally {
			foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
				remove_action( $hook, $count, 10 );
			}
		}

		$this->assertSame( 0, $writes );
	}

	/**
	 * @testdox A report that fails to store leaves the previous report's failure rows in place.
	 */
	public function test_failed_report_write_keeps_the_previous_rows(): void {
		$stale = self::create_products( 1 )[0];
		ProductFailures::store( $stale, array() );
		$this->hide_product( $stale );
		update_option( AgentReadiness::REPORT_OPTION, array( 'products' => 4 ) );
		self::create_products( 1 );
		$this->sut->run();
		$keep_old = static function ( $value, $old ) {
			unset( $value );
			return $old;
		};
		add_filter( 'pre_update_option_' . AgentReadiness::REPORT_OPTION, $keep_old, 10, 2 );
		try {
			$this->run_batches();
		} finally {
			remove_filter( 'pre_update_option_' . AgentReadiness::REPORT_OPTION, $keep_old, 10 );
		}

		$this->assertSame( array( ProductFailures::CHECKED ), ProductFailures::stored( $stale ) );
		$this->assertSame( 4, get_option( AgentReadiness::REPORT_OPTION )['products'] );
	}

	/**
	 * @testdox Rows saved after a product was skipped by its batch are still there when the scan finishes.
	 */
	public function test_rows_saved_after_a_skipped_product_stay(): void {
		$kept  = self::create_products( 1 )[0];
		$stale = self::create_products( 1 )[0];
		ProductFailures::store( $kept, array() );
		ProductFailures::store( $stale, array() );
		$this->hide_product( $stale );
		$skip = function () use ( $kept ): void {
			$this->hide_product( $kept );
		};
		add_action( 'woocommerce_agent_readiness_scan_batch', $skip );
		$this->sut->run();
		$this->sut->run_batch( get_option( AgentReadiness::SCAN_OPTION )['id'] );
		remove_action( 'woocommerce_agent_readiness_scan_batch', $skip );
		wp_set_object_terms( $kept, array(), 'product_visibility' );
		clean_post_cache( $kept );
		ProductFailures::store( $kept, array() );

		$this->run_batches();

		$this->assertSame( array( ProductFailures::CHECKED ), ProductFailures::stored( $kept ) );
		$this->assertSame( array(), ProductFailures::stored( $stale ), 'Rows from before the scan, on a product it did not test, are removed' );
	}

	/**
	 * @testdox Giving up after the report is stored keeps the rows that report counts.
	 */
	public function test_give_up_after_the_report_is_stored_keeps_its_rows(): void {
		$product_id = self::create_products( 1 )[0];
		$this->sut->run();
		$this->run_batches();
		$report = get_option( AgentReadiness::REPORT_OPTION );
		$this->assertNotEmpty( ProductFailures::stored( $product_id ) );

		update_option(
			AgentReadiness::SCAN_OPTION,
			array(
				'id'         => $report['scan_id'],
				'attempts'   => AgentReadiness::MAX_ATTEMPTS,
				'ids'        => array( $product_id ),
				'had_rows'   => array(),
				'tested'     => array( $product_id ),
				'position'   => 1,
				'rows_as_of' => microtime( true ),
			),
			false
		);
		$this->sut->run_batch( $report['scan_id'] );

		$this->assertFalse( get_option( AgentReadiness::SCAN_OPTION ) );
		$this->assertContains( ProductFailures::CHECKED, ProductFailures::stored( $product_id ) );
		$this->assertArrayNotHasKey( 'scan_id', wc_get_container()->get( AgentReadiness::class )->get_cached_report() );
	}

	/**
	 * @testdox An empty product list from a successful query is an empty catalog, and a query error stops the scan.
	 */
	public function test_empty_product_list_follows_the_query(): void {
		self::create_products( 1 );
		$selection = static function ( $posts, $query ) {
			if ( ProductScan::PRODUCT_LIMIT + 1 !== (int) $query->get( 'posts_per_page' ) ) {
				return $posts;
			}
			return array();
		};
		add_filter( 'posts_pre_query', $selection, 10, 2 );
		try {
			$this->assertSame( array(), ( new ProductScan() )->start() );
		} finally {
			remove_filter( 'posts_pre_query', $selection, 10 );
		}

		$fail = static function ( $posts, $query ) {
			if ( ProductScan::PRODUCT_LIMIT + 1 !== (int) $query->get( 'posts_per_page' ) ) {
				return $posts;
			}
			global $wpdb;
			$wpdb->last_error = 'database unavailable';
			return array();
		};
		add_filter( 'posts_pre_query', $fail, 10, 2 );
		try {
			$this->expectException( \RuntimeException::class );
			( new ProductScan() )->start();
		} finally {
			remove_filter( 'posts_pre_query', $fail, 10 );
			global $wpdb;
			$wpdb->last_error = '';
		}
	}

	/**
	 * @testdox A failed product list query is not cached, so the next scan lists the products.
	 */
	public function test_failed_list_query_is_not_cached(): void {
		global $wpdb;
		$ids   = self::create_products( 1 );
		$break = static function ( $sql ) {
			return false !== strpos( (string) $sql, 'LIMIT 0, ' . ( ProductScan::PRODUCT_LIMIT + 1 ) ) ? $sql . ' BROKEN' : $sql;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		try {
			( new ProductScan() )->start();
			$this->fail( 'A list query error stops the scan' );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppress );
			$wpdb->last_error = '';
		}

		$this->assertSame( $ids, ( new ProductScan() )->start() );
	}

	/**
	 * @testdox A product list query error stops the scan even when the counts found no products.
	 */
	public function test_list_query_error_stops_the_scan_without_products(): void {
		$fail = static function ( $posts, $query ) {
			if ( ProductScan::PRODUCT_LIMIT + 1 !== (int) $query->get( 'posts_per_page' ) ) {
				return $posts;
			}
			global $wpdb;
			$wpdb->last_error = 'database unavailable';
			return array();
		};
		add_filter( 'posts_pre_query', $fail, 10, 2 );
		try {
			$this->expectException( \RuntimeException::class );
			( new ProductScan() )->start();
		} finally {
			remove_filter( 'posts_pre_query', $fail, 10 );
			global $wpdb;
			$wpdb->last_error = '';
		}
	}

	/**
	 * @testdox A selected product that still exists but fails to load stops the batch so prior rows stay, and a later batch can finish.
	 */
	public function test_product_load_failure_retries_and_keeps_prior_rows(): void {
		$product_id = self::create_products( 1 )[0];
		ProductFailures::store( $product_id, array( 'missing_images' => array() ) );
		$prior = ProductFailures::stored( $product_id );

		$fail = static function ( $classname, $product_type, $context, $id ) use ( $product_id ) {
			unset( $product_type, $context );
			return (int) $id === $product_id ? BrokenAgentReadinessProduct::class : $classname;
		};
		add_filter( 'woocommerce_product_class', $fail, 10, 4 );
		wc_get_container()->get( ProductCache::class )->remove( $product_id );
		clean_post_cache( $product_id );
		$this->sut->run();
		$chain = get_option( AgentReadiness::SCAN_OPTION )['id'];
		try {
			$this->sut->run_batch( $chain );
			$this->fail( 'A product load failure stops the batch' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( (string) $product_id, $e->getMessage() );
		} finally {
			remove_filter( 'woocommerce_product_class', $fail, 10 );
			wc_get_container()->get( ProductCache::class )->remove( $product_id );
			clean_post_cache( $product_id );
		}

		$state = get_option( AgentReadiness::SCAN_OPTION );
		$this->assertSame( 0, $state['position'], 'The batch must not advance past a load failure' );
		$this->assertSame( $prior, ProductFailures::stored( $product_id ), 'Prior rows stay until a successful test' );

		$this->run_batches();

		$this->assertFalse( get_option( AgentReadiness::SCAN_OPTION ) );
		$this->assertContains( ProductFailures::CHECKED, ProductFailures::stored( $product_id ) );
	}

	/**
	 * @testdox On the last attempt, a product that still fails to load is skipped so the scan finishes and its rows stay.
	 */
	public function test_product_load_failure_on_last_attempt_skips_and_keeps_rows(): void {
		$ids = self::create_products( 2 );
		ProductFailures::store( $ids[0], array( 'missing_images' => array() ) );
		$prior = ProductFailures::stored( $ids[0] );

		$fail = static function ( $classname, $product_type, $context, $id ) use ( $ids ) {
			unset( $product_type, $context );
			return (int) $id === $ids[0] ? BrokenAgentReadinessProduct::class : $classname;
		};
		add_filter( 'woocommerce_product_class', $fail, 10, 4 );
		wc_get_container()->get( ProductCache::class )->remove( $ids[0] );
		clean_post_cache( $ids[0] );
		$this->sut->run();
		$state             = get_option( AgentReadiness::SCAN_OPTION );
		$state['attempts'] = AgentReadiness::MAX_ATTEMPTS - 1;
		update_option( AgentReadiness::SCAN_OPTION, $state, false );

		try {
			$this->run_batches();
		} finally {
			remove_filter( 'woocommerce_product_class', $fail, 10 );
			wc_get_container()->get( ProductCache::class )->remove( $ids[0] );
			clean_post_cache( $ids[0] );
		}

		$this->assertFalse( get_option( AgentReadiness::SCAN_OPTION ) );
		$this->assertSame( $prior, ProductFailures::stored( $ids[0] ), 'Rows for the unloadable product stay' );
		$this->assertContains( ProductFailures::CHECKED, ProductFailures::stored( $ids[1] ) );
		$this->assertNotNull( wc_get_container()->get( AgentReadiness::class )->get_cached_report() );
	}

	/**
	 * @testdox A product deleted between listing and its batch is skipped without retrying the batch.
	 */
	public function test_deleted_product_is_skipped_without_retry(): void {
		$ids = self::create_products( 2 );
		ProductFailures::store( $ids[0], array() );
		$this->sut->run();
		$chain = get_option( AgentReadiness::SCAN_OPTION )['id'];
		wp_delete_post( $ids[0], true );

		$this->sut->run_batch( $chain );
		$this->run_batches();

		$this->assertFalse( get_option( AgentReadiness::SCAN_OPTION ) );
		$this->assertSame( array(), ProductFailures::stored( $ids[0] ), 'Rows for a deleted product are removed at finish' );
		$this->assertContains( ProductFailures::CHECKED, ProductFailures::stored( $ids[1] ) );
	}

	/**
	 * Set a product to Catalog visibility Hidden without saving it through the product editor.
	 *
	 * @param int $product_id Product id.
	 */
	private function hide_product( int $product_id ): void {
		wp_set_object_terms( $product_id, array( 'exclude-from-catalog', 'exclude-from-search' ), 'product_visibility' );
		clean_post_cache( $product_id );
	}

	/**
	 * @testdox A requested scan sends one finished event with the seconds it waited in the queue after it was due, the seconds it ran and the catalog size, not the wait of an older scan left running.
	 */
	public function test_requested_scan_reports_its_queue_wait(): void {
		self::create_products( 2 );
		$killed = as_schedule_single_action( time() - DAY_IN_SECONDS, ScheduledScan::RUN_NOW_HOOK, array(), ScheduledScan::GROUP );
		\ActionScheduler::store()->log_execution( $killed );
		$action = as_schedule_single_action( time() - 90, ScheduledScan::RUN_NOW_HOOK, array(), ScheduledScan::GROUP );

		$events = $this->finished_events(
			function () use ( $action ): void {
				\ActionScheduler::runner()->process_action( $action );
				$state                       = get_option( AgentReadiness::SCAN_OPTION );
				$state['timing']['started'] -= 120;
				update_option( AgentReadiness::SCAN_OPTION, $state, false );
				$this->run_batches();
			}
		);

		$this->assertCount( 1, $events );
		$this->assertSame( 'requested', $events[0]['trigger'] );
		$this->assertSame( 'yes', $events[0]['first_report'] );
		$this->assertGreaterThanOrEqual( 90, $events[0]['wait_seconds'] );
		$this->assertLessThan( 150, $events[0]['wait_seconds'] );
		$this->assertGreaterThanOrEqual( 120, $events[0]['run_seconds'] );
		$this->assertLessThan( 180, $events[0]['run_seconds'] );
		$this->assertSame( 2, $events[0]['products'] );
		$this->assertSame( 'no', $events[0]['truncated'] );
		$this->assertFalse( get_option( AgentReadiness::SCAN_OPTION ), 'The timing is removed with the scan' );
	}

	/**
	 * @testdox When a second scan starts right after the first saved its progress, the second still sends its event, with its own timing.
	 */
	public function test_overlapping_starts_keep_the_timing_of_the_scan_that_runs(): void {
		self::create_products( 1 );
		$second = null;
		// The first scan's start pauses here, with its progress saved, while the daily one starts in full.
		$start_second = static function () use ( &$second ): void {
			if ( null === $second ) {
				$second = '';
				// Queued only now: each start clears the daily run queued before it.
				$daily = as_schedule_single_action( time() - 30, ScheduledScan::DAILY_HOOK, array(), ScheduledScan::GROUP );
				\ActionScheduler::runner()->process_action( $daily );
				$second = get_option( AgentReadiness::SCAN_OPTION )['id'];
			}
		};
		add_action( 'add_option_' . AgentReadiness::SCAN_OPTION, $start_second );

		$events = $this->finished_events(
			function () use ( &$second ): void {
				$this->sut->run();
				$this->assertSame( $second, get_option( AgentReadiness::SCAN_OPTION )['id'], 'The second scan is the one in progress' );
				$this->run_batches();
			}
		);
		remove_action( 'add_option_' . AgentReadiness::SCAN_OPTION, $start_second );

		$this->assertCount( 1, $events );
		$this->assertSame( 'daily', $events[0]['trigger'] );
		$this->assertGreaterThanOrEqual( 30, $events[0]['wait_seconds'] );
	}

	/**
	 * @testdox A scan replaced right after it stored its report sends its own event, and the new scan keeps its own timing.
	 */
	public function test_scan_starting_as_another_finishes_keeps_its_timing(): void {
		self::create_products( 1 );
		$new       = array(
			'trigger' => 'daily',
			'first'   => false,
			'wait'    => 45,
			'started' => time(),
		);
		$id        = '';
		$start_new = static function () use ( $new, &$id ): void {
			if ( '' === $id ) {
				$id = wc_get_container()->get( AgentReadiness::class )->start_refresh( $new );
			}
		};
		add_action( 'add_option_' . AgentReadiness::REPORT_OPTION, $start_new );

		$events = $this->finished_events(
			function () use ( &$id ): void {
				$this->sut->run();
				$chain = get_option( AgentReadiness::SCAN_OPTION )['id'];
				for ( $i = 0; $i < 5 && '' === $id; $i++ ) {
					$this->sut->run_batch( $chain );
				}
			}
		);
		remove_action( 'add_option_' . AgentReadiness::REPORT_OPTION, $start_new );

		$this->assertCount( 1, $events, 'The finished scan still sends its event' );
		$this->assertSame( 'requested', $events[0]['trigger'] );
		$this->assertSame( $new, wc_get_container()->get( AgentReadiness::class )->scan_timing( $id ) );
	}

	/**
	 * @testdox The daily scan's finished event says so, with the seconds since its night slot.
	 */
	public function test_daily_scan_reports_its_trigger(): void {
		self::create_products( 1 );
		update_option( AgentReadiness::REPORT_OPTION, array( 'products' => 7 ) );
		$action = as_schedule_single_action( time() - 30, ScheduledScan::DAILY_HOOK, array(), ScheduledScan::GROUP );

		$events = $this->finished_events(
			function () use ( $action ): void {
				\ActionScheduler::runner()->process_action( $action );
				$this->run_batches();
			}
		);

		$this->assertCount( 1, $events );
		$this->assertSame( 'daily', $events[0]['trigger'] );
		$this->assertSame( 'no', $events[0]['first_report'] );
		$this->assertGreaterThanOrEqual( 30, $events[0]['wait_seconds'] );
	}

	/**
	 * @testdox A scan that was replaced or gave up sends no finished event, and one not started by Action Scheduler has no queue wait.
	 */
	public function test_only_a_scan_that_stored_its_report_sends_the_event(): void {
		self::create_products( 1 );
		update_option( AgentReadiness::REPORT_OPTION, array( 'products' => 7 ) );
		$crash = static function (): void {
			throw new \RuntimeException( 'Fatal on this product' );
		};

		$events = $this->finished_events(
			function () use ( $crash ): void {
				$this->sut->run();
				$chain = get_option( AgentReadiness::SCAN_OPTION )['id'];
				add_action( 'woocommerce_agent_readiness_scan_batch', $crash );
				for ( $i = 0; $i < AgentReadiness::MAX_ATTEMPTS; $i++ ) {
					try {
						$this->sut->run_batch( $chain );
					} catch ( \RuntimeException $e ) {
						unset( $e );
					}
				}
				remove_action( 'woocommerce_agent_readiness_scan_batch', $crash );
				$this->sut->run_batch( $chain );
			}
		);
		$this->assertSame( array(), $events, 'A scan that gave up' );
		$this->assertSame( 7, get_option( AgentReadiness::REPORT_OPTION )['products'] );

		$events = $this->finished_events(
			function (): void {
				$this->sut->run();
				$replaced = get_option( AgentReadiness::SCAN_OPTION )['id'];
				$this->sut->run();
				$this->sut->run_batch( $replaced );
				$this->run_batches();
			}
		);
		$this->assertCount( 1, $events, 'Only the scan that replaced it' );
		$this->assertSame( 'no', $events[0]['first_report'] );
		$this->assertSame( '', $events[0]['wait_seconds'] );
	}

	/**
	 * Run a scan with usage tracking allowed and return the properties of the finished events it sent.
	 *
	 * @param callable $scan Runs the scan.
	 * @return array<int, array<string, mixed>>
	 */
	private function finished_events( callable $scan ): array {
		$events  = array();
		$capture = static function ( $properties, $event_name ) use ( &$events ) {
			if ( 'wcadmin_' . ScheduledScan::FINISHED_EVENT === $event_name ) {
				$events[] = $properties;
			}
			return $properties;
		};
		update_option( 'woocommerce_allow_tracking', 'yes' );
		// Action Scheduler runs scans with no user. WC_Tracks skips events from the test suite's users.
		wp_set_current_user( 0 );
		add_filter( 'woocommerce_tracks_event_properties', $capture, 10, 2 );
		try {
			$scan();
		} finally {
			remove_filter( 'woocommerce_tracks_event_properties', $capture, 10 );
			delete_option( 'woocommerce_allow_tracking' );
		}
		return $events;
	}

	/**
	 * Date every finished, failed or running action an hour back, so only what the
	 * test does next counts as recent queue activity.
	 */
	private function age_finished_actions(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}actionscheduler_actions SET last_attempt_gmt = %s WHERE status IN ( 'complete', 'failed', 'in-progress' )", gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
	}
}

/**
 * Product class that fails to construct, so wc_get_product() returns false while the post remains.
 *
 * phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound
 * phpcs:disable Squiz.Classes.ClassFileName.NoMatch
 * phpcs:disable SlevomatCodingStandard.Files.TypeNameMatchesFileName.NoMatchBetweenTypeNameAndFileName
 * phpcs:disable SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
 */
class BrokenAgentReadinessProduct extends \WC_Product_Simple {

	/**
	 * @param mixed $data Product id or data ignored; construction always fails.
	 * @param array $args Unused factory args.
	 */
	public function __construct( $data = 0, $args = array() ) {
		unset( $data, $args );
		throw new \Exception( 'forced product load failure' );
	}
}
// phpcs:enable
