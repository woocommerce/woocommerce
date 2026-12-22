<?php
/**
 * StagedOrdersCompatibility class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities;

use Automattic\WooCommerce\Utilities\CallbackUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Refuses an order change by an agent when it would skip the code of an extension.
 *
 * A staged order fires woocommerce_staged_* actions in place of the usual order actions. A plugin that has a callback
 * on the usual action and none on the staged one has not adapted, so its code would not run.
 *
 * @since 11.5.0
 */
class StagedOrdersCompatibility {

	/**
	 * The error code of every refusal of an order change by an agent that the store owner can make in WP Admin instead.
	 * The error data's reason says why: skipped_callbacks or unsupported_code.
	 */
	public const ERROR_CODE = 'woocommerce_staged_orders_unsupported';

	/**
	 * Folders of the plugins that said they have nothing to do on a staged order, by usual action.
	 *
	 * @var array<string, string[]>
	 */
	private static array $nothing_to_do = array();

	/**
	 * Remember that a plugin has nothing to do on the staged action. A file outside the plugin folders is ignored.
	 *
	 * @param string $hook_name   Usual action.
	 * @param string $plugin_file A file of the plugin.
	 */
	public static function set_nothing_to_do( string $hook_name, string $plugin_file ): void {
		$folder = self::get_folder_of_file( $plugin_file );
		if ( null !== $folder ) {
			self::$nothing_to_do[ $hook_name ][] = $folder;
		}
	}

	/**
	 * Refuse the staged change when a plugin listens on the usual action, not on its staged action, and did not say it has nothing to do there. A callback with
	 * no known plugin, such as a snippet, counts as adapted only when the same callback is on both actions.
	 *
	 * @param string $hook_name Usual action that the staged action replaces.
	 * @throws \WC_Data_Exception When a callback would be skipped.
	 */
	public static function refuse_skipped_callbacks( string $hook_name ): void {
		$usual = self::get_callbacks( $hook_name );
		if ( empty( $usual ) ) {
			return;
		}
		$staged  = self::get_callbacks( 'woocommerce_staged_' . substr( $hook_name, strlen( 'woocommerce_' ) ) );
		$adapted = array_merge( array_filter( array_map( array( self::class, 'get_plugin_folder' ), $staged ) ), self::$nothing_to_do[ $hook_name ] ?? array() );
		$skipped = array_filter(
			array_diff_key( $usual, $staged ),
			static fn( $callback ) => ! in_array( self::get_plugin_folder( $callback ), $adapted, true )
		);
		if ( empty( $skipped ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A plain text message for a client.
		throw new \WC_Data_Exception(
			self::ERROR_CODE,
			sprintf(
				/* translators: %s: comma-separated list of extension names, or custom code on this store. */
				__( 'Nothing was changed. This store has code that does not support this order change by AI agents: %s. The store owner can make this change in WP Admin instead.', 'woocommerce' ),
				implode( ', ', array_unique( array_map( static fn( $callback ) => self::get_plugin_name( $callback ) ?? __( 'custom code on this store', 'woocommerce' ), $skipped ) ) )
			),
			409,
			array(
				'reason'    => 'skipped_callbacks',
				'hook'      => $hook_name,
				'callbacks' => array_map( array( CallbackUtil::class, 'get_callback_signature' ), array_values( $skipped ) ),
			)
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * The callbacks of an action, by the ID that WordPress gives each one.
	 *
	 * @param string $hook_name Action.
	 * @return array<string, callable>
	 */
	private static function get_callbacks( string $hook_name ): array {
		global $wp_filter;

		$callbacks = array();
		foreach ( $wp_filter[ $hook_name ]->callbacks ?? array() as $entries ) {
			$callbacks += array_column( array_map( static fn( $id, $entry ) => array( $id, $entry['function'] ), array_keys( $entries ), $entries ), 1, 0 );
		}
		return $callbacks;
	}

	/**
	 * Folder, or file, of the plugin that defines a callback. Null for a PHP function, evaluated code, a theme or WordPress.
	 *
	 * @param callable $callback Callback.
	 * @return string|null
	 */
	private static function get_plugin_folder( $callback ): ?string {
		try {
			$file = ( new \ReflectionFunction( \Closure::fromCallable( $callback ) ) )->getFileName();
		} catch ( \Throwable $e ) {
			return null;
		}

		return $file && false === strpos( $file, "eval()'d code" ) ? self::get_folder_of_file( $file ) : null;
	}

	/**
	 * Folder, or file, of the plugin that a file belongs to, or null when it is not in a plugin.
	 *
	 * @param string $file File path.
	 * @return string|null
	 */
	private static function get_folder_of_file( string $file ): ?string {
		$path = plugin_basename( $file );

		return trim( wp_normalize_path( $file ), '/' ) === $path ? null : strtok( $path, '/' );
	}

	/**
	 * Name of the plugin that defines a callback, or null when there is none.
	 *
	 * @param callable $callback Callback.
	 * @return string|null
	 */
	private static function get_plugin_name( $callback ): ?string {
		$folder = self::get_plugin_folder( $callback );
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( null === $folder ? array() : get_plugins() as $plugin_file => $data ) {
			if ( strtok( $plugin_file, '/' ) === $folder ) {
				return $data['Name'];
			}
		}
		return null;
	}
}
