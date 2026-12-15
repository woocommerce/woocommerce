<?php
/**
 * DueDispatcher - notifies owners when their contracts are due.
 *
 * Two recurring actions share the same dispatcher and contract lock. Payment
 * dispatch respects the payment schedule source. The independent event clock is
 * always controlled by the registered owner, including for gateway-led billing.
 * A handler is expected to move or clear the due moment; one that does not is notified
 * again by a later or overlapping tick, behind contracts locked less recently.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Integration\Dispatch
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Integration\Dispatch;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership\ConsumerRegistry;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\ContractRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Batch due dispatcher.
 */
final class DueDispatcher {

	/**
	 * Action Scheduler hook fired on each recurring scan tick.
	 */
	public const HOOK = 'woocommerce_subscriptions_engine_dispatch_due_contracts';

	/** Independent owner-event scan. */
	public const EVENT_HOOK = 'woocommerce_subscriptions_engine_dispatch_due_events';

	/** Operation visible while an event callback holds the shared contract lock. */
	public const EVENT_LOCK_OPERATION = 'engine_event_dispatch';

	/**
	 * Whether this instance handles owner events instead of payments.
	 *
	 * @var bool
	 */
	private $events;

	/**
	 * Action Scheduler group shared with the rest of the engine's actions.
	 */
	public const GROUP = 'woocommerce_subscriptions_engine';

	/**
	 * Operation label of the lock the dispatcher takes for a due notification.
	 */
	public const LOCK_OPERATION = 'engine_due_dispatch';

	/**
	 * Scan cadence, in seconds (every 10 minutes).
	 */
	private const INTERVAL_SECONDS = 600;

	/**
	 * Maximum contracts per scheduled batch and default for explicit calls.
	 */
	private const BATCH_SIZE = 50;

	/** Stop taking new locks after this many seconds. */
	private const TICK_SECONDS = 15;

	/**
	 * Logger source tag.
	 */
	private const LOG_SOURCE = 'woocommerce-subscriptions-engine';

	/**
	 * Option holding the next moment the recurring action is re-verified against the Action
	 * Scheduler store, so the common request path skips the store query.
	 */
	private const SCHEDULE_CHECK_OPTION = 'woocommerce_subscriptions_engine_due_dispatch_scheduled_check';

	/**
	 * How long a positive schedule check is trusted before re-verifying, in seconds.
	 */
	private const SCHEDULE_RECHECK_SECONDS = 3600;

	/**
	 * Repository used to scan, lock and read due contracts.
	 *
	 * @var ContractRepository
	 */
	private $contracts;

	/**
	 * Build a dispatcher.
	 *
	 * @param bool $events Dispatch the independent event clock.
	 */
	public function __construct( bool $events = false ) {
		$this->events    = $events;
		$this->contracts = new ContractRepository();
	}

	/**
	 * Register the scan-tick handler. Runs on every boot so Action Scheduler can dispatch a
	 * tick into {@see self::handle_tick()}; the recurring action itself is enqueued by
	 * {@see self::ensure_scheduled()}.
	 */
	public function register_hooks(): void {
		$hook = $this->events ? self::EVENT_HOOK : self::HOOK;
		add_action( $hook, array( $this, 'handle_tick' ) );
		add_action( $hook . '_continue', array( $this, 'continue_tick' ) );
	}

	/**
	 * Enqueue the recurring scan action when an owner has a due handler, or remove it when none does.
	 *
	 * A positive check is cached in an autoloaded option and re-verified once per re-check
	 * window, so most requests skip the Action Scheduler store query. Runs on `wp_loaded`,
	 * once consumers have registered, and again when a due handler registers after that
	 * ({@see ConsumerRegistry::register()}). Without Action Scheduler (for
	 * example from a deactivation hook while WooCommerce is inactive) it does nothing.
	 */
	public static function ensure_scheduled(): void {
		if ( ! self::action_scheduler_available() ) {
			return;
		}

		self::ensure_queue( self::HOOK, self::SCHEDULE_CHECK_OPTION, ConsumerRegistry::get_slugs_with_contract_due_handler() );
		self::ensure_queue( self::EVENT_HOOK, self::SCHEDULE_CHECK_OPTION . '_events', ConsumerRegistry::get_slugs_with_contract_event_handler() );
	}

