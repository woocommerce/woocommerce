<?php
/**
 * A single product page, for tests run in a separate process.
 *
 * @package automattic/woocommerce-analytics
 */

/**
 * Mock is_product function: on a single product page.
 *
 * @return bool
 */
function is_product() {
	return true;
}

/**
 * Mock WC_Product class: an id, a type and child ids.
 */
class WC_Product {
	/**
	 * Product id.
	 *
	 * @var int
	 */
	private $id;

	/**
	 * Product type.
	 *
	 * @var string
	 */
	private $type;

	/**
	 * Child product ids.
	 *
	 * @var int[]
	 */
	private $children;

	/**
	 * Constructor.
	 *
	 * @param int    $id       Product id.
	 * @param string $type     Product type.
	 * @param int[]  $children Child product ids.
	 */
	public function __construct( $id, $type = 'simple', $children = array() ) {
		$this->id       = $id;
		$this->type     = $type;
		$this->children = $children;
	}

	/**
	 * Product id.
	 *
	 * @return int
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Whether the product is of a type.
	 *
	 * @param string $type Type.
	 * @return bool
	 */
	public function is_type( $type ) {
		return $type === $this->type;
	}

	/**
	 * Child product ids, as WooCommerce returns them.
	 *
	 * @return string[]
	 */
	public function get_children() {
		return array_map( 'strval', $this->children );
	}
}
