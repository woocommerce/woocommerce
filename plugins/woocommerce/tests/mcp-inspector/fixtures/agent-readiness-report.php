<?php
/**
 * An agent readiness report, made in this request rather than by the background scan the abilities queue.
 *
 * @package WooCommerce\Tests\McpInspector
 */

declare( strict_types = 1 );

use Automattic\WooCommerce\Internal\AgentReadiness\AgentReadiness;

/**
 * @return array{generated_at: string, products: int}
 */
return static function (): array {
	$report = wc_get_container()->get( AgentReadiness::class )->refresh_report();

	return array(
		'generated_at' => $report['generated_at'],
		'products'     => $report['products'],
	);
};
