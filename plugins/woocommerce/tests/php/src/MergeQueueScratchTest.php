<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests;

/**
 * Merge queue scratch test. It passes alone and fails once the marker file
 * from another test PR is merged, so a group holding both is ejected.
 *
 * @package Automattic\WooCommerce\Tests
 */
class MergeQueueScratchTest extends \WC_Unit_Test_Case {

	/**
	 * @testdox The merge queue scratch marker file does not exist.
	 */
	public function test_marker_file_does_not_exist(): void {
		$this->assertFileDoesNotExist( __DIR__ . '/merge-queue-marker.txt' );
	}
}
