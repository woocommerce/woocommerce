<?php
/**
 * Settings that the settings API and abilities can use, but that no settings page renders as a field.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Settings;

/**
 * Registers options that merchants change in custom screens instead of settings page fields.
 *
 * A settings page renders every field it declares, so these are added to the registered group only.
 */
class HeadlessSettings {

	/**
	 * Adds the fields to their settings groups.
	 *
	 * @internal
	 */
	final public function init(): void {
		// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_filter( 'woocommerce_settings-site-visibility', array( $this, 'add_site_visibility_settings' ) );
		add_filter( 'woocommerce_settings-general', array( $this, 'add_general_settings' ) );
		// phpcs:enable WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * The private link options stay out, because the link gives access to a hidden store.
	 *
	 * @internal
	 *
	 * @param mixed $settings Registered settings of the group.
	 * @return array
	 */
	public function add_site_visibility_settings( $settings ): array {
		$settings   = is_array( $settings ) ? $settings : array();
		$settings[] = $this->get_checkbox(
			'woocommerce_coming_soon',
			__( 'Coming soon mode', 'woocommerce' ),
			__( 'When on, visitors see a coming soon page instead of the store. Turn it off to launch the store and make it public. This covers WooCommerce\'s own coming soon mode only, so a host or another plugin can still hide the site.', 'woocommerce' )
		);
		$settings[] = $this->get_checkbox(
			'woocommerce_store_pages_only',
			__( 'Apply coming soon mode to store pages only', 'woocommerce' ),
			__( 'When on, coming soon mode hides only the store pages. When off, it hides the whole site. It has no effect while coming soon mode is off.', 'woocommerce' )
		);
		return $settings;
	}

	/**
	 * The tax setup task offers this choice on the Home screen.
	 *
	 * @internal
	 *
	 * @param mixed $settings Registered settings of the group.
	 * @return array
	 */
	public function add_general_settings( $settings ): array {
		$settings   = is_array( $settings ) ? $settings : array();
		$settings[] = $this->get_checkbox(
			'woocommerce_no_sales_tax',
			__( 'No sales tax', 'woocommerce' ),
			__( 'When on, records that the store doesn\'t charge sales tax, which completes the tax setup task. It doesn\'t stop tax calculation, so turn off woocommerce_calc_taxes in the same update.', 'woocommerce' )
		);
		return $settings;
	}

	/**
	 * Defaults to off, which is how a missing option behaves for each of these settings.
	 *
	 * @param string $id          Setting and option name.
	 * @param string $label       Setting label.
	 * @param string $description What on and off mean, which agents read to pick the setting.
	 * @return array
	 */
	private function get_checkbox( string $id, string $label, string $description ): array {
		return array(
			'id'          => $id,
			'option_key'  => $id,
			'label'       => $label,
			'description' => $description,
			'type'        => 'checkbox',
			'default'     => 'no',
			'abilities'   => array(
				'read'  => true,
				'write' => true,
			),
		);
	}
}
