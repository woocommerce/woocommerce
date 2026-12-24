<?php
/**
 * Scheduled action run ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ScheduledActionAbilityTrait;
use Automattic\WooCommerce\Internal\Admin\Schedulers\OrdersScheduler;
use Automattic\WooCommerce\Internal\Utilities\ActionSchedulerUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a pending action now, or retries a failed one. Running an action executes whatever is hooked to it, which
 * can charge a renewal or send an email, so only jobs known to be safe to repeat are accepted: Core's own and
 * those an extension adds with a filter.
 */
class ScheduledActionRun extends AbstractDomainAbility implements AbilityDefinition {

	use ScheduledActionAbilityTrait;

	/**
	 * Imports orders into Analytics. With a cursor it is a one-off batch, and repeating an old cursor imports
	 * orders again, so only the batch without arguments can run.
	 */
	private const ORDER_BATCH_HOOK = 'wc-admin_process_pending_orders_batch';

	/**
	 * Rebuilds one column of the product lookup table.
	 */
	private const LOOKUP_COLUMN_HOOK = 'wc_update_product_lookup_tables_column';

	/**
	 * Core jobs that only rebuild derived data, so a second run does no harm.
	 */
	public const RUNNABLE_HOOKS = array(
		'wc-admin_import_orders',
		self::ORDER_BATCH_HOOK,
		self::LOOKUP_COLUMN_HOOK,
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
				'Run one pending background job now, or retry a failed one: a copy that is already scheduled for later runs now, otherwise a new copy is added to the queue. Only actions that woocommerce/scheduled-actions-query returns with can_run can be run: analytics order imports, product lookup table updates and jobs that an extension made available.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::get_scheduled_action_change_input_schema(),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'result' => array(
						'type'        => 'string',
						'description' => __( 'ran: the job ran to its end, also when it had nothing to do. It may have logged errors, so do not tell the merchant that the work succeeded. queued: a new copy of the failed job waits in the queue. already_queued: a copy of the failed job is already due or running, so nothing was changed. action is the job that ran or waits.', 'woocommerce' ),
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
					'destructive' => true,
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
				'woocommerce_scheduled_action_not_allowed',
				__( 'This scheduled action cannot be run here, because running it again could have side effects.', 'woocommerce' ),
				array( 'status' => 403 )
			);
		}

		if ( ! self::is_runnable( $action, $loaded['status'] ) ) {
			return new \WP_Error(
				'woocommerce_scheduled_action_invalid_status',
				/* translators: %s: action status, such as complete. */
				sprintf( __( 'Only a pending or failed scheduled action can be run. This one has the status %s.', 'woocommerce' ), $loaded['status'] ),
				array( 'status' => 409 )
			);
		}

		$is_retry = \ActionScheduler_Store::STATUS_FAILED === $loaded['status'];
		$copy     = $is_retry ? self::load_queued_copy( $action ) : null;
		if ( null !== $copy && ! self::is_scheduled_for_later( $copy ) ) {
			return array(
				'result' => 'already_queued',
				'action' => self::format_scheduled_action( $copy ),
			);
		}

		// Action Scheduler schedules the next run of a recurring action when it fails, which can be hours away.
		$to_run = $is_retry ? $copy : $loaded;
		$error  = null === $to_run ? null : self::get_claimed_error( $to_run['id'] );
		$error  = $error ?? self::get_import_active_error( $action ) ?? self::get_lookup_update_active_error( $action );
		if ( null !== $error ) {
			return $error;
		}

		if ( ! ( $input['confirm'] ?? false ) ) {
			return self::get_confirmation_error( $action, self::get_effect( $action, $to_run ) );
		}

		return null === $to_run ? self::queue_copy( $action ) : self::run_now( $to_run['id'] );
	}

	/**
	 * Whether the job and its status allow the call. A claim or another active job can still block it.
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

		return in_array( $hook, self::get_runnable_hooks(), true )
			&& ( self::ORDER_BATCH_HOOK !== $hook || array() === $action->get_args() );
	}

	/**
	 * Core's hooks, as changed by extensions.
	 *
	 * @return string[]
	 */
	private static function get_runnable_hooks(): array {
		/**
		 * Filter the hooks of the scheduled actions that the scheduled-action-run ability can run.
		 *
		 * The ability runs an action before it is due and retries a failed one, whatever its arguments. Add a hook
		 * only when its job can run early and more than once without harm: not one that charges a customer, sends
		 * a message or deletes data. All callbacks on the hook run.
		 *
		 * @since 11.5.0
		 *
		 * @param string[] $hooks Hook names.
		 */
		$hooks = apply_filters( 'woocommerce_ability_scheduled_action_run_hooks', self::RUNNABLE_HOOKS );

		return self::sanitize_filtered_hooks( $hooks, self::RUNNABLE_HOOKS, 'woocommerce_ability_scheduled_action_run_hooks' );
	}

	/**
	 * Run a pending action in this request, as the Run link of the screen does.
	 *
	 * @param int $id Action ID.
	 * @return array|\WP_Error
	 */
	private static function run_now( int $id ) {
		// Action Scheduler catches the errors of the job, so read the new status.
		\ActionScheduler::runner()->process_action( $id, 'WooCommerce ability' );

		$loaded = self::load_scheduled_action( $id );
		if ( null === $loaded || \ActionScheduler_Store::STATUS_COMPLETE !== $loaded['status'] ) {
			return new \WP_Error(
				'woocommerce_scheduled_action_failed',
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
	 * Refuse the order batch while another import is active: the job would skip itself and still complete.
	 *
	 * @param \ActionScheduler_Action $action Action to run.
	 * @return \WP_Error|null
	 */
	private static function get_import_active_error( \ActionScheduler_Action $action ): ?\WP_Error {
		if ( self::ORDER_BATCH_HOOK !== $action->get_hook() || ! ( OrdersScheduler::is_importing() || OrdersScheduler::has_active_one_off_batch() ) ) {
			return null;
		}

		return new \WP_Error(
			'woocommerce_analytics_import_in_progress',
			__( 'Another analytics import is waiting or running, so this one would skip its work. Try again when that import is done.', 'woocommerce' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Refuse the tax status column while other columns are open: its job marks the whole table as complete, so the
	 * store would read columns that are not filled yet.
	 *
	 * @param \ActionScheduler_Action $action Action to run.
	 * @return \WP_Error|null
	 */
	private static function get_lookup_update_active_error( \ActionScheduler_Action $action ): ?\WP_Error {
		$args = $action->get_args();
		if ( self::LOOKUP_COLUMN_HOOK !== $action->get_hook() || 'tax_status' !== reset( $args ) ) {
			return null;
		}

		$store = \ActionScheduler::store();
		$open  = array(
			'hook'   => self::LOOKUP_COLUMN_HOOK,
			'status' => array( \ActionScheduler_Store::STATUS_PENDING, \ActionScheduler_Store::STATUS_RUNNING ),
		);

		// Jobs for the same column do not count, or two of them would block each other.
		if ( (int) $store->query_actions( $open, 'count' ) === (int) $store->query_actions( $open + array( 'args' => $args ), 'count' ) ) {
			return null;
		}

		return new \WP_Error(
			'woocommerce_product_lookup_table_update_in_progress',
			sprintf(
				/* translators: %s: action hook. */
				__( 'This job completes the product lookup table update, so it has to run last. Run the other pending %s actions first.', 'woocommerce' ),
				self::LOOKUP_COLUMN_HOOK
			),
			array( 'status' => 409 )
		);
	}

	/**
	 * Queue a copy of a failed action. Action Scheduler only runs pending actions, so the failed one stays as it is.
	 *
	 * @param \ActionScheduler_Action $action Failed action.
	 * @return array|\WP_Error
	 */
	private static function queue_copy( \ActionScheduler_Action $action ) {
		$id     = ActionSchedulerUtil::enqueue_async( $action->get_hook(), $action->get_args(), (string) $action->get_group(), true, (int) $action->get_priority() );
		$loaded = $id > 0 ? self::load_scheduled_action( $id ) : null;
		if ( null === $loaded ) {
			return new \WP_Error(
				'woocommerce_scheduled_action_failed',
				__( 'The scheduled action could not be added to the queue.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'result' => 'queued',
			'action' => self::format_scheduled_action( $loaded ),
		);
	}

	/**
	 * Load the same job running or waiting in the queue. A running one comes first, so that it does not run twice at once.
	 *
	 * @param \ActionScheduler_Action $action Failed action.
	 * @return array{id: int, status: string, action: \ActionScheduler_Action}|null
	 */
	private static function load_queued_copy( \ActionScheduler_Action $action ): ?array {
		foreach ( array( \ActionScheduler_Store::STATUS_RUNNING, \ActionScheduler_Store::STATUS_PENDING ) as $status ) {
			$ids = \ActionScheduler::store()->query_actions(
				array(
					'hook'     => $action->get_hook(),
					'args'     => $action->get_args(),
					'group'    => (string) $action->get_group(),
					'status'   => $status,
					'per_page' => 1,
				)
			);
			if ( ! empty( $ids ) ) {
				return self::load_scheduled_action( (int) reset( $ids ) );
			}
		}

		return null;
	}

	/**
	 * Whether the action waits for a time that has not come yet.
	 *
	 * @param array{id: int, status: string, action: \ActionScheduler_Action} $loaded Loaded action.
	 * @return bool
	 */
	private static function is_scheduled_for_later( array $loaded ): bool {
		$date = self::get_scheduled_date( $loaded['action'] );

		return \ActionScheduler_Store::STATUS_PENDING === $loaded['status'] && null !== $date && strtotime( $date ) > time();
	}

	/**
	 * Say what the call does, for the merchant.
	 *
	 * @param \ActionScheduler_Action                                              $action Action the call names.
	 * @param array{id: int, status: string, action: \ActionScheduler_Action}|null $to_run Pending action that would run, or null to queue a new copy.
	 * @return string
	 */
	private static function get_effect( \ActionScheduler_Action $action, ?array $to_run ): string {
		if ( ! in_array( $action->get_hook(), self::RUNNABLE_HOOKS, true ) ) {
			$job = __( 'An extension or custom code made this job available, so WooCommerce does not know what it does.', 'woocommerce' );
		} elseif ( 0 === strpos( $action->get_hook(), 'wc-admin_' ) ) {
			$job = __( 'It imports order data into Analytics.', 'woocommerce' );
		} else {
			$job = __( 'It updates the product lookup tables, which the store uses to sort and filter products.', 'woocommerce' );
		}

		if ( null === $to_run ) {
			return $job . ' ' . __( 'The call adds a new copy of the failed action to the queue.', 'woocommerce' );
		}

		return $job . ' ' . (
			self::is_scheduled_for_later( $to_run )
				/* translators: %s: date and time in UTC. */
				? sprintf( __( 'The call runs it now instead of at its scheduled time, %s.', 'woocommerce' ), self::get_scheduled_date( $to_run['action'] ) )
				: __( 'The call runs it now instead of waiting for the queue.', 'woocommerce' )
		);
	}
}
