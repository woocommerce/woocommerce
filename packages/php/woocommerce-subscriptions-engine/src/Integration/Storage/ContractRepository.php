<?php
/**
 * Persistence for the live {@see Contract} (row + items / addresses) plus contract
 * meta, snapshots, history and targeted cycle access. Owns the $wpdb access across the
 * contract-side tables.
 *
 * The contract is the live source of truth. A chain is NOT a stored entity: it is
 * the pair `(contract_id, kind)`, with its head and counters derived from the cycle
 * rows. The entity never carries a cycle graph in memory, so cycles are reached
 * through purpose-built reads ({@see self::find_cycles()}, etc.), appended one at a
 * time ({@see self::append_cycle()}) and changed only through compare-and-set writes
 * ({@see self::transition_cycle()}). A cycle carries the ids of its snapshots, never the
 * snapshots. Meta is read and written only through the meta methods.
 *
 * Every update, meta write, cycle write, snapshot write and child write runs under the
 * per-contract lock ({@see ContractLock}): the caller's, or an internal one taken for an
 * update or meta write made without one; each child-table write fences its lock itself. Two
 * exceptions: {@see self::delete()}, the discard of a contract its creator still holds
 * locked, and a history entry added without a lock ({@see self::add_history_entry()}), a
 * single owner-scoped insert no held lock refuses. No transactions, no object cache.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage;

use DateTimeImmutable;
use DateTimeZone;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Contract;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Cycle;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\HistoryEntry;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Snapshot;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ArgumentValidator;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\Coercion;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\InvalidInputException;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\MoneyScale;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ValidationErrorCode;

defined( 'ABSPATH' ) || exit;

/**
 * Live contract repository with targeted cycle access.
 *
 * @internal Storage behind the `Api\` facades, not a supported extension surface. Arguments are
 *           validated once, at the public boundary: owner slugs and other values arrive validated
 *           and are not checked again here.
 */
final class ContractRepository {

	/**
	 * Logger source tag.
	 */
	private const LOG_SOURCE = 'woocommerce-subscriptions-engine';

	/**
	 * Operation label of the lock the engine takes around an unlocked contract update.
	 */
	private const INTERNAL_LOCK_OPERATION = 'engine_contract_update';

	/**
	 * SQL condition: the contract row carries a live lock, on the database clock.
	 */
	private const LOCK_LIVE = '( lock_token IS NOT NULL AND locked_until_gmt > UTC_TIMESTAMP() )';

	/**
	 * SQL condition: the contract row carries no live lock (none, or an expired one).
	 */
	private const NO_LIVE_LOCK = '( lock_token IS NULL OR locked_until_gmt <= UTC_TIMESTAMP() )';

	/**
	 * The contract columns every contract read selects: the row plus whether its lock is live.
	 * `lock_token` is stripped before hydration.
	 */
	private const CONTRACT_SELECT = '*, ' . self::LOCK_LIVE . ' AS lock_live';

	/**
	 * SQL condition: the contract row carries the live lock with the bound token.
	 */
	private const HOLDS_LOCK = 'lock_token = %s AND locked_until_gmt > UTC_TIMESTAMP()';

	/**
	 * {@see self::HOLDS_LOCK} on a contract row joined as `c`.
	 */
	private const C_HOLDS_LOCK = 'c.lock_token = %s AND c.locked_until_gmt > UTC_TIMESTAMP()';

	/**
	 * SQL condition: the row's owner is exactly the bound slug. The column's binary collation makes
	 * the match case-sensitive, as the engine's PHP comparisons of the owner are.
	 */
	private const OWNER_MATCH = 'extension_slug = %s';

	/**
	 * Contract columns a lock may be conditioned on ({@see self::acquire_lock()}), mapped to the
	 * column name the SQL uses.
	 */
	private const LOCK_CONDITION_COLUMNS = array(
		'next_payment_gmt' => 'next_payment_gmt',
		'next_event_gmt'   => 'next_event_gmt',
		'status'           => 'status',
	);

	/**
	 * Insert a new contract locked from birth: the row INSERT stamps the lock, then items and
	 * addresses follow under it. When a child insert fails, the new contract (and its lock) is
	 * deleted again, so a retry is not blocked by its own creation key.
	 *
	 * @param Contract $contract  Contract to insert.
	 * @param string   $operation Operation label, 1-64 of `[a-z0-9_-]`.
	 * @return ContractLock|null The lock on the new contract; null when the extension already holds its creation key.
	 * @throws \InvalidArgumentException If `$operation` is not a valid label.
	 * @throws \RuntimeException If the contract row or a child row insert fails.
	 */
	public function insert( Contract $contract, string $operation ): ?ContractLock {
		self::assert_operation( $operation );

		$token    = self::new_token();
		$inserted = $this->insert_row(
			$contract,
			array(
				'token'     => $token,
				'operation' => $operation,
			)
		);
		if ( ! $inserted ) {
			return null;
		}

		$lock = new ContractLock( (int) $contract->get_id(), (string) $contract->get_extension_slug(), $operation, $token );

		$this->insert_children_or_discard( $contract, $lock );

		return $lock;
	}

	/**
	 * Insert a new contract's items and addresses; on a failure, best-effort delete the new
	 * contract with its children, then rethrow. A failed delete is logged, never thrown, so the
	 * child insert failure is what the caller sees.
	 *
	 * @param Contract     $contract The new contract, carrying its id and children.
	 * @param ContractLock $lock     The contract's creation lock.
	 * @throws \Throwable The child insert failure, rethrown (a `RuntimeException` for a failed insert).
	 */
	private function insert_children_or_discard( Contract $contract, ContractLock $lock ): void {
		global $wpdb;

		$contract_id = (int) $contract->get_id();

		try {
			$this->insert_items( $contract_id, $contract->get_items(), $lock );
			$this->insert_addresses( $contract_id, $contract->get_addresses(), $lock );
		} catch ( \Throwable $e ) {
			try {
				$discarded = $this->delete( $contract_id );
				$reason    = $wpdb->last_error;
			} catch ( \Throwable $cleanup ) {
				$discarded = false;
				$reason    = $cleanup->getMessage();
			}
			if ( ! $discarded ) {
				wc_get_logger()->error(
					sprintf( 'ContractRepository: could not discard contract %d after its items or addresses failed to insert; it stays without them. %s', $contract_id, $reason ),
					array(
						'source'      => self::LOG_SOURCE,
						'contract_id' => $contract_id,
					)
				);
			}
			throw $e;
		}
	}

