<?php
/**
 * Mock WC_Product class for testing.
 *
 * @package automattic/woocommerce-analytics
 */

if ( ! class_exists( 'WC_Product' ) ) {
	/**
	 * Mock WC_Product class for testing.
	 */
	class WC_Product {
		/**
		 * Product ID.
		 *
		 * @var int
		 */
		private $id;

		/**
		 * Constructor.
		 *
		 * @param int $id Product ID.
		 */
		public function __construct( $id = 0 ) {
			$this->id = (int) $id;
		}

		/**
		 * Get the product ID.
		 *
		 * @return int
		 */
		public function get_id() {
			return $this->id;
		}
	}
}
