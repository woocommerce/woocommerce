<?php
/**
 * SettingsPagesCrawler class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Enums\SettingsSearchResultKind;
use WC_Admin_Settings;
use WC_Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * Builds search entries from the settings pages (tabs), their sections and their settings arrays.
 *
 * Pages and sections that a plugin only adds in admin screens are only found in requests for admin screens.
 * Other requests use what an admin screen collected, when there is something: see SettingsSearch.
 *
 * Besides the usual keys, a setting or a group title in a settings array can have a 'search_keywords' key:
 * an array of other words that it should be found by, which are not shown in the settings screen.
 * The key is experimental, like the settings search itself, and can change.
 */
class SettingsPagesCrawler {

	/**
	 * Whether reading a settings page failed, so that what was collected is not complete.
	 *
	 * @var bool
	 */
	private bool $has_failed = false;

	/**
	 * Check if reading a settings page has failed since this crawler was created.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function has_failed(): bool {
		return $this->has_failed;
	}

	/**
	 * Get the settings tabs that the current store shows.
	 *
	 * @since 11.6.0
	 *
	 * @return array<string, string> Tab labels as plain text, keyed by tab id.
	 */
	public function get_tabs(): array {
		if ( ! class_exists( WC_Admin_Settings::class ) ) {
			return array();
		}

		// The pages add themselves to the tabs filter when they are created.
		WC_Admin_Settings::get_settings_pages();

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Documented in WC_Admin_Settings::output().
		$tabs = apply_filters( 'woocommerce_settings_tabs_array', array() );

		$clean = array();
		foreach ( is_array( $tabs ) ? $tabs : array() as $id => $label ) {
			$label = SearchEntries::clean_text( $label );
			if ( '' !== $label ) {
				$clean[ (string) $id ] = $label;
			}
		}

		return $clean;
	}

	/**
	 * Build the entries for all the tabs, sections, groups and settings declared in settings arrays.
	 *
	 * @since 11.6.0
	 *
	 * @param array<string, string> $tabs Tabs as returned by get_tabs().
	 * @return array[] Entries as built by SearchEntries::create().
	 */
	public function crawl( array $tabs ): array {
		$pages = array();
		foreach ( class_exists( WC_Admin_Settings::class ) ? WC_Admin_Settings::get_settings_pages() : array() as $page ) {
			if ( $page instanceof WC_Settings_Page ) {
				$pages[ (string) $page->get_id() ] = $page;
			}
		}

		$entries = array();
		foreach ( $tabs as $tab => $label ) {
			$tab       = (string) $tab;
			$tab_crumb = array(
				'label' => $label,
				'url'   => SearchEntries::get_url( $tab ),
			);
			$page      = $pages[ $tab ] ?? null;
			$source    = $page ? self::get_source( $page ) : 'core';

			$entries[] = SearchEntries::create(
				array(
					'kind'       => SettingsSearchResultKind::TAB->value,
					'id'         => $tab,
					'tab'        => $tab,
					'title'      => $label,
					'url'        => $tab_crumb['url'],
					'breadcrumb' => array( $tab_crumb ),
					'source'     => $source,
				)
			);

			if ( $page ) {
				array_push( $entries, ...$this->crawl_page( $page, $tab_crumb, $source ) );
			}
		}

		return $entries;
	}

	/**
	 * Build the entries for the sections of a page and their settings.
	 *
	 * @param WC_Settings_Page $page      The settings page.
	 * @param array            $tab_crumb Breadcrumb item of the tab.
	 * @param string           $source    Who owns the page.
	 * @return array[]
	 */
	private function crawl_page( WC_Settings_Page $page, array $tab_crumb, string $source ): array {
		$tab      = (string) $page->get_id();
		$sections = $this->call_guarded(
			function () use ( $page ) {
				return $page->get_sections();
			},
			$tab,
			''
		);
		if ( ! is_array( $sections ) || empty( $sections ) ) {
			$sections = array( '' => '' );
		}
		$has_sections = count( $sections ) > 1;

		$entries = array();
		foreach ( $sections as $section => $section_label ) {
			$section       = (string) $section;
			$section_label = SearchEntries::clean_text( $section_label );
			$crumbs        = array( $tab_crumb );

			if ( $has_sections && '' !== $section_label ) {
				$crumbs[]  = array(
					'label' => $section_label,
					'url'   => SearchEntries::get_url( $tab, $section ),
				);
				$entries[] = SearchEntries::create(
					array(
						'kind'       => SettingsSearchResultKind::SECTION->value,
						'id'         => $section,
						'tab'        => $tab,
						'section'    => $section,
						'title'      => $section_label,
						'url'        => SearchEntries::get_url( $tab, $section ),
						'breadcrumb' => $crumbs,
						'source'     => $source,
					)
				);
			}

			$settings = $this->call_guarded(
				function () use ( $page, $section ) {
					return $page->get_settings( $section );
				},
				$tab,
				$section
			);
			if ( is_array( $settings ) ) {
				array_push( $entries, ...$this->crawl_settings( $settings, $tab, $section, $crumbs, $source ) );
			}
		}

		return $entries;
	}