	/**
	 * Insert the contract row, stamping its lock on the database clock in the same statement,
	 * and set the new id on the entity. Hand-built, so strings are checked against
	 * their column lengths first, as `$wpdb->insert()` would.
	 *
	 * @param Contract                                $contract Contract to insert.
	 * @param array{token: string, operation: string} $lock     Lock to stamp.
	 * @return bool False when the `(extension_slug, creation_key)` pair is taken (nothing inserted).
	 * @throws \RuntimeException If the insert fails for any other reason.
	 */
	private function insert_row( Contract $contract, array $lock ): bool {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$now   = gmdate( 'Y-m-d H:i:s' );

		$columns                     = $contract->to_storage();
		$columns['date_created_gmt'] = $now;
		$columns['date_updated_gmt'] = $now;

		$names        = array();
		$placeholders = array();
		$values       = array();
		foreach ( $columns as $column => $value ) {
			$names[] = "`{$column}`";
			if ( null === $value ) {
				$placeholders[] = 'NULL';
				continue;
			}
			if ( is_string( $value ) ) {
				ColumnFit::assert_fits_column( $table, $column, $value );
			}
			$placeholders[] = '%s';
			$values[]       = (string) $value;
		}

		array_push( $names, '`lock_token`', '`locked_until_gmt`', '`lock_operation`' );
		array_push( $placeholders, '%s', 'DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d SECOND )', '%s' );
		array_push( $values, $lock['token'], ContractLock::TTL_SECONDS, $lock['operation'] );

		$name_list        = implode( ', ', $names );
		$placeholder_list = implode( ', ', $placeholders );

		// A duplicate creation key is an expected outcome, so `$wpdb` must not print or log it;
		// every failure is still read from `last_error` and thrown below.
		$suppressed = $wpdb->suppress_errors( true );
		try {
			// Column names come from the entity's storage keys, never from input; every value is a placeholder.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO `{$table}` ( {$name_list} ) VALUES ( {$placeholder_list} )", $values ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}

		if ( false === $inserted ) {
			$db_error  = $wpdb->last_error;
			$duplicate = self::get_duplicate_key_result();
			if ( null === $duplicate && null !== $columns['creation_key'] ) {
				$duplicate = $this->has_creation_key( (string) $columns['extension_slug'], (string) $columns['creation_key'] );
			}
			// The only UNIQUE index a new contract row can hit is `creation`, and only with a key.
			if ( true === $duplicate && null !== $columns['creation_key'] ) {
				return false;
			}
			throw new \RuntimeException( esc_html( 'Failed to insert contract. ' . $db_error ) );
		}

		$contract->set_id( (int) $wpdb->insert_id );

		return true;
	}

	/**
	 * Whether the extension already holds a contract with this creation key: the fallback when
	 * the driver gives no error number. A failed read reads as false, so the caller reports its
	 * own insert failure.
	 *
	 * @param string $extension_slug Owning extension.
	 * @param string $creation_key   Creation key.
	 */
	private function has_creation_key( string $extension_slug, string $creation_key ): bool {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM `{$table}` WHERE extension_slug = %s AND creation_key = %s LIMIT 1", $extension_slug, $creation_key ) );

		return null !== $found;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Write the named contract columns from the entity in one statement under `$lock`, then
	 * replace items / addresses when named. A linked plan snapshot is read first, which checks the
	 * link, and is set on the entity once the row is written.
	 *
	 * @param Contract           $contract Contract carrying the values. Must have an id.
	 * @param array<int, string> $fields   Contract column names, plus `items` / `addresses`.
	 * @param ContractLock       $lock     The held lock on this contract.
	 * @return bool False when the contract row no longer exists (nothing is written).
	 * @throws \InvalidArgumentException If a field is not a writable contract column, the lock is for another contract,
	 *                                   or `plan_snapshot_id` is not a plan snapshot of this contract.
	 * @throws ContractLockedException If `$lock` was lost.
	 * @throws \RuntimeException If the contract has no id, the snapshot cannot be read or the write fails.
	 */
	public function update_fields( Contract $contract, array $fields, ContractLock $lock ): bool {
		$contract_id = $contract->get_id();
		if ( null === $contract_id ) {
			throw new \RuntimeException( 'Cannot update a contract that has no id. Use ContractRepository::insert() for a new contract.' );
		}

		self::assert_lock_for( $lock, $contract_id );

		$storage = $contract->to_storage();
		foreach ( $fields as $field ) {
			if ( 'items' === $field || 'addresses' === $field ) {
				continue;
			}
			if ( 'extension_slug' === $field || 'creation_key' === $field || ! array_key_exists( $field, $storage ) ) {
				throw new \InvalidArgumentException( esc_html( sprintf( 'Cannot update contract field "%s".', $field ) ) );
			}
		}

		$plan_snapshot    = null;
		$plan_snapshot_id = $contract->get_plan_snapshot_id();
		if ( null !== $plan_snapshot_id && in_array( 'plan_snapshot_id', $fields, true ) ) {
			$plan_snapshot = $this->find_snapshot( $plan_snapshot_id, $contract_id, SnapshotType::PLAN );
			if ( null === $plan_snapshot ) {
				self::throw_snapshot_not_found( $plan_snapshot_id, SnapshotType::PLAN, $contract_id );
			}
		}

		$columns = array_intersect_key( $storage, array_flip( $fields ) );
		$updated = $this->write_contract_row( $contract_id, $columns, $lock );

		// Every row write bumps `write_seq`, so zero rows means the fence refused the write or the row is gone.
		if ( 0 === $updated ) {
			$holder = $this->get_lock_holder( $contract_id );
			if ( ! $holder['exists'] ) {
				return false;
			}
			throw self::locked_exception( $contract_id, $holder ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception message is not output.
		}

		if ( null !== $plan_snapshot ) {
			$contract->set_plan_snapshot( $plan_snapshot );
		}

		if ( in_array( 'items', $fields, true ) ) {
			$this->replace_items( $contract_id, $contract->get_items(), $lock );
		}

		if ( in_array( 'addresses', $fields, true ) ) {
			$this->replace_addresses( $contract_id, $contract->get_addresses(), $lock );
		}

		return true;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Fetch a contract by id with its items, addresses and linked plan snapshot
	 * ({@see Contract::get_plan_snapshot()}). Cycles are not hydrated: use the targeted cycle
	 * reads. Paths that do not need the children use {@see self::find_summary()}.
	 *
	 * @param int $id Contract id.
	 * @return Contract|null Hydrated contract, or null if not found.
	 * @throws \RuntimeException If the contract row or a child read fails: a failed child read must not look like a contract without it.
	 */
	public function find( int $id ): ?Contract {
		$row = $this->find_contract_row( $id );
		if ( null === $row ) {
			return null;
		}

		return $this->hydrate_row( $row );
	}

	/**
	 * Fetch a contract by id when `$customer_id` owns it - the ownership-checked full
	 * read behind the customer portal.
	 *
	 * The ownership filter lives in the row query itself, so an unknown id and a
	 * contract owned by someone else are the SAME null - one read, nothing for a
	 * caller to distinguish (the anti-IDOR rule at the storage layer). The returned
	 * contract is hydrated exactly like {@see self::find()}.
	 *
	 * @param int $contract_id Contract id.
	 * @param int $customer_id Customer that must own the contract.
	 * @return Contract|null Hydrated contract when owned by `$customer_id`, else null.
	 * @throws \RuntimeException If the row or a child read fails: a failed read must not look like "not yours".
	 */
	public function find_for_customer( int $contract_id, int $customer_id ): ?Contract {
		global $wpdb;

		$table  = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$select = self::CONTRACT_SELECT;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$select} FROM {$table} WHERE id = %d AND customer_id = %d", $contract_id, $customer_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}

		return $this->hydrate_row( self::strip_lock_token( Coercion::coerce_string_keyed( $row ) ) );
	}

	/**
	 * Hydrate a fetched contract row into the full live entity: its linked plan snapshot,
	 * items and addresses - the one full-read construction path. A linked snapshot that is
	 * missing or cannot be decoded is left out, so the contract can still be managed.
	 *
	 * @param array<string, mixed> $row Contract row.
	 * @throws \RuntimeException If a child read fails.
	 */
	private function hydrate_row( array $row ): Contract {
		$id               = Coercion::coerce_int( $row['id'] ?? 0 );
		$plan_snapshot_id = Coercion::coerce_nullable_int( $row['plan_snapshot_id'] ?? null );
		$plan_snapshot    = null === $plan_snapshot_id ? null : $this->find_snapshot( $plan_snapshot_id, $id, SnapshotType::PLAN );

		return Contract::from_storage( $row, $plan_snapshot, $this->find_items( $id ), $this->find_addresses( $id ) );
	}

	/**
	 * Lightweight read: the contract row only, no children. The row IS the live state,
	 * so list screens and guards that need only identity + schedule avoid loading children.
	 *
	 * @param int $id Contract id.
	 * @return Contract|null The contract (row only), or null if not found.
	 * @throws \RuntimeException If the read fails.
	 */
	public function find_summary( int $id ): ?Contract {
		$row = $this->find_contract_row( $id );
		if ( null === $row ) {
			return null;
		}

		return Contract::from_storage( $row );
	}

	/**
	 * The columns a list query may order by, mapped from the public sort key to the
	 * stored column. A whitelist, never raw input, is the ORDER BY column - so an
	 * `orderby` arg can only ever name one of these four columns.
	 */
	private const ORDERBY_COLUMNS = array(
		'id'           => 'id',
		'next_payment' => 'next_payment_gmt',
		'total'        => 'billing_total',
		'start'        => 'start_gmt',
	);

	/**
	 * Query a window of contracts for list screens. Newest first (id DESC) by default,
	 * or by a whitelisted `orderby`/`order`. Hydrated lightweight (row only, no children)
	 * like {@see self::find_summary()}.
	 *
	 * Takes a WooCommerce-style args array (cf. `wc_get_orders()`) rather than positional
	 * paging args, so the shape widens to status / search / sort without a signature change.
	 * The status + search filter is shared with {@see self::count()} via
	 * {@see self::build_list_criteria()}, so a list page and its total count always agree.
	 *
	 * @param array<string, mixed> $args {
	 *     Optional. Query args.
	 *
	 *     @type string $extension_slug Restrict the result to one owner.
	 *     @type int    $after_id Only IDs above this cursor, for ascending scans.
	 *     @type int    $limit   Maximum contracts to return. Default 20.
	 *     @type int    $offset  Rows to skip (for paging). Default 0.
	 *     @type string $status  Filter to one status ({@see ContractStatus}); ignored when empty or invalid.
	 *     @type string $orderby One of the {@see self::ORDERBY_COLUMNS} keys (id, next_payment, total, start); default id.
	 *     @type string $order   ASC or DESC (case-insensitive); default DESC.
	 *     @type string $search  A numeric term matches contract id or origin order id; a text term matches the owning customer.
	 * }
	 * @return array<int, Contract> Contracts in the requested order.
	 * @throws \RuntimeException If the read fails: a failed read must not look like no contracts.
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		// Clamp to non-negative so a negative arg cannot emit `LIMIT -n` / `OFFSET -n`
		// (invalid MySQL); mirrors the `$limit < 1` guard in find_due(). The public
		// facade methods are callable directly, so this is defence in depth beyond the
		// list table's own paging math.
		$limit  = isset( $args['limit'] ) && is_numeric( $args['limit'] ) ? max( 0, (int) $args['limit'] ) : 20;
		$offset = isset( $args['offset'] ) && is_numeric( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;

		$table  = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$select = self::CONTRACT_SELECT;

		list( $where_sql, $where_params ) = $this->build_list_criteria( $args );
		$order_by                         = $this->build_order_by( $args );

		$params   = $where_params;
		$params[] = $limit;
		$params[] = $offset;

		// The WHERE placeholders join dynamically, so the sniff cannot count them; the
		// ORDER BY column is from a fixed whitelist, never raw input (see build_order_by()).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$select}
				FROM {$table}
				WHERE {$where_sql}
				ORDER BY {$order_by}
				LIMIT %d OFFSET %d",
				$params
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read contracts: %s', $wpdb->last_error ) ) );
		}

		return $this->contracts_from_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Build the shared WHERE clause and its ordered placeholder params for a list query -
	 * the status + search filter that {@see self::query()} and {@see self::count()} apply
	 * identically, so a page and its total always describe the same set. Paging and sort
	 * are NOT part of this (they never change which rows match), so `count()` reuses it as is.
	 *
	 * The clause is built from placeholders following the {@see self::find_by_customer_id()}
	 * dynamic-placeholder pattern; the empty-filter case returns `1=1` so the caller can
	 * always interpolate `WHERE {$where}` unconditionally. A `status` is honoured only when
	 * a known {@see ContractStatus}; an empty or unknown status is dropped (never injected).
	 *
	 * A `search` term:
	 * - numeric  -> `( id = %d OR origin_order_id = %d )`;
	 * - non-empty text -> matched against the owning customer's email / display name / login via a
	 *   users-table subquery ({@see self::build_customer_search_clause()}), so a term matching no
	 *   customer naturally returns no rows (the subquery is empty) rather than everything, with no
	 *   cap on how many customers can match.
	 *
	 * @param array<string, mixed> $args Owner, cursor, status and search filters.
	 * @return array{0: string, 1: array<int, int|string>} The WHERE SQL and its params in order.
	 */
	private function build_list_criteria( array $args ): array {
		$clauses = array();
		$params  = array();

		if ( isset( $args['extension_slug'] ) ) {
			$clauses[] = 'extension_slug = %s';
			$params[]  = is_string( $args['extension_slug'] ) ? $args['extension_slug'] : '';
		}
		if ( isset( $args['after_id'] ) && is_int( $args['after_id'] ) ) {
			$clauses[] = 'id > %d';
			$params[]  = $args['after_id'];
		}

		$status = isset( $args['status'] ) && is_string( $args['status'] ) ? $args['status'] : '';
		if ( '' !== $status && ContractStatus::is_registered( $status ) ) {
			$clauses[] = 'status = %s';
			$params[]  = $status;
		}

		$search = isset( $args['search'] ) && is_scalar( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		if ( '' !== $search ) {
			if ( ctype_digit( $search ) ) {
				$clauses[] = '( id = %d OR origin_order_id = %d )';
				$params[]  = (int) $search;
				$params[]  = (int) $search;
			} else {
				list( $clause, $like_params ) = $this->build_customer_search_clause( $search );
				$clauses[]                    = $clause;
				foreach ( $like_params as $like_param ) {
					$params[] = $like_param;
				}
			}
		}

		$where_sql = array() === $clauses ? '1 = 1' : implode( ' AND ', $clauses );

		return array( $where_sql, $params );
	}

	/**
	 * Build the `ORDER BY` fragment from the whitelisted `orderby`/`order` args. The column
	 * is only ever one of {@see self::ORDERBY_COLUMNS} (default `id`) and the direction only
	 * `ASC` or `DESC` (default `DESC`), so raw input never reaches the SQL - the fragment is
	 * safe to interpolate. A stable `id` tiebreak keeps paging deterministic when the primary
	 * column has ties.
	 *
	 * @param array<string, mixed> $args Query args (only `orderby` and `order` are read).
	 * @return string The `ORDER BY` fragment (without the `ORDER BY` keyword).
	 */
	private function build_order_by( array $args ): string {
		$orderby_key = isset( $args['orderby'] ) && is_string( $args['orderby'] ) ? $args['orderby'] : 'id';
		$column      = self::ORDERBY_COLUMNS[ $orderby_key ] ?? 'id';

		$order = isset( $args['order'] ) && is_string( $args['order'] ) ? strtoupper( $args['order'] ) : 'DESC';
		$order = in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'DESC';

		if ( 'id' === $column ) {
			return "id {$order}";
		}

		return "{$column} {$order}, id {$order}";
	}

	/**
	 * Build the customer-search clause for a non-numeric term - the text-search half of
	 * {@see self::build_list_criteria()}. Matches a contract whose owning customer's email,
	 * display name or login contains the term, via a subquery on the users table rather than a
	 * materialised id list, so the database bounds a broad term instead of a truncated
	 * `IN (...)` set (no matches are silently dropped, and `count()` stays accurate). The three
	 * `LIKE` params are the same escaped term. WP-native user-table access is Integration-layer
	 * work and stays out of `Core\`.
	 *
	 * @param string $term The non-empty, non-numeric search term.
	 * @return array{0: string, 1: array<int, string>} The clause SQL and its LIKE params in order.
	 */
	private function build_customer_search_clause( string $term ): array {
		global $wpdb;

		$like = '%' . $wpdb->esc_like( $term ) . '%';

		// $wpdb->users is a trusted core table name; the term is bound through the %s LIKE
		// placeholders when the caller runs this fragment through $wpdb->prepare().
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$clause = "customer_id IN ( SELECT ID FROM {$wpdb->users} WHERE user_email LIKE %s OR display_name LIKE %s OR user_login LIKE %s )";

		return array( $clause, array( $like, $like, $like ) );
	}

	/**
	 * The contract count per status - the views bar's read. One `GROUP BY status` scan,
	 * returned as a map keyed by EVERY registered contract status ({@see ContractStatus::get_all()}:
	 * the engine defaults plus extension registrations; absent statuses filled with 0) and in
	 * that order, so a consumer can render a fixed set of views without knowing which statuses
	 * currently have rows. A stored status that is not registered is not counted as a key. The
	 * `All` total is the caller's `array_sum()`. Independent of any search / paging (WC-style:
	 * the views count the whole store, not the current page).
	 *
	 * @return array<string, int> Status => count, every registered status present.
	 * @throws \RuntimeException If the read fails: a failed read must not look like zero counts.
	 */
	public function count_by_status(): array {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status", ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to count contracts by status: %s', $wpdb->last_error ) ) );
		}

		// Seed every registered status at 0 so the map is complete and stably ordered.
		$counts = array();
		foreach ( ContractStatus::get_all() as $status ) {
			$counts[ $status ] = 0;
		}

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$status = Coercion::coerce_string( $row['status'] ?? '' );
			// A row whose stored status is not registered is ignored, not added as a
			// stray key - the map stays exactly ContractStatus::get_all().
			if ( array_key_exists( $status, $counts ) ) {
				$counts[ $status ] = Coercion::coerce_int( $row['total'] ?? 0 );
			}
		}

		return $counts;
	}

	/**
	 * The number of contracts matching a list filter - the total behind a list view's
	 * pagination. Applies the SAME status + search WHERE as {@see self::query()} (via
	 * {@see self::build_list_criteria()}), and ignores paging / sort, so the count always
	 * describes the full set the page is a window onto.
	 *
	 * @param array<string, mixed> $args Owner, cursor, status and search filters.
	 * @return int The matching contract count.
	 * @throws \RuntimeException If the read fails: a failed read must not look like a zero count.
	 */
	public function count( array $args = array() ): int {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );

		list( $where_sql, $params ) = $this->build_list_criteria( $args );

		if ( array() === $params ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}" );
		} else {
			// The WHERE placeholders join dynamically, so the sniff sees none in the literal.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $params ) );
		}
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to count contracts: %s', $wpdb->last_error ) ) );
		}

