<?php
/**
 * Order refund create ability class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderRefundAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\StagedOrderChangeTrait;
use Automattic\WooCommerce\Internal\Orders\RefundCreator;
use Automattic\WooCommerce\Internal\RestApi\Refunds\DataUtils;
use Automattic\WooCommerce\Utilities\NumberUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Refunds an order in the steps of wc_create_refund(), after checking that the call does not repeat a recent refund.
 *
 * The refund is built and its totals staged in memory, so the extension fields and validators of `order_refund` run
 * before anything is saved. The refund is saved in the transaction with the after-save callbacks, and the payment
 * gateway runs only once that transaction is committed, because a rollback cannot undo a payment refund. A refusal
 * up to the commit saves nothing and does not call the gateway. The after-complete callbacks see the refund after
 * the gateway refunded it and the order was updated.
 */
class OrderRefundCreate extends ActionableAbility {

	use DomainAbilityHelpers;
	use OrderAbilityTrait;
	use OrderRefundAbilityTrait;
	use StagedOrderChangeTrait;

	/**
	 * Ability name.
	 */
	public const ABILITY_NAME = 'woocommerce/order-refund-create';

	/**
	 * Seconds for which a refund blocks the same refund of the order, so a call retried after a timeout cannot refund twice.
	 */
	private const DUPLICATE_WINDOW = 10 * MINUTE_IN_SECONDS;

	/**
	 * Refund meta with the fingerprint of the call that created the refund.
	 */
	private const FINGERPRINT_META_KEY = '_woocommerce_ability_refund_fingerprint';

	/**
	 * Refund meta with the fingerprint of the amount and lines the call resolved to, so the same refund sent in another form matches.
	 */
	private const RESOLVED_FINGERPRINT_META_KEY = '_woocommerce_ability_refund_resolved_fingerprint';

	/**
	 * Refund meta set when the call asked the gateway to refund the payment.
	 */
	private const PAYMENT_REQUESTED_META_KEY = '_woocommerce_ability_refund_payment_requested';

	/**
	 * Option that locks the refunds of one order, followed by the order ID.
	 */
	private const LOCK_OPTION_PREFIX = 'woocommerce_ability_order_refund_lock_';

	/**
	 * Key of the refund argument that carries a value unique to the call. The refund hooks get it with the other
	 * arguments of wc_create_refund(), so a callback can tell the refunds of this ability apart.
	 */
	public const CALL_ARG = 'woocommerce_ability_call';

	/**
	 * Seconds after which a lock is stale, longer than a gateway call takes, so a crashed request cannot block the order.
	 */
	private const LOCK_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Ability error code suffixes for the codes of the refund engine, so a new or renamed engine code does not change them.
	 */
	private const ENGINE_ERROR_CODES = array(
		'invalid_refund_request'           => 'invalid_request',
		'order_not_refundable'             => 'order_not_refundable',
		'invalid_refund_amount'            => 'invalid_amount',
		'refund_exceeds_remaining'         => 'exceeds_remaining',
		'missing_line_item_id'             => 'missing_line_item_id',
		'duplicate_line_item'              => 'duplicate_line_item',
		'line_item_not_found'              => 'line_item_not_found',
		'unsupported_item_type'            => 'unsupported_item_type',
		'invalid_line_item'                => 'invalid_line_item',
		'line_item_already_refunded'       => 'line_item_already_refunded',
		'invalid_quantity'                 => 'invalid_quantity',
		'quantity_exceeds_refundable'      => 'quantity_exceeds_refundable',
		'missing_quantity_or_refund_total' => 'missing_quantity_or_refund_total',
		'invalid_refund_total'             => 'invalid_refund_total',
		'refund_total_exceeds_line'        => 'refund_total_exceeds_line',
		'refund_total_exceeds_remaining'   => 'refund_total_exceeds_remaining',
		'duplicate_tax_id'                 => 'duplicate_tax_id',
	);

	/**
	 * Creator of the refund of the current call.
	 *
	 * @var RefundCreator|null
	 */
	private ?RefundCreator $creator = null;

	/**
	 * Lock value of the current call.
	 *
	 * @var string
	 */
	private string $lock = '';

	/**
	 * Whether the current call asked the gateway to refund the payment.
	 *
	 * @var bool
	 */
	private bool $refund_payment = false;

