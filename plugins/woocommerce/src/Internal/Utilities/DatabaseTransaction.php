<?php
/**
 * DatabaseTransaction class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Utilities;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Utilities\StringUtil;

defined( 'ABSPATH' ) || exit;

/**
 * A database transaction that one caller owns from start to end.
 *
 * While the transaction is open, wc_transaction_query() sets savepoints instead of starting and ending
 * transactions, so a caller that opens and closes its own transaction inside it does not end it early.
 * When run() ends, it always commits or rolls back what it opened, even when a caller inside it left a
 * transaction open. Outside run(), wc_transaction_query() works as it always did.
 *
 * When a caller started a transaction with wc_transaction_query() before run(), run() works in a savepoint
 * inside it, so the caller's commit or rollback decides the outcome, as on code without run().
 *
 * When a query inside run() hits a deadlock, a lock wait timeout or a MariaDB snapshot conflict, the database
 * rolls back the transaction or that one query, so run() rolls back the rest and returns a WP_Error. When run() owns the transaction, autocommit
 * is off while it runs, so the queries after a deadlock roll back too. Inside a transaction that a caller
 * started, they commit one by one, as on code without run().
 *
 * When the connection drops and wpdb reconnects, the server rolls back the transaction, so run() returns the same
 * WP_Error. The queries after the reconnect run on the new connection with autocommit on, so they are not undone.
 *
 * Unless autocommit is known to be off after such an error, the queries after it might be stored, so run() returns
 * that WP_Error even when the callback returns its own WP_Error or throws. When autocommit is off, nothing after the
 * error is stored, so the callback's WP_Error or exception is passed on.
 *
 * Raw START TRANSACTION, COMMIT or ROLLBACK queries and DDL statements still end the transaction, because
 * MySQL commits before them. The queries after them commit or roll back when run() ends.
 *
 * @internal
 * @since 11.4.0
 */
final class DatabaseTransaction {

	/**
	 * Error numbers of a snapshot conflict (MariaDB with innodb_snapshot_isolation), a lock wait timeout and a deadlock.
	 */
	private const LOST_WRITE_ERRNOS = array( 1020, 1205, 1213 );

	/**
	 * Number of open levels: the transaction, then one per savepoint. 0 when no transaction is owned.
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Whether wc_transaction_query() started a transaction outside run() that it has not ended yet.
	 *
	 * @var bool
	 */
	private static $caller_open = false;

	/**
	 * Whether the outermost run() watches its queries for an error that lost the write.
	 *
	 * @var bool
	 */
	private static $watching = false;

	/**
	 * Whether a query inside the outermost run() hit an error that lost the write.
	 *
	 * @var bool
	 */
	private static $lost = false;

	/**
	 * Callbacks that wait for the outermost run() to commit, each with the depth it was added at.
	 *
	 * @var array<int, array{callable, int}>
	 */
	private static $after_commit = array();

	/**
	 * Connection handle that the outermost run() started its transaction or savepoint on.
	 *
	 * @var object|null
	 */
	private static $connection = null;

