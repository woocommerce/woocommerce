<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

use Automattic\WooCommerce\Internal\StoreApi\Predictability\Model;
use PHPUnit\Framework\TestCase;

/**
 * Serves the traced carts once per PHPUnit process and keeps what the checks read: the trace, the callback check's
 * findings at the end of each request, and the exchanges.
 *
 * It serves them only in a test that runs in a PHP process of its own, so function statics, caches and callbacks
 * that other tests left behind do not reach the trace.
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
	 * @param TestCase $test The test that reads the run. It must run in a process of its own: annotate it with
	 *                       "@runInSeparateProcess" and "@preserveGlobalState disabled".
	 * @return TracedRun
	 * @throws \LogicException When the test does not run in a process of its own.
	 */
	public static function get( TestCase $test ): TracedRun {
		if ( ! $test->isInIsolation() ) {
			throw new \LogicException( sprintf( '%s reads the traced carts, which are served only in a process of its own. Annotate it with @runInSeparateProcess and @preserveGlobalState disabled.', esc_html( $test->getName() ) ) );
		}
		// PHPUnit sends a failure back from the process serialized, stack trace included. Without arguments, the
		// trace leaves out the test case, whose saved block types hold closures that cannot be serialized.
		ini_set( 'zend.exception_ignore_args', '1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Only in the test's own process.
		if ( ! self::$run ) {
			$run           = new self();
			$run->scanner  = new SourceScanner();
			$run->recorder = new TraceRecorder( $run->scanner );
			$run->carts    = new TracedCarts();
			$run->carts->create_store();
			// WordPress built its permalink structures at bootstrap, before the store set pretty permalinks.
			$GLOBALS['wp_rewrite']->init();
			foreach ( get_post_types( array(), 'objects' ) as $post_type ) {
				$post_type->add_rewrite_rules();
			}
			$checks  = new Checks( ( new Model() )->get(), $run->scanner );
			$harness = new RequestHarness( $run->recorder, true );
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
