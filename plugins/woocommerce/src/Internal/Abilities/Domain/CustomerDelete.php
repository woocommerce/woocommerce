<?php
/**
 * Customer delete ability class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Utilities\Users;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes the account of a registered customer for good, with the capability and role checks of
 * the customers REST API. The response leaves out the name and email of the deleted customer.
 */
class CustomerDelete extends ActionableAbility {

	use DomainAbilityHelpers;

	/**
	 * Ability name.
	 */
	public const ABILITY_NAME = 'woocommerce/customer-delete';

	/**
	 * Analytics customer ID from the input.
	 *
	 * @var int
	 */
	private int $customer_id = 0;

	/**
	 * Kept because the delete clears the ID of the customer object.
	 *
	 * @var int
	 */
	private int $user_id = 0;

	/**
	 * Counted before the delete, since the delete unlinks them.
	 *
	 * @var int
	 */
	private int $orders_unlinked = 0;

	/**
	 * Set in change(), so the validators see the object load() returned.
	 *
	 * @var \WC_Customer[]
	 */
	private array $deleting = array();

	/**
	 * The customer as it was before the delete, for the after-save callbacks and the rollback cache cleanup.
	 *
	 * @var \WC_Customer[]
	 */
	private array $deleted = array();

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Delete customer', 'woocommerce' ),
			'description'         => __(
				'Permanently delete the account of a registered customer. There is no trash and no undo. The customer\'s orders stay in the store as guest orders with their billing and shipping details, and the customer\'s saved payment methods, sessions and API keys are deleted. Only accounts with a customer role, by default customer or subscriber, can be deleted. Guests have no account to delete. The response counts the orders that became guest orders.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::get_entity_output_schema(
				'customer',
				array(
					'type'       => 'object',
					'properties' => array(
						'id'              => array( 'type' => 'integer' ),
						'user_id'         => array( 'type' => 'integer' ),
						'orders_unlinked' => array(
							'type'        => 'integer',
							'description' => __( 'Orders of the customer, trashed and draft orders included, that are now guest orders.', 'woocommerce' ),
						),
					),
				)
			),
			'permission_callback' => array( __CLASS__, 'can_delete_customer' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				// Not idempotent: the Abilities API run endpoint demands DELETE for destructive idempotent abilities.
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * An ID that is a guest or no customer passes for users who may delete users, so they get the specific error.
	 *
	 * @since 11.5.0
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_delete_customer( $input = array() ): bool {
		$customer_id = self::get_id_from_input( $input );
		if ( $customer_id <= 0 ) {
			return false;
		}

		$user_id = CustomerLookup::get_user_id( $customer_id );

		return (bool) ( is_int( $user_id ) ? wc_rest_check_user_permissions( 'delete', $user_id ) : wc_rest_check_user_permissions( 'delete' ) );
	}

	/**
	 * The resource the ability changes.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'customer';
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
	 * Load the customer and check it may be deleted.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Customer|\WP_Error
	 */
	protected function load( array $input ) {
		$this->customer_id     = $input['id'];
		$this->user_id         = 0;
		$this->orders_unlinked = 0;
		$this->deleting        = array();
		$this->deleted         = array();

		$unavailable = CustomerLookup::get_unavailable_error();
		if ( null !== $unavailable ) {
			return $unavailable;
		}

		$user_id = CustomerLookup::get_user_id( $input['id'] );
		if ( null === $user_id ) {
			return new \WP_Error(
				'woocommerce_ability_customer_guest',
				/* translators: %d: customer ID. */
				sprintf( __( 'Customer %d is a guest, with no account to delete. A guest\'s details are saved only on their orders.', 'woocommerce' ), $input['id'] ),
				array( 'status' => 409 )
			);
		}

		if ( false === $user_id || is_wp_error( Users::get_user_in_current_site( $user_id ) ) ) {
			return self::not_found( $input['id'] );
		}

		// The permission check may have passed for a guest whose row has since been linked to an account.
		if ( ! wc_rest_check_user_permissions( 'delete', $user_id ) ) {
			return new \WP_Error(
				'woocommerce_ability_customer_forbidden',
				__( 'You are not allowed to delete this customer.', 'woocommerce' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$customer = new \WC_Customer( $user_id );
		if ( 0 === $customer->get_id() ) {
			return self::not_found( $input['id'] );
		}

		/**
		 * This filter is documented in includes/rest-api/Controllers/Version1/class-wc-rest-customers-v1-controller.php.
		 *
		 * @since 9.5.2
		 */
		$allowed_roles = (array) apply_filters( 'woocommerce_rest_customer_allowed_roles', array( 'customer', 'subscriber' ) );
		// Every role, not only the first that get_role() returns, so a customer who is also an administrator is refused.
		$user          = get_userdata( $user_id );
		$refused_roles = array_diff( $user instanceof \WP_User ? $user->roles : array(), $allowed_roles );
		if ( $refused_roles ) {
			return new \WP_Error(
				'woocommerce_ability_customer_role_not_allowed',
				sprintf(
					/* translators: 1: customer ID, 2: comma-separated roles of the user, such as administrator, 3: comma-separated list of roles, such as customer, subscriber. */
					__( 'Customer %1$d has the %2$s role and was not deleted. Only accounts with these roles can be deleted: %3$s.', 'woocommerce' ),
					$input['id'],
					implode( ', ', $refused_roles ),
					implode( ', ', $allowed_roles )
				),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$this->user_id = $user_id;

		return $customer;
	}

	/**
	 * Count the orders the delete will unlink. Nothing changes in memory.
	 *
	 * @param \WC_Customer $subject Customer to delete.
	 * @param array        $input   Ability input.
	 * @return null
	 */
	protected function change( $subject, array $input ) {
		unset( $input );

		$orders                = wc_get_orders(
			array(
				'customer_id' => $subject->get_id(),
				'type'        => 'shop_order',
				'status'      => array_merge( array_keys( wc_get_order_statuses() ), array( OrderStatus::TRASH ) ),
				'limit'       => 1,
				'paginate'    => true,
				'return'      => 'ids',
			)
		);
		$this->orders_unlinked = is_object( $orders ) && isset( $orders->total ) ? (int) $orders->total : 0;
		$this->deleting        = array( $subject );

		return null;
	}

	/**
	 * The customer, for the validators.
	 *
	 * @return \WC_Customer[]
	 */
	protected function get_objects_to_delete(): array {
		return $this->deleting;
	}

	/**
	 * Delete the customer.
	 *
	 * @param \WC_Customer $subject Customer to delete.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		// wp_delete_user() is loaded only on admin screens.
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$this->deleted = array( clone $subject );
		$subject->delete();

		$user = get_userdata( $this->user_id );
		if ( $user instanceof \WP_User && ( ! is_multisite() || is_user_member_of_blog( $this->user_id ) ) ) {
			return new \WP_Error(
				'woocommerce_ability_customer_delete_failed',
				__( 'Failed to delete customer.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		return null;
	}

	/**
	 * The customer as it was before the delete, which clears the ID of the live object.
	 *
	 * @return \WC_Customer[]
	 */
	protected function get_deleted_objects(): array {
		return $this->deleted;
	}

	/**
	 * The ability output for the deleted customer.
	 *
	 * @param \WC_Customer $subject Deleted customer.
	 * @return array
	 */
	protected function prepare_response( $subject ) {
		unset( $subject );

		return array(
			'customer' => array(
				'id'              => $this->customer_id,
				'user_id'         => $this->user_id,
				'orders_unlinked' => $this->orders_unlinked,
			),
		);
	}

	/**
	 * The error for an ID that names no customer, or one whose user no longer loads on this site.
	 *
	 * @param int $customer_id Analytics customer ID.
	 * @return \WP_Error
	 */
	private static function not_found( int $customer_id ): \WP_Error {
		return new \WP_Error(
			'woocommerce_ability_customer_not_found',
			/* translators: %d: customer ID. */
			sprintf( __( 'Customer %d does not exist. Use the woocommerce/customers-query ability to find the customer ID.', 'woocommerce' ), $customer_id ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Get the ability input schema.
	 *
	 * @return array
	 */
	private static function build_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id' => array(
					'type'        => 'integer',
					'description' => __( 'Customer ID from the woocommerce/customers-query ability.', 'woocommerce' ),
					'minimum'     => 1,
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}
}
