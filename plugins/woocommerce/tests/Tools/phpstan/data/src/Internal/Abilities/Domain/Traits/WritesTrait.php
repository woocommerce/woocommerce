<?php

namespace Fixtures\AbilityRules;

trait WritesTrait {
	public function write( int $id ): void {
		update_post_meta( $id, 'key', 'value' );
	}
}
