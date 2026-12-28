<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Logging;

use Automattic\WooCommerce\Internal\Admin\Logging\FileV2\File;
use Automattic\WooCommerce\Internal\Admin\Logging\FileV2\FileController;
use WC_Admin_Log_Table_List;
use WC_Log_Levels;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the newest entries of the given sources from the file or database log, with bounds on the work of one
 * call. Messages are returned as written, never masked, and the database context column is never selected.
 *
 * Filters hold a minimum severity and `after` and `before` Unix timestamps; 0 means no bound.
 *
 * @since 11.5.0
 */
class StoreLogReader {

	/**
	 * Log files rotate at 5 MB and are kept for 30 days by default.
	 */
	private const MAX_FILES_PER_SOURCE = 30;

	/**
	 * Files are read newest first until a source has used this much, so a fast-growing log cannot stall the call.
	 */
	private const MAX_BYTES_PER_SOURCE = 10 * MB_IN_BYTES;

	/**
	 * The log table indexes only log_id and level, so the database log is read newest first in log_id
	 * windows, which bounds the rows examined whatever the table size.
	 */
	private const DB_WINDOW_SIZE = 2000;

	/**
	 * The span of log IDs one call reads, across every source.
	 */
	private const MAX_DB_LOG_ID_SPAN = 50000;

	/**
	 * Read entries from the newest log files of each source, oldest first within a file.
	 *
	 * @param string[] $sources      Source names.
	 * @param array    $filters      Minimum severity and Unix timestamp bounds.
	 * @param bool     $failed       Set when a file cannot be read, so an incomplete read is not reported as complete.
	 * @param int      $scanned_from Receives the time of the oldest entry read when a read limit left older entries of a source unread.
	 * @return \Generator<int, array{source: string, timestamp: int, level: string, message: string}> Keyed by a position that is higher for later entries of a source.
	 *
	 * @since 11.5.0
	 */
	public function read_files( array $sources, array $filters, bool &$failed, int &$scanned_from ): \Generator {
		$controller = wc_get_container()->get( FileController::class );
		// A long-running process, such as an MCP STDIO server, would otherwise keep sizes and times from an earlier call.
		clearstatcache();

		foreach ( $sources as $source ) {
			$files = $controller->get_files(
				array(
					'source'       => $source,
					'exact_source' => true,
					'per_page'     => PHP_INT_MAX,
				)
			);
			if ( ! is_array( $files ) ) {
				continue;
			}
			// A file holds entries from its creation day until it was last written.
			$files = array_values(
				array_filter(
					$files,
					static fn( File $file ): bool => ( ! $filters['after'] || (int) $file->get_modified_timestamp() >= $filters['after'] )
						&& ( ! $filters['before'] || $file->get_created_timestamp() <= $filters['before'] )
				)
			);

			$cut        = count( $files ) > self::MAX_FILES_PER_SOURCE;
			$files      = array_slice( $files, 0, self::MAX_FILES_PER_SOURCE );
			$bytes_left = self::MAX_BYTES_PER_SOURCE;
			$oldest     = null;
			foreach ( $files as $index => $file ) {
				if ( $bytes_left <= 0 ) {
					$cut = true;
					break;
				}
				$stream = $file->get_stream();
				$stat   = false === $stream ? false : fstat( $stream );
				if ( false === $stat ) {
					$failed = true;
					continue;
				}
				// The open stream gives the size of the file being read, even when it was rotated meanwhile.
				$size        = (int) $stat['size'];
				$read_bytes  = min( $size, $bytes_left );
				$bytes_left -= $read_bytes;
				$cut         = $cut || $read_bytes < $size;
				$oldest      = $oldest ?? (int) $file->get_modified_timestamp();
				$file_oldest = null;
				// Files come newest first and entries oldest first, and a file has fewer entries than bytes read.
				$position = ( count( $files ) - $index ) * ( self::MAX_BYTES_PER_SOURCE + 1 );
				foreach ( self::parse_file( $file, $source, $size - $read_bytes, $size, $failed ) as $entry ) {
					$file_oldest = $file_oldest ?? $entry['timestamp'];
					if ( self::matches( $entry, $filters ) ) {
						yield $position => $entry;
					}
					++$position;
				}
				$oldest = $file_oldest ?? $oldest;
				if ( $read_bytes < $size ) {
					break;
				}
			}

			if ( $cut && null !== $oldest ) {
				$scanned_from = max( $scanned_from, $oldest );
			}
		}
	}

