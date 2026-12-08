<?php

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Admin\ImportExport\Product;

use Automattic\WooCommerce\Internal\Brands;
use InvalidArgumentException;

/**
 * Resolves CSV header names to WooCommerce product importer schema keys.
 *
 * Wraps the auto-mapping and validation logic that
 * `WC_Product_CSV_Importer_Controller` uses for the admin CSV importer UI, so
 * runners outside the admin UI (currently the WP-CLI product import command) can
 * build a `mapping` array for `WC_Product_CSV_Importer`.
 *
 * @since 11.5.0
 */
final class MappingResolver {

	/**
	 * Unknown headers are skipped (mapped to an empty target).
	 *
	 * @since 11.5.0
	 */
	public const UNKNOWN_SKIP = 'skip';

	/**
	 * Unknown headers are imported as product meta.
	 *
	 * @since 11.5.0
	 */
	public const UNKNOWN_META = 'meta';

	/**
	 * Regex for the numbered attribute special columns produced by the importer.
	 */
	private const ATTRIBUTE_TARGET_REGEX = '/^attributes:(name|value|taxonomy|visible|default)\d+$/';

	/**
	 * Regex for the numbered download special columns produced by the importer.
	 */
	private const DOWNLOAD_TARGET_REGEX = '/^downloads:(id|name|url)\d+$/';

	/**
	 * Regex for meta targets, which accept any non-empty meta key.
	 */
	private const META_TARGET_REGEX = '/^meta:.+/';

	/**
	 * Cache of the flattened set of valid plain mapping targets, keyed by target name.
	 *
	 * @var array<string, bool>|null
	 */
	private ?array $valid_targets = null;

	/**
	 * Cache of the lowercased meta keys that store product fields, such as `_regular_price`, keyed by meta key.
	 *
	 * @var array<string, bool>|null
	 */
	private ?array $internal_meta_keys = null;

	/**
	 * Build a mapping array for `WC_Product_CSV_Importer` from CSV headers.
	 *
	 * Auto-maps the given headers the same way the admin CSV importer does,
	 * applies overrides on top, and resolves headers that neither auto-map
	 * nor have an override according to `$unknown_mode`. In meta mode, a header that names an internal
	 * product meta key, such as `_regular_price`, is skipped and listed in `internal`, because writing it as
	 * meta would overwrite the product field it stores.
	 *
	 * @since 11.5.0
	 *
	 * @param string[]              $raw_headers  Raw CSV header row.
	 * @param array<string, string> $overrides    Header => target overrides. `''` or `'-'` skips the column.
	 * @param string                $unknown_mode One of `self::UNKNOWN_SKIP` or `self::UNKNOWN_META`.
	 *
	 * @return array{mapping: array<string, string>, unknown: string[], internal: string[]}
	 *
	 * @throws InvalidArgumentException When an override matches no header, or a header or override resolves to an invalid target.
	 *                                  Also when a filter maps a header to a non-string target.
	 */
	public function resolve( array $raw_headers, array $overrides = array(), string $unknown_mode = self::UNKNOWN_SKIP ): array {
		$unmatched = array_diff( array_keys( $overrides ), $raw_headers );
		if ( ! empty( $unmatched ) ) {
			throw new InvalidArgumentException( esc_html( 'Mapping overrides must match a CSV column exactly, including case. No match for: ' . implode( ', ', $unmatched ) ) );
		}

		$this->load_importer();

		$controller  = new CsvImporterController();
		$auto_mapped = $controller->get_auto_mapped_columns( $raw_headers );

		$mapping  = array();
		$unknown  = array();
		$internal = array();

		foreach ( $raw_headers as $index => $header ) {
			$target = $auto_mapped[ $index ] ?? '';

			if ( ! is_string( $target ) ) {
				throw new InvalidArgumentException( esc_html( "The column mapping filter returned a non-string target for: {$header}" ) );
			}

			// get_auto_mapped_columns() leaves an unrecognised header as its own lowercased text, unless that text happens to be a valid key such as `sku`.
			// An empty header, such as from a trailing comma, has no name to report or map to meta, so it stays unmapped.
			if ( '' !== $header && ! isset( $overrides[ $header ] ) && strtolower( $header ) === $target && ! $this->is_valid_target( $target ) ) {
				$target = '';

				if ( self::UNKNOWN_META !== $unknown_mode ) {
					$unknown[] = $header;
				} elseif ( $this->is_internal_meta_key( $header ) ) {
					$internal[] = $header;
				} else {
					$unknown[] = $header;
					$target    = 'meta:' . $header;
				}
			}

			$mapping[ $header ] = $target;
		}

		foreach ( $overrides as $header => $target ) {
			$mapping[ $header ] = ( '' === $target || '-' === $target ) ? '' : $target;
		}

		$invalid = array();
		foreach ( $mapping as $header => $target ) {
			if ( '' !== $target && ! $this->is_valid_target( $target ) ) {
				$invalid[] = $header . ' => ' . $target;
			}
		}

		if ( ! empty( $invalid ) ) {
			throw new InvalidArgumentException( esc_html( 'Invalid mapping target(s): ' . implode( ', ', $invalid ) ) );
		}

		return array(
			'mapping'  => $mapping,
			'unknown'  => $unknown,
			'internal' => $internal,
		);
	}