	/**
	 * Build the entries for the groups and settings of a settings array.
	 *
	 * @param array  $settings The settings array of a section.
	 * @param string $tab      The tab id.
	 * @param string $section  The section id.
	 * @param array  $crumbs   Breadcrumb down to the section.
	 * @param string $source   Who owns the page.
	 * @return array[]
	 */
	private function crawl_settings( array $settings, string $tab, string $section, array $crumbs, string $source ): array {
		$entries         = array();
		$group_crumb     = null;
		$checkbox_parent = '';

		foreach ( $settings as $field ) {
			if ( ! is_array( $field ) || ! is_string( $field['type'] ?? null ) ) {
				continue;
			}

			$type = $field['type'];
			if ( 'sectionend' === $type ) {
				$group_crumb     = null;
				$checkbox_parent = '';
				continue;
			}

			$id          = is_scalar( $field['id'] ?? null ) ? (string) $field['id'] : '';
			$title       = SearchEntries::clean_text( $field['title'] ?? $field['name'] ?? '' );
			$description = SearchEntries::clean_text( $field['desc'] ?? '' );
			$tip         = '';
			$parent      = '';
			$url         = SearchEntries::get_url( $tab, $section, $id );

			if ( 'title' === $type ) {
				// Groups often have no id. They get one from their title: it tells apart the groups of a section,
				// and the settings screen uses it to find the title of the group to locate.
				if ( '' === $id && '' !== $title ) {
					$id  = sanitize_title( $title );
					$url = SearchEntries::get_url( $tab, $section, $id );
				}
				$checkbox_parent = '';
				$group_crumb     = '' === $title ? null : array(
					'label' => $title,
					'url'   => $url,
				);
				if ( $group_crumb ) {
					$entries[] = SearchEntries::create(
						array(
							'kind'        => SettingsSearchResultKind::GROUP->value,
							'id'          => $id,
							'tab'         => $tab,
							'section'     => $section,
							'title'       => $title,
							'description' => $description,
							'keywords'    => SearchEntries::clean_keywords( $field['search_keywords'] ?? null ),
							'url'         => $url,
							'breadcrumb'  => array_merge( $crumbs, array( $group_crumb ) ),
							'source'      => $source,
						)
					);
				}
				continue;
			}

			if ( 'checkbox' === $type ) {
				// For checkboxes 'desc' is the text next to the box, and 'desc_tip' is a visible paragraph below it.
				$tip = is_string( $field['desc_tip'] ?? null ) ? SearchEntries::clean_text( $field['desc_tip'] ) : '';
				if ( '' === $title ) {
					// Only the first checkbox of a group has a title: the others are named by their text.
					$title       = $description;
					$description = '';
					$parent      = $checkbox_parent;
					if ( 'end' === ( $field['checkboxgroup'] ?? '' ) ) {
						$checkbox_parent = '';
					}
				} else {
					$checkbox_parent = 'start' === ( $field['checkboxgroup'] ?? '' ) ? $title : '';
				}
			} elseif ( true === ( $field['desc_tip'] ?? false ) ) {
				$tip         = $description;
				$description = '';
			} elseif ( is_string( $field['desc_tip'] ?? null ) ) {
				$tip = SearchEntries::clean_text( $field['desc_tip'] );
			}

			if ( 'hidden' === $type || '' === $title ) {
				continue;
			}

			$breadcrumb = $crumbs;
			if ( $group_crumb ) {
				$breadcrumb[] = $group_crumb;
			}
			if ( '' !== $parent ) {
				$breadcrumb[] = array(
					'label' => $parent,
					'url'   => $url,
				);
			}
			$breadcrumb[] = array(
				'label' => $title,
				'url'   => $url,
			);

			$entry = array(
				'kind'        => SettingsSearchResultKind::SETTING->value,
				'id'          => '' === $id ? sanitize_title( $title ) : $id,
				'tab'         => $tab,
				'section'     => $section,
				'title'       => $title,
				'description' => $description,
				'tip'         => $tip,
				'parent'      => $parent,
				'keywords'    => SearchEntries::clean_keywords( $field['search_keywords'] ?? null ),
				'url'         => $url,
				'breadcrumb'  => $breadcrumb,
				'source'      => $source,
			);
			if ( '' !== $id ) {
				// The REST settings API and the settings abilities use the tab id as the group id.
				$entry['settings_group'] = $tab;
				$entry['setting_id']     = $id;
				$entry['abilities']      = array(
					'read'  => true === ( $field['abilities']['read'] ?? false ),
					'write' => true === ( $field['abilities']['write'] ?? false ),
				);
			}
			$entries[] = SearchEntries::create( $entry );
		}

		return $entries;
	}

	/**
	 * Call a method of a settings page that can come from a plugin: discard its output and survive its errors.
	 *
	 * Some pages read the global current tab and section to decide what to return, so these are set during the call.
	 *
	 * @param callable $callback The code to run.
	 * @param string   $tab      The tab id.
	 * @param string   $section  The section id.
	 * @return mixed The value returned by the callback, null on error.
	 */
	private function call_guarded( callable $callback, string $tab, string $section ): mixed {
		global $current_tab, $current_section;

		$previous_tab     = $current_tab;
		$previous_section = $current_section;
		$current_tab      = $tab;
		$current_section  = $section;

		$buffers = ob_get_level();
		ob_start();
		try {
			return $callback();
		} catch ( \Throwable $e ) {
			$this->has_failed = true;
			wc_get_logger()->warning(
				sprintf( 'Settings search could not read the settings of tab "%1$s", section "%2$s": %3$s: %4$s', $tab, $section, get_class( $e ), $e->getMessage() ),
				array( 'source' => 'settings-search' )
			);
			return null;
		} finally {
			// The code can have opened buffers of its own before failing. One that can't be removed is left open.
			while ( ob_get_level() > $buffers && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) && ob_end_clean() ) {
				continue;
			}
			$current_tab     = $previous_tab;
			$current_section = $previous_section;
		}
	}

	/**
	 * Tell who owns an object: 'core', or the folder name of the plugin where its class is defined.
	 *
	 * @since 11.6.0
	 *
	 * @param object $instance The object.
	 * @return string
	 */
	public static function get_source( object $instance ): string {
		return SearchEntries::get_source_of_file( (string) ( new \ReflectionClass( $instance ) )->getFileName() );
	}
}
