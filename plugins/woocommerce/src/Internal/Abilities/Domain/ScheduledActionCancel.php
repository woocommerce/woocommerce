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
 * Cancels a pending report export. Canceling another job can lose a renewal, leave orders out of Analytics or
 * end a recurring job, and nothing brings it back, so every other job is refused.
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
				'Cancel one pending background job for good. Only actions that woocommerce/scheduled-actions-query returns with can_cancel can be canceled: analytics report exports. Subscription renewals and extension jobs cannot.',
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
					'idempotent'  => true,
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
		if ( ! in_array( $action->get_hook(), self::CANCELABLE_HOOKS, true ) ) {
			return new \WP_Error(
				'woocommerce_ability_scheduled_action_not_allowed',
				__( 'This scheduled action cannot be canceled here, because the store or an extension may depend on it.', 'woocommerce' ),
				array( 'status' => 403 )
			);
		}

		// The store cancels an action in any status, even one that completed.
		if ( ! self::is_cancelable( $action, $loaded['status'] ) ) {
			return new \WP_Error(
				'woocommerce_ability_scheduled_action_invalid_status',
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
			return self::get_confirmation_error(
				$action,
				__( 'The call ends this Analytics report export, so its file is not completed. A canceled export cannot be resumed, only started again.', 'woocommerce' )
			);
		}

		try {
			\ActionScheduler::store()->cancel_action( $loaded['id'] );
			$canceled = self::load_scheduled_action( $loaded['id'] );
		} catch ( \Exception $e ) {
			$canceled = null;
		}

		if ( null === $canceled || \ActionScheduler_Store::STATUS_CANCELED !== $canceled['status'] ) {
			return new \WP_Error(
				'woocommerce_ability_scheduled_action_failed',
				__( 'The scheduled action could not be canceled.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		return array( 'action' => self::format_scheduled_action( $canceled ) );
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
	public static function is_cancelable( \ActionScheduler_Action $action, string $status ): bool {
		return \ActionScheduler_Store::STATUS_PENDING === $status
			&& in_array( $action->get_hook(), self::CANCELABLE_HOOKS, true );
	}
}
