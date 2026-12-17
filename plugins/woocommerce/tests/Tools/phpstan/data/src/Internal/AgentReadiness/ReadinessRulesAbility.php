<?php

namespace Fixtures\AbilityRules\Readiness;

function readiness_ability( int $id ): void {
	new \WP_Error( 'woocommerce_ability_agent_readiness_product_not_found' );
	new \WP_Error( 'woocommerce_agent_readiness_product_not_found' );
	update_post_meta( $id, 'key', 'value' );
}
