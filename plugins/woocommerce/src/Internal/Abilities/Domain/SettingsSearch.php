<?php
/**
 * Finds settings, and the settings screens where they are, by their name or description.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\SettingsSearchScope;
use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchEngine;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsSearch as SettingsSearchService;

defined( 'ABSPATH' ) || exit;

/**
 * Finds settings, and the settings screens where they are, by their name or description.
 */
class SettingsSearch extends AbstractDomainAbility implements AbilityDefinition {
	/**
	 * Get the ability name. It's empty, so the ability is not registered, while the settings search feature is disabled.
	 *
	 * @since 11.6.0
	 *
	 * @return string
	 */
	public static function get_name(): string {
		return SettingsSearchService::is_enabled() ? 'woocommerce/settings-search' : '';
	}

	/**
	 * Register the settings search.
	 *
	 * @since 11.6.0
	 *
	 * @return array
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Search settings', 'woocommerce' ),
			'description'         => __( 'Find WooCommerce settings, and the settings screens where they are, by words in their name or description. Returns no values: when a result has settings_group and setting_id, use settings-query to read it.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => self::get_input_schema(),
			'output_schema'       => self::get_output_schema(),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( StoreSettingsGet::class, 'can_read_settings' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * Search the settings.
	 *
	 * @since 11.6.0
	 *
	 * @param array $input Search text and filters.
	 * @return array
	 */
	public static function execute( array $input = array() ): array {
		$found = wc_get_container()->get( SettingsSearchService::class )->search(
			sanitize_text_field( $input['search'] ?? '' ),
			array(
				'scope'    => $input['scope'] ?? SettingsSearchScope::ALL->value,
				'tab'      => sanitize_text_field( $input['tab'] ?? '' ),
				'page'     => $input['page'] ?? 1,
				'per_page' => $input['per_page'] ?? SettingsSearchService::DEFAULT_PER_PAGE,
			)
		);

		$results = array();
		foreach ( $found['results'] as $result ) {
			$item = array(
				'kind'     => $result['kind'],
				'location' => implode( ' > ', array_column( $result['breadcrumb'], 'label' ) ),
				'title'    => $result['title'],
				'url'      => $result['url'],
			);
			foreach ( array( 'description', 'tip' ) as $field ) {
				if ( '' !== $result[ $field ] ) {
					$item[ $field ] = $result[ $field ];
				}
			}
			if ( isset( $result['setting_id'] ) ) {
				$item['settings_group'] = $result['settings_group'];
				$item['setting_id']     = $result['setting_id'];
				$item['can_query']      = $result['abilities']['read'];
				$item['can_update']     = $result['abilities']['write'];
			}
			$results[] = $item;
		}

		return array(
			'results'     => $results,
			'total'       => $found['total'],
			'total_pages' => $found['total_pages'],
			'page'        => $found['page'],
			'per_page'    => $found['per_page'],
		);
	}

	/**
	 * Get the search text and filters.
	 *
	 * @return array
	 */
	private static function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'search'   => array(
					'type'        => 'string',
					'description' => __( 'Words to search for. All of them must match, at the start of a word. Text in double quotes is searched as a phrase.', 'woocommerce' ),
					'minLength'   => 1,
				),
				'scope'    => array(
					'type'        => 'string',
					'description' => __( 'Where to search: everywhere, or only in tab names, section names, group names, setting titles or setting descriptions.', 'woocommerce' ),
					'enum'        => SearchEngine::get_scopes(),
					'default'     => SettingsSearchScope::ALL->value,
				),
				'tab'      => array(
					'type'        => 'string',
					'description' => __( 'Return only the results under the settings tab with this id.', 'woocommerce' ),
				),
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
					'default' => SettingsSearchService::DEFAULT_PER_PAGE,
				),
			),
			'required'             => array( 'search' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Get the results collection schema.
	 *
	 * @return array
	 */
	private static function get_output_schema(): array {
		$schema = self::get_collection_output_schema(
			'results',
			array(
				'type'                 => 'object',
				'properties'           => array(
					'kind'           => array(
						'type'        => 'string',
						'description' => __( 'What the result is: tab, section, group, setting, suggestion (something the screen offers to install), or item for anything else on a settings screen.', 'woocommerce' ),
					),
					'location'       => array(
						'type'        => 'string',
						'description' => __( 'Path to the result in the settings screens, from the tab down to the result itself.', 'woocommerce' ),
					),
					'title'          => array( 'type' => 'string' ),
					'description'    => array( 'type' => 'string' ),
					'tip'            => array( 'type' => 'string' ),
					'url'            => array(
						'type'        => 'string',
						'description' => __( 'Admin URL of the settings screen, pointing to the result.', 'woocommerce' ),
					),
					'settings_group' => array(
						'type'        => 'string',
						'description' => __( 'Group id of the setting for settings-query and settings-update.', 'woocommerce' ),
					),
					'setting_id'     => array( 'type' => 'string' ),
					'can_query'      => array(
						'type'        => 'boolean',
						'description' => __( 'Whether settings-query can read the setting.', 'woocommerce' ),
					),
					'can_update'     => array(
						'type'        => 'boolean',
						'description' => __( 'Whether settings-update can change the setting.', 'woocommerce' ),
					),
				),
				'additionalProperties' => false,
			)
		);

		$schema['properties']['total'] = array( 'type' => 'integer' );

		return $schema;
	}
}
