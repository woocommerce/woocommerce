<?php
/**
 * Owns the engine's baseline database tables (plan, contract, cycle and contract history tables).
 * Mirrors the order/HPOS conventions: BIGINT UNSIGNED ids, `*_gmt` datetime
 * columns, JSON columns for policy bundles, no foreign-key constraints. A chain is
 * not a stored table: it is the pair `(contract_id, kind)` on the cycle rows.
 *
 * Pre-freeze, tables are private and mutable: schema changes ship via a `VERSION`
 * bump that re-runs dbDelta, not migrations. Install runs through
 * {@see self::maybe_install()} (a version-gated check on boot), as the engine is
 * bundled rather than independently activated.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Schema installer and table-name resolver.
 */
final class SchemaInstaller {

	/**
	 * Schema version. Bump when the CREATE TABLE statements change so the
	 * version-gated install runs dbDelta again.
	 *
	 * 1.0.0 - baseline plan and contract tables.
	 * 2.0.0 - cycle-chain model: contract as live source of truth (schedule, snapshot
	 *         references, totals, stamps); immutable cycle records keyed on
	 *         `(contract_id, kind)`; per-contract snapshots.
	 * 2.1.0 - rename `app_id` to `extension_slug` in plan_groups table.
	 * 2.1.1 - add `status` and `sort_order` columns to plans table.
	 * 2.2.0 - dispatcher columns: cycle `claimed_until` (crash-recovery claim) and
	 *         reserved `retry_at`; a `due_contract (status, next_payment_gmt)` index on
	 *         contracts for the batch due scan.
	 * 2.3.0 - catalog flatten: drop the plan_groups table; plans lose group_id and
	 *         options, gain merchant_code (UNIQUE).
	 * 2.4.0 - owner-scoped due scan: `due_owner (extension_slug, next_payment_gmt)` replaces
	 *         `due_contract (status, next_payment_gmt)` and makes the contracts
	 *         `extension_slug` index redundant (dropped); pre-freeze, existing tables must be
	 *         recreated to drop the old indexes.
	 * 2.5.0 - contracts `customer_id`, `currency`, `selling_plan_id`, `start_gmt` nullable;
	 *         contract_meta indexes `meta_key_value` and `contract_meta_key_value` (HPOS
	 *         shape) replace `contract_key`; pre-freeze, recreate the tables.
	 * 2.6.0 - plans drop `description`, `category`, `sort_order`, `merchant_code`,
	 *         `inventory_policy` and their indexes; `billing_policy` nullable; an
	 *         `extension_status (extension_slug, status)` index; new selling_plan_meta
	 *         table (HPOS-style indexes); pre-freeze, recreate the tables.
	 * 2.7.0 - due dispatch: contracts gain a nullable `claimed_until` (the
	 *         due-dispatch claim); contracts `schedule_source` is VARCHAR(64) (it holds
	 *         extension and gateway slugs) and defaults to 'subscriptions_engine' (was
	 *         'primitive'); cycles drop the `due (kind, status, starts_at_gmt)` index (the
	 *         due dispatcher scans contracts, and no cycle read filters on those columns).
	 *         dbDelta adds the column and widens `schedule_source` in place, but does not
	 *         drop the index or rename stored 'primitive' rows (which the due scan skips):
	 *         pre-freeze, recreate the tables.
	 * 2.8.0 - contract lock: contracts gain `lock_token`, `locked_until_gmt`, `lock_operation`,
	 *         a `write_seq` counter bumped by every row write, and a binary-collated
	 *         `creation_key` with a `creation (extension_slug, creation_key)` UNIQUE index;
	 *         contracts and cycles drop `claimed_until`. Pre-freeze, recreate the tables.
	 * 2.9.0 - owner columns compare binary: `extension_slug` on plans, contracts and cycles uses
	 *         the table charset's `_bin` collation, so every owner match and the `creation`
	 *         UNIQUE index are exact for case and accents. Pre-freeze, recreate the tables.
	 * 2.10.0 - new contract_history table: per-contract extension records (type, optional cycle,
	 *          opaque JSON payload, a binary-collated `creation_key` unique per contract), read
	 *          newest first through the `contract` index. dbDelta creates it; nothing to recreate.
	 * 2.11.0 - contract_addresses gain an `email` index for the owner-scoped address email read.
	 *          dbDelta adds it; nothing to recreate.
	 * 2.12.0 - snapshots written by the owning extension: contracts drop `items_snapshot_id` (only
	 *          cycles link an items snapshot); snapshots name their `type` column as contract_history
	 *          does, key it with `contract_type (contract_id, type)`, and have no `parent` index.
	 *          Pre-freeze, recreate the tables.
	 *
	 * Pre-freeze, tables are recreated rather than migrated. dbDelta adds columns but
	 * does not change an existing column's nullability or drop unused ones, so a dev box
	 * on an earlier schema must drop and recreate the tables (and clear VERSION_OPTION)
	 * to pick up such changes - in-place ALTERs and backfills arrive with the freeze.
	 */
	private const VERSION = '2.12.0';

