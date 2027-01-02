<?php
/**
 * Abstract Product importer
 *
 * @package  WooCommerce\Import
 * @version  3.1.0
 */

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Utilities\NumberUtil;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Include dependencies.
 */
if ( ! class_exists( 'WC_Importer_Interface', false ) ) {
	include_once WC_ABSPATH . 'includes/interfaces/class-wc-importer-interface.php';
}

/**
 * WC_Product_Importer Class.
 */
abstract class WC_Product_Importer implements WC_Importer_Interface {

	/**
	 * CSV file.
	 *
	 * @var string
	 */
	protected $file = '';

	/**
	 * The file position after the last read.
	 *
	 * @var int
	 */
	protected $file_position = 0;

	/**
	 * Importer parameters.
	 *
	 * @var array
	 */
	protected $params = array();

	/**
	 * Raw keys - CSV raw headers.
	 *
	 * @var array
	 */
	protected $raw_keys = array();

	/**
	 * Mapped keys - CSV headers.
	 *
	 * @var array
	 */
	protected $mapped_keys = array();

	/**
	 * Raw data.
	 *
	 * @var array
	 */
	protected $raw_data = array();

	/**
	 * Raw data.
	 *
	 * @var array
	 */
	protected $file_positions = array();

	/**
	 * Parsed data.
	 *
	 * @var array
	 */
	protected $parsed_data = array();

	/**
	 * Start time of current import.
	 *
	 * (default value: 0)
	 *
	 * @var int
	 */
	protected $start_time = 0;

	/**
	 * Image alt text the current row sets once its product is saved: attachment IDs and alt texts, keyed by position.
	 *
	 * @var array{0: array<int, int>, 1: array<int, string>}|null
	 */
	private $pending_image_alt_text = null;

	/**
	 * Warnings about image alt text the current row kept, replaced or skipped.
	 *
	 * @var WP_Error[]
	 */
	private $image_alt_text_warnings = array();

	/**
	 * Get file raw headers.
	 *
	 * @return array
	 */
	public function get_raw_keys() {
		return $this->raw_keys;
	}

	/**
	 * Get file mapped headers.
	 *
	 * @return array
	 */
	public function get_mapped_keys() {
		return ! empty( $this->mapped_keys ) ? $this->mapped_keys : $this->raw_keys;
	}

	/**
	 * Get raw data.
	 *
	 * @return array
	 */
	public function get_raw_data() {
		return $this->raw_data;
	}

	/**
	 * Get parsed data.
	 *
	 * @return array
	 */
	public function get_parsed_data() {
		/**
		 * Filter product importer parsed data.
		 *
		 * @param array $parsed_data Parsed data.
		 * @param WC_Product_Importer $importer Importer instance.
		 */
		return apply_filters( 'woocommerce_product_importer_parsed_data', $this->parsed_data, $this );
	}

	/**
	 * Get importer parameters.
	 *
	 * @return array
	 */
	public function get_params() {
		return $this->params;
	}

	/**
	 * Get file pointer position from the last read.
	 *
	 * @return int
	 */
	public function get_file_position() {
		return $this->file_position;
	}

	/**
	 * Get file pointer position as a percentage of file size.
	 *
	 * @return int
	 */
	public function get_percent_complete() {
		$size = filesize( $this->file );
		if ( ! $size ) {
			return 0;
		}

		return absint( min( floor( ( $this->file_position / $size ) * 100 ), 100 ) );
	}

	/**
	 * Prepare a single product for create or update.
	 *
	 * @param  array $data     Item data.
	 * @return WC_Product|WP_Error
	 */
	protected function get_product_object( $data ) {
		$id = isset( $data['id'] ) ? absint( $data['id'] ) : 0;

		// Type is the most important part here because we need to be using the correct class and methods.
		if ( isset( $data['type'] ) ) {

			if ( ! array_key_exists( $data['type'], WC_Admin_Exporters::get_product_types() ) ) {
				return new WP_Error( 'woocommerce_product_importer_invalid_type', __( 'Invalid product type.', 'woocommerce' ), array( 'status' => 401 ) );
			}

			try {
				// Prevent getting "variation_invalid_id" error message from Variation Data Store.
				if ( ProductType::VARIATION === $data['type'] ) {
					$post_type = $id ? get_post_type( $id ) : false;

					// The wp_update_post() below rewrites the post type, so refuse an ID that is
					// not already a product or variation to avoid converting an arbitrary post.
					if ( $post_type && ! in_array( $post_type, array( 'product', 'product_variation' ), true ) ) {
						return new WP_Error(
							'woocommerce_product_csv_importer_invalid_id',
							/* translators: %d: product ID */
							sprintf( __( 'Invalid product ID %d.', 'woocommerce' ), $id ),
							array(
								'id'     => $id,
								'status' => 401,
							)
						);
					}

					$was_variation = 'product_variation' === $post_type;

					$id = wp_update_post(
						array(
							'ID'        => $id,
							'post_type' => 'product_variation',
						)
					);

					// A placeholder created for this row by parse_id_field() is a
					// simple product, so the product data store may have assigned it
					// the default product category. Variations must not carry
					// product_cat/product_tag terms, and WordPress does not clear
					// them when the post type changes, so remove them here — but
					// only when the post was just converted into a variation.
					// Pre-existing variations (e.g. re-imports with "update
					// existing" enabled) must keep any terms attached to them.
					if ( $id && ! is_wp_error( $id ) && ! $was_variation ) {
						wp_delete_object_term_relationships( $id, array( 'product_cat', 'product_tag' ) );
					}
				}

				$product = wc_get_product_object( $data['type'], $id );
			} catch ( WC_Data_Exception $e ) {
				return new WP_Error( 'woocommerce_product_csv_importer_' . $e->getErrorCode(), $e->getMessage(), array( 'status' => 401 ) );
			}
		} elseif ( ! empty( $data['id'] ) ) {
			$product = wc_get_product( $id );

			if ( ! $product ) {
				return new WP_Error(
					'woocommerce_product_csv_importer_invalid_id',
					/* translators: %d: product ID */
					sprintf( __( 'Invalid product ID %d.', 'woocommerce' ), $id ),
					array(
						'id'     => $id,
						'status' => 401,
					)
				);
			}
		} else {
			$product = wc_get_product_object( ProductType::SIMPLE, $id );
		}

		return apply_filters( 'woocommerce_product_import_get_product_object', $product, $data );
	}

