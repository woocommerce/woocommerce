<?php
/**
 * Tests for WC_Admin_Attributes.
 *
 * @package WooCommerce\Tests\Admin
 */

declare( strict_types = 1 );

require_once WC_ABSPATH . '/includes/admin/class-wc-admin-attributes.php';

/**
 * WC_Admin_Attributes tests.
 */
class WC_Admin_Attributes_Test extends WC_Unit_Test_Case {

	/**
	 * Created attribute IDs to remove after each test.
	 *
	 * @var int[]
	 */
	private array $attribute_ids = array();

	/**
	 * Test attribute counter for unique slugs.
	 *
	 * @var int
	 */
	private static int $attribute_counter = 0;

	/**
	 * Clean up test attributes and attribute caches.
	 */
	public function tearDown(): void {
		foreach ( $this->attribute_ids as $attribute_id ) {
			wc_delete_attribute( $attribute_id );
		}

		$this->attribute_ids = array();

		parent::tearDown();
	}

	/**
	 * @testdox add_attribute() renders default edit and delete row actions for attribute taxonomies.
	 *
	 * @covers WC_Admin_Attributes::add_attribute()
	 */
	public function test_add_attribute_renders_default_row_actions(): void {
		$attribute_id        = $this->create_test_attribute( 'test_attr_default' );
		$expected_delete_url = wp_nonce_url(
			add_query_arg( 'delete', $attribute_id, 'edit.php?post_type=product&amp;page=product_attributes' ),
			'woocommerce-delete-attribute_' . $attribute_id
		);

		$output         = $this->render_add_attribute_page();
		$decoded_output = html_entity_decode( $output, ENT_QUOTES );

		$this->assertStringContainsString( '<div class="row-actions">', $output, 'Attribute rows should include row actions.' );
		$this->assertStringContainsString( '<span class="edit"><a href=', $output, 'The edit action should be rendered as a row action.' );
		$this->assertStringContainsString( '<span class="delete"><a class="delete" href=', $output, 'The delete action should preserve the delete class.' );
		$this->assertStringContainsString( 'edit.php?post_type=product&page=product_attributes&edit=' . $attribute_id, $decoded_output, 'The edit action should target the attribute edit screen.' );
		$this->assertStringContainsString( 'href="' . esc_url( $expected_delete_url ) . '"', $output, 'The delete action should retain its attribute-specific nonce.' );
	}

	/**
	 * @testdox add_attribute() filters attribute taxonomy row actions.
	 *
	 * @covers WC_Admin_Attributes::add_attribute()
	 */
	public function test_add_attribute_filters_attribute_taxonomy_row_actions(): void {
		$attribute_id      = $this->create_test_attribute( 'test_attr_filter' );
		$captured_actions  = null;
		$captured_tax      = null;
		$captured_taxonomy = null;

		add_filter(
			'woocommerce_attribute_taxonomy_row_actions',
			function ( array $actions, object $tax, string $taxonomy ) use ( $attribute_id, &$captured_actions, &$captured_tax, &$captured_taxonomy ): array {
				if ( $attribute_id !== (int) $tax->attribute_id ) {
					return $actions;
				}

				$captured_actions  = $actions;
				$captured_tax      = $tax;
				$captured_taxonomy = $taxonomy;
				unset( $actions['delete'] );
				$actions['sync'] = '<a href="' . esc_url( 'https://example.test/sync-attribute' ) . '">Sync</a>';

				return $actions;
			},
			10,
			3
		);

		$output         = $this->render_add_attribute_page();
		$decoded_output = html_entity_decode( $output, ENT_QUOTES );

		$this->assertIsArray( $captured_actions, 'The row actions filter should run for the test attribute.' );
		$this->assertArrayHasKey( 'edit', $captured_actions, 'Default edit action should be filterable.' );
		$this->assertArrayHasKey( 'delete', $captured_actions, 'Default delete action should be filterable.' );
		$this->assertSame( $attribute_id, (int) $captured_tax->attribute_id, 'The filter should receive the current attribute taxonomy object.' );
		$this->assertSame( 'pa_test_attr_filter', $captured_taxonomy, 'The filter should receive the full taxonomy name.' );
		$this->assertStringContainsString(
			'<span class="sync"><a href="https://example.test/sync-attribute">Sync</a></span>',
			$output,
			'Custom filtered actions should render as row actions.'
		);
		$this->assertStringNotContainsString(
			'edit.php?post_type=product&page=product_attributes&delete=' . $attribute_id,
			$decoded_output,
			'Filtered default actions should be removable.'
		);
	}

	/**
	 * @testdox output() keeps the submitted values in the add form when the attribute cannot be created.
	 *
	 * @covers WC_Admin_Attributes::output()
	 */
	public function test_output_keeps_submitted_values_when_attribute_is_rejected(): void {
		$form = $this->submit_add_attribute_form(
			array(
				'attribute_label'   => 'Care "wash" instructions',
				'attribute_name'    => 'order',
				'attribute_public'  => '1',
				'attribute_type'    => 'swatch',
				'attribute_orderby' => 'id',
			)
		);

		$this->assertStringContainsString( 'reserved term', $form['error'], 'The reserved slug should be rejected.' );
		$this->assertSame( 'Care "wash" instructions', $form['name'], 'The name should be kept.' );
		$this->assertSame( 'order', $form['slug'], 'The slug should be kept.' );
		$this->assertTrue( $form['archives'], 'The archives checkbox should stay ticked.' );
		$this->assertSame( 'swatch', $form['type'], 'The type should be kept.' );
		$this->assertSame( 'id', $form['orderby'], 'The default sort order should be kept.' );
	}

