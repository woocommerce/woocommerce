<?php
/**
 * Contracts - the engine's public contract facade (reads and writes).
 *
 * Extensions create and progressively build contracts from explicit argument arrays: the
 * engine records the facts it is given and decides nothing about them. Reads work across
 * extensions and return read-only views ({@see ContractView}, {@see CycleView},
 * {@see HistoryEntryView}, {@see SnapshotView}). Every write names the expected owner
 * (`extension_slug`), the contract's owning extension, also when acting for that extension; a
 * contract of another extension reads as missing to it. This guards against writing another
 * extension's contract by mistake; it is not authorization (that is the caller's concern). No
 * transactions, no cache, no hooks.
 *
 * One lock per contract ({@see self::lock()}): every write runs under a lock, the caller's or,
 * for an update or meta write made without one, an internal one the engine takes for that call.
 * Every contract write is owner-scoped where its lock is taken. Cycle writes, snapshot writes
 * and the history delete require the caller's lock. A write is refused with
 * {@see ContractLockedException} while another operation holds the lock. One exception: a
 * history entry ({@see self::add_history_entry()}) is fenced by the caller's lock when one is
 * passed, and is otherwise a plain owner-scoped insert that no held lock refuses.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Api
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Api;

use InvalidArgumentException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\HistoryEntryView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Contract;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Cycle;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\HistoryEntry;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Snapshot;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ArgumentValidator;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\InvalidInputException;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ValidationErrorCode;
use Automattic\WooCommerce\SubscriptionsEngine\Core\ValueObject\PaymentInstrumentRef;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\ContractRepository;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\DuplicateCycleException;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Support\ArgumentFilter;

defined( 'ABSPATH' ) || exit;

/**
 * Public contract facade: reads and writes.
 *
 * Final and static-only: a stateless entry point, not an extension seam.
 *
 * @phpstan-type ContractFields array{customer_id?: int|null, currency?: string|null, selling_plan_id?: int|null, plan_snapshot_id?: int|null, origin_order_id?: int|null, status?: string, payment_method?: string|null, payment_method_title?: string|null, payment_token_id?: int|null, start_gmt?: string|null, next_payment_gmt?: string|null, next_event_gmt?: string|null, last_payment_gmt?: string|null, last_attempt_gmt?: string|null, trial_end_gmt?: string|null, end_gmt?: string|null, schedule_source?: string, billing_total?: string, discount_total?: string, shipping_total?: string, tax_total?: string, items?: array<int, array<string, mixed>>, addresses?: array<string, array<string, mixed>>}
 */
final class Contracts {

	/**
	 * Keys accepted by both {@see self::create()} and {@see self::update()}, as a key map. The
	 * `extension_slug` sets the owning extension on create and scopes the write on update; it is
	 * never written on update. The other keys are the contract fields.
	 *
	 * @var array<string, true>
	 */
	private const CONTRACT_KEYS = array(
		'extension_slug'       => true,
		'customer_id'          => true,
		'currency'             => true,
		'selling_plan_id'      => true,
		'origin_order_id'      => true,
		'status'               => true,
		'payment_method'       => true,
		'payment_method_title' => true,
		'payment_token_id'     => true,
		'start_gmt'            => true,
		'next_payment_gmt'     => true,
		'next_event_gmt'       => true,
		'last_payment_gmt'     => true,
		'last_attempt_gmt'     => true,
		'trial_end_gmt'        => true,
		'end_gmt'              => true,
		'schedule_source'      => true,
		'billing_total'        => true,
		'discount_total'       => true,
		'shipping_total'       => true,
		'tax_total'            => true,
		'items'                => true,
		'addresses'            => true,
	);

	/**
	 * Keys accepted by {@see self::create()}: the shared keys plus the create-only `creation_key`.
	 *
	 * @var array<string, true>
	 */
	private const CREATE_KEYS = array(
		'creation_key' => true,
	) + self::CONTRACT_KEYS;

	/**
	 * Keys accepted by {@see self::update()}: the shared keys plus the update-only
	 * `plan_snapshot_id` (a snapshot needs the contract's id first).
	 *
	 * @var array<string, true>
	 */
	private const UPDATE_KEYS = array(
		'plan_snapshot_id' => true,
	) + self::CONTRACT_KEYS;

	/**
	 * Option keys accepted by {@see self::create()}.
	 *
	 * @var array<string, true>
	 */
	private const CREATE_OPTION_KEYS = array(
		'operation' => true,
	);

	/**
	 * Lock operation label of a new contract when the caller names none.
	 */
	private const CREATE_OPERATION = 'create';

	/**
	 * Keys accepted by {@see self::add_cycle()}, as a key map: the `extension_slug` that scopes the
	 * write (not a cycle field) and the cycle fields.
	 *
	 * @var array<string, true>
	 */
	private const CYCLE_KEYS = array(
		'extension_slug'    => true,
		'status'            => true,
		'kind'              => true,
		'sequence_no'       => true,
		'count'             => true,
		'starts_at_gmt'     => true,
		'ends_at_gmt'       => true,
		'expected_total'    => true,
		'currency'          => true,
		'order_id'          => true,
		'plan_snapshot_id'  => true,
		'items_snapshot_id' => true,
	);

	/**
	 * Keys accepted by {@see self::transition_cycle()}, as a key map: the `extension_slug` that
	 * scopes the write and the transition fields.
	 *
	 * @var array<string, true>
	 */
	private const TRANSITION_KEYS = array(
		'extension_slug'    => true,
		'from_status'       => true,
		'to_status'         => true,
		'order_id'          => true,
		'reason'            => true,
		'items_snapshot_id' => true,
		'expected_total'    => true,
		'starts_at_gmt'     => true,
		'ends_at_gmt'       => true,
	);

	/**
	 * Keys accepted by {@see self::add_history_entry()}, as a key map: the `extension_slug` that
	 * scopes the write (not an entry field) and the entry fields.
	 *
	 * @var array<string, true>
	 */
	private const HISTORY_ENTRY_KEYS = array(
		'extension_slug' => true,
		'type'           => true,
		'cycle_id'       => true,
		'payload'        => true,
		'creation_key'   => true,
	);

	/**
	 * Keys accepted by {@see self::get_history()}, as a key map.
	 *
	 * @var array<string, true>
	 */
	private const HISTORY_READ_KEYS = array(
		'limit'  => true,
		'offset' => true,
	);

	/**
	 * Keys accepted by {@see self::delete_history()}, as a key map.
	 *
	 * @var array<string, true>
	 */
	private const HISTORY_DELETE_KEYS = array(
		'extension_slug' => true,
	);

	/**
	 * Keys accepted by {@see self::add_snapshot()}, as a key map: the `extension_slug` that scopes
	 * the write (not a snapshot field) and the snapshot fields.
	 *
	 * @var array<string, true>
	 */
	private const SNAPSHOT_KEYS = array(
		'extension_slug' => true,
		'type'           => true,
		'payload'        => true,
		'schema_version' => true,
		'parent_id'      => true,
	);

	/**
	 * Keys accepted by {@see self::get_snapshots()}, as a key map.
	 *
	 * @var array<string, true>
	 */
	private const SNAPSHOT_READ_KEYS = array(
		'type'  => true,
		'limit' => true,
	);

	/**
	 * Keys accepted by {@see self::list_for_customer()}, as a key map.
	 *
	 * @var array<string, true>
	 */
	private const LIST_FOR_CUSTOMER_KEYS = array(
		'status'         => true,
		'extension_slug' => true,
	);

	/**
	 * Keys accepted by {@see self::list_for_address_email()}, as a key map.
	 *
	 * @var array<string, true>
	 */
	private const LIST_FOR_ADDRESS_EMAIL_KEYS = array(
		'extension_slug' => true,
	);