	/**
	 * Reduce a Global Unique ID to the form it is stored in.
	 *
	 * Keep this in step with the stripping in WC_Product::set_global_unique_id(), so a row is
	 * matched and judged usable on the same value the product would be saved with.
	 *
	 * @param string $global_unique_id Global Unique ID as entered in the row.
	 * @return string Stored form of the Global Unique ID, or an empty string when nothing is left of it.
	 *
	 * @since 11.2.0
	 */
	protected function normalize_global_unique_id( $global_unique_id ) {
		return (string) preg_replace( '/[^' . WC_Product::GLOBAL_UNIQUE_ID_CHARACTERS . ']/', '', (string) $global_unique_id );
	}

	/**
	 * Find the product a row refers to by its Global Unique ID.
	 *
	 * A match whose product type disagrees with the row type is refused, because
	 * get_product_object() would otherwise convert the matched product to that type.
	 *
	 * @param string $global_unique_id Global Unique ID as entered in the row.
	 * @param string $type             Row product type, or an empty string when the row has none.
	 * @return int|WP_Error Product ID, 0 when nothing matches, or WP_Error for a type mismatch.
	 *
	 * @since 11.2.0
	 */
	protected function match_product_id_by_global_unique_id( $global_unique_id, $type ) {
		$global_unique_id = $this->normalize_global_unique_id( $global_unique_id );

		if ( '' === $global_unique_id ) {
			return 0;
		}

		$product_id = (int) wc_get_product_id_by_global_unique_id( $global_unique_id );

		if ( ! $product_id || '' === $type ) {
			return $product_id;
		}

		if ( WC_Product_Factory::get_product_type( $product_id ) !== $type ) {
			return new WP_Error(
				'woocommerce_product_importer_global_unique_id_type_mismatch',
				esc_html__( 'The Global Unique ID matches a product of a different type.', 'woocommerce' ),
				array(
					'id'               => $product_id,
					'global_unique_id' => esc_attr( $global_unique_id ),
					'status'           => 401,
				)
			);
		}

		return $product_id;
	}