	/**
	 * Parse a mapping override spec into a header => target array.
	 *
	 * Accepts a `@path/to/file.json` reference to a JSON file, an inline JSON
	 * object starting with `{`, or a comma-separated list of `Header=target`
	 * pairs.
	 *
	 * @since 11.5.0
	 *
	 * @param string $spec The override spec.
	 *
	 * @return array<string, string>
	 *
	 * @throws InvalidArgumentException When the spec references a file that cannot be read, or is malformed.
	 */
	public function parse_overrides( string $spec ): array {
		if ( '' === $spec ) {
			return array();
		}

		if ( '@' === $spec[0] ) {
			$path = substr( $spec, 1 );

			if ( ! is_readable( $path ) ) {
				throw new InvalidArgumentException( esc_html( "Could not read mapping overrides file: {$path}" ) );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file read for a CLI-provided mapping override file, already checked for readability above.
			$contents = file_get_contents( $path );

			if ( false === $contents ) {
				throw new InvalidArgumentException( esc_html( "Could not read mapping overrides file: {$path}" ) );
			}

			return $this->decode_json_overrides( $contents );
		}

		if ( '{' === $spec[0] ) {
			return $this->decode_json_overrides( $spec );
		}

		$overrides = array();

		foreach ( explode( ',', $spec ) as $pair ) {
			$pair = trim( $pair );

			if ( '' === $pair ) {
				continue;
			}

			$parts = explode( '=', $pair, 2 );

			if ( 2 !== count( $parts ) ) {
				throw new InvalidArgumentException( esc_html( "Malformed mapping override pair: {$pair}" ) );
			}

			$overrides[ trim( $parts[0] ) ] = trim( $parts[1] );
		}

		return $overrides;
	}

	/**
	 * Check whether a mapping target is a valid `WC_Product_CSV_Importer` schema key.
	 *
	 * @since 11.5.0
	 *
	 * @param string $target The mapping target to check.
	 *
	 * @return bool
	 */
	public function is_valid_target( string $target ): bool {
		if ( isset( $this->get_valid_targets()[ $target ] ) ) {
			return true;
		}

		return (bool) preg_match( self::META_TARGET_REGEX, $target )
			|| (bool) preg_match( self::ATTRIBUTE_TARGET_REGEX, $target )
			|| (bool) preg_match( self::DOWNLOAD_TARGET_REGEX, $target );
	}

	/**
	 * Decode a JSON overrides string into a flat header => target array.
	 *
	 * @param string $json JSON string, either from a file or given inline.
	 *
	 * @return array<string, string>
	 *
	 * @throws InvalidArgumentException When the JSON is invalid or not a flat string map.
	 */
	private function decode_json_overrides( string $json ): array {
		$decoded = json_decode( $json );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_object( $decoded ) ) {
			throw new InvalidArgumentException( 'Mapping overrides JSON is invalid.' );
		}

		$overrides = array();

		foreach ( get_object_vars( $decoded ) as $key => $value ) {
			if ( ! is_string( $value ) ) {
				throw new InvalidArgumentException( 'Mapping overrides JSON must be a flat object of string keys to string values.' );
			}

			// PHP turns numeric JSON keys, such as a header named "2024", into integers.
			$overrides[ (string) $key ] = $value;
		}

		return $overrides;
	}