		return Coercion::coerce_int( $total );
	}

	/**
	 * The line-item count per contract - the list "Items" column's read. One
	 * `GROUP BY contract_id` scan of the items table over a page of contract ids,
	 * returned as a map keyed by EVERY requested id (ids with no items filled with
	 * 0), so the caller renders a value for every row without a per-row query. Ids
	 * are de-duplicated and cast to int before binding; an empty request is a no-op.
	 *
	 * @param array<int, int> $contract_ids Contract ids to count items for.
	 * @return array<int, int> Contract id => line-item count, one entry per requested id.
	 * @throws \RuntimeException If the read fails: a failed read must not look like zero items.
	 */
	public function count_items_by_contract( array $contract_ids ): array {
		// Keep only scalar, positive ids (this is a public entry point): casting an object or
		// array with intval would warn and collapse to a bogus 0. Array keys de-duplicate.
		$ids = array();
		foreach ( $contract_ids as $contract_id ) {
			if ( ! is_scalar( $contract_id ) ) {
				continue;
			}
			$id = (int) $contract_id;
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		$ids = array_values( $ids );

		$counts = array_fill_keys( $ids, 0 );
		if ( array() === $ids ) {
			return $counts;
		}

		global $wpdb;

		$table        = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_ITEMS );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// The id placeholders join dynamically, so the sniff sees none in the literal.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT contract_id, COUNT(*) AS total FROM {$table} WHERE contract_id IN ({$placeholders}) GROUP BY contract_id", $ids ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to count contract items: %s', $wpdb->last_error ) ) );
		}

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$cid = Coercion::coerce_int( $row['contract_id'] ?? 0 );
			if ( array_key_exists( $cid, $counts ) ) {
				$counts[ $cid ] = Coercion::coerce_int( $row['total'] ?? 0 );
			}
		}

		return $counts;
	}

	/**
	 * Construct a page of list contracts from fetched rows: row-only, with the linked plan
	 * snapshots loaded in ONE read for the whole page - the one list construction path. A linked
	 * snapshot that is missing or cannot be decoded is left out, as in {@see self::hydrate_row()}.
	 *
	 * @param array<int, mixed> $rows Fetched rows (non-arrays are skipped).
	 * @return array<int, Contract> Contracts in row order.
	 * @throws \RuntimeException If the snapshot read fails.
	 */
	private function contracts_from_rows( array $rows ): array {
		$clean_rows = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$clean_rows[] = self::strip_lock_token( Coercion::coerce_string_keyed( $row ) );
			}
		}

		$snapshot_ids = array();
		foreach ( $clean_rows as $row ) {
			$snapshot_id = Coercion::coerce_nullable_int( $row['plan_snapshot_id'] ?? null );
			if ( null !== $snapshot_id ) {
				$snapshot_ids[ $snapshot_id ] = $snapshot_id;
			}
		}
		$snapshots = $this->find_plan_snapshots( array_values( $snapshot_ids ) );

		$contracts = array();
		foreach ( $clean_rows as $row ) {
			$contract_id = Coercion::coerce_int( $row['id'] ?? null );
			$snapshot_id = Coercion::coerce_nullable_int( $row['plan_snapshot_id'] ?? null );
			$snapshot    = null === $snapshot_id ? null : ( $snapshots[ $snapshot_id ] ?? null );
			// As on a single read, a snapshot of another contract is not this contract's.
			if ( null !== $snapshot && $snapshot->get_contract_id() !== $contract_id ) {
				$snapshot = null;
			}
			$contracts[] = Contract::from_storage( $row, $snapshot );
		}

		return $contracts;
	}

	/**
	 * Use the same clock as lock releases to delimit a multi-batch scan.
	 *
	 * @throws \RuntimeException If the database clock cannot be read.
	 */
	public function get_dispatch_time(): DateTimeImmutable {
		global $wpdb;
		$now = $wpdb->get_var( 'SELECT UTC_TIMESTAMP()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! is_string( $now ) ) {
			throw new \RuntimeException( 'Could not read the dispatch time.' );
		}
		return new DateTimeImmutable( $now, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The due dispatcher's scan: contracts of `$owners` whose selected clock
	 * (payment or event) is at or before `$now` and that carry no live lock. Status is not read:
	 * whether a due contract acts is its owner's decision. Least recently locked first, so a
	 * contract left due by its handler cannot starve the others.
	 *
	 * @param DateTimeImmutable  $now    The cutoff moment; contracts due at or before it.
	 * @param int                $limit  Maximum rows to return (the batch size).
	 * @param array<int, string> $owners Owner slugs whose contracts may be selected.
	 * @param bool               $events Select owner events even when a gateway keeps the payment schedule.
	 * @param bool               $continuation Skip locks released since this scan began.
	 * @return array<int, array{id: int, extension_slug: string, next_payment_gmt?: string, next_event_gmt?: string}> Due rows, least recently locked first, then oldest-due.
	 * @throws \RuntimeException If the scan fails: a failed scan must not look like "nothing due".
	 */
	public function find_due( DateTimeImmutable $now, int $limit, array $owners, bool $events = false, bool $continuation = false ): array {
		if ( $limit < 1 ) {
			return array();
		}

		$owners = array_values( array_unique( array_map( 'strval', $owners ) ) );
		if ( array() === $owners ) {
			return array();
		}

		global $wpdb;

		$contracts          = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$cutoff             = self::format_utc( $now );
		$owner_placeholders = implode( ', ', array_fill( 0, count( $owners ), '%s' ) );
		$no_live_lock       = self::NO_LIVE_LOCK;

		$column = $events ? 'next_event_gmt' : 'next_payment_gmt';
		$source = $events ? '' : 'AND schedule_source = %s';
		$args   = array_merge( $owners, array( $cutoff ) );
		if ( ! $events ) {
			$args[] = Contract::SCHEDULE_SOURCE_ENGINE;
		}
		if ( $continuation ) {
			$source .= ' AND ( locked_until_gmt IS NULL OR locked_until_gmt < %s )';
			$args[]  = $cutoff;
		}
		$args[] = $limit;

		// Table names cannot be bound, so they are interpolated. Every value is a placeholder.
		// The owner placeholder list is generated, one `%s` per owner in `$args`.
		// Driven by the `due_owner` or `event_owner` index; schedule source and lock are residual filters, and lock
		// liveness is read on the database clock, not `$now`. Every contract is stamped by its
		// creation lock's release; the sort filesorts the owners' due backlog and `LIMIT` bounds it.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, extension_slug, {$column}
				FROM {$contracts}
				WHERE extension_slug IN ( {$owner_placeholders} ) AND {$column} IS NOT NULL AND {$column} <= %s
				  {$source}
				  AND {$no_live_lock}
				ORDER BY locked_until_gmt ASC, {$column} ASC, id ASC
				LIMIT %d",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read due contracts: %s', $wpdb->last_error ) ) );
		}

		$result = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$result[] = array(
				'id'             => Coercion::coerce_int( $row['id'] ?? 0 ),
				'extension_slug' => Coercion::coerce_string( $row['extension_slug'] ?? '' ),
				$column          => Coercion::coerce_string( $row[ $column ] ?? '' ),
			);
		}

		return $result;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Take the contract's lock for `$operation`: one conditional UPDATE that lands only on a contract
	 * of `$extension_slug`, while no live lock is held (an expired one is taken over) and every
	 * condition holds, stamped on the database clock. Every contract write is owner-scoped here.
	 *
	 * @param int                  $contract_id    Contract id.
	 * @param string               $extension_slug The expected owning extension.
	 * @param string               $operation      Operation label, 1-64 of `[a-z0-9_-]`.
	 * @param array<string, mixed> $conditions     Contract column => the value the caller read: a
	 *                                             scalar must equal it, null requires NULL. Columns:
	 *                                             {@see self::LOCK_CONDITION_COLUMNS}.
	 * @return ContractLock|null The lock, or null when the contract is locked, missing, of another
	 *                           extension, or a condition fails.
	 * @throws \InvalidArgumentException If `$operation` is not a valid label, or a condition column or value is not accepted.
	 * @throws \RuntimeException If the write fails.
	 */
	public function acquire_lock( int $contract_id, string $extension_slug, string $operation, array $conditions = array() ): ?ContractLock {
		global $wpdb;

		self::assert_operation( $operation );
		list( $condition_sql, $condition_values ) = self::get_condition_clause( $conditions );

		$table        = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$no_live_lock = self::NO_LIVE_LOCK;
		$owner_match  = self::OWNER_MATCH;
		$token        = self::new_token();
		$values       = array_merge( array( $token, ContractLock::TTL_SECONDS, $operation, $contract_id, $extension_slug ), $condition_values );

		$sql = "UPDATE {$table} SET lock_token = %s, locked_until_gmt = DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d SECOND ), lock_operation = %s
			WHERE id = %d AND {$owner_match}{$condition_sql} AND {$no_live_lock}";

		// Fixed SQL fragments only; every value is a placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$updated = $wpdb->query( $wpdb->prepare( $sql, $values ) );

		if ( false === $updated ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to lock contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}

		return 1 === $updated ? new ContractLock( $contract_id, $extension_slug, $operation, $token ) : null;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Whether the contract exists and who holds its lock, read on the database clock. The
	 * operation is set only while the lock is live. Writes use it to shape errors only (it may
	 * lag on a replica), never to decide that a write landed. With `$extension_slug`, a contract
	 * of another extension reads as missing.
	 *
	 * @param int         $contract_id    Contract id.
	 * @param string|null $extension_slug The expected owning extension; null reads any contract.
	 * @return array{exists: bool, operation: ?string}
	 * @throws \RuntimeException If the read fails.
	 */
	private function get_lock_holder( int $contract_id, ?string $extension_slug = null ): array {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );

		$lock_live = self::LOCK_LIVE;
		$sql       = "SELECT {$lock_live} AS live, lock_operation FROM {$table} WHERE id = %d";
		$values    = array( $contract_id );
		if ( null !== $extension_slug ) {
			$sql     .= ' AND ' . self::OWNER_MATCH;
			$values[] = $extension_slug;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $values ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read the lock on contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}

		if ( ! is_array( $row ) ) {
			return array(
				'exists'    => false,
				'operation' => null,
			);
		}

		$live = ! empty( $row['live'] );

		return array(
			'exists'    => true,
			'operation' => $live ? Coercion::coerce_nullable_string( $row['lock_operation'] ?? null ) : null,
		);
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Extend a held lock to a full TTL from the database's now, using its single extend
	 * allowance. Called by {@see self::fence_children()} only, after checking the allowance.
	 *
	 * @param ContractLock $lock The held lock.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws \RuntimeException If the write fails.
	 */
	private function extend_lock( ContractLock $lock ): void {
		global $wpdb;

		$state = $lock->get_state();

		$table      = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$holds_lock = self::HOLDS_LOCK;

		$sql    = "UPDATE {$table} SET locked_until_gmt = DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d SECOND ), write_seq = write_seq + 1 WHERE id = %d AND {$holds_lock}";
		$values = array( ContractLock::TTL_SECONDS, $lock->get_contract_id(), $state->get_token() );

		// Fixed SQL fragments only; every value is a placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$updated = $wpdb->query( $wpdb->prepare( $sql, $values ) );

		if ( false === $updated ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to extend the lock on contract %d: %s', $lock->get_contract_id(), $wpdb->last_error ) ) );
		}

		// The `write_seq` bump makes zero rows mean the lock is no longer held.
		if ( 0 === $updated ) {
			$this->throw_locked( $lock->get_contract_id() );
		}

		$state->stamp( ContractLock::TTL_SECONDS );
		$state->mark_extended();
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Release a lock. Idempotent, and guarded by the token, so it never clears a lock another
	 * operation took over. `locked_until_gmt` keeps the release moment (the dispatch fairness key).
	 *
	 * @param ContractLock $lock The lock.
	 * @throws \RuntimeException If the write fails (the lock is still marked released and expires on its own).
	 */
	public function release_lock( ContractLock $lock ): void {
		global $wpdb;

		$state = $lock->get_state();
		if ( $state->is_released() ) {
			return;
		}

		$token = $state->get_token();
		$state->mark_released();

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET lock_token = NULL, lock_operation = NULL, locked_until_gmt = UTC_TIMESTAMP() WHERE id = %d AND lock_token = %s",
				$lock->get_contract_id(),
				$token
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $updated ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to release the lock on contract %d: %s', $lock->get_contract_id(), $wpdb->last_error ) ) );
		}
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Fence a child-table write (cycles, meta, items, addresses, history, snapshots) made with `$lock`;
	 * within 60 s of the lock's last database stamp it costs no query. Past that, the lock is extended once when
	 * the local estimate gives 120 s or less left; otherwise it is re-verified on the database clock
	 * and trusted for up to 60 s more, extended once with 60 s or less left, and refused once the
	 * extend is used.
	 *
	 * @param ContractLock $lock The held lock.
	 * @throws ContractLockedException If the lock was released, lost or is about to expire.
	 * @throws \RuntimeException If the verify read or the extend write fails.
	 */
	private function fence_children( ContractLock $lock ): void {
		global $wpdb;

		$state = $lock->get_state();
		if ( $state->is_released() ) {
			$this->throw_locked( $lock->get_contract_id() );
		}
		if ( $state->is_trusted() ) {
			return;
		}
		if ( ! $state->has_extended() && $state->is_near_expiry() ) {
			$this->extend_lock( $lock );
			return;
		}

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );

		$sql = "SELECT TIMESTAMPDIFF( SECOND, UTC_TIMESTAMP(), locked_until_gmt ) FROM {$table} WHERE id = %d AND lock_token = %s";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$remaining = $wpdb->get_var( $wpdb->prepare( $sql, $lock->get_contract_id(), $state->get_token() ) );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to verify the lock on contract %d: %s', $lock->get_contract_id(), $wpdb->last_error ) ) );
		}

		// No row: the lock was lost.
		if ( null === $remaining ) {
			$this->throw_locked( $lock->get_contract_id() );
		}

		$state->stamp( Coercion::coerce_int( $remaining ) );
		if ( $state->is_trusted() ) {
			return;
		}
		if ( ! $state->has_extended() ) {
			$this->extend_lock( $lock );
			return;
		}

		$this->throw_locked( $lock->get_contract_id() );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Take the internal lock for a write made without one: null when no contract of
	 * `$extension_slug` has the id (a contract of another extension reads as missing, also while
	 * another operation holds its lock).
	 *
	 * @internal Public for {@see \Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts::update()}, which holds it across its read and write.
	 *
	 * @param int    $contract_id    Contract id.
	 * @param string $extension_slug The expected owning extension.
	 * @throws ContractLockedException If another operation holds the lock.
	 * @throws \RuntimeException If the lock write or the holder read fails.
	 */
	public function acquire_internal_lock( int $contract_id, string $extension_slug ): ?ContractLock {
		$lock = $this->acquire_lock( $contract_id, $extension_slug, self::INTERNAL_LOCK_OPERATION );
		if ( null !== $lock ) {
			return $lock;
		}

		$holder = $this->get_lock_holder( $contract_id, $extension_slug );
		if ( ! $holder['exists'] ) {
			return null;
		}
		throw self::locked_exception( $contract_id, $holder ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception message is not output.
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Release the internal lock. A failed release is logged, not thrown, so it cannot replace the
	 * write's result or exception; the lock expires on its own.
	 *
	 * @internal Public for {@see \Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts::update()}.
	 *
	 * @param ContractLock $lock The internal lock.
	 */
	public function release_internal_lock( ContractLock $lock ): void {
		try {
			$this->release_lock( $lock );
		} catch ( \RuntimeException $e ) {
			wc_get_logger()->warning(
				sprintf( 'ContractRepository: failed to release the internal lock on contract %d; it expires on its own. %s', $lock->get_contract_id(), $e->getMessage() ),
				array(
					'source'      => self::LOG_SOURCE,
					'contract_id' => $lock->get_contract_id(),
				)
			);
		}
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Fence a child write on its first lines: the lock must be for this contract and still trusted
	 * or verifiable. May verify the lock on the database clock and extend it once.
	 *
	 * @param ContractLock $lock        The lock.
	 * @param int          $contract_id The contract being written.
	 * @throws \InvalidArgumentException If the lock is for another contract.
	 * @throws ContractLockedException If the lock was lost.
	 */
	private function fence_child_write( ContractLock $lock, int $contract_id ): void {
		self::assert_lock_for( $lock, $contract_id );
		$this->fence_children( $lock );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Refuse a lock that belongs to another contract.
	 *
	 * @param ContractLock $lock        The lock.
	 * @param int          $contract_id The contract being written.
	 * @throws \InvalidArgumentException If the lock is for another contract.
	 */
	public static function assert_lock_for( ContractLock $lock, int $contract_id ): void {
		if ( $lock->get_contract_id() !== $contract_id ) {
			throw new \InvalidArgumentException( esc_html( sprintf( 'The lock belongs to contract %d, not contract %d.', $lock->get_contract_id(), $contract_id ) ) );
		}
	}

	/**
	 * Refuse a lock whose contract is not of the expected extension. In memory: the owner was
	 * matched when the lock was taken and no contract write changes it.
	 *
	 * @internal Public for {@see \Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts}, which passes the caller's lock and expected owner.
	 *
	 * @param ContractLock $lock           The lock.
	 * @param string       $extension_slug The expected owning extension.
	 * @throws \InvalidArgumentException If the lock is for a contract of another extension.
	 */
	public static function assert_lock_owner( ContractLock $lock, string $extension_slug ): void {
		if ( $lock->get_state()->get_extension_slug() !== $extension_slug ) {
			throw new \InvalidArgumentException( 'The lock is for a contract of another extension.' );
		}
	}

	/**
	 * Refuse a meta write for a contract id no contract of `$extension_slug` has.
	 *
	 * @param int    $contract_id    Contract id.
	 * @param string $extension_slug The expected owning extension.
	 * @return never
	 * @throws \InvalidArgumentException Always.
	 */
	private static function throw_not_found( int $contract_id, string $extension_slug ): void {
		throw new \InvalidArgumentException( esc_html( sprintf( 'No contract of extension "%s" has id %d.', $extension_slug, $contract_id ) ) );
	}

	/**
	 * Throw a conflict carrying the contract's current lock holder, if any.
	 *
	 * @param int $contract_id Contract id.
	 * @return never
	 * @throws ContractLockedException Always.
	 */
	private function throw_locked( int $contract_id ): void {
		throw self::locked_exception( $contract_id, $this->get_lock_holder( $contract_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception message is not output.
	}

	/**
	 * A conflict carrying the holder already read.
	 *
	 * @param int                                     $contract_id Contract id.
	 * @param array{exists: bool, operation: ?string} $holder      The lock holder read.
	 */
	private static function locked_exception( int $contract_id, array $holder ): ContractLockedException {
		return new ContractLockedException( $contract_id, $holder['operation'] );
	}

	/**
	 * Refuse an operation label that is not a slug of 1-64 lowercase letters, digits,
	 * underscores or hyphens (the schedule source rule).
	 *
	 * @param string $operation Operation label.
	 * @throws \InvalidArgumentException If the label is not a valid slug.
	 */
	private static function assert_operation( string $operation ): void {
		if ( ! ArgumentValidator::is_slug( $operation ) ) {
			throw new \InvalidArgumentException( 'A lock operation label must be 1-64 lowercase letters, digits, underscores or hyphens.' );
		}
	}

	/**
	 * Whether the last statement failed on a UNIQUE index (MySQL error 1062), read from the
	 * driver; null when the connection is not mysqli, so the caller reads the row back instead.
	 * The error number does not depend on the server's message language or on a read snapshot.
	 */
	private static function get_duplicate_key_result(): ?bool {
		global $wpdb;

		$dbh = $wpdb->dbh;
		if ( ! $dbh instanceof \mysqli ) {
			return null;
		}

		return 1062 === $dbh->errno;
	}

	/**
	 * A new lock token: 32 hex characters, the `lock_token` column width.
	 */
	private static function new_token(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * The SQL for lock conditions: ` AND <column> = %s` or ` AND <column> IS NULL` per condition,
	 * with the column name taken from the allowlist and every value a placeholder.
	 *
	 * @param array<string, mixed> $conditions Contract column => value.
	 * @return array{0: string, 1: array<int, string>} The SQL fragment and its values.
	 * @throws \InvalidArgumentException If a column is not in the allowlist or a value is neither scalar nor null.
	 */
	private static function get_condition_clause( array $conditions ): array {
		$sql    = '';
		$values = array();
		foreach ( $conditions as $column => $value ) {
			if ( ! isset( self::LOCK_CONDITION_COLUMNS[ $column ] ) ) {
				throw new \InvalidArgumentException( esc_html( sprintf( 'A lock cannot be conditioned on "%s".', $column ) ) );
			}
			$name = self::LOCK_CONDITION_COLUMNS[ $column ];

			if ( null === $value ) {
				$sql .= " AND {$name} IS NULL";
			} elseif ( is_scalar( $value ) ) {
				$sql     .= " AND {$name} = %s";
				$values[] = (string) $value;
			} else {
				throw new \InvalidArgumentException( esc_html( sprintf( 'The lock condition on "%s" must be a scalar or null.', $column ) ) );
			}
		}

		return array( $sql, $values );
	}

	/**
	 * Format a moment as a UTC `Y-m-d H:i:s` column value.
	 *
	 * @param DateTimeImmutable $moment Moment to format.
	 */
	private static function format_utc( DateTimeImmutable $moment ): string {
		return $moment->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Customer-scoped contract list, newest first - the customer portal's list read.
	 *
	 * Hits the `(customer_id, status)` index: scopes to the owner, applies the optional
	 * status filter, and pages. Returns lightweight (row only, no children) {@see Contract}
	 * entities like {@see self::query()} / {@see self::find_summary()} - enough for a list
	 * row without a per-contract child read. An empty result means "this customer has no
	 * matching contracts"; it is never null.
	 *
	 * Takes a WooCommerce-style args array (cf. {@see self::query()}) rather than positional
	 * args, so the shape can widen without a signature change. Ordered by id DESC (monotonic
	 * with creation) so the list is newest-first and stable for paging.
	 *
	 * Each row is row-only (no items / addresses), with its linked plan snapshot
	 * ({@see Contract::get_plan_snapshot()}) loaded in one read for the whole page.
	 *
	 * @param int                       $customer_id Owning customer id.
	 * @param array<string, mixed>|null $args        {
	 *     Optional. Query args.
	 *
	 *     @type int    $limit  Maximum contracts to return. Default 20.
	 *     @type int    $offset Rows to skip (for paging). Default 0.
	 *     @type string|string[] $status Optional status filter: one status or a list of them
	 *                                   ({@see ContractStatus}). Unregistered values are dropped;
	 *                                   ignored when none remain.
	 *     @type string $extension_slug Optional owner filter: only contracts of this extension
	 *                                  (binary, case-sensitive match, as the lock and write
	 *                                  guards use). Absent: every extension.
	 * }
	 * @return array<int, Contract> Contracts the customer owns, newest first.
	 * @throws \RuntimeException If the read fails: a failed read must not look like no contracts.
	 */
	public function find_by_customer_id( int $customer_id, ?array $args = null ): array {
		global $wpdb;

		$args     = $args ?? array();
		$limit    = isset( $args['limit'] ) && is_numeric( $args['limit'] ) ? (int) $args['limit'] : 20;
		$offset   = isset( $args['offset'] ) && is_numeric( $args['offset'] ) ? (int) $args['offset'] : 0;
		$statuses = array_values(
			array_unique(
				array_filter(
					(array) ( $args['status'] ?? array() ),
					static function ( $status ): bool {
						return is_string( $status ) && ContractStatus::is_registered( $status );
					}
				)
			)
		);

		$table  = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$select = self::CONTRACT_SELECT;

		// One query for every shape: the optional status and owner filters join the WHERE,
		// and every value is a placeholder (table names cannot be bound, so the table is
		// interpolated).
		$where  = 'customer_id = %d';
		$params = array( $customer_id );
		if ( array() !== $statuses ) {
			$where .= ' AND status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$params = array_merge( $params, $statuses );
		}
		// A present key always applies and never widens to every owner: the value binds as a
		// string, so a non-scalar or false binds '' and matches nothing (no contract can own
		// an empty slug), and any other scalar binds its string form as an exact owner.
		if ( array_key_exists( 'extension_slug', $args ) ) {
			$where   .= ' AND ' . self::OWNER_MATCH;
			$params[] = Coercion::coerce_string( $args['extension_slug'] );
		}
		$params[] = $limit;
		$params[] = $offset;

		// The WHERE placeholders join dynamically, so the sniff cannot count them.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$select}
				FROM {$table}
				WHERE {$where}
				ORDER BY id DESC
				LIMIT %d OFFSET %d",
				$params
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read the contracts of customer %d: %s', $customer_id, $wpdb->last_error ) ) );
		}

		return $this->contracts_from_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Contracts of `$extension_slug` with a billing or shipping address whose email equals `$email`,
	 * newest first, each once. The match uses the addresses table's collation through its `email`
	 * index: on default installs (`utf8mb4_unicode_520_ci`) case- and accent-insensitive (`é` = `e`,
	 * `ß` = `ss`), trailing spaces ignored. The value is matched as given: the facade trims it.
	 * Row-only reads, with the linked plan snapshots loaded in one read.
	 *
	 * @param string $email          The address email to match.
	 * @param string $extension_slug The owning extension.
	 * @param int    $limit          Maximum contracts to return.
	 * @param int    $offset         Contracts to skip (for paging).
	 * @return array<int, Contract> Contracts newest first.
	 * @throws \RuntimeException If the read fails: a failed read must not look like no contracts.
	 */
	public function find_by_address_email( string $email, string $extension_slug, int $limit, int $offset ): array {
		global $wpdb;

		$contracts   = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$addresses   = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_ADDRESSES );
		$select      = self::CONTRACT_SELECT;
		$owner_match = self::OWNER_MATCH;

		// A subquery, not a join: a contract with the email on both addresses is returned once. The
		// owner placeholder comes from OWNER_MATCH, so the sniff cannot count it.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$select}
				FROM {$contracts}
				WHERE {$owner_match}
				AND id IN ( SELECT contract_id FROM {$addresses} WHERE email = %s )
				ORDER BY id DESC
				LIMIT %d OFFSET %d",
				$extension_slug,
				$email,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( '' !== $wpdb->last_error ) {
			// The message leaves the email out: exception messages end up in logs.
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read the contracts of extension "%s" by address email: %s', $extension_slug, $wpdb->last_error ) ) );
		}

		return $this->contracts_from_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Contracts whose `origin_order_id` is `$order_id`, oldest first. Row-only reads
	 * (no items / addresses), with the linked plan snapshots loaded in one read.
	 *
	 * @param int $order_id Origin order id.
	 * @return array<int, Contract>
	 * @throws \RuntimeException If the read fails: a failed read must not look like an order without contracts.
	 */
	public function find_by_origin_order( int $order_id ): array {
		global $wpdb;

		$table  = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$select = self::CONTRACT_SELECT;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$select} FROM {$table} WHERE origin_order_id = %d ORDER BY id ASC", $order_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read the contracts of order %d: %s', $order_id, $wpdb->last_error ) ) );
		}

		return $this->contracts_from_rows( is_array( $rows ) ? $rows : array() );
	}

	/** Change a single, explicitly typed history record under its contract lock. */
	public function amend_history_entry( int $id, int $entry, string $type, ?array $payload, ContractLock $lock ): bool {
		global $wpdb;
		$this->fence_child_write( $lock, $id );
		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_HISTORY );
		$parents = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$held = self::C_HOLDS_LOCK;
		$join = "{$table} h JOIN {$parents} c ON c.id = h.contract_id";
		$where = "WHERE c.id = %d AND h.id = %d AND h.type = %s AND {$held}";
		$args = array( $id, $entry, $type, $lock->get_state()->get_token() );
		$sql = "DELETE h FROM {$join} {$where}";
		if ( null !== $payload ) {
			$json = wp_json_encode( $payload );
			if ( false === $json ) { throw new \InvalidArgumentException( 'Invalid entry payload.' ); }
			$sql = "UPDATE {$join} SET h.payload = %s {$where}";
			array_unshift( $args, $json );
		}
		return false !== $wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	/** Delete only while this contract remains locked, retaining the parent row on a child-write failure. */
	public function delete_locked( int $id, ContractLock $lock ): bool {
		global $wpdb;
		$this->fence_child_write( $lock, $id );
		$parents = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$held = self::C_HOLDS_LOCK;
		foreach ( array( SchemaInstaller::TABLE_CYCLES, SchemaInstaller::TABLE_SNAPSHOTS, SchemaInstaller::TABLE_CONTRACT_ITEMS, SchemaInstaller::TABLE_CONTRACT_ADDRESSES, SchemaInstaller::TABLE_CONTRACT_META, SchemaInstaller::TABLE_CONTRACT_HISTORY ) as $child ) {
			$table = SchemaInstaller::get_table_name( $child );
			$result = $wpdb->query( $wpdb->prepare( "DELETE x FROM {$table} x JOIN {$parents} c ON c.id = x.contract_id WHERE c.id = %d AND {$held}", $id, $lock->get_state()->get_token() ) );
			if ( false === $result ) { throw new \RuntimeException( 'Could not remove subscription records.' ); }
		}
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE c FROM {$parents} c WHERE c.id = %d AND {$held}", $id, $lock->get_state()->get_token() ) );
		if ( 1 !== $deleted ) { throw new \RuntimeException( 'The contract lock expired before removal completed.' ); }
		return true;
	}

	/**
	 * Delete a contract and its child, cycle, snapshot and history rows. Takes no lock: it is the
	 * engine-internal discard of a contract its creator still holds locked.
	 *
	 * @param int $id Contract id.
	 * @return bool True when the contract row was removed.
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		foreach ( array(
			SchemaInstaller::TABLE_CYCLES,
			SchemaInstaller::TABLE_SNAPSHOTS,
			SchemaInstaller::TABLE_CONTRACT_ITEMS,
			SchemaInstaller::TABLE_CONTRACT_ADDRESSES,
			SchemaInstaller::TABLE_CONTRACT_META,
			SchemaInstaller::TABLE_CONTRACT_HISTORY,
		) as $child ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( SchemaInstaller::get_table_name( $child ), array( 'contract_id' => $id ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), array( 'id' => $id ) );

		return (bool) $deleted;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Add a meta row for a contract of `$extension_slug`, like `add_post_meta()`, under `$lock` or,
	 * without one, under an internal lock taken for the call. With `$unique` the insert checks the
	 * key is absent.
	 *
	 * @param int               $contract_id    Contract id.
	 * @param string            $extension_slug The expected owning extension.
	 * @param string            $key            Meta key.
	 * @param mixed             $value          Meta value; serialized when not scalar.
	 * @param bool              $unique         When true, add nothing if the key already exists.
	 * @param ContractLock|null $lock           The caller's lock on this contract, or null.
	 * @return int|null The new meta row id, or null when `$unique` and the key exists.
	 * @throws \InvalidArgumentException If no contract of that extension has the id, or the lock is for another contract or extension.
	 * @throws ContractLockedException If another operation holds the lock, or `$lock` was lost.
	 * @throws \RuntimeException If the key is longer than the meta_key column (255 characters), or the insert fails.
	 */
	public function add_meta( int $contract_id, string $extension_slug, string $key, $value, bool $unique = false, ?ContractLock $lock = null ): ?int {
		if ( null !== $lock ) {
			self::assert_lock_for( $lock, $contract_id );
			self::assert_lock_owner( $lock, $extension_slug );
			return $this->add_meta_row( $contract_id, $key, $value, $unique, $lock );
		}

		$internal_lock = $this->acquire_internal_lock( $contract_id, $extension_slug );
		if ( null === $internal_lock ) {
			self::throw_not_found( $contract_id, $extension_slug );
		}
		try {
			return $this->add_meta_row( $contract_id, $key, $value, $unique, $internal_lock );
		} finally {
			$this->release_internal_lock( $internal_lock );
		}
	}

	/**
	 * The add behind {@see self::add_meta()}, under a held lock.
	 *
	 * @param int          $contract_id Contract id.
	 * @param string       $key         Meta key.
	 * @param mixed        $value       Meta value; serialized when not scalar.
	 * @param bool         $unique      When true, add nothing if the key already exists.
	 * @param ContractLock $lock        The held lock.
	 * @return int|null The new meta row id, or null when `$unique` and the key exists.
	 */
	private function add_meta_row( int $contract_id, string $key, $value, bool $unique, ContractLock $lock ): ?int {
		// A plain read under the lock, as `add_metadata()` does: every meta writer holds the lock.
		if ( $unique && $this->has_meta_key( $contract_id, $key ) ) {
			return null;
		}

		$meta_id = $this->insert_meta_row( $contract_id, $key, $value, $lock );
		if ( null === $meta_id ) {
			$this->throw_for_empty_meta_insert( $contract_id );
		}

		return $meta_id;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Insert one meta row as `INSERT ... SELECT` from the contract row, so a missing contract
	 * inserts nothing. Callers that add only an absent key read it first, under the lock.
	 *
	 * @param int          $contract_id Contract id.
	 * @param string       $key         Meta key.
	 * @param mixed        $value       Meta value; serialized when not scalar.
	 * @param ContractLock $lock        The held lock.
	 * @return int|null The new meta row id, or null when nothing was inserted.
	 * @throws \InvalidArgumentException If the lock is for another contract.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws \RuntimeException If the key does not fit the meta_key column, or the insert fails.
	 */
	private function insert_meta_row( int $contract_id, string $key, $value, ContractLock $lock ): ?int {
		global $wpdb;

		$meta = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_META );
		ColumnFit::assert_fits_column( $meta, 'meta_key', $key );

		$this->fence_child_write( $lock, $contract_id );

		$contracts = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO {$meta} ( contract_id, meta_key, meta_value ) SELECT c.id, %s, %s FROM {$contracts} c WHERE c.id = %d", $key, maybe_serialize( $value ), $contract_id ) );

		if ( false === $inserted ) {
			$failure = new \RuntimeException( sprintf( 'Failed to add contract meta "%s" for contract %d: %s', esc_html( $key ), (int) $contract_id, esc_html( $wpdb->last_error ) ) );
			$this->throw_if_lock_lost( $lock );
			throw $failure;
		}
		if ( 1 !== (int) $inserted ) {
			return null;
		}

		return (int) $wpdb->insert_id;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Whether the contract has a meta row for `$key`.
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $key         Meta key.
	 * @throws \RuntimeException If the read fails.
	 */
	private function has_meta_key( int $contract_id, string $key ): bool {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_META );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE contract_id = %d AND meta_key = %s LIMIT 1", $contract_id, $key ) );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( sprintf( 'Failed to read contract meta "%s" for contract %d: %s', esc_html( $key ), (int) $contract_id, esc_html( $wpdb->last_error ) ) );
		}

		return null !== $found;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Update the meta rows for `$key` of a contract of `$extension_slug`, like `update_post_meta()`,
	 * under `$lock` or, without one, under an internal lock taken for the call: rewrites every row
	 * for the key, or only the rows holding `$prev_value`, and adds the key when it has no row.
	 *
	 * @param int               $contract_id    Contract id.
	 * @param string            $extension_slug The expected owning extension.
	 * @param string            $key            Meta key.
	 * @param mixed             $value          New value; serialized when not scalar.
	 * @param mixed             $prev_value     Only update rows holding this value; null updates all rows for the key.
	 *                                          Any other value ('' and false included) matches literally.
	 * @param ContractLock|null $lock           The caller's lock on this contract, or null.
	 * @return bool True when a row was added or at least one row changed.
	 * @throws \InvalidArgumentException If no contract of that extension has the id, or the lock is for another contract or extension.
	 * @throws ContractLockedException If another operation holds the lock, or `$lock` was lost.
	 * @throws \RuntimeException If the key is longer than the meta_key column (255 characters), or a write fails.
	 */
	public function update_meta( int $contract_id, string $extension_slug, string $key, $value, $prev_value = null, ?ContractLock $lock = null ): bool {
		if ( null !== $lock ) {
			self::assert_lock_for( $lock, $contract_id );
			self::assert_lock_owner( $lock, $extension_slug );
			return $this->update_meta_value( $contract_id, $key, $value, $prev_value, $lock );
		}

		$internal_lock = $this->acquire_internal_lock( $contract_id, $extension_slug );
		if ( null === $internal_lock ) {
			self::throw_not_found( $contract_id, $extension_slug );
		}
		try {
			return $this->update_meta_value( $contract_id, $key, $value, $prev_value, $internal_lock );
		} finally {
			$this->release_internal_lock( $internal_lock );
		}
	}

	/**
	 * The update behind {@see self::update_meta()}, under a held lock: rewrite the matching rows,
	 * or add the key when it has no row.
	 *
	 * @param int          $contract_id Contract id.
	 * @param string       $key         Meta key.
	 * @param mixed        $value       New value; serialized when not scalar.
	 * @param mixed        $prev_value  Only update rows holding this value; null updates all rows for the key.
	 * @param ContractLock $lock        The held lock.
	 * @return bool True when a row was added or at least one row changed.
	 */
	private function update_meta_value( int $contract_id, string $key, $value, $prev_value, ContractLock $lock ): bool {
		$updated = $this->update_meta_rows( $contract_id, $key, $value, $prev_value, $lock );
		if ( $updated > 0 ) {
			return true;
		}
		if ( $this->has_meta_key( $contract_id, $key ) ) {
			return false;
		}

		$meta_id = $this->insert_meta_row( $contract_id, $key, $value, $lock );
		if ( null === $meta_id ) {
			$this->throw_for_empty_meta_insert( $contract_id );
		}

		return true;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Rewrite the meta rows for `$key` (only those holding `$prev_value`, when given).
	 *
	 * @param int          $contract_id Contract id.
	 * @param string       $key         Meta key.
	 * @param mixed        $value       New value; serialized when not scalar.
	 * @param mixed        $prev_value  Only update rows holding this value; null updates all rows for the key.
	 * @param ContractLock $lock        The held lock.
	 * @return int The number of rows changed.
	 * @throws \InvalidArgumentException If the lock is for another contract.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws \RuntimeException If the write fails.
	 */
	private function update_meta_rows( int $contract_id, string $key, $value, $prev_value, ContractLock $lock ): int {
		global $wpdb;

		$this->fence_child_write( $lock, $contract_id );

		$meta   = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_META );
		$values = array( maybe_serialize( $value ), $contract_id, $key );
		$where  = 'contract_id = %d AND meta_key = %s';
		if ( null !== $prev_value ) {
			$where   .= ' AND meta_value = %s';
			$values[] = maybe_serialize( $prev_value );
		}

		// The WHERE clause is built from fixed fragments above; every value is a placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$meta} SET meta_value = %s WHERE {$where}", $values ) );

		if ( false === $updated ) {
			throw new \RuntimeException( sprintf( 'Failed to update contract meta "%s" for contract %d: %s', esc_html( $key ), (int) $contract_id, esc_html( $wpdb->last_error ) ) );
		}

		return (int) $updated;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Delete the meta rows for `$key` of a contract of `$extension_slug`, like `delete_post_meta()`,
	 * under `$lock` or, without one, under an internal lock taken for the call.
	 *
	 * @param int               $contract_id    Contract id.
	 * @param string            $extension_slug The expected owning extension.
	 * @param string            $key            Meta key.
	 * @param mixed             $value          Only delete rows holding this value; null deletes every row for the key.
	 *                                          Any other value ('' and false included) matches literally.
	 * @param ContractLock|null $lock           The caller's lock on this contract, or null.
	 * @return bool True when at least one row was deleted (false when no contract of that extension has the id).
	 * @throws \InvalidArgumentException If the lock is for another contract or extension.
	 * @throws ContractLockedException If another operation holds the lock, or `$lock` was lost.
	 * @throws \RuntimeException If the delete fails.
	 */
	public function delete_meta( int $contract_id, string $extension_slug, string $key, $value = null, ?ContractLock $lock = null ): bool {
		if ( null !== $lock ) {
			self::assert_lock_for( $lock, $contract_id );
			self::assert_lock_owner( $lock, $extension_slug );
			$deleted = $this->delete_meta_rows( $contract_id, $key, $value, $lock );
			return $deleted > 0;
		}

		$internal_lock = $this->acquire_internal_lock( $contract_id, $extension_slug );
		if ( null === $internal_lock ) {
			return false;
		}
		try {
			$deleted = $this->delete_meta_rows( $contract_id, $key, $value, $internal_lock );
		} finally {
			$this->release_internal_lock( $internal_lock );
		}

		return $deleted > 0;
	}

	/**
	 * Delete the meta rows for `$key` (only those holding `$value`, when given).
	 *
	 * @param int          $contract_id Contract id.
	 * @param string       $key         Meta key.
	 * @param mixed        $value       Only delete rows holding this value; null deletes every row for the key.
	 * @param ContractLock $lock        The held lock.
	 * @return int The number of rows deleted.
	 * @throws \InvalidArgumentException If the lock is for another contract.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws \RuntimeException If the delete fails.
	 */
	private function delete_meta_rows( int $contract_id, string $key, $value, ContractLock $lock ): int {
		global $wpdb;

		$this->fence_child_write( $lock, $contract_id );

		$meta   = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_META );
		$values = array( $contract_id, $key );
		$where  = 'contract_id = %d AND meta_key = %s';
		if ( null !== $value ) {
			$where   .= ' AND meta_value = %s';
			$values[] = maybe_serialize( $value );
		}

		// The WHERE clause is built from fixed fragments above; every value is a placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$meta} WHERE {$where}", $values ) );

		if ( false === $deleted ) {
			throw new \RuntimeException( sprintf( 'Failed to delete contract meta "%s" for contract %d: %s', esc_html( $key ), (int) $contract_id, esc_html( $wpdb->last_error ) ) );
		}

		return (int) $deleted;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Read contract meta (WordPress `get_post_meta()` semantics), values unserialized,
	 * oldest row first.
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $key         Meta key; empty for every key.
	 * @param bool   $single      With a key: return the first value only.
	 * @return mixed Empty key: `array<string, array<int, mixed>>` of all keys. Key + `$single`:
	 *               the first value, or '' when absent. Key only: the list of values (`[]` when absent).
	 * @throws \RuntimeException If the read fails.
	 */
	public function get_meta( int $contract_id, string $key = '', bool $single = false ) {
		if ( '' === $key ) {
			$all = array();
			foreach ( $this->find_meta_rows( $contract_id, null ) as $row ) {
				$all[ $row['meta_key'] ][] = maybe_unserialize( $row['meta_value'] );
			}

			return $all;
		}

		$values = $this->find_meta_values( $contract_id, $key );

		if ( $single ) {
			return array() === $values ? '' : $values[0];
		}

		return $values;
	}

	/** Missing keys are omitted. Values follow the single-key get_meta() ordering. */
	public function get_meta_for_contracts( array $ids, string $key ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function( $id ) { return $id > 0; } ) ) );
		if ( ! $ids || '' === $key ) { return array(); }
		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_META );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT contract_id,meta_value FROM {$table} WHERE meta_key = %s AND contract_id IN ({$placeholders}) ORDER BY id ASC", array_merge( array( $key ), $ids ) ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) { throw new \RuntimeException( 'Failed to read contract meta: ' . esc_html( $wpdb->last_error ) ); }
		$values = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['contract_id'];
			if ( ! array_key_exists( $id, $values ) ) { $values[ $id ] = maybe_unserialize( $row['meta_value'] ); }
		}
		return $values;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Append a cycle to its chain `(contract_id, kind)` under `$lock`. An unassigned `sequence_no`
	 * becomes the chain's highest plus one, read under the lock before the insert; the chain's
	 * UNIQUE indexes still refuse a taken position or count. Snapshot links are checked first, so a
	 * refused one is never reported as a taken position. The new id is set on the entity.
	 *
	 * @param Cycle        $cycle Cycle to append. Carries its contract id and kind.
	 * @param ContractLock $lock  The caller's lock on the cycle's contract.
	 * @throws DuplicateCycleException If a chain UNIQUE index rejects the row (the position or count is taken).
	 * @throws ContractLockedException If `$lock` was lost.
	 * @throws \InvalidArgumentException If the lock is for another contract, or a linked snapshot is not one of the
	 *                                   contract's of that type.
	 * @throws \RuntimeException If a value is longer than its column, or the link check, the position read or the insert fails.
	 */
	public function append_cycle( Cycle $cycle, ContractLock $lock ): void {
		global $wpdb;

		$this->fence_child_write( $lock, $cycle->get_contract_id() );

		$this->assert_snapshot_links(
			$cycle->get_contract_id(),
			array(
				SnapshotType::PLAN  => $cycle->get_plan_snapshot_id(),
				SnapshotType::ITEMS => $cycle->get_items_snapshot_id(),
			)
		);

		if ( $cycle->awaits_sequence_no() ) {
			$sequence_no = $this->get_next_sequence_no( $cycle->get_contract_id(), $cycle->get_kind() );
			$cycle->assign_sequence_no( $sequence_no );
		}

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );
		$now   = gmdate( 'Y-m-d H:i:s' );

		$columns                     = $cycle->to_storage();
		$columns['date_created_gmt'] = $now;
		$columns['date_updated_gmt'] = $now;

		// Checked first so an over-long value is refused with its column named.
		foreach ( $columns as $column => $value ) {
			if ( is_string( $value ) ) {
				ColumnFit::assert_fits_column( $table, $column, $value );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert( $table, $columns );

		if ( false === $inserted ) {
			$db_error  = $wpdb->last_error;
			$duplicate = self::get_duplicate_key_result();
			if ( null === $duplicate ) {
				$duplicate = $this->is_chain_slot_taken( $cycle );
			}
			if ( $duplicate ) {
				throw new DuplicateCycleException( esc_html( 'Cycle position already exists: ' . $db_error ) );
			}
			$this->throw_if_lock_lost( $lock );
			throw new \RuntimeException( esc_html( 'Failed to insert cycle. ' . $db_error ) );
		}

		$cycle->set_id( (int) $wpdb->insert_id );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Whether the cycle's chain already holds its position or its count: the fallback when the
	 * driver gives no error number. A failed read reads as false, so the caller reports its own
	 * insert failure.
	 *
	 * @param Cycle $cycle Cycle that failed to insert, with its position assigned.
	 */
	private function is_chain_slot_taken( Cycle $cycle ): bool {
		global $wpdb;

		$table  = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );
		$where  = 'contract_id = %d AND kind = %s AND ( sequence_no = %d';
		$values = array( $cycle->get_contract_id(), $cycle->get_kind(), $cycle->get_sequence_no() );
		if ( null !== $cycle->get_count() ) {
			$where   .= ' OR count = %d';
			$values[] = $cycle->get_count();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM `{$table}` WHERE {$where} ) LIMIT 1", $values ) );

		return null !== $found;
	}

	/**
	 * The next position in a chain: its highest `sequence_no` plus one. A plain read under the
	 * caller's lock; inside a caller's REPEATABLE READ transaction a locking read here would
	 * gap-lock the chain index and could deadlock concurrent first appends.
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $kind        Chain kind.
	 * @throws \RuntimeException If the read fails.
	 */
	private function get_next_sequence_no( int $contract_id, string $kind ): int {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$next = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE( MAX( sequence_no ), 0 ) + 1 FROM `{$table}` WHERE contract_id = %d AND kind = %s", $contract_id, $kind ) );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read the next cycle position for contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}

		return Coercion::coerce_int( $next );
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Move a cycle from `$from_status` to `$to_status` under `$lock` in one compare-and-set UPDATE
	 * that lands only while the row still carries `$from_status` and belongs to the lock's
	 * contract. A linked items snapshot is checked in the same statement. A same-status call returns
	 * true once the cycle holds that status and the values.
	 *
	 * @param int                  $cycle_id    Cycle id.
	 * @param string               $from_status The status the caller read; the compare-and-set predicate (not validated).
	 * @param string               $to_status   The status to write; must be a registered cycle status.
	 * @param array<string, mixed> $changes     Optional `order_id` (?int), `reason` (?string), `items_snapshot_id` (?int) and
	 *                                          `expected_total` (money); present keys are written, null clears.
	 * @param ContractLock         $lock        The caller's lock on the cycle's contract.
	 * @return bool True when this caller won the transition (for a same-status call: the cycle holds the status and the values).
	 * @throws InvalidInputException If `$to_status` is not a registered cycle status.
	 * @throws \InvalidArgumentException If the cycle does not exist or belongs to another contract than `$lock`, or
	 *                                   `items_snapshot_id` is not an items snapshot of that contract.
	 * @throws ContractLockedException If `$lock` was lost.
	 * @throws \RuntimeException If the write fails, or the read that tells why it changed no row.
	 */
	public function transition_cycle( int $cycle_id, string $from_status, string $to_status, array $changes, ContractLock $lock ): bool {
		global $wpdb;

		if ( ! CycleStatus::is_registered( $to_status ) ) {
			$error = new InvalidInputException(
				ValidationErrorCode::NOT_REGISTERED,
				'to_status',
				sprintf( 'ContractRepository::transition_cycle(): cycle status "%s" is not registered.', $to_status ),
				array( 'value' => $to_status )
			);
			throw $error; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is not output; the facade escapes it.
		}

		// The contract match is in the UPDATE's WHERE clause: this method knows only the cycle id.
		$this->fence_children( $lock );

		// SET and WHERE keep their own values, so each list only has to follow its own clause.
		$set        = array( 'status = %s' );
		$set_values = array( $to_status );

		if ( array_key_exists( 'order_id', $changes ) ) {
			if ( null === $changes['order_id'] ) {
				$set[] = 'order_id = NULL';
			} else {
				$set[]        = 'order_id = %d';
				$set_values[] = Coercion::coerce_int( $changes['order_id'] );
			}
		}

		if ( array_key_exists( 'reason', $changes ) ) {
			if ( null === $changes['reason'] ) {
				$set[] = 'reason = NULL';
			} else {
				$set[]        = 'reason = %s';
				$set_values[] = Coercion::coerce_string( $changes['reason'] );
			}
		}

		if ( array_key_exists( 'expected_total', $changes ) ) {
			$set[]        = 'expected_total = %s';
			$set_values[] = MoneyScale::normalize_money( $changes['expected_total'] );
		}

		if ( isset( $changes['starts_at_gmt'], $changes['ends_at_gmt'] ) ) {
			$set[]        = 'starts_at_gmt = %s';
			$set_values[] = $changes['starts_at_gmt'];
			$set[]        = 'ends_at_gmt = %s';
			$set_values[] = $changes['ends_at_gmt'];
		}

		$items_snapshot_id = Coercion::coerce_nullable_int( $changes['items_snapshot_id'] ?? null );
		if ( array_key_exists( 'items_snapshot_id', $changes ) ) {
			if ( null === $items_snapshot_id ) {
				$set[] = 'items_snapshot_id = NULL';
			} else {
				$set[]        = 'items_snapshot_id = %d';
				$set_values[] = $items_snapshot_id;
			}
		}

		$set[]        = 'date_updated_gmt = %s';
		$set_values[] = gmdate( 'Y-m-d H:i:s' );

		$where        = 'id = %d AND status = %s AND contract_id = %d';
		$where_values = array( $cycle_id, $from_status, $lock->get_contract_id() );
		if ( null !== $items_snapshot_id ) {
			$snapshots      = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_SNAPSHOTS );
			$where         .= " AND EXISTS ( SELECT 1 FROM {$snapshots} s WHERE s.id = %d AND s.contract_id = %d AND s.type = %s )";
			$where_values[] = $items_snapshot_id;
			$where_values[] = $lock->get_contract_id();
			$where_values[] = SnapshotType::ITEMS;
		}

		$cycles     = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );
		$set_clause = implode( ', ', $set );
		$sql        = "UPDATE {$cycles} SET {$set_clause} WHERE {$where}";

		// The SET and WHERE clauses are built from fixed fragments above; every value is a placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$result = $wpdb->query( $wpdb->prepare( $sql, array_merge( $set_values, $where_values ) ) );

		if ( false === $result ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to transition cycle %d: %s', $cycle_id, $wpdb->last_error ) ) );
		}

		if ( 1 === $wpdb->rows_affected ) {
			return true;
		}

		return $this->classify_lost_transition( $cycle_id, $from_status, $to_status, $changes, $lock );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Tell apart why a cycle transition changed no row, from the stored cycle: a refused items
	 * snapshot throws, also when the status has moved; a same-status call whose status and values
	 * are already stored is a no-op win; anything else is a lost compare-and-set.
	 *
	 * @param int                  $cycle_id    Cycle id.
	 * @param string               $from_status The compare-and-set predicate.
	 * @param string               $to_status   The status written.
	 * @param array<string, mixed> $changes     The changes written, as in {@see self::transition_cycle()}.
	 * @param ContractLock         $lock        The caller's lock.
	 * @return bool True for a same-status no-op, false when the status moved.
	 * @throws \InvalidArgumentException If the cycle does not exist or belongs to another contract than `$lock`, or
	 *                                   `items_snapshot_id` is not an items snapshot of that contract.
	 * @throws \RuntimeException If a read fails.
	 */
	private function classify_lost_transition( int $cycle_id, string $from_status, string $to_status, array $changes, ContractLock $lock ): bool {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT contract_id, status, order_id, reason, items_snapshot_id, expected_total, starts_at_gmt, ends_at_gmt FROM {$table} WHERE id = %d", $cycle_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read cycle %d: %s', $cycle_id, $wpdb->last_error ) ) );
		}
		if ( ! is_array( $row ) ) {
			throw new \InvalidArgumentException( esc_html( sprintf( 'Cycle %d does not exist.', $cycle_id ) ) );
		}

		$contract_id = Coercion::coerce_int( $row['contract_id'] ?? 0 );
		if ( $lock->get_contract_id() !== $contract_id ) {
			throw new \InvalidArgumentException( esc_html( sprintf( 'Cycle %d does not belong to contract %d.', $cycle_id, $lock->get_contract_id() ) ) );
		}

		$this->assert_snapshot_links( $contract_id, array( SnapshotType::ITEMS => Coercion::coerce_nullable_int( $changes['items_snapshot_id'] ?? null ) ) );

		$status = Coercion::coerce_string( $row['status'] ?? '' );

		return $from_status === $to_status && $status === $to_status && self::has_values( $row, $changes );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Whether a stored cycle row already has the values of `$changes`; money is compared at the
	 * stored scale.
	 *
	 * @param array<string, mixed> $row     Cycle row (`order_id`, `reason`, `items_snapshot_id`, `expected_total`).
	 * @param array<string, mixed> $changes Changes, as in {@see self::transition_cycle()}.
	 */
	private static function has_values( array $row, array $changes ): bool {
		foreach ( array( 'order_id', 'items_snapshot_id' ) as $field ) {
			if ( ! array_key_exists( $field, $changes ) ) {
				continue;
			}
			$intended = null === $changes[ $field ] ? null : Coercion::coerce_int( $changes[ $field ] );
			if ( Coercion::coerce_nullable_int( $row[ $field ] ?? null ) !== $intended ) {
				return false;
			}
		}

		if ( array_key_exists( 'expected_total', $changes ) && MoneyScale::normalize_money( $row['expected_total'] ?? '0' ) !== MoneyScale::normalize_money( $changes['expected_total'] ) ) {
			return false;
		}

		if ( array_key_exists( 'reason', $changes ) ) {
			$intended = null === $changes['reason'] ? null : Coercion::coerce_string( $changes['reason'] );
			if ( Coercion::coerce_nullable_string( $row['reason'] ?? null ) !== $intended ) {
				return false;
			}
		}

		foreach ( array( 'starts_at_gmt', 'ends_at_gmt' ) as $field ) {
			if ( isset( $changes[ $field ] ) && $changes[ $field ] !== ( $row[ $field ] ?? null ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A window of a chain's cycles, newest first - the paginated cycle read.
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $kind        Chain kind. Defaults to billing.
	 * @param int    $limit       Maximum rows to return.
	 * @param int    $offset      Rows to skip (for paging).
	 * @return array<int, Cycle> Cycles newest first.
	 * @throws \RuntimeException If the read fails: a failed read must not look like an empty chain.
	 */
	public function find_cycles( int $contract_id, string $kind = Cycle::KIND_BILLING, int $limit = 20, int $offset = 0 ): array {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE contract_id = %d AND kind = %s ORDER BY sequence_no DESC LIMIT %d OFFSET %d", $contract_id, $kind, $limit, $offset ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read the cycles of contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}

		$cycles = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$cycles[] = Cycle::from_storage( Coercion::coerce_string_keyed( $row ) );
			}
		}

		return $cycles;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Add a history entry to a contract of `$extension_slug` in one `INSERT ... SELECT`. With `$lock`
	 * the insert is fenced by it; without one it is scoped by the owner and takes no lock, so no held
	 * lock refuses it (an append-only insert has nothing to read-modify-write). A cycle must be one of
	 * the contract's, checked in the same statement. A taken `creation_key` returns null.
	 *
	 * @param HistoryEntry      $entry          The new entry.
	 * @param string            $extension_slug The expected owning extension.
	 * @param ContractLock|null $lock           The caller's lock on this contract, or null.
	 * @return HistoryEntry|null The stored entry with its id and creation time; null when the key is taken.
	 * @throws \InvalidArgumentException If no contract of that extension has the id, the cycle is not one
	 *                                   of its cycles, or the lock is for another contract or extension.
	 * @throws ContractLockedException If `$lock` was lost.
	 * @throws \RuntimeException If the insert fails.
	 */
	public function add_history_entry( HistoryEntry $entry, string $extension_slug, ?ContractLock $lock = null ): ?HistoryEntry {
		global $wpdb;

		$contract_id = $entry->get_contract_id();
		$cycle_id    = $entry->get_cycle_id();
		if ( null !== $lock ) {
			self::assert_lock_owner( $lock, $extension_slug );
			$this->fence_child_write( $lock, $contract_id );
		}

		$history   = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_HISTORY );
		$contracts = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$cycles    = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );
		$columns   = $entry->to_storage();
		$now       = current_time( 'mysql', true );
		// HistoryEntry::create() refused a payload that cannot be encoded, so this encode succeeds.
		$payload = null === $columns['payload'] ? null : wp_json_encode( $columns['payload'] );

		$select = array( 'c.id', null === $cycle_id ? 'NULL' : 'y.id', '%s' );
		$values = array( $columns['type'] );
		foreach ( array( $columns['creation_key'], $payload ) as $value ) {
			$select[] = null === $value ? 'NULL' : '%s';
			if ( null !== $value ) {
				$values[] = $value;
			}
		}
		$select[] = '%s';
		$values[] = $now;

		$join = '';
		if ( null !== $cycle_id ) {
			$join     = " JOIN {$cycles} y ON y.id = %d AND y.contract_id = c.id";
			$values[] = $cycle_id;
		}
		$where    = 'c.id = %d';
		$values[] = $contract_id;
		if ( null === $lock ) {
			$where   .= ' AND c.' . self::OWNER_MATCH;
			$values[] = $extension_slug;
		}
		$select_list = implode( ', ', $select );

		// A duplicate creation key is an expected outcome, so `$wpdb` must not print or log it;
		// every failure is still read from `last_error` and thrown below.
		$suppressed = $wpdb->suppress_errors( true );
		try {
			// Table names and the select list are built here, never from input; every value is a placeholder.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO {$history} ( contract_id, cycle_id, type, creation_key, payload, date_created_gmt ) SELECT {$select_list} FROM {$contracts} c{$join} WHERE {$where}", $values ) );
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}

		if ( false === $inserted ) {
			$db_error  = $wpdb->last_error;
			$duplicate = self::get_duplicate_key_result();
			if ( null === $duplicate && null !== $columns['creation_key'] ) {
				$duplicate = $this->has_history_creation_key( $contract_id, $columns['creation_key'] );
			}
			// The only UNIQUE index an entry can hit is `creation`, and only with a key.
			if ( true === $duplicate && null !== $columns['creation_key'] ) {
				return null;
			}
			if ( null !== $lock ) {
				$this->throw_if_lock_lost( $lock );
			}
			throw new \RuntimeException( esc_html( sprintf( 'Failed to add a history entry to contract %d: %s', $contract_id, $db_error ) ) );
		}
		if ( 1 !== (int) $inserted ) {
			self::throw_history_target_not_found( $contract_id, $extension_slug, $cycle_id );
		}

		$columns['id']               = (int) $wpdb->insert_id;
		$columns['date_created_gmt'] = $now;
		// Hydrate from the stored JSON, so the returned entry matches a fresh read.
		$columns['payload'] = $payload;

		return HistoryEntry::from_storage( $columns );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Whether the contract already has a history entry with this creation key: the fallback when
	 * the driver gives no error number. A failed read reads as false, so the caller reports its
	 * own insert failure.
	 *
	 * @param int    $contract_id  Contract id.
	 * @param string $creation_key Creation key.
	 */
	private function has_history_creation_key( int $contract_id, string $creation_key ): bool {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_HISTORY );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE contract_id = %d AND creation_key = %s LIMIT 1", $contract_id, $creation_key ) );

		return null !== $found;
	}

	/**
	 * Refuse a history insert that selected no row: the contract of that extension is missing or,
	 * when a cycle is named, the cycle may not be one of its cycles.
	 *
	 * @param int      $contract_id    Contract id.
	 * @param string   $extension_slug The expected owning extension.
	 * @param int|null $cycle_id       The entry's cycle id, or null.
	 * @return never
	 * @throws \InvalidArgumentException Always.
	 */
	private static function throw_history_target_not_found( int $contract_id, string $extension_slug, ?int $cycle_id ): void {
		if ( null === $cycle_id ) {
			self::throw_not_found( $contract_id, $extension_slug );
		}
		throw new \InvalidArgumentException( esc_html( sprintf( 'No contract of extension "%s" has id %d, or cycle %d is not one of its cycles.', $extension_slug, $contract_id, $cycle_id ) ) );
	}

	/**
	 * A window of a contract's history, newest first (insertion order).
	 *
	 * @param int $contract_id Contract id.
	 * @param int $limit       Maximum entries to return.
	 * @param int $offset      Entries to skip (for paging).
	 * @return array<int, HistoryEntry> Entries newest first; empty for an unknown contract.
	 * @throws \RuntimeException If the read fails: a failed read must not look like an empty history.
	 */
	public function find_history( int $contract_id, int $limit = 20, int $offset = 0 ): array {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_HISTORY );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE contract_id = %d ORDER BY id DESC LIMIT %d OFFSET %d", $contract_id, $limit, $offset ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read the history of contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}

		$entries = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$entries[] = HistoryEntry::from_storage( Coercion::coerce_string_keyed( $row ) );
			}
		}

		return $entries;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Delete every history entry of a contract in one statement that deletes only while the caller's
	 * lock is held on the database clock, so a caller that lost its lock after the fence cannot delete
	 * entries a later holder wrote. The fence still refuses a lock for another contract or one already
	 * known lost before any delete runs. The facade checks the lock's owner ({@see self::assert_lock_owner()}).
	 *
	 * @param int          $contract_id Contract id.
	 * @param ContractLock $lock        The caller's lock on this contract.
	 * @return int The number of entries deleted; 0 only once the lock is confirmed held and the contract has none.
	 * @throws \InvalidArgumentException If the lock is for another contract.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws \RuntimeException If the delete, or the lock check after an empty delete, fails.
	 */
	public function delete_history( int $contract_id, ContractLock $lock ): int {
		global $wpdb;

		$this->fence_child_write( $lock, $contract_id );

		$history    = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_HISTORY );
		$contracts  = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$holds_lock = self::C_HOLDS_LOCK;

		// Table names and the lock predicate are constants; every value is a placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE h FROM {$history} h JOIN {$contracts} c ON c.id = h.contract_id WHERE h.contract_id = %d AND {$holds_lock}", $contract_id, $lock->get_state()->get_token() ) );
		if ( false === $deleted ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to delete the history of contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}
		// No row deleted: an empty history, or a lock lost since the fence, which must not read as empty.
		if ( 0 === (int) $deleted ) {
			$holder = $this->find_lost_lock_holder( $lock );
			if ( null !== $holder ) {
				throw self::locked_exception( $contract_id, $holder ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception message is not output.
			}
		}

		return (int) $deleted;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Store a snapshot of a contract under `$lock`. The lock is the contract's existence check, so the
	 * contract is not read. A snapshot is never updated, and is deleted only with its contract. The
	 * facade checks the lock's owner ({@see self::assert_lock_owner()}).
	 *
	 * @param Snapshot     $snapshot The new snapshot. Carries its contract id.
	 * @param ContractLock $lock     The caller's lock on the snapshot's contract.
	 * @return Snapshot The stored snapshot with its id and creation time.
	 * @throws \InvalidArgumentException If the lock is for another contract.
	 * @throws ContractLockedException If `$lock` was lost.
	 * @throws \RuntimeException If the payload cannot be encoded or the insert fails.
	 */
	public function add_snapshot( Snapshot $snapshot, ContractLock $lock ): Snapshot {
		global $wpdb;

		$contract_id = $snapshot->get_contract_id();
		$this->fence_child_write( $lock, $contract_id );

		$table   = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_SNAPSHOTS );
		$columns = $snapshot->to_storage();
		$payload = wp_json_encode( $columns['payload'] );
		// Snapshot::create() checked the payload, but a JsonSerializable value can encode differently now.
		if ( false === $payload ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to add a snapshot to contract %d: the payload cannot be encoded as JSON.', $contract_id ) ) );
		}
		$columns['payload']          = $payload;
		$columns['date_created_gmt'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert( $table, $columns );
		if ( false === $inserted ) {
			$db_error = $wpdb->last_error;
			$this->throw_if_lock_lost( $lock );
			throw new \RuntimeException( esc_html( sprintf( 'Failed to add a snapshot to contract %d: %s', $contract_id, $db_error ) ) );
		}

		$columns['id'] = (int) $wpdb->insert_id;

		// Hydrated from the stored JSON, so the returned snapshot matches a fresh read.
		return Snapshot::from_storage( $columns );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * The newest snapshots of a contract, newest first (insertion order). A snapshot whose payload
	 * cannot be decoded is left out, so one bad row does not block the others.
	 *
	 * @param int         $contract_id Contract id.
	 * @param string|null $type        One of {@see SnapshotType}, or null for every type.
	 * @param int         $limit       Maximum snapshots to read.
	 * @return array<int, Snapshot> Snapshots newest first; empty for an unknown contract.
	 * @throws \RuntimeException If the read fails: a failed read must not look like a contract without snapshots.
	 */
	public function find_snapshots( int $contract_id, ?string $type, int $limit ): array {
		global $wpdb;

		$table  = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_SNAPSHOTS );
		$where  = 'contract_id = %d';
		$values = array( $contract_id );
		if ( null !== $type ) {
			$where   .= ' AND type = %s';
			$values[] = $type;
		}
		$values[] = $limit;

		// The WHERE clause is built from fixed fragments above; every value is a placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d", $values ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read the snapshots of contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}

		$snapshots = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$snapshot = self::snapshot_from_row( $row );
			if ( null !== $snapshot ) {
				$snapshots[] = $snapshot;
			}
		}

		return $snapshots;
	}

	/**
	 * All cycles linked to `$order_id`, across kinds and contracts. `order_id` is a
	 * non-1:1 reference (an aggregate order may serve many cycles), so this returns
	 * every match.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return array<int, Cycle> Cycles linked to the order, newest first.
	 * @throws \RuntimeException If the read fails: a failed read must not look like an order that bills no cycle.
	 */
	public function find_cycles_by_order_id( int $order_id ): array {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY id DESC", $order_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read the cycles of order %d: %s', $order_id, $wpdb->last_error ) ) );
		}

		$cycles = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$cycles[] = Cycle::from_storage( Coercion::coerce_string_keyed( $row ) );
			}
		}

		return $cycles;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * A meta insert that selected no contract row: the contract does not exist.
	 *
	 * @param int $contract_id Contract id.
	 * @return never
	 * @throws \InvalidArgumentException Always.
	 */
	private function throw_for_empty_meta_insert( int $contract_id ): void {
		throw new \InvalidArgumentException( esc_html( sprintf( 'Contract %d does not exist.', $contract_id ) ) );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * After a failed child insert, report a lost lock: throws when `$lock` is no longer held on an
	 * existing contract. Returns when it is held, the contract is gone, or the check fails, so the
	 * caller goes on with its own error.
	 *
	 * @param ContractLock $lock The caller's lock.
	 * @throws ContractLockedException If the lock was lost.
	 */
	private function throw_if_lock_lost( ContractLock $lock ): void {
		try {
			$holder = $this->find_lost_lock_holder( $lock );
		} catch ( \RuntimeException $e ) {
			return;
		}

		if ( null !== $holder && $holder['exists'] ) {
			throw self::locked_exception( $lock->get_contract_id(), $holder ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception message is not output.
		}
	}

	/**
	 * The lock holder when `$lock` is no longer held, read on the database clock; null only when it
	 * is held. One read gives both facts from the same row. A contract that is gone reads as not
	 * held, with `exists` false.
	 *
	 * @param ContractLock $lock The caller's lock.
	 * @return array{exists: bool, operation: ?string}|null
	 * @throws \RuntimeException If the read fails.
	 */
	private function find_lost_lock_holder( ContractLock $lock ): ?array {
		global $wpdb;

		$contract_id = $lock->get_contract_id();
		$contracts   = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$holds_lock  = self::HOLDS_LOCK;
		$lock_live   = self::LOCK_LIVE;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT ( {$holds_lock} ) AS held, {$lock_live} AS live, lock_operation FROM {$contracts} WHERE id = %d", $lock->get_state()->get_token(), $contract_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to check the lock on contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}

		if ( ! is_array( $row ) ) {
			return array(
				'exists'    => false,
				'operation' => null,
			);
		}
		if ( ! empty( $row['held'] ) ) {
			return null;
		}

		return array(
			'exists'    => true,
			'operation' => ! empty( $row['live'] ) ? Coercion::coerce_nullable_string( $row['lock_operation'] ?? null ) : null,
		);
	}

	/**
	 * Read one snapshot by id, contract and type.
	 *
	 * @param int    $snapshot_id Snapshot id.
	 * @param int    $contract_id Contract the snapshot must belong to.
	 * @param string $type        Type the snapshot must have, one of {@see SnapshotType}.
	 * @return Snapshot|null The snapshot; null when no snapshot matches all three or its payload cannot be decoded.
	 * @throws \RuntimeException If the read fails.
	 */
	public function find_snapshot( int $snapshot_id, int $contract_id, string $type ): ?Snapshot {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_SNAPSHOTS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND contract_id = %d AND type = %s", $snapshot_id, $contract_id, $type ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read snapshot %d: %s', $snapshot_id, $wpdb->last_error ) ) );
		}

		return is_array( $row ) ? self::snapshot_from_row( $row ) : null;
	}

	/**
	 * Build a snapshot from a stored row; null when its payload cannot be decoded. Writes only store
	 * valid JSON, so such a row is corrupt, and every read treats it as missing so it cannot block others.
	 *
	 * @param array<mixed> $row Snapshot row.
	 */
	private static function snapshot_from_row( array $row ): ?Snapshot {
		try {
			return Snapshot::from_storage( Coercion::coerce_string_keyed( $row ) );
		} catch ( \UnexpectedValueException $e ) {
			return null;
		}
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Check snapshot links in one query, without reading the payloads; no query when none is given.
	 * Snapshots are never updated, and are deleted only with their contract, so the answer still
	 * holds when the link is written.
	 *
	 * @param int                     $contract_id  Contract the snapshots must belong to.
	 * @param array<string, int|null> $snapshot_ids Snapshot id (or null) keyed by the type the link needs.
	 * @throws \InvalidArgumentException If a snapshot does not exist, is of another contract or has another type.
	 * @throws \RuntimeException If the read fails.
	 */
	private function assert_snapshot_links( int $contract_id, array $snapshot_ids ): void {
		global $wpdb;

		$ids = array();
		foreach ( $snapshot_ids as $type => $snapshot_id ) {
			if ( null !== $snapshot_id ) {
				$ids[ $type ] = $snapshot_id;
			}
		}
		if ( array() === $ids ) {
			return;
		}

		$table        = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_SNAPSHOTS );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$values       = array_merge( array( $contract_id ), array_values( $ids ) );

		// The IN() placeholders are built per id, so the sniff cannot count them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, type FROM {$table} WHERE contract_id = %d AND id IN ( {$placeholders} )", $values ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to check the snapshots of contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}

		$types = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$types[ Coercion::coerce_int( $row['id'] ?? null ) ] = Coercion::coerce_string( $row['type'] ?? null );
			}
		}

		foreach ( $ids as $type => $snapshot_id ) {
			if ( ( $types[ $snapshot_id ] ?? null ) !== $type ) {
				self::throw_snapshot_not_found( $snapshot_id, $type, $contract_id );
			}
		}
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Refuse a link to a snapshot that does not exist, is of another contract or has another type.
	 *
	 * @param int    $snapshot_id Snapshot id.
	 * @param string $type        Type the link needs.
	 * @param int    $contract_id Contract the snapshot must belong to.
	 * @return never
	 * @throws \InvalidArgumentException Always.
	 */
	private static function throw_snapshot_not_found( int $snapshot_id, string $type, int $contract_id ): void {
		throw new \InvalidArgumentException( esc_html( sprintf( 'Contract %1$d has no snapshot %2$d of type "%3$s".', $contract_id, $snapshot_id, $type ) ) );
	}

	/**
	 * Read the plan snapshots of a page of contracts in one query. A snapshot whose payload cannot be
	 * decoded is left out, as a missing one is.
	 *
	 * @param array<int, int> $snapshot_ids Distinct snapshot ids.
	 * @return array<int, Snapshot> Snapshots keyed by id.
	 * @throws \RuntimeException If the read fails: a failed read must not look like contracts without a snapshot.
	 */
	private function find_plan_snapshots( array $snapshot_ids ): array {
		global $wpdb;

		if ( array() === $snapshot_ids ) {
			return array();
		}

		$table        = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_SNAPSHOTS );
		$placeholders = implode( ', ', array_fill( 0, count( $snapshot_ids ), '%d' ) );
		$values       = array_merge( $snapshot_ids, array( SnapshotType::PLAN ) );

		// The IN() placeholders are built per id, so the sniff cannot count them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id IN ( {$placeholders} ) AND type = %s", $values ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read plan snapshots: %s', $wpdb->last_error ) ) );
		}

		$snapshots = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$snapshot = self::snapshot_from_row( $row );
			if ( null !== $snapshot ) {
				$snapshots[ (int) $snapshot->get_id() ] = $snapshot;
			}
		}

		return $snapshots;
	}

	/**
	 * Read the contract row by id.
	 *
	 * @param int $id Contract id.
	 * @return array<string, mixed>|null
	 * @throws \RuntimeException If the read fails.
	 */
	private function find_contract_row( int $id ): ?array {
		global $wpdb;

		$table  = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$select = self::CONTRACT_SELECT;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$select} FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		// A failed read must not look like a missing contract.
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read contract %d: %s', $id, $wpdb->last_error ) ) );
		}

		return is_array( $row ) ? self::strip_lock_token( Coercion::coerce_string_keyed( $row ) ) : null;
	}

	/**
	 * Drop the lock token from a fetched contract row: it never leaves storage.
	 *
	 * @param array<string, mixed> $row Contract row.
	 * @return array<string, mixed>
	 */
	private static function strip_lock_token( array $row ): array {
		unset( $row['lock_token'] );

		return $row;
	}

	/**
	 * Write contract columns (plus `date_updated_gmt`, and a `write_seq` bump so a matched row
	 * always counts as changed) in one UPDATE that matches only while `$lock` lives. Strings are
	 * checked against their column lengths first, since WordPress runs without strict SQL modes
	 * and MySQL would shorten them.
	 *
	 * @param int                            $contract_id Contract id.
	 * @param array<string, int|string|null> $columns     Contract column values keyed by column name (from {@see Contract::to_storage()}).
	 * @param ContractLock                   $lock        The held lock.
	 * @return int The number of rows the statement changed.
	 * @throws \RuntimeException If a value is longer than its column, or the write fails.
	 */
	private function write_contract_row( int $contract_id, array $columns, ContractLock $lock ): int {
		global $wpdb;

		$table                       = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$columns['date_updated_gmt'] = gmdate( 'Y-m-d H:i:s' );

		foreach ( $columns as $column => $value ) {
			if ( is_string( $value ) ) {
				ColumnFit::assert_fits_column( $table, $column, $value );
			}
		}

		$assignments = array( '`write_seq` = `write_seq` + 1' );
		$values      = array();

		foreach ( $columns as $column => $value ) {
			if ( null === $value ) {
				$assignments[] = "`{$column}` = NULL";
				continue;
			}
			$assignments[] = "`{$column}` = %s";
			$values[]      = (string) $value;
		}

		$values[] = $contract_id;
		$values[] = $lock->get_state()->get_token();
		$set      = implode( ', ', $assignments );
		$fence    = self::HOLDS_LOCK;

		// Column names come from the entity's storage keys, never from input; every value is a placeholder.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET {$set} WHERE `id` = %d AND {$fence}", $values ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		if ( false === $updated ) {
			throw new \RuntimeException( 'Failed to update contract.' );
		}

		return (int) $updated;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Replace a contract's item rows: insert the new rows, then delete every other row of the
	 * contract. A failed insert removes the rows it added and keeps the old set; a failed delete
	 * leaves old and new rows side by side, never an empty set, and the next replacement repairs it.
	 *
	 * @param int                              $contract_id Contract id.
	 * @param array<int, array<string, mixed>> $items       Item rows.
	 * @param ContractLock                     $lock        The held lock.
	 * @throws \InvalidArgumentException If the lock is for another contract.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws \RuntimeException If an insert or the delete fails.
	 */
	private function replace_items( int $contract_id, array $items, ContractLock $lock ): void {
		global $wpdb;

		$this->fence_child_write( $lock, $contract_id );

		$table   = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_ITEMS );
		$new_ids = $this->insert_items( $contract_id, $items, $lock );
		$values  = array_merge( array( $contract_id ), $new_ids );
		$keep    = array() === $new_ids ? '' : ' AND id NOT IN ( ' . implode( ', ', array_fill( 0, count( $new_ids ), '%d' ) ) . ' )';

		// The NOT IN placeholders join dynamically, so the sniff cannot count them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE contract_id = %d{$keep}", $values ) );
		if ( false === $deleted ) {
			throw new \RuntimeException( sprintf( 'Failed to delete old item rows for contract %d: %s', (int) $contract_id, esc_html( $wpdb->last_error ) ) );
		}
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Replace a contract's address rows: upsert each given type in place, then delete the
	 * types no longer given. A failure in between leaves a stale type, never a missing one.
	 *
	 * @param int                                 $contract_id Contract id.
	 * @param array<string, array<string, mixed>> $addresses   Address rows keyed by type.
	 * @param ContractLock                        $lock        The held lock.
	 * @throws \InvalidArgumentException If the lock is for another contract.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws \RuntimeException If an upsert or the delete fails.
	 */
	private function replace_addresses( int $contract_id, array $addresses, ContractLock $lock ): void {
		global $wpdb;

		$this->fence_child_write( $lock, $contract_id );

		$table   = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_ADDRESSES );
		$columns = array_merge( array( 'contract_id', 'address_type' ), Contract::ADDRESS_FIELDS );

		$column_list = implode( ', ', $columns );
		$updates     = implode(
			', ',
			array_map(
				static function ( string $column ): string {
					return "{$column} = VALUES({$column})";
				},
				Contract::ADDRESS_FIELDS
			)
		);

		foreach ( $addresses as $type => $address ) {
			$record       = $this->address_record( $contract_id, (string) $type, $address );
			$placeholders = array();
			$values       = array();
			foreach ( $columns as $column ) {
				$value = $record[ $column ];
				if ( null === $value ) {
					$placeholders[] = 'NULL';
					continue;
				}
				if ( is_string( $value ) ) {
					ColumnFit::assert_fits_column( $table, $column, $value );
				}
				$placeholders[] = '%s';
				$values[]       = (string) $value;
			}
			$placeholder_list = implode( ', ', $placeholders );

			// Column names come from Contract::ADDRESS_FIELDS, never from input; every value is a placeholder.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$upserted = $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} ( {$column_list} ) VALUES ( {$placeholder_list} ) ON DUPLICATE KEY UPDATE {$updates}", $values ) );
			if ( false === $upserted ) {
				throw new \RuntimeException( sprintf( 'Failed to write %s address row for contract %d: %s', esc_html( (string) $type ), (int) $contract_id, esc_html( $wpdb->last_error ) ) );
			}
		}

		$types  = array_map( 'strval', array_keys( $addresses ) );
		$values = array_merge( array( $contract_id ), $types );
		$keep   = array() === $types ? '' : ' AND address_type NOT IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' )';

		// The NOT IN placeholders join dynamically, so the sniff cannot count them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE contract_id = %d{$keep}", $values ) );
		if ( false === $deleted ) {
			throw new \RuntimeException( sprintf( 'Failed to delete address rows for contract %d: %s', (int) $contract_id, esc_html( $wpdb->last_error ) ) );
		}
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Insert line items for a contract under `$lock`. A failed insert best-effort deletes the rows
	 * this call added, then throws.
	 *
	 * @param int                              $contract_id Contract id.
	 * @param array<int, array<string, mixed>> $items       Item rows.
	 * @param ContractLock                     $lock        The held lock.
	 * @return array<int, int> The new row ids, in order.
	 * @throws \InvalidArgumentException If the lock is for another contract.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws \RuntimeException If an insert fails.
	 */
	private function insert_items( int $contract_id, array $items, ContractLock $lock ): array {
		global $wpdb;

		$this->fence_child_write( $lock, $contract_id );

		$table   = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_ITEMS );
		$new_ids = array();

		foreach ( $items as $item ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$inserted = $wpdb->insert(
				$table,
				array(
					'contract_id'  => $contract_id,
					'item_name'    => Coercion::coerce_string( $item['item_name'] ?? null ),
					'item_type'    => Coercion::coerce_string( $item['item_type'] ?? null, 'line_item' ),
					'product_id'   => isset( $item['product_id'] ) ? Coercion::coerce_int( $item['product_id'] ) : null,
					'variation_id' => isset( $item['variation_id'] ) ? Coercion::coerce_int( $item['variation_id'] ) : null,
					'quantity'     => Coercion::coerce_string( $item['quantity'] ?? null, '1' ),
					'subtotal'     => Coercion::coerce_string( $item['subtotal'] ?? null, '0' ),
					'total'        => Coercion::coerce_string( $item['total'] ?? null, '0' ),
					'taxes'        => isset( $item['taxes'] ) ? wp_json_encode( $item['taxes'] ) : null,
				)
			);

			if ( false === $inserted ) {
				$error = $wpdb->last_error;
				if ( array() !== $new_ids ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ( " . implode( ', ', array_fill( 0, count( $new_ids ), '%d' ) ) . ' )', $new_ids ) );
				}
				throw new \RuntimeException( sprintf( 'Failed to insert item row for contract %d: %s', (int) $contract_id, esc_html( $error ) ) );
			}

			$new_ids[] = (int) $wpdb->insert_id;
		}

		return $new_ids;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- @throws also lists exceptions raised by the methods called.
	/**
	 * Insert addresses for a contract under `$lock`.
	 *
	 * @param int                                 $contract_id Contract id.
	 * @param array<string, array<string, mixed>> $addresses   Address rows keyed by type.
	 * @param ContractLock                        $lock        The held lock.
	 * @throws \InvalidArgumentException If the lock is for another contract.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws \RuntimeException If an insert fails.
	 */
	private function insert_addresses( int $contract_id, array $addresses, ContractLock $lock ): void {
		global $wpdb;

		$this->fence_child_write( $lock, $contract_id );

		foreach ( $addresses as $type => $address ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$inserted = $wpdb->insert( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_ADDRESSES ), $this->address_record( $contract_id, (string) $type, $address ) );
			if ( false === $inserted ) {
				throw new \RuntimeException( sprintf( 'Failed to insert %s address row for contract %d: %s', esc_html( (string) $type ), (int) $contract_id, esc_html( $wpdb->last_error ) ) );
			}
		}
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * An address row as stored.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param string               $type        Address type.
	 * @param array<string, mixed> $address     Address fields.
	 * @return array<string, int|string|null>
	 */
	private function address_record( int $contract_id, string $type, array $address ): array {
		$record = array(
			'contract_id'  => $contract_id,
			'address_type' => $type,
		);

		foreach ( Contract::ADDRESS_FIELDS as $column ) {
			$record[ $column ] = isset( $address[ $column ] ) ? Coercion::coerce_string( $address[ $column ] ) : null;
		}

		return $record;
	}

	/**
	 * Load line items for a contract.
	 *
	 * @param int $contract_id Contract id.
	 * @return array<int, array<string, mixed>>
	 * @throws \RuntimeException If the read fails: a failed read must not look like a contract without items.
	 */
	private function find_items( int $contract_id ): array {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_ITEMS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE contract_id = %d ORDER BY id ASC", $contract_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read the items of contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}

		return Coercion::coerce_list_of_arrays( $rows );
	}

	/**
	 * Load addresses for a contract, keyed by address type.
	 *
	 * @param int $contract_id Contract id.
	 * @return array<string, array<string, mixed>>
	 * @throws \RuntimeException If the read fails: a failed read must not look like a contract without addresses.
	 */
	private function find_addresses( int $contract_id ): array {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_ADDRESSES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE contract_id = %d", $contract_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( sprintf( 'Failed to read the addresses of contract %d: %s', $contract_id, $wpdb->last_error ) ) );
		}

		$by_type = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$by_type[ Coercion::coerce_string( $row['address_type'] ?? null ) ] = Coercion::coerce_string_keyed( $row );
			}
		}

		return $by_type;
	}

	/**
	 * Unserialized values stored under `$key` for a contract, oldest first.
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $key         Meta key.
	 * @return array<int, mixed>
	 * @throws \RuntimeException If the read fails.
	 */
	private function find_meta_values( int $contract_id, string $key ): array {
		$values = array();
		foreach ( $this->find_meta_rows( $contract_id, $key ) as $row ) {
			$values[] = maybe_unserialize( $row['meta_value'] );
		}

		return $values;
	}

	/**
	 * Raw meta rows for a contract, optionally for one key, by id ascending.
	 *
	 * @param int         $contract_id Contract id.
	 * @param string|null $key         Meta key, or null for every key.
	 * @return array<int, array{meta_key: string, meta_value: string}>
	 * @throws \RuntimeException If the read fails.
	 */
	private function find_meta_rows( int $contract_id, ?string $key ): array {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_META );

		if ( null === $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$table} WHERE contract_id = %d ORDER BY id ASC", $contract_id ), ARRAY_A );
		} else {
			// The engine's own contract-meta columns, not post/order meta; the
			// slow-meta-query heuristic does not apply.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$table} WHERE contract_id = %d AND meta_key = %s ORDER BY id ASC", $contract_id, $key ), ARRAY_A );
		}

		// Callers decide writes from meta; a failed read must not look like an absent key.
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( sprintf( 'Failed to read contract meta for contract %d: %s', (int) $contract_id, esc_html( $wpdb->last_error ) ) );
		}

		$result = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$result[] = array(
					'meta_key'   => Coercion::coerce_string( $row['meta_key'] ?? null ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => Coercion::coerce_string( $row['meta_value'] ?? null ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				);
			}
		}

		return $result;
	}
}
