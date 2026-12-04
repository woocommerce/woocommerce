<?php
/**
 * Import related functions and actions.
 */

namespace Automattic\WooCommerce\Internal\Admin\Schedulers;

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Admin\API\Reports\Cache as ReportsCache;
use Automattic\WooCommerce\Admin\Schedulers\SchedulerTraits;

/**
 * ImportScheduler class.
 */
abstract class ImportScheduler implements ImportInterface {
	/**
	 * Import stats option name.
	 */
	const IMPORT_STATS_OPTION = 'woocommerce_admin_import_stats';

	/**
	 * Scheduler name. Subclasses must override this with a concrete value.
	 *
	 * @var string
	 */
	public static $name = '';

	/**
	 * Scheduler traits.
	 */
	use SchedulerTraits {
		get_batch_sizes as get_scheduler_batch_sizes;
	}

	/**
	 * Returns true if an import is in progress.
	 *
	 * @internal
	 * @return bool
	 */
	public static function is_importing() {
		$pending_jobs = self::queue()->search(
			array(
				'status'   => 'pending',
				'per_page' => 1,
				'claimed'  => false,
				'search'   => 'import',
				'group'    => self::$group,
			)
		);
		if ( empty( $pending_jobs ) ) {
			$in_progress = self::queue()->search(
				array(
					'status'   => 'in-progress',
					'per_page' => 1,
					'search'   => 'import',
					'group'    => self::$group,
				)
			);
		}

		return ! empty( $pending_jobs ) || ! empty( $in_progress );
	}

	/**
	 * Get batch sizes.
	 *
	 * @internal
	 * @return array
	 */
	public static function get_batch_sizes() {
		return array_merge(
			self::get_scheduler_batch_sizes(),
			array(
				'delete' => 10,
				'import' => 25,
				'queue'  => 100,
			)
		);

	}

	/**
	 * Get all available scheduling actions.
	 * Used to determine action hook names and clear events.
	 *
	 * @internal
	 * @return array
	 */
	public static function get_scheduler_actions() {
		return array(
			'import_batch_init' => 'wc-admin_import_batch_init_' . static::$name,
			'import_batch'      => 'wc-admin_import_batch_' . static::$name,
			'delete_batch_init' => 'wc-admin_delete_batch_init_' . static::$name,
			'delete_batch'      => 'wc-admin_delete_batch_' . static::$name,
			'import'            => 'wc-admin_import_' . static::$name,
		);
	}

	/**
	 * Queue the imports into multiple batches.
	 *
	 * @internal
	 * @param integer|boolean $days Number of days to import.
	 * @param boolean         $skip_existing Skip existing records.
	 */
	public static function import_batch_init( $days, $skip_existing ) {
		$batch_size = static::get_batch_size( 'import' );
		$items      = static::get_items( 1, 1, $days, $skip_existing );

		if ( 0 === $items->total ) {
			return;
		}

		$num_batches = ceil( $items->total / $batch_size );

		self::queue_batches( 1, $num_batches, 'import_batch', array( $days, $skip_existing ) );
	}

