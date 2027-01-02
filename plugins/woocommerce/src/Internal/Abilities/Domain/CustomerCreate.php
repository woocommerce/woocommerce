<?php
/**
 * Customer create ability class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\AddressInputTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Email\HeldEmails;
use Automattic\WooCommerce\Internal\Utilities\DatabaseTransaction;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a customer account with a generated password, which never appears in the response. The customer sets
 * their own through the link in the "New account" email.
 */
class CustomerCreate extends ActionableAbility {

	use AddressInputTrait;
	use DomainAbilityHelpers;

	/**
	 * Ability name.
	 */
	public const ABILITY_NAME = 'woocommerce/customer-create';

	/**
	 * Address field limits below the general one. Analytics drops a customer whose postcode, city, state or phone is
	 * longer than its column, and the other customer abilities then cannot find that customer.
	 */
	private const ADDRESS_MAX_LENGTHS = array(
		'postcode' => 20,
		'city'     => 100,
		'state'    => 100,
		'phone'    => 100,
		'email'    => 100,
	);

	/**
	 * True while the current call holds its emails in a HeldEmails frame that is still open.
	 *
	 * @var bool
	 */
	private bool $holding_emails = false;

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Create customer', 'woocommerce' ),
			'description'         => __(
				'Create a customer account. The store emails the customer a link to set a password, unless its "New account" email is turned off, so confirm the email address with the merchant first. Earlier guest orders with the same email are linked once the customer confirms the email, for example by setting a password through that link.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::get_entity_output_schema(
				'customer',
				array(
					'type'       => 'object',
					'properties' => array(
						'id'      => array(
							'type'        => 'integer',
							'description' => __( 'ID for the other customer abilities. Missing when Analytics does not record the customer.', 'woocommerce' ),
						),
						'user_id' => array( 'type' => 'integer' ),
					),
				)
			),
			'permission_callback' => array( __CLASS__, 'can_create_customer' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				// Idempotent: a repeated call is refused, because the email then has an account.
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * Check customer create access, with the same capability as the customers REST API.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_create_customer(): bool {
		return (bool) wc_rest_check_user_permissions( 'create' );
	}

	/**
	 * Resource that the ability changes.
	 *
	 * @return ExtensibleAbilitiesResource::*
	 */
	public function get_resource(): string {
		return ExtensibleAbilitiesResource::CUSTOMER;
	}

	/**
	 * Create the customer and hold the "New account" email until the account is final, so a rollback drops it.
	 * Without a transaction nothing rolls back, so the email goes out at once.
	 *
	 * @param mixed $input Ability input.
	 * @return mixed The ability output, or a WP_Error.
	 */
	public function execute_change( $input = null ) {
		if ( ! DatabaseTransaction::is_enabled() ) {
			return parent::execute_change( $input );
		}

		$outer_holding_emails = $this->holding_emails;
		wc_get_container()->get( HeldEmails::class )->start();
		$this->holding_emails = true;
		try {
			return parent::execute_change( $input );
		} finally {
			$this->drop_unreleased_emails();
			$this->holding_emails = $outer_holding_emails;
		}
	}

	/**
	 * Drop the held emails when the call ended before the account was final.
	 */
	private function drop_unreleased_emails(): void {
		if ( $this->holding_emails ) {
			wc_get_container()->get( HeldEmails::class )->drop();
		}
	}

	/**
	 * Send the held emails.
	 */
	protected function after_commit(): void {
		if ( $this->holding_emails ) {
			$this->holding_emails = false;
			wc_get_container()->get( HeldEmails::class )->release();
		}
	}

	/**
	 * Start a new customer. Analytics gives it the ID that the other customer abilities need.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Customer|\WP_Error
	 */
	protected function load( array $input ) {
		return CustomerLookup::get_unavailable_error() ?? new \WC_Customer();
	}

	/**
	 * Fill the customer in memory. A registered email and every refused address field come back in one error.
	 *
	 * @param \WC_Customer $subject Customer.
	 * @param array        $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		$refused = new \WP_Error();
		if ( email_exists( $input['email'] ) ) {
			$refused->merge_from( self::email_exists_error() );
		}
		$subject->set_email( $input['email'] );

		foreach ( array( 'first_name', 'last_name' ) as $field ) {
			if ( isset( $input[ $field ] ) ) {
				$subject->{"set_{$field}"}( sanitize_text_field( $input[ $field ] ) );
			}
		}

		foreach ( array( 'billing', 'shipping' ) as $address_type ) {
			$error = isset( $input[ $address_type ] ) ? self::set_address( $subject, 'customer', $address_type, $input[ $address_type ] ) : null;
			if ( is_wp_error( $error ) ) {
				$refused->merge_from( $error );
			}
		}

		return $refused->has_errors() ? $refused : null;
	}

	/**
	 * Create the account. A refusal by WordPress or by a registration hook of an extension reaches the client.
	 *
	 * @param \WC_Customer $subject Customer.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$emails   = array();
		$remember = static function ( $data ) use ( &$emails ) {
			if ( is_array( $data ) ) {
				$emails[] = $data['user_email'] ?? '';
			}
			return $data;
		};
		add_filter( 'wp_pre_insert_user_data', $remember, PHP_INT_MAX );
		try {
			$subject->save();
		} catch ( \WC_Data_Exception $e ) {
			return self::registration_error( $e );
		} catch ( \Exception $e ) {
			wc_get_logger()->error(
				sprintf( 'Ability "%s" failed to save: %s', $this->get_name(), $e->getMessage() ),
				array( 'source' => 'woocommerce-abilities' )
			);
			return self::save_failed();
		} finally {
			remove_filter( 'wp_pre_insert_user_data', $remember, PHP_INT_MAX );
			if ( $subject->get_id() <= 0 ) {
				self::forget_cached_users( $emails );
			}
		}

		return $subject->get_id() > 0 ? null : self::save_failed();
	}

	/**
	 * The error for a refused registration. The email can get an account between the check in change() and the save.
	 *
	 * @param \WC_Data_Exception $exception Refusal.
	 * @return \WP_Error
	 */
	private static function registration_error( \WC_Data_Exception $exception ): \WP_Error {
		if ( in_array( $exception->getErrorCode(), array( 'registration-error-email-exists', 'existing_user_email' ), true ) ) {
			return self::email_exists_error();
		}

		return new \WP_Error( 'woocommerce_customer_registration_refused', wp_strip_all_tags( $exception->getMessage() ), array( 'status' => 400 ) );
	}

	/**
	 * Drop the cached users of a failed registration. The customer has no ID until its registration hooks have run, so
	 * the rollback cannot find that user, and a persistent cache would keep its email registered.
	 *
	 * @param string[] $emails Emails as WordPress stored them, because an extension can change the one of the customer.
	 */
	private static function forget_cached_users( array $emails ): void {
		foreach ( $emails as $email ) {
			$user_id = email_exists( $email );
			if ( $user_id ) {
				clean_user_cache( $user_id );
			}
		}
	}

	/**
	 * The IDs of the new customer.
	 *
	 * @param \WC_Customer $subject Saved customer.
	 * @return array
	 */
	protected function prepare_response( $subject ) {
		$customer    = array( 'user_id' => $subject->get_id() );
		$customer_id = CustomerLookup::get_customer_id_by_user_id( $subject->get_id() );
		if ( $customer_id ) {
			$customer['id'] = $customer_id;
		}

		return array( 'customer' => $customer );
	}

	/**
	 * The error for an email that already has an account, which may belong to a user who is no customer.
	 *
	 * @return \WP_Error
	 */
	private static function email_exists_error(): \WP_Error {
		return new \WP_Error(
			'woocommerce_customer_email_exists',
			__( 'An account with this email already exists, so no customer was created. Search for the email with the woocommerce/customers-query ability, with search_by set to email and type set to registered, and offer the existing customer. An empty result means that the account is not a customer, or that Analytics has not recorded it yet.', 'woocommerce' ),
			array( 'status' => 409 )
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
				'email'      => array(
					'type'        => 'string',
					'format'      => 'email',
					'description' => __( 'Email the customer logs in with. Up to 100 characters.', 'woocommerce' ),
					'maxLength'   => 100,
				),
				'first_name' => array(
					'type'        => 'string',
					'description' => __( 'Up to 200 characters.', 'woocommerce' ),
					'maxLength'   => 200,
				),
				'last_name'  => array(
					'type'        => 'string',
					'description' => __( 'Up to 200 characters.', 'woocommerce' ),
					'maxLength'   => 200,
				),
				'billing'    => self::build_address_schema( array_merge( self::get_address_fields(), array( 'email' ) ) ),
				'shipping'   => self::build_address_schema( self::get_address_fields() ),
			),
			'required'             => array( 'email' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Add length limits to the shared address schema, which has none.
	 *
	 * @param array<int, string> $fields Address fields.
	 * @return array
	 */
	private static function build_address_schema( array $fields ): array {
		$schema                = self::get_address_input_schema( $fields );
		$schema['description'] = __( 'Countries use ISO 3166-1 alpha-2 codes, and states use WooCommerce state codes. Up to 20 characters for the postcode, 100 for city, state, phone and email, and 200 for the other fields.', 'woocommerce' );
		foreach ( $fields as $field ) {
			$schema['properties'][ $field ]['maxLength'] = self::ADDRESS_MAX_LENGTHS[ $field ] ?? 200;
		}

		return $schema;
	}
}
