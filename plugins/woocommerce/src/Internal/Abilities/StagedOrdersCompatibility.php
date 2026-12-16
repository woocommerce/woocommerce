<?php
/**
 * StagedOrdersCompatibility class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Enums\FeaturePluginCompatibility;
use Automattic\WooCommerce\Internal\AgentReadiness\AgenticCommerceSettings;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\RegisterHooksInterface;
use Automattic\WooCommerce\Utilities\PluginUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether an agent can change orders, from what the active extensions declared for the staged_orders feature.
 * An active WooCommerce extension that declared itself incompatible, or declared nothing, blocks order changes by agents.
 * Which extensions count works the same way as for HPOS.
 *
 * @since 11.5.0
 */
class StagedOrdersCompatibility implements RegisterHooksInterface {

	/**
	 * The compatibility-only feature that extensions declare. Declaring it compatible promises that the extension's
	 * code listens on the staged order hooks where it needs to, and that nothing it runs while an order is staged saves,
	 * writes, charges or sends: its listeners on the staged order hooks, its order filters, and anything they call.
	 */
	public const FEATURE = 'staged_orders';

	/**
	 * The error code of every refusal of an order change by an agent that the store owner can make in WP Admin instead.
	 * The error data's reason says why: incompatible_plugins, undeclared_plugins or unsupported_code.
	 */
	public const ERROR_CODE = 'woocommerce_staged_orders_unsupported';

	/**
	 * Feature compatibility info.
	 *
	 * @var FeaturesController
	 */
	private FeaturesController $features_controller;

	/**
	 * Plugin names.
	 *
	 * @var PluginUtil
	 */
	private PluginUtil $plugin_util;

	/**
	 * Initialize dependencies.
	 *
	 * @internal
	 *
	 * @param FeaturesController $features_controller Feature compatibility info.
	 * @param PluginUtil         $plugin_util         Plugin names.
	 */
	final public function init( FeaturesController $features_controller, PluginUtil $plugin_util ): void {
		$this->features_controller = $features_controller;
		$this->plugin_util         = $plugin_util;
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'handle_admin_notices' ) );
	}

	/**
	 * The refusal of an order change by an agent, or null when it can go ahead. It names every blocking extension. Its
	 * reason is incompatible_plugins when any extension declared itself incompatible, otherwise undeclared_plugins.
	 *
	 * @return \WP_Error|null
	 */
	public function get_refusal(): ?\WP_Error {
		$plugins = $this->get_plugins();
		if ( empty( $plugins['incompatible'] ) && empty( $plugins['unknown'] ) ) {
			return null;
		}

		$sentences = array( __( 'Nothing was changed.', 'woocommerce' ) );
		if ( ! empty( $plugins['incompatible'] ) ) {
			/* translators: %s: comma-separated list of extension names. */
			$sentences[] = sprintf( __( 'These active extensions do not support order changes by AI agents: %s.', 'woocommerce' ), $this->names( $plugins['incompatible'] ) );
		}
		if ( ! empty( $plugins['unknown'] ) ) {
			/* translators: %s: comma-separated list of extension names. */
			$sentences[] = sprintf( __( 'These active extensions have not confirmed that they support order changes by AI agents: %s.', 'woocommerce' ), $this->names( $plugins['unknown'] ) );
		}
		$sentences[] = __( 'The store owner can make this change in WP Admin instead.', 'woocommerce' );

		$incompatible = ! empty( $plugins['incompatible'] );
		return new \WP_Error(
			self::ERROR_CODE,
			implode( ' ', $sentences ),
			array(
				'status'               => 409,
				'reason'               => $incompatible ? 'incompatible_plugins' : 'undeclared_plugins',
				'plugins'              => $incompatible ? $plugins['incompatible'] : $plugins['unknown'],
				'incompatible_plugins' => $plugins['incompatible'],
				'undeclared_plugins'   => $plugins['unknown'],
			)
		);
	}

	/**
	 * List the extensions that block order changes by agents on the AI tools settings tab.
	 *
	 * @internal
	 */
	public function handle_admin_notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads which settings tab is shown.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( ! $screen || 'woocommerce_page_wc-settings' !== $screen->id || AgenticCommerceSettings::TAB !== $tab || ! current_user_can( 'manage_woocommerce' ) || ! ExtensibleAbilities::is_enabled() ) {
			return;
		}

		$plugins = $this->get_plugins();
		if ( empty( $plugins['incompatible'] ) && empty( $plugins['unknown'] ) ) {
			return;
		}
		?>
		<div class="notice notice-warning woocommerce-staged-orders-notice">
			<p><strong><?php esc_html_e( 'AI agents can’t create or update orders', 'woocommerce' ); ?></strong></p>
			<p><?php esc_html_e( 'These active extensions don’t support order changes by AI agents, or haven’t confirmed that they do, so agents can’t create orders, update them or change their status. Agents can still read orders, and you can change orders in WP Admin as usual.', 'woocommerce' ); ?></p>
			<ul style="list-style: disc; padding-inline-start: 2em;">
				<?php foreach ( $plugins['incompatible'] as $plugin ) : ?>
					<li><strong><?php echo esc_html( $this->plugin_util->get_plugin_name( $plugin ) ); ?></strong> — <?php esc_html_e( 'Not compatible', 'woocommerce' ); ?></li>
				<?php endforeach; ?>
				<?php foreach ( $plugins['unknown'] as $plugin ) : ?>
					<li><strong><?php echo esc_html( $this->plugin_util->get_plugin_name( $plugin ) ); ?></strong> — <?php esc_html_e( 'Compatibility not declared', 'woocommerce' ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * The active WooCommerce extensions that declared nothing, and the ones that declared themselves incompatible.
	 *
	 * @return array{unknown: string[], incompatible: string[]} Plugin IDs.
	 */
	private function get_plugins(): array {
		$info = $this->features_controller->get_compatible_plugins_for_feature( self::FEATURE, true );

		return array(
			'unknown'      => array_values( $info[ FeaturePluginCompatibility::UNCERTAIN ] ?? array() ),
			'incompatible' => array_values( $info[ FeaturePluginCompatibility::INCOMPATIBLE ] ?? array() ),
		);
	}

	/**
	 * Comma-separated names of plugins.
	 *
	 * @param string[] $plugins Plugin IDs.
	 * @return string
	 */
	private function names( array $plugins ): string {
		return implode( ', ', array_map( array( $this->plugin_util, 'get_plugin_name' ), $plugins ) );
	}
}
