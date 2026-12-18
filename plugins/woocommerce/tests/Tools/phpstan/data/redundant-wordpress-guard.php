<?php

function redundant_wordpress_guards( string $dynamic ): void {
	if ( function_exists( 'get_term_meta' ) ) {}
	if ( function_exists( '\wp_doing_ajax' ) ) {}
	if ( \function_exists( 'WP_Get_Environment_Type' ) ) {}
	$name = 'get_user_locale';
	if ( ! function_exists( $name ) ) {}

	if ( function_exists( 'get_current_screen' ) ) {}
	if ( function_exists( 'wp_hash' ) ) {}
	if ( function_exists( 'get_blog_details' ) ) {}
	if ( function_exists( 'wc_get_order' ) ) {}
	if ( function_exists( 'str_contains' ) ) {}
	if ( function_exists( $dynamic ) ) {}
	if ( function_exists( $dynamic ? 'get_term_meta' : 'wp_doing_ajax' ) ) {}
	if ( method_exists( 'WP_Query', 'get_term_meta' ) ) {}
}