	/**
	 * Process a single item and save.
	 *
	 * @throws Exception If item cannot be processed.
	 * @param  array $data Raw CSV data.
	 * @return array|WP_Error
	 */
	protected function process_item( $data ) {
		try {
			$sale_dates_to_clear = $data['_wc_csv_sale_dates_to_clear'] ?? array();
			unset( $data['_wc_csv_sale_dates_to_clear'] );

			do_action( 'woocommerce_product_import_before_process_item', $data );
			$data = apply_filters( 'woocommerce_product_import_process_item_data', $data );

			// Get product ID from SKU if created during the importation.
			if ( empty( $data['id'] ) && ! empty( $data['sku'] ) ) {
				$product_id = wc_get_product_id_by_sku( $data['sku'] );

				if ( $product_id ) {
					$data['id'] = $product_id;
				}
			}

			$post_type        = empty( $data['id'] ) ? false : get_post_type( absint( $data['id'] ) );
			$is_variation_row = isset( $data['type'] ) ? ProductType::VARIATION === $data['type'] : 'product_variation' === $post_type;

			if ( $is_variation_row ) {
				// get_product_object() would turn any post with this ID into a variation.
				if ( $post_type && ! in_array( $post_type, array( 'product', 'product_variation' ), true ) ) {
					return new WP_Error(
						'woocommerce_product_csv_importer_invalid_id',
						/* translators: %d: product ID */
						sprintf( __( 'Invalid product ID %d.', 'woocommerce' ), absint( $data['id'] ) ),
						array(
							'id'     => absint( $data['id'] ),
							'status' => 401,
						)
					);
				}

				// A blank or missing Parent keeps an existing variation's parent, but an existing product turning into a variation needs one.
				$converts_product = 'product' === $post_type && 'importing' !== get_post_status( absint( $data['id'] ) );

				if ( ! $converts_product && '' === ( $data['parent_id'] ?? '' ) ) {
					unset( $data['parent_id'] );

					// The kept parent still has to hold the variation, or set_variation_data() would skip the row's attributes.
					// A new or placeholder row has no parent to keep, so it fails here instead of creating a variation without one.
					$current_parent = 'product_variation' === $post_type ? wp_get_post_parent_id( absint( $data['id'] ) ) : 0;
					$parent         = $this->get_variation_parent( $current_parent ? $current_parent : null );
				} else {
					// Check the parent before get_product_object() turns the post into a variation, so a row with an unusable parent changes nothing.
					$parent = $this->get_variation_parent( $data['parent_id'] ?? null );
				}

				if ( is_wp_error( $parent ) ) {
					return $parent;
				}
			}

			$object   = $this->get_product_object( $data );
			$updating = false;

			if ( is_wp_error( $object ) ) {
				return $object;
			}

			if ( $object->get_id() && 'importing' !== $object->get_status() ) {
				$updating = true;
			}

			if ( ProductType::EXTERNAL === $object->get_type() ) {
				unset( $data['manage_stock'], $data['stock_status'], $data['backorders'], $data['low_stock_amount'] );
			}
			$is_variation = false;
			if ( ProductType::VARIATION === $object->get_type() ) {
				if ( isset( $data['status'] ) && -1 === $data['status'] ) {
					$data['status'] = 0; // Variations cannot be drafts - set to private.
				}
				if ( isset( $data['description'] ) ) {
					$data['description'] = wp_kses_post( $data['description'] );
				}
				$is_variation = true;
			}

			if ( 'importing' === $object->get_status() ) {
				$object->set_status( ProductStatus::PUBLISH );
				$object->set_slug( '' );
			}

			// Cost needs to be set explicitly because null is a legal value
			// but set_props doesn't support nulls.
			if ( array_key_exists( 'cogs_value', $data ) ) {
				$object->set_cogs_value( $data['cogs_value'] );
				unset( $data['cogs_value'] );
			}

			$result = $object->set_props( array_intersect_key( $data, array_flip( $object->get_data_keys() ) ) );

			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			// Clear before the pre-insert filter, so dates the filter sets are kept.
			foreach ( array( 'date_on_sale_from', 'date_on_sale_to' ) as $key ) {
				$value = $data[ $key ] ?? null;
				if ( is_array( $sale_dates_to_clear ) && in_array( $key, $sale_dates_to_clear, true ) && array_key_exists( $key, $data ) && ( null === $value || ( is_string( $value ) && 1 === preg_match( '/^[\s\p{Z}]*$/u', $value ) ) ) ) {
					$object->{"set_$key"}( '' );
				}
			}

			if ( ProductType::VARIATION === $object->get_type() ) {
				$this->set_variation_data( $object, $data );
			} else {
				$this->set_product_data( $object, $data );
			}

			$this->set_image_data( $object, $data );
			$this->set_meta_data( $object, $data );

			$object = apply_filters( 'woocommerce_product_import_pre_insert_product_object', $object, $data );
			$object->save();

			do_action( 'woocommerce_product_import_inserted_product_object', $object, $data );

			// Images are shared with other products, so their alt text only changes once the row is saved.
			// A failed insert leaves the ID at 0 without throwing.
			if ( $this->pending_image_alt_text && $object->get_id() ) {
				$this->set_image_alt_text( ...$this->pending_image_alt_text );
			}
			$this->pending_image_alt_text = null;

			return array(
				'id'           => $object->get_id(),
				'updated'      => $updating,
				'is_variation' => $is_variation,
			);
		} catch ( Exception $e ) {
			$this->pending_image_alt_text = null;

			return new WP_Error( 'woocommerce_product_importer_error', $e->getMessage(), array( 'status' => $e->getCode() ) );
		}
	}

	/**
	 * Convert raw image URLs to IDs and set.
	 *
	 * @param WC_Product $product Product instance.
	 * @param array      $data    Item data.
	 */
	protected function set_image_data( &$product, $data ) {
		// Image URLs need converting to IDs before inserting.
		if ( isset( $data['raw_image_id'] ) ) {
			$attachment_id = $this->get_attachment_id_from_url( $data['raw_image_id'], $product->get_id() );
			$product->set_image_id( $attachment_id );
			wc_product_attach_featured_image( $attachment_id, $product );
		}

		// Gallery image URLs need converting to IDs before inserting.
		$gallery_by_position = null;
		if ( isset( $data['raw_gallery_image_ids'] ) ) {
			$gallery_image_ids   = array();
			$gallery_by_position = array();

			foreach ( $data['raw_gallery_image_ids'] as $position => $image_id ) {
				$attachment_id                          = $this->get_attachment_id_from_url( $image_id, $product->get_id() );
				$gallery_image_ids[]                    = $attachment_id;
				$gallery_by_position[ (int) $position ] = $attachment_id;
			}
			$product->set_gallery_image_ids( $gallery_image_ids );
		}

		if ( ! empty( $data['image_alt_text'] ) && is_array( $data['image_alt_text'] ) ) {
			// Alt texts pair with the row's Images cell: the featured image first, then the gallery, keeping the gaps of skipped values.
			$image_ids = array();
			if ( null !== $gallery_by_position ) {
				$image_ids[0] = (int) $product->get_image_id( 'edit' );
				foreach ( $gallery_by_position as $position => $attachment_id ) {
					$image_ids[ $position + 1 ] = (int) $attachment_id;
				}
			}

			$alt_texts = array_filter( $data['image_alt_text'], static fn( $alt_text ): bool => '' !== $alt_text );

			// Alt text without an image usually means the values are misaligned, for example by an unescaped |, so none of them is reliable.
			if ( array_diff_key( $alt_texts, array_filter( $image_ids ) ) ) {
				$this->image_alt_text_warnings[] = new WP_Error(
					'woocommerce_product_importer_image_alt_text_skipped',
					esc_html__( 'Set no image alt text, because some alt text has no matching image in this row\'s Images column. Alt texts pair with images by position: separate them with |, and put a backslash before any | inside alt text.', 'woocommerce' )
				);
			} else {
				$this->pending_image_alt_text = array( $image_ids, $alt_texts );
			}
		}
	}