	/**
	 * Get the flattened set of valid plain mapping targets, keyed by target name.
	 *
	 * @return array<string, bool>
	 */
	private function get_valid_targets(): array {
		if ( null !== $this->valid_targets ) {
			return $this->valid_targets;
		}

		$this->load_importer();

		$options = ( new CsvImporterController() )->get_column_mapping_options();
		$flat    = array();

		foreach ( $options as $key => $value ) {
			if ( is_array( $value ) ) {
				if ( isset( $value['options'] ) && is_array( $value['options'] ) ) {
					foreach ( array_keys( $value['options'] ) as $sub_key ) {
						$flat[ $sub_key ] = true;
					}
				}
				continue;
			}

			$flat[ $key ] = true;
		}

		// These are numbered special-column templates (attributes:name, downloads:id, meta:...)
		// with no number appended; real targets are validated via the special-prefix regexes instead.
		foreach ( array_keys( $flat ) as $key ) {
			if ( 0 === strpos( $key, 'attributes:' ) || 0 === strpos( $key, 'downloads:' ) || 0 === strpos( $key, 'meta:' ) ) {
				unset( $flat[ $key ] );
			}
		}

		$this->valid_targets = $flat;

		return $this->valid_targets;
	}

	/**
	 * Whether a meta key stores a product field, such as `_regular_price`, so writing it as meta would set that field.
	 *
	 * Besides the data stores' fixed lists, `WC_Data` treats `_` plus any product data key (`_name`, `_status`) as
	 * internal once a saved product is read, so those count too. The match ignores case.
	 *
	 * @param string $key Meta key.
	 *
	 * @return bool
	 */
	private function is_internal_meta_key( string $key ): bool {
		if ( null === $this->internal_meta_keys ) {
			$keys = array_merge(
				\WC_Data_Store::load( 'product' )->get_internal_meta_keys(),
				\WC_Data_Store::load( 'product-variation' )->get_internal_meta_keys()
			);

			foreach ( array( \WC_Product_Simple::class, \WC_Product_Variable::class, \WC_Product_Grouped::class, \WC_Product_External::class, \WC_Product_Variation::class ) as $class ) {
				foreach ( ( new $class() )->get_data_keys() as $data_key ) {
					$keys[] = '_' . $data_key;
				}
			}

			$this->internal_meta_keys = array_fill_keys( array_map( 'strtolower', $keys ), true );
		}

		return isset( $this->internal_meta_keys[ strtolower( $key ) ] );
	}

	/**
	 * Load the admin-only importer controller class, which is not included outside admin requests.
	 *
	 * Also loads the admin-only brands class, which registers the Brands column import hooks.
	 */
	private function load_importer(): void {
		if ( ! class_exists( 'WC_Product_CSV_Importer_Controller' ) ) {
			include_once WC_ABSPATH . 'includes/admin/importers/class-wc-product-csv-importer-controller.php';
		}

		if ( Brands::is_enabled() && ! class_exists( 'WC_Brands_Admin', false ) ) {
			include_once WC_ABSPATH . 'includes/admin/class-wc-admin-brands.php';
		}
	}
}
