<?php
/**
 * Order send email ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderAbilityTrait;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the WooCommerce order send email ability.
 */
class OrderSendEmail extends AbstractDomainAbility implements AbilityDefinition {

	use OrderAbilityTrait;

	/**
	 * Get the emails that the ability can send: Core's emails, then the order emails
	 * that extensions add with the `woocommerce_ability_order_send_email_emails` filter.
	 *
	 * @return array<string, array{email_class: string, description: string, statuses: array<int, string>, trigger_callback?: callable|null}>
	 */
	private static function get_emails(): array {
		$core_emails = array(
			'invoice'    => array(
				'email_class' => 'WC_Email_Customer_Invoice',
				'description' => __( 'The order details, with a payment link while the order is pending.', 'woocommerce' ),
				'statuses'    => array(),
			),
			'processing' => array(
				'email_class' => 'WC_Email_Customer_Processing_Order',
				'description' => __( 'Tells the customer that the order is being processed.', 'woocommerce' ),
				'statuses'    => array( OrderStatus::PROCESSING ),
			),
			'completed'  => array(
				'email_class' => 'WC_Email_Customer_Completed_Order',
				'description' => __( 'Tells the customer that the order is complete.', 'woocommerce' ),
				'statuses'    => array( OrderStatus::COMPLETED ),
			),
		);

		/**
		 * Filter the order emails that the `woocommerce/order-send-email` ability can send.
		 *
		 * Add an email of an extension under a `<namespace>/<email>` key, such as
		 * `deposits/payment-reminder`. Core's emails keep their plain keys, and a callback
		 * can change or remove them. The ability lists every email with its description and
		 * statuses in its input schema, so add the callback before the abilities register.
		 *
		 * @since 11.5.0
		 *
		 * @param array $emails {
		 *     Emails keyed by name.
		 *
		 *     @type string   $email_class      Key of the email in WC()->mailer()->get_emails(), usually its class name.
		 *     @type string   $description      One sentence on what the email says and who gets it, for agents.
		 *     @type string[] $statuses         Optional. Order statuses in which the email can be sent. The ability
		 *                                      refuses the email for an order with another status. Leave it out or
		 *                                      empty when the email can be sent in any status.
		 *     @type callable $trigger_callback Optional. Receives the WC_Email and the order, and sends the email.
		 *                                      Leave it out when `$email->trigger( $order_id, $order )` sends it.
		 *                                      The ability checks that the email was sent through the
		 *                                      `woocommerce_email_sent` action of that WC_Email.
		 * }
		 */
		$emails = apply_filters( 'woocommerce_ability_order_send_email_emails', $core_emails );

		if ( ! is_array( $emails ) ) {
			wc_doing_it_wrong( 'woocommerce_ability_order_send_email_emails', 'The filter must return an array of order emails.', '11.5.0' );
			$emails = $core_emails;
		}

		$valid = array();
		foreach ( $emails as $name => $args ) {
			$error = self::get_email_args_error( $name, $args, array_keys( $core_emails ) );
			if ( null !== $error ) {
				wc_doing_it_wrong( 'woocommerce_ability_order_send_email_emails', $error, '11.5.0' );
				continue;
			}
			$valid[ $name ] = array(
				'email_class'      => $args['email_class'],
				'description'      => $args['description'],
				'statuses'         => array_values( array_unique( array_map( array( OrderUtil::class, 'remove_status_prefix' ), $args['statuses'] ?? array() ) ) ),
				'trigger_callback' => $args['trigger_callback'] ?? null,
			);
		}

		return $valid;
	}