	/**
	 * Whether complete_change() ran, so the refund is no longer the call's to discard.
	 *
	 * @var bool
	 */
	private bool $completed = false;

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.4.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Refund order', 'woocommerce' ),
			'description'         => __(
				'Refund an amount or lines of an order. With refund_payment, the payment gateway sends the money back; without it, the refund is only recorded and the money is returned outside WooCommerce.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::build_output_schema(),
			'permission_callback' => array( __CLASS__, 'can_refund_order' ),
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
		return 'order_refund';
	}

	/**
	 * Refund the order while holding its lock, so a second call cannot pass the duplicate and amount checks
	 * before the first refund is saved.
	 *
	 * @internal
	 *
	 * @param mixed $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_change( $input = null ) {
		$input = is_array( $input ) ? $input : array();
		if ( ! isset( $input['amount'] ) && ! isset( $input['line_items'] ) ) {
			return new \WP_Error(
				'woocommerce_ability_order_refund_missing_amount',
				__( 'No amount or lines to refund were sent, so no refund was created. Send amount, line_items, or both.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$order_id = (int) ( $input['id'] ?? 0 );
		$lock     = self::lock_order( $order_id );
		if ( false === $lock ) {
			return self::lock_failed_error();
		}
		if ( null === $lock ) {
			return new \WP_Error(
				'woocommerce_ability_order_refund_in_progress',
				__( 'Another refund of this order is in progress. List the refunds of the order with woocommerce/order-refunds-query before you refund it again.', 'woocommerce' ),
				array( 'status' => 409 )
			);
		}

		$outer = array( $this->creator, $this->lock, $this->refund_payment, $this->completed );

		$this->creator        = null;
		$this->lock           = $lock;
		$this->refund_payment = (bool) ( $input['refund_payment'] ?? false );
		$this->completed      = false;
		try {
			return parent::execute_change( $input );
		} finally {
			self::unlock_order( $order_id, $lock );
			list( $this->creator, $this->lock, $this->refund_payment, $this->completed ) = $outer;
		}
	}

	/**
	 * Check the call against recent refunds and the gateway, then build the refund in memory with its fingerprints.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Order_Refund|\WP_Error
	 */
	protected function load( array $input ) {
		$order = self::get_order_from_input( $input );
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$decimals       = wc_get_price_decimals();
		$refund_payment = $this->refund_payment;

		$allowed_id    = $input['allow_duplicate_of'] ?? 0;
		$allowed_found = false;
		$recent        = self::find_recent_refunds( $order );
		$fingerprint   = self::fingerprint( $order, $input, $decimals );
		$duplicate     = self::find_duplicate( $recent, self::FINGERPRINT_META_KEY, $fingerprint, $allowed_id, $allowed_found );
		if ( null !== $duplicate && self::is_unsettled( $duplicate ) ) {
			return self::duplicate_error( $duplicate );
		}

		$prepared = wc_get_container()->get( DataUtils::class )->prepare_refund_creation_or_error(
			$order,
			$input['line_items'] ?? array(),
			isset( $input['amount'] ),
			isset( $input['amount'] ) ? NumberUtil::round( (float) $input['amount'], $decimals ) : null,
			'woocommerce-abilities'
		);
		if ( is_wp_error( $prepared ) ) {
			return null !== $duplicate ? self::duplicate_error( $duplicate ) : self::refund_error( $prepared );
		}

		$amount               = NumberUtil::round( (float) $prepared['amount'], $decimals );
		$resolved_fingerprint = self::fingerprint(
			$order,
			array(
				'amount'         => $amount,
				'line_items'     => array_map(
					static fn( array $line ): array => array(
						'line_item_id' => $line['line_item_id'],
						'refund_total' => $line['refund_total'] ?? null,
					),
					$prepared['schema_line_items']
				),
				'refund_payment' => $refund_payment,
			),
			$decimals
		);
		$duplicate            = self::blocking_refund( $duplicate, self::find_duplicate( $recent, self::RESOLVED_FINGERPRINT_META_KEY, $resolved_fingerprint, $allowed_id, $allowed_found ) );
		if ( null !== $duplicate ) {
			return self::duplicate_error( $duplicate );
		}

		if ( $allowed_id > 0 && ! $allowed_found && ! self::repeats_older_refund( $order, $allowed_id, $fingerprint, $resolved_fingerprint ) ) {
			return new \WP_Error(
				'woocommerce_ability_order_refund_duplicate_mismatch',
				sprintf(
					/* translators: %d: refund ID. */
					__( 'Refund %d is not a refund of this order with the same amount and lines, so no refund was created. Send allow_duplicate_of only with the refund ID that a duplicate error returned, and the same input as that call.', 'woocommerce' ),
					$allowed_id
				),
				array( 'status' => 400 )
			);
		}

		if ( $refund_payment && ! self::gateway_can_refund( $order ) ) {
			return new \WP_Error(
				'woocommerce_ability_order_refund_gateway_unsupported',
				__( 'The payment gateway of this order cannot refund it automatically. Send refund_payment as false to record a manual refund, and return the money outside WooCommerce.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$this->creator = new RefundCreator();
		try {
			$refund = $this->creator->build(
				array(
					'amount'         => $amount,
					'reason'         => isset( $input['reason'] ) ? sanitize_textarea_field( $input['reason'] ) : null,
					'order_id'       => $order->get_id(),
					'line_items'     => $prepared['line_items'],
					'refund_payment' => $refund_payment,
					'restock_items'  => $input['restock_items'] ?? false,
					self::CALL_ARG   => wp_generate_uuid4(),
				)
			);
		} catch ( \Exception $e ) {
			return self::declined_error( $e->getMessage() );
		}
		self::add_fingerprints( $refund, $fingerprint, $resolved_fingerprint, $refund_payment );

		return $refund;
	}

	/**
	 * Add the tax lines and totals to the refund in memory. A staged refund fires the staged order hooks.
	 *
	 * @param \WC_Order_Refund $subject Refund.
	 * @param array            $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		try {
			$this->get_creator()->stage();
		} catch ( \WC_Data_Exception $e ) {
			return new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
		} catch ( \Exception $e ) {
			return self::declined_error( $e->getMessage() );
		}
		return null;
	}

	/**
	 * Check the order lock, then save the refund and fire woocommerce_create_refund in between, as wc_create_refund()
	 * does, so its callbacks get a refund that has its ID. Runs in the transaction, before the payment gateway.
	 *
	 * @param \WC_Order_Refund $subject Refund.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$holds = self::holds_lock( $subject->get_parent_id( 'edit' ), $this->lock );
		if ( true !== $holds ) {
			return null === $holds ? self::lock_failed_error() : self::lock_lost_error();
		}

		$order_id = $subject->get_parent_id( 'edit' );
		$hooked   = false;
		$error    = null;
		try {
			$subject->save();
			if ( null === $subject->get_last_save_error() ) {
				$hooked = true;
				$this->get_creator()->save();
			}
			$failed = $subject->get_last_save_error();
			if ( null !== $failed ) {
				wc_get_logger()->error(
					sprintf( 'Ability "%s" failed to save the refund: %s', $this->get_name(), $failed->getMessage() ),
					array( 'source' => 'woocommerce-abilities' )
				);
				$error = $hooked ? self::lost_error( $failed->getMessage(), $order_id ) : self::save_failed();
			}
		} catch ( \Exception $e ) {
			$error = self::declined_error( $e->getMessage() );
		} catch ( \Throwable $e ) {
			$error = $hooked ? self::lost_error( $e->getMessage(), $order_id ) : new \WP_Error(
				'woocommerce_ability_order_refund_failed',
				/* translators: %s: error message. */
				sprintf( __( 'The refund failed before it was sent to the payment gateway, so no refund was created and no money was returned: %s The same error will likely stop a retry, so ask the merchant to check it before you refund again.', 'woocommerce' ), $e->getMessage() ),
				array( 'status' => 500 )
			);
		}

		// Deleted, not only rolled back, for tables without transactions.
		if ( null !== $error ) {
			self::discard_refund( $subject );
		}
		return $error;
	}

