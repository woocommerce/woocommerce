<?php
/**
 * Tax class delete ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\TaxClassAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes a tax class and its rates. Tax classes have no trash, so the delete is permanent.
 */
class TaxClassDelete extends ActionableAbility {

	use TaxClassAbilityTrait;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/tax-class-delete';

	/**
	 * The class as formatted before the delete.
	 *
	 * @var array
	 */
	private array $snapshot = array();

	/**
	 * The class the call will delete, for the validators.
	 *
	 * @var \stdClass[]
	 */
	private array $deleting = array();

	/**
	 * The class the call deleted, for the save callbacks.
	 *
	 * @var \stdClass[]
	 */
	private array $deleted = array();

	/**
	 * Number of rates deleted with the class.
	 *
	 * @var int
	 */
	private int $deleted_rates = 0;

	/**
	 * Number of products and variations that have the class.
	 *
	 * @var int
	 */
	private int $product_count = 0;

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Delete tax class', 'woocommerce' ),
			'description'         => __( 'Permanently delete a tax class and all its tax rates. Products that use it are then taxed at the standard rates.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'slug'           => array(
						'type'        => 'string',
						'description' => __( 'From tax-classes-query. The standard class cannot be deleted.', 'woocommerce' ),
						'minLength'   => 1,
					),
					'confirm_in_use' => array(
						'type'        => 'boolean',
						'description' => __( 'Set to true only after the merchant agreed to delete a class that products use.', 'woocommerce' ),
						'default'     => false,
					),
				),
				'required'             => array( 'slug' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'class'         => self::get_class_output_schema(),
					'deleted_rates' => array( 'type' => 'integer' ),
					'product_count' => array(
						'type'        => 'integer',
						'description' => __( 'Products and variations that used the class, without trashed ones.', 'woocommerce' ),
					),
				),
				'additionalProperties' => false,
			),
			'permission_callback' => array( __CLASS__, 'can_delete_tax_classes' ),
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
	 *
	 * @since 11.5.0
	 */
	public function get_resource(): string {
		return ExtensibleAbilitiesResource::TAX_CLASS;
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
	 * Find the stored class. The standard class has no row, so there is nothing to delete.
	 *
	 * @param array $input Ability input.
	 * @return \stdClass|\WP_Error
	 */
	protected function load( array $input ) {
		$this->snapshot      = array();
		$this->deleting      = array();
		$this->deleted       = array();
		$this->deleted_rates = 0;
		$this->product_count = 0;

		$slug   = \WC_Tax::resolve_tax_class( $input['slug'] );
		$stored = array_column( \WC_Tax::get_tax_rate_classes(), null, 'slug' )[ (string) $slug ] ?? null;
		if ( $stored instanceof \stdClass ) {
			return clone $stored;
		}

		if ( 'standard' === $slug ) {
			return new \WP_Error( 'woocommerce_tax_class_standard', __( 'The standard tax class cannot be deleted.', 'woocommerce' ), array( 'status' => 409 ) );
		}

		return new \WP_Error(
			'woocommerce_tax_class_not_found',
			/* translators: %s: tax class slug. */
			sprintf( __( 'There is no tax class %s.', 'woocommerce' ), $input['slug'] ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Refuse the class of the shipping tax setting, and a class that products use unless the call confirms it.
	 *
	 * @param \stdClass $subject Tax class to delete.
	 * @param array     $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		// The setting would keep the slug, and shipping would then be charged no tax.
		if ( get_option( 'woocommerce_shipping_tax_class' ) === $subject->slug ) {
			return new \WP_Error(
				'woocommerce_tax_class_used_for_shipping',
				/* translators: %s: tax class name. */
				sprintf( __( 'The tax class %s is set as the shipping tax class, so it cannot be deleted.', 'woocommerce' ), $subject->name ),
				array( 'status' => 409 )
			);
		}

		$product_count = self::count_products( $subject->slug );
		$rate_count    = self::count_rates( $subject->slug );
		if ( null === $product_count || null === $rate_count ) {
			return new \WP_Error( 'woocommerce_tax_class_usage_failed', __( 'The products and tax rates of the tax class could not be counted, so it was not deleted.', 'woocommerce' ), array( 'status' => 500 ) );
		}
		$this->product_count = $product_count;
		$this->deleted_rates = $rate_count;

		if ( $product_count > 0 && ! ( $input['confirm_in_use'] ?? false ) ) {
			return new \WP_Error(
				'woocommerce_tax_class_in_use',
				sprintf(
					/* translators: 1: tax class name, 2: number of products and variations, such as "3 products and variations", 3: number of tax rates, such as "2 tax rates". */
					__( 'The tax class %1$s is used by %2$s and has %3$s. Deleting it removes its rates, and the products are then taxed at the standard rates, with the variations that take the class from their product.', 'woocommerce' ),
					$subject->name,
					/* translators: %d: number of products and variations. */
					sprintf( _n( '%d product or variation', '%d products and variations', $product_count, 'woocommerce' ), $product_count ),
					/* translators: %d: number of tax rates. */
					sprintf( _n( '%d tax rate', '%d tax rates', $rate_count, 'woocommerce' ), $rate_count )
				) . ' ' . __( 'Tell the merchant what it affects and ask them to agree, then send the call again with confirm_in_use set to true.', 'woocommerce' ),
				array(
					'status'        => 409,
					'product_count' => $product_count,
					'rate_count'    => $rate_count,
				)
			);
		}

		$snapshot = self::format_class( $subject );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		$this->snapshot = $snapshot;
		$this->deleting = array( $subject );

		return null;
	}

	/**
	 * Delete the class with its rates, and fail when either is still there afterwards.
	 *
	 * @param \stdClass $subject Tax class to delete.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$this->deleted = array( clone $subject );

		// By ID, since WC_Tax compares slugs loosely and would delete the rates of the class 07 for 7.
		$deleted = \WC_Tax::delete_tax_class_by( 'id', $subject->tax_rate_class_id );
		if ( true !== $deleted || 0 !== self::count_rates( $subject->slug ) ) {
			return new \WP_Error( 'woocommerce_tax_class_delete_failed', __( 'The tax class could not be deleted.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		// Saved cart shipping rates carry their taxes.
		\WC_Cache_Helper::get_transient_version( 'shipping', true );

		return null;
	}

	/**
	 * The class, for the validators.
	 *
	 * @return \stdClass[]
	 */
	protected function get_objects_to_delete(): array {
		return $this->deleting;
	}

	/**
	 * The class as it was before the delete.
	 *
	 * @return \stdClass[]
	 */
	protected function get_deleted_objects(): array {
		return $this->deleted;
	}

	/**
	 * Return the class as it was before the delete, and what the delete affected.
	 *
	 * @param \stdClass $subject Deleted tax class.
	 * @return array
	 */
	protected function prepare_response( $subject ): array {
		unset( $subject );

		return array(
			'class'         => $this->snapshot,
			'deleted_rates' => $this->deleted_rates,
			'product_count' => $this->product_count,
		);
	}

	/**
	 * Count the tax rates of a class.
	 *
	 * @param string $slug Tax class slug.
	 * @return int|null Null when the query failed.
	 */
	private static function count_rates( string $slug ): ?int {
		global $wpdb;

		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_class = %s", $slug ) );

		return null === $count ? null : (int) $count;
	}

	/**
	 * Count the products and variations that have a class. A delete leaves their stored slug as it is.
	 *
	 * @param string $slug Tax class slug.
	 * @return int|null Null when the query failed.
	 */
	private static function count_products( string $slug ): ?int {
		global $wpdb;

		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT posts.ID ) FROM {$wpdb->postmeta} meta
				INNER JOIN {$wpdb->posts} posts ON posts.ID = meta.post_id
				WHERE meta.meta_key = '_tax_class' AND meta.meta_value = %s
				AND posts.post_type IN ( 'product', 'product_variation' ) AND posts.post_status NOT IN ( 'trash', 'auto-draft' )",
				$slug
			)
		);

		return null === $count ? null : (int) $count;
	}

	/**
	 * Check tax settings delete access, as the REST tax classes endpoint does.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_delete_tax_classes(): bool {
		return (bool) wc_rest_check_manager_permissions( 'settings', 'delete' );
	}
}