	/**
	 * @testdox output() leaves the slug empty after an error when it was submitted empty.
	 *
	 * @covers WC_Admin_Attributes::output()
	 */
	public function test_output_does_not_fill_in_a_slug_that_was_not_submitted(): void {
		$form = $this->submit_add_attribute_form(
			array(
				'attribute_label' => 'Order',
				'attribute_name'  => '',
			)
		);

		$this->assertStringContainsString( 'reserved term', $form['error'], 'The slug derived from the name should be rejected.' );
		$this->assertSame( 'Order', $form['name'], 'The name should be kept.' );
		$this->assertSame( '', $form['slug'], 'The derived slug should not be filled in, so that it still follows the name.' );
	}

	/**
	 * @testdox output() shows a percent-encoded slug decoded after an error, as it appears in the error message.
	 *
	 * @covers WC_Admin_Attributes::output()
	 */
	public function test_output_decodes_a_rejected_percent_encoded_slug(): void {
		$this->create_test_attribute( 'цвет' );

		$form = $this->submit_add_attribute_form(
			array(
				'attribute_label' => 'Colour',
				'attribute_name'  => rawurlencode( 'цвет' ),
			)
		);

		$this->assertStringContainsString( '"цвет" is already in use', $form['error'], 'The duplicate slug should be rejected.' );
		$this->assertSame( 'цвет', $form['slug'], 'The slug should match the one in the error message.' );
	}

	/**
	 * @testdox output() shows an empty add form after the attribute is created, even if a previous attempt failed.
	 *
	 * @covers WC_Admin_Attributes::output()
	 */
	public function test_output_shows_empty_form_after_attribute_is_created(): void {
		$values = array(
			'attribute_label'   => 'Care instructions',
			'attribute_name'    => 'order',
			'attribute_public'  => '1',
			'attribute_type'    => 'swatch',
			'attribute_orderby' => 'id',
		);
		$this->submit_add_attribute_form( $values );

		$form                  = $this->submit_add_attribute_form( array_merge( $values, array( 'attribute_name' => 'care' ) ) );
		$this->attribute_ids[] = wc_attribute_taxonomy_id_by_name( 'care' );

		$this->assertSame( '', $form['error'], 'The attribute should be created.' );
		$this->assertSame( '', $form['name'], 'The name should be empty.' );
		$this->assertSame( '', $form['slug'], 'The slug should be empty.' );
		$this->assertFalse( $form['archives'], 'The archives checkbox should not be ticked.' );
		$this->assertSame( 'select', $form['type'], 'The type should be the default.' );
		$this->assertSame( 'menu_order', $form['orderby'], 'The sort order should be the default.' );
	}

	/**
	 * Submits the add attribute form and reads the form that is rendered in response.
	 *
	 * @param array<string,string> $values Submitted field values.
	 * @return array{error: string, name: string, slug: string, archives: bool, type: string, orderby: string}
	 */
	private function submit_add_attribute_form( array $values ): array {
		add_filter( 'product_attributes_type_selector', array( $this, 'add_swatch_attribute_type' ) );

		$_POST    = wp_slash( array_merge( $values, array( 'add_new_attribute' => 'Add attribute' ) ) );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'woocommerce-add-new_attribute' ) );

		ob_start();
		WC_Admin_Attributes::output();
		$html = (string) ob_get_clean();

		$document = new DOMDocument();
		$errors   = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $errors );
		$xpath = new DOMXPath( $document );

		return array(
			'error'    => $xpath->evaluate( 'string(//*[@id="woocommerce_errors"])' ),
			'name'     => $xpath->evaluate( 'string(//input[@id="attribute_label"]/@value)' ),
			'slug'     => $xpath->evaluate( 'string(//input[@id="attribute_name"]/@value)' ),
			'archives' => $xpath->evaluate( 'boolean(//input[@id="attribute_public"]/@checked)' ),
			'type'     => $this->get_selected_option( $xpath, 'attribute_type' ),
			'orderby'  => $this->get_selected_option( $xpath, 'attribute_orderby' ),
		);
	}

	/**
	 * Registers a custom attribute type, which makes the type dropdown visible.
	 *
	 * @param array<string,string> $types Attribute types.
	 * @return array<string,string>
	 */
	public function add_swatch_attribute_type( array $types ): array {
		$types['swatch'] = 'Swatch';

		return $types;
	}

	/**
	 * Gets the value a browser would select in a dropdown, which is the first option when none is marked as selected.
	 *
	 * @param DOMXPath $xpath     Rendered page.
	 * @param string   $select_id ID of the select element.
	 * @return string
	 */
	private function get_selected_option( DOMXPath $xpath, string $select_id ): string {
		$selected = $xpath->evaluate( "string(//select[@id='$select_id']/option[@selected]/@value)" );

		return '' !== $selected ? $selected : $xpath->evaluate( "string(//select[@id='$select_id']/option[1]/@value)" );
	}

	/**
	 * Creates a global product attribute for the admin table.
	 *
	 * @param string $slug Attribute slug.
	 * @return int Created attribute ID.
	 */
	private function create_test_attribute( string $slug = '' ): int {
		++self::$attribute_counter;

		$slug         = '' === $slug ? 'test_attr_' . self::$attribute_counter : $slug;
		$attribute_id = wc_create_attribute(
			array(
				'name' => 'Test attribute ' . self::$attribute_counter,
				'slug' => $slug,
			)
		);

		$this->assertIsInt( $attribute_id, 'Test attribute should be created.' );
		$this->attribute_ids[] = $attribute_id;

		return $attribute_id;
	}

	/**
	 * Renders the add attribute admin page.
	 *
	 * @return string Rendered HTML.
	 */
	private function render_add_attribute_page(): string {
		ob_start();
		WC_Admin_Attributes::add_attribute();
		return (string) ob_get_clean();
	}
}
