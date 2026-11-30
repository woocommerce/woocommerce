<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Utilities;

use Automattic\WooCommerce\Internal\Utilities\DatabaseTransaction;
use WC_Unit_Test_Case;

/**
 * Tests for DatabaseTransaction and wc_transaction_query().
 *
 * The test bootstrap owns the transaction that every test runs in. These tests reset the owned depth to 0,
 * and replace each transaction statement with SELECT 1, so they can read the statements of a request that
 * owns no transaction without ending the test transaction. The autocommit check reads $autocommit instead.
 */
class DatabaseTransactionTest extends WC_Unit_Test_Case {

	/**
	 * Transaction statements, in order.
	 *
	 * @var string[]
	 */
	private $statements = array();

	/**
	 * The autocommit value that the connection reports.
	 *
	 * @var int
	 */
	private $autocommit = 1;

	/**
	 * Owned depth before the test.
	 *
	 * @var int
	 */
	private $depth;

	/**
	 * Whether a caller transaction was open before the test.
	 *
	 * @var bool
	 */
	private $caller_open;

	/**
	 * Base depth before the test.
	 *
	 * @var int
	 */
	private $base;

	/**
	 * Labels of the after-commit callbacks that ran, in order.
	 *
	 * @var string[]
	 */
	private $ran = array();

	/**
	 * Start every test with no owned transaction, and record the transaction statements instead of sending them.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->depth       = $this->set_depth( 0 );
		$this->caller_open = $this->set_caller_open( false );
		$this->base        = $this->set_static( 'base', 0 );
		add_filter( 'query', array( $this, 'record_statement' ), 1 );
	}

	/**
	 * Restore the owned depth of the test bootstrap.
	 */
	public function tearDown(): void {
		remove_filter( 'query', array( $this, 'record_statement' ), 1 );
		$this->set_depth( $this->depth );
		$this->set_caller_open( $this->caller_open );
		$this->set_static( 'base', $this->base );
		$this->set_static( 'pending', array() );
		parent::tearDown();
	}

	/**
	 * Record a transaction statement, and send SELECT 1 in its place.
	 *
	 * @param string $query Query.
	 * @return string
	 */
	public function record_statement( $query ) {
		if ( 'SELECT @@autocommit' === $query ) {
			$this->statements[] = $query;
			return 'SELECT ' . $this->autocommit;
		}
		foreach ( array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE SAVEPOINT', 'SET autocommit' ) as $prefix ) {
			if ( 0 === strpos( $query, $prefix ) ) {
				$this->statements[] = $query;
				return 'SELECT 1';
			}
		}
		return $query;
	}

	/**
	 * @testdox wc_transaction_query() should send plain transaction statements when no transaction is owned.
	 */
	public function test_transaction_query_works_as_before_outside_an_owned_transaction(): void {
		wc_transaction_query( 'start' );
		wc_transaction_query( 'start' );
		wc_transaction_query( 'commit' );
		wc_transaction_query( 'rollback' );

		$this->assertSame( array( 'START TRANSACTION', 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), $this->statements );
		$this->assertFalse( DatabaseTransaction::is_open() );
	}

	/**
	 * @testdox run() should own the transaction, and wc_transaction_query() inside it should set savepoints.
	 */
	public function test_run_turns_nested_transactions_into_savepoints(): void {
		$result = DatabaseTransaction::run(
			static function () {
				wc_transaction_query( 'start' );
				wc_transaction_query( 'start' );
				wc_transaction_query( 'rollback' );
				wc_transaction_query( 'commit' );
				return 'done';
			}
		);

		$this->assertSame( 'done', $result );
		$this->assertSame(
			array( 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'SAVEPOINT wc_1', 'SAVEPOINT wc_2', 'ROLLBACK TO SAVEPOINT wc_2', 'RELEASE SAVEPOINT wc_1', 'COMMIT', 'SET autocommit = 1' ),
			$this->statements
		);
		$this->assertFalse( DatabaseTransaction::is_open() );
	}