	/**
	 * Option key tracking the installed schema version.
	 */
	private const VERSION_OPTION = 'wc_subscriptions_engine_db_version';

	/**
	 * Logical table identifiers - keys map to unprefixed table names.
	 */
	public const TABLE_PLANS              = 'plans';
	public const TABLE_PLAN_META          = 'plan_meta';
	public const TABLE_CONTRACTS          = 'contracts';
	public const TABLE_CONTRACT_ITEMS     = 'contract_items';
	public const TABLE_CONTRACT_ADDRESSES = 'contract_addresses';
	public const TABLE_CONTRACT_META      = 'contract_meta';
	public const TABLE_CYCLES             = 'cycles';
	public const TABLE_SNAPSHOTS          = 'snapshots';
	public const TABLE_CONTRACT_HISTORY   = 'contract_history';

	/**
	 * Resolve a logical identifier to its prefixed table name.
	 *
	 * @param string $logical One of the TABLE_* constants.
	 * @return string Prefixed table name.
	 * @throws \InvalidArgumentException If $logical is unknown.
	 */
	public static function get_table_name( string $logical ): string {
		global $wpdb;

		$names = self::get_table_names( $wpdb->prefix );

		if ( ! isset( $names[ $logical ] ) ) {
			throw new \InvalidArgumentException(
				sprintf( 'Unknown subscriptions-engine table identifier: %s', esc_html( $logical ) )
			);
		}

		return $names[ $logical ];
	}

	/**
	 * Install or upgrade the tables when the stored version is behind the code.
	 *
	 * Cheap to call on every boot: it is a single option read in the common case.
	 */
	public static function maybe_install(): void {
		if ( self::is_current() ) {
			return;
		}

		self::install();
	}

	/**
	 * Install (or upgrade) the tables. Idempotent - dbDelta handles the diff.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $wpdb->get_charset_collate();
		$names   = self::get_table_names( $wpdb->prefix );

		foreach ( self::get_table_definitions( $names, $collate, $wpdb->charset ) as $sql ) {
			dbDelta( $sql );
		}

		update_option( self::VERSION_OPTION, self::VERSION );
	}

	/**
	 * Drop the tables and clear schema metadata.
	 *
	 * Intended for uninstall paths only, never deactivation.
	 */
	public static function uninstall(): void {
		global $wpdb;

		// TODO: Decide what happens to the tables on uninstall (keep or drop the data).

		delete_option( self::VERSION_OPTION );
	}

	/**
	 * Whether the installed schema version matches SchemaInstaller::get_version().
	 */
	public static function is_current(): bool {
		return self::get_version() === self::get_database_version();
	}

	/**
	 * Get the schema version for this class.
	 */
	public static function get_version(): string {
		return self::VERSION;
	}

	/**
	 * Get the installed schema version from the database.
	 */
	public static function get_database_version(): ?string {
		$database_version = get_option( self::VERSION_OPTION );
		if ( ! is_string( $database_version ) ) {
			return null;
		}
		return $database_version;
	}

	/**
	 * Map of logical => prefixed table names, keyed by TABLE_* constants. Contract
	 * tables use the `wc_subscription_*` prefix (what the data represents), independent
	 * of the code-ownership namespace boundary.
	 *
	 * @param string $prefix Usually `$wpdb->prefix`.
	 * @return array<string, string>
	 */
	private static function get_table_names( string $prefix ): array {
		return array(
			self::TABLE_PLANS              => $prefix . 'wc_selling_plans',
			self::TABLE_PLAN_META          => $prefix . 'wc_selling_plan_meta',
			self::TABLE_CONTRACTS          => $prefix . 'wc_subscription_contracts',
			self::TABLE_CONTRACT_ITEMS     => $prefix . 'wc_subscription_contract_items',
			self::TABLE_CONTRACT_ADDRESSES => $prefix . 'wc_subscription_contract_addresses',
			self::TABLE_CONTRACT_META      => $prefix . 'wc_subscription_contract_meta',
			self::TABLE_CYCLES             => $prefix . 'wc_subscription_cycles',
			self::TABLE_SNAPSHOTS          => $prefix . 'wc_subscription_snapshots',
			self::TABLE_CONTRACT_HISTORY   => $prefix . 'wc_subscription_contract_history',
		);
	}

