<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

use Automattic\WooCommerce\Internal\StoreApi\Predictability\Model;

/**
 * Serves the traced carts once per PHPUnit process and keeps what the checks read: the trace, the callback check's
 * findings at the end of each request, and the exchanges.
 */
class TracedRun {

	/**
	 * The run, once served.
	 *
	 * @var TracedRun|null
	 */
	private static $run = null;

	/**
	 * Recorder holding the trace.
	 *
	 * @var TraceRecorder
	 */
	public $recorder;

	/**
	 * Source scanner.
	 *
	 * @var SourceScanner
	 */
	public $scanner;

	/**
	 * The traced carts, with their exchanges.
	 *
	 * @var TracedCarts
	 */
	public $carts;

	/**
	 * The callback check's findings at the end of each request, merged.
	 *
	 * @var array<string, string>
	 */
	public $callback_findings = array();

	/**
	 * Serves the traced carts, or returns the run already served in this process.
	 *
	 * The run creates its store in the current test's transaction, which the test framework rolls back afterwards.
	 *
	 * @return TracedRun
	 */
	public static function get(): TracedRun {
		if ( ! self::$run ) {
			$run           = new self();
			$run->scanner  = new SourceScanner();
			$run->recorder = new TraceRecorder( $run->scanner );
			$run->carts    = new TracedCarts();
			$run->carts->create_store();
			$checks  = new Checks( ( new Model() )->get(), $run->scanner );
			$harness = new RequestHarness( $run->recorder );
			$harness->begin();
			try {
				$run->carts->run(
					$harness,
					function ( string $cart, string $label ) use ( $run, $checks ) {
						$run->callback_findings += $checks->callbacks( sprintf( 'the request "%s" for the cart "%s" ended', $label, $cart ) );
					}
				);
			} finally {
				$harness->end();
			}
			self::$run = $run;
		}
		return self::$run;
	}
}