	/**
	 * @testdox run() should commit what it opened when a caller inside it leaves a transaction open.
	 */
	public function test_run_closes_a_transaction_that_a_caller_left_open(): void {
		DatabaseTransaction::run(
			static function () {
				wc_transaction_query( 'start' );
				return null;
			}
		);
		wc_transaction_query( 'start' );

		$this->assertSame(
			array( 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'SAVEPOINT wc_1', 'COMMIT', 'SET autocommit = 1', 'START TRANSACTION' ),
			$this->statements
		);
	}

	/**
	 * @testdox run() should use a savepoint inside a transaction that wc_transaction_query() started, and leave the end to the caller.
	 */
	public function test_run_joins_a_transaction_that_a_caller_started(): void {
		wc_transaction_query( 'start' );
		DatabaseTransaction::run(
			static function () {
				wc_transaction_query( 'start' );
				wc_transaction_query( 'commit' );
				return null;
			}
		);
		$this->assertFalse( DatabaseTransaction::is_open() );
		DatabaseTransaction::run( static fn() => new \WP_Error( 'refused', 'Refused.' ) );
		wc_transaction_query( 'rollback' );
		DatabaseTransaction::run( static fn() => null );

		$this->assertSame(
			array( 'START TRANSACTION', 'SAVEPOINT wc_1', 'SAVEPOINT wc_2', 'RELEASE SAVEPOINT wc_2', 'RELEASE SAVEPOINT wc_1', 'SAVEPOINT wc_1', 'ROLLBACK TO SAVEPOINT wc_1', 'ROLLBACK', 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'COMMIT', 'SET autocommit = 1' ),
			$this->statements
		);
		$this->assertFalse( DatabaseTransaction::is_open() );
	}

	/**
	 * @testdox run() should roll back when the callback returns a WP_Error or throws.
	 */
	public function test_run_rolls_back_on_error(): void {
		$result = DatabaseTransaction::run( static fn() => new \WP_Error( 'refused', 'Refused.' ) );
		$this->assertWPError( $result );

		try {
			DatabaseTransaction::run(
				static function () {
					throw new \RuntimeException( 'Disk full.' );
				}
			);
			$this->fail( 'The exception should reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Disk full.', $e->getMessage() );
		}

		$this->assertSame(
			array( 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'ROLLBACK', 'SET autocommit = 1', 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'ROLLBACK', 'SET autocommit = 1' ),
			$this->statements
		);
		$this->assertFalse( DatabaseTransaction::is_open() );
	}