	/**
	 * A line that starts with a timestamp and a level starts an entry; any other line continues it.
	 * Lines that do not parse, such as ones reformatted by woocommerce_format_log_entry, are skipped.
	 *
	 * @param File   $file   Log file.
	 * @param string $source Source of the file.
	 * @param int    $skip   Bytes to skip from the start, so an oversized file is read from its newest part.
	 * @param int    $end    Offset to stop reading at, so lines written during the read are not counted.
	 * @param bool   $failed Set when the file cannot be opened or ends before the offset.
	 * @return \Generator<array{source: string, timestamp: int, level: string, message: string}>
	 */
	private static function parse_file( File $file, string $source, int $skip, int $end, bool &$failed ): \Generator {
		$stream = $file->get_stream();
		if ( false === $stream ) {
			$failed = true;
			return;
		}
		// Start one byte early, so a cut that lands on a line start keeps that line.
		if ( $skip > 0 && 0 === fseek( $stream, $skip - 1 ) ) {
			fgets( $stream, max( 2, $end - $skip + 2 ) );
		}

		$entry = null;
		while ( ftell( $stream ) < $end ) {
			// fgets() reads at most length - 1 bytes.
			$line = fgets( $stream, max( 2, $end - (int) ftell( $stream ) + 1 ) );
			if ( false === $line ) {
				$failed = true;
				break;
			}
			$line = rtrim( $line, "\r\n" );
			if ( preg_match( '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}) ([A-Z]+) (.*)$/s', $line, $matches ) && WC_Log_Levels::is_valid_level( strtolower( $matches[2] ) ) ) {
				if ( null !== $entry ) {
					yield $entry;
				}
				$entry = array(
					'source'    => $source,
					'timestamp' => (int) strtotime( $matches[1] ),
					'level'     => strtolower( $matches[2] ),
					'message'   => substr( $matches[3], 0, LogMessageMasker::MAX_INPUT_BYTES ),
				);
			} elseif ( null !== $entry && strlen( $entry['message'] ) < LogMessageMasker::MAX_INPUT_BYTES ) {
				$entry['message'] .= "\n" . substr( $line, 0, LogMessageMasker::MAX_INPUT_BYTES );
			}
		}
		$file->close_stream();

		if ( null !== $entry ) {
			yield $entry;
		}
	}

	/**
	 * Group the log files of the given sources without reading them. Sources without files are left out.
	 *
	 * @param string[] $sources Source names.
	 * @return array<int, array{source: string, file_count: int, size: int, first: int, last: int}>|null Null when the log directory cannot be read.
	 *
	 * @since 11.5.0
	 */
	public function get_file_sources_metadata( array $sources ): ?array {
		$controller = wc_get_container()->get( FileController::class );
		clearstatcache();

		$metadata = array();
		foreach ( $sources as $source ) {
			$files = $controller->get_files(
				array(
					'source'       => $source,
					'exact_source' => true,
					'per_page'     => PHP_INT_MAX,
				)
			);
			if ( ! is_array( $files ) ) {
				return null;
			}
			if ( empty( $files ) ) {
				continue;
			}

			$source_metadata = array(
				'source'     => $source,
				'file_count' => count( $files ),
				'size'       => 0,
				'first'      => PHP_INT_MAX,
				'last'       => 0,
			);
			foreach ( $files as $file ) {
				$source_metadata['size'] += (int) $file->get_file_size();
				$source_metadata['first'] = min( $source_metadata['first'], $file->get_created_timestamp() );
				$source_metadata['last']  = max( $source_metadata['last'], (int) $file->get_modified_timestamp() );
			}
			$metadata[] = $source_metadata;
		}

		return $metadata;
	}

	/**
	 * Every source that has a log file.
	 *
	 * @return string[]|null Null when the log directory cannot be read.
	 *
	 * @since 11.5.0
	 */
	public function get_file_sources(): ?array {
		$sources = wc_get_container()->get( FileController::class )->get_file_sources();

		return is_array( $sources ) ? $sources : null;
	}

	/**
	 * Every source in the database log, from the list the Logs screen caches, which this fills when it is missing.
	 *
	 * @return string[]|null Null when the query fails.
	 *
	 * @since 11.5.0
	 */
	public function get_database_sources(): ?array {
		global $wpdb;

		$sources = get_option( WC_Admin_Log_Table_List::SOURCE_CACHE_OPTION_KEY, null );
		if ( is_array( $sources ) ) {
			return $sources;
		}

		// The column compares without case, so DISTINCT would fold FATAL-ERRORS into fatal-errors.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same cache as the Logs screen.
		$sources = $wpdb->get_col( "SELECT CAST(source AS BINARY) AS source_name FROM {$wpdb->prefix}woocommerce_log WHERE source != '' GROUP BY source_name ORDER BY MIN(source) ASC, source_name ASC" );
		if ( self::last_query_failed() ) {
			return null;
		}
		// A query can fail without an error, so an empty list is not cached.
		if ( array() !== $sources ) {
			update_option( WC_Admin_Log_Table_List::SOURCE_CACHE_OPTION_KEY, $sources );
		}

		return $sources;
	}