	/**
	 * Set the alt text of a row's images.
	 *
	 * Alt text belongs to the attachment, which other products can share. Empty alt text is filled in; text an image
	 * already has is only replaced when updating existing products, and each replaced or kept text is reported.
	 *
	 * @param array<int, int>    $image_ids Attachment IDs keyed by their position in the Images cell.
	 * @param array<int, string> $alt_texts Non-empty alt texts keyed by positions that have an image.
	 */
	private function set_image_alt_text( array $image_ids, array $alt_texts ): void {
		foreach ( $alt_texts as $position => $alt_text ) {
			$image_id = $image_ids[ $position ];

			// The CSV value is cleaned, so compare it with the cleaned current text.
			$current = sanitize_text_field( (string) get_post_meta( $image_id, '_wp_attachment_image_alt', true ) );

			if ( $current === $alt_text ) {
				continue;
			}

			if ( '' !== $current && empty( $this->params['update_existing'] ) ) {
				/* translators: 1: Image file name, 2: Alt text the image already has, 3: Alt text from the CSV row. */
				$message = __( 'Kept the alt text "%2$s" of image %1$s instead of "%3$s". To replace it, import with "Update existing products".', 'woocommerce' );
				$this->add_image_alt_text_warning( 'woocommerce_product_importer_image_alt_text_kept', $message, $image_id, $current, $alt_text );
				continue;
			}

			$updated = update_post_meta( $image_id, '_wp_attachment_image_alt', wp_slash( $alt_text ) );

			if ( '' !== $current && false !== $updated ) {
				/* translators: 1: Image file name, 2: Alt text the image had, 3: Alt text from the CSV row. */
				$message = __( 'Replaced the alt text "%2$s" of image %1$s with "%3$s". The image shows this alt text everywhere it is used.', 'woocommerce' );
				$this->add_image_alt_text_warning( 'woocommerce_product_importer_image_alt_text_replaced', $message, $image_id, $current, $alt_text );
			}
		}
	}

	/**
	 * Report alt text an image kept or had replaced. The image is named by its file name, or by its ID when it has no file.
	 *
	 * @param string $code     Error code.
	 * @param string $message  Translated message with placeholders for the image, its alt text and the row's alt text.
	 * @param int    $image_id Attachment ID.
	 * @param string $current  Alt text the image had.
	 * @param string $alt_text Alt text from the CSV row.
	 */
	private function add_image_alt_text_warning( string $code, string $message, int $image_id, string $current, string $alt_text ): void {
		$file = get_attached_file( $image_id );
		/* translators: %d: Attachment ID. */
		$image = $file ? wp_basename( $file ) : sprintf( __( '#%d', 'woocommerce' ), $image_id );

		$this->image_alt_text_warnings[] = new WP_Error( $code, sprintf( esc_html( $message ), esc_html( $image ), esc_html( $current ), esc_html( $alt_text ) ) );
	}

	/**
	 * Return the image alt text warnings raised since the last call, and clear them.
	 *
	 * @since 11.5.0
	 *
	 * @return WP_Error[]
	 */
	protected function take_image_alt_text_warnings(): array {
		$warnings                      = $this->image_alt_text_warnings;
		$this->image_alt_text_warnings = array();

		return $warnings;
	}

	/**
	 * Append meta data.
	 *
	 * @param WC_Product $product Product instance.
	 * @param array      $data    Item data.
	 */
	protected function set_meta_data( &$product, $data ) {
		if ( isset( $data['meta_data'] ) ) {
			foreach ( $data['meta_data'] as $meta ) {
				$product->update_meta_data( $meta['key'], $meta['value'] );
			}
		}
	}

