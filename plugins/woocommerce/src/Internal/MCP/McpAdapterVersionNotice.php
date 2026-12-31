<?php
/**
 * McpAdapterVersionNotice class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\MCP;

defined( 'ABSPATH' ) || exit;

/**
 * Tells store managers to update the MCP Adapter plugin when its version cannot run WooCommerce abilities correctly.
 *
 * The notice shows only after an MCP client has listed or called tools through the outdated adapter. A plugin can bundle
 * the adapter without serving MCP, and its store does not need the update. Adapters before 0.5.0 do not report tool
 * requests, so they always get the notice.
 *
 * MCP Adapter 0.7.2 prepares the ability input before it checks permissions. Older versions pass raw input
 * to the permission callbacks of WooCommerce abilities.
 *
 * Remove when MCP Adapter requires WordPress 7.2.
 *
 * @since 11.4.0
 */
class McpAdapterVersionNotice {

	/**
	 * The lowest MCP Adapter version that WooCommerce abilities support.
	 *
	 * @var string
	 */
	public const MIN_VERSION = '0.7.2';

	/**
	 * Name of the admin notice, used for dismissal.
	 *
	 * @var string
	 */
	public const NOTICE = 'mcp_adapter_outdated';

	/**
	 * Option set to 'yes' once an MCP client lists or calls tools through an outdated MCP Adapter.
	 *
	 * @var string
	 */
	public const IN_USE_OPTION = 'woocommerce_mcp_adapter_outdated_in_use';