	/**
	 * Refund the payment when asked, restock and update the order, once the refund is committed. The refund is
	 * deleted when the gateway declines, and kept, with an error that says not to refund again, once the gateway
	 * refunded the payment.
	 *
	 * @param \WC_Order_Refund $subject Saved refund.
	 * @return \WP_Error|null
	 */
	protected function complete_change( $subject ): ?\WP_Error {
		$this->completed = true;
		$creator         = $this->get_creator();
		$order_id        = $subject->get_parent_id( 'edit' );
		$refund_id       = $subject->get_id();
		try {
			$result = $creator->complete( true );
		} catch ( \Exception $e ) {
			$result = $creator->fail( $e );
		} catch ( \Throwable $e ) {
			if ( ! $creator->is_payment_refunded() ) {
				self::discard_refund( $subject );
				return self::lost_error( $e->getMessage(), $order_id );
			}
			$result = new \WP_Error( 'error', $e->getMessage() );
		}
		$paid = $creator->is_payment_refunded();

		if ( $result instanceof \WC_Order_Refund ) {
			$save_error = $result->get_last_save_error();
			if ( null === $save_error ) {
				return null;
			}
			/* translators: 1: refund ID, 2: error message. */
			$message = __( 'Refund %1$d was created, but it could not be saved in full: %2$s Do not refund again. Check the order instead.', 'woocommerce' );
			if ( $paid ) {
				/* translators: 1: refund ID, 2: error message. */
				$message = __( 'The payment gateway refunded the payment and refund %1$d was created, but it could not be saved in full: %2$s Do not refund again. Check the order instead.', 'woocommerce' );
			}
			return new \WP_Error(
				'woocommerce_ability_order_refund_incomplete',
				sprintf( $message, $result->get_id(), $save_error->getMessage() ),
				array(
					'status'           => 500,
					'refund_id'        => $result->get_id(),
					'refunded_payment' => $paid,
				)
			);
		}

		if ( 'woocommerce_refund_post_payment_error' === $result->get_error_code() ) {
			return new \WP_Error( 'woocommerce_ability_order_refund_incomplete', $result->get_error_message(), $result->get_error_data() );
		}

		if ( $paid || wc_get_order( $refund_id ) instanceof \WC_Order_Refund ) {
			return self::kept_refund_error( $refund_id, $result, $paid );
		}

		return self::create_error( $result, $order_id, $this->refund_payment );
	}

