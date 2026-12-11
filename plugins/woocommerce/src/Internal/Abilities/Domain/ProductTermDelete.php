<?php
/**
 * Product term delete ability definition.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductTermAbilityTrait;
use Automattic\WooCommerce\Internal\AssignDefaultCategory;

defined( 'ABSPATH' ) || exit;

/**
 * Terms have no trash, so the delete is permanent. It runs on the write pipeline of ActionableAbility, so
 * product_term validators can refuse it and a failure rolls it back.
 */
class ProductTermDelete extends ActionableAbility {

	use ProductTermAbilityTrait;
	use DomainAbilityHelpers;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/product-term-delete';

	/**
	 * The term as it was before the delete, which also removes its meta.
	 *
	 * @var array
	 */
	private array $snapshot = array();

	/**
	 * The term the call will delete, for the validators.
	 *
	 * @var \WP_Term[]
	 */
	private array $deleting = array();

	/**
	 * The term the call deleted, for the save callbacks.
	 *
	 * @var \WP_Term[]
	 */
	private array $deleted = array();

	/**
	 * Get the ability registration arguments.
	 *
	 * @since 11.5.0
	 * @return array
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Delete product term', 'woocommerce' ),
			'description'         => __( 'Permanently delete a product category, tag, brand or global attribute term. Before calling, name the term and its product count to the merchant. Products lose the term, and products left without a category get the default one; child terms move up to the deleted term\'s parent. Returns the deleted term. product-term-create can add it back, but not its product assignments. The default category cannot be deleted.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::get_entity_output_schema( 'term', self::get_written_term_output_schema() ),
			'permission_callback' => array( __CLASS__, 'can_delete_term' ),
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
	 * Resource being changed.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'product_term';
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
	 * Check product term delete access.
	 *
	 * @since 11.5.0
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_delete_term( $input = array() ): bool {
		return self::can_manage_product_terms( $input['taxonomy'], 'delete', $input['id'] );
	}

	/**
	 * Load the term to delete.
	 *
	 * @param array $input Ability input.
	 * @return \WP_Term|\WP_Error
	 */
	protected function load( array $input ) {
		$this->snapshot = array();
		$this->deleting = array();
		$this->deleted  = array();
		$taxonomy       = $input['taxonomy'];
		if ( ! self::is_writable_product_taxonomy( $taxonomy ) ) {
			return self::get_unknown_taxonomy_error( $taxonomy );
		}

		$term = get_term( $input['id'], $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return new \WP_Error(
				'woocommerce_ability_product_term_not_found',
				/* translators: 1: term ID, 2: taxonomy name. */
				sprintf( __( 'There is no term %1$d in "%2$s".', 'woocommerce' ), $input['id'], $taxonomy ),
				array( 'status' => 404 )
			);
		}
		return $term;
	}

	/**
	 * Refuse the default category, and keep the term's fields for the response.
	 *
	 * @param \WP_Term $subject Term to delete.
	 * @param array    $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		unset( $input );

		if ( 'product_cat' === $subject->taxonomy && absint( get_option( 'default_product_cat', 0 ) ) === $subject->term_id ) {
			return new \WP_Error(
				'woocommerce_ability_product_term_default_category',
				__( 'The default product category cannot be deleted.', 'woocommerce' ),
				array( 'status' => 409 )
			);
		}

		$snapshot = self::format_term( $subject );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		$this->snapshot = $snapshot;
		$this->deleting = array( $subject );
		return null;
	}

	/**
	 * Delete the term, then give products left without a category the default one, as the REST route does.
	 *
	 * @param \WP_Term $subject Term to delete.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$this->deleted = array( clone $subject );

		$result = wp_delete_term( $subject->term_id, $subject->taxonomy );
		if ( true !== $result || term_exists( $subject->term_id, $subject->taxonomy ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_term_delete_failed',
				is_wp_error( $result ) ? $result->get_error_message() : __( 'The term could not be deleted.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		if ( 'product_cat' === $subject->taxonomy ) {
			wc_get_container()->get( AssignDefaultCategory::class )->schedule_action();
		}
		return null;
	}

	/**
	 * The term, for the validators.
	 *
	 * @return \WP_Term[]
	 */
	protected function get_objects_to_delete(): array {
		return $this->deleting;
	}

	/**
	 * The term as it was before the delete.
	 *
	 * @return \WP_Term[]
	 */
	protected function get_deleted_objects(): array {
		return $this->deleted;
	}

	/**
	 * Return the term as it was before the delete.
	 *
	 * @param \WP_Term $subject Deleted term.
	 * @return array
	 */
	protected function prepare_response( $subject ): array {
		unset( $subject );

		return array( 'term' => $this->snapshot );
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
				'taxonomy' => self::get_taxonomy_input_schema( __( 'Product taxonomy of the term: product_cat, product_tag, product_brand, or the slug of a global attribute.', 'woocommerce' ) ),
				'id'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'required'             => array( 'taxonomy', 'id' ),
			'additionalProperties' => false,
		);
	}
}
