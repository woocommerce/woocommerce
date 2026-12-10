<?php
/**
 * StagedOrdersCompatibility class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Enums\FeaturePluginCompatibility;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\RegisterHooksInterface;
use Automattic\WooCommerce\Utilities\PluginUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether an agent can change orders, from what the active extensions declared for the staged_orders feature.
 * An extension that declared itself incompatible blocks order changes. An extension that declared nothing blocks them
 * until the merchant turns order changes on anyway in the WooCommerce settings notice. That choice covers the
 * extensions listed when the merchant made it, so a newly activated extension that declared nothing blocks again.
 *
 * @since 11.5.0
 */
class StagedOrdersCompatibility implements RegisterHooksInterface {

	/**
	 * The compatibility-only feature that extensions declare. Declaring it compatible promises that the extension's
	 * code listens on the staged order hooks where it needs to, and that this code does not save, write, charge or send.
	 */
	public const FEATURE = 'staged_orders';

	/**
	 * The undeclared extensions the merchant turned order changes on for.
	 */
	public const ACCEPTED_OPTION = 'woocommerce_staged_orders_accepted_plugins';

	/**
	 * The admin-post action, and its nonce action, behind the "Turn on anyway" button.
	 */
	public const ACCEPT_ACTION = 'woocommerce_staged_orders_accept';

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
		add_action( 'admin_post_' . self::ACCEPT_ACTION, array( $this, 'handle_accept' ) );
	}

	/**
	 * The refusal of an order change by an agent, or null when it can go ahead.
	 *
	 * @return \WP_Error|null
	 */
	public function get_refusal(): ?\WP_Error {
		$plugins = $this->get_plugins();

		if ( ! empty( $plugins['incompatible'] ) ) {
			return new \WP_Error(
				'woocommerce_staged_orders_incompatible',
				sprintf(
					/* translators: %s: comma-separated list of extension names. */
					__( 'The order was not changed. These active extensions do not support order changes by AI agents: %s. Deactivate them to let agents change orders.', 'woocommerce' ),
					$this->names( $plugins['incompatible'] )
				),
				array(
					'status'  => 409,
					'plugins' => $plugins['incompatible'],
				)
			);
		}

		$unaccepted = $this->unaccepted( $plugins['unknown'] );
		if ( empty( $unaccepted ) ) {
			return null;
		}

		return new \WP_Error(
			'woocommerce_staged_orders_undeclared',
			sprintf(
				/* translators: %s: comma-separated list of extension names. */
				__( 'The order was not changed. These active extensions have not confirmed that they support order changes by AI agents: %s. Update them, or turn on order changes anyway in the WooCommerce settings.', 'woocommerce' ),
				$this->names( $unaccepted )
			),
			array(
				'status'  => 409,
				'plugins' => $unaccepted,
			)
		);
	}

	/**
	 * Show the state of order changes by agents on the WooCommerce settings pages.
	 *
	 * @internal
	 */
	public function handle_admin_notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'woocommerce_page_wc-settings' !== $screen->id || ! current_user_can( 'manage_woocommerce' ) || ! ExtensibleAbilities::is_enabled() ) {
			return;
		}

		$plugins = $this->get_plugins();

		if ( ! empty( $plugins['incompatible'] ) ) {
			$this->render_notice(
				'error',
				__( 'AI agents can’t change orders', 'woocommerce' ),
				__( 'These active extensions don’t support order changes by AI agents. Deactivate them to let agents change orders.', 'woocommerce' ),
				$plugins['incompatible'],
				__( 'Not compatible', 'woocommerce' ),
				false
			);
			return;
		}

		$unaccepted = $this->unaccepted( $plugins['unknown'] );
		if ( ! empty( $unaccepted ) ) {
			$this->render_notice(
				'warning',
				__( 'AI agents can’t change orders', 'woocommerce' ),
				__( 'These active extensions haven’t confirmed that they support order changes by AI agents. You can turn order changes on anyway, but these extensions may not work as expected when an agent changes an order. Anything they add while the order is calculated, like fees or store credit, might not be applied, and other parts of them may not handle the change correctly.', 'woocommerce' ),
				$plugins['unknown'],
				__( 'Compatibility not declared', 'woocommerce' ),
				true
			);
			return;
		}

		if ( ! empty( $plugins['unknown'] ) ) {
			$this->render_notice(
				'info',
				__( 'AI agents can change orders', 'woocommerce' ),
				__( 'You turned order changes on anyway. These extensions may not work as expected when an agent changes an order. Anything they add while the order is calculated, like fees or store credit, might not be applied.', 'woocommerce' ),
				$plugins['unknown'],
				__( 'Compatibility not declared', 'woocommerce' ),
				false
			);
		}
	}

	/**
	 * Turn order changes on for the extensions that declared nothing, then go back to the settings page.
	 *
	 * @internal
	 */
	public function handle_accept(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change this setting.', 'woocommerce' ), 403 );
		}
		check_admin_referer( self::ACCEPT_ACTION );

		update_option( self::ACCEPTED_OPTION, $this->get_plugins()['unknown'], false );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=wc-settings' ) );
		exit;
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
	 * The undeclared extensions the merchant has not turned order changes on for.
	 *
	 * @param string[] $unknown Plugin IDs of the extensions that declared nothing.
	 * @return string[]
	 */
	private function unaccepted( array $unknown ): array {
		return array_values( array_diff( $unknown, (array) get_option( self::ACCEPTED_OPTION, array() ) ) );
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

	/**
	 * Print a notice with a list of extensions, and the "Turn on anyway" button when asked.
	 *
	 * @param string   $type    Notice type: error, warning or info.
	 * @param string   $title   Notice title.
	 * @param string   $message Notice text.
	 * @param string[] $plugins Plugin IDs.
	 * @param string   $state   What each listed extension declared.
	 * @param bool     $accept  Whether to show the button.
	 */
	private function render_notice( string $type, string $title, string $message, array $plugins, string $state, bool $accept ): void {
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?> woocommerce-staged-orders-notice">
			<p><strong><?php echo esc_html( $title ); ?></strong></p>
			<p><?php echo esc_html( $message ); ?></p>
			<ul style="list-style: disc; padding-inline-start: 2em;">
				<?php foreach ( $plugins as $plugin ) : ?>
					<li><strong><?php echo esc_html( $this->plugin_util->get_plugin_name( $plugin ) ); ?></strong> — <?php echo esc_html( $state ); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $accept ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACCEPT_ACTION ); ?>" />
					<?php wp_nonce_field( self::ACCEPT_ACTION ); ?>
					<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Turn on order changes anyway', 'woocommerce' ); ?></button></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
