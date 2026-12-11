<?php
declare( strict_types=1 );
namespace Automattic\WooCommerce\Blocks\Templates;

use Automattic\WooCommerce\Blocks\BlockTemplatesRegistry;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Blocks\Utils\BlockTemplateUtils;

/**
 * ProductAttributeTemplate class.
 *
 * @internal
 */
class ProductAttributeTemplate extends AbstractTemplateWithFallback {

	/**
	 * The slug of the template.
	 *
	 * @var string
	 */
	const SLUG = 'taxonomy-product_attribute';

	/**
	 * The template used as a fallback if that one is customized.
	 *
	 * @var string
	 */
	public string $fallback_template = ProductCatalogTemplate::SLUG;

	/**
	 * Guards the catalog lookup that re-enters the templates query.
	 *
	 * @var bool
	 */
	private bool $resolving_fallback = false;

	/**
	 * Initialization method.
	 *
	 * @return void
	 */
	public function init() {
		parent::init();

		add_filter( 'get_block_file_template', array( $this, 'handle_get_block_file_template' ), 20, 3 );
		add_filter( 'get_block_templates', array( $this, 'handle_get_block_templates' ), 20, 3 );
	}

	/**
	 * Returns the title of the template.
	 *
	 * @return string
	 */
	public function get_template_title() {
		return _x( 'Products by Attribute', 'Template name', 'woocommerce' );
	}

	/**
	 * Returns the description of the template.
	 *
	 * @return string
	 */
	public function get_template_description() {
		return __( 'Displays products filtered by an attribute.', 'woocommerce' );
	}

	/**
	 * Run template-specific logic when the query matches this template.
	 */
	public function render_block_template() {
		$queried_object = get_queried_object();
		if ( is_null( $queried_object ) ) {
			return;
		}

		if ( isset( $queried_object->taxonomy ) && taxonomy_is_product_attribute( $queried_object->taxonomy ) ) {
			Package::container()->get( BlockTemplatesRegistry::class )->init_archive_compatibility();
		}
	}

	/**
	 * Renders the Product by Attribute template for product attributes taxonomy pages.
	 *
	 * @param array $templates Templates that match the product attributes taxonomy.
	 * @return array
	 */
	public function template_hierarchy( $templates ) {
		$queried_object = get_queried_object();

		if ( ! is_null( $queried_object ) && taxonomy_is_product_attribute( $queried_object->taxonomy ) && wp_is_block_theme() ) {
			// If Products by Attribute template has been customized or it's in the
			// theme, we load it first, otherwise we only load the fallback template.
			// If we don't do that, the WC core template would always have priority
			// over the fallback template.
			$slugs = array( $this->fallback_template );

			if ( $this->has_dedicated_template() ) {
				$slugs = array( self::SLUG, $this->fallback_template );
			}

			array_splice( $templates, count( $templates ) - 1, 0, $slugs );
		}

		return $templates;
	}

	/**
	 * Use Product Catalog content when the editor reads the plugin attribute file directly.
	 *
	 * Runs after WordPress resolves the file, so the plugin template object is already available.
	 *
	 * @internal
	 *
	 * @param \WP_Block_Template|null $template      Resolved template, or null when none was found.
	 * @param string                  $id            Template id, such as "theme//slug".
	 * @param string                  $template_type Template type.
	 * @return \WP_Block_Template|null
	 */
	public function handle_get_block_file_template( $template, $id, $template_type ) {
		if ( $this->resolving_fallback || 'wp_template' !== $template_type || ! is_string( $id ) || ! $template instanceof \WP_Block_Template ) {
			return $template;
		}

		$slug = explode( '//', $id, 2 )[1] ?? '';
		if ( self::SLUG !== $slug || 'plugin' !== $template->source || $this->has_dedicated_template() ) {
			return $template;
		}

		$catalog = $this->get_catalog_template();
		if ( ! $catalog instanceof \WP_Block_Template || '' === $catalog->content ) {
			return $template;
		}

		return $this->copy_catalog_into( $template, $catalog );
	}

	/**
	 * Use Product Catalog content for the plugin attribute template in template queries.
	 *
	 * The Site Editor lists this template with Product Catalog, so that catalog is reused instead of querying again.
	 *
	 * @internal
	 *
	 * @param \WP_Block_Template[] $templates     Templates found for the query.
	 * @param array                $query         Template query arguments.
	 * @param string               $template_type Template type.
	 * @return \WP_Block_Template[]
	 */
	public function handle_get_block_templates( $templates, $query, $template_type ) {
		unset( $query );
		if ( $this->resolving_fallback || 'wp_template' !== $template_type || ! is_array( $templates ) ) {
			return $templates;
		}

		foreach ( $templates as $index => $template ) {
			if (
				$template instanceof \WP_Block_Template &&
				self::SLUG === $template->slug &&
				'plugin' === $template->source &&
				! $this->has_dedicated_template()
			) {
				$catalog = null;
				foreach ( $templates as $candidate ) {
					if ( $candidate instanceof \WP_Block_Template && $this->fallback_template === $candidate->slug ) {
						$catalog = $candidate;
						break;
					}
				}
				if ( ! $catalog instanceof \WP_Block_Template ) {
					$catalog = $this->get_catalog_template();
				}
				if ( ! $catalog instanceof \WP_Block_Template || '' === $catalog->content ) {
					continue;
				}

				$templates[ $index ] = $this->copy_catalog_into( $template, $catalog );
			}
		}

		return $templates;
	}

	/**
	 * Copy Product Catalog content and the fields the editor uses to name its author.
	 *
	 * A theme catalog then shows the theme name instead of WooCommerce.
	 *
	 * @param \WP_Block_Template $template Attribute template.
	 * @param \WP_Block_Template $catalog  Product Catalog template.
	 * @return \WP_Block_Template
	 */
	private function copy_catalog_into( \WP_Block_Template $template, \WP_Block_Template $catalog ): \WP_Block_Template {
		$catalog_vars      = get_object_vars( $catalog );
		$origin            = $catalog_vars['origin'] ?? null;
		$resolved          = clone $template;
		$resolved->content = $catalog->content;

		// A custom source would display UI to reset the template, so we don't copy it in that case.
		if ( 'custom' !== $catalog->source ) {
			$resolved->source = $catalog->source;
		}

		$resolved->origin         = is_string( $origin ) ? $origin : null;
		$resolved->has_theme_file = ! empty( $catalog_vars['has_theme_file'] );

		return $resolved;
	}

	/**
	 * Whether the theme or a saved Site Editor template provides Products by Attribute.
	 *
	 * @return bool
	 */
	private function has_dedicated_template(): bool {
		return BlockTemplateUtils::theme_has_template( self::SLUG ) || (bool) BlockTemplateUtils::get_block_templates_from_db( array( self::SLUG ) );
	}

	/**
	 * Load the Product Catalog template the storefront would render.
	 *
	 * @return \WP_Block_Template|null
	 */
	private function get_catalog_template(): ?\WP_Block_Template {
		$this->resolving_fallback = true;
		try {
			$templates = get_block_templates(
				array( 'slug__in' => array( $this->fallback_template ) ),
				'wp_template'
			);
		} finally {
			$this->resolving_fallback = false;
		}

		foreach ( $templates as $template ) {
			if ( $template instanceof \WP_Block_Template && $this->fallback_template === $template->slug ) {
				return $template;
			}
		}

		return null;
	}
}
