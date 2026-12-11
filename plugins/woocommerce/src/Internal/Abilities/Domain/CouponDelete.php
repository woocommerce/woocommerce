<?php
/**
 * Coupon delete ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\CouponAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;

defined( 'ABSPATH' ) || exit;

/**
 * Moves a coupon to the trash by default; a forced delete cannot be undone.
 */
class CouponDelete extends ActionableAbility {

	use CouponAbilityTrait;
	use DomainAbilityHelpers;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/coupon-delete';

	/**
	 * The result status of a forced delete, which leaves nothing to restore.
	 */
	private const STATUS_DELETED = 'deleted';

	/**
	 * Kept because a forced delete clears the object's ID.
	 *
	 * @var int
	 */
	private int $coupon_id = 0;

	/**
	 * Whether the call deletes for good instead of trashing.
	 *
	 * @var bool
	 */
	private bool $force = false;

	/**
	 * The coupon the call will delete or trash, for the validators.
	 *
	 * @var \WC_Coupon[]
	 */
	private array $deleting = array();

	/**
	 * A copy of the coupon taken before a forced delete.
	 *
	 * @var \WC_Coupon[]
	 */
	private array $deleted = array();

	/**
	 * A copy of the coupon the call moved to the trash.
	 *
	 * @var \WC_Coupon[]
	 */
	private array $trashed = array();

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Delete coupon', 'woocommerce' ),
			'description'         => __(
				'Move a coupon to the trash, or delete it permanently. Orders that already used the coupon keep their discount.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::build_output_schema(),
			'permission_callback' => array( __CLASS__, 'can_delete_coupon' ),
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
	 * The resource the ability changes.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'coupon';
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
	 * Load the coupon and check that it can be trashed when the call does not force a delete.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Coupon|\WP_Error
	 */
	protected function load( array $input ) {
		$this->coupon_id = 0;
		$this->force     = $input['force'] ?? false;
		$this->deleting  = array();
		$this->deleted   = array();
		$this->trashed   = array();

		$coupon = self::get_coupon_from_input( $input );
		if ( is_wp_error( $coupon ) ) {
			return $coupon;
		}

		// The permission check may have passed for a missing ID that has since become a coupon.
		if ( ! wc_rest_check_post_permissions( 'shop_coupon', 'delete', $coupon->get_id() ) ) {
			return new \WP_Error(
				'woocommerce_ability_coupon_forbidden',
				__( 'You are not allowed to delete this coupon.', 'woocommerce' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		/**
		 * Filter whether a coupon supports trashing in WooCommerce domain abilities.
		 *
		 * @param bool       $supports_trash Whether the coupon supports trashing.
		 * @param \WC_Coupon $coupon         The coupon being considered for trashing.
		 *
		 * @since 11.5.0
		 */
		$supports_trash = apply_filters( 'woocommerce_coupon_object_trashable', EMPTY_TRASH_DAYS > 0, $coupon );

		if ( ! $this->force && ! $supports_trash ) {
			return new \WP_Error(
				'woocommerce_ability_coupon_trash_not_supported',
				__( 'Trash is disabled on this site. Pass force: true to permanently delete.', 'woocommerce' ),
				array( 'status' => 501 )
			);
		}

		if ( ! $this->force && 'trash' === $coupon->get_status( 'edit' ) ) {
			return new \WP_Error(
				'woocommerce_ability_coupon_already_trashed',
				/* translators: %d: coupon ID. */
				sprintf( __( 'Coupon %d is already in the trash. Pass force: true to delete it permanently.', 'woocommerce' ), $coupon->get_id() ),
				array( 'status' => 409 )
			);
		}

		$this->coupon_id = $coupon->get_id();

		return $coupon;
	}

	/**
	 * Nothing changes in memory.
	 *
	 * @param \WC_Coupon $subject Coupon to delete.
	 * @param array      $input   Ability input.
	 * @return null
	 */
	protected function change( $subject, array $input ) {
		unset( $input );

		$this->deleting = array( $subject );

		return null;
	}

	/**
	 * Delete or trash the coupon, then confirm the post is gone or in the trash.
	 *
	 * @param \WC_Coupon $subject Coupon to delete.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$coupon_id = $this->coupon_id;

		if ( $this->force ) {
			$this->deleted = array( clone $subject );
		} else {
			$this->trashed = array( clone $subject );
		}

		$deleted = $subject->delete( $this->force );

		if (
			! $deleted
			|| ( $this->force && null !== get_post( $coupon_id ) )
			|| ( ! $this->force && 'trash' !== get_post_status( $coupon_id ) )
		) {
			return new \WP_Error(
				'woocommerce_ability_coupon_delete_failed',
				__( 'Failed to delete coupon.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		return null;
	}

	/**
	 * The coupon, for the validators.
	 *
	 * @return \WC_Coupon[]
	 */
	protected function get_objects_to_delete(): array {
		return $this->deleting;
	}

	/**
	 * The coupon as it was before a forced delete, which clears the ID of the live object.
	 *
	 * @return \WC_Coupon[]
	 */
	protected function get_deleted_objects(): array {
		return $this->deleted;
	}

	/**
	 * The coupon, when the call trashed it.
	 *
	 * @return \WC_Coupon[]
	 */
	protected function get_trashed_objects(): array {
		return $this->trashed;
	}

	/**
	 * The response of a delete.
	 *
	 * @param \WC_Coupon $subject Deleted coupon.
	 * @return array
	 */
	protected function prepare_response( $subject ): array {
		unset( $subject );

		return array(
			'id'     => $this->coupon_id,
			'status' => $this->force ? self::STATUS_DELETED : 'trash',
		);
	}

	/**
	 * Check coupon delete access. An ID that is not a coupon passes for users
	 * who could delete any coupon, so they get the not-found error instead of
	 * a permission error.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_delete_coupon( $input = array() ): bool {
		$coupon_id = self::get_id_from_input( $input );

		if ( $coupon_id <= 0 ) {
			return false;
		}

		if ( 'shop_coupon' === get_post_type( $coupon_id ) ) {
			return (bool) wc_rest_check_post_permissions( 'shop_coupon', 'delete', $coupon_id );
		}

		$type_object = get_post_type_object( 'shop_coupon' );
		$permission  = $type_object instanceof \WP_Post_Type && current_user_can( $type_object->cap->delete_others_posts );

		/**
		 * Filter a REST API permission check, as wc_rest_check_post_permissions() does.
		 *
		 * @since 2.6.0
		 *
		 * @param bool   $permission Whether the current user has the permission.
		 * @param string $context    Permission context.
		 * @param int    $object_id  Object ID, 0 for no object.
		 * @param string $post_type  Post type.
		 */
		return (bool) apply_filters( 'woocommerce_rest_check_permissions', $permission, 'delete', 0, 'shop_coupon' );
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
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'ID of the coupon.', 'woocommerce' ),
				),
				'force' => array(
					'type'        => 'boolean',
					'description' => __(
						'Permanently delete the coupon. Defaults to false, which moves the coupon to trash.',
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
					'description' => __( 'ID of the coupon.', 'woocommerce' ),
				),
				'status' => array(
					'type'        => 'string',
					'enum'        => array( 'trash', self::STATUS_DELETED ),
					'description' => __( 'What happened to the coupon. "trash": the coupon was moved to the trash, and can be restored. "deleted": the coupon was permanently deleted, and cannot be restored.', 'woocommerce' ),
				),
			),
			'additionalProperties' => false,
		);
	}
}