	/**
	 * Set product data.
	 *
	 * @param WC_Product $product Product instance.
	 * @param array      $data    Item data.
	 * @throws Exception If data cannot be set.
	 */
	protected function set_product_data( &$product, $data ) {
		if ( isset( $data['raw_attributes'] ) ) {
			$attributes          = array();
			$default_attributes  = array();
			$existing_attributes = $product->get_attributes();

			foreach ( $data['raw_attributes'] as $position => $attribute ) {
				$attribute_id = 0;

				// Get ID if is a global attribute.
				if ( ! empty( $attribute['taxonomy'] ) ) {
					$attribute_id = $this->get_attribute_taxonomy_id( $attribute['name'] );
				}

				// Set attribute visibility.
				if ( isset( $attribute['visible'] ) ) {
					$is_visible = $attribute['visible'];
				} else {
					$is_visible = 1;
				}

				// Get name.
				$attribute_name = $attribute_id ? wc_attribute_taxonomy_name_by_id( $attribute_id ) : $attribute['name'];

				// Set if is a variation attribute based on existing attributes if possible so updates via CSV do not change this.
				$is_variation = 0;

				if ( $existing_attributes ) {
					foreach ( $existing_attributes as $existing_attribute ) {
						if ( $existing_attribute->get_name() === $attribute_name ) {
							$is_variation = $existing_attribute->get_variation();
							break;
						}
					}
				}

				if ( $attribute_id ) {
					if ( isset( $attribute['value'] ) ) {
						$options = array_map( 'wc_sanitize_term_text_based', $attribute['value'] );
						$options = array_filter( $options, 'strlen' );
					} else {
						$options = array();
					}

					// Check for default attributes and set "is_variation".
					if ( ! empty( $attribute['default'] ) && in_array( $attribute['default'], $options, true ) ) {
						$default_term = get_term_by( 'name', $attribute['default'], $attribute_name );

						if ( $default_term && ! is_wp_error( $default_term ) ) {
							$default = $default_term->slug;
						} else {
							$default = sanitize_title( $attribute['default'] );
						}

						$default_attributes[ $attribute_name ] = $default;
						$is_variation                          = 1;
					}

					if ( ! empty( $options ) ) {
						$attribute_object = new WC_Product_Attribute();
						$attribute_object->set_id( $attribute_id );
						$attribute_object->set_name( $attribute_name );
						$attribute_object->set_options( $options );
						$attribute_object->set_position( $position );
						$attribute_object->set_visible( $is_visible );
						$attribute_object->set_variation( $is_variation );

						/**
						 * Filter product attribute after initialization.
						 *
						 * @since 10.6.0
						 *
						 * @param WC_Product_Attribute $attribute_object  The attribute object.
						 * @param array                $attribute         The attribute data.
						 * @param WC_Product           $product           The product object.
						 */
						$attributes[] = apply_filters( 'woocommerce_product_importer_read_attribute', $attribute_object, $attribute, $product );
					}
				} elseif ( isset( $attribute['value'] ) ) {
					// Check for default attributes and set "is_variation".
					if ( ! empty( $attribute['default'] ) && in_array( $attribute['default'], $attribute['value'], true ) ) {
						$default_attributes[ sanitize_title( $attribute['name'] ) ] = $attribute['default'];
						$is_variation = 1;
					}

					$attribute_object = new WC_Product_Attribute();
					$attribute_object->set_name( $attribute['name'] );
					$attribute_object->set_options( $attribute['value'] );
					$attribute_object->set_position( $position );
					$attribute_object->set_visible( $is_visible );
					$attribute_object->set_variation( $is_variation );

					// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- see same filter in the 'if' block.
					$attributes[] = apply_filters( 'woocommerce_product_importer_read_attribute', $attribute_object, $attribute, $product );
				}
			}

			$product->set_attributes( $attributes );

			// Set variable default attributes.
			if ( $product->is_type( ProductType::VARIABLE ) ) {
				$product->set_default_attributes( $default_attributes );
			}
		}
	}

	/**
	 * Get the parent product a variation row names.
	 *
	 * An update import never fills in a placeholder parent, so there the parent must be an existing variable product.
	 *
	 * @param mixed $parent_id Parent ID from the row or the variation's current parent, or null when neither exists.
	 * @return WC_Product|WP_Error The parent, or an error when it cannot hold the variation.
	 */
	private function get_variation_parent( $parent_id ) {
		$parent = null === $parent_id ? false : wc_get_product( $parent_id );

		if ( ! $parent ) {
			return new WP_Error( 'woocommerce_product_importer_missing_variation_parent_id', __( 'Variation cannot be imported: Missing parent ID or parent does not exist yet.', 'woocommerce' ), array( 'status' => 401 ) );
		}

		if ( $parent->is_type( ProductType::VARIATION ) ) {
			return new WP_Error( 'woocommerce_product_importer_parent_set_as_variation', __( 'Variation cannot be imported: Parent product cannot be a product variation', 'woocommerce' ), array( 'status' => 401 ) );
		}

		if ( ! empty( $this->params['update_existing'] ) && ( ! $parent instanceof WC_Product_Variable || in_array( $parent->get_status(), array( 'importing', ProductStatus::TRASH ), true ) ) ) {
			return new WP_Error( 'woocommerce_product_importer_variation_parent_not_variable', __( 'Variation cannot be imported: Parent product must be an existing variable product.', 'woocommerce' ), array( 'status' => 401 ) );
		}

		return $parent;
	}

