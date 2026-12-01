<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\AgentReadiness;

defined( 'ABSPATH' ) || exit;

/**
 * The "Features for AI assistants" feature: one switch on the Features page for a bundle of experimental
 * ways for AI assistants to read the store, with a checkbox for each experiment under it.
 *
 * @since 11.5.0
 */
final class AiAssistantExperiments {

	/**
	 * Feature slug used with FeaturesController.
	 */
	public const FEATURE_NAME = 'ai_assistant_experiments';

	/**
	 * User meta that records the user dismissed the notice on AI tools.
	 */
	public const NOTICE_DISMISSED_META = 'woocommerce_ai_assistant_experiments_notice_dismissed';

	/**
	 * Experiment that relies on the store's AI training choice.
	 */
	public const AI_TRAINING_NOTICES = 'ai_training_notices';

	/**
	 * Each experiment's checkbox under the Features page row: its label, and a hint about server load or
	 * settings it uses, if any.
	 *
	 * @return array<string, array{0:string,1:string}> Label and hint, keyed by experiment slug.
	 */
	public static function get_checkboxes(): array {
		return array(
			'webmcp'                  => array( __( 'WebMCP on store forms', 'woocommerce' ), '' ),
			'markdown_pages'          => array( __( 'Markdown versions of pages', 'woocommerce' ), __( 'Can add server load on busy stores.', 'woocommerce' ) ),
			'llms_full_txt'           => array( __( 'Full-content llms.txt', 'woocommerce' ), __( 'Can be slow to build for large catalogs.', 'woocommerce' ) ),
			'markdown_sitemap'        => array( __( 'Markdown sitemap and AI catalog', 'woocommerce' ), '' ),
			self::AI_TRAINING_NOTICES => array(
				__( 'AI training notices', 'woocommerce' ),
				sprintf(
					/* translators: %1$s: opening link tag, %2$s: closing link tag. */
					__( 'Uses your %1$sAI training choice%2$s.', 'woocommerce' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=site-visibility' ) ) . '">',
					'</a>'
				),
			),
		);
	}

	/**
	 * The option that keeps one experiment on, under the main switch. On by default.
	 *
	 * @param string $slug Experiment slug.
	 */
	public static function option_name( string $slug ): string {
		return 'woocommerce_feature_' . self::FEATURE_NAME . '_' . $slug;
	}

	/**
	 * The checkboxes under the Features page row, one per experiment, shown only while the main switch is on.
	 * An experiment another plugin already provides is greyed out and unticked, says so instead of showing its
	 * hint, and isn't saved, so the merchant's choice comes back once the other plugin is gone.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_sub_settings(): array {
		$checkboxes = self::get_checkboxes();
		$last       = array_key_last( $checkboxes );
		$settings   = array();
		foreach ( $checkboxes as $slug => $checkbox ) {
			$provided   = static fn(): bool => in_array( $slug, self::get_provided_elsewhere(), true );
			$settings[] = array(
				'type'            => 'checkbox',
				'id'              => self::option_name( $slug ),
				'desc'            => $checkbox[0],
				'desc_tip'        => static fn() => $provided() ? __( 'Another plugin already provides this.', 'woocommerce' ) : $checkbox[1],
				'disabled'        => $provided,
				'fixed_value'     => static fn() => $provided() ? 'no' : null,
				// A disabled checkbox isn't posted, so saving would store "no" over the merchant's choice.
				'is_option'       => static fn(): bool => ! $provided(),
				'default'         => 'yes',
				// The Features page calls callable values before rendering, and 'end' is a PHP function, so it's wrapped.
				'checkboxgroup'   => $last === $slug ? static fn(): string => 'end' : '',
				'show_if_checked' => 'yes',
				'autoload'        => false,
			);
		}
		return $settings;
	}

	/**
	 * The experiments another plugin already provides, by slug, from the last AI shopping health check.
	 *
	 * @return array<int, string>
	 */
	public static function get_provided_elsewhere(): array {
		$report = get_option( AgentReadiness::REPORT_OPTION );
		$items  = is_array( $report ) && is_array( $report['declared'] ?? null ) ? $report['declared'] : array();
		$found  = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) && true === ( $item['found'] ?? null ) ) {
				$found[] = (string) ( $item['id'] ?? '' );
			}
		}
		return array_keys( array_filter( self::get_detected_items(), static fn( array $ids ): bool => array() !== array_intersect( $ids, $found ) ) );
	}

	/**
	 * The AI shopping health items (DeclaredToAgents ids) that show another plugin already provides each
	 * experiment. Finding any of them means the experiment steps aside.
	 *
	 * @return array<string, array<int, string>> Item ids, keyed by experiment slug.
	 */
	public static function get_detected_items(): array {
		return array(
			'webmcp'                  => array( 'webmcp-forms-schema' ),
			'markdown_pages'          => array( 'markdown-pages' ),
			'llms_full_txt'           => array( 'llms-full' ),
			'markdown_sitemap'        => array( 'sitemap-md' ),
			self::AI_TRAINING_NOTICES => array( 'ai-txt', 'tdmrep' ),
		);
	}
}