	/**
	 * CREATE TABLE statements, formatted for dbDelta.
	 *
	 * Formatting is fragile: dbDelta parses with regex (each column on its own line,
	 * two spaces between name and type, `KEY` not `INDEX`, no trailing comma before
	 * PRIMARY KEY). Do not reformat these without re-testing dbDelta diffing.
	 *
	 * @param array<string, string> $names   Map of logical => prefixed table names.
	 * @param string                $collate Charset/collate clause from $wpdb.
	 * @param string                $charset Table charset from $wpdb, or '' for the server default.
	 * @return array<int, string>
	 */
	private static function get_table_definitions( array $names, string $collate, string $charset ): array {
		$plans              = $names[ self::TABLE_PLANS ];
		$plan_meta          = $names[ self::TABLE_PLAN_META ];
		$contracts          = $names[ self::TABLE_CONTRACTS ];
		$contract_items     = $names[ self::TABLE_CONTRACT_ITEMS ];
		$contract_addresses = $names[ self::TABLE_CONTRACT_ADDRESSES ];
		$contract_meta      = $names[ self::TABLE_CONTRACT_META ];
		$cycles             = $names[ self::TABLE_CYCLES ];
		$snapshots          = $names[ self::TABLE_SNAPSHOTS ];
		$contract_history   = $names[ self::TABLE_CONTRACT_HISTORY ];

		// Mirrors the HPOS orders meta table indexes, including its meta_value prefix length.
		$meta_value_index_length = max( min( absint( apply_filters( 'woocommerce_database_max_index_length', 191 ) ), 767 ) - 8 - 100 - 1, 20 );

		// Owner columns and the creation key compare binary: values differing only in case or
		// accents are distinct, as in the engine's PHP comparisons. For owners this backs up the
		// facades, which refuse any slug outside `[a-z0-9_-]{1,64}`. The collation ignores trailing
		// spaces, so they are refused at the boundary: in owner slugs by the facades, and creation
		// keys are trimmed by the entity.
		$binary_collate = '' === $charset ? '' : " COLLATE {$charset}_bin";

		// The three policies are opaque JSON payloads of the owning extension; the engine
		// checks their shape only. `extension_slug` is the owner (nullable while owner
		// registration semantics are still open). `extension_status` keys owner-scoped
		// reads filtered by status. Keep the `name` width in step with Plan::NAME_MAX_LENGTH.
		$plans_sql = "CREATE TABLE {$plans} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(255) NOT NULL,
  billing_policy JSON NULL,
  delivery_policy JSON NULL,
  pricing_policy JSON NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  extension_slug VARCHAR(64){$binary_collate} NULL,
  date_created_gmt DATETIME NOT NULL,
  date_updated_gmt DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY extension_status (extension_slug, status)
) {$collate};";