	/**
	 * Set variation data.
	 *
	 * The parent is checked by process_item() before this runs, so the error is only returned to other callers.
	 *
	 * @param WC_Product $variation Product instance.
	 * @param array      $data    Item data.
	 * @return WP_Error|null Error when the parent cannot hold the variation.
	 * @throws Exception If data cannot be set.
	 */
	protected function set_variation_data( &$variation, $data ) {
		$parent = $this->get_variation_parent( $data['parent_id'] ?? ( $variation->get_parent_id() ? $variation->get_parent_id() : null ) );

		if ( is_wp_error( $parent ) ) {
			return $parent;
		}

		$variation->set_parent_id( $parent->get_id() );

		if ( isset( $data['raw_attributes'] ) ) {
			$attributes        = array();
			$parent_attributes = $this->get_variation_parent_attributes( $data['raw_attributes'], $parent );

			foreach ( $data['raw_attributes'] as $attribute ) {
				$attribute_id = 0;

				// Get ID if is a global attribute. Resolved without creating the attribute, the same way
				// validate_new_variation_attributes() does: creating it yields a taxonomy key the parent
				// cannot have, so the row's attribute is dropped and the variation matches every value.
				if ( ! empty( $attribute['taxonomy'] ) ) {
					$attribute_id = $this->get_existing_attribute_taxonomy_id( $attribute['name'] );
				}

				if ( $attribute_id ) {
					$attribute_name = sanitize_title( wc_attribute_taxonomy_name_by_id( $attribute_id ) );
				} else {
					$attribute_name = sanitize_title( $attribute['name'] );
				}

				if ( ! isset( $parent_attributes[ $attribute_name ] ) || ! $parent_attributes[ $attribute_name ]->get_variation() ) {
					continue;
				}

				$attribute_key   = sanitize_title( $parent_attributes[ $attribute_name ]->get_name() );
				$attribute_value = isset( $attribute['value'] ) ? current( $attribute['value'] ) : '';

				if ( $parent_attributes[ $attribute_name ]->is_taxonomy() ) {
					// If dealing with a taxonomy, we need to get the slug from the name posted to the API.
					$taxonomy_name = $parent_attributes[ $attribute_name ]->get_name();
					$term          = get_term_by( 'name', $attribute_value, $taxonomy_name );

					if ( $term && ! is_wp_error( $term ) ) {
						$attribute_value = $term->slug;
					} else {
						$attribute_value = sanitize_title( $attribute_value );
					}
				}

				$attributes[ $attribute_key ] = $attribute_value;
			}

			$variation->set_attributes( $attributes );
		}

		return null;
	}

	/**
	 * Get variation parent attributes and set "is_variation".
	 *
	 * @param  array      $attributes Attributes list.
	 * @param  WC_Product $parent     Parent product data.
	 * @return array
	 */
	protected function get_variation_parent_attributes( $attributes, $parent ) {
		$parent_attributes = $parent->get_attributes();
		$require_save      = false;

		foreach ( $attributes as $attribute ) {
			$attribute_id = 0;

			// Get ID if is a global attribute. Resolved without creating it, as in set_variation_data().
			if ( ! empty( $attribute['taxonomy'] ) ) {
				$attribute_id = $this->get_existing_attribute_taxonomy_id( $attribute['name'] );
			}

			if ( $attribute_id ) {
				$attribute_name = sanitize_title( wc_attribute_taxonomy_name_by_id( $attribute_id ) );
			} else {
				$attribute_name = sanitize_title( $attribute['name'] );
			}

			// Check if attribute handle variations.
			if ( isset( $parent_attributes[ $attribute_name ] ) && ! $parent_attributes[ $attribute_name ]->get_variation() ) {
				// Re-create the attribute to CRUD save and generate again.
				$parent_attributes[ $attribute_name ] = clone $parent_attributes[ $attribute_name ];
				$parent_attributes[ $attribute_name ]->set_variation( 1 );

				$require_save = true;
			}
		}

		// Save variation attributes.
		if ( $require_save ) {
			$parent->set_attributes( array_values( $parent_attributes ) );
			$parent->save();
		}

		return $parent_attributes;
	}