	/**
	 * Delete the refund of a refused call that is still stored, because its tables do not roll back.
	 *
	 * @param \WC_Order_Refund $subject Refund.
	 * @param bool             $kept    Whether the write was kept.
	 */
	protected function finish_change( $subject, bool $kept ): void {
		if ( ! $this->completed && $subject->get_id() > 0 && wc_get_order( $subject->get_id() ) instanceof \WC_Order_Refund ) {
			self::discard_refund( $subject );
		}
	}

	/**
	 * The ability output for the refund, as it is stored.
	 *
	 * @param \WC_Order_Refund $subject Refund.
	 * @return array|\WP_Error
	 */
	protected function prepare_response( $subject ) {
		$formatted = self::format_saved_refund_for_response( $subject );
		if ( is_wp_error( $formatted ) ) {
			$data = $formatted->get_error_data();
			return new \WP_Error(
				$formatted->get_error_code(),
				$formatted->get_error_message(),
				array_merge( is_array( $data ) ? $data : array(), array( 'refunded_payment' => $this->get_creator()->is_payment_refunded() ) )
			);
		}

		return array( 'refund' => $formatted );
	}

	/**
	 * The creator of the refund of the current call.
	 *
	 * @return RefundCreator
	 * @throws \LogicException When load() did not build a refund.
	 */
	private function get_creator(): RefundCreator {
		if ( null === $this->creator ) {
			throw new \LogicException( 'The refund is not built.' );
		}
		return $this->creator;
	}

	/**
	 * Delete a saved refund for good.
	 *
	 * @param \WC_Order_Refund $refund Refund.
	 */
	private static function discard_refund( \WC_Order_Refund $refund ): void {
		if ( $refund->get_id() > 0 ) {
			$refund->delete( true );
		}
	}

	/**
	 * The error of a refund that WooCommerce or an extension declined before the payment gateway ran.
	 *
	 * @param string $message Error message.
	 * @return \WP_Error
	 */
	private static function declined_error( string $message ): \WP_Error {
		return new \WP_Error( 'woocommerce_ability_order_refund_declined', $message, array( 'status' => 400 ) );
	}

	/**
	 * Mark a refund with the fingerprints of the call, and as asked to refund the payment when it was. Not saved.
	 *
	 * @param \WC_Order_Refund $refund               Refund.
	 * @param string           $fingerprint          Fingerprint of the call input.
	 * @param string           $resolved_fingerprint Fingerprint of the amount and lines the call resolved to.
	 * @param bool             $refund_payment       Whether the call asked the gateway to refund the payment.
	 */
	private static function add_fingerprints( \WC_Order_Refund $refund, string $fingerprint, string $resolved_fingerprint, bool $refund_payment ): void {
		$refund->update_meta_data( self::FINGERPRINT_META_KEY, $fingerprint );
		$refund->update_meta_data( self::RESOLVED_FINGERPRINT_META_KEY, $resolved_fingerprint );
		if ( $refund_payment ) {
			$refund->update_meta_data( self::PAYMENT_REQUESTED_META_KEY, 'yes' );
		}
	}