	/**
	 * Run the callback in a transaction. Commit when it returns, roll back when it returns a WP_Error or
	 * throws. Inside another run(), or inside a transaction that wc_transaction_query() started, the callback
	 * runs in a savepoint.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed What the callback returns, or a WP_Error when a query hit an error that lost the write. That
	 *               WP_Error replaces the callback's own WP_Error only when the change might be partly stored.
	 * @throws \Throwable What the callback throws, after the rollback, unless the change might be partly stored.
	 */
	public static function run( callable $callback ) {
		if ( ! self::is_enabled() ) {
			return $callback();
		}

		$joined      = 0 === self::$depth && self::$caller_open;
		$level       = $joined ? 1 : self::$depth;
		$outermost   = ! self::$watching;
		$autocommit  = 0 === $level && self::is_autocommit_on();
		self::$depth = $level;
		$started     = false;
		$result      = null;
		$callbacks   = array();
		try {
			if ( $autocommit ) {
				self::query( 'SET autocommit = 0' );
			}
			self::start();
			$started = true;
			if ( $outermost ) {
				// Read after the start, because a reconnect on START TRANSACTION starts it on the new connection.
				self::$connection = self::connection();
				self::$lost       = false;
				self::$watching   = true;
				add_filter( 'query', array( self::class, 'watch' ) );
			}
			$result = $callback();
			self::end( $level, ! is_wp_error( $result ) );
			$should_report_lost = self::$lost && ( ! is_wp_error( $result ) || ! self::is_autocommit_off() );
		} catch ( \Throwable $e ) {
			// Rolling back to a savepoint that was never set is itself a database error.
			if ( $started ) {
				self::end( $level, false );
			}
			if ( ! self::$lost || self::is_autocommit_off() ) {
				throw $e;
			}
			self::log_replaced_exception( $e );
			$should_report_lost = true;
		} finally {
			if ( $outermost ) {
				$callbacks          = self::$after_commit;
				self::$after_commit = array();
				remove_filter( 'query', array( self::class, 'watch' ) );
				self::$watching   = false;
				self::$lost       = false;
				self::$connection = null;
			}
			if ( $autocommit ) {
				self::query( 'SET autocommit = 1' );
			}
			self::$depth = $joined ? 0 : $level;
		}

		if ( $should_report_lost ) {
			return new \WP_Error(
				'woocommerce_transaction_rolled_back',
				__( 'The change might not have been saved. Check it and try again.', 'woocommerce' ),
				array( 'status' => 409 )
			);
		}

		foreach ( $callbacks as list( $callback ) ) {
			$callback();
		}

		return $result;
	}

	/**
	 * Run a callback once the outermost run() has committed, or now when no run() is open. It does not run when the
	 * level it was added in, or one around it, rolls back.
	 *
	 * @param callable $callback Callback to run. It must not throw, because the change is already saved.
	 */
	public static function after_commit( callable $callback ): void {
		if ( ! self::$watching ) {
			$callback();
			return;
		}
		self::$after_commit[] = array( $callback, self::$depth );
	}

	/**
	 * Log an exception that run() replaces with its lost-write WP_Error, so its message is not lost. run() promises
	 * that WP_Error, so a logger that throws is ignored.
	 *
	 * @param \Throwable $exception Exception that the callback threw.
	 */
	private static function log_replaced_exception( \Throwable $exception ): void {
		try {
			wc_get_logger()->error(
				sprintf( 'A transaction lost its write after the connection dropped, and its callback threw: %s', $exception->getMessage() ),
				array( 'source' => 'woocommerce-transactions' )
			);
		} catch ( \Throwable $logging_error ) {
			unset( $logging_error );
		}
	}

	/**
	 * Whether run() uses a transaction. With WC_USE_TRANSACTIONS false, it calls the callback without one.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		wc_maybe_define_constant( 'WC_USE_TRANSACTIONS', true );
		return Constants::is_true( 'WC_USE_TRANSACTIONS' );
	}

	/**
	 * Whether run() owns an open transaction.
	 *
	 * @return bool
	 */
	public static function is_open(): bool {
		return self::$depth > 0;
	}

	/**
	 * Record a start, commit or rollback that wc_transaction_query() sent outside run().
	 *
	 * @param string $type Types: start, commit, rollback.
	 */
	public static function track_caller( string $type ): void {
		self::$caller_open = 'commit' !== $type && 'rollback' !== $type;
	}

	/**
	 * Note an error of the previous query that lost the write. WordPress applies the query filter before it
	 * clears the error of the previous query.
	 *
	 * @param mixed $query Query, returned unchanged.
	 * @return mixed
	 */
	public static function watch( $query ) {
		self::check_last_error();
		return $query;
	}

	/**
	 * Start the transaction, or set a savepoint inside the open one. Other code uses run(). wc_transaction_query()
	 * calls this method inside an open transaction, and the test bootstrap calls it one time, because the test
	 * case owns the transaction that every test runs in.
	 */
	public static function start(): void {
		self::query( 0 === self::$depth ? 'START TRANSACTION' : 'SAVEPOINT wc_' . self::$depth );
		++self::$depth;
	}

