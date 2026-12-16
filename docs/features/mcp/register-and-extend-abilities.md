---
post_title: Register and extend MCP abilities
sidebar_label: Register and extend abilities
sidebar_position: 3
---

# Register and extend MCP abilities

The Model Context Protocol (MCP) is an open standard that enables AI applications to securely connect to external data sources and tools. Using MCP with WooCommerce relies on two core technologies:

- **[WordPress Abilities API](https://github.com/WordPress/abilities-api)** - A standardized system for registering capabilities in WordPress, included in WordPress core
- **[WordPress MCP Adapter](https://github.com/WordPress/mcp-adapter)** - The core MCP protocol implementation, installed as the [MCP Adapter plugin](https://wordpress.org/plugins/mcp-adapter/)

This architecture allows WooCommerce to expose operations as MCP tools through the flexible WordPress Abilities system while maintaining existing security and permission models.

## Extending MCP Capabilities

Third-party plugins can register additional abilities using the WordPress Abilities API. Abilities can be implemented in various ways, including direct operations, custom logic, REST endpoint bridging, or external integrations.

### Adding Custom Abilities

This example shows how to register a read-only product check. Register the category first, then the ability. Add the product lookup where indicated in the execute callback.

```php
add_action( 'wp_abilities_api_categories_init', function () {
    if ( ! function_exists( 'wp_register_ability_category' ) ) {
        return;
    }

    if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( 'your-plugin' ) ) {
        return;
    }

    wp_register_ability_category(
        'your-plugin',
        array(
            'label'       => __( 'Your Plugin', 'your-plugin' ),
            'description' => __( 'Abilities provided by Your Plugin.', 'your-plugin' ),
        )
    );
});

add_action( 'wp_abilities_api_init', function () {
    if ( ! function_exists( 'wp_register_ability' ) ) {
        return;
    }

    wp_register_ability(
        'your-plugin/check-product',
        array(
            'label'               => __( 'Check product', 'your-plugin' ),
            'description'         => __( 'Checks whether a WooCommerce product exists by ID.', 'your-plugin' ),
            'category'            => 'your-plugin',
            'execute_callback'    => function ( $input ) {
                // Add your product lookup here and return an array with a boolean 'exists' field.
                return new WP_Error( 'your_plugin_callback_not_implemented', __( 'Add your product lookup to the execute callback.', 'your-plugin' ) );
            },
            'permission_callback' => function () {
                return current_user_can( 'manage_woocommerce' );
            },
            'input_schema'        => array(
                'type'       => 'object',
                'properties' => array(
                    'product_id' => array(
                        'type'        => 'integer',
                        'minimum'     => 1,
                        'description' => 'Product ID',
                    ),
                ),
                'required' => array( 'product_id' ),
            ),
            'output_schema' => array(
                'type'       => 'object',
                'properties' => array(
                    'exists' => array(
                        'type'        => 'boolean',
                        'description' => 'Whether the product exists',
                    ),
                ),
                'required' => array( 'exists' ),
            ),
            'meta'                => array(
                'show_in_rest' => true,
                'annotations'  => array(
                    'readonly'    => true,
                    'destructive' => false,
                    'idempotent'  => true,
                ),
                'mcp'          => array(
                    'public' => true,
                    'type'   => 'tool',
                ),
            ),
        )
    );
});
```

The `mcp.public` and `mcp.type` metadata tells the shared WordPress MCP adapter that the ability can be exposed as an MCP tool. The `show_in_rest` metadata exposes the ability through the Abilities API REST routes.

The `annotations` describe the ability as read-only, so a client that receives them as tool hints can run it without asking the user for approval. Clients only receive an ability's annotations as hints when a custom MCP server lists it as its own tool; on the default server, it runs through `mcp-adapter-execute-ability`, which is annotated as destructive. Set all three, because clients treat an annotation that is left out as its most cautious default. See [Tool annotations and client approval](./abilities.md#tool-annotations-and-client-approval).

For guidance on extending WooCommerce settings, see [How to add a settings page](../../extensions/settings-and-config/extend-wc-settings-page.md).

## Development Example

For a complete working example, see the [WooCommerce MCP Ability Demo Plugin](https://github.com/woocommerce/wc-mcp-ability).

The demo plugin creates a `woocommerce-demo/store-info` ability that retrieves store information and statistics, demonstrating the integration patterns for extending WooCommerce MCP capabilities while using a direct implementation approach rather than REST endpoint bridging.

## Related Resources

- [WordPress Abilities API Repository](https://github.com/WordPress/abilities-api)
- [WordPress MCP Adapter Repository](https://github.com/WordPress/mcp-adapter)
- [WooCommerce MCP Demo Plugin](https://github.com/woocommerce/wc-mcp-ability)
- [Model Context Protocol Specification](https://modelcontextprotocol.io/)
- [WooCommerce REST API Documentation](/docs/apis/rest-api/)