	/**
	 * The error of a refund still on the order after a later step failed: the gateway refunded the payment, or an
	 * extension stopped the deletion of the refund.
	 *
	 * @param int   $refund_id Refund ID.
	 * @param mixed $result    Result of the step that failed.
	 * @param bool  $paid      Whether the gateway refunded the payment.
	 * @return \WP_Error
	 */
	private static function kept_refund_error( int $refund_id, $result, bool $paid ): \WP_Error {
		/* translators: 1: refund ID, 2: error message. */
		$message = __( 'Refund %1$d is still on the order, though a later step failed and WooCommerce could not delete it: %2$s Do not refund again. Check the order, and the payment with the merchant, instead.', 'woocommerce' );
		if ( $paid ) {
			/* translators: 1: refund ID, 2: error message. */
			$message = __( 'Refund %1$d is still on the order and the payment gateway refunded the payment, though a later step failed: %2$s Do not refund again. Check the order instead.', 'woocommerce' );
		}

		return new \WP_Error(
			'woocommerce_ability_order_refund_incomplete',
			sprintf( $message, $refund_id, is_wp_error( $result ) ? $result->get_error_message() : __( 'The refund could not be created.', 'woocommerce' ) ),
			array(
				'status'           => 500,
				'refund_id'        => $refund_id,
				'refunded_payment' => $paid,
			)
		);
	}

	/**
	 * The error of a refund that failed after its save and was deleted. woocommerce_create_refund callbacks ran,
	 * and an extension may have moved money in one, so the error warns against retrying.
	 *
	 * @param \WP_Error $result         Error of the step that failed.
	 * @param int       $order_id       Order ID.
	 * @param bool      $refund_payment Whether the call asked the gateway to refund the payment.
	 * @return \WP_Error
	 */
	private static function create_error( \WP_Error $result, int $order_id, bool $refund_payment ): \WP_Error {
		$reason = $result->get_error_message();

		if ( $refund_payment ) {
			return new \WP_Error(
				'woocommerce_ability_order_refund_gateway_failed',
				/* translators: %s: error message of the payment gateway. */
				sprintf( __( 'The payment gateway did not refund the payment, so no refund was created: %s', 'woocommerce' ), $reason ),
				array( 'status' => 502 )
			);
		}

		return self::lost_error( $reason, $order_id );
	}

	/**
	 * The error of a refund that failed after woocommerce_create_refund callbacks ran, and was deleted or rolled back.
	 * An extension may have moved money in one of those callbacks, so the error warns against retrying.
	 *
	 * @param string $reason   Error message of the step that failed.
	 * @param int    $order_id Order ID.
	 * @return \WP_Error
	 */
	private static function lost_error( string $reason, int $order_id ): \WP_Error {
		wc_get_logger()->error(
			sprintf( 'A refund of order %1$d was deleted after it was saved: %2$s', $order_id, $reason ),
			array( 'source' => 'woocommerce-refunds' )
		);

		return new \WP_Error(
			'woocommerce_ability_order_refund_lost',
			/* translators: %s: error message. */
			sprintf( __( 'The refund failed after extensions ran their refund callbacks, so it may not have been recorded, and an extension may already have refunded the payment: %s Do not refund again. Check with the merchant and the payment gateway whether the money was returned, and record the refund manually if it was.', 'woocommerce' ), $reason ),
			array(
				'status'   => 500,
				'order_id' => $order_id,
			)
		);
	}

