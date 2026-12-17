<?php
/**
 * Product update ability class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductFieldRefusalsTrait;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce product update ability. It runs the steps of ActionableAbility.
 */
class ProductUpdate extends ActionableAbility {

	use DomainAbilityHelpers;
	use ProductAbilityTrait;
	use ProductFieldRefusalsTrait;

	/**
	 * Ability name.
	 */
	public const ABILITY_NAME = 'woocommerce/product-update';

	/**
	 * The variations that change() planned, saved after their parent by save().
	 *
	 * @var array{save: array<int, array{0: \WC_Product_Variation, 1: array}>, delete: \WC_Product_Variation[]}
	 */
	private array $variations = array(
		'save'   => array(),
		'delete' => array(),
	);

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 10.9.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Update product', 'woocommerce' ),
			'description'         => __(
				'Update an existing product using supported catalog fields.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::get_product_mutation_output_schema(),
			'permission_callback' => array( __CLASS__, 'can_update_product' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * Resource that the ability changes.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'product';
	}

	/**
	 * Load the product to change, with the input type.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Product|\WP_Error
	 */
	protected function load( array $input ) {
		$this->variations   = array(
			'save'   => array(),
			'delete' => array(),
		);
		$this->deleted      = array();
		$this->parent       = null;
		$this->changes_type = false;
		$this->type_deletes = false;
		$this->variable_old = '';

		$product = self::get_product_from_input( $input );

		if ( is_wp_error( $product ) ) {
			return $product;
		}

		// Computed once: the save follows this answer, so the delete check must too.
		$this->type_deletes = isset( $input['type'] ) && self::type_change_deletes_variations( $product, $input['type'] );

		$error = self::recheck_product_permission( $product, 'edit' );
		if ( ! $error && ( $this->type_deletes || self::input_deletes_variations( $input ) ) ) {
			$error = self::recheck_product_permission( $product, 'delete' );
		}
		if ( $error ) {
			return $error;
		}

		if ( empty( array_diff( array_keys( $input ), array( 'id' ) ) ) ) {
			return new \WP_Error(
				'woocommerce_product_update_no_fields',
				__( 'At least one product field is required to update a product.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$error = self::check_publish_permission( $product, $input ) ?? self::check_term_assign_permission( $input, $product );
		if ( is_wp_error( $error ) ) {
			return $error;
		}

		if ( isset( $input['type'] ) && $input['type'] !== $product->get_type() ) {
			$target_class = \WC_Product_Factory::get_product_classname( $product->get_id(), $input['type'] );
			if ( $product instanceof \WC_Product_Variation || is_a( $target_class, \WC_Product_Variation::class, true ) ) {
				return new \WP_Error(
					'woocommerce_product_type_unsupported',
					__( 'A variation cannot change its type, and a product cannot become a variation.', 'woocommerce' ),
					array( 'status' => 400 )
				);
			}
			$this->variable_old = $product instanceof \WC_Product_Variable ? $product->get_type() : '';
			if ( $this->type_deletes && isset( $input['variations'] ) ) {
				return new \WP_Error(
					'woocommerce_product_type_unsupported',
					__( 'This type change deletes every variation of the product, so the call cannot also send variations.', 'woocommerce' ),
					array( 'status' => 400 )
				);
			}
			if ( $this->type_deletes ) {
				$children = self::get_variation_ids( $product->get_id() );
				_prime_post_caches( $children );
				$this->variations['delete'] = array_values( array_filter( array_map( 'wc_get_product', $children ), static fn( $child ) => $child instanceof \WC_Product_Variation ) );
				if ( count( $this->variations['delete'] ) !== count( $children ) ) {
					return new \WP_Error(
						'woocommerce_product_type_unsupported',
						__( 'A variation of this product cannot be loaded, so the ability cannot check it before it deletes it.', 'woocommerce' ),
						array( 'status' => 400 )
					);
				}
			}
			$this->changes_type = true;
			return self::get_product_object_for_type( $input['type'], $product->get_id() );
		}

		return $product;
	}

	/**
	 * Set the product properties in memory.
	 *
	 * @param \WC_Product $subject Product.
	 * @param array       $input   Ability input.
	 * @return null|\WP_Error|array<int, array{0: \WC_Product, 1: array}> The variations that the input names, each with the `extensions` input of its `variations` item. For a variation, its parent.
	 */
	protected function change( $subject, array $input ) {
		$product_config = self::get_product_config_for_product( $subject );

		if ( is_wp_error( $product_config ) ) {
			return $product_config;
		}

		try {
			if ( isset( $input['type'] ) && \WC_Product_Factory::get_product_type( $subject->get_id() ) !== $input['type'] ) {
				self::apply_product_type_config( $subject, $product_config );
			}

			$error = self::set_product_props_from_input( $subject, $input, $product_config );
			if ( is_wp_error( $error ) ) {
				return $error;
			}

			if ( $subject instanceof \WC_Product_Variable && isset( $input['variations'] ) ) {
				$plan = self::plan_variations( $subject, $input['variations'] );
				if ( is_wp_error( $plan ) ) {
					return $plan;
				}
				$this->variations = $plan;
				return $plan['save'];
			}

			$this->parent = self::get_variable_parent( $subject );

			return null === $this->parent ? null : array( array( $this->parent, array() ) );
		} catch ( \WC_Data_Exception $exception ) {
			return self::get_product_data_exception_error( $exception );
		}
	}

	/**
	 * The variations that the `variations` input marked for deletion, as they
	 * were before the delete.
	 *
	 * @var \WC_Product_Variation[]
	 */
	private array $deleted = array();

	/**
	 * The parent of an updated variation, synced after the save.
	 *
	 * @var \WC_Product_Variable|null
	 */
	private ?\WC_Product_Variable $parent = null;

	/**
	 * Whether the input changes the product type.
	 *
	 * @var bool
	 */
	private bool $changes_type = false;

	/**
	 * Whether the type change deletes the variations of the product.
	 *
	 * @var bool
	 */
	private bool $type_deletes = false;

	/**
	 * The old type of a variable product whose type the input changes, else an empty string.
	 *
	 * @var string
	 */
	private string $variable_old = '';

	/**
	 * The variations that the `variations` input or the type change deleted.
	 *
	 * @return \WC_Product_Variation[]
	 */
	protected function get_deleted_objects(): array {
		return $this->deleted;
	}

	/**
	 * The variations that the `variations` input or the type change will delete, for the validators.
	 *
	 * @return \WC_Product_Variation[]
	 */
	protected function get_objects_to_delete(): array {
		return $this->variations['delete'];
	}

	/**
	 * Save the product, then the variations that the input names. A type change
	 * saves without the WooCommerce handler that deletes variations, so the
	 * decision that the permission check and the validators saw is the one that
	 * runs. When it deletes, the ability deletes only the checked variations,
	 * and refuses the call when the save hooks added or removed one.
	 *
	 * @param \WC_Product $subject Changed product.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$this->deleted = array_map( static fn( \WC_Product_Variation $variation ) => clone $variation, $this->variations['delete'] );

		if ( '' !== $this->variable_old && $subject instanceof \WC_Product_Variable && self::filter_deletes_variations( $subject, $this->variable_old ) !== $this->type_deletes ) {
			return new \WP_Error(
				'woocommerce_product_type_unsupported',
				__( 'The other fields of this call change whether the type change deletes the variations. Change the type in a call of its own.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$error = $this->get_changed_variations_error( $subject->get_id() );
		if ( null !== $error ) {
			return $error;
		}

		$defaults = $subject->get_changes()['default_attributes'] ?? null;
		$error    = $this->changes_type ? self::save_product_keeping_variations( $subject ) : self::save_product( $subject, 'woocommerce_product_update_failed' );
		if ( is_wp_error( $error ) ) {
			return $error;
		}

		if ( $this->type_deletes ) {
			$error = $this->get_changed_variations_error( $subject->get_id() );
			if ( null !== $error ) {
				return $error;
			}
			foreach ( $this->variations['delete'] as $variation ) {
				$variation_id = $variation->get_id();
				if ( ! $variation->delete( true ) || null !== get_post( $variation_id ) ) {
					return new \WP_Error( 'woocommerce_product_update_failed', __( 'Failed to delete a variation.', 'woocommerce' ), array( 'status' => 500 ) );
				}
			}
			$this->variations['delete'] = array();
			if ( $subject instanceof \WC_Product_Grouped ) {
				$subject->get_data_store()->sync_price( $subject ); // @phpstan-ignore method.notFound (WC_Data_Store forwards the call to the grouped product data store)
				$subject->set_price( (string) get_post_meta( $subject->get_id(), '_price', true ) );
			} elseif ( ! $subject instanceof \WC_Product_Variable ) {
				delete_post_meta( $subject->get_id(), '_price' );
				add_post_meta( $subject->get_id(), '_price', $subject->get_price( 'edit' ) );
				$subject->get_data_store()->refresh_product_lookup_table( $subject->get_id() ); // @phpstan-ignore method.notFound (WC_Data_Store forwards the call to the product data store)
			}
		}

		if ( $subject instanceof \WC_Product_Variable ) {
			// WC_Data::apply_changes() merges arrays recursively. Restore the replacement list
			// before variation sync saves the parent again with any removed keys still in memory.
			if ( null !== $defaults && $defaults !== $subject->get_default_attributes( 'edit' ) ) {
				$subject->set_default_attributes( $defaults );
			}

			$error = self::save_variations( $subject, $this->variations, 'woocommerce_product_update_failed' );
			if ( null === $error && $this->changes_type && empty( $this->variations['save'] ) && empty( $this->variations['delete'] ) ) {
				self::sync_variable_parent( $subject );
			}
			// Sync saves merge removed defaults back into memory; callbacks need the replacement list.
			if ( null === $error && null !== $defaults && $defaults !== $subject->get_default_attributes( 'edit' ) ) {
				$subject->set_default_attributes( $defaults );
			}
			return $error;
		}

		if ( null !== $this->parent ) {
			self::sync_variable_parent( $this->parent );
		}

		return null;
	}

	/**
	 * A conflict error when the variations of a product differ from the ones
	 * that the type change deletes, else null.
	 *
	 * @param int $product_id Product ID.
	 * @return \WP_Error|null
	 */
	private function get_changed_variations_error( int $product_id ): ?\WP_Error {
		if ( ! $this->type_deletes ) {
			return null;
		}
		$planned = array_map( static fn( \WC_Product_Variation $variation ) => $variation->get_id(), $this->variations['delete'] );
		$current = self::get_variation_ids( $product_id );
		sort( $planned );
		sort( $current );
		if ( $planned === $current ) {
			return null;
		}

		return new \WP_Error( 'woocommerce_product_update_conflict', __( 'The variations of the product changed during the call. Try again.', 'woocommerce' ), array( 'status' => 409 ) );
	}

	/**
	 * Save a product whose type changes without the WooCommerce handler that
	 * deletes the variations in the save. The ability deletes them itself.
	 *
	 * @param \WC_Product $product Changed product.
	 * @return null|\WP_Error
	 */
	private static function save_product_keeping_variations( \WC_Product $product ) {
		$handler  = array( \WC_Post_Data::class, 'product_type_changed' );
		$priority = has_action( 'woocommerce_product_type_changed', $handler );
		if ( false !== $priority ) {
			remove_action( 'woocommerce_product_type_changed', $handler, $priority );
		}
		try {
			return self::save_product( $product, 'woocommerce_product_update_failed' );
		} finally {
			if ( false !== $priority ) {
				add_action( 'woocommerce_product_type_changed', $handler, $priority, 3 );
			}
		}
	}

	/**
	 * The ability output for the saved product.
	 *
	 * @param \WC_Product $subject Saved product.
	 * @return array|\WP_Error
	 */
	protected function prepare_response( $subject ) {
		return self::format_product_mutation_response( $subject, array_column( $this->variations['save'], 0 ) );
	}

	/**
	 * Check product update access.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 *
	 * @since 10.9.0
	 */
	public static function can_update_product( $input = array() ): bool {
		$product_id = self::get_id_from_input( $input );
		if ( ! self::check_product_permission( $product_id, 'edit' ) ) {
			return false;
		}
		$product = is_string( $input['type'] ?? null ) ? wc_get_product( $product_id ) : null;
		$deletes = self::input_deletes_variations( $input )
			|| ( $product instanceof \WC_Product && self::type_change_deletes_variations( $product, $input['type'] ) );

		return ! $deletes || self::check_product_permission( $product_id, 'delete' );
	}

	/**
	 * Whether the input lists variations to delete.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	private static function input_deletes_variations( $input ): bool {
		return ! empty( array_filter( array_column( $input['variations'] ?? array(), 'delete' ) ) );
	}

	/**
	 * Whether a type change deletes the variations of a product. A product of
	 * a variable class that becomes a product of a class that is not variable
	 * always loses its variations. Here the ability differs from WooCommerce on
	 * purpose: WooCommerce keeps them when the filter returns false, and they
	 * stay without a variable parent. Between two variable classes the filter
	 * decides. It gets the product with its new class, as WooCommerce passes
	 * it in the save.
	 *
	 * @param \WC_Product $product Product before the change.
	 * @param string      $type    New product type.
	 * @return bool
	 */
	private static function type_change_deletes_variations( \WC_Product $product, string $type ): bool {
		$from = $product->get_type();
		if ( ! $product instanceof \WC_Product_Variable || $type === $from || is_a( \WC_Product_Factory::get_product_classname( $product->get_id(), $type ), \WC_Product_Variation::class, true ) ) {
			return false;
		}
		$target = self::get_product_object_for_type( $type, $product->get_id() );
		if ( is_wp_error( $target ) ) {
			return false;
		}
		if ( ! $target instanceof \WC_Product_Variable ) {
			return true;
		}

		return self::filter_deletes_variations( $target, $from );
	}

	/**
	 * Whether the WooCommerce filter deletes the variations of a variable
	 * product that changes into another variable type. The save asks again
	 * with the changed product, to refuse a call whose other fields change the answer.
	 *
	 * @param \WC_Product $target Product with its new type.
	 * @param string      $from   Old product type.
	 * @return bool
	 */
	private static function filter_deletes_variations( \WC_Product $target, string $from ): bool {
		$type = $target->get_type();

		/**
		 * Filter whether WooCommerce deletes the variations of a variable product when its type changes.
		 *
		 * @since 5.0.0
		 *
		 * @param bool        $delete  Whether to delete the variations.
		 * @param \WC_Product $product Product with its new type.
		 * @param string      $from    Old product type.
		 * @param string      $to      New product type.
		 */
		return (bool) apply_filters( 'woocommerce_delete_variations_on_product_type_change', false, $target, $from, $type );
	}

	/**
	 * The IDs of every variation of a product, with the query that the
	 * variable product data store uses to delete them, trashed ones included.
	 *
	 * @param int $product_id Product ID.
	 * @return int[]
	 */
	private static function get_variation_ids( int $product_id ): array {
		return wp_parse_id_list(
			get_posts(
				array(
					'post_parent' => $product_id,
					'post_type'   => 'product_variation',
					'fields'      => 'ids',
					'post_status' => array( 'any', ProductStatus::TRASH, ProductStatus::AUTO_DRAFT ),
					'numberposts' => -1,
				)
			)
		);
	}

	/**
	 * Get the ability input schema.
	 *
	 * @return array
	 */
	private static function build_input_schema(): array {
		return self::get_product_update_input_schema();
	}
}
