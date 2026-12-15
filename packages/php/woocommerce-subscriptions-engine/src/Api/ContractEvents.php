<?php
/**
 * Recalculate contract dates without dispatching the events themselves.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Api
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Api;

use Automattic\WooCommerce\SubscriptionsEngine\Integration\Dispatch\DueDispatcher;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership\ConsumerRegistry;
use Throwable;

defined( 'ABSPATH' ) || exit;

/** Scheduling support for extensions that supply a contract_event_date callback. */
final class ContractEvents {
	public const REFRESH_HOOK = 'woocommerce_subscriptions_engine_refresh_events';
	private const PAGE_SIZE   = 50;
	private const PROGRESS    = 'woocommerce_subscriptions_engine_refresh_';

	/**
	 * Apply the owner's date under its current lock. A failed recalculation must
	 * never mask the outcome of an operation such as payment settlement.
	 *
	 * @param string       $owner Registered extension.
	 * @param ContractLock $lock Current contract lock.
	 * @return bool Whether recalculation succeeded or the contract no longer belongs to the owner.
	 */
	public static function refresh( string $owner, ContractLock $lock ): bool {
		$calculate = ConsumerRegistry::get_contract_event_date( $owner );
		if ( ! $calculate ) {
			return true;
		}
		$id = $lock->get_contract_id();
		try {
			$contract = Contracts::get( $id );
			if ( ! $contract || $contract->get_extension_slug() !== $owner ) {
				return true;
			}
			$next = $calculate( $contract );
			if ( $next !== $contract->get_next_event_gmt() ) {
				Contracts::update(
					$id,
					array(
						'extension_slug' => $owner,
						'next_event_gmt' => $next,
					),
					$lock
				);
			}
			return true;
		} catch ( Throwable $error ) {
			wc_get_logger()->error(
				$error->getMessage(),
				array(
					'source'      => 'woocommerce-subscriptions-engine',
					'contract_id' => $id,
				)
			);
			return false;
		}
	}

	/**
	 * Invalidate outstanding pages when the owner changes its rules. The
	 * recurring event tick can pick up an interrupted pass at its last cursor.
	 *
	 * @param string $owner Registered extension.
	 */
	public static function request_refresh( string $owner ): void {
		if ( ConsumerRegistry::get_contract_event_date( $owner ) ) {
			update_option( self::PROGRESS . $owner, array( wp_generate_uuid4(), 0 ), false );
			add_action( 'shutdown', array( self::class, 'resume' ) );
		}
	}

	/**
	 * Enqueue only the current page of each requested refresh.
	 *
	 * @internal
	 */
	public static function resume(): void {
		foreach ( ConsumerRegistry::get_slugs_with_contract_event_handler() as $owner ) {
			$page = get_option( self::PROGRESS . $owner );
			if ( $page && ConsumerRegistry::get_contract_event_date( $owner ) ) {
				as_enqueue_async_action( self::REFRESH_HOOK, array( $owner, $page[0], $page[1] ), DueDispatcher::GROUP, true );
			}
		}
	}

	/**
	 * Recalculate one page. A busy contract or interrupted pass resumes
	 * from the last successful ID on the next recurring event tick.
	 *
	 * @internal Action Scheduler callback.
	 * @param string $owner Registered extension.
	 * @param string $revision Settings revision.
	 * @param int    $cursor Last ID processed.
	 */
	public static function process_refresh( string $owner, string $revision, int $cursor ): void {
		$page = array( $revision, $cursor );
		$key  = self::PROGRESS . $owner;
		if ( get_option( $key ) !== $page || ! ConsumerRegistry::get_contract_event_date( $owner ) ) {
			return;
		}
		$rows = Contracts::list(
			array(
				'extension_slug' => $owner,
				'after_id'       => $cursor,
				'order'          => 'ASC',
				'limit'          => self::PAGE_SIZE,
			)
		);
		foreach ( $rows as $row ) {
			$lock = Contracts::lock( $row->get_id(), $owner, 'schedule-events' );
			try {
				if ( ! $lock || ! self::refresh( $owner, $lock ) ) {
					if ( get_option( $key ) === $page ) {
						update_option( $key, array( $revision, $cursor ), false );
					}
					return;
				}
				$cursor = $row->get_id();
			} finally {
				if ( $lock ) {
					$lock->release();
				}
			}
		}
		if ( get_option( $key ) !== $page ) {
			return;
		}
		if ( count( $rows ) === self::PAGE_SIZE ) {
			update_option( $key, array( $revision, $cursor ), false );
			self::resume();
		} else {
			delete_option( $key );
			// A longer notice period can make existing events due immediately.
			// Start after the last lock timestamp so continuations include every refreshed row.
			as_schedule_single_action( time() + 1, DueDispatcher::EVENT_HOOK, array( 'refresh' ), DueDispatcher::GROUP, true );
		}
	}
}
