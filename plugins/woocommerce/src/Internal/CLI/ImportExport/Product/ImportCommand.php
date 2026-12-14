<?php

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\CLI\ImportExport\Product;

use Automattic\WooCommerce\Internal\Admin\ImportExport\ImportLockedException;
use Automattic\WooCommerce\Internal\Admin\ImportExport\Product\MappingResolver;
use Automattic\WooCommerce\Internal\Admin\ImportExport\Product\ProductImporter;
use Automattic\WooCommerce\Internal\CLI\ImportExport\Support\StdinSpooler;
use InvalidArgumentException;
use RuntimeException;
use WP_CLI;

/**
 * The `wp wc product import` command.
 *
 * @since 11.5.0
 */
final class ImportCommand {

	/**
	 * Upper bound for `--batch-size`.
	 */
	private const MAX_BATCH_SIZE = 1000;

	/**
	 * Default for `--batch-size`.
	 */
	private const DEFAULT_BATCH_SIZE = 100;

	/**
	 * The product importer.
	 *
	 * @var ProductImporter
	 */
	private ProductImporter $importer;

	/**
	 * The mapping resolver.
	 *
	 * @var MappingResolver
	 */
	private MappingResolver $mapping_resolver;

	/**
	 * The STDIN spooler.
	 *
	 * @var StdinSpooler
	 */
	private StdinSpooler $stdin_spooler;

	/**
	 * Initialize the command with its dependencies.
	 *
	 * @internal
	 *
	 * @param ProductImporter $importer         The product importer.
	 * @param MappingResolver $mapping_resolver The mapping resolver.
	 * @param StdinSpooler    $stdin_spooler    The STDIN spooler.
	 */
	final public function init( ProductImporter $importer, MappingResolver $mapping_resolver, StdinSpooler $stdin_spooler ): void { // phpcs:ignore Generic.CodeAnalysis.UnnecessaryFinalModifier.Found -- Required by WooCommerce injection method rules
		$this->importer         = $importer;
		$this->mapping_resolver = $mapping_resolver;
		$this->stdin_spooler    = $stdin_spooler;
	}

