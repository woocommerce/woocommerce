<?php
/**
 * Scheduled action run ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ScheduledActionAbilityTrait;
use Automattic\WooCommerce\Internal\Utilities\ActionSchedulerUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a pending action now, or queues a failed one again. Running an action executes whatever is hooked to it,
 * which can charge a renewal or send an email, so only Core jobs that are safe to repeat are accepted.
 */
class ScheduledActionRun extends AbstractDomainAbility implements AbilityDefinition {

	use ScheduledActionAbilityTrait;

	/**
	 * Imports orders into Analytics. With a cursor it is a one-off batch, and repeating an old cursor imports
	 * orders again, so only the batch without arguments can run.
	 */
	private const ORDER_BATCH_HOOK = 'wc-admin_process_pending_orders_batch';

	/**
	 * Core jobs that only rebuild derived data, so a second run does no harm.
	 */
	public const RUNNABLE_HOOKS = array(
		'wc-admin_import_orders',
		self::ORDER_BATCH_HOOK,
		'wc_update_product_lookup_tables_column',
		'wc_update_product_lookup_tables_rating_count_batch',
	);

	/**
	 * Ability ID, stable once released.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public static function get_name(): string {
		return 'woocommerce/scheduled-action-run';
	}

	/**
	 * Write registration; each call can run the job again.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Run scheduled action', 'woocommerce' ),
			'description'         => __(
				'Run one pending background job now, or retry a failed one by adding a new copy to the queue. Only actions that woocommerce/scheduled-actions-query returns with can_run can be run: analytics order imports and product lookup table updates. Subscription renewals, emails, webhooks and extension jobs cannot.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::get_scheduled_action_change_input_schema(),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'result' => array(
						'type'        => 'string',
						'description' => __( 'ran: the job ran and completed. queued: a new copy waits in the queue. already_queued: the same job was already waiting or running, so nothing was added.', 'woocommerce' ),
						'enum'        => array( 'ran', 'queued', 'already_queued' ),
					),
					'action' => self::get_scheduled_action_output_schema(),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_edit_scheduled_actions' ),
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
	 * Run or retry the action.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 *
	 * @since 11.5.0
	 */
	public static function execute( array $input ) {
		$loaded = self::get_scheduled_action_to_change( $input['id'] );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}

		$action = $loaded['action'];
		if ( ! self::is_runnable_job( $action ) ) {
			return new \WP_Error(
				'woocommerce_ability_scheduled_action_not_allowed',
				__( 'This scheduled action cannot be run here, because running it again could have side effects.', 'woocommerce' ),
				array( 'status' => 403 )
			);
		}

		if ( ! self::is_runnable( $action, $loaded['status'] ) ) {
			return new \WP_Error(
				'woocommerce_ability_scheduled_action_invalid_status',
				/* translators: %s: action status, such as complete. */
				sprintf( __( 'Only a pending or failed scheduled action can be run. This one has the status %s.', 'woocommerce' ), $loaded['status'] ),
				array( 'status' => 409 )
			);
		}

		$is_retry = \ActionScheduler_Store::STATUS_FAILED === $loaded['status'];
		$error    = $is_retry ? null : self::get_claimed_error( $loaded['id'] );
		if ( null !== $error ) {
			return $error;
		}

		if ( ! ( $input['confirm'] ?? false ) ) {
			return self::get_confirmation_error( $action, self::get_effect( $action, $is_retry ) );
		}

		return $is_retry ? self::retry( $action ) : self::run_now( $loaded['id'] );
	}

	/**
	 * Whether the ability accepts the action in its current status.
	 *
	 * @internal
	 *
	 * @param \ActionScheduler_Action $action Action to check.
	 * @param string                  $status Status of the action.
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function is_runnable( \ActionScheduler_Action $action, string $status ): bool {
		return self::is_runnable_job( $action )
			&& in_array( $status, array( \ActionScheduler_Store::STATUS_PENDING, \ActionScheduler_Store::STATUS_FAILED ), true );
	}

	/**
	 * Whether the job is safe to repeat, whatever its status.
	 *
	 * @param \ActionScheduler_Action $action Action to check.
	 * @return bool
	 */
	private static function is_runnable_job( \ActionScheduler_Action $action ): bool {
		$hook = $action->get_hook();

		return in_array( $hook, self::RUNNABLE_HOOKS, true )
			&& ( self::ORDER_BATCH_HOOK !== $hook || array() === $action->get_args() );
	}

	/**
	 * Run a pending action in this request, as the Run link of the screen does.
	 *
	 * @param int $id Action ID.
	 * @return array|\WP_Error
	 */
	private static function run_now( int $id ) {
		// Action Scheduler catches the errors of the job, so only the new status tells whether it worked.
		\ActionScheduler::runner()->process_action( $id, 'WooCommerce ability' );

		$loaded = self::load_scheduled_action( $id );
		if ( null === $loaded || \ActionScheduler_Store::STATUS_COMPLETE !== $loaded['status'] ) {
			return new \WP_Error(
				'woocommerce_ability_scheduled_action_failed',
				__( 'The scheduled action ran but did not complete.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'result' => 'ran',
			'action' => self::format_scheduled_action( $loaded ),
		);
	}

	/**
	 * Queue a copy of a failed action. Action Scheduler only runs pending actions, so the failed one stays as it is.
	 *
	 * @param \ActionScheduler_Action $action Failed action.
	 * @return array|\WP_Error
	 */
	private static function retry( \ActionScheduler_Action $action ) {
		$result = 'already_queued';
		$id     = self::find_queued_copy( $action );

		if ( null === $id ) {
			$result = 'queued';
			$id     = ActionSchedulerUtil::enqueue_async( $action->get_hook(), $action->get_args(), (string) $action->get_group(), true, (int) $action->get_priority() );
		}

		$loaded = $id > 0 ? self::load_scheduled_action( $id ) : null;
		if ( null === $loaded ) {
			return new \WP_Error(
				'woocommerce_ability_scheduled_action_failed',
				__( 'The scheduled action could not be added to the queue.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'result' => $result,
			'action' => self::format_scheduled_action( $loaded ),
		);
	}

	/**
	 * Find the same job waiting in the queue or running.
	 *
	 * @param \ActionScheduler_Action $action Failed action.
	 * @return int|null
	 */
	private static function find_queued_copy( \ActionScheduler_Action $action ): ?int {
		$ids = \ActionScheduler::store()->query_actions(
			array(
				'hook'     => $action->get_hook(),
				'args'     => $action->get_args(),
				'group'    => (string) $action->get_group(),
				'status'   => array( \ActionScheduler_Store::STATUS_PENDING, \ActionScheduler_Store::STATUS_RUNNING ),
				'per_page' => 1,
			)
		);

		return empty( $ids ) ? null : (int) reset( $ids );
	}

	/**
	 * Say what the call does, for the merchant.
	 *
	 * @param \ActionScheduler_Action $action   Action to run.
	 * @param bool                    $is_retry Whether the action failed before.
	 * @return string
	 */
	private static function get_effect( \ActionScheduler_Action $action, bool $is_retry ): string {
		$job = 0 === strpos( (string) $action->get_hook(), 'wc-admin_' )
			? __( 'It imports order data into Analytics.', 'woocommerce' )
			: __( 'It updates the product lookup tables, which the store uses to sort and filter products.', 'woocommerce' );

		return $job . ' ' . (
			$is_retry
				? __( 'The call adds a new copy of the failed action to the queue, unless one is already waiting.', 'woocommerce' )
				: __( 'The call runs it now instead of at its scheduled time.', 'woocommerce' )
		);
	}
}
