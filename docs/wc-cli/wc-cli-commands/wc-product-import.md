---
title: wc product import
sidebar_label: wc product import
---

Import products from a CSV file. Reads the same CSV format as the admin product importer
(**Products > All Products > Import**). Available since WooCommerce 11.5.

See also [wc product export](/docs/wc-cli/wc-cli-commands/wc-product-export/) and [wc product](/docs/wc-cli/wc-cli-commands/wc-product/).

## wc product import `<file>`

Import products from a local `.csv` or `.txt` file, or pass `-` to read the CSV from standard input.

- `--update-existing` - Update products that already exist instead of skipping them. Rows are matched by ID or SKU, or by GTIN when a row has neither. Rows with no match are skipped, except new variations of an existing variable product; to add new products, run the import again without this flag. Include an ID, SKU, or GTIN column: rows from a file with none of them are imported as new products.
- `--delimiter=<char>` - CSV field delimiter, exactly one character. Pass a tab as `--delimiter=$'\t'`.

    Default: `,`

- `--character-encoding=<encoding>` - Character encoding of the input file.

    Default: UTF-8

- `--mapping=<spec>` - Set the product field for specific CSV columns: `Header=field,...`, inline JSON, or `@file.json`. Other columns are still mapped automatically. Use `-` as the field to skip a column. See [Column mapping](#column-mapping).
- `--map-unknown=<mode>` - What to do with CSV columns the importer does not recognize: `skip` ignores them, `meta` imports them as custom fields (product meta).

    Default: skip

    Options: skip, meta

- `--show-mapping` - Print how each CSV column will be mapped, with a sample row, then exit without importing.
- `--batch-size=<n>` - Number of rows to process per batch, between 1 and 1000. The `woocommerce_product_import_batch_size` filter can change the default.

    Default: 100

- `--format=<format>` - Format of the mapping preview, and of the report of rows that failed, were skipped, or raised a warning. With anything but `table`, the report is always printed and the summary goes to standard error.

    Default: table

    Options: table, csv, json, yaml

- `--porcelain` - Output just the IDs of imported and updated products, including new variations, one per line.
- `--strict` - Report the import as failed (exit code 1) if any row failed.
- `--yes` - Answer yes to the prompt that asks to clean up placeholder products left by an interrupted import. Always pass it when reading from standard input, with `--porcelain`, or with a `--format` other than `table`: the command cannot prompt in those cases and stops instead.

### Before you import

An import writes to the store as it reads each row. Back up the database, or try the file on a staging site first.

Run the import as a user with the `edit_products`, `import`, and `manage_product_terms` capabilities, such as an administrator: `--user=<admin>`. To import downloadable files from outside the approved download directories, that user must be an administrator (a network administrator on multisite).

Run one product import at a time. If another import is running, in the admin or from the command line, wait for it to finish. If an import was interrupted, wait up to 10 minutes and run the command again, or remove the lock right away with `wp option delete wc_product_importing` once you are sure the import has stopped.

### Column mapping

Headers are matched, ignoring case, against the column names the product exporter writes, in the site language or in English, so a file from `wp wc product export` needs no mapping. Use `--show-mapping` to check how every column is mapped, and to see the field key for each column.

In `--mapping`, headers must match the CSV exactly, including case. A header that contains a comma needs the JSON form, such as `--mapping='{"Size, cm":"meta:size"}'`. A field is a product field key, such as `id`, `sku`, `name`, `type`, `regular_price`, `sale_price`, `category_ids`, `tag_ids`, `images`, or `parent_id`, or one of:

- `meta:<key>` - A custom field (product meta) with that key.
- `attributes:name<N>`, `attributes:value<N>`, `attributes:visible<N>`, `attributes:taxonomy<N>`, `attributes:default<N>` - Attribute number N.
- `downloads:id<N>`, `downloads:name<N>`, `downloads:url<N>` - Download number N.

Map at least one column to `id`, `sku`, `global_unique_id` (GTIN), or `name`. If the command reports that none is mapped, check `--delimiter`.

With `--map-unknown=meta`, a column whose header is the meta key of a built-in product field, such as `_regular_price`, is still skipped. To import it, map it to the product field: `--mapping="_regular_price=regular_price"`.

### Examples

```bash
# Check how a supplier's CSV will be mapped, with three columns mapped by hand.
wp wc product import supplier.csv --mapping="Item No=sku,Title=name,Notes=-" --show-mapping

# Export, edit the file, then update the same products.
wp wc product export products.csv
wp wc product import products.csv --update-existing --user=admin

# Import from standard input and print only the resulting product IDs.
cat products.csv | wp wc product import - --porcelain --yes --user=admin
```