	/**
	 * Import products from a CSV file.
	 *
	 * Reads the same CSV format as the admin product importer (Products > All Products > Import).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to a local `.csv` or `.txt` file, or `-` to read the CSV from standard input.
	 *
	 * [--update-existing]
	 * : Update products that already exist instead of skipping them. Rows are matched by ID or SKU, or by GTIN when a row has neither. Rows with no match are skipped, except new variations of an existing variable product; to add new products, run the import again without this flag. Include an ID, SKU, or GTIN column: rows from a file with none of them are imported as new products.
	 *
	 * [--delimiter=<char>]
	 * : CSV field delimiter, exactly one character. Pass a tab as `--delimiter=$'\t'`.
	 * ---
	 * default: ,
	 * ---
	 *
	 * [--character-encoding=<encoding>]
	 * : Character encoding of the input file.
	 * ---
	 * default: UTF-8
	 * ---
	 *
	 * [--mapping=<spec>]
	 * : Set the product field for specific CSV columns: `Header=field,...`, inline JSON, or `@file.json`. Other columns are still mapped automatically. Use `-` as the field to skip a column, and `--show-mapping` to see the field keys. Headers must match the CSV exactly, including case; use JSON for headers that contain a comma.
	 *
	 * [--map-unknown=<mode>]
	 * : What to do with CSV columns the importer does not recognize: `skip` ignores them, `meta` imports them as custom fields (product meta). With `meta`, a column whose header is the meta key of a built-in product field, such as `_regular_price`, is still skipped; to import it, map it to the product field, such as `--mapping="_regular_price=regular_price"`.
	 * ---
	 * default: skip
	 * options:
	 *   - skip
	 *   - meta
	 * ---
	 *
	 * [--show-mapping]
	 * : Print how each CSV column will be mapped, with a sample row, then exit without importing.
	 *
	 * [--batch-size=<n>]
	 * : Number of rows to process per batch, between 1 and 1000. Defaults to 100, or to the value set with the `woocommerce_product_import_batch_size` filter.
	 *
	 * [--format=<format>]
	 * : Format of the mapping preview, and of the report of rows that failed, were skipped, or raised a warning. After an import, with anything but `table` and without `--porcelain`, the report is always printed and the summary goes to standard error.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * [--porcelain]
	 * : Output just the IDs of imported and updated products, including new variations, one per line.
	 *
	 * [--strict]
	 * : Report the import as failed (exit code 1) if any row failed.
	 *
	 * [--yes]
	 * : Answer yes to the prompt that asks to clean up placeholder products left by an interrupted import. Always pass it when reading from standard input, with `--porcelain`, or with a `--format` other than `table`: the command cannot prompt in those cases and stops instead.
	 *
	 * An import writes to the store as it reads each row. Back up the database, or try the file on a staging site first.
	 *
	 * Run the import as a user with the `edit_products`, `import`, and `manage_product_terms` capabilities, such as an administrator: `--user=<admin>`.
	 *
	 * Run one product import at a time. If another import is running, in the admin or from the command line, wait for it to finish. If an import was interrupted, wait up to 10 minutes and run the command again, or remove the lock right away with `wp option delete wc_product_importing` once you are sure the import has stopped.
	 *
	 * ## EXAMPLES
	 *
	 *     # Check how a supplier's CSV will be mapped, with three columns mapped by hand.
	 *     wp wc product import supplier.csv --mapping="Item No=sku,Title=name,Notes=-" --show-mapping
	 *
	 *     # Export, edit the file, then update the same products.
	 *     wp wc product export products.csv
	 *     wp wc product import products.csv --update-existing --user=admin
	 *
	 *     # Import from standard input and print only the resulting product IDs.
	 *     cat products.csv | wp wc product import - --porcelain --yes --user=admin
	 *
	 * @param array $args       The positional arguments.
	 * @param array $assoc_args The associative arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$batch_size = (int) WP_CLI\Utils\get_flag_value( $assoc_args, 'batch-size', $this->get_default_batch_size() );

		if ( $batch_size < 1 || $batch_size > self::MAX_BATCH_SIZE ) {
			WP_CLI::error( sprintf( 'The --batch-size argument must be an integer between 1 and %d.', self::MAX_BATCH_SIZE ) );
			return;
		}

		$show_mapping = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'show-mapping', false );

		$file            = $args[0];
		$is_stdin        = '-' === $file;
		$format          = (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$porcelain       = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'porcelain', false );
		$strict          = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'strict', false );
		$delimiter       = (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'delimiter', ',' );
		$encoding        = (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'character-encoding', 'UTF-8' );
		$map_unknown     = (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'map-unknown', MappingResolver::UNKNOWN_SKIP );
		$mapping_spec    = (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'mapping', '' );
		$update_existing = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'update-existing', false );

		// The importer silently drops categories without these capabilities, so fail before anything is written.
		if ( ! $show_mapping && ! ( current_user_can( 'edit_products' ) && current_user_can( 'import' ) && current_user_can( 'manage_product_terms' ) ) ) {
			WP_CLI::error( 'Importing products requires a user with the edit_products, import, and manage_product_terms capabilities. Pass --user=<admin>.' );
			return;
		}

		if ( 1 !== strlen( $delimiter ) ) {
			WP_CLI::error( "The --delimiter argument must be exactly one character. To use a tab, pass --delimiter=$'\\t'." );
			return;
		}

		if ( ! $this->is_supported_encoding( $encoding ) ) {
			WP_CLI::error( sprintf( 'Unsupported --character-encoding "%s". See mb_list_encodings() for the supported values.', $encoding ) );
			return;
		}

		// A mapping preview does not touch product data, so it needs neither the lock nor this check.
		if ( ! $show_mapping && ! $this->check_for_concurrent_import() ) {
			return;
		}

		try {
			if ( $is_stdin ) {
				$file = $this->stdin_spooler->spool( 'wc-product-import' );

				// WP_CLI::error() exits, which skips a finally block, so delete the spooled copy at shutdown.
				register_shutdown_function(
					static function () use ( $file ): void {
						if ( file_exists( $file ) ) {
							wp_delete_file( $file );
						}
					}
				);
			} else {
				$file = $this->importer->validate_file( $file );
			}

			$this->run_import(
				$file,
				array(
					'delimiter'          => $delimiter,
					'character_encoding' => $encoding,
					'map_unknown'        => $map_unknown,
					'mapping_spec'       => $mapping_spec,
					'update_existing'    => $update_existing,
					'batch_size'         => $batch_size,
					'format'             => $format,
					'porcelain'          => $porcelain,
					'strict'             => $strict,
					'show_mapping'       => $show_mapping,
					'is_stdin'           => $is_stdin,
					'yes'                => (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'yes', false ),
				)
			);
		} catch ( ImportLockedException | InvalidArgumentException | RuntimeException $e ) {
			// Engine exceptions are HTML-escaped for any output context; this one is a terminal.
			WP_CLI::error( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
		}
	}

	/**
	 * Whether mbstring can convert from the given encoding.
	 *
	 * Empty means autodetect and is accepted. Without mbstring the importer skips conversion, so any value is accepted.
	 *
	 * @param string $encoding The `--character-encoding` value.
	 *
	 * @return bool
	 */
	private function is_supported_encoding( string $encoding ): bool {
		if ( '' === $encoding || ! function_exists( 'mb_list_encodings' ) ) {
			return true;
		}

		foreach ( mb_list_encodings() as $name ) {
			if ( 0 === strcasecmp( $name, $encoding ) ) {
				return true;
			}

			$aliases = mb_encoding_aliases( $name );

			if ( false !== $aliases && in_array( strtolower( $encoding ), array_map( 'strtolower', $aliases ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the default number of rows to process per batch.
	 *
	 * The admin CSV importer sizes its batches through the same filter, so an extension that
	 * lowers it for memory reasons applies here as well. An explicit `--batch-size` still wins.
	 *
	 * @return int
	 */
	private function get_default_batch_size(): int {
		/**
		 * Batch size for the product import process.
		 *
		 * @param int $size Batch size.
		 *
		 * @since 3.1.0
		 */
		return min( self::MAX_BATCH_SIZE, (int) apply_filters( 'woocommerce_product_import_batch_size', self::DEFAULT_BATCH_SIZE ) );
	}

	/**
	 * Fail before attempting an import that could collide with another one.
	 *
	 * Cleanup at the end of an import is site-wide, so this is a best-effort pre-flight
	 * check: `ProductImporter::run()` still takes the actual lock and can throw
	 * `ImportLockedException` if another run wins the race after this check passes.
	 *
	 * A lock that has been inactive long enough is taken over with a warning, as `run()` would.
	 *
	 * @return bool Whether the import may proceed.
	 */
	private function check_for_concurrent_import(): bool {
		$lock = $this->importer->get_import_lock_wait();

		if ( null === $lock ) {
			return true;
		}

		if ( $lock['wait'] > 0 ) {
			WP_CLI::error(
				sprintf(
					'Another product import is running. Wait for it to finish, or if it has stopped, try again in %s. To skip the wait when you are sure nothing is running, run `wp option delete wc_product_importing`.',
					$this->format_minutes( max( 1, (int) ceil( $lock['wait'] / MINUTE_IN_SECONDS ) ) )
				)
			);

			return false;
		}

		WP_CLI::warning(
			sprintf(
				'Taking over the import lock from a product import that stopped %s ago.',
				$this->format_minutes( intdiv( $lock['age'], MINUTE_IN_SECONDS ) )
			)
		);

		return true;
	}

	/**
	 * Format a number of minutes as "1 minute" or "N minutes".
	 *
	 * @param int $minutes Number of minutes.
	 *
	 * @return string
	 */
	private function format_minutes( int $minutes ): string {
		return sprintf( 1 === $minutes ? '%d minute' : '%d minutes', $minutes );
	}

	/**
	 * Warn about placeholders the import will clean up, and ask to continue unless `--yes` was passed.
	 *
	 * Runs while `ProductImporter::run()` holds the lock, so it throws to abort: `WP_CLI::confirm()`
	 * and `WP_CLI::error()` exit, which would skip the lock's release.
	 *
	 * @param int   $count   Number of placeholders left behind by a previous, possibly interrupted import.
	 * @param array $options Parsed command options, see `__invoke()`.
	 *
	 * @throws InvalidArgumentException When the import should not continue.
	 */
	private function confirm_placeholder_cleanup( int $count, array $options ): void {
		WP_CLI::warning(
			sprintf(
				'%d placeholder product(s) left behind by a previous, possibly interrupted import were found. This import will clean them up.',
				$count
			)
		);

		if ( $options['yes'] ) {
			return;
		}

		if ( $options['is_stdin'] || $options['porcelain'] || 'table' !== $options['format'] ) {
			throw new InvalidArgumentException( 'Re-run with --yes: the confirmation prompt cannot be used while the CSV is read from STDIN, or with --porcelain or a --format other than table.' );
		}

		fwrite( STDOUT, 'Continue with the import? [y/n] ' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Terminal prompt, WP_Filesystem does not apply.

		if ( 'y' !== strtolower( trim( (string) fgets( STDIN ) ) ) ) {
			throw new InvalidArgumentException( 'Import cancelled.' );
		}
	}

	/**
	 * Resolve the mapping, then either show it or run the import.
	 *
	 * @param string $file    The validated (or spooled) CSV file path.
	 * @param array  $options Parsed command options, see `__invoke()`.
	 *
	 * @throws InvalidArgumentException When the file is empty, or the mapping spec or resolved mapping is invalid.
	 */
	private function run_import( string $file, array $options ): void {
		$read = $this->importer->read_headers( $file, $options['delimiter'], $options['character_encoding'] );

		if ( '' === implode( '', $read['headers'] ) ) {
			throw new InvalidArgumentException( 'The CSV file is empty.' );
		}

		$overrides = $this->mapping_resolver->parse_overrides( $options['mapping_spec'] );
		$resolved  = $this->mapping_resolver->resolve( $read['headers'], $overrides, $options['map_unknown'] );
		$mapping   = $resolved['mapping'];

		if ( ! empty( $resolved['unknown'] ) ) {
			$action = MappingResolver::UNKNOWN_META === $options['map_unknown'] ? 'mapped to post meta' : 'skipped';
			WP_CLI::warning( sprintf( 'Unrecognized column(s) %s were %s.', implode( ', ', $resolved['unknown'] ), $action ) );
		}

		if ( ! empty( $resolved['internal'] ) ) {
			WP_CLI::warning( sprintf( 'Column(s) %s match internal product meta keys and were skipped, so they cannot overwrite product fields. To import them, map each to its product field with --mapping, such as _regular_price=regular_price.', implode( ', ', $resolved['internal'] ) ) );
		}

		if ( $options['show_mapping'] ) {
			$this->show_mapping( $read, $mapping, $options['format'] );
			return;
		}

		$this->run_and_report( $file, $mapping, $options );
	}

	/**
	 * Print the resolved column mapping and a sample row.
	 *
	 * @param array  $read    The result of `ProductImporter::read_headers()`.
	 * @param array  $mapping Header => target mapping.
	 * @param string $format  Output format for `WP_CLI\Utils\format_items()`.
	 */
	private function show_mapping( array $read, array $mapping, string $format ): void {
		$rows = array();

		foreach ( $read['headers'] as $index => $header ) {
			$target = $mapping[ $header ] ?? '';
			$rows[] = array(
				'header'    => $header,
				'mapped_to' => '' === $target ? '(skipped)' : $target,
				'sample'    => (string) ( $read['sample'][ $index ] ?? '' ),
			);
		}

		WP_CLI\Utils\format_items( $format, $rows, array( 'header', 'mapped_to', 'sample' ) );
	}

	/**
	 * Run the import, with a progress bar for the table format, and report the outcome.
	 *
	 * @param string $file    The validated (or spooled) CSV file path.
	 * @param array  $mapping Header => target mapping.
	 * @param array  $options Parsed command options, see `__invoke()`.
	 *
	 * @throws ImportLockedException When another import holds the site-wide import lock, or takes it over mid-run.
	 */
	private function run_and_report( string $file, array $mapping, array $options ): void {
		// Only the table format shows a bar: the other formats keep STDOUT for the report alone.
		$progress = ( $options['porcelain'] || 'table' !== $options['format'] ) ? null : WP_CLI\Utils\make_progress_bar( 'Importing products', (int) filesize( $file ) );
		$position = 0;
		$partial  = null;

		try {
			$results = $this->importer->run(
				$file,
				array(
					'mapping'            => $mapping,
					'update_existing'    => $options['update_existing'],
					'delimiter'          => $options['delimiter'],
					'character_encoding' => $options['character_encoding'],
					'batch_size'         => $options['batch_size'],
					'collect_errors'     => ! $options['porcelain'],
				),
				function ( int $new_position, array $batch_results ) use ( $options, $progress, &$position, &$partial ) {
					if ( null !== $progress ) {
						$progress->tick( max( 0, $new_position - $position ) );
					}
					$position = $new_position;

					if ( $options['porcelain'] ) {
						// Printed per batch, so a long run never holds every ID and a stopped run still lists what it saved.
						// `line()`, not `log()`, so `--quiet` cannot hide the output a script reads.
						foreach ( array_merge( $batch_results['imported_ids'], $batch_results['imported_variation_ids'], $batch_results['updated_ids'] ) as $id ) {
							WP_CLI::line( (string) $id );
						}
					}

					foreach ( array( 'imported', 'imported_variations', 'updated', 'skipped', 'failed' ) as $count ) {
						$partial[ $count ] = ( $partial[ $count ] ?? 0 ) + $batch_results[ $count ];
					}
				},
				function ( int $count ) use ( $options ): void {
					$this->confirm_placeholder_cleanup( $count, $options );
				}
			);
		} catch ( ImportLockedException $e ) {
			if ( null !== $partial ) {
				if ( null !== $progress ) {
					$progress->finish();
				}

				// STDERR, so a machine-readable STDOUT stays empty.
				fwrite( STDERR, 'Batches completed before the import stopped: ' . $this->format_counts( $partial ) . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WP_CLI has no plain STDERR logger.
			}

			throw $e;
		}

		if ( null !== $progress ) {
			$progress->finish();
		}

		if ( $options['porcelain'] ) {
			if ( $results['failed'] > 0 ) {
				WP_CLI::warning( sprintf( '%d row(s) failed.', $results['failed'] ) );

				if ( $options['strict'] ) {
					WP_CLI::error( 'Import completed with failures.' );
				}
			}
			return;
		}

		// Machine-readable formats always print the report, so a clean run still outputs a parseable document.
		if ( empty( $results['errors'] ) && 'yaml' === $options['format'] ) {
			// The YAML formatter renders an empty list as a bare `---`, which parses as null.
			WP_CLI::line( '[]' );
		} elseif ( ! empty( $results['errors'] ) || 'table' !== $options['format'] ) {
			WP_CLI\Utils\format_items( $options['format'], $results['errors'], array( 'row', 'code', 'message' ) );
		}

		$this->report_summary( $results, $options );
	}

	/**
	 * Print the final import summary.
	 *
	 * @param array $results The `ProductImporter::run()` result.
	 * @param array $options Parsed command options, see `__invoke()`.
	 */
	private function report_summary( array $results, array $options ): void {
		$summary = $this->format_counts( $results );

		$strict_failure = $options['strict'] && $results['failed'] > 0;

		if ( 'table' !== $options['format'] ) {
			// STDOUT holds only the machine-readable report.
			fwrite( STDERR, $summary . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WP_CLI has no plain STDERR logger.
		} elseif ( $strict_failure ) {
			WP_CLI::log( $summary );
		} else {
			WP_CLI::success( $summary );
		}

		if ( $strict_failure ) {
			WP_CLI::error( 'Import completed with failures.' );
		}
	}

	/**
	 * Format the row counts of an import result for the summary line.
	 *
	 * @param array $results An import result, or the counts of the batches completed so far.
	 *
	 * @return string
	 */
	private function format_counts( array $results ): string {
		return sprintf(
			'imported %d, imported variations %d, updated %d, skipped %d, failed %d.',
			$results['imported'],
			$results['imported_variations'],
			$results['updated'],
			$results['skipped'],
			$results['failed']
		);
	}
}