	/**
	 * Keep each queue's action and cached schedule check independent.
	 *
	 * @param string             $hook Action Scheduler hook.
	 * @param string             $option Cache key for this hook.
	 * @param array<int, string> $owners Registered owners for this queue.
	 */
	private static function ensure_queue( string $hook, string $option, array $owners ): void {
		if ( array() === $owners ) {
			if ( false !== get_option( $option, false ) ) {
				as_unschedule_all_actions( $hook, array(), self::GROUP );
				as_unschedule_all_actions( $hook . '_continue' );
				delete_option( $option );
			}
			return;
		}

		$next_check = get_option( $option, 0 );
		if ( is_numeric( $next_check ) && time() < (int) $next_check ) {
			return;
		}

		if ( false === as_next_scheduled_action( $hook, array(), self::GROUP ) ) {
			// `$unique = true` is a best-effort dedup; the per-contract lock keeps a duplicate
			// recurring action from notifying a contract while another run holds it.
			as_schedule_recurring_action( time() + self::INTERVAL_SECONDS, self::INTERVAL_SECONDS, $hook, array(), self::GROUP, true );
		}

		update_option( $option, time() + self::SCHEDULE_RECHECK_SECONDS, true );
	}

	/**
	 * Whether the Action Scheduler functions the schedule check calls are loaded.
	 */
	private static function action_scheduler_available(): bool {
		return function_exists( 'as_next_scheduled_action' )
			&& function_exists( 'as_schedule_recurring_action' )
			&& function_exists( 'as_unschedule_all_actions' );
	}

	/**
	 * The Action Scheduler entry point, fired once per tick. Argument-less so a stray
	 * `do_action( self::HOOK, ... )` cannot reach the typed parameters of {@see self::run_batch()}.
	 */
	public function handle_tick(): void {
		$this->scheduled_batch();
	}

	/**
	 * Resume the same scan. The original cutoff excludes contracts already
	 * visited even if the handler intentionally left their date unchanged.
	 *
	 * @param int $timestamp UTC start of the recurring tick.
	 */
	public function continue_tick( int $timestamp ): void {
		$this->scheduled_batch( $timestamp );
	}

	/**
	 * Each batch can queue one continuation, independent of the recurring job.
	 * Expire stale work when the next recurring tick can take over.
	 *
	 * @param int|null $timestamp The original scan time, null on the first batch.
	 */
	private function scheduled_batch( ?int $timestamp = null ): void {
		try {
			$now = $this->contracts->get_dispatch_time();
		} catch ( Throwable $error ) {
			wc_get_logger()->error( $error->getMessage(), array( 'source' => self::LOG_SOURCE ) );
			return;
		}
		if ( null !== $timestamp ) {
			$age = $now->getTimestamp() - $timestamp;
			if ( $age < 0 || $age >= self::INTERVAL_SECONDS ) {
				return;
			}
			$now = $now->setTimestamp( $timestamp );
		}
		$this->dispatch( $now, self::BATCH_SIZE, microtime( true ) + self::TICK_SECONDS, null !== $timestamp );
	}

