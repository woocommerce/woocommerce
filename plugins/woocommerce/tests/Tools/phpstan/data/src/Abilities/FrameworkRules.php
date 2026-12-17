<?php

namespace Fixtures\AbilityRules\Framework;

function framework( int $id ): void {
	new \WP_Error( 'woocommerce_ability_after_complete_failed' );
	new \WP_Error( 'woocommerce_after_complete_failed' );
	update_post_meta( $id, 'key', 'value' );
}