	/**
	 * Hash of the call input with the lines sorted by ID, taken before the refund is checked, so a retry of a
	 * refund that used up the order still matches it.
	 *
	 * @param \WC_Order $order    Order.
	 * @param array     $input    Ability input.
	 * @param int       $decimals Price decimals.
	 * @return string
	 */
	private static function fingerprint( \WC_Order $order, array $input, int $decimals ): string {
		$lines = array();
		foreach ( $input['line_items'] ?? array() as $line ) {
			$lines[] = array(
				(int) $line['line_item_id'],
				isset( $line['quantity'] ) ? (int) $line['quantity'] : null,
				isset( $line['refund_total'] ) ? wc_format_decimal( NumberUtil::round( (float) $line['refund_total'], $decimals ), $decimals ) : null,
			);
		}
		sort( $lines );

		return md5(
			(string) wp_json_encode(
				array(
					$order->get_id(),
					isset( $input['amount'] ) ? wc_format_decimal( NumberUtil::round( (float) $input['amount'], $decimals ), $decimals ) : null,
					$lines,
					(bool) ( $input['refund_payment'] ?? false ),
					get_current_user_id(),
				)
			)
		);
	}

	/**
	 * The newest refund that blocks the call. The refund that allow_duplicate_of names also lets through the older
	 * ones it repeats, so each repeat only needs the ID of the last one, but never a newer refund, which a retry of
	 * the call would have made, or one kept without its payment refunded.
	 *
	 * @param \WC_Order_Refund[] $recent        Refunds from find_recent_refunds(), newest first.
	 * @param string             $meta_key      Meta key of the fingerprint.
	 * @param string             $fingerprint   Fingerprint of the call.
	 * @param int                $allowed_id    Refund ID from allow_duplicate_of, or 0.
	 * @param bool               $allowed_found Set to true when the refund that allow_duplicate_of names matched.
	 * @return \WC_Order_Refund|null
	 */
	private static function find_duplicate( array $recent, string $meta_key, string $fingerprint, int $allowed_id, bool &$allowed_found ): ?\WC_Order_Refund {
		foreach ( $recent as $refund ) {
			if ( $refund->get_meta( $meta_key, true, 'edit' ) !== $fingerprint ) {
				continue;
			}
			if ( $refund->get_id() > $allowed_id || self::is_unsettled( $refund ) ) {
				return $refund;
			}

			if ( $refund->get_id() === $allowed_id ) {
				$allowed_found = true;
			}
		}

		return null;
	}

	/**
	 * The one of two duplicates for the error to name: one without its payment refunded, since it stops every
	 * retry, else the newer one, since allow_duplicate_of with its ID lets the older one through too.
	 *
	 * @param \WC_Order_Refund|null $first  Duplicate by the input fingerprint.
	 * @param \WC_Order_Refund|null $second Duplicate by the resolved fingerprint.
	 * @return \WC_Order_Refund|null
	 */
	private static function blocking_refund( ?\WC_Order_Refund $first, ?\WC_Order_Refund $second ): ?\WC_Order_Refund {
		if ( null === $first || null === $second ) {
			return $first ?? $second;
		}
		if ( self::is_unsettled( $second ) ) {
			return $second;
		}

		return $second->get_id() > $first->get_id() ? $second : $first;
	}

	/**
	 * Whether allow_duplicate_of names a settled refund of the order, older than the duplicate window, that the
	 * call repeats. A refund past the window no longer blocks the call, so naming it only confirms the repeat.
	 *
	 * @param \WC_Order $order                Order.
	 * @param int       $allowed_id           Refund ID from allow_duplicate_of.
	 * @param string    $fingerprint          Fingerprint of the call.
	 * @param string    $resolved_fingerprint Fingerprint of the amount and lines the call resolved to.
	 * @return bool
	 */
	private static function repeats_older_refund( \WC_Order $order, int $allowed_id, string $fingerprint, string $resolved_fingerprint ): bool {
		$refund = wc_get_order( $allowed_id );

		return $refund instanceof \WC_Order_Refund
			&& $refund->get_parent_id( 'edit' ) === $order->get_id()
			&& ! self::is_unsettled( $refund )
			&& ( $refund->get_meta( self::FINGERPRINT_META_KEY, true, 'edit' ) === $fingerprint || $refund->get_meta( self::RESOLVED_FINGERPRINT_META_KEY, true, 'edit' ) === $resolved_fingerprint );
	}