	/**
	 * Notify the owners of up to `$limit` due contracts. Each is locked on the due moment the
	 * scan read (a lost lock is skipped), read, and passed to its handler with `due_at` and the
	 * `lock`, released when the handler returns. A throwing handler keeps its lock until expiry;
	 * failures are logged per contract and never stall the batch.
	 *
	 * @param DateTimeImmutable|null $now   The scan moment; defaults to now (UTC).
	 * @param int                    $limit Maximum due contracts this tick; non-positive is a no-op.
	 * @return int The number of contracts whose handler returned without throwing (a failed
	 *             release afterwards still counts); lost locks, missing contracts or handlers,
	 *             failed locks or reads, and throwing handlers are not counted.
	 */
	public function run_batch( ?DateTimeImmutable $now = null, int $limit = self::BATCH_SIZE ): int {
		return $this->dispatch( $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), $limit, null );
	}

	/**
	 * Notify the owner of each due row while this run has time left.
	 *
	 * @param DateTimeImmutable $now Fixed cutoff in UTC.
	 * @param int               $limit Maximum candidates.
	 * @param float|null        $deadline Wall time at which to stop taking locks.
	 * @param bool              $continuation Whether to exclude locks released since the scan began.
	 */
	private function dispatch( DateTimeImmutable $now, int $limit, ?float $deadline, bool $continuation = false ): int {
		if ( $limit < 1 ) {
			return 0;
		}

		$column = $this->events ? 'next_event_gmt' : 'next_payment_gmt';
		$owners = $this->events ? ConsumerRegistry::get_slugs_with_contract_event_handler() : ConsumerRegistry::get_slugs_with_contract_due_handler();
		if ( array() === $owners ) {
			wc_get_logger()->info(
				'DueDispatcher::run_batch(): no consumer registered a contract due handler - nothing to dispatch.',
				array(
					'source' => self::LOG_SOURCE,
					'queue'  => $column,
				)
			);
			return 0;
		}

		$utc       = new DateTimeZone( 'UTC' );
		$operation = $this->events ? self::EVENT_LOCK_OPERATION : self::LOCK_OPERATION;
		try {
			$due_rows = $this->contracts->find_due( $now, null === $deadline ? $limit : $limit + 1, $owners, $this->events, $continuation );
		} catch ( Throwable $e ) {
			// A failed scan reads like "nothing due" for this tick; the next tick scans again.
			wc_get_logger()->error(
				sprintf( 'DueDispatcher::run_batch(): due-index scan failed - due dispatch may stall until this is fixed. %s', $e->getMessage() ),
				array(
					'source' => self::LOG_SOURCE,
					'queue'  => $column,
				)
			);
			return 0;
		}

		$notified = 0;
		$skipped  = 0;
		$failed   = 0;

		foreach ( $due_rows as $index => $row ) {
			if ( null !== $deadline && ( $index >= $limit || microtime( true ) >= $deadline ) ) {
				// Never chain scans that made no progress, e.g. when every lock failed.
				if ( $notified > 0 ) {
					$hook = $this->events ? self::EVENT_HOOK : self::HOOK;
					// Include the first unprocessed ID in the unique action key. Otherwise
					// Action Scheduler can deduplicate the next page against the running one.
					as_enqueue_async_action( $hook . '_continue', array( $now->getTimestamp(), $row['id'] ), self::GROUP, true );
				}
				break;
			}
			$contract_id = $row['id'];

			try {
				$lock = $this->contracts->acquire_lock( $contract_id, $row['extension_slug'], $operation, array( $column => $row[ $column ] ) );
				if ( null === $lock ) {
					++$skipped;
					continue;
				}
			} catch ( Throwable $e ) {
				++$failed;
				$this->log_failure( $contract_id, 'could not be locked', $e );
				continue;
			}

			try {
				$contract = $this->contracts->find( $contract_id );
			} catch ( Throwable $e ) {
				++$failed;
				$this->log_failure( $contract_id, 'could not be read', $e );
				$this->release( $lock );
				continue;
			}

			$handler = $this->events ? ConsumerRegistry::get_contract_event_handler( $row['extension_slug'] ) : ConsumerRegistry::get_contract_due_handler( $row['extension_slug'] );
			if ( null === $contract || null === $handler ) {
				$this->release( $lock );
				++$skipped;
				continue;
			}

			try {
				$handler(
					ContractView::from_contract( $contract, true ),
					array(
						'due_at' => new DateTimeImmutable( $row[ $column ], $utc ),
						'lock'   => $lock,
					)
				);
			} catch ( Throwable $e ) {
				// The lock is kept until it expires: the contract stays closed while its state is unknown.
				++$failed;
				$this->log_failure( $contract_id, 'threw in its due handler', $e );
				continue;
			}

			++$notified;
			$this->release( $lock );
		}

		if ( array() !== $due_rows ) {
			wc_get_logger()->debug(
				sprintf( 'DueDispatcher::run_batch(): %d due contract(s) - %d notified, %d skipped, %d failed.', $notified + $skipped + $failed, $notified, $skipped, $failed ),
				array(
					'source' => self::LOG_SOURCE,
					'queue'  => $column,
				)
			);
		}

		return $notified;
	}

	/**
	 * Release a dispatch lock in its own try block: a failed release is logged and the lock
	 * expires on its own, without failing the notification or the batch.
	 *
	 * @param ContractLock $lock The dispatch lock.
	 */
	private function release( ContractLock $lock ): void {
		try {
			$this->contracts->release_lock( $lock );
		} catch ( Throwable $e ) {
			wc_get_logger()->warning(
				sprintf( 'DueDispatcher::run_batch(): failed to release the due lock on contract %d; it expires on its own. %s', $lock->get_contract_id(), $e->getMessage() ),
				array(
					'source'      => self::LOG_SOURCE,
					'queue'       => $this->events ? 'next_event_gmt' : 'next_payment_gmt',
					'contract_id' => $lock->get_contract_id(),
					'stage'       => 'release',
				)
			);
		}
	}

	/**
	 * Log a contract that failed this tick.
	 *
	 * @param int       $contract_id Contract id.
	 * @param string    $what        What went wrong, e.g. "could not be read".
	 * @param Throwable $e           The failure.
	 */
	private function log_failure( int $contract_id, string $what, Throwable $e ): void {
		wc_get_logger()->error(
			sprintf( 'DueDispatcher::run_batch(): contract %d %s: %s', $contract_id, $what, $e->getMessage() ),
			array(
				'source'      => self::LOG_SOURCE,
				'queue'       => $this->events ? 'next_event_gmt' : 'next_payment_gmt',
				'contract_id' => $contract_id,
			)
		);
	}
}
