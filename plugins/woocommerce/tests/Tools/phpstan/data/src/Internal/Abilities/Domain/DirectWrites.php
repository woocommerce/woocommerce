<?php

namespace Fixtures\AbilityRules;

function direct_writes( \WC_Product $product, int $id ): void {
	global $wpdb;

	update_post_meta( $id, 'key', 'value' );
	\delete_user_meta( $id, 'key' );
	wp_update_post( array( 'ID' => $id ) );
	$wpdb->query( 'DELETE FROM table' );
	$wpdb->insert( 'table', array() );
	$wpdb->get_var( 'SELECT 1' );
	update_option( 'key', 'value' );
	get_post_meta( $id, 'key', true );
	$product->update_meta_data( 'key', 'value' );
	$product->save();
	wp_delete_post( $id, true );
	wp_trash_post( $id );
	update_metadata( 'post', $id, 'key', 'value' );
}

function wpdb_named_object( \WC_Product $wpdb ): void {
	$wpdb->delete( true );
}

interface DatabaseAdapter {
	public function delete( string $table ): void;
}

function wpdb_union( \wpdb|DatabaseAdapter $db ): void {
	$db->delete( 'table' );
}
