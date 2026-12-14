<?php
namespace Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage;

defined( 'ABSPATH' ) || exit;

/** Executes an explicit owner-scoped purge. Tables and other consumers' data survive. */
final class OwnerData {
	/** Uninstall can run for a plugin that was installed but never activated. */
	public static function tables_exist(): bool {
		global $wpdb;
		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	public static function delete( string $owner ): void {
		if ( ! self::tables_exist() ) {
			return;
		}
		global $wpdb;
		$contracts = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$plans = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_PLANS );
		$children = [ 'contract_items','contract_addresses','contract_meta','cycles','snapshots','contract_history' ];
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new \RuntimeException( 'Could not start the data-removal transaction.' );
		}
		try {
			foreach ( $children as $child ) {
				$table = SchemaInstaller::get_table_name( $child );
				if ( false === $wpdb->query( $wpdb->prepare( "DELETE child FROM $table child INNER JOIN $contracts parent ON parent.id=child.contract_id WHERE parent.extension_slug=%s", $owner ) ) ) {
					throw new \RuntimeException( 'Failed to remove subscription data.' );
				}
			}
			$meta = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_PLAN_META );
			foreach ( [
				"DELETE m FROM $meta m INNER JOIN $plans p ON p.id=m.plan_id WHERE p.extension_slug=%s",
				"DELETE FROM $contracts WHERE extension_slug=%s",
				"DELETE FROM $plans WHERE extension_slug=%s",
			] as $statement ) {
				if ( false === $wpdb->query( $wpdb->prepare( $statement, $owner ) ) ) { throw new \RuntimeException( 'Failed to remove owner records.' ); }
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) { throw new \RuntimeException( 'Could not commit the data removal.' ); }
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			throw $error;
		}
	}
}
