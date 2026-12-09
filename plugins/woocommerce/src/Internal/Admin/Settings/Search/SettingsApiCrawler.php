<?php
/**
 * SettingsApiCrawler class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Enums\SettingsSearchResultKind;
use WC_Settings_API;

defined( 'ABSPATH' ) || exit;

/**
 * Builds search entries from the objects that declare their settings as form fields:
 * payment gateways, emails, integrations and shipping methods with global settings.
 *
 * A field can have a 'search_keywords' key, see SettingsPagesCrawler.
 */
class SettingsApiCrawler {

	/**
	 * Whether reading an object failed, so that what was collected is not complete.
	 *
	 * @var bool
	 */
	private bool $has_failed = false;

	/**
	 * Check if reading an object has failed since this crawler was created.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function has_failed(): bool {
		return $this->has_failed;
	}

	/**
	 * Build the entries for the settings screens of all the form fields objects.
	 *
	 * @since 11.6.0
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
				return WC()->shipping()->get_shipping_methods();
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

			$objects = $this->call_guarded( $get_objects, $tab, '' );
			foreach ( is_array( $objects ) ? $objects : array() as $key => $instance ) {
				if ( ! $instance instanceof WC_Settings_API ) {
					continue;
				}

				// Emails are addressed by their key in the emails list, the others by their id.
				$section = strtolower( 'email' === $tab ? (string) $key : (string) $instance->id );
				$found   = $this->call_guarded(
					function () use ( $instance, $tab, $section, $tab_crumb ): array {
						// Only the shipping methods with global settings have a screen of their own.
						if ( 'shipping' === $tab && ! ( is_callable( array( $instance, 'has_settings' ) ) && $instance->has_settings() ) ) {
							return array();
						}
						return $this->crawl_object( $instance, $tab, $section, $tab_crumb );
					},
					$tab,
					$section
				);
				array_push( $entries, ...( is_array( $found ) ? $found : array() ) );
			}
		}

		return $entries;
	}

	/**
	 * Run code of objects that can come from plugins: discard its output and survive its errors, so that
	 * one broken gateway, email, integration or shipping method doesn't hide the others.
	 *
	 * @param callable $callback The code to run.
	 * @param string   $tab      The tab id, for the log.
	 * @param string   $section  The section id of the object, empty when getting the list of objects.
	 * @return mixed The value returned by the callback, null on error.
	 */
	private function call_guarded( callable $callback, string $tab, string $section ): mixed {
		$buffers = ob_get_level();
		ob_start();
		try {
			return $callback();
		} catch ( \Throwable $e ) {
			$this->has_failed = true;
			wc_get_logger()->warning(
				sprintf( 'Settings search could not read the form fields of tab "%1$s", section "%2$s": %3$s: %4$s', $tab, $section, get_class( $e ), $e->getMessage() ),
				array( 'source' => 'settings-search' )
			);
			return null;
		} finally {
			// The code can have opened buffers of its own before failing. One that can't be removed is left open.
			while ( ob_get_level() > $buffers && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) && ob_end_clean() ) {
				continue;
			}
		}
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
					'kind'        => SettingsSearchResultKind::SECTION->value,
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
			if ( 'hidden' === $type || '' === $field_title ) {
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
					'kind'        => $is_group ? SettingsSearchResultKind::GROUP->value : SettingsSearchResultKind::SETTING->value,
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