	/**
	 * Width of the stored address email column, the longest email {@see self::list_for_address_email()} can match.
	 * Keep in step with `email VARCHAR(320)` of the contract addresses table in `SchemaInstaller`.
	 */
	private const ADDRESS_EMAIL_MAX_LENGTH = 320;

	/**
	 * Take the contract's lock for `$operation`, for the synchronous section of this request.
	 * Pass the lock to every write of the operation and release it when done; an unreleased
	 * lock expires after {@see ContractLock::TTL_SECONDS}. An expired lock is taken over. A lock
	 * gives no fresh read snapshot: inside the caller's own transaction, read after taking it.
	 * Only a contract of `$extension_slug` is locked: one of another extension reads as missing.
	 *
	 * @param int    $contract_id    Contract id.
	 * @param string $extension_slug The expected owner (the contract's owning extension).
	 * @param string $operation      Operation label (1-64 of `[a-z0-9_-]`), shown to callers that conflict.
	 * @return ContractLock|null The held lock; null when another operation holds it or no contract of that extension has the id.
	 * @throws ValidationException If `$extension_slug` is not a valid extension slug (1-64 of `[a-z0-9_-]`).
	 * @throws InvalidArgumentException If the label is invalid: refused after the slug, alone.
	 */
	public static function lock( int $contract_id, string $extension_slug, string $operation ): ?ContractLock {
		self::assert_scope( $extension_slug );

		return ( new ContractRepository() )->acquire_lock( $contract_id, $extension_slug, $operation );
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Create a contract locked from birth: finish building it (cycles, status) with the returned
	 * lock, then release it. A `creation_key` (1-100 characters, trimmed) makes the create
	 * idempotent per extension, also inside a caller's transaction (there is no lock to take
	 * first, so a taken key is recognised by its error number, not a read). Without a key every
	 * call creates a contract. Unknown keys and options get `_doing_it_wrong()` and are ignored.
	 *
	 * @param array<string, mixed> $args    `extension_slug` (required, the owner), `status` (default
	 *                                      `draft`), `creation_key`, and any of {@see self::CONTRACT_KEYS}.
	 *                                      Dates take a `DateTimeInterface` or GMT `Y-m-d H:i:s`;
	 *                                      money needs a currency. `schedule_source` other than
	 *                                      `subscriptions_engine` (the default) is never dispatched.
	 * @param array<string, mixed> $options `operation`: the lock's label (1-64 of `[a-z0-9_-]`, default `create`).
	 * @return array{contract: ContractView, lock: ContractLock}|null The contract as written (no re-read) and its
	 *                                                                lock; null when `creation_key` is taken.
	 * @throws ValidationException If `extension_slug` is missing, a value is invalid or the operation label is not a
	 *                             string, with every invalid value reported.
	 * @throws InvalidArgumentException If the operation label is not 1-64 of `[a-z0-9_-]`: the lock refuses it, alone.
	 */
	public static function create( array $args, array $options = array() ): ?array {
		$filtered_options = ArgumentFilter::filter_known_keys( __METHOD__, $options, self::CREATE_OPTION_KEYS, 'option' );
		$filtered_args    = ArgumentFilter::filter_known_keys( __METHOD__, $args, self::CREATE_KEYS );

		$validator      = new ArgumentValidator();
		$operation      = $validator->get_string( 'operation', $filtered_options['operation'] ?? self::CREATE_OPERATION );
		$extension_slug = $validator->get_nullable_string( 'extension_slug', $filtered_args['extension_slug'] ?? null );
		if ( null !== $extension_slug && '' !== $extension_slug ) {
			$validator->get_extension_slug( 'extension_slug', $extension_slug );
		}
		$creation_key = $validator->get_nullable_string( 'creation_key', $filtered_args['creation_key'] ?? null );
		$fields       = self::get_contract_fields( $validator, $filtered_args );
		try {
			$validator->throw_errors();
			$contract = Contract::create(
				array(
					'extension_slug' => $extension_slug,
					'creation_key'   => $creation_key,
				) + $fields
			);
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		$lock = ( new ContractRepository() )->insert( $contract, (string) $operation );
		if ( null === $lock ) {
			return null;
		}

		return array(
			'contract' => ContractView::from_contract( $contract, true ),
			'lock'     => $lock,
		);
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Write the given fields to an existing contract of the given extension.
	 *
	 * Takes the keys of {@see self::create()} other than `creation_key`, plus `plan_snapshot_id`. Only
	 * the present keys are written: `items` and `addresses` replace the whole set, and `null` clears a
	 * nullable field (a money field to 0). Unknown keys get a `_doing_it_wrong()` notice. Arguments are
	 * checked first, so invalid ones throw even for a missing contract.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $args        `extension_slug` (required) scopes the write to that extension
	 *                                          and is never written: another extension's contract reads as
	 *                                          missing. `plan_snapshot_id` links one of the contract's plan
	 *                                          snapshots ({@see self::add_snapshot()}), null none; the one
	 *                                          linked before stays stored.
	 * @param ContractLock|null    $lock        The caller's lock on this contract, or null for an internal one.
	 * @return ContractView|null The row as read before the write plus the written fields; null
	 *                           when no contract of that extension has the id (also when it is
	 *                           deleted before the write).
	 * @throws ValidationException If `extension_slug` is missing or a value is invalid, with every invalid value reported.
	 * @throws InvalidArgumentException If the lock is for another contract or another extension, or `plan_snapshot_id`
	 *                                  is not a plan snapshot of this contract (nothing is written).
	 * @throws ContractLockedException If another operation holds the lock, or `$lock` was lost.
	 * @throws \RuntimeException If the contract read fails.
	 */
	public static function update( int $contract_id, array $args, ?ContractLock $lock = null ): ?ContractView {
		$filtered_args = ArgumentFilter::filter_known_keys( __METHOD__, $args, self::UPDATE_KEYS );

		$validator      = new ArgumentValidator();
		$extension_slug = (string) $validator->get_extension_slug( 'extension_slug', $filtered_args['extension_slug'] ?? null );
		$changes        = self::get_contract_fields( $validator, $filtered_args );
		try {
			$validator->throw_errors();
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		if ( null !== $lock ) {
			ContractRepository::assert_lock_for( $lock, $contract_id );
			ContractRepository::assert_lock_owner( $lock, $extension_slug );
		}

		$repository = new ContractRepository();

		if ( array() === $changes ) {
			$contract = $repository->find( $contract_id );
			if ( null === $contract || $extension_slug !== $contract->get_extension_slug() ) {
				return null;
			}

			return ContractView::from_contract( $contract, true );
		}

		if ( null !== $lock ) {
			$contract = self::update_contract( $repository, $contract_id, $changes, $lock );
			return null === $contract ? null : ContractView::from_contract( $contract, true );
		}

		// The internal lock covers the read the write is validated against, not only the write.
		$internal_lock = $repository->acquire_internal_lock( $contract_id, $extension_slug );
		if ( null === $internal_lock ) {
			return null;
		}
		try {
			$contract = self::update_contract( $repository, $contract_id, $changes, $internal_lock );
		} finally {
			$repository->release_internal_lock( $internal_lock );
		}
		if ( null === $contract ) {
			return null;
		}

		// The view reports no lock: the one read with the row was the internal lock, now released.
		$contract->clear_lock_state();

		return ContractView::from_contract( $contract, true );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Read the contract, apply the checked fields, and write them behind {@see self::update()}.
	 *
	 * @param ContractRepository   $repository  Repository.
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $changes     Normalized fields from {@see self::get_contract_fields()}.
	 * @phpstan-param ContractFields $changes
	 * @param ContractLock         $lock        The held lock.
	 * @return Contract|null The contract with the written fields; null when it does not exist.
	 * @throws ValidationException If a value breaks an entity invariant.
	 */
	private static function update_contract( ContractRepository $repository, int $contract_id, array $changes, ContractLock $lock ): ?Contract {
		$contract = $repository->find( $contract_id );
		if ( null === $contract ) {
			return null;
		}

		try {
			self::apply( $contract, $changes );
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		$updated = $repository->update_fields( $contract, array_keys( $changes ), $lock );
		if ( ! $updated ) {
			return null;
		}

		return $contract;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Append a cycle to a contract's chain `(contract_id, kind)`, append-if-absent on the chain's
	 * unique positions: a taken position or count is a lost race and returns null. A storage
	 * failure throws a `RuntimeException` and writes nothing. The lock is the contract's
	 * existence check: the engine deletes a contract only to discard a failed create, before its
	 * lock is handed out. `extension_slug` names the expected owner, which must be the lock's;
	 * it is not a cycle field. Unknown keys raise a `_doing_it_wrong()` notice.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $args        `extension_slug` (required, the expected owner) and the
	 *                                          cycle fields: `starts_at_gmt`, `ends_at_gmt` and
	 *                                          `currency` (required); `status` (registered, default
	 *                                          `pending`); `kind` (default `billing`); `sequence_no`
	 *                                          (null: the head's plus one); `count` (null: not
	 *                                          counted; unique in the chain); `expected_total`
	 *                                          (default 0); `order_id`; `plan_snapshot_id` and
	 *                                          `items_snapshot_id` (the contract's snapshots of that
	 *                                          type to link, from {@see self::add_snapshot()}).
	 * @param ContractLock         $lock        The caller's lock on this contract, from {@see self::lock()},
	 *                                          {@see self::create()} or the due handler's context.
	 * @return CycleView|null The appended cycle, or null when the position or count is already taken.
	 * @throws ValidationException If a required key is missing or a value is invalid, with every
	 *                             invalid value reported (ill-typed arguments before the cycle is built).
	 * @throws InvalidArgumentException If the lock is for another contract or another extension, or a linked snapshot is
	 *                                  not one of this contract's of that type, also when the position is taken.
	 * @throws ContractLockedException If `$lock` was lost.
	 */
	public static function add_cycle( int $contract_id, array $args, ContractLock $lock ): ?CycleView {
		$filtered_args = ArgumentFilter::filter_known_keys( __METHOD__, $args, self::CYCLE_KEYS );

		$validator      = new ArgumentValidator();
		$extension_slug = (string) $validator->get_extension_slug( 'extension_slug', $filtered_args['extension_slug'] ?? null );
		$cycle_args     = array(
			'contract_id'       => $contract_id,
			'kind'              => $filtered_args['kind'] ?? null,
			'sequence_no'       => $validator->get_nullable_id( 'sequence_no', $filtered_args['sequence_no'] ?? null ),
			'count'             => $validator->get_nullable_id( 'count', $filtered_args['count'] ?? null ),
			'status'            => $filtered_args['status'] ?? null,
			'starts_at_gmt'     => $validator->get_nullable_date( 'starts_at_gmt', $filtered_args['starts_at_gmt'] ?? null ),
			'ends_at_gmt'       => $validator->get_nullable_date( 'ends_at_gmt', $filtered_args['ends_at_gmt'] ?? null ),
			'expected_total'    => $validator->get_money( 'expected_total', $filtered_args['expected_total'] ?? null ),
			'currency'          => $validator->get_currency( $filtered_args['currency'] ?? null ),
			'order_id'          => $validator->get_nullable_id( 'order_id', $filtered_args['order_id'] ?? null ),
			'plan_snapshot_id'  => $validator->get_nullable_id( 'plan_snapshot_id', $filtered_args['plan_snapshot_id'] ?? null ),
			'items_snapshot_id' => $validator->get_nullable_id( 'items_snapshot_id', $filtered_args['items_snapshot_id'] ?? null ),
		);
		try {
			$validator->throw_errors();
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		ContractRepository::assert_lock_owner( $lock, $extension_slug );

		try {
			$cycle = Cycle::create( $cycle_args );
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		try {
			( new ContractRepository() )->append_cycle( $cycle, $lock );
		} catch ( DuplicateCycleException $e ) {
			return null;
		}

		return CycleView::from_cycle( $cycle );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Move a cycle between statuses as a compare-and-set: of concurrent callers that read
	 * `from_status`, exactly one gets true. A same-status call returns true once the cycle
	 * carries the status and the values. `extension_slug` names the expected owner, which must be
	 * the lock's; the cycle's contract is matched to the lock in the write itself, so no cycle is
	 * read first. Unknown keys raise a `_doing_it_wrong()` notice.
	 *
	 * @param int                  $cycle_id Cycle id.
	 * @param array<string, mixed> $args     `extension_slug` (required, the expected owner),
	 *                                       `from_status` (required, the status the caller read),
	 *                                       `to_status` (required, registered), and, written in the
	 *                                       same statement when present: `order_id` (?int), `reason`
	 *                                       (?string) and `items_snapshot_id` (?int, an items snapshot
	 *                                       of the contract), which null clears, and `expected_total`
	 *                                       (money, null is 0). A new period can be recorded by supplying
	 *                                       both starts_at_gmt and ends_at_gmt together.
	 * @param ContractLock         $lock     The caller's lock on the cycle's contract, from {@see self::lock()},
	 *                                       {@see self::create()} or the due handler's context.
	 * @return bool True when this call made the transition, or for a same-status call when the
	 *              cycle carries the status and the values.
	 * @throws ValidationException If a required key is missing, `to_status` is unregistered, or a value is
	 *                             invalid, with every invalid value reported.
	 * @throws InvalidArgumentException If the cycle does not exist, it belongs to another contract than the lock, the
	 *                                  lock is for another extension, or `items_snapshot_id` is not an items
	 *                                  snapshot of the contract (never reported as a lost race).
	 * @throws ContractLockedException If `$lock` was lost.
	 */
	public static function transition_cycle( int $cycle_id, array $args, ContractLock $lock ): bool {
		$filtered_args = ArgumentFilter::filter_known_keys( __METHOD__, $args, self::TRANSITION_KEYS );

		$validator      = new ArgumentValidator();
		$extension_slug = (string) $validator->get_extension_slug( 'extension_slug', $filtered_args['extension_slug'] ?? null );
		$from_status    = $validator->get_non_empty_string( 'from_status', $filtered_args['from_status'] ?? null );
		$to_status      = $validator->get_non_empty_string( 'to_status', $filtered_args['to_status'] ?? null );
		$changes        = array();
		if ( array_key_exists( 'order_id', $filtered_args ) ) {
			$changes['order_id'] = $validator->get_nullable_id( 'order_id', $filtered_args['order_id'] );
		}
		if ( array_key_exists( 'reason', $filtered_args ) ) {
			$changes['reason'] = $validator->get_nullable_string( 'reason', $filtered_args['reason'] );
		}
		if ( array_key_exists( 'items_snapshot_id', $filtered_args ) ) {
			$changes['items_snapshot_id'] = $validator->get_nullable_id( 'items_snapshot_id', $filtered_args['items_snapshot_id'] );
		}
		if ( array_key_exists( 'expected_total', $filtered_args ) ) {
			$changes['expected_total'] = $validator->get_money( 'expected_total', $filtered_args['expected_total'] );
		}

		if ( array_key_exists( 'starts_at_gmt', $filtered_args ) || array_key_exists( 'ends_at_gmt', $filtered_args ) ) {
			$start = $validator->get_nullable_date( 'starts_at_gmt', $filtered_args['starts_at_gmt'] ?? null );
			$end   = $validator->get_nullable_date( 'ends_at_gmt', $filtered_args['ends_at_gmt'] ?? null );
			if ( null === $start || null === $end || $end <= $start ) {
				$validator->add( new InvalidInputException( ValidationErrorCode::INVALID_VALUE, 'ends_at_gmt', 'Provide a cycle start and a later cycle end.' ) );
			}
			$changes['starts_at_gmt'] = $start;
			$changes['ends_at_gmt']   = $end;
		}

		try {
			$validator->throw_errors();
			ContractRepository::assert_lock_owner( $lock, $extension_slug );

			return ( new ContractRepository() )->transition_cycle( $cycle_id, (string) $from_status, (string) $to_status, $changes, $lock );
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * The cycles linked to an order, newest first, across contracts and chain kinds (one
	 * order may serve several cycles).
	 *
	 * @param int $order_id Order id.
	 * @return array<int, CycleView>
	 * @throws \RuntimeException If the read fails.
	 */
	public static function find_cycles_by_order( int $order_id ): array {
		return self::cycle_views( ( new ContractRepository() )->find_cycles_by_order_id( $order_id ) );
	}

	/**
	 * Add a meta value to a contract of the given extension, like `add_post_meta()`. A key may
	 * hold several values. A contract of another extension reads as missing.
	 *
	 * @param int               $contract_id    Contract id.
	 * @param string            $extension_slug The expected owner (the contract's owning extension).
	 * @param string            $key            Meta key.
	 * @param mixed             $value          Meta value; serialized when not scalar.
	 * @param bool              $unique         When true, add nothing if the key already exists.
	 * @param ContractLock|null $lock           The caller's lock on this contract, or null for an internal one.
	 * @return int|null The meta row id; null when `$unique` and the key exists.
	 * @throws ValidationException If `$extension_slug` is not a valid extension slug or `$key` is empty, with both reported.
	 * @throws InvalidArgumentException If no contract of that extension has the id, or the lock is for another contract or extension.
	 * @throws ContractLockedException If another operation holds the lock, or `$lock` was lost.
	 * @throws \RuntimeException If the key is longer than the meta_key column (255 characters).
	 */
	public static function add_meta( int $contract_id, string $extension_slug, string $key, $value, bool $unique = false, ?ContractLock $lock = null ): ?int {
		self::assert_scope( $extension_slug, $key );

		return ( new ContractRepository() )->add_meta( $contract_id, $extension_slug, $key, $value, $unique, $lock );
	}

	/**
	 * Update the meta values for `$key` of a contract of the given extension, like
	 * `update_post_meta()`: adds the key when absent, else rewrites every value, or only the
	 * values equal to `$prev_value`. A contract of another extension reads as missing.
	 *
	 * @param int               $contract_id    Contract id.
	 * @param string            $extension_slug The expected owner (the contract's owning extension).
	 * @param string            $key            Meta key.
	 * @param mixed             $value          New value; serialized when not scalar.
	 * @param mixed             $prev_value     Only update values equal to this; null updates all. Any other
	 *                                          value ('' and false included) matches literally.
	 * @param ContractLock|null $lock           The caller's lock on this contract, or null for an internal one.
	 * @return bool True when a value was added or changed; false when nothing changed.
	 * @throws ValidationException If `$extension_slug` is not a valid extension slug or `$key` is empty, with both reported.
	 * @throws InvalidArgumentException If no contract of that extension has the id, or the lock is for another contract or extension.
	 * @throws ContractLockedException If another operation holds the lock, or `$lock` was lost.
	 * @throws \RuntimeException If the key is longer than the meta_key column (255 characters).
	 */
	public static function update_meta( int $contract_id, string $extension_slug, string $key, $value, $prev_value = null, ?ContractLock $lock = null ): bool {
		self::assert_scope( $extension_slug, $key );

		return ( new ContractRepository() )->update_meta( $contract_id, $extension_slug, $key, $value, $prev_value, $lock );
	}

	/**
	 * Delete the meta values for `$key` of a contract of the given extension, like
	 * `delete_post_meta()`. Unlike `delete_post_meta()`, the owner comes second: an old-shape
	 * call `delete_meta( $id, $key, $value )` reads as owner `$key`, key `$value`, and is not safe.
	 *
	 * @param int               $contract_id    Contract id.
	 * @param string            $extension_slug The expected owner (the contract's owning extension).
	 * @param string            $key            Meta key.
	 * @param mixed             $value          Only delete values equal to this; null deletes every value for the key.
	 *                                          Any other value ('' and false included) matches literally.
	 * @param ContractLock|null $lock           The caller's lock on this contract, or null for an internal one.
	 * @return bool True when at least one value was deleted; false also when no contract of that extension has the id.
	 * @throws ValidationException If `$extension_slug` is not a valid extension slug or `$key` is empty, with both reported.
	 * @throws InvalidArgumentException If the lock is for another contract or extension.
	 * @throws ContractLockedException If another operation holds the lock, or `$lock` was lost.
	 */
	public static function delete_meta( int $contract_id, string $extension_slug, string $key, $value = null, ?ContractLock $lock = null ): bool {
		self::assert_scope( $extension_slug, $key );

		return ( new ContractRepository() )->delete_meta( $contract_id, $extension_slug, $key, $value, $lock );
	}

	/**
	 * Read contract meta (WordPress `get_post_meta()` semantics), oldest value first.
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $key         Meta key; empty for every key.
	 * @param bool   $single      With a key: return the first value only.
	 * @return mixed Empty key: values grouped by key. Key + `$single`: the first value, or ''
	 *               when absent. Key only: the list of values (`[]` when absent).
	 * @throws \RuntimeException If the read fails.
	 */
	public static function get_meta( int $contract_id, string $key = '', bool $single = false ) {
		return ( new ContractRepository() )->get_meta( $contract_id, $key, $single );
	}

	/** Read the oldest value of a single key for each contract ID, in one read. */
	public static function get_meta_for_contracts( array $ids, string $key ): array {
		return ( new ContractRepository() )->get_meta_for_contracts( $ids, $key );
	}

	/**
	 * Fetch a contract by id, with its items, addresses and linked plan snapshot.
	 *
	 * @param int $contract_id Contract id.
	 * @return ContractView|null The contract, or null when none exists.
	 * @throws \RuntimeException If the read fails.
	 */
	public static function get( int $contract_id ): ?ContractView {
		return self::view( ( new ContractRepository() )->find( $contract_id ), true );
	}

	/**
	 * The contracts created from an origin order, oldest first (children not loaded).
	 *
	 * @param int $order_id Origin order id.
	 * @return array<int, ContractView>
	 * @throws \RuntimeException If the read fails.
	 */
	public static function find_by_origin_order( int $order_id ): array {
		return self::views( ( new ContractRepository() )->find_by_origin_order( $order_id ) );
	}

	/**
	 * List contracts for an admin list screen - newest first by default, or
	 * filtered / sorted / paged / searched via a WooCommerce-style args array (cf.
	 * `wc_get_orders()`). The status + search filter matches {@see self::count()}, so a page
	 * and its total describe the same set.
	 *
	 * @param array<string, mixed> $args {
	 *     Optional. Query args.
	 *
	 *     @type string $extension_slug Restrict the result to one owner.
	 *     @type int    $after_id Only IDs above this cursor, for ascending scans.
	 *     @type int    $limit   Maximum contracts to return. Default 20.
	 *     @type int    $offset  Contracts to skip (for paging). Default 0.
	 *     @type string $status  Filter to one status ({@see \Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus}); ignored when empty or invalid.
	 *     @type string $orderby One of id, next_payment, total, start; default id.
	 *     @type string $order   ASC or DESC (case-insensitive); default DESC.
	 *     @type string $search  Numeric term matches contract id or origin order id; text term matches the owning customer.
	 * }
	 * @return array<int, ContractView> Contracts in the requested order (children not loaded).
	 * @throws \RuntimeException If the read fails.
	 */
	public static function list( array $args = array() ): array {
		return self::views( ( new ContractRepository() )->query( $args ) );
	}

	/**
	 * The contract count per status - the read behind an admin list's status views bar.
	 * Keyed by every {@see \Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus} value (absent statuses are 0); the `All` total
	 * is the caller's `array_sum()`. Independent of any search or paging.
	 *
	 * @return array<string, int> Status => count, every known status present.
	 * @throws \RuntimeException If the read fails.
	 */
	public static function count_by_status(): array {
		return ( new ContractRepository() )->count_by_status();
	}

	/**
	 * The number of contracts matching a list filter - the total behind a list view's
	 * pagination. Applies the same filters as {@see self::list()} and ignores
	 * paging / sort.
	 *
	 * @param array<string, mixed> $args Owner, cursor, status and search filters.
	 * @return int The matching contract count.
	 * @throws \RuntimeException If the read fails.
	 */
	public static function count( array $args = array() ): int {
		return ( new ContractRepository() )->count( $args );
	}

	/**
	 * The line-item count for a page of contracts - the read behind an admin list's
	 * "Items" column. One grouped scan over the given ids, returned as a map keyed by
	 * every requested id (ids with no items are 0), so a list renders an items count
	 * per row without a per-row query. Ids are de-duplicated and int-cast.
	 *
	 * @param array<int, int> $contract_ids Contract ids to count items for.
	 * @return array<int, int> Contract id => line-item count, one entry per requested id.
	 * @throws \RuntimeException If the read fails.
	 */
	public static function item_counts( array $contract_ids ): array {
		return ( new ContractRepository() )->count_items_by_contract( $contract_ids );
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * List a single customer's contracts, newest first - the customer
	 * portal's owner-scoped list read.
	 *
	 * Owner-scoped by construction: the customer id is supplied by the caller (the
	 * authenticated user at the REST boundary), never inferred, so it never returns
	 * another customer's contracts. Each view projects the stored contract fields (items
	 * and addresses not loaded); the plan terms the contract keeps are in
	 * {@see ContractView::get_plan_snapshot()}.
	 *
	 * The status and owner filters apply before paging, so a page holds `$limit` matching
	 * contracts. Unknown keys raise a `_doing_it_wrong()` notice and are ignored.
	 *
	 * @param int                  $customer_id Owning customer id.
	 * @param int                  $limit       Maximum contracts to return.
	 * @param int                  $offset      Contracts to skip (for paging).
	 * @param array<string, mixed> $args {
	 *     Optional. Query args.
	 *
	 *     @type string|string[] $status         One status or a list of them ({@see \Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus});
	 *                                           unregistered values are dropped, and the filter is ignored when none remain.
	 *     @type string          $extension_slug Owning extension slug (exact, case-sensitive match; `any` is refused).
	 *                                           Absent: every extension.
	 * }
	 * @return array<int, ContractView> The customer's contracts, newest first.
	 * @throws ValidationException If `extension_slug` is empty, not a string, not a valid extension slug, or `any`.
	 * @throws \RuntimeException If the read fails.
	 */
	public static function list_for_customer( int $customer_id, int $limit = 20, int $offset = 0, array $args = array() ): array {
		$filtered_args = ArgumentFilter::filter_known_keys( __METHOD__, $args, self::LIST_FOR_CUSTOMER_KEYS );

		$query = array(
			'limit'  => $limit,
			'offset' => $offset,
			'status' => $filtered_args['status'] ?? array(),
		);
		if ( array_key_exists( 'extension_slug', $filtered_args ) ) {
			$validator      = new ArgumentValidator();
			$extension_slug = $validator->get_extension_slug( 'extension_slug', $filtered_args['extension_slug'] );
			if ( 'any' === $extension_slug ) {
				$validator->add(
					new InvalidInputException(
						ValidationErrorCode::INVALID_VALUE,
						'extension_slug',
						'"extension_slug" must not be "any": leave it out to list every extension\'s contracts.'
					)
				);
			}
			try {
				$validator->throw_errors();
			} catch ( InvalidInputException $e ) {
				throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
			}
			$query['extension_slug'] = $extension_slug;
		}

		return self::views( ( new ContractRepository() )->find_by_customer_id( $customer_id, $query ) );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * List an extension's contracts with a billing or shipping address whose email equals `$email`,
	 * newest first, each once. Owner-scoped: `extension_slug` is required, so one extension never
	 * reads another's contracts by email. The email is trimmed, then matched under the addresses
	 * table's collation (`utf8mb4_unicode_520_ci` on default installs): case- and accent-insensitive
	 * (`é` = `e`, `ß` = `ss`), trailing spaces ignored. Views carry no items or addresses. Unknown
	 * keys get `_doing_it_wrong()`.
	 *
	 * @param string               $email  The address email to match (1-320 characters once trimmed; no format check).
	 * @param int                  $limit  Maximum contracts to return.
	 * @param int                  $offset Contracts to skip (for paging).
	 * @param array<string, mixed> $args   `extension_slug` (required, the owning extension; `any` is refused).
	 * @return array<int, ContractView> The matching contracts, newest first.
	 * @throws ValidationException If `$email` is empty, blank or too long, `$limit` or `$offset` is negative, or
	 *                             `extension_slug` is missing, invalid or `any`, with every error reported.
	 * @throws \RuntimeException   If the read fails.
	 */
	public static function list_for_address_email( string $email, int $limit = 20, int $offset = 0, array $args = array() ): array {
		$filtered_args = ArgumentFilter::filter_known_keys( __METHOD__, $args, self::LIST_FOR_ADDRESS_EMAIL_KEYS );

		// The email is trimmed before matching: the default collations ignore trailing spaces but not leading ones,
		// and a blank value would match stored empty emails, so it is refused as required.
		$validator      = new ArgumentValidator();
		$email          = $validator->get_bounded_string( 'email', trim( $email ), self::ADDRESS_EMAIL_MAX_LENGTH );
		$limit          = (int) $validator->get_non_negative_int( 'limit', $limit );
		$offset         = (int) $validator->get_non_negative_int( 'offset', $offset );
		$extension_slug = (string) $validator->get_extension_slug( 'extension_slug', $filtered_args['extension_slug'] ?? null );
		if ( 'any' === $extension_slug ) {
			$validator->add(
				new InvalidInputException(
					ValidationErrorCode::INVALID_VALUE,
					'extension_slug',
					'"extension_slug" must not be "any": name the owning extension.'
				)
			);
		}
		try {
			$validator->throw_errors();
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		return self::views( ( new ContractRepository() )->find_by_address_email( (string) $email, $extension_slug, $limit, $offset ) );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Fetch a contract a customer owns - the customer portal's ownership-checked read.
	 *
	 * Returns null for BOTH an unknown id AND a contract owned by another customer (the
	 * asymmetric not-found rule), so a caller cannot probe for the existence of a
	 * contract it does not own.
	 *
	 * The returned view projects the stored contract fields with items and addresses; the
	 * plan terms the contract keeps are in {@see ContractView::get_plan_snapshot()}.
	 *
	 * @param int $contract_id Contract id.
	 * @param int $customer_id Customer that must own the contract.
	 * @return ContractView|null The contract when owned by `$customer_id`, else null.
	 * @throws \RuntimeException If the read fails.
	 * @phpstan-impure
	 */
	public static function get_for_customer( int $contract_id, int $customer_id ): ?ContractView {
		return self::view( ( new ContractRepository() )->find_for_customer( $contract_id, $customer_id ), true );
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Fetch a window of the contract's billing cycles, newest first. A negative `$limit` or
	 * `$offset` throws a {@see ValidationException}.
	 *
	 * @param int $contract_id Contract id.
	 * @param int $limit       Maximum cycles to return.
	 * @param int $offset      Cycles to skip (for paging).
	 * @return array<int, CycleView> Cycles newest first.
	 * @throws ValidationException If `$limit` or `$offset` is negative, with both reported.
	 * @throws \RuntimeException If the read fails.
	 */
	public static function get_cycles( int $contract_id, int $limit = 20, int $offset = 0 ): array {
		$validator = new ArgumentValidator();
		$limit     = (int) $validator->get_non_negative_int( 'limit', $limit );
		$offset    = (int) $validator->get_non_negative_int( 'offset', $offset );
		try {
			$validator->throw_errors();
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		return self::cycle_views( ( new ContractRepository() )->find_cycles( $contract_id, Cycle::KIND_BILLING, $limit, $offset ) );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Add an entry to a contract's history: a record the owning extension writes on its own command.
	 * The engine writes no entries itself and gives types and payloads no meaning; the history table
	 * is its generic per-contract record store, history being its first use. With `$lock` the write is
	 * fenced by it; without one it is a plain owner-scoped insert that no held lock refuses. A taken
	 * `creation_key` is a lost race and returns null. Unknown keys get `_doing_it_wrong()`.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $args        `extension_slug` (required, the expected owner), `type`
	 *                                          (required, 1-64 of `[a-z0-9_-]`), `cycle_id` (a cycle of
	 *                                          this contract), `payload` (array, stored as JSON) and
	 *                                          `creation_key` (1-100 characters, trimmed, unique per contract).
	 * @param ContractLock|null    $lock        The caller's lock on this contract, or null for an unlocked insert.
	 * @return HistoryEntryView|null The new entry; null when the creation key is taken.
	 * @throws ValidationException      If a required key is missing or a value is invalid, every error reported.
	 * @throws InvalidArgumentException If no contract of that extension has the id, the cycle is not one of
	 *                                  this contract's, or the lock is for another contract or extension.
	 * @throws ContractLockedException  If `$lock` was passed and has been lost.
	 * @throws \RuntimeException        If the write fails.
	 */
	public static function add_history_entry( int $contract_id, array $args, ?ContractLock $lock = null ): ?HistoryEntryView {
		$filtered_args = ArgumentFilter::filter_known_keys( __METHOD__, $args, self::HISTORY_ENTRY_KEYS );

		$validator      = new ArgumentValidator();
		$extension_slug = (string) $validator->get_extension_slug( 'extension_slug', $filtered_args['extension_slug'] ?? null );
		$entry_args     = array(
			'contract_id'  => $contract_id,
			'type'         => $validator->get_slug( 'type', $filtered_args['type'] ?? null ),
			'cycle_id'     => $validator->get_nullable_id( 'cycle_id', $filtered_args['cycle_id'] ?? null ),
			'payload'      => $validator->get_nullable_array( 'payload', $filtered_args['payload'] ?? null ),
			'creation_key' => $validator->get_nullable_string( 'creation_key', $filtered_args['creation_key'] ?? null ),
		);
		try {
			$validator->throw_errors();
			$entry = HistoryEntry::create( $entry_args );
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		$stored = ( new ContractRepository() )->add_history_entry( $entry, $extension_slug, $lock );
		if ( null === $stored ) {
			return null;
		}

		return HistoryEntryView::from_entry( $stored );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * A window of a contract's history, newest first. Reads work across extensions. Unknown keys
	 * get `_doing_it_wrong()`.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $args        `limit` (default 20) and `offset` (default 0), non-negative.
	 * @return array<int, HistoryEntryView> Entries newest first; empty for an unknown contract.
	 * @throws ValidationException If `limit` or `offset` is invalid, both reported.
	 * @throws \RuntimeException   If the read fails.
	 */
	public static function get_history( int $contract_id, array $args = array() ): array {
		$filtered_args = ArgumentFilter::filter_known_keys( __METHOD__, $args, self::HISTORY_READ_KEYS );

		$validator = new ArgumentValidator();
		$limit     = (int) $validator->get_non_negative_int( 'limit', $filtered_args['limit'] ?? 20 );
		$offset    = (int) $validator->get_non_negative_int( 'offset', $filtered_args['offset'] ?? 0 );
		try {
			$validator->throw_errors();
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		$entries = ( new ContractRepository() )->find_history( $contract_id, $limit, $offset );

		return array_map(
			static function ( HistoryEntry $entry ): HistoryEntryView {
				return HistoryEntryView::from_entry( $entry );
			},
			$entries
		);
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/** Amend the payload of a selected entry, or remove that entry with a null payload. */
	public static function amend_history_entry( int $contract_id, string $extension_slug, int $entry, string $expected_type, ?array $payload, ContractLock $lock ): bool {
		ContractRepository::assert_lock_for( $lock, $contract_id );
		ContractRepository::assert_lock_owner( $lock, $extension_slug );
		return ( new ContractRepository() )->amend_history_entry( $contract_id, $entry, $expected_type, $payload, $lock );
	}

	/** Discard this owner's contract and child rows; orders are independent WooCommerce records. */
	public static function delete( int $contract_id, string $extension_slug, ContractLock $lock ): bool {
		ContractRepository::assert_lock_for( $lock, $contract_id );
		ContractRepository::assert_lock_owner( $lock, $extension_slug );
		return ( new ContractRepository() )->delete_locked( $contract_id, $lock );
	}

	/**
	 * Delete every history entry of a contract of the given extension, under the caller's lock. The
	 * engine deletes no entry on its own; the owner decides when (for example a privacy erasure). An
	 * entry added without a lock is not held back by the lock, so one may land right after the delete.
	 * Unknown keys get `_doing_it_wrong()`.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $args        `extension_slug` (required, the expected owner).
	 * @param ContractLock         $lock        The caller's lock on this contract, from {@see self::lock()},
	 *                                          {@see self::create()} or the due handler's context.
	 * @return int The number of entries deleted; 0 when the contract has none.
	 * @throws ValidationException      If `extension_slug` is missing or invalid.
	 * @throws InvalidArgumentException If the lock is for another contract or another extension.
	 * @throws ContractLockedException  If `$lock` was lost, including when the contract no longer exists.
	 * @throws \RuntimeException        If the delete fails.
	 */
	public static function delete_history( int $contract_id, array $args, ContractLock $lock ): int {
		$filtered_args = ArgumentFilter::filter_known_keys( __METHOD__, $args, self::HISTORY_DELETE_KEYS );

		$validator      = new ArgumentValidator();
		$extension_slug = (string) $validator->get_extension_slug( 'extension_slug', $filtered_args['extension_slug'] ?? null );
		try {
			$validator->throw_errors();
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		ContractRepository::assert_lock_owner( $lock, $extension_slug );

		return ( new ContractRepository() )->delete_history( $contract_id, $lock );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Store a snapshot of a contract of the given extension: an opaque payload the engine keeps as
	 * given and never updates. The engine takes no snapshot on its own, and storing one links it to
	 * nothing. The lock is the contract's existence check, as for {@see self::add_cycle()}. Unknown
	 * keys get `_doing_it_wrong()`.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $args        `extension_slug` (required, the expected owner), `type`
	 *                                          (required, one of {@see SnapshotType}), `payload` (required,
	 *                                          a JSON-encodable array), `schema_version` (required, 1 to
	 *                                          65535, the payload format the extension reads it by) and
	 *                                          `parent_id` (?int, the extension's reference to the source).
	 * @param ContractLock         $lock        The caller's lock on this contract, from {@see self::lock()},
	 *                                          {@see self::create()} or the due handler's context.
	 * @return SnapshotView The stored snapshot.
	 * @throws ValidationException      If a required key is missing or a value is invalid, with every
	 *                                  invalid value reported (ill-typed arguments first).
	 * @throws InvalidArgumentException If the lock is for another contract or another extension.
	 * @throws ContractLockedException  If `$lock` was lost.
	 * @throws \RuntimeException        If the payload cannot be encoded or the insert fails.
	 */
	public static function add_snapshot( int $contract_id, array $args, ContractLock $lock ): SnapshotView {
		$filtered_args = ArgumentFilter::filter_known_keys( __METHOD__, $args, self::SNAPSHOT_KEYS );

		$validator      = new ArgumentValidator();
		$extension_slug = (string) $validator->get_extension_slug( 'extension_slug', $filtered_args['extension_slug'] ?? null );
		$snapshot_args  = array(
			'contract_id'    => $contract_id,
			'type'           => $validator->get_non_empty_string( 'type', $filtered_args['type'] ?? null ),
			'payload'        => $validator->get_required_array( 'payload', $filtered_args['payload'] ?? null ),
			'schema_version' => $validator->get_schema_version( $filtered_args['schema_version'] ?? null ),
			'parent_id'      => $validator->get_nullable_id( 'parent_id', $filtered_args['parent_id'] ?? null ),
		);
		try {
			$validator->throw_errors();
			$snapshot = Snapshot::create( $snapshot_args );
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		ContractRepository::assert_lock_owner( $lock, $extension_slug );

		$stored = ( new ContractRepository() )->add_snapshot( $snapshot, $lock );

		return SnapshotView::from_snapshot( $stored );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * The newest snapshots of a contract, newest first, linked or not. Reads work across extensions.
	 * A snapshot whose payload cannot be decoded is left out. Unknown keys get `_doing_it_wrong()`.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $args        `type` (one of {@see SnapshotType}; null or absent: every
	 *                                          type) and `limit` (default 20, non-negative).
	 * @return array<int, SnapshotView> Snapshots newest first; empty for an unknown contract.
	 * @throws ValidationException If `type` or `limit` is invalid, both reported.
	 * @throws \RuntimeException   If the read fails.
	 */
	public static function get_snapshots( int $contract_id, array $args = array() ): array {
		$filtered_args = ArgumentFilter::filter_known_keys( __METHOD__, $args, self::SNAPSHOT_READ_KEYS );

		$validator = new ArgumentValidator();
		$type      = isset( $filtered_args['type'] ) ? $validator->get_snapshot_type( 'type', $filtered_args['type'] ) : null;
		$limit     = (int) $validator->get_non_negative_int( 'limit', $filtered_args['limit'] ?? 20 );
		try {
			$validator->throw_errors();
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}

		$snapshots = ( new ContractRepository() )->find_snapshots( $contract_id, $type, $limit );

		return array_map(
			static function ( Snapshot $snapshot ): SnapshotView {
				return SnapshotView::from_snapshot( $snapshot );
			},
			$snapshots
		);
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/** Read the immutable items snapshot identified on a cycle of this contract. */
	public static function get_items_snapshot( int $contract_id, int $snapshot_id ): ?SnapshotView {
		$snapshot = ( new ContractRepository() )->find_snapshot( $snapshot_id, $contract_id, SnapshotType::ITEMS );
		return null === $snapshot ? null : SnapshotView::from_snapshot( $snapshot );
	}

	/**
	 * Check the positional scope arguments of a write: the expected owner and, for a meta write,
	 * the key; every error is reported at once.
	 *
	 * @param string      $extension_slug The expected owner.
	 * @param string|null $key            Meta key, or null for a write that takes none.
	 * @throws ValidationException If the owner is not a valid extension slug or the key is empty.
	 */
	private static function assert_scope( string $extension_slug, ?string $key = null ): void {
		$validator = new ArgumentValidator();
		$validator->get_extension_slug( 'extension_slug', $extension_slug );
		if ( null !== $key ) {
			$validator->get_non_empty_string( 'key', $key );
		}
		try {
			$validator->throw_errors();
		} catch ( InvalidInputException $e ) {
			throw ValidationException::from_core( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- from_core() escapes the message.
		}
	}

	/**
	 * Check the shape of the present contract fields with the collector and return them
	 * normalized, `items` and `addresses` without unknown keys (a refused field is left
	 * out or null; the collector holds its error).
	 *
	 * @param ArgumentValidator    $validator Argument collector.
	 * @param array<string, mixed> $args      Caller fields (known keys only; `extension_slug` and `creation_key` are ignored).
	 * @return array<string, mixed>
	 * @phpstan-return ContractFields
	 */
	private static function get_contract_fields( ArgumentValidator $validator, array $args ): array {
		$fields = array();
		if ( array_key_exists( 'customer_id', $args ) ) {
			$fields['customer_id'] = $validator->get_nullable_id( 'customer_id', $args['customer_id'] );
		}
		if ( array_key_exists( 'currency', $args ) ) {
			$fields['currency'] = $validator->get_currency( $args['currency'] );
		}
		if ( array_key_exists( 'selling_plan_id', $args ) ) {
			$fields['selling_plan_id'] = $validator->get_nullable_id( 'selling_plan_id', $args['selling_plan_id'] );
		}
		if ( array_key_exists( 'plan_snapshot_id', $args ) ) {
			$fields['plan_snapshot_id'] = $validator->get_nullable_id( 'plan_snapshot_id', $args['plan_snapshot_id'] );
		}
		if ( array_key_exists( 'origin_order_id', $args ) ) {
			$fields['origin_order_id'] = $validator->get_nullable_id( 'origin_order_id', $args['origin_order_id'] );
		}
		if ( array_key_exists( 'status', $args ) ) {
			$value = $validator->get_string( 'status', $args['status'] );
			if ( null !== $value ) {
				$fields['status'] = $value;
			}
		}
		if ( array_key_exists( 'payment_method', $args ) ) {
			$fields['payment_method'] = $validator->get_nullable_string( 'payment_method', $args['payment_method'] );
		}
		if ( array_key_exists( 'payment_method_title', $args ) ) {
			$fields['payment_method_title'] = $validator->get_nullable_string( 'payment_method_title', $args['payment_method_title'] );
		}
		if ( array_key_exists( 'payment_token_id', $args ) ) {
			$fields['payment_token_id'] = $validator->get_nullable_id( 'payment_token_id', $args['payment_token_id'] );
		}
		if ( array_key_exists( 'start_gmt', $args ) ) {
			$fields['start_gmt'] = $validator->get_nullable_date( 'start_gmt', $args['start_gmt'] );
		}
		if ( array_key_exists( 'next_payment_gmt', $args ) ) {
			$fields['next_payment_gmt'] = $validator->get_nullable_date( 'next_payment_gmt', $args['next_payment_gmt'] );
		}
		if ( array_key_exists( 'next_event_gmt', $args ) ) {
			$fields['next_event_gmt'] = $validator->get_nullable_date( 'next_event_gmt', $args['next_event_gmt'] );
		}
		if ( array_key_exists( 'last_payment_gmt', $args ) ) {
			$fields['last_payment_gmt'] = $validator->get_nullable_date( 'last_payment_gmt', $args['last_payment_gmt'] );
		}
		if ( array_key_exists( 'last_attempt_gmt', $args ) ) {
			$fields['last_attempt_gmt'] = $validator->get_nullable_date( 'last_attempt_gmt', $args['last_attempt_gmt'] );
		}
		if ( array_key_exists( 'trial_end_gmt', $args ) ) {
			$fields['trial_end_gmt'] = $validator->get_nullable_date( 'trial_end_gmt', $args['trial_end_gmt'] );
		}
		if ( array_key_exists( 'end_gmt', $args ) ) {
			$fields['end_gmt'] = $validator->get_nullable_date( 'end_gmt', $args['end_gmt'] );
		}
		if ( array_key_exists( 'schedule_source', $args ) ) {
			$value = $validator->get_string( 'schedule_source', $args['schedule_source'] );
			if ( null !== $value ) {
				$fields['schedule_source'] = $value;
			}
		}
		if ( array_key_exists( 'billing_total', $args ) ) {
			$value = $validator->get_money( 'billing_total', $args['billing_total'] );
			if ( null !== $value ) {
				$fields['billing_total'] = $value;
			}
		}
		if ( array_key_exists( 'discount_total', $args ) ) {
			$value = $validator->get_money( 'discount_total', $args['discount_total'] );
			if ( null !== $value ) {
				$fields['discount_total'] = $value;
			}
		}
		if ( array_key_exists( 'shipping_total', $args ) ) {
			$value = $validator->get_money( 'shipping_total', $args['shipping_total'] );
			if ( null !== $value ) {
				$fields['shipping_total'] = $value;
			}
		}
		if ( array_key_exists( 'tax_total', $args ) ) {
			$value = $validator->get_money( 'tax_total', $args['tax_total'] );
			if ( null !== $value ) {
				$fields['tax_total'] = $value;
			}
		}
		if ( array_key_exists( 'items', $args ) ) {
			$items = $validator->get_list_of_arrays( 'items', $args['items'] );
			if ( null !== $items ) {
				$fields['items'] = ArgumentFilter::filter_known_keys_in_rows( self::class, $items, array_fill_keys( Contract::ITEM_FIELDS, true ), 'item key' );
			}
		}
		if ( array_key_exists( 'addresses', $args ) ) {
			$addresses = $validator->get_contract_addresses( $args['addresses'] );
			if ( null !== $addresses ) {
				$fields['addresses'] = ArgumentFilter::filter_known_keys_in_rows( self::class, $addresses, array_fill_keys( Contract::ADDRESS_FIELDS, true ), 'address key' );
			}
		}

		return $fields;
	}

	/**
	 * Apply normalized changes to a contract through its setters, which enforce the entity
	 * invariants, then check that money has a currency. Every refusal is thrown together.
	 * Nothing is written to storage.
	 *
	 * @param Contract             $contract Contract to change.
	 * @param array<string, mixed> $changes  Normalized fields from {@see self::get_contract_fields()}.
	 * @phpstan-param ContractFields $changes
	 * @throws InvalidInputException If a value breaks an entity invariant.
	 */
	private static function apply( Contract $contract, array $changes ): void {
		$errors = array();
		if ( array_key_exists( 'customer_id', $changes ) ) {
			$contract->set_customer_id( $changes['customer_id'] );
		}
		if ( array_key_exists( 'currency', $changes ) ) {
			$contract->set_currency( $changes['currency'] );
		}
		if ( array_key_exists( 'selling_plan_id', $changes ) ) {
			$contract->set_selling_plan_id( $changes['selling_plan_id'] );
		}
		if ( array_key_exists( 'plan_snapshot_id', $changes ) ) {
			$contract->set_plan_snapshot_id( $changes['plan_snapshot_id'] );
		}
		if ( array_key_exists( 'origin_order_id', $changes ) ) {
			$contract->set_origin_order_id( $changes['origin_order_id'] );
		}
		if ( array_key_exists( 'status', $changes ) ) {
			try {
				$contract->set_status( $changes['status'] );
			} catch ( InvalidInputException $e ) {
				$errors[] = $e;
			}
		}
		if ( array_key_exists( 'schedule_source', $changes ) ) {
			try {
				$contract->set_schedule_source( $changes['schedule_source'] );
			} catch ( InvalidInputException $e ) {
				$errors[] = $e;
			}
		}
		if ( array_key_exists( 'start_gmt', $changes ) ) {
			$contract->set_start_gmt( $changes['start_gmt'] );
		}
		if ( array_key_exists( 'next_payment_gmt', $changes ) ) {
			$contract->set_next_payment_gmt( $changes['next_payment_gmt'] );
		}
		if ( array_key_exists( 'next_event_gmt', $changes ) ) {
			$contract->set_next_event_gmt( $changes['next_event_gmt'] );
		}
		if ( array_key_exists( 'last_payment_gmt', $changes ) ) {
			$contract->set_last_payment_gmt( $changes['last_payment_gmt'] );
		}
		if ( array_key_exists( 'last_attempt_gmt', $changes ) ) {
			$contract->set_last_attempt_gmt( $changes['last_attempt_gmt'] );
		}
		if ( array_key_exists( 'trial_end_gmt', $changes ) ) {
			$contract->set_trial_end_gmt( $changes['trial_end_gmt'] );
		}
		if ( array_key_exists( 'end_gmt', $changes ) ) {
			$contract->set_end_gmt( $changes['end_gmt'] );
		}
		if ( array_key_exists( 'billing_total', $changes ) ) {
			$contract->set_billing_total( $changes['billing_total'] );
		}
		if ( array_key_exists( 'discount_total', $changes ) ) {
			$contract->set_discount_total( $changes['discount_total'] );
		}
		if ( array_key_exists( 'shipping_total', $changes ) ) {
			$contract->set_shipping_total( $changes['shipping_total'] );
		}
		if ( array_key_exists( 'tax_total', $changes ) ) {
			$contract->set_tax_total( $changes['tax_total'] );
		}
		if ( array_key_exists( 'items', $changes ) ) {
			$contract->set_items( $changes['items'] );
		}
		if ( array_key_exists( 'addresses', $changes ) ) {
			$contract->set_addresses( $changes['addresses'] );
		}

		$instrument = $contract->get_payment_instrument();
		$contract->set_payment_instrument(
			new PaymentInstrumentRef(
				array_key_exists( 'payment_token_id', $changes ) ? $changes['payment_token_id'] : $instrument->get_token_id(),
				array_key_exists( 'payment_method', $changes ) ? $changes['payment_method'] : $instrument->get_gateway(),
				array_key_exists( 'payment_method_title', $changes ) ? $changes['payment_method_title'] : $instrument->get_title()
			)
		);

		$money_error = $contract->get_money_currency_error();
		if ( null !== $money_error ) {
			$errors[] = $money_error;
		}
		if ( array() !== $errors ) {
			throw InvalidInputException::from_errors( $errors ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The caller converts it with ValidationException::from_core(), which escapes the message.
		}
	}

	/**
	 * A view of `$contract`, or null.
	 *
	 * @param Contract|null $contract      Contract, or null.
	 * @param bool          $with_children Whether the read loaded items and addresses.
	 */
	private static function view( ?Contract $contract, bool $with_children ): ?ContractView {
		return null === $contract ? null : ContractView::from_contract( $contract, $with_children );
	}

	/**
	 * Views of cycles.
	 *
	 * @param array<int, Cycle> $cycles Cycles.
	 * @return array<int, CycleView>
	 */
	private static function cycle_views( array $cycles ): array {
		return array_map(
			static function ( Cycle $cycle ): CycleView {
				return CycleView::from_cycle( $cycle );
			},
			$cycles
		);
	}

	/**
	 * Views of row-only contracts (children not loaded).
	 *
	 * @param array<int, Contract> $contracts Contracts.
	 * @return array<int, ContractView>
	 */
	private static function views( array $contracts ): array {
		return array_map(
			static function ( Contract $contract ): ContractView {
				return ContractView::from_contract( $contract, false );
			},
			$contracts
		);
	}
}
