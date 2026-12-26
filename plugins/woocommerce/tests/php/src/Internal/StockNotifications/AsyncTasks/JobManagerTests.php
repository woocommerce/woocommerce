<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\StockNotifications\AsyncTasks;

use Automattic\WooCommerce\Internal\StockNotifications\AsyncTasks\JobManager;

/**
 * JobManagerTests data tests.
 */
class JobManagerTests extends \WC_Unit_Test_Case {

	/**
	 * @var JobManager
	 */
	private $sut;

	/**
	 * @var \ReflectionProperty
	 */
	private $store_property;

	/**
	 * @var \ActionScheduler_Store|null
	 */
	private $original_store;

	/**
	 * Set up the test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new JobManager();

		// The test site still uses the hybrid store, which only checks pending actions for uniqueness.
		$this->store_property = new \ReflectionProperty( \ActionScheduler_Store::class, 'store' );
		$this->store_property->setAccessible( true );
		$this->original_store = $this->store_property->getValue();
		$this->store_property->setValue( null, new \ActionScheduler_DBStore() );
	}

	/**
	 * Tear down the test.
	 */
	public function tearDown(): void {
		$this->store_property->setValue( null, $this->original_store );
		parent::tearDown();
		WC()->queue()->cancel_all( JobManager::AS_JOB_SEND_STOCK_NOTIFICATIONS );
	}

	/**
	 * Test schedule_initial_job_for_product method.
	 */
	public function test_schedule_initial_job_for_product() {
		$product_id = 123;
		$this->sut->schedule_initial_job_for_product( $product_id );

		$this->assertNotFalse(
			WC()->queue()->get_next(
				JobManager::AS_JOB_SEND_STOCK_NOTIFICATIONS,
				array( 'product_id' => $product_id ),
				JobManager::AS_JOB_GROUP
			)
		);
	}

	/**
	 * Test schedule_initial_job_for_product method with a product that already has a job scheduled.
	 */
	public function test_schedule_initial_job_for_product_with_existing_job() {
		$product_id = 123;
		$result     = $this->sut->schedule_initial_job_for_product( $product_id );

		$this->assertTrue( $result );

		$result = $this->sut->schedule_initial_job_for_product( $product_id );

		$this->assertFalse( $result );
	}

	/**
	 * @testdox Should not queue another run while a run is $status.
	 * @testWith ["queued"]
	 *           ["sending"]
	 *
	 * @param string $status Whether the existing run is queued or sending.
	 */
	public function test_schedule_initial_job_for_product_with_active_run( string $status ): void {
		$this->assertTrue( $this->sut->schedule_initial_job_for_product( 123 ) );
		$action_ids = $this->get_send_action_ids();
		if ( 'sending' === $status ) {
			\ActionScheduler::store()->log_execution( $action_ids[0] );
		}

		$this->assertFalse( $this->sut->schedule_initial_job_for_product( 123 ) );
		$this->assertSame( $action_ids, $this->get_send_action_ids(), 'No second run should be queued.' );
	}

	/**
	 * @testdox Should queue a new run once the previous run is complete.
	 */
	public function test_schedule_initial_job_for_product_after_run_completes(): void {
		$this->assertTrue( $this->sut->schedule_initial_job_for_product( 123 ) );
		\ActionScheduler::store()->mark_complete( $this->get_send_action_ids()[0] );

		$this->assertTrue( $this->sut->schedule_initial_job_for_product( 123 ) );
	}

	/**
	 * @testdox Should queue the next batch while the current batch is sending.
	 */
	public function test_schedule_next_batch_for_product_while_sending(): void {
		$this->assertTrue( $this->sut->schedule_initial_job_for_product( 123 ) );
		\ActionScheduler::store()->log_execution( $this->get_send_action_ids()[0] );

		$this->assertTrue( $this->sut->schedule_next_batch_for_product( 123 ) );
	}

	/**
	 * Get the IDs of pending or running send actions.
	 *
	 * @return int[]
	 */
	private function get_send_action_ids(): array {
		$ids = as_get_scheduled_actions(
			array(
				'hook'   => JobManager::AS_JOB_SEND_STOCK_NOTIFICATIONS,
				'status' => array( \ActionScheduler_Store::STATUS_PENDING, \ActionScheduler_Store::STATUS_RUNNING ),
			),
			'ids'
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Test schedule_next_batch_for_product method.
	 */
	public function test_schedule_next_batch_for_product() {
		$product_id = 123;
		$this->sut->schedule_next_batch_for_product( $product_id );

		$this->assertNotFalse(
			WC()->queue()->get_next(
				JobManager::AS_JOB_SEND_STOCK_NOTIFICATIONS,
				array( 'product_id' => $product_id ),
				JobManager::AS_JOB_GROUP
			)
		);
	}

	/**
	 * Test schedule_next_batch_for_product method with a product that already has a job scheduled.
	 */
	public function test_schedule_next_batch_for_product_with_existing_job() {
		$product_id = 123;
		$this->sut->schedule_next_batch_for_product( $product_id );

		$result = $this->sut->schedule_next_batch_for_product( $product_id );

		$this->assertFalse( $result );
	}
}