	/**
	 * @testdox run() should roll back and return a WP_Error when a query inside it hits a deadlock, a lock wait timeout or a snapshot conflict.
	 * @testWith ["Deadlock found when trying to get lock; try restarting transaction"]
	 *           ["Lock wait timeout exceeded; try restarting transaction"]
	 *           ["Record has changed since last read in table 'wp_options'; try restarting transaction"]
	 *
	 * @param string $error Database error of the failed query.
	 */
	public function test_run_rolls_back_after_a_lost_write( string $error ): void {
		$result = DatabaseTransaction::run(
			static function () use ( $error ) {
				global $wpdb;
				$wpdb->last_error = $error;
				return 'done';
			}
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_transaction_rolled_back', $result->get_error_code() );
		$this->assertSame( array( 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'ROLLBACK', 'SET autocommit = 1' ), $this->statements );
		$this->assertFalse( DatabaseTransaction::is_open() );
	}

	/**
	 * @testdox run() should roll back and return a WP_Error when a query fails with a lost-write error number and a message in another wording.
	 */
	public function test_run_rolls_back_after_a_lost_write_error_number(): void {
		$result = DatabaseTransaction::run(
			static function () {
				global $wpdb;
				$suppress = $wpdb->suppress_errors();
				$wpdb->query( "SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 1020, MESSAGE_TEXT = 'Snapshot conflict'" );
				$wpdb->suppress_errors( $suppress );
				return 'done';
			}
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_transaction_rolled_back', $result->get_error_code() );
		$this->assertSame( array( 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'ROLLBACK', 'SET autocommit = 1' ), $this->statements );
	}

	/**
	 * @testdox run() should notice a deadlock that later queries inside it would clear.
	 */
	public function test_run_notices_a_deadlock_before_later_queries(): void {
		$result = DatabaseTransaction::run(
			static function () {
				global $wpdb;
				$wpdb->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
				$wpdb->get_var( 'SELECT 2' );
				return 'done';
			}
		);

		$this->assertWPError( $result );
		$this->assertContains( 'ROLLBACK', $this->statements );
		$this->assertNotContains( 'COMMIT', $this->statements );
	}

	/**
	 * @testdox run() should roll back its savepoint and return a WP_Error after a deadlock in a transaction that a caller started.
	 */
	public function test_run_rolls_back_a_caller_transaction_after_a_deadlock(): void {
		wc_transaction_query( 'start' );

		$result = DatabaseTransaction::run(
			static function () {
				global $wpdb;
				$wpdb->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
				return 'done';
			}
		);

		$this->assertWPError( $result );
		$this->assertSame( array( 'START TRANSACTION', 'SAVEPOINT wc_1', 'ROLLBACK TO SAVEPOINT wc_1' ), $this->statements );
		$this->assertFalse( DatabaseTransaction::is_open() );
	}

	/**
	 * @testdox run() should roll back when a caller inside it commits after a deadlock.
	 */
	public function test_run_rolls_back_a_caller_commit_after_a_deadlock(): void {
		$result = DatabaseTransaction::run(
			static function () {
				global $wpdb;
				$wpdb->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
				wc_transaction_query( 'commit' );
				return 'done';
			}
		);

		$this->assertWPError( $result );
		$this->assertSame( array( 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'ROLLBACK', 'ROLLBACK', 'SET autocommit = 1' ), $this->statements );
	}

	/**
	 * @testdox run() should return a WP_Error, and drop its after-commit callbacks, when its COMMIT fails, from a Galera certification conflict, a lost connection, or a reconnect that sends the COMMIT on a new connection.
	 *
	 * @testWith ["Deadlock found when trying to get lock; try restarting transaction"]
	 *           ["Lost connection to MySQL server during query"]
	 *           [""]
	 *
	 * @param string $error Error of the COMMIT. Empty for a reconnect, which reports no error.
	 */
	public function test_run_fails_when_the_commit_fails( string $error ): void {
		global $wpdb;
		$real = $wpdb;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A real COMMIT cannot be made to fail here.
		$wpdb = new class( $error ) {
			/**
			 * Error of the latest query.
			 *
			 * @var string
			 */
			public $last_error = '';

			/**
			 * Connection handle. A reconnect replaces it.
			 *
			 * @var object
			 */
			public $dbh;

			/**
			 * Error that COMMIT reports.
			 *
			 * @var string
			 */
			private $commit_error;

			/**
			 * Set the error that COMMIT reports.
			 *
			 * @param string $commit_error Error.
			 */
			public function __construct( string $commit_error ) {
				$this->commit_error = $commit_error;
				$this->dbh          = new \stdClass();
			}

			/**
			 * Run the query filter first, as wpdb does, and fail COMMIT.
			 *
			 * @param string $query Query.
			 * @return bool
			 */
			public function query( $query ) {
				apply_filters( 'query', $query );
				$this->last_error = 'COMMIT' === $query ? $this->commit_error : '';
				if ( 'COMMIT' === $query && '' === $this->commit_error ) {
					$this->dbh = new \stdClass();
				}
				return false;
			}

			/**
			 * Report autocommit on.
			 *
			 * @param string $query Query.
			 * @return string
			 */
			public function get_var( $query ) {
				$this->query( $query );
				return '1';
			}

			/**
			 * Errors are never suppressed.
			 *
			 * @return bool
			 */
			public function suppress_errors() {
				return false;
			}
		};

		try {
			$result = DatabaseTransaction::run(
				function () {
					DatabaseTransaction::after_commit( $this->label( 'a' ) );
					return 'done';
				}
			);
		} finally {
			$wpdb = $real; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the real connection.
		}
		DatabaseTransaction::after_commit( $this->label( 'b' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_transaction_rolled_back', $result->get_error_code() );
		$this->assertSame( array( 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'COMMIT', 'SET autocommit = 1' ), $this->statements );
		$this->assertSame( array( 'b' ), $this->ran, 'A callback queued before a failed COMMIT must never run.' );
	}

	/**
	 * @testdox run() should commit, and return what the callback returned, when a caller inside it already committed.
	 */
	public function test_run_commits_after_a_caller_committed(): void {
		$result = DatabaseTransaction::run(
			static function () {
				wc_transaction_query( 'commit' );
				return 'done';
			}
		);

		$this->assertSame( 'done', $result );
		$this->assertSame( array( 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'COMMIT', 'COMMIT', 'SET autocommit = 1' ), $this->statements );
	}

	/**
	 * @testdox run() should ignore a deadlock that happened before it started.
	 */
	public function test_run_ignores_a_deadlock_before_it(): void {
		global $wpdb;
		$wpdb->last_error = 'Deadlock found when trying to get lock; try restarting transaction';

		$result = DatabaseTransaction::run( static fn() => 'done' );

		$this->assertSame( 'done', $result );
		$this->assertContains( 'COMMIT', $this->statements );
	}

	/**
	 * @testdox run() should own no transaction after a query filter throws on its rollback, so the next run() starts one.
	 */
	public function test_run_owns_no_transaction_after_its_rollback_throws(): void {
		$throw_on_rollback = static function ( $query ) {
			if ( 'ROLLBACK' === $query ) {
				throw new \RuntimeException( 'Rollback refused.' );
			}
			return $query;
		};
		add_filter( 'query', $throw_on_rollback, 0 );
		try {
			DatabaseTransaction::run(
				static function () {
					throw new \RuntimeException( 'Disk full.' );
				}
			);
			$this->fail( 'The exception should reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Rollback refused.', $e->getMessage() );
		} finally {
			remove_filter( 'query', $throw_on_rollback, 0 );
		}

		$this->assertFalse( DatabaseTransaction::is_open() );

		$this->statements = array();
		DatabaseTransaction::run( static fn() => null );

		$this->assertSame( array( 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'COMMIT', 'SET autocommit = 1' ), $this->statements );
	}

	/**
	 * @testdox run() should turn autocommit back on and own no transaction after a query filter throws on its start.
	 */
	public function test_run_restores_autocommit_after_its_start_throws(): void {
		$throw_on_start = static function ( $query ) {
			if ( 'START TRANSACTION' === $query ) {
				throw new \RuntimeException( 'Start refused.' );
			}
			return $query;
		};
		add_filter( 'query', $throw_on_start, 0 );
		$called = false;
		try {
			DatabaseTransaction::run(
				static function () use ( &$called ) {
					$called = true;
				}
			);
			$this->fail( 'The exception should reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Start refused.', $e->getMessage() );
		} finally {
			remove_filter( 'query', $throw_on_start, 0 );
		}

		$this->assertFalse( $called, 'The callback should not run without a transaction.' );
		$this->assertSame( array( 'SELECT @@autocommit', 'SET autocommit = 0', 'SET autocommit = 1' ), $this->statements );
		$this->assertFalse( DatabaseTransaction::is_open() );
		$this->assertFalse( has_filter( 'query', array( DatabaseTransaction::class, 'watch' ) ) );
	}

	/**
	 * @testdox run() should roll back no savepoint after a query filter throws on setting it.
	 */
	public function test_run_rolls_back_no_savepoint_after_setting_it_throws(): void {
		$throw_on_savepoint = static function ( $query ) {
			if ( 0 === strpos( $query, 'SAVEPOINT' ) ) {
				throw new \RuntimeException( 'Savepoint refused.' );
			}
			return $query;
		};

		$inner_error = null;
		DatabaseTransaction::run(
			static function () use ( $throw_on_savepoint, &$inner_error ) {
				add_filter( 'query', $throw_on_savepoint, 0 );
				try {
					DatabaseTransaction::run( static fn() => null );
				} catch ( \RuntimeException $e ) {
					$inner_error = $e->getMessage();
				} finally {
					remove_filter( 'query', $throw_on_savepoint, 0 );
				}
				return null;
			}
		);

		$this->assertSame( 'Savepoint refused.', $inner_error );
		$this->assertSame( array( 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'COMMIT', 'SET autocommit = 1' ), $this->statements );
		$this->assertFalse( DatabaseTransaction::is_open() );
	}

	/**
	 * @testdox run() should own no transaction after a query filter throws on its savepoint inside a transaction that a caller started.
	 */
	public function test_run_owns_no_transaction_after_joining_a_caller_transaction_throws(): void {
		$throw_on_savepoint = static function ( $query ) {
			if ( 0 === strpos( $query, 'SAVEPOINT' ) ) {
				throw new \RuntimeException( 'Savepoint refused.' );
			}
			return $query;
		};
		wc_transaction_query( 'start' );
		add_filter( 'query', $throw_on_savepoint, 0 );
		try {
			DatabaseTransaction::run( static fn() => null );
			$this->fail( 'The exception should reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Savepoint refused.', $e->getMessage() );
		} finally {
			remove_filter( 'query', $throw_on_savepoint, 0 );
		}

		$this->assertFalse( DatabaseTransaction::is_open(), 'The caller should still own its transaction.' );
		wc_transaction_query( 'rollback' );
		DatabaseTransaction::run( static fn() => null );

		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK', 'SELECT @@autocommit', 'SET autocommit = 0', 'START TRANSACTION', 'COMMIT', 'SET autocommit = 1' ), $this->statements );
	}

	/**
	 * @testdox run() should turn autocommit back on and not run the callback after a query filter throws on turning it off.
	 */
	public function test_run_restores_autocommit_after_turning_it_off_throws(): void {
		$throw_on_autocommit_off = static function ( $query ) {
			if ( 'SET autocommit = 0' === $query ) {
				throw new \RuntimeException( 'Autocommit change refused.' );
			}
			return $query;
		};
		add_filter( 'query', $throw_on_autocommit_off, 0 );
		$called = false;
		try {
			DatabaseTransaction::run(
				static function () use ( &$called ) {
					$called = true;
				}
			);
			$this->fail( 'The exception should reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Autocommit change refused.', $e->getMessage() );
		} finally {
			remove_filter( 'query', $throw_on_autocommit_off, 0 );
		}

		$this->assertFalse( $called, 'The callback should not run without a transaction.' );
		$this->assertSame( array( 'SELECT @@autocommit', 'SET autocommit = 1' ), $this->statements );
		$this->assertFalse( DatabaseTransaction::is_open() );
		$this->assertFalse( has_filter( 'query', array( DatabaseTransaction::class, 'watch' ) ) );
	}

	/**
	 * @testdox run() should leave autocommit alone when the connection already has it off.
	 */
	public function test_run_keeps_autocommit_off(): void {
		$this->autocommit = 0;

		DatabaseTransaction::run( static fn() => null );

		$this->assertSame( array( 'SELECT @@autocommit', 'START TRANSACTION', 'COMMIT' ), $this->statements );
	}

	/**
	 * @testdox after_commit() should run the callback right away when no transaction is open.
	 */
	public function test_after_commit_runs_right_away_when_no_transaction_is_open(): void {
		DatabaseTransaction::after_commit( $this->label( 'a' ) );

		$this->assertSame( array( 'a' ), $this->ran );
	}

	/**
	 * @testdox after_commit() should wait for the outermost run() to commit.
	 */
	public function test_after_commit_waits_for_the_outermost_run(): void {
		$inside = null;
		DatabaseTransaction::run(
			function () use ( &$inside ) {
				DatabaseTransaction::run(
					function () {
						DatabaseTransaction::after_commit( $this->label( 'a' ) );
						return null;
					}
				);
				$inside = $this->ran;
				return null;
			}
		);

		$this->assertSame( array(), $inside );
		$this->assertSame( array( 'a' ), $this->ran );
	}

	/**
	 * @testdox after_commit() should drop the callbacks of a run() that rolls back.
	 */
	public function test_after_commit_drops_callbacks_of_a_rolled_back_run(): void {
		DatabaseTransaction::run(
			function () {
				DatabaseTransaction::after_commit( $this->label( 'a' ) );
				return new \WP_Error( 'refused', 'Refused.' );
			}
		);
		DatabaseTransaction::run( static fn() => null );

		$this->assertSame( array(), $this->ran );
	}

	/**
	 * @testdox after_commit() should drop only the callbacks of a savepoint that rolls back, and keep those of a released sibling.
	 */
	public function test_after_commit_drops_only_the_callbacks_of_a_rolled_back_savepoint(): void {
		DatabaseTransaction::run(
			function () {
				DatabaseTransaction::after_commit( $this->label( 'a' ) );
				DatabaseTransaction::run(
					function () {
						DatabaseTransaction::after_commit( $this->label( 'b' ) );
						return null;
					}
				);
				DatabaseTransaction::run(
					function () {
						DatabaseTransaction::after_commit( $this->label( 'c' ) );
						return new \WP_Error( 'refused', 'Refused.' );
					}
				);
				return null;
			}
		);

		$this->assertSame( array( 'a', 'b' ), $this->ran );
	}

	/**
	 * @testdox after_commit() should drop the callbacks of a run() that lost its write.
	 */
	public function test_after_commit_drops_callbacks_after_a_lost_write(): void {
		DatabaseTransaction::run(
			function () {
				global $wpdb;
				DatabaseTransaction::after_commit( $this->label( 'a' ) );
				$suppress = $wpdb->suppress_errors();
				$wpdb->query( "SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Deadlock'" );
				$wpdb->suppress_errors( $suppress );
				return 'done';
			}
		);
		DatabaseTransaction::run( static fn() => null );

		$this->assertSame( array(), $this->ran );
	}

	/**
	 * @testdox after_commit() should run the callbacks after the COMMIT of a transaction that wc_transaction_query() started.
	 */
	public function test_after_commit_waits_for_a_caller_commit(): void {
		wc_transaction_query( 'start' );
		DatabaseTransaction::run(
			function () {
				DatabaseTransaction::after_commit( $this->label_after_statement( 'a' ) );
				return null;
			}
		);
		$before = $this->ran;
		wc_transaction_query( 'commit' );

		$this->assertSame( array(), $before );
		$this->assertSame( array( 'a:COMMIT' ), $this->ran );
	}

	/**
	 * @testdox after_commit() should drop every callback of a caller transaction when a later run() inside it loses its write.
	 */
	public function test_after_commit_drops_the_callbacks_of_a_caller_transaction_after_a_lost_write(): void {
		wc_transaction_query( 'start' );
		DatabaseTransaction::run(
			function () {
				DatabaseTransaction::after_commit( $this->label( 'a' ) );
				return null;
			}
		);
		DatabaseTransaction::run(
			static function () {
				global $wpdb;
				$suppress = $wpdb->suppress_errors();
				$wpdb->query( "SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Deadlock'" );
				$wpdb->suppress_errors( $suppress );
				return 'done';
			}
		);
		wc_transaction_query( 'commit' );

		$this->assertSame( array(), $this->ran );
	}

	/**
	 * @testdox after_commit() should drop the callbacks when the COMMIT of a caller transaction fails.
	 */
	public function test_after_commit_drops_callbacks_when_a_caller_commit_fails(): void {
		$fail_commit = static fn( $query ) => 'COMMIT' === $query ? 'SELECT * FROM wc_no_such_table' : $query;
		wc_transaction_query( 'start' );
		DatabaseTransaction::after_commit( $this->label( 'a' ) );
		add_filter( 'query', $fail_commit, 0 );
		wc_transaction_query( 'commit' );
		remove_filter( 'query', $fail_commit, 0 );
		DatabaseTransaction::run( static fn() => null );

		$this->assertSame( array(), $this->ran );
	}

	/**
	 * @testdox after_commit() should drop the callbacks when the caller rolls back its transaction.
	 */
	public function test_after_commit_drops_callbacks_on_a_caller_rollback(): void {
		wc_transaction_query( 'start' );
		DatabaseTransaction::after_commit( $this->label( 'a' ) );
		wc_transaction_query( 'rollback' );
		DatabaseTransaction::run( static fn() => null );

		$this->assertSame( array(), $this->ran );
	}

	/**
	 * @testdox after_commit() should run the callbacks after run() restores autocommit.
	 */
	public function test_after_commit_runs_after_autocommit_is_restored(): void {
		DatabaseTransaction::run(
			function () {
				DatabaseTransaction::after_commit( $this->label_after_statement( 'a' ) );
				return null;
			}
		);

		$this->assertSame( array( 'a:SET autocommit = 1' ), $this->ran );
	}

	/**
	 * @testdox after_commit() should stop at a callback that throws, and drop the callbacks after it.
	 */
	public function test_after_commit_stops_at_a_callback_that_throws(): void {
		$thrown = null;
		try {
			DatabaseTransaction::run(
				function () {
					DatabaseTransaction::after_commit(
						static function () {
							throw new \RuntimeException( 'Failed.' );
						}
					);
					DatabaseTransaction::after_commit( $this->label( 'b' ) );
					return null;
				}
			);
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		DatabaseTransaction::run( static fn() => null );

		$this->assertInstanceOf( \RuntimeException::class, $thrown );
		$this->assertSame( array(), $this->ran );
		$this->assertSame( array( 'COMMIT', 'SET autocommit = 1' ), array_slice( $this->statements, 3, 2 ) );
	}

	/**
	 * Set a static property of DatabaseTransaction.
	 *
	 * @param string $name  Property.
	 * @param mixed  $value New value.
	 * @return mixed The value before.
	 */
	private function set_static( string $name, $value ) {
		$property = new \ReflectionProperty( DatabaseTransaction::class, $name );
		$property->setAccessible( true );
		$before = $property->getValue();
		$property->setValue( null, $value );
		return $before;
	}

	/**
	 * A callback that adds its label to $ran.
	 *
	 * @param string $label Label.
	 * @return callable
	 */
	private function label( string $label ): callable {
		return function () use ( $label ) {
			$this->ran[] = $label;
		};
	}

	/**
	 * A callback that adds its label and the last transaction statement sent before it to $ran.
	 *
	 * @param string $label Label.
	 * @return callable
	 */
	private function label_after_statement( string $label ): callable {
		return function () use ( $label ) {
			$this->ran[] = $label . ':' . end( $this->statements );
		};
	}

	/**
	 * Set whether a caller transaction is open.
	 *
	 * @param bool $open New value.
	 * @return bool The value before.
	 */
	private function set_caller_open( bool $open ): bool {
		$property = new \ReflectionProperty( DatabaseTransaction::class, 'caller_open' );
		$property->setAccessible( true );
		$before = $property->getValue();
		$property->setValue( null, $open );
		return $before;
	}

	/**
	 * Set the owned depth.
	 *
	 * @param int $depth New depth.
	 * @return int The depth before.
	 */
	private function set_depth( int $depth ): int {
		$property = new \ReflectionProperty( DatabaseTransaction::class, 'depth' );
		$property->setAccessible( true );
		$before = $property->getValue();
		$property->setValue( null, $depth );
		return $before;
	}
}