	/**
	 * Get attachment ID.
	 *
	 * @param  string $url        Attachment URL.
	 * @param  int    $product_id Product ID.
	 * @return int
	 * @throws Exception If attachment cannot be loaded.
	 */
	public function get_attachment_id_from_url( $url, $product_id ) {
		if ( empty( $url ) ) {
			return 0;
		}

		$id         = 0;
		$upload_dir = wp_upload_dir( null, false );
		$base_url   = $upload_dir['baseurl'] . '/';

		// Check first if attachment is inside the WordPress uploads directory, or we're given a filename only.
		if ( false !== strpos( $url, $base_url ) || false === strpos( $url, '://' ) ) {
			// Search for yyyy/mm/slug.extension or slug.extension - remove the base URL.
			$file = str_replace( $base_url, '', $url );
			$args = array(
				'post_type'   => 'attachment',
				'post_status' => 'any',
				'fields'      => 'ids',
				'meta_query'  => array( // @codingStandardsIgnoreLine.
					'relation' => 'OR',
					array(
						'key'     => '_wp_attached_file',
						'value'   => '^' . $file,
						'compare' => 'REGEXP',
					),
					array(
						'key'     => '_wp_attached_file',
						'value'   => '/' . $file,
						'compare' => 'LIKE',
					),
					array(
						'key'     => '_wc_attachment_source',
						'value'   => '/' . $file,
						'compare' => 'LIKE',
					),
				),
			);
		} else {
			// This is an external URL, so compare to source.
			$args = array(
				'post_type'   => 'attachment',
				'post_status' => 'any',
				'fields'      => 'ids',
				'meta_query'  => array( // @codingStandardsIgnoreLine.
					array(
						'value' => $url,
						'key'   => '_wc_attachment_source',
					),
				),
			);
		}

		$ids = get_posts( $args ); // @codingStandardsIgnoreLine.

		if ( $ids ) {
			$id = current( $ids );
		}

		// Upload if attachment does not exists.
		if ( ! $id && stristr( $url, '://' ) ) {
			$upload = wc_rest_upload_image_from_url( $url );

			if ( is_wp_error( $upload ) ) {
				throw new Exception( $upload->get_error_message(), 400 );
			}

			$id = wc_rest_set_uploaded_image_as_attachment( $upload, $product_id );

			if ( ! wp_attachment_is_image( $id ) ) {
				if ( $id > 0 ) {
					wp_delete_attachment( $id, true );
				}

				/* translators: %s: image URL */
				throw new Exception( sprintf( __( 'Not able to attach "%s".', 'woocommerce' ), $url ), 400 );
			}

			// Save attachment source for future reference.
			update_post_meta( $id, '_wc_attachment_source', $url );
		}

		if ( ! $id ) {
			/* translators: %s: image URL */
			throw new Exception( sprintf( __( 'Unable to use image "%s".', 'woocommerce' ), $url ), 400 );
		}

		return $id;
	}

	/**
	 * Get the taxonomy name of a global attribute as written in the imported data.
	 *
	 * @since 11.1.0
	 *
	 * @param  string $raw_name Attribute name or label.
	 * @return string
	 */
	protected function get_attribute_taxonomy_name_from_raw_name( $raw_name ) {
		// These are exported as labels, so convert the label to a name if possible first.
		$attribute_labels = wp_list_pluck( wc_get_attribute_taxonomies(), 'attribute_label', 'attribute_name' );
		$attribute_name   = array_search( $raw_name, $attribute_labels, true );

		// Cast because a numeric attribute name is returned as an integer array key by array_search().
		return $attribute_name ? (string) $attribute_name : wc_sanitize_taxonomy_name( $raw_name );
	}

	/**
	 * Get the ID of an existing global attribute taxonomy, without creating it when it is missing.
	 *
	 * @since 11.1.0
	 *
	 * @param  string $raw_name Attribute name or label.
	 * @return int Attribute taxonomy ID, or 0 when no such global attribute exists.
	 */
	protected function get_existing_attribute_taxonomy_id( $raw_name ) {
		return (int) wc_attribute_taxonomy_id_by_name( $this->get_attribute_taxonomy_name_from_raw_name( $raw_name ) );
	}

	/**
	 * Get attribute taxonomy ID from the imported data.
	 * If does not exists register a new attribute.
	 *
	 * @param  string $raw_name Attribute name.
	 * @return int
	 * @throws Exception If taxonomy cannot be loaded.
	 */
	public function get_attribute_taxonomy_id( $raw_name ) {
		$attribute_name = $this->get_attribute_taxonomy_name_from_raw_name( $raw_name );
		$attribute_id   = $this->get_existing_attribute_taxonomy_id( $raw_name );

		// Get the ID from the name.
		if ( $attribute_id ) {
			return $attribute_id;
		}

		// If the attribute does not exist, create it.
		$attribute_id = wc_create_attribute(
			array(
				'name'         => $raw_name,
				'slug'         => $attribute_name,
				'type'         => 'select',
				'order_by'     => 'menu_order',
				'has_archives' => false,
			)
		);

		if ( is_wp_error( $attribute_id ) ) {
			throw new Exception( $attribute_id->get_error_message(), 400 );
		}

		return $attribute_id;
	}

	/**
	 * Memory exceeded
	 *
	 * Ensures the batch process never exceeds 90%
	 * of the maximum WordPress memory.
	 *
	 * @return bool
	 */
	protected function memory_exceeded() {
		$memory_limit   = $this->get_memory_limit() * 0.9; // 90% of max memory
		$current_memory = memory_get_usage( true );
		$return         = false;
		if ( $current_memory >= $memory_limit ) {
			$return = true;
		}
		return apply_filters( 'woocommerce_product_importer_memory_exceeded', $return );
	}

	/**
	 * Get memory limit
	 *
	 * @return int
	 */
	protected function get_memory_limit() {
		if ( function_exists( 'ini_get' ) ) {
			$memory_limit = ini_get( 'memory_limit' );
		} else {
			// Sensible default.
			$memory_limit = '128M';
		}

		if ( ! $memory_limit || -1 === intval( $memory_limit ) ) {
			// Unlimited, set to 32GB.
			$memory_limit = '32000M';
		}
		return wp_convert_hr_to_bytes( $memory_limit );
	}

