<?php
/**
 * Product delete ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the WooCommerce product delete ability.
 *
 * The delete runs on the write pipeline of ActionableAbility, so the
 * validators of the product resource can refuse it, the after-save callbacks see the deleted
 * objects, and a failure rolls everything back. A deleted variable product
 * deletes its variations, and a deleted variation syncs its parent.
 */
class ProductDelete extends ActionableAbility {

	use DomainAbilityHelpers;
	use ProductAbilityTrait;

	/**
	 * Ability name.
	 */
	public const ABILITY_NAME = 'woocommerce/product-delete';

	/**
	 * The result status of a forced delete, which leaves nothing to restore.
	 */
	private const STATUS_DELETED = 'deleted';

	/**
	 * ID of the product the call deletes, kept because a forced delete clears the object's ID.
	 *
	 * @var int
	 */
	private int $product_id = 0;

	/**
	 * Whether the call deletes for good instead of trashing.
	 *
	 * @var bool
	 */
	private bool $force = false;

	/**
	 * The parent of a deleted variation, synced after the delete.
	 *
	 * @var \WC_Product_Variable|null
	 */
	private ?\WC_Product_Variable $parent = null;

	/**
	 * The product and, for a variable product, its variations, which the call will delete or trash.
	 *
	 * @var \WC_Product[]
	 */
	private array $deleting = array();

	/**
	 * The objects the call deleted for good.
	 *
	 * @var \WC_Product[]
	 */
	private array $deleted = array();