		// Keep the `meta_key` widths, here and in the contract meta table, in step with
		// ArgumentValidator::META_KEY_MAX_LENGTH.
		$plan_meta_sql = "CREATE TABLE {$plan_meta} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  plan_id BIGINT UNSIGNED NOT NULL,
  meta_key VARCHAR(255) NOT NULL,
  meta_value LONGTEXT NULL,
  PRIMARY KEY  (id),
  KEY meta_key_value (meta_key(50), meta_value(20)),
  KEY plan_meta_key_value (plan_id, meta_key(100), meta_value({$meta_value_index_length}))
) {$collate};";

		// The contract row is the live source of truth: the totals and stamps are live
		// values, not caches of cycles. The `due_owner (extension_slug, next_payment_gmt)` index
		// keys the batch dispatcher's scan (owner equality, then a range on the due date);
		// `due` is retained for next-bill-cache lookups keyed the other way. `origin_order_id`
		// is NULLABLE (a manual/admin contract has no origin order); `customer_id`, `currency`,
		// `selling_plan_id` and `start_gmt` are NULLABLE until the extension supplies them. There is no generic
		// `cycle_count` - counters are per-chain, derived as `MAX(count)` over
		// `(contract_id, kind)`. `currency` is first-class (forward-compat for multi-currency
		// recurring; today the store base currency). `schedule_source` records
		// who keeps the payment schedule: the engine ('subscriptions_engine', the only
		// source the due scan dispatches) or a gateway or extension that keeps its own.
		// `lock_token` / `locked_until_gmt` / `lock_operation` hold the per-contract lock (live
		// while `locked_until_gmt` is ahead of the DB clock). `write_seq` is bumped by every row
		// write, so a write that matches the row always changes it (zero rows = not matched).
		// `creation` makes an extension's optional `creation_key` unique (NULL keys never
		// collide); 64 + 100 characters stay within the 767-byte key limit of older InnoDB
		// row formats. The key is opaque, so it compares binary, as the owner does; the entity
		// trims keys because the collation ignores trailing spaces.
		$contracts_sql = "CREATE TABLE {$contracts} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  status VARCHAR(20) NOT NULL,
  customer_id BIGINT UNSIGNED NULL,
  currency CHAR(3) NULL,
  selling_plan_id BIGINT UNSIGNED NULL,
  origin_order_id BIGINT UNSIGNED NULL,
  extension_slug VARCHAR(64){$binary_collate} NULL,
  payment_method VARCHAR(100) NULL,
  payment_method_title VARCHAR(200) NULL,
  payment_token_id BIGINT UNSIGNED NULL,
  start_gmt DATETIME NULL,
  next_payment_gmt DATETIME NULL,
  lock_token CHAR(32) NULL,
  locked_until_gmt DATETIME NULL,
  lock_operation VARCHAR(64) NULL,
  write_seq BIGINT UNSIGNED NOT NULL DEFAULT 0,
  creation_key VARCHAR(100){$binary_collate} NULL,
  plan_snapshot_id BIGINT UNSIGNED NULL,
  billing_total DECIMAL(26,8) NOT NULL DEFAULT 0,
  discount_total DECIMAL(26,8) NOT NULL DEFAULT 0,
  shipping_total DECIMAL(26,8) NOT NULL DEFAULT 0,
  tax_total DECIMAL(26,8) NOT NULL DEFAULT 0,
  last_payment_gmt DATETIME NULL,
  last_attempt_gmt DATETIME NULL,
  trial_end_gmt DATETIME NULL,
  end_gmt DATETIME NULL,
  schedule_source VARCHAR(64) NOT NULL DEFAULT 'subscriptions_engine',
  date_created_gmt DATETIME NOT NULL,
  date_updated_gmt DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY customer_status (customer_id, status),
  KEY due (next_payment_gmt, status),
  KEY due_owner (extension_slug, next_payment_gmt),
  KEY origin_order (origin_order_id),
  UNIQUE KEY creation (extension_slug, creation_key)
) {$collate};";

		$contract_items_sql = "CREATE TABLE {$contract_items} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  contract_id BIGINT UNSIGNED NOT NULL,
  item_name VARCHAR(255) NOT NULL,
  item_type VARCHAR(32) NOT NULL,
  product_id BIGINT UNSIGNED NULL,
  variation_id BIGINT UNSIGNED NULL,
  quantity DECIMAL(12,4) NOT NULL DEFAULT 1,
  subtotal DECIMAL(26,8) NOT NULL DEFAULT 0,
  total DECIMAL(26,8) NOT NULL DEFAULT 0,
  taxes JSON NULL,
  PRIMARY KEY  (id),
  KEY contract (contract_id)
) {$collate};";

		// One billing + one shipping address per contract: composite PK on
		// (contract_id, address_type). `email` keys the owner-scoped address email read on a
		// 191-character prefix: 191 utf8mb4 characters (4 bytes each) fit the 767-byte index limit.
		// Keep the `email` width in step with Api\Contracts::ADDRESS_EMAIL_MAX_LENGTH.
		$contract_addresses_sql = "CREATE TABLE {$contract_addresses} (
  contract_id BIGINT UNSIGNED NOT NULL,
  address_type VARCHAR(20) NOT NULL,
  first_name TEXT NULL,
  last_name TEXT NULL,
  company TEXT NULL,
  address_1 TEXT NULL,
  address_2 TEXT NULL,
  city TEXT NULL,
  state TEXT NULL,
  postcode TEXT NULL,
  country TEXT NULL,
  email VARCHAR(320) NULL,
  phone VARCHAR(100) NULL,
  PRIMARY KEY  (contract_id, address_type),
  KEY email (email(191))
) {$collate};";

		$contract_meta_sql = "CREATE TABLE {$contract_meta} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  contract_id BIGINT UNSIGNED NOT NULL,
  meta_key VARCHAR(255) NOT NULL,
  meta_value LONGTEXT NULL,
  PRIMARY KEY  (id),
  KEY meta_key_value (meta_key(50), meta_value(20)),
  KEY contract_meta_key_value (contract_id, meta_key(100), meta_value({$meta_value_index_length}))
) {$collate};";

		// Immutable billing records. A chain is the pair `(contract_id, kind)` - there is
		// no chains table - so cycles carry both directly. `chain_seq` (UNIQUE) keeps a
		// chain from holding two cycles at one position; `chain_count` (UNIQUE) is the
		// per-charge idempotency anchor, with `count` nullable so non-counting cycles
		// (e.g. future trial periods) coexist freely under MySQL's NULL-distinct rule.
		// `order_id` is non-1:1 (an aggregate order may serve many cycles); `contract_kind`
		// serves targeted per-chain reads (MAX(count), head).
		// `retry_at` is reserved (additive) for a later retry/dunning pass - not wired yet.
		$cycles_sql = "CREATE TABLE {$cycles} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  contract_id BIGINT UNSIGNED NOT NULL,
  kind VARCHAR(20) NOT NULL DEFAULT 'billing',
  sequence_no INT UNSIGNED NOT NULL,
  count INT UNSIGNED NULL,
  status VARCHAR(20) NOT NULL,
  reason TEXT NULL,
  starts_at_gmt DATETIME NOT NULL,
  ends_at_gmt DATETIME NOT NULL,
  expected_total DECIMAL(26,8) NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL,
  plan_snapshot_id BIGINT UNSIGNED NULL,
  items_snapshot_id BIGINT UNSIGNED NULL,
  order_id BIGINT UNSIGNED NULL,
  extension_slug VARCHAR(64){$binary_collate} NULL,
  retry_at DATETIME NULL,
  date_created_gmt DATETIME NOT NULL,
  date_updated_gmt DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY chain_seq (contract_id, kind, sequence_no),
  UNIQUE KEY chain_count (contract_id, kind, count),
  KEY order_id (order_id),
  KEY contract_kind (contract_id, kind)
) {$collate};";

		// Per-contract snapshots, written on the owning extension's command and never updated: an
		// opaque JSON `payload` with the format version (`schema_version`) the extension sets and
		// reads. `parent_id` is the extension's reference to the source (for example the plan).
		// `contract_type` serves the newest-first read by type (InnoDB appends `id` to it). LONGTEXT
		// payload for the MySQL 5.6 floor (no JSON column type).
		$snapshots_sql = "CREATE TABLE {$snapshots} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  contract_id BIGINT UNSIGNED NOT NULL,
  type VARCHAR(20) NOT NULL,
  parent_id BIGINT UNSIGNED NULL,
  schema_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  payload LONGTEXT NOT NULL,
  date_created_gmt DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY contract_type (contract_id, type)
) {$collate};";

		// The engine's generic per-contract record store, written on the owning extension's command
		// (history is its first use): an extension `type` slug, an optional cycle of the contract,
		// an opaque JSON `payload` and insertion order. `contract` serves the newest-first read
		// (InnoDB appends `id` to it, so `ORDER BY id DESC` needs no filesort). `creation` makes an
		// optional `creation_key` unique per contract (NULL keys never collide); binary, as the
		// contract creation key, and trimmed by the entity because the collation ignores trailing
		// spaces. `type` admits lowercase ASCII only, so it needs no binary collation.
		$contract_history_sql = "CREATE TABLE {$contract_history} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  contract_id BIGINT UNSIGNED NOT NULL,
  cycle_id BIGINT UNSIGNED NULL,
  type VARCHAR(64) NOT NULL,
  creation_key VARCHAR(100){$binary_collate} NULL,
  payload LONGTEXT NULL,
  date_created_gmt DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY contract (contract_id),
  UNIQUE KEY creation (contract_id, creation_key)
) {$collate};";

		return array(
			$plans_sql,
			$plan_meta_sql,
			$contracts_sql,
			$contract_items_sql,
			$contract_addresses_sql,
			$contract_meta_sql,
			$cycles_sql,
			$snapshots_sql,
			$contract_history_sql,
		);
	}
}
