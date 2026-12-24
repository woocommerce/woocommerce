<?php
/**
 * Webhook delete ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\WebhookAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\Resources\WebhookResource;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes a webhook. Webhooks have no trash, so the delete is permanent. Validators of the webhook resource can
 * refuse it, and their after-save callbacks get the deleted webhook.
 */
class WebhookDelete extends ActionableAbility {

	use DomainAbilityHelpers;
	use WebhookAbilityTrait;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/webhook-delete';

	/**
	 * The webhook as formatted before the delete.
	 *
	 * @var array
	 */
	private array $removed = array();

	/**
	 * The webhook to delete, for the validators.
	 *
	 * @var \WC_Webhook|null
	 */
	private ?\WC_Webhook $webhook = null;

	/**
	 * A copy of the webhook that save() deleted, because WC_Data::delete() clears the ID.
	 *
	 * @var \WC_Webhook|null
	 */
	private ?\WC_Webhook $deleted = null;

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Delete webhook', 'woocommerce' ),
			'description'         => __( 'Permanently delete a webhook by its id from webhooks-query. The service behind its delivery URL stops receiving data, so confirm with the merchant first. To stop deliveries for a while, pause it with webhook-update instead. Returns the deleted webhook without its secret, which cannot be recovered.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => self::get_entity_output_schema( 'webhook', self::get_webhook_output_schema() ),
			'permission_callback' => array( __CLASS__, 'can_delete_webhook' ),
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
	 * Check webhook delete access, as the REST webhooks endpoint does.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_delete_webhook(): bool {
		return (bool) wc_rest_check_manager_permissions( 'webhooks', 'delete' );
	}

	/**
	 * The resource the ability changes.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return ExtensibleAbilitiesResource::WEBHOOK;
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
	 * Find the webhook.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Webhook|\WP_Error
	 */
	protected function load( array $input ) {
		$this->removed = array();
		$this->deleted = null;
		$this->webhook = wc_get_webhook( $input['id'] );

		return $this->webhook ?? self::get_webhook_not_found_error();
	}

	/**
	 * Format the webhook while it is stored. Nothing changes in memory.
	 *
	 * @param \WC_Webhook $subject Webhook to delete.
	 * @param array       $input   Ability input.
	 * @return null
	 */
	protected function change( $subject, array $input ) {
		unset( $input );
		$this->removed = self::format_webhook_for_response( $subject );

		return null;
	}

	/**
	 * Delete the webhook, and fail when it is still there afterwards.
	 *
	 * @param \WC_Webhook $subject Webhook to delete.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$this->deleted = clone $subject;
		$subject->delete( true );

		if ( wc_get_webhook( $this->deleted->get_id() ) ) {
			return new \WP_Error( 'woocommerce_webhook_delete_failed', __( 'The webhook could not be deleted.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		return null;
	}

	/**
	 * The webhook, for the validators.
	 *
	 * @return \WC_Webhook[]
	 */
	protected function get_objects_to_delete(): array {
		return $this->webhook ? array( $this->webhook ) : array();
	}

	/**
	 * The webhook save() deleted, for the save callbacks.
	 *
	 * @return \WC_Webhook[]
	 */
	protected function get_deleted_objects(): array {
		return $this->deleted ? array( $this->deleted ) : array();
	}

	/**
	 * Clear the caches again, since a request that ran during the transaction can have cached the ID lists from
	 * before the commit.
	 */
	protected function after_commit(): void {
		if ( $this->deleted ) {
			WebhookResource::clean_cache( $this->deleted, $this->deleted->get_id() );
		}
	}

	/**
	 * Report the webhook as it was before the delete.
	 *
	 * @param \WC_Webhook $subject Deleted webhook.
	 * @return array
	 */
	protected function prepare_response( $subject ): array {
		unset( $subject );

		return array( 'webhook' => $this->removed );
	}
}