	/**
	 * Imports a batch of items to update.
	 *
	 * @internal
	 * @param int      $batch_number Batch number to import (essentially a query page number).
	 * @param int|bool $days Number of days to import.
	 * @param bool     $skip_existing Skip existing records.
	 * @return void
	 * @throws \Throwable Re-throws any error from a failed item import after logging diagnostics.
	 */
	public static function import_batch( $batch_number, $days, $skip_existing ) {
		$batch_size = static::get_batch_size( 'import' );

		$properties = array(
			'batch_number' => $batch_number,
			'batch_size'   => $batch_size,
			'type'         => static::$name,
		);
		wc_admin_record_tracks_event( 'import_job_start', $properties );

		if ( $skip_existing ) {
			// Imported items drop out of the query, so always read from its start. Items import() leaves
			// out (test orders, for example) stay there, so pass over the ones earlier batches left out.
			$import_stats = get_option( self::IMPORT_STATS_OPTION, array() );
			$skipped      = (array) ( $import_stats[ static::$name ]['skipped'] ?? array() );
			$ids          = array_slice( array_diff( static::get_items( $batch_size + count( $skipped ), 1, $days, true )->ids, $skipped ), 0, $batch_size );
		} else {
			$ids = static::get_items( $batch_size, $batch_number, $days, false )->ids;
		}

		foreach ( $ids as $id ) {
			try {
				static::import( $id );
			} catch ( \Throwable $e ) {
				static::log_import_error( $id, $e );
				throw $e;
			}
		}

		$import_stats                              = get_option( self::IMPORT_STATS_OPTION, array() );
		$imported_count                            = absint( $import_stats[ static::$name ]['imported'] ) + count( $ids );
		$import_stats[ static::$name ]['imported'] = $imported_count;
		$left_out                                  = $skip_existing ? static::get_skipped_import_ids( $ids ) : array();
		if ( $left_out ) {
			// Store IDs rather than a count: within a run, a batch reading an outdated copy of this option then
			// passes over too few items, never items import() would store.
			$import_stats[ static::$name ]['skipped'] = array_values( array_unique( array_merge( (array) ( $import_stats[ static::$name ]['skipped'] ?? array() ), $left_out ) ) );
		}
		update_option( self::IMPORT_STATS_OPTION, $import_stats );

		$properties['imported_count'] = $imported_count;

		wc_admin_record_tracks_event( 'import_job_complete', $properties );
	}

	/**
	 * Get the batch IDs that import() did not store, so later batches pass over them.
	 *
	 * Schedulers whose import() can leave an item without a record override this. By default every item is stored.
	 *
	 * @since 11.5.0
	 *
	 * @param array $ids Item IDs from the batch.
	 * @return int[]
	 */
	protected static function get_skipped_import_ids( array $ids ): array {
		unset( $ids ); // Avoid parameter not used PHPCS errors.
		return array();
	}

	/**
	 * Log details for an item that failed analytics import.
	 *
	 * @internal
	 * @param int        $item_id Import item ID.
	 * @param \Throwable $error   Error thrown during import.
	 * @param array      $context Additional logger context.
	 * @return void
	 */
	final protected static function log_import_error( $item_id, \Throwable $error, array $context = array() ) {
		$logger      = wc_get_logger();
		$log_context = array_merge(
			array(
				'source' => 'wc-analytics-import',
			),
			$context,
			array(
				'scheduler'       => static::$name,
				'item_id'         => (int) $item_id,
				'exception_class' => get_class( $error ),
				'exception_file'  => $error->getFile(),
				'exception_line'  => $error->getLine(),
				'trace'           => $error->getTraceAsString(),
			)
		);

		$logger->error(
			sprintf(
				'Failed to import analytics item %1$d for %2$s: [%3$s] %4$s in %5$s:%6$d',
				$item_id,
				static::$name,
				get_class( $error ),
				$error->getMessage(),
				$error->getFile(),
				$error->getLine()
			),
			$log_context
		);
	}

	/**
	 * Queue item deletion in batches.
	 *
	 * @internal
	 */
	public static function delete_batch_init() {
		global $wpdb;
		$batch_size = static::get_batch_size( 'delete' );
		$count      = static::get_total_imported();

		if ( 0 === $count ) {
			return;
		}

		$num_batches = ceil( $count / $batch_size );

		self::queue_batches( 1, $num_batches, 'delete_batch' );
	}

	/**
	 * Delete a batch by passing the count to be deleted to the child delete method.
	 *
	 * @internal
	 * @return void
	 */
	public static function delete_batch() {
		wc_admin_record_tracks_event( 'delete_import_data_job_start', array( 'type' => static::$name ) );

		$batch_size = static::get_batch_size( 'delete' );
		static::delete( $batch_size );

		ReportsCache::invalidate();

		wc_admin_record_tracks_event( 'delete_import_data_job_complete', array( 'type' => static::$name ) );
	}
}
