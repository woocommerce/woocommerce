<?php
/**
 * Feature ability trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Internal\Abilities\Domain\SettingsQuery;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Proxies\LegacyProxy;
use Automattic\WooCommerce\Utilities\PluginUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the features of WooCommerce > Settings > Advanced > Features for the feature abilities.
 */
trait FeatureAbilityTrait {

	/**
	 * Get the feature definitions with their state. Retired features are left out, because their state is fixed.
	 *
	 * @return array<string, array>
	 */
	private static function get_current_features(): array {
		return array_filter(
			wc_get_container()->get( FeaturesController::class )->get_features( true, true ),
			static fn( array $feature ): bool => empty( $feature['deprecated_since'] )
		);
	}

	/**
	 * Get a feature as the abilities return it.
	 *
	 * @param string $id      Feature ID.
	 * @param array  $feature Feature definition with its state.
	 * @return array
	 */
	private static function prepare_feature( string $id, array $feature ): array {
		$item = array(
			'id'           => $id,
			'name'         => self::to_plain_text( $feature['name'] ?? '' ),
			'experimental' => ! empty( $feature['is_experimental'] ),
			'updatable'    => self::is_updatable( $feature ),
		);

		if ( empty( $feature['compatibility_only'] ) ) {
			$item['enabled'] = $feature['is_enabled'] && ! self::is_fixed_off( $feature );
		}

		$description = self::to_plain_text( $feature['description'] ?? '' );
		if ( '' !== $description ) {
			$item['description'] = $description;
		}

		$lost_while_off = is_array( $feature['abilities'] ?? null ) ? self::to_plain_text( $feature['abilities']['lost_while_off'] ?? '' ) : '';
		if ( '' !== $lost_while_off ) {
			$item['lost_while_off'] = $lost_while_off;
		}

		$plugins = self::get_incompatible_plugins( $id );
		if ( null !== $plugins ) {
			$item['incompatible_plugins'] = $plugins;
		}

		return $item;
	}

	/**
	 * Extensions register features too, so only a strict true counts as the opt-in. As for settings, a value that
	 * the definition supplies takes precedence over the stored one, so the feature cannot be changed.
	 *
	 * @param array $feature Feature definition.
	 * @return bool
	 */
	private static function is_updatable( array $feature ): bool {
		return is_array( $feature['abilities'] ?? null )
			&& true === ( $feature['abilities']['write'] ?? false )
			&& empty( $feature['compatibility_only'] )
			&& ! SettingsQuery::has_supplied_value( (array) ( $feature['setting'] ?? array() ) );
	}

	/**
	 * A fixed "no" means the feature cannot work now, whatever is stored, such as remote logging without usage tracking.
	 *
	 * @param array $feature Feature definition.
	 * @return bool
	 */
	private static function is_fixed_off( array $feature ): bool {
		return 'no' === ( $feature['setting']['value'] ?? null );
	}

	/**
	 * Get the names of the active plugins that are incompatible, also when a filter hides the warning on the Features screen.
	 *
	 * @param string $id Feature ID.
	 * @return string[]|null Null when WooCommerce does not check plugins for this feature.
	 */
	private static function get_incompatible_plugins( string $id ): ?array {
		$controller = wc_get_container()->get( FeaturesController::class );
		if ( $controller->should_skip_compatibility_checks( $id ) ) {
			return null;
		}

		// REST requests do not load the plugin functions that the compatibility checks call.
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$plugin_util = wc_get_container()->get( PluginUtil::class );
		$proxy       = wc_get_container()->get( LegacyProxy::class );
		$names       = array();

		foreach ( $plugin_util->get_items_considered_incompatible( $id, $controller->get_compatible_plugins_for_feature( $id, true ) ) as $plugin ) {
			if ( $proxy->call_function( 'is_plugin_active', $plugin ) ) {
				$names[] = self::to_plain_text( $plugin_util->get_plugin_name( $plugin ) );
			}
		}

		// This plugin declares no compatibility, so the Features screen adds its warning separately too.
		if ( 'custom_order_tables' === $id && WC()->legacy_rest_api_is_available() ) {
			$names[] = 'WooCommerce Legacy REST API';
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Remove the links and entities that feature and plugin texts carry for the admin screens.
	 *
	 * @param mixed $text Text that can hold HTML, or a callback that returns it.
	 * @return string
	 */
	private static function to_plain_text( $text ): string {
		// A plain name such as "Date" is also the name of a PHP function, so never call a string.
		if ( ! is_string( $text ) && is_callable( $text ) ) {
			$text = $text();
		}

		return trim( wp_strip_all_tags( html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/**
	 * Get the output schema of one feature.
	 *
	 * @return array
	 */
	private static function get_feature_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'                   => array( 'type' => 'string' ),
				'name'                 => array( 'type' => 'string' ),
				'description'          => array( 'type' => 'string' ),
				'enabled'              => array(
					'type'        => 'boolean',
					'description' => __( 'Omitted for a feature that cannot be turned on or off.', 'woocommerce' ),
				),
				'experimental'         => array( 'type' => 'boolean' ),
				'updatable'            => array(
					'type'        => 'boolean',
					'description' => __( 'Whether woocommerce/feature-update can change the feature.', 'woocommerce' ),
				),
				'lost_while_off'       => array(
					'type'        => 'string',
					'description' => __( 'What the store loses for good while the feature is off.', 'woocommerce' ),
				),
				'incompatible_plugins' => array(
					'type'        => 'array',
					'description' => __( 'Names of the active plugins that are incompatible with the feature. Omitted when WooCommerce does not check plugins for it.', 'woocommerce' ),
					'items'       => array( 'type' => 'string' ),
				),
			),
			'additionalProperties' => false,
		);
	}
}