	/**
	 * Refunds of the order, newest first, created within the duplicate window or, at any age, kept without their
	 * payment refunded, since a retry would then record the refund twice.
	 *
	 * @param \WC_Order $order Order.
	 * @return \WC_Order_Refund[]
	 */
	private static function find_recent_refunds( \WC_Order $order ): array {
		$refunds = wc_get_orders(
			array(
				'type'    => 'shop_order_refund',
				'parent'  => $order->get_id(),
				'limit'   => -1,
				'orderby' => 'ID',
				'order'   => 'DESC',
			)
		);

		$found = array();
		foreach ( is_array( $refunds ) ? $refunds : array() as $refund ) {
			if ( ! $refund instanceof \WC_Order_Refund ) {
				continue;
			}
			$created = $refund->get_date_created( 'edit' );
			if ( self::is_unsettled( $refund ) || ( $created && $created->getTimestamp() > time() - self::DUPLICATE_WINDOW ) ) {
				$found[] = $refund;
			}
		}

		return $found;
	}

	/**
	 * Whether the call that created the refund asked for the payment to be refunded and the refund is not marked
	 * as paid. A failed call deletes its refund, so only a refund whose paid flag failed to save matches.
	 *
	 * @param \WC_Order_Refund $refund Refund.
	 * @return bool
	 */
	private static function is_unsettled( \WC_Order_Refund $refund ): bool {
		return 'yes' === $refund->get_meta( self::PAYMENT_REQUESTED_META_KEY, true, 'edit' ) && ! $refund->get_refunded_payment( 'edit' );
	}

	/**
	 * The refusal of a refund that repeats a recent one, with that refund, so a client that retried learns it was made.
	 *
	 * @param \WC_Order_Refund $refund Refund that the call repeats.
	 * @return \WP_Error
	 */
	private static function duplicate_error( \WC_Order_Refund $refund ): \WP_Error {
		$created   = $refund->get_date_created();
		$created   = $created ? $created->getTimestamp() : time();
		$formatted = self::format_refund_for_response( $refund );

		if ( self::is_unsettled( $refund ) ) {
			$message = sprintf(
				/* translators: 1: refund ID, 2: time since the refund, such as "2 mins". */
				__( 'Refund %1$d recorded the same refund of this order %2$s ago, so no new refund was created. The payment gateway was asked to refund the payment, but its result was not saved, so it may have refunded the payment. Do not refund again. Check the payment with the merchant and the payment gateway.', 'woocommerce' ),
				$refund->get_id(),
				human_time_diff( $created )
			);
		} else {
			$message = sprintf(
				/* translators: 1: refund ID, 2: time since the refund, such as "2 mins". */
				__( 'Refund %1$d already refunded the same amount and lines of this order %2$s ago, so no new refund was created. If you sent this call again after an error or a timeout, the first call went through: tell the merchant about refund %1$d and do not refund again. Only if the merchant then asks for a second, identical refund, send the same input with allow_duplicate_of set to %1$d.', 'woocommerce' ),
				$refund->get_id(),
				human_time_diff( $created )
			);
		}

		return new \WP_Error(
			'woocommerce_ability_order_refund_duplicate',
			$message,
			array(
				'status' => 409,
				'refund' => is_wp_error( $formatted ) ? array( 'id' => $refund->get_id() ) : $formatted,
			)
		);
	}

	/**
	 * Lock the refunds of an order with an option row, as WC_Install::create_lock() does, taking over a stale lock.
	 *
	 * @param int $order_id Order ID.
	 * @return string|false|null The lock value to release it with, null when another call holds the lock, or false on a database error.
	 */
	private static function lock_order( int $order_id ) {
		global $wpdb;

		$name    = self::LOCK_OPTION_PREFIX . $order_id;
		$expires = time() + self::LOCK_TTL;

		// INSERT IGNORE affects no rows while another call holds the lock, so contention is not logged as a DB error.
		$locked = $wpdb->query(
			$wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')", $name, $expires )
		);
		if ( 0 === $locked ) {
			$locked = $wpdb->query(
				$wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND option_value < %d", $expires, $name, time() )
			);
		}
		if ( false === $locked ) {
			return false;
		}

		return $locked ? (string) $expires : null;
	}