	/**
	 * The objects the call moved to the trash.
	 *
	 * @var \WC_Product[]
	 */
	private array $trashed = array();

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 10.9.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Delete product', 'woocommerce' ),
			'description'         => __(
				'Move a product to the trash, or delete it permanently.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::build_output_schema(),
			'permission_callback' => array( __CLASS__, 'can_delete_product' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * The resource the ability changes.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'product';
	}

	/**
	 * A delete writes no extension fields.
	 *
	 * @return bool
	 */
	protected function writes_extension_fields(): bool {
		return false;
	}

	/**
	 * Load the product and check that it can be trashed when the call does not force a delete.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Product|\WP_Error
	 */
	protected function load( array $input ) {
		$this->product_id = 0;
		$this->force      = $input['force'] ?? false;
		$this->parent     = null;
		$this->deleting   = array();
		$this->deleted    = array();
		$this->trashed    = array();

		$product = self::get_product_from_input( $input );

		if ( is_wp_error( $product ) ) {
			return $product;
		}

		$error = self::recheck_product_permission( $product, 'delete' );
		if ( $error ) {
			return $error;
		}

		/**
		 * Filter whether a product supports trashing in WooCommerce domain abilities.
		 *
		 * @param bool        $supports_trash Whether the product supports trashing.
		 * @param \WC_Product $product        The product being considered for trashing.
		 *
		 * @since 10.9.0
		 */
		$supports_trash = apply_filters( 'woocommerce_product_object_trashable', EMPTY_TRASH_DAYS > 0, $product );

		if ( ! $this->force && ! $supports_trash ) {
			return new \WP_Error(
				'woocommerce_ability_product_trash_not_supported',
				__( 'Trash is disabled on this site. Pass force: true to permanently delete.', 'woocommerce' ),
				array( 'status' => 501 )
			);
		}

		if ( ! $this->force && ProductStatus::TRASH === $product->get_status( 'edit' ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_already_trashed',
				/* translators: %d: product ID. */
				sprintf( __( 'Product %d is already in the trash. Pass force: true to delete it permanently.', 'woocommerce' ), $product->get_id() ),
				array( 'status' => 409 )
			);
		}

		$this->product_id = $product->get_id();

		return $product;
	}

	/**
	 * Nothing changes in memory. The parent of a variation is a secondary
	 * object, because the delete syncs and saves it.
	 *
	 * @param \WC_Product $subject Product to delete.
	 * @param array       $input   Ability input.
	 * @return null|array<int, array{0: \WC_Product_Variable, 1: array}>
	 */
	protected function change( $subject, array $input ) {
		unset( $input );

		$this->deleting = array_merge( array( $subject ), $subject instanceof \WC_Product_Variable ? self::get_variations_to_delete( $subject ) : array() );

		$this->parent = self::get_variable_parent( $subject );

		return null === $this->parent ? null : array( array( $this->parent, array() ) );
	}

	/**
	 * Delete or trash the product, with the variations of a variable product,
	 * then sync the parent of a deleted variation.
	 *
	 * @param \WC_Product $subject Product to delete.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$force      = $this->force;
		$product_id = $this->product_id;

		$removed = array_map( static fn( \WC_Product $product ) => clone $product, $this->deleting );
		if ( $force ) {
			$this->deleted = $removed;
		} else {
			$this->trashed = $removed;
		}

		$deleted = $subject->delete( $force );

		if (
			! $deleted
			|| ( $force && null !== get_post( $product_id ) )
			|| ( ! $force && 'trash' !== get_post_status( $product_id ) )
		) {
			return new \WP_Error(
				'woocommerce_ability_product_delete_failed',
				__( 'Failed to delete product.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		if ( null !== $this->parent ) {
			self::sync_variable_parent( $this->parent );
		}

		return null;
	}

	/**
	 * Every variation of a variable product, in any status.
	 *
	 * @param \WC_Product_Variable $subject Variable product.
	 * @return \WC_Product_Variation[]
	 */
	private static function get_variations_to_delete( \WC_Product_Variable $subject ): array {
		$variation_ids = get_posts(
			array(
				'post_parent' => $subject->get_id(),
				'post_type'   => 'product_variation',
				'post_status' => array( 'any', 'trash', 'auto-draft' ),
				'fields'      => 'ids',
				'numberposts' => -1, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- Every variation of one product.
			)
		);

		_prime_post_caches( $variation_ids );

		/** @var \WC_Product_Variation[] $variations */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
		$variations = array_map( 'wc_get_product', $variation_ids );

		return $variations;
	}

	/**
	 * The product and, for a variable product, its variations, for the validators.
	 *
	 * @return \WC_Product[]
	 */
	protected function get_objects_to_delete(): array {
		return $this->deleting;
	}

	/**
	 * The product and, for a variable product, its variations, as they were
	 * before a forced delete, which clears the ID of the live object.
	 *
	 * @return \WC_Product[]
	 */
	protected function get_deleted_objects(): array {
		return $this->deleted;
	}

	/**
	 * The product and, for a variable product, its variations, when the call trashed them.
	 *
	 * @return \WC_Product[]
	 */
	protected function get_trashed_objects(): array {
		return $this->trashed;
	}

	/**
	 * The response of a delete.
	 *
	 * @param \WC_Product $subject Deleted product.
	 * @return array
	 */
	protected function prepare_response( $subject ): array {
		unset( $subject );

		return array(
			'id'     => $this->product_id,
			'status' => $this->force ? self::STATUS_DELETED : ProductStatus::TRASH,
		);
	}

	/**
	 * Check whether the current user can delete the product.
	 *
	 * @param array $input Ability input.
	 * @return bool
	 */
	public static function can_delete_product( $input = array() ): bool {
		return self::check_product_permission( self::get_id_from_input( $input ), 'delete' );
	}

	/**
	 * Get the input schema.
	 *
	 * @return array
	 */
	private static function build_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'force' => array(
					'type'        => 'boolean',
					'description' => __(
						'Permanently delete the product. Defaults to false, which moves the product to trash.',
						'woocommerce'
					),
					'default'     => false,
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Get the output schema.
	 *
	 * @return array
	 */
	private static function build_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'     => array(
					'type'        => 'integer',
					'description' => __( 'ID of the product.', 'woocommerce' ),
				),
				'status' => array(
					'type'        => 'string',
					'enum'        => array( ProductStatus::TRASH, self::STATUS_DELETED ),
					'description' => __( 'What happened to the product. "trash": the product was moved to the trash, and can be restored. "deleted": the product was permanently deleted, and cannot be restored.', 'woocommerce' ),
				),
			),
			'additionalProperties' => false,
		);
	}
}