	/**
	 * Release or roll back the latest savepoint for wc_transaction_query(). At the first level, commit or roll
	 * back the transaction, as wc_transaction_query() always did.
	 *
	 * @param bool $commit Whether to keep the changes.
	 */
	public static function close_latest( bool $commit ): void {
		self::end( self::$depth - 1, $commit );
	}

	/**
	 * Close the given level and every level that a caller left open inside it. After an error that lost the
	 * write, roll back instead of committing. A COMMIT that fails, for example on a Galera certification conflict
	 * or a connection lost during it, counts as a lost write, as does one that runs on a new connection after a reconnect. Only these statements are checked for a new connection,
	 * because drop-ins like HyperDB switch the handle to a replica for reads.
	 *
	 * @param int  $level  Level to close. 0 is the transaction itself.
	 * @param bool $commit Whether to keep the changes.
	 */
	private static function end( int $level, bool $commit ): void {
		self::check_last_error();
		$commit = $commit && ! self::$lost;
		$level  = max( 0, $level );
		if ( 0 === $level ) {
			if ( ! self::query( $commit ? 'COMMIT' : 'ROLLBACK' ) && $commit ) {
				// A failed COMMIT can leave the transaction open, and the next SET autocommit = 1 would commit it.
				self::query( 'ROLLBACK', true );
				self::$lost = self::$lost || self::$watching;
			}
		} else {
			// A deadlock already dropped the savepoint, so rolling back to it is expected to fail.
			self::query( ( $commit ? 'RELEASE SAVEPOINT wc_' : 'ROLLBACK TO SAVEPOINT wc_' ) . $level, self::$lost );
		}
		self::check_last_error();
		if ( self::$watching && self::connection() !== self::$connection ) {
			self::$lost = true;
		}
		foreach ( self::$after_commit as $key => list( $callback, $depth ) ) {
			if ( $depth <= $level ) {
				continue;
			}
			if ( $commit && ! self::$lost ) {
				self::$after_commit[ $key ][1] = $level;
			} else {
				unset( self::$after_commit[ $key ] );
			}
		}
		self::$depth = $level;
	}

	/**
	 * Handle of the connection that wpdb sent the latest query on.
	 *
	 * @return object|null
	 */
	private static function connection() {
		global $wpdb;

		return $wpdb->dbh ?? null;
	}

	/**
	 * Mark the transaction lost when the previous query hit one of LOST_WRITE_ERRNOS. The server ends the
	 * message of each with "try restarting transaction", which covers database drivers other than mysqli.
	 */
	private static function check_last_error(): void {
		global $wpdb;

		if ( ! self::$watching || self::$lost || empty( $wpdb->last_error ) ) {
			return;
		}

		$dbh        = self::connection();
		$errno      = $dbh instanceof \mysqli ? mysqli_errno( $dbh ) : 0; // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- wpdb does not expose the error number.
		self::$lost = in_array( $errno, self::LOST_WRITE_ERRNOS, true )
			|| StringUtil::ends_with( rtrim( (string) $wpdb->last_error ), 'try restarting transaction' );
	}

	/**
	 * Whether the connection commits each query on its own, which MySQL does by default.
	 *
	 * @return bool
	 */
	private static function is_autocommit_on(): bool {
		global $wpdb;

		return '1' === (string) $wpdb->get_var( 'SELECT @@autocommit' );
	}

	/**
	 * Whether the connection reports that autocommit is off. A failed read is not, because the queries might then
	 * have been stored.
	 *
	 * @return bool
	 */
	private static function is_autocommit_off(): bool {
		global $wpdb;

		return '0' === (string) $wpdb->get_var( 'SELECT @@autocommit' );
	}

	/**
	 * Send a transaction statement.
	 *
	 * @param string $sql   Statement. The only variable part is an integer level.
	 * @param bool   $quiet Whether to keep an expected failure out of the output.
	 * @return bool Whether the statement succeeded.
	 */
	private static function query( string $sql, bool $quiet = false ): bool {
		global $wpdb;

		$suppress = $quiet ? $wpdb->suppress_errors() : null;
		$result   = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The only variable part is an integer level.
		if ( null !== $suppress ) {
			$wpdb->suppress_errors( $suppress );
		}
		return false !== $result;
	}
}