	/**
	 * Whether the lock row of the order still holds the value of this call.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $lock     Value that lock_order() returned.
	 * @return bool|null Null on a database error.
	 */
	private static function holds_lock( int $order_id, string $lock ): ?bool {
		global $wpdb;

		$value = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION_PREFIX . $order_id )
		);
		if ( null === $value && '' !== $wpdb->last_error ) {
			return null;
		}

		return $value === $lock;
	}

	/**
	 * The error when the order lock cannot be taken or checked. The refund is declined before the gateway runs.
	 *
	 * @return \WP_Error
	 */
	private static function lock_failed_error(): \WP_Error {
		return new \WP_Error(
			'woocommerce_ability_order_refund_lock_failed',
			__( 'The order could not be locked for the refund because of a database error, so no refund was created. It is safe to try again.', 'woocommerce' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * The error when another call took over the order lock as stale while this call was refunding.
	 *
	 * @return \WP_Error
	 */
	private static function lock_lost_error(): \WP_Error {
		return new \WP_Error(
			'woocommerce_ability_order_refund_lock_lost',
			__( 'This refund took too long, and another refund of the order may have started, so no refund was created. List the refunds of the order with woocommerce/order-refunds-query before you refund it again.', 'woocommerce' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Release the lock of an order, unless another call took it over as stale.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $lock     Value that lock_order() returned.
	 */
	private static function unlock_order( int $order_id, string $lock ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION_PREFIX . $order_id, $lock )
		);
	}

	/**
	 * Whether the payment gateway of the order can send the money back.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function gateway_can_refund( \WC_Order $order ): bool {
		$gateway = wc_get_payment_gateway_by_order( $order );

		return $gateway instanceof \WC_Payment_Gateway && $gateway->can_refund_order( $order );
	}

	/**
	 * Name an error of the refund engine as an ability error. The message and data stay. A code missing from
	 * ENGINE_ERROR_CODES becomes `invalid_request`, with the engine code in the data, so the ability codes stay fixed.
	 *
	 * @param \WP_Error $error Error of DataUtils::prepare_refund_creation_or_error().
	 * @return \WP_Error
	 */
	private static function refund_error( \WP_Error $error ): \WP_Error {
		$code = (string) $error->get_error_code();
		$data = $error->get_error_data();
		$data = is_array( $data ) ? $data : array( 'status' => 400 );
		if ( ! isset( self::ENGINE_ERROR_CODES[ $code ] ) ) {
			$data['engine_code'] = $code;
		}

		return new \WP_Error(
			'woocommerce_ability_order_refund_' . ( self::ENGINE_ERROR_CODES[ $code ] ?? 'invalid_request' ),
			$error->get_error_message(),
			$data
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
				'id'                 => array(
					'type'        => 'integer',
					'description' => __( 'Order ID.', 'woocommerce' ),
					'minimum'     => 1,
				),
				'amount'             => array(
					'type'        => 'string',
					'pattern'     => '^[0-9]+(\.[0-9]+)?$',
					'description' => __( 'Amount to refund, including tax, such as 12.50. Without line_items, it refunds this amount of the order. With line_items, it defaults to their total and cannot be lower.', 'woocommerce' ),
				),
				'line_items'         => array(
					'type'        => 'array',
					'description' => __( 'Order lines to refund. Send quantity to refund whole units, or refund_total for a tax-inclusive amount of the line.', 'woocommerce' ),
					'minItems'    => 1,
					'items'       => array(
						'type'                 => 'object',
						'properties'           => array(
							'line_item_id' => array(
								'type'        => 'integer',
								'description' => __( 'ID of the order line, from the woocommerce/orders-query ability with include_line_items and include_lines.', 'woocommerce' ),
								'minimum'     => 1,
							),
							'quantity'     => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'refund_total' => array(
								'type'        => 'number',
								'description' => __( 'Tax-inclusive amount to refund for the line. Negative only for a discount or credit line.', 'woocommerce' ),
							),
						),
						'required'             => array( 'line_item_id' ),
						'additionalProperties' => false,
					),
				),
				'reason'             => array( 'type' => 'string' ),
				'refund_payment'     => array(
					'type'        => 'boolean',
					'description' => __( 'Whether the payment gateway sends the money back.', 'woocommerce' ),
					'default'     => false,
				),
				'restock_items'      => array(
					'type'        => 'boolean',
					'description' => __( 'Whether to return the refunded quantities of the product lines to stock.', 'woocommerce' ),
					'default'     => false,
				),
				'allow_duplicate_of' => array(
					'type'        => 'integer',
					'description' => __( 'ID of the refund that a duplicate error returned. Send it, with the same input, only when the merchant asked for a second refund after being told about that one. Never send it to retry a failed or timed-out call.', 'woocommerce' ),
					'minimum'     => 1,
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Get the ability output schema.
	 *
	 * @return array
	 */
	private static function build_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'refund' => self::get_refund_output_schema(),
			),
			'additionalProperties' => false,
		);
	}
}