	/**
	 * Time exceeded.
	 *
	 * Ensures the batch never exceeds a sensible time limit.
	 * A timeout limit of 30s is common on shared hosting.
	 *
	 * @return bool
	 */
	protected function time_exceeded() {
		$finish = $this->start_time + apply_filters( 'woocommerce_product_importer_default_time_limit', 20 ); // 20 seconds
		$return = false;
		if ( time() >= $finish ) {
			$return = true;
		}
		return apply_filters( 'woocommerce_product_importer_time_exceeded', $return );
	}

	/**
	 * Explode CSV cell values using commas by default, handling escaped
	 * separators and values wrapped in double quotes.
	 *
	 * @since  3.2.0
	 * @param  string $value     Value to explode.
	 * @param  string $separator Separator separating each value. Defaults to comma.
	 * @return array
	 */
	protected function explode_values( $value, $separator = ',' ) {
		$value    = str_replace( '\\,', '::separator::', $value );
		$segments = explode( $separator, $value );
		$values   = $this->group_quoted_values( is_array( $segments ) ? $segments : array( $value ), $separator );
		$values   = array_map( array( $this, 'explode_values_formatter' ), $values );

		return $values;
	}

	/**
	 * Re-join exploded segments that were wrapped in double quotes, so a quoted value
	 * can contain the separator, as in `Red, "Blue, navy", Green`. Quotes that are
	 * balanced inside a segment (`"Large" size`) never open or close a value.
	 *
	 * @since 11.4.0
	 *
	 * @param string[] $segments  Segments produced by splitting the cell on the separator.
	 * @param string   $separator Separator the segments were split on.
	 * @return string[]
	 */
	protected function group_quoted_values( array $segments, $separator ) {
		$values        = array();
		$count         = count( $segments );
		$unclosed_from = $count;

		for ( $i = 0; $i < $count; $i++ ) {
			$segment = trim( $segments[ $i ] );
			$end     = false;

			if ( $this->opens_quoted_value( $segment ) ) {
				if ( $this->is_self_closed_quoted_value( $segment ) ) {
					$end = $i;
				} elseif ( $i < $unclosed_from ) {
					for ( $end = $i + 1; $end < $count; $end++ ) {
						if ( $this->closes_quoted_value( trim( $segments[ $end ] ) ) ) {
							break;
						}
					}

					// Nothing after this segment closes a quote, so later openers cannot be closed either.
					if ( $end >= $count ) {
						$unclosed_from = $i;
						$end           = false;
					}
				}
			}

			if ( false === $end ) {
				$values[] = $segments[ $i ];
				continue;
			}

			$quoted   = trim( implode( $separator, array_slice( $segments, $i, $end - $i + 1 ) ) );
			$values[] = (string) substr( $quoted, 1, -1 );
			$i        = $end;
		}

		return $values;
	}

	/**
	 * Whether a trimmed segment starts a double-quoted value: it begins with a quote that the
	 * segment either closes itself (`"Large"`) or leaves open (`"Blue`, an odd number of quotes).
	 * A lone `"` is left as it is.
	 *
	 * @param string $segment Trimmed segment.
	 * @return bool
	 */
	private function opens_quoted_value( string $segment ): bool {
		return strlen( $segment ) > 1 && '"' === substr( $segment, 0, 1 ) && ( $this->is_self_closed_quoted_value( $segment ) || 1 === substr_count( $segment, '"' ) % 2 );
	}

	/**
	 * Whether a trimmed segment is a complete double-quoted value on its own, such as `"Large"`.
	 * A segment with more quotes, such as `"Pro" or "Max"`, is ambiguous and is left as it is.
	 *
	 * @param string $segment Trimmed segment.
	 * @return bool
	 */
	private function is_self_closed_quoted_value( string $segment ): bool {
		return strlen( $segment ) > 1 && '"' === substr( $segment, 0, 1 ) && '"' === substr( $segment, -1 ) && 2 === substr_count( $segment, '"' );
	}

	/**
	 * Whether a trimmed segment ends a double-quoted value opened by an earlier segment: it ends
	 * with a quote that is not balanced inside the segment, such as `navy"` but not `15" Wheel"` or a lone `"`.
	 *
	 * @param string $segment Trimmed segment.
	 * @return bool
	 */
	private function closes_quoted_value( string $segment ): bool {
		return strlen( $segment ) > 1 && '"' === substr( $segment, -1 ) && 1 === substr_count( $segment, '"' ) % 2;
	}

	/**
	 * Remove formatting and trim each value.
	 *
	 * @since  3.2.0
	 * @param  string $value Value to format.
	 * @return string
	 */
	protected function explode_values_formatter( $value ) {
		return trim( str_replace( '::separator::', ',', $value ) );
	}

	/**
	 * The exporter prepends a ' to escape fields that start with =, +, - or @.
	 * Remove the prepended ' character preceding those characters.
	 *
	 * @since 3.5.2
	 * @param  string $value A string that may or may not have been escaped with '.
	 * @return string
	 */
	protected function unescape_data( $value ) {
		$active_content_triggers = array( "'=", "'+", "'-", "'@" );

		if ( in_array( mb_substr( $value, 0, 2 ), $active_content_triggers, true ) ) {
			$value = mb_substr( $value, 1 );
		}

		return $value;
	}
}
