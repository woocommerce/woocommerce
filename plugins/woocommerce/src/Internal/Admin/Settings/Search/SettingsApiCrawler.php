<?php
/**
 * SettingsApiCrawler class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use WC_Settings_API;

defined( 'ABSPATH' ) || exit;

/**
 * Builds search entries from the objects that declare their settings as form fields:
 * payment gateways, emails, integrations and shipping methods with global settings.
 */
class SettingsApiCrawler {

	/**
	 * Build the entries for the settings screens of all the form fields objects.
	 *
	 * @since 11.5.0
	 *
	 * @param array<string, string> $tabs Tabs of the settings screen: plain text labels keyed by tab id.
	 * @return array[] Entries as built by SearchEntries::create().
	 */
	public function crawl( array $tabs ): array {
		$families = array(
			'checkout'    => function (): array {
				return WC()->payment_gateways()->payment_gateways();
			},
			'email'       => function (): array {
				return WC()->mailer()->get_emails();
			},
			'integration' => function (): array {
				return WC()->integrations ? WC()->integrations->get_integrations() : array();
			},
			'shipping'    => function (): array {
				return array_filter(
					WC()->shipping()->get_shipping_methods(),
					function ( $method ): bool {
						return is_callable( array( $method, 'has_settings' ) ) && $method->has_settings();
					}
				);
			},
		);

		$entries = array();
		foreach ( $families as $tab => $get_objects ) {
			if ( ! isset( $tabs[ $tab ] ) ) {
				continue;
			}

			$tab_crumb = array(
				'label' => $tabs[ $tab ],
				'url'   => SearchEntries::get_url( $tab ),
			);

			try {
				foreach ( $get_objects() as $key => $instance ) {
					if ( $instance instanceof WC_Settings_API ) {
						// Emails are addressed by their key in the emails list, the others by their id.
						$section = strtolower( 'email' === $tab ? (string) $key : (string) $instance->id );
						array_push( $entries, ...$this->crawl_object( $instance, $tab, $section, $tab_crumb ) );
					}
				}
			} catch ( \Throwable $e ) {
				wc_get_logger()->debug(
					sprintf( 'Settings search could not read the form fields of tab "%1$s": %2$s', $tab, $e->getMessage() ),
					array( 'source' => 'settings-search' )
				);
			}
		}

		return $entries;
	}

	/**
	 * Build the entries for one object: a section for its screen and a setting for each of its fields.
	 *
	 * @param WC_Settings_API $instance  A payment gateway, email, integration or shipping method.
	 * @param string          $tab       The tab id.
	 * @param string          $section   The section id of the object's screen.
	 * @param array           $tab_crumb Breadcrumb item of the tab.
	 * @return array[]
	 */
	private function crawl_object( WC_Settings_API $instance, string $tab, string $section, array $tab_crumb ): array {
		$title = SearchEntries::clean_text(
			is_callable( array( $instance, 'get_method_title' ) ) ? $instance->get_method_title() : ( is_callable( array( $instance, 'get_title' ) ) ? $instance->get_title() : '' )
		);
		if ( '' === $title || '' === $section ) {
			return array();
		}

		$description = SearchEntries::clean_text(
			is_callable( array( $instance, 'get_method_description' ) ) ? $instance->get_method_description() : ( is_callable( array( $instance, 'get_description' ) ) ? $instance->get_description() : '' )
		);
		$source      = SettingsPagesCrawler::get_source( $instance );
		$crumbs      = array(
			$tab_crumb,
			array(
				'label' => $title,
				'url'   => SearchEntries::get_url( $tab, $section ),
			),
		);

		$entries = array(
			SearchEntries::create(
				array(
					'kind'        => SearchEntries::KIND_SECTION,
					'id'          => $section,
					'tab'         => $tab,
					'section'     => $section,
					'title'       => $title,
					'description' => $description,
					'url'         => SearchEntries::get_url( $tab, $section ),
					'breadcrumb'  => $crumbs,
					'source'      => $source,
				)
			),
		);

		$group_crumb = null;
		$fields      = $instance->get_form_fields();
		foreach ( is_array( $fields ) ? $fields : array() as $key => $field ) {
			$type        = is_array( $field ) ? ( $field['type'] ?? 'text' ) : null;
			$field_title = is_array( $field ) ? SearchEntries::clean_text( $field['title'] ?? '' ) : '';
			if ( 'hidden' === $type || '' === $field_title || false === ( $field['searchable'] ?? true ) ) {
				continue;
			}

			$id                = $instance->get_field_key( (string) $key );
			$url               = SearchEntries::get_url( $tab, $section, $id );
			$field_description = SearchEntries::clean_text( $field['description'] ?? '' );
			$tip               = '';
			if ( true === ( $field['desc_tip'] ?? false ) ) {
				$tip               = $field_description;
				$field_description = '';
			} elseif ( is_string( $field['desc_tip'] ?? null ) ) {
				$tip = SearchEntries::clean_text( $field['desc_tip'] );
			}

			// The text next to a checkbox says more than its title, which is usually "Enable/Disable".
			$label = 'checkbox' === $type ? SearchEntries::clean_text( $field['label'] ?? '' ) : '';
			if ( '' !== $label ) {
				$tip               = '' === $tip ? $field_description : $tip;
				$field_description = $label;
			}

			$self_crumb = array(
				'label' => $field_title,
				'url'   => $url,
			);
			$is_group   = 'title' === $type;
			if ( $is_group ) {
				$group_crumb = $self_crumb;
			}

			$entries[] = SearchEntries::create(
				array(
					'kind'        => $is_group ? SearchEntries::KIND_GROUP : SearchEntries::KIND_SETTING,
					'id'          => $id,
					'tab'         => $tab,
					'section'     => $section,
					'title'       => $field_title,
					'description' => $field_description,
					'tip'         => $tip,
					'keywords'    => SearchEntries::clean_keywords( $field['search_keywords'] ?? null ),
					'url'         => $url,
					'breadcrumb'  => array_merge( $crumbs, $group_crumb && ! $is_group ? array( $group_crumb ) : array(), array( $self_crumb ) ),
					'source'      => $source,
				)
			);
		}

		return $entries;
	}
}
