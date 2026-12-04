<?php

declare( strict_types=1 );

/**
 * Class WC_Admin_Status_Theme_Version_Notice_Test.
 *
 * Covers the update notices in the Theme section of the system status report.
 */
class WC_Admin_Status_Theme_Version_Notice_Test extends WC_Unit_Test_Case {

	/**
	 * Log in as an administrator, who can read the report's REST data, and block outgoing HTTP so rendering stays offline.
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'pre_http_request', array( $this, 'block_http' ) );
		require_once WC_ABSPATH . 'includes/admin/class-wc-admin-status.php';
	}

	/**
	 * Remove the HTTP filter and the theme info cache seeded by the test.
	 */
	public function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'block_http' ) );
		delete_transient( 'wc_system_status_theme_info' );
		parent::tearDown();
	}

	/**
	 * @return WP_Error
	 */
	public function block_http() {
		return new WP_Error( 'http_blocked', 'HTTP is blocked in this test.' );
	}

	/**
	 * @testdox The active theme's version row shows an update notice only when a newer version is known.
	 *
	 * @dataProvider data_theme_versions
	 *
	 * @param string $version        Installed version.
	 * @param string $version_latest Latest version, '0' when unknown.
	 * @param string $expected       Text the version cell must show.
	 */
	public function test_active_theme_version_row( string $version, string $version_latest, string $expected ) {
		$html = $this->render_report_with_theme_info(
			array(
				'version'        => $version,
				'version_latest' => $version_latest,
			)
		);

		$this->assertSame( $expected, $this->get_theme_row( $html, 'Version' ) );
	}

	/**
	 * @return array[]
	 */
	public function data_theme_versions(): array {
		return array(
			'unknown latest, non-numeric version' => array( 'dev', '0', 'dev' ),
			'unknown latest, numeric version'     => array( '1.0', '0', '1.0' ),
			'newer version known'                 => array( '1.0', '99.0.0', '1.0 (update to version 99.0.0 is available)' ),
			'up to date'                          => array( '99.0.0', '99.0.0', '99.0.0' ),
		);
	}

	/**
	 * @testdox The parent theme's version row shows an update notice only when a newer version is known.
	 *
	 * @dataProvider data_parent_theme_versions
	 *
	 * @param string $parent_version        Installed parent version.
	 * @param string $parent_version_latest Latest parent version, '0' when unknown.
	 * @param string $expected              Text the parent version cell must show.
	 */
	public function test_parent_theme_version_row( string $parent_version, string $parent_version_latest, string $expected ) {
		$html = $this->render_report_with_theme_info(
			array(
				'is_child_theme'        => true,
				'parent_name'           => 'Parent',
				'parent_version'        => $parent_version,
				'parent_version_latest' => $parent_version_latest,
			)
		);

		$this->assertSame( $expected, $this->get_theme_row( $html, 'Parent Theme Version' ) );
	}

	/**
	 * @return array[]
	 */
	public function data_parent_theme_versions(): array {
		return array(
			'unknown latest, non-numeric version' => array( 'dev', '0', 'dev' ),
			'newer version known'                 => array( '1.0', '99.0.0', '1.0 – 99.0.0 is available' ),
		);
	}

	/**
	 * Render the status report with the theme info cache overridden by $overrides.
	 *
	 * @param array $overrides Theme info fields to replace.
	 * @return string The report HTML.
	 */
	private function render_report_with_theme_info( array $overrides ): string {
		$theme_info = ( new WC_REST_System_Status_V2_Controller() )->get_theme_info();
		set_transient( 'wc_system_status_theme_info', array_merge( $theme_info, $overrides ), HOUR_IN_SECONDS );

		if ( ! class_exists( 'WC_Plugin_Updates' ) ) {
			include_once WC_ABSPATH . 'includes/admin/plugin-updates/class-wc-plugin-updates.php';
		}

		// WC_Admin_Status::status_report() uses include_once, so it renders the view once per process; the view calls self:: methods of WC_Admin_Status.
		$render_view = Closure::bind(
			static function () {
				include WC_ABSPATH . 'includes/admin/views/html-admin-page-status-report.php';
			},
			null,
			WC_Admin_Status::class
		);

		ob_start();
		$render_view();
		return (string) ob_get_clean();
	}

	/**
	 * Text of the value cell in the Theme section row labelled $label.
	 *
	 * @param string $html  The report HTML.
	 * @param string $label The row's data-export-label.
	 * @return string
	 */
	private function get_theme_row( string $html, string $label ): string {
		$theme_section = strstr( $html, 'data-export-label="Theme"' );
		$this->assertNotFalse( $theme_section, 'The report has no Theme section.' );

		$pattern = '#<td data-export-label="' . preg_quote( $label, '#' ) . '">.*?</td>.*?</td>\s*<td>(.*?)</td>#s';
		$this->assertSame( 1, preg_match( $pattern, $theme_section, $matches ), "The Theme section has no $label row." );

		return trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $matches[1] ), ENT_QUOTES, 'UTF-8' ) ) );
	}
}