	/**
	 * Read the most recent database log entries of the given sources, newest first, walking back in log_id windows.
	 * Collects the metadata of every row read, whether it matches the filters or not.
	 *
	 * @param string[]                            $sources      Source names.
	 * @param array                               $filters      Minimum severity and Unix timestamp bounds.
	 * @param array<string, array<string, mixed>> $metadata     Receives counts by level and the first and last time, by source.
	 * @param bool                                $failed       Set when a query fails, so an incomplete read is not reported as complete.
	 * @param int                                 $scanned_from Receives the time of the oldest row in the span when the span does not reach the start of the log.
	 * @return \Generator<int, array{source: string, timestamp: int, level: string, message: string}> Keyed by log ID.
	 *
	 * @since 11.5.0
	 */
	public function read_database( array $sources, array $filters, array &$metadata, bool &$failed, int &$scanned_from ): \Generator {
		global $wpdb;

		if ( empty( $sources ) ) {
			return;
		}

		$table        = "{$wpdb->prefix}woocommerce_log";
		$placeholders = implode( ',', array_fill( 0, count( $sources ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The log has no read API.
		$bounds = $wpdb->get_row( "SELECT MIN(log_id) AS min_id, MAX(log_id) AS max_id FROM {$table}", ARRAY_A );
		// The aggregate returns a row even for an empty table, so no row means the query failed.
		if ( null === $bounds || self::last_query_failed() ) {
			$failed = true;
			return;
		}
		// The log cleanup deletes the oldest rows while IDs keep growing, so the span starts no lower than the oldest row.
		$first = (int) $bounds['min_id'];
		$upper = (int) $bounds['max_id'];
		$lower = max( 0, $first - 1, $upper - self::MAX_DB_LOG_ID_SPAN );
		if ( $first > 0 && $lower >= $first ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The log has no read API.
			$oldest = $wpdb->get_var( $wpdb->prepare( "SELECT timestamp FROM {$table} WHERE log_id > %d ORDER BY log_id ASC LIMIT 1", $lower ) );
			if ( self::last_query_failed() ) {
				$failed = true;
				return;
			}
			$scanned_from = null === $oldest ? 0 : (int) strtotime( $oldest . ' UTC' );
		}

		while ( $upper > $lower ) {
			$window_start = max( $lower, $upper - self::DB_WINDOW_SIZE );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One placeholder per source; the log has no read API.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT log_id, timestamp, level, source, LEFT(message, %d) AS message FROM {$table} WHERE log_id > %d AND log_id <= %d AND source IN ({$placeholders}) ORDER BY log_id DESC", array_merge( array( LogMessageMasker::MAX_INPUT_BYTES, $window_start, $upper ), $sources ) ), ARRAY_A );
			if ( self::last_query_failed() ) {
				$failed = true;
				return;
			}
			$upper = $window_start;

			foreach ( (array) $rows as $row ) {
				$level = WC_Log_Levels::get_severity_level( (int) $row['level'] );
				// The source column compares without case, and an extension can log under FATAL-ERRORS.
				if ( ! is_string( $level ) || ! in_array( $row['source'], $sources, true ) ) {
					continue;
				}
				// The handler writes with date(), and WordPress runs PHP in UTC.
				$entry = array(
					'source'    => (string) $row['source'],
					'timestamp' => (int) strtotime( $row['timestamp'] . ' UTC' ),
					'level'     => $level,
					'message'   => (string) $row['message'],
				);

				$source = $entry['source'];
				if ( ! isset( $metadata[ $source ] ) ) {
					$metadata[ $source ] = array(
						'source' => $source,
						'first'  => $entry['timestamp'],
						'last'   => $entry['timestamp'],
						'counts' => array(),
					);
				}
				$metadata[ $source ]['first'] = min( $metadata[ $source ]['first'], $entry['timestamp'] );
				$metadata[ $source ]['last']  = max( $metadata[ $source ]['last'], $entry['timestamp'] );

				$metadata[ $source ]['counts'][ $level ] = ( $metadata[ $source ]['counts'][ $level ] ?? 0 ) + 1;

				if ( self::matches( $entry, $filters ) ) {
					yield (int) $row['log_id'] => $entry;
				}
			}
		}
	}

	/**
	 * Every wpdb query resets last_error, so it describes only the latest one.
	 *
	 * @phpstan-impure
	 * @return bool
	 */
	private static function last_query_failed(): bool {
		global $wpdb;

		return '' !== $wpdb->last_error;
	}

	/**
	 * Check an entry against the level and date filters.
	 *
	 * @param array $entry   Parsed entry.
	 * @param array $filters Minimum severity and Unix timestamp bounds.
	 * @return bool
	 */
	private static function matches( array $entry, array $filters ): bool {
		return WC_Log_Levels::get_level_severity( $entry['level'] ) >= $filters['severity']
			&& ( ! $filters['after'] || $entry['timestamp'] >= $filters['after'] )
			&& ( ! $filters['before'] || $entry['timestamp'] <= $filters['before'] );
	}
}
