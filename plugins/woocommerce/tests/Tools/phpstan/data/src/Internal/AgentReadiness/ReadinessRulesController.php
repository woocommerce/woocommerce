<?php

namespace Fixtures\AbilityRules\Readiness;

function readiness_controller( int $id ): void {
	new \WP_Error( 'woocommerce_ucp_not_changed' );
	update_post_meta( $id, 'key', 'value' );
}