	/**
	 * Check an email that a `woocommerce_ability_order_send_email_emails` callback returned.
	 *
	 * @param mixed    $name       Email name.
	 * @param mixed    $args       Email arguments.
	 * @param string[] $core_names Names of Core's emails, which have no namespace.
	 * @return string|null Why the email is invalid, or null when it is valid.
	 */
	private static function get_email_args_error( $name, $args, array $core_names ): ?string {
		if ( ! is_string( $name ) || ( ! in_array( $name, $core_names, true ) && ! preg_match( '#^[a-z0-9_-]+/[a-z0-9_-]+$#D', $name ) ) ) {
			return sprintf( 'The order email "%s" needs a key of the form namespace/name, such as "deposits/payment-reminder".', $name );
		}
		if ( ! is_array( $args ) ) {
			return sprintf( 'The order email "%s" must be an array of arguments.', $name );
		}
		foreach ( array( 'email_class', 'description' ) as $key ) {
			if ( ! is_string( $args[ $key ] ?? null ) || '' === trim( $args[ $key ] ) ) {
				return sprintf( 'The "%1$s" argument of the order email "%2$s" must be a non-empty string.', $key, $name );
			}
		}
		$statuses = $args['statuses'] ?? array();
		if ( ! is_array( $statuses ) || count( array_filter( $statuses, 'is_string' ) ) !== count( $statuses ) ) {
			return sprintf( 'The "statuses" argument of the order email "%s" must be a list of order statuses.', $name );
		}
		if ( isset( $args['trigger_callback'] ) && ! is_callable( $args['trigger_callback'] ) ) {
			return sprintf( 'The "trigger_callback" argument of the order email "%s" must be callable.', $name );
		}

		return null;
	}

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 11.4.0
	 */
	public static function get_name(): string {
		return 'woocommerce/order-send-email';
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.4.0
	 */
	public static function get_registration_args(): array {
		$emails = self::get_emails();

		return array(
			'label'               => __( 'Send order email', 'woocommerce' ),
			'description'         => __(
				'Send an order email again. A customer email goes to the billing email of the order, and a store email goes to the recipients set in the email settings.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::get_input_schema( $emails ),
			'output_schema'       => self::get_output_schema( $emails ),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_edit_order' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * Send the order email. EmailLogger notes the email on the order.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 *
	 * @since 11.4.0
	 */
	public static function execute( array $input ) {
		$order = self::get_order_from_input( $input );

		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$email_name = $input['email'];
		$emails     = self::get_emails();
		$email_args = $emails[ $email_name ];
		$refusal    = self::get_status_refusal( $order, $email_name, $emails );

		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}

		WC()->payment_gateways();
		WC()->shipping();

		$email = WC()->mailer()->get_emails()[ $email_args['email_class'] ] ?? null;

		if ( ! $email instanceof \WC_Email || ( ! $email->is_manual() && ! $email->is_enabled() ) ) {
			return new \WP_Error(
				'woocommerce_ability_order_email_disabled',
				/* translators: %s: email name. */
				sprintf( __( 'The %s email is turned off on this store. Ask the store owner to turn it on in WooCommerce > Settings > Emails.', 'woocommerce' ), $email_name ),
				array( 'status' => 400 )
			);
		}

		if ( $email->is_customer_email() && ! is_email( $order->get_billing_email() ) ) {
			return new \WP_Error(
				'woocommerce_ability_order_email_no_recipient',
				__( 'The order has no valid billing email. Set billing.email with the woocommerce/order-update ability, then send the email again.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$sent    = false;
		$capture = static function ( $result, $email_id ) use ( &$sent, $email ): void {
			if ( $email_id === $email->id ) {
				$sent = (bool) $result;
			}
		};

		// phpcs:disable WooCommerce.Commenting.CommentHooks.MissingSinceComment
		/** This action is documented in includes/admin/meta-boxes/class-wc-meta-box-order-actions.php */
		do_action( 'woocommerce_before_resend_order_emails', $order, $email->id );

		$failed = false;
		add_action( 'woocommerce_email_sent', $capture, 10, 2 );
		try {
			if ( isset( $email_args['trigger_callback'] ) ) {
				call_user_func( $email_args['trigger_callback'], $email, $order );
			} elseif ( method_exists( $email, 'trigger' ) ) {
				$email->trigger( $order->get_id(), $order );
			}
		} catch ( \Throwable $e ) {
			$failed = true;
			wc_get_logger()->error( sprintf( 'Sending the %1$s email of order %2$d failed: %3$s', $email_name, $order->get_id(), $e->getMessage() ), array( 'source' => 'extensible-abilities' ) );
		} finally {
			remove_action( 'woocommerce_email_sent', $capture, 10 );
		}

		if ( ! $sent && $failed ) {
			return new \WP_Error(
				'woocommerce_ability_order_email_send_failed',
				/* translators: %s: email name. */
				sprintf( __( 'The %s email failed with an error before the site sent it. Ask the store owner to check the extensible-abilities log in WooCommerce > Status > Logs.', 'woocommerce' ), $email_name ),
				array( 'status' => 500 )
			);
		}

		if ( ! $sent ) {
			return new \WP_Error(
				'woocommerce_ability_order_email_send_failed',
				/* translators: %s: email name. */
				sprintf( __( 'The site could not send the %s email. Ask the store owner to check the mail setup of the site.', 'woocommerce' ), $email_name ),
				array( 'status' => 500 )
			);
		}

		/** This action is documented in includes/admin/meta-boxes/class-wc-meta-box-order-actions.php */
		do_action( 'woocommerce_after_resend_order_email', $order, $email->id );
		// phpcs:enable WooCommerce.Commenting.CommentHooks.MissingSinceComment

		return array(
			'order_id' => $order->get_id(),
			'email'    => $email_name,
		);
	}

	/**
	 * Refuse an email when the order does not have one of the statuses of the
	 * email. The email would say something about the order that is not true.
	 *
	 * @param \WC_Order $order      Order.
	 * @param string    $email_name Email name from the input.
	 * @param array     $emails     Emails from get_emails().
	 * @return null|\WP_Error
	 */
	private static function get_status_refusal( \WC_Order $order, string $email_name, array $emails ): ?\WP_Error {
		$statuses = $emails[ $email_name ]['statuses'];
		if ( empty( $statuses ) || $order->has_status( $statuses ) ) {
			return null;
		}

		$applicable = array_keys(
			array_filter(
				$emails,
				static fn( array $args ): bool => empty( $args['statuses'] ) || $order->has_status( $args['statuses'] )
			)
		);
		$hint       = empty( $applicable )
			? __( 'Change the status with the woocommerce/order-update-status ability first.', 'woocommerce' )
			/* translators: %s: comma-separated email names. */
			: sprintf( __( 'Send an email that applies to this status (%s), or change the status with the woocommerce/order-update-status ability first.', 'woocommerce' ), implode( ', ', $applicable ) );

		return new \WP_Error(
			'woocommerce_ability_order_email_status_mismatch',
			sprintf(
				/* translators: 1: email name, 2: comma-separated order status slugs, 3: order status slug, 4: what to do instead. */
				__( 'The %1$s email only applies to an order with the status %2$s, and this order has the "%3$s" status. %4$s', 'woocommerce' ),
				$email_name,
				implode( ', ', $statuses ),
				$order->get_status(),
				$hint
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Get the ability input schema.
	 *
	 * @param array $emails Emails from get_emails().
	 * @return array
	 */
	private static function get_input_schema( array $emails ): array {
		$lines = array();
		foreach ( $emails as $email_name => $email_args ) {
			$lines[] = sprintf(
				/* translators: 1: email name, 2: email description, 3: comma-separated order status slugs. */
				__( '%1$s: %2$s Statuses: %3$s.', 'woocommerce' ),
				$email_name,
				$email_args['description'],
				empty( $email_args['statuses'] ) ? __( 'any', 'woocommerce' ) : implode( ', ', $email_args['statuses'] )
			);
		}

		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'email' => array(
					'type'        => 'string',
					'description' => __( 'The email to send, from the emails of WooCommerce and extensions. An email is refused for an order without one of its statuses.', 'woocommerce' ) . ' ' . implode( ' ', $lines ),
					'enum'        => array_keys( $emails ),
				),
			),
			'required'             => array( 'id', 'email' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Get the ability output schema.
	 *
	 * @param array $emails Emails from get_emails().
	 * @return array
	 */
	private static function get_output_schema( array $emails ): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'order_id' => array( 'type' => 'integer' ),
				'email'    => array(
					'type' => 'string',
					'enum' => array_keys( $emails ),
				),
			),
			'additionalProperties' => false,
		);
	}
}
