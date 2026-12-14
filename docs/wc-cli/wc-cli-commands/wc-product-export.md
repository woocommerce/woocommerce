---
title: wc product export
sidebar_label: wc product export
---

Export products to a CSV file. Writes the same CSV format as the admin product exporter
(**Products > All Products > Export**). Available since WooCommerce 11.4.

See also [wc product import](/docs/wc-cli/wc-cli-commands/wc-product-import/) and [wc product](/docs/wc-cli/wc-cli-commands/wc-product/).

## wc product export `[<file>]`

Export products to a CSV file, or pass `-` to print the CSV to standard output. An existing file is overwritten. The destination directory must already exist. `<file>` is required unless `--list-columns` is used.

Published, private, draft, scheduled, and pending products are exported.

- `--columns=<list>` - Comma-separated column keys to export. Defaults to all. Use `--list-columns` to see keys. `downloads` and `attributes` each select the whole numbered group of columns.
- `--types=<list>` - Comma-separated product types, such as simple, variable, variation, grouped, and external, or a type added by an extension. Defaults to all.
- `--category=<list>` - Comma-separated category slugs.
- `--ids=<list>` - Comma-separated product IDs. When set, `--types` and `--category` are ignored. A variable product's variations are included.
- `--meta` - Include custom fields (product meta) as extra columns, even when `--columns` is set.
- `--batch-size=<n>` - Products per batch.

    Default: 50

- `--list-columns` - Print available column keys and labels, then exit.
- `--porcelain` - Output just the number of exported products. Use it only when exporting to a file, not with `-`.

### Examples

```bash
# List the available column keys.
wp wc product export --list-columns

# Export a specific set of products and columns, including custom fields.
wp wc product export products.csv --ids=12,34,56 --columns=id,sku,name --meta

# Export variable products and their variations to standard output and pipe it elsewhere.
wp wc product export - --types=variable,variation | gzip > products.csv.gz
```
