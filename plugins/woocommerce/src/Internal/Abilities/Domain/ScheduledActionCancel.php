<?php
/**
 * Scheduled action cancel ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ScheduledActionAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Cancels a pending report export, or a job an extension adds with a filter. Canceling another job can lose a
 * renewal, leave orders out of Analytics or end a recurring job, and nothing brings it back.
 */
class ScheduledActionCancel extends AbstractDomainAbility implements AbilityDefinition {

	use ScheduledActionAbilityTrait;

	/**
	 * Jobs the merchant started and can start again. Each page of an export queues the next one, so canceling
	 * the pending page ends the export.
	 */
	public const CANCELABLE_HOOKS = array(
		'woocommerce_admin_report_export',
	);

	/**
	 * Ability ID, stable once released.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public static function get_name(): string {
		return 'woocommerce/scheduled-action-cancel';
	}

	/**
	 * Destructive registration; a canceled action cannot be restored.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Cancel scheduled action', 'woocommerce' ),
			'description'         => __(
				'Cancel one pending background job for good. Only actions that woocommerce/scheduled-actions-query returns with can_cancel can be canceled: analytics report exports and jobs that an extension made available.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::get_scheduled_action_change_input_schema(),
			'output_schema'       => self::get_entity_output_schema( 'action', self::get_scheduled_action_output_schema() ),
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
	 * Cancel the action.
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
		if ( ! in_array( $action->get_hook(), self::get_cancelable_hooks(), true ) ) {
			return new \WP_Error(
				'woocommerce_scheduled_action_not_allowed',
				__( 'This scheduled action cannot be canceled here, because the store or an extension may depend on it.', 'woocommerce' ),
				array( 'status' => 403 )
			);
		}

		// The store cancels an action in any status, even one that completed.
		if ( ! self::is_cancelable( $action, $loaded['status'] ) ) {
			return new \WP_Error(
				'woocommerce_scheduled_action_invalid_status',
				/* translators: %s: action status, such as complete. */
				sprintf( __( 'Only a pending scheduled action can be canceled. This one has the status %s.', 'woocommerce' ), $loaded['status'] ),
				array( 'status' => 409 )
			);
		}

		$error = self::get_claimed_error( $loaded['id'] );
		if ( null !== $error ) {
			return $error;
		}

		if ( ! ( $input['confirm'] ?? false ) ) {
			$effect = __( 'The call cancels it for good, so the work it has left is not done. It cannot be resumed.', 'woocommerce' );
			if ( $action->get_schedule()->is_recurring() ) {
				$effect .= ' ' . __( 'It is a recurring action, so its later runs end too.', 'woocommerce' );
			}

			return self::get_confirmation_error( $action, $effect );
		}

		try {
			\ActionScheduler::store()->cancel_action( $loaded['id'] );
			$canceled = self::load_scheduled_action( $loaded['id'] );
		} catch ( \Exception $e ) {
			$canceled = null;
		}

		if ( null === $canceled || \ActionScheduler_Store::STATUS_CANCELED !== $canceled['status'] ) {
			return new \WP_Error(
				'woocommerce_scheduled_action_failed',
				__( 'The scheduled action could not be canceled.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		return array( 'action' => self::format_scheduled_action( $canceled ) );
	}

	/**
	 * Whether the job and its status allow the call. A claim can still block it.
	 *
	 * @internal
	 *
	 * @param \ActionScheduler_Action $action Action to check.
	 * @param string                  $status Status of the action.
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function is_cancelable( \ActionScheduler_Action $action, string $status ): bool {
		return \ActionScheduler_Store::STATUS_PENDING === $status
			&& in_array( $action->get_hook(), self::get_cancelable_hooks(), true );
	}

	/**
	 * Core's hooks, as changed by extensions.
	 *
	 * @return string[]
	 */
	private static function get_cancelable_hooks(): array {
		/**
		 * Filter the hooks of the scheduled actions that the scheduled-action-cancel ability can cancel.
		 *
		 * The ability cancels a pending action for good, whatever its arguments, and a recurring one does not
		 * run again. Add a hook only when the store keeps working without the job.
		 *
		 * @since 11.5.0
		 *
		 * @param string[] $hooks Hook names.
		 */
		$hooks = apply_filters( 'woocommerce_ability_scheduled_action_cancel_hooks', self::CANCELABLE_HOOKS );

		return self::sanitize_filtered_hooks( $hooks, self::CANCELABLE_HOOKS, 'woocommerce_ability_scheduled_action_cancel_hooks' );
	}
}
