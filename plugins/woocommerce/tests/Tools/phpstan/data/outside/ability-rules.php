<?php

namespace Fixtures\AbilityRules;

function outside_abilities( int $id ): void {
	new \WP_Error( 'woocommerce_product_not_found' );
	update_post_meta( $id, 'key', 'value' );
}
