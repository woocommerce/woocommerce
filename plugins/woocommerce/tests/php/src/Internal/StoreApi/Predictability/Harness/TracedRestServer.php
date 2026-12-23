<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

/**
 * A REST server that captures what it sends, as Spy_REST_Server does, and still sets the status through
 * status_header(), as WordPress's server does.
 */
class TracedRestServer extends \Spy_REST_Server {

	/**
	 * Captures the status and sets it as WordPress does.
	 *
	 * @param int $code HTTP status.
	 */
	public function set_status( $code ) {
		parent::set_status( $code );
		status_header( $code );
	}
}
