<?php
/**
 * Scheduled action ability trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Internal\Abilities\Domain\ScheduledActionCancel;
use Automattic\WooCommerce\Internal\Abilities\Domain\ScheduledActionRun;
use Automattic\WooCommerce\Internal\Utilities\ActionSchedulerUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Action Scheduler actions for the scheduled action abilities. The arguments of an action never leave
 * this trait in a response, because they can hold customer data.
 */
trait ScheduledActionAbilityTrait {

	/**
	 * Same check as the Scheduled Actions screen, which has no REST route.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_read_scheduled_actions(): bool {
		return (bool) wc_rest_check_manager_permissions( 'system_status', 'read' );
	}

	/**
	 * The screen lets everyone who can see it run and cancel actions, so this asks for the same capability.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_edit_scheduled_actions(): bool {
		return (bool) wc_rest_check_manager_permissions( 'system_status', 'edit' );
	}

	/**
	 * Refuse the call while Action Scheduler cannot answer it.
	 *
	 * @return \WP_Error|null
	 */
	private static function get_unavailable_error(): ?\WP_Error {
		if ( ActionSchedulerUtil::is_ready() ) {
			return null;
		}

		return new \WP_Error(
			'woocommerce_ability_action_scheduler_unavailable',
			__( 'Scheduled actions are not available right now.', 'woocommerce' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Load an action with its status.
	 *
	 * @param int $id Action ID.
	 * @return array{id: int, status: string, action: \ActionScheduler_Action}|null Null when it does not exist.
	 */
	private static function load_scheduled_action( int $id ): ?array {
		$store = \ActionScheduler::store();

		try {
			$status = (string) $store->get_status( $id );
		} catch ( \Exception $e ) {
			return null;
		}

		// While Action Scheduler migrates old actions, its store returns null for a missing one instead of throwing.
		if ( '' === $status ) {
			return null;
		}

		// Action Scheduler adds a log entry each time it reads a corrupt action, and a read must not write.
		$log_callback = array( \ActionScheduler::logger(), 'log_failed_fetch_action' );
		$was_logging  = is_callable( $log_callback ) && remove_action( 'action_scheduler_failed_fetch_action', $log_callback, 10 );
		try {
			$action = $store->fetch_action( $id );
		} finally {
			if ( $was_logging ) {
				add_action( 'action_scheduler_failed_fetch_action', $log_callback, 10, 2 );
			}
		}

		return array(
			'id'     => $id,
			'status' => $status,
			'action' => $action,
		);
	}

	/**
	 * Load the action a write names, or explain that it does not exist.
	 *
	 * @param int $id Action ID.
	 * @return array{id: int, status: string, action: \ActionScheduler_Action}|\WP_Error
	 */
	private static function get_scheduled_action_to_change( int $id ) {
		$error = self::get_unavailable_error();
		if ( null !== $error ) {
			return $error;
		}

		return self::load_scheduled_action( $id ) ?? new \WP_Error(
			'woocommerce_scheduled_action_not_found',
			__( 'Scheduled action not found. Finished actions are deleted after a while.', 'woocommerce' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Keep the usable names of a filtered hook list. A corrupt action has an empty hook, so that never matches.
	 *
	 * @param mixed    $hooks       Value the filter returned.
	 * @param string[] $core_hooks  Hooks to use when the value is not a list.
	 * @param string   $filter_name Filter to name in the notice.
	 * @return string[]
	 */
	private static function sanitize_filtered_hooks( $hooks, array $core_hooks, string $filter_name ): array {
		if ( ! is_array( $hooks ) ) {
			wc_doing_it_wrong( $filter_name, 'The filter must return a list of hook names.', '11.5.0' );
			return $core_hooks;
		}

		return array_filter( $hooks, static fn( $hook ) => is_string( $hook ) && '' !== $hook );
	}

	/**
	 * Refuse a pending action that a queue run already picked up, so it does not run twice or get canceled midway.
	 *
	 * @param int $id Action ID.
	 * @return \WP_Error|null
	 */
	private static function get_claimed_error( int $id ): ?\WP_Error {
		if ( ! \ActionScheduler::store()->get_claim_id( $id ) ) {
			return null;
		}

		return new \WP_Error(
			'woocommerce_scheduled_action_invalid_status',
			__( 'The queue already picked up this scheduled action and is about to run it.', 'woocommerce' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Ask for the merchant's agreement, naming the action and what the call does.
	 *
	 * @param \ActionScheduler_Action $action Action to change.
	 * @param string                  $effect What the call does.
	 * @return \WP_Error
	 */
	private static function get_confirmation_error( \ActionScheduler_Action $action, string $effect ): \WP_Error {
		return new \WP_Error(
			'woocommerce_ability_unconfirmed',
			sprintf(
				/* translators: 1: action hook, 2: action group, 3: a sentence that says what the call does. */
				__( 'Scheduled action %1$s (group: %2$s). %3$s', 'woocommerce' ),
				$action->get_hook(),
				'' === (string) $action->get_group() ? __( 'none', 'woocommerce' ) : $action->get_group(),
				$effect
			) . ' ' . __( 'Tell the merchant this and ask them to agree, then send the call again with confirm set to true.', 'woocommerce' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Format an action without its arguments.
	 *
	 * @param array{id: int, status: string, action: \ActionScheduler_Action} $loaded Loaded action.
	 * @return array
	 */
	private static function format_scheduled_action( array $loaded ): array {
		$action   = $loaded['action'];
		$status   = $loaded['status'];
		$schedule = $action->get_schedule();
		$hook     = (string) $action->get_hook();

		$formatted = array(
			'id'     => $loaded['id'],
			'status' => $status,
		);

		// A corrupt action has no hook.
		if ( '' !== $hook ) {
			$formatted['hook']  = $hook;
			$formatted['group'] = (string) $action->get_group();
		}

		$scheduled_date = self::get_scheduled_date( $action );
		if ( null !== $scheduled_date ) {
			$formatted['scheduled_date'] = $scheduled_date;
		}

		if ( \ActionScheduler_Store::STATUS_PENDING !== $status ) {
			try {
				$last_attempt_date = self::format_scheduler_date( \ActionScheduler::store()->get_date( $loaded['id'] ) );
			} catch ( \Exception $e ) {
				$last_attempt_date = null;
			}
			if ( null !== $last_attempt_date ) {
				$formatted['last_attempt_date'] = $last_attempt_date;
			}
		}

		$formatted['recurring']  = (bool) $schedule->is_recurring();
		$formatted['can_run']    = ScheduledActionRun::is_runnable( $action, $status );
		$formatted['can_cancel'] = ScheduledActionCancel::is_cancelable( $action, $status );

		return $formatted;
	}

	/**
	 * When the action is due, or null for one that runs as soon as the queue does.
	 *
	 * @param \ActionScheduler_Action $action Action to read.
	 * @return string|null
	 */
	private static function get_scheduled_date( \ActionScheduler_Action $action ): ?string {
		$schedule = $action->get_schedule();

		return $schedule instanceof \ActionScheduler_Abstract_Schedule ? self::format_scheduler_date( $schedule->get_date() ) : null;
	}

	/**
	 * Format a date in UTC. Action Scheduler stores a zero date for an action that was never attempted.
	 *
	 * @param mixed $date Date to format.
	 * @return string|null
	 */
	private static function format_scheduler_date( $date ): ?string {
		if ( ! $date instanceof \DateTimeInterface || $date->getTimestamp() <= 0 ) {
			return null;
		}

		return gmdate( DATE_ATOM, $date->getTimestamp() );
	}

	/**
	 * Closed item shape, without the arguments of the action.
	 *
	 * @return array
	 */
	private static function get_scheduled_action_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'                => array( 'type' => 'integer' ),
				'status'            => array( 'type' => 'string' ),
				'hook'              => array(
					'type'        => 'string',
					'description' => __( 'Name of the job. Missing when the stored action is corrupt.', 'woocommerce' ),
				),
				'group'             => array( 'type' => 'string' ),
				'scheduled_date'    => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'When the action was due. Missing when it was queued to run as soon as possible.', 'woocommerce' ),
				),
				'last_attempt_date' => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'When the action last ran. Missing when it never ran.', 'woocommerce' ),
				),
				'recurring'         => array( 'type' => 'boolean' ),
				'can_run'           => array(
					'type'        => 'boolean',
					'description' => __( 'Whether woocommerce/scheduled-action-run can run or retry the action. It still refuses one that the queue is about to run or that another active job blocks.', 'woocommerce' ),
				),
				'can_cancel'        => array(
					'type'        => 'boolean',
					'description' => __( 'Whether woocommerce/scheduled-action-cancel can cancel the action. It still refuses one that the queue is about to run.', 'woocommerce' ),
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Input of the run and cancel abilities.
	 *
	 * @return array
	 */
	private static function get_scheduled_action_change_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'      => array(
					'type'        => 'integer',
					'description' => __( 'Action ID from woocommerce/scheduled-actions-query.', 'woocommerce' ),
					'minimum'     => 1,
				),
				'confirm' => array(
					'type'        => 'boolean',
					'description' => __( 'Set to true only after the merchant agreed. Without it, the call changes nothing and returns what it would do.', 'woocommerce' ),
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}
}