	/**
	 * The first MCP Adapter version that fires the mcp_adapter_tools_list and mcp_adapter_pre_tool_call filters.
	 *
	 * @var string
	 */
	private const TOOL_FILTERS_VERSION = '0.5.0';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_notices', array( $this, 'handle_admin_notices' ) );
		add_filter( 'mcp_adapter_tools_list', array( $this, 'handle_mcp_adapter_tools_request' ) );
		add_filter( 'mcp_adapter_pre_tool_call', array( $this, 'handle_mcp_adapter_tools_request' ) );
	}

	/**
	 * Handle the mcp_adapter_tools_list and mcp_adapter_pre_tool_call filters.
	 *
	 * Records that the outdated adapter serves MCP clients. Clients can call a tool without listing tools first.
	 *
	 * @internal
	 *
	 * @param mixed $value The tools list or the tool arguments.
	 * @return mixed The value, unchanged.
	 */
	public function handle_mcp_adapter_tools_request( $value ) {
		if ( self::is_outdated( self::get_active_version() ) && 'yes' !== get_option( self::IN_USE_OPTION ) ) {
			update_option( self::IN_USE_OPTION, 'yes', true );
		}

		return $value;
	}

	/**
	 * Handle the admin_notices hook.
	 *
	 * @internal
	 */
	public function handle_admin_notices(): void {
		$version = self::get_active_version();
		if ( ! self::is_outdated( $version ) || ! self::is_in_use( (string) $version ) || ! current_user_can( 'manage_woocommerce' ) || \WC_Admin_Notices::user_has_dismissed_notice( self::NOTICE ) ) {
			return;
		}

		$loaded_by = self::get_adapter_plugin_name();
		if ( null !== $loaded_by ) {
			$message = sprintf(
				/* translators: 1: Required MCP Adapter version, 2: Plugin name, 3: Active MCP Adapter version. */
				__( 'WooCommerce abilities need MCP Adapter %1$s or later, but %2$s loads version %3$s. Update %2$s so MCP clients can keep using WooCommerce.', 'woocommerce' ),
				self::MIN_VERSION,
				$loaded_by,
				$version
			);
		} else {
			$message = sprintf(
				/* translators: 1: Required MCP Adapter version, 2: Active MCP Adapter version. */
				__( 'WooCommerce abilities need MCP Adapter %1$s or later, but another plugin loads version %2$s. Update the plugin that includes MCP Adapter so MCP clients can keep using WooCommerce.', 'woocommerce' ),
				self::MIN_VERSION,
				$version
			);
		}
		$message = esc_html( $message );

		if ( current_user_can( 'update_plugins' ) ) {
			$message .= sprintf( ' <a href="%1$s">%2$s</a>', esc_url( network_admin_url( 'plugins.php' ) ), esc_html__( 'Go to Plugins', 'woocommerce' ) );
		}

		$dismiss_url = wp_nonce_url(
			add_query_arg( 'wc-hide-notice', self::NOTICE ),
			'woocommerce_hide_notices_nonce',
			'_wc_notice_nonce'
		);

		echo wp_kses_post(
			'<div class="notice notice-warning is-dismissible">'
			. '<a class="woocommerce-message-close notice-dismiss" style="text-decoration: none;" href="' . esc_url( $dismiss_url ) . '" aria-label="' . esc_attr__( 'Dismiss this notice', 'woocommerce' ) . '"></a>'
			. '<p>' . $message . '</p>'
			. '</div>'
		);
	}

	/**
	 * Check whether MCP clients use the loaded MCP Adapter.
	 *
	 * @param string $version The active MCP Adapter version.
	 * @return bool True once a client listed or called tools, and always for adapters that cannot report it.
	 */
	private static function is_in_use( string $version ): bool {
		return version_compare( $version, self::TOOL_FILTERS_VERSION, '<' ) || 'yes' === get_option( self::IN_USE_OPTION );
	}

	/**
	 * Get the version of the loaded MCP Adapter class.
	 *
	 * A plugin that loads the adapter only on rest_api_init gets no notice, because admin pages never load the class.
	 *
	 * @return string|null The version, or null when no adapter is loaded.
	 */
	private static function get_active_version(): ?string {
		return class_exists( 'WP\MCP\Core\McpAdapter', false ) ? (string) constant( 'WP\MCP\Core\McpAdapter::VERSION' ) : null;
	}

	/**
	 * Get the name of the plugin whose folder holds the loaded MCP Adapter class.
	 *
	 * This is the MCP Adapter plugin itself, or a plugin that bundles the adapter as a library. The adapter defines
	 * WP_MCP_VERSION in both cases, so the constant cannot tell them apart.
	 *
	 * @return string|null The plugin name, or null when the class does not load from a regular plugin.
	 */
	private static function get_adapter_plugin_name(): ?string {
		// @phpstan-ignore-next-line class.notFound -- MCP Adapter is an optional plugin, and only a loaded class reaches this method.
		$file        = wp_normalize_path( (string) ( new \ReflectionClass( \WP\MCP\Core\McpAdapter::class ) )->getFileName() );
		$plugins_dir = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		if ( ! str_starts_with( $file, $plugins_dir ) || ! function_exists( 'get_plugins' ) ) {
			return null;
		}

		$slug = strtok( substr( $file, strlen( $plugins_dir ) ), '/' );

		return self::get_root_plugin_name( get_plugins( '/' . $slug ) );
	}

	/**
	 * Get the name of the only plugin whose main file sits at the root of a plugin folder.
	 *
	 * The get_plugins() result also holds plugin headers from subfolders, so those entries are skipped.
	 *
	 * @internal
	 *
	 * @param array $plugins The result of get_plugins() for one plugin folder, keyed by file path relative to that folder.
	 * @return string|null The plugin name, or null when the folder does not have exactly one root plugin file.
	 */
	public static function get_root_plugin_name( array $plugins ): ?string {
		$root = array_filter(
			$plugins,
			static fn( $path ) => false === strpos( (string) $path, '/' ),
			ARRAY_FILTER_USE_KEY
		);
		if ( 1 !== count( $root ) ) {
			return null;
		}
		$plugin = reset( $root );

		return empty( $plugin['Name'] ) ? null : (string) $plugin['Name'];
	}

	/**
	 * Check whether an MCP Adapter version is older than the version WooCommerce abilities support.
	 *
	 * @param string|null $version The active MCP Adapter version, or null when no adapter is loaded.
	 * @return bool
	 */
	public static function is_outdated( ?string $version ): bool {
		return null !== $version && version_compare( $version, self::MIN_VERSION, '<' );
	}
}
