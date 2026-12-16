<?php
/**
 * Setup task dismiss ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\SetupTaskAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Dismisses an optional setup task. Unlike the REST route, it refuses task IDs that no task list has.
 */
class SetupTaskDismiss extends AbstractDomainAbility implements AbilityDefinition {

	use SetupTaskAbilityTrait;

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public static function get_name(): string {
		return 'woocommerce/setup-task-dismiss';
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Dismiss setup task', 'woocommerce' ),
			'description'         => __(
				'Dismiss an optional setup task from WooCommerce > Home, such as the marketing step, when the merchant does not need it. Only tasks that woocommerce/setup-tasks-query returns as dismissable can be dismissed; the others complete when their setting is done. The merchant can restore a dismissed task.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'id' => array(
						'type'        => 'string',
						'description' => __( 'Task ID from woocommerce/setup-tasks-query.', 'woocommerce' ),
						'minLength'   => 1,
					),
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => self::get_entity_output_schema( 'task', self::get_task_output_schema() ),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_manage_setup_tasks' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * Dismiss the task.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 *
	 * @since 11.5.0
	 */
	public static function execute( array $input ) {
		$task = self::get_visible_task( $input['id'] );
		if ( is_wp_error( $task ) ) {
			return $task;
		}

		if ( ! $task->is_dismissable() ) {
			$item    = self::prepare_task( $task );
			$message = __( 'This setup task cannot be dismissed. It completes when its setting is done.', 'woocommerce' );
			if ( isset( $item['completed_by'] ) ) {
				/* translators: %s: ability name. Guidance for the AI agent that called the ability. */
				$message .= ' ' . sprintf( __( 'Use %s to do the work.', 'woocommerce' ), $item['completed_by'] );
			} else {
				/* translators: %s: URL in the store admin. Guidance for the AI agent that called the ability. */
				$message .= ' ' . sprintf( __( 'The merchant can finish it at %s.', 'woocommerce' ), $item['admin_url'] );
			}

			return new \WP_Error( 'woocommerce_ability_setup_task_not_dismissable', $message, array( 'status' => 400 ) );
		}

		$task->dismiss();
		if ( ! $task->is_dismissed() ) {
			return new \WP_Error(
				'woocommerce_ability_setup_task_dismiss_failed',
				__( 'The setup task could not be dismissed.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		return array( 'task' => self::prepare_task( $task ) );
	}
}
