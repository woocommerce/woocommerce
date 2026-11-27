<?php
/**
 * Coupon update ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ActionableAbility;
use Automattic\WooCommerce\Abilities\WCDataSaveTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\CouponAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the WooCommerce coupon update ability.
 */
class CouponUpdate extends ActionableAbility {

	use WCDataSaveTrait;
	use CouponAbilityTrait;
	use DomainAbilityHelpers;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/coupon-update';

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.4.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Update coupon', 'woocommerce' ),
			'description'         => __(
				'Update an existing coupon, such as its amount, expiry date or usage limits.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::get_entity_output_schema( 'coupon', self::get_coupon_output_schema() ),
			'permission_callback' => array( __CLASS__, 'can_update_coupon' ),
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
	 * Resource being changed.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'coupon';
	}

	/**
	 * Load the coupon without saving.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Coupon|\WP_Error
	 */
	protected function load( array $input ) {
		$coupon = self::get_coupon_from_input( $input );
		if ( is_wp_error( $coupon ) ) {
			return $coupon;
		}

		// The permission check may have passed for a missing ID that has since become a coupon.
		if ( ! wc_rest_check_post_permissions( 'shop_coupon', 'edit', $coupon->get_id() ) ) {
			return new \WP_Error(
				'woocommerce_ability_coupon_forbidden',
				__( 'You are not allowed to edit this coupon.', 'woocommerce' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		if ( array_diff( array_keys( $input ), array( 'id', 'extensions' ) ) ) {
			return $coupon;
		}

		foreach ( $input['extensions'] ?? array() as $fields ) {
			if ( (array) $fields ) {
				return $coupon;
			}
		}

		return new \WP_Error(
			'woocommerce_ability_coupon_no_fields',
			__( 'No change was sent. Send at least one coupon field to change, in addition to the id.', 'woocommerce' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Change coupon fields in memory.
	 *
	 * @param \WC_Coupon $subject Coupon.
	 * @param array      $input Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		$previous_status = $subject->get_status();
		if ( isset( $input['status'] ) ) {
			if ( 'publish' === $input['status'] && $subject->get_date_created() && $subject->get_date_created()->getTimestamp() > time() ) {
				$subject->set_date_created( time() );
			}
			$subject->set_status( $input['status'] );
		}
		$result = self::set_coupon_props_from_input( $subject, $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$status = $subject->get_status();
		// WordPress can publish a scheduled coupon when post fields are saved near or after its publication time.
		if (
			'future' === $status
			&& $subject->get_date_created()
			&& $subject->get_date_created()->getTimestamp() < time() + MINUTE_IN_SECONDS
			&& array_intersect( array( 'code', 'description', 'date_created', 'date_modified', 'status' ), array_keys( $subject->get_changes() ) )
		) {
			$status = 'publish';
		}
		if ( $status !== $previous_status && in_array( $status, array( 'publish', 'future', 'private' ), true ) && ! wc_rest_check_post_permissions( 'shop_coupon', 'create' ) ) {
			return new \WP_Error( 'woocommerce_ability_coupon_publish_forbidden', __( 'You are not allowed to publish coupons.', 'woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return null;
	}

	/**
	 * Return saved coupon fields.
	 *
	 * @param \WC_Coupon $subject Coupon.
	 * @return array
	 */
	protected function prepare_response( $subject ): array {
		// Reload because saving can retain removed array entries in the in-memory object.
		return array( 'coupon' => self::format_coupon_for_response( new \WC_Coupon( $subject ) ) );
	}

	/**
	 * Check coupon update access. An ID that is not a coupon passes for users
	 * who could edit any coupon and read private ones, so they get the
	 * not-found error instead of a permission error.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 *
	 * @since 11.4.0
	 */
	public static function can_update_coupon( $input = array() ): bool {
		$coupon_id = self::get_id_from_input( $input );

		if ( $coupon_id <= 0 ) {
			return false;
		}

		if ( 'shop_coupon' === get_post_type( $coupon_id ) ) {
			return (bool) wc_rest_check_post_permissions( 'shop_coupon', 'edit', $coupon_id );
		}

		return wc_rest_check_post_permissions( 'shop_coupon', 'read' ) && wc_rest_check_post_permissions( 'shop_coupon', 'batch' );
	}

	/**
	 * Get the ability input schema.
	 *
	 * @return array
	 */
	private static function build_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array_merge(
				array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				self::get_coupon_writable_properties_schema()
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}
}
