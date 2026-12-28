---
post_title: Order fulfillments CSV import
sidebar_label: CSV import
---

# Order fulfillments CSV import

The fulfillments CSV importer adds tracking information to many orders at once. Each row of the file names an order, a tracking number, and a carrier. The importer creates a fulfilled fulfillment on that order, or updates the order's fulfillment that has the same tracking number.

The importer is part of [order fulfillments](./README.md) and is only available while the `fulfillments` feature is enabled. The wizard runs on the [import endpoints of the REST API](/docs/apis/rest-api/v3/order-fulfillments#prepare-a-fulfillments-import), which you can also call from your own code. Extensions can change the importer with the [CSV importer hooks](./hooks.md#csv-importer-filters).

## Open the importer

The importer has its own screen, at `/wp-admin/admin.php?page=wc-fulfillments-importer`. There are two ways to reach it:

- On the orders list, select **Import fulfillments** next to **Add order**. The link is shown only to users who can add orders.
- Go to **Tools > Import** and select **Run Importer** under **WooCommerce fulfillments (CSV)**.

The import screen and the REST endpoints both check the `manage_woocommerce` capability. The Tools > Import entry also asks for access to the orders list, since that is where the screen sends the user when they are done.

The wizard has four steps:

1. **Upload**: choose the file. The **Update existing fulfillments when the tracking number matches** option is on by default. The delimiter is under **Advanced options**.
2. **Mapping**: check which field each column holds. The **Send shipment notification emails to customers** option is off by default.
3. **Import**: the browser asks the server to import the uploaded file in chunks of rows. Leaving the page stops the import part way, so keep it open until the import finishes.
4. **Summary**: the counts of created, updated, skipped, and failed rows, and a file of the failed rows.

## File format

| Rule | Detail |
| --- | --- |
| File type | A `.csv` file. A `.txt` file is accepted only when WordPress identifies its content as plain text, so save comma-separated files as `.csv`. |
| Size | Up to the site's upload size limit. |
| Rows | Up to 5,000 data rows per file. Split a larger file and import it in parts. |
| Header row | The first row that is not blank is the header. |
| Delimiter | A comma by default. Any other single ASCII character works, except a double quote or a line break. Enter `tab` for a tab-separated file. |
| Blank rows | Skipped. A row of empty cells, such as `,,,`, counts as blank. |
| Spaces | Removed from the start and end of every cell. |
| Encoding | UTF-8, with or without a byte order mark. A cell that is not valid UTF-8 is read as Windows-1252. UTF-16 files are refused. |
| Line endings | LF or CRLF. A file with only CR line endings (old Mac format) is refused. |

The upload step has a **Download a sample CSV file** link with a two-row example.

## Columns

The wizard detects each column from its header. Before matching, a header is changed to lowercase, each run of characters other than `a-z` and `0-9` becomes `_`, and `_` is removed from the start and end. So `Tracking No.` matches `tracking_no`. When two columns match the same field, the first one is used. You can change any column on the **Mapping** step.

| Field | Required | Headers detected by default |
| --- | --- | --- |
| Order number | Yes | `order_number`, `order`, `order_id`, `order_no`, `order_num` |
| Tracking number | Yes | `tracking_number`, `tracking`, `tracking_no`, `tracking_num` |
| Carrier / provider | Yes | `shipment_provider`, `provider`, `carrier`, `shipping_provider`, `shipping_carrier` |
| Tracking URL | No | `tracking_url`, `url` |
| Items | No | `items`, `line_items` |

To detect other header names, such as the ones a warehouse export uses, add them with the `woocommerce_fulfillments_csv_importer_column_aliases` filter. See [CSV importer filters](./hooks.md#csv-importer-filters).

What each field accepts:

- **Order number**: the order ID, digits only. `#1001` is not found. Trashed orders and checkout drafts are not found. For other order numbers, such as the ones a sequential order numbers plugin shows, use the `woocommerce_fulfillments_csv_importer_resolve_order` filter.
- **Carrier / provider**: the key or the name of a shipping provider, in any case, such as `ups` or `UPS`. Any other value is saved as a custom carrier with that name.
- **Tracking URL**: a full URL that starts with `http://` or `https://`.

## Items column

The items column says which order items the shipment holds. Each entry is one of these:

- `<line item ID>:<quantity>`, for example `57:1`.
- `sku:<SKU>:<quantity>`, for example `sku:HOODIE-M:2`. The SKU match ignores case.

Separate entries with `|` or `;`. The rules are:

- The quantity is a whole number above 0.
- When an item appears twice in one cell, its quantities are added.
- The total of an item cannot be more than the quantity left to fulfill. Refunded quantities and the order's other fulfillments are not left to fulfill.
- A SKU that two line items of the order share is refused, and a SKU that contains `:` cannot be read. Use the line item ID for those items.

When the cell is blank, or the column is not mapped:

- A new fulfillment gets every item that is left to fulfill.
- An updated fulfillment keeps its items.

## How each row is imported

Each row is imported on its own. A row that fails does not stop the other rows.

1. The order number, tracking number, and carrier / provider must not be blank. A tracking URL, when given, must be valid.
2. The importer finds the order.
3. When an earlier row of the same file has the same order and tracking number and created or updated a fulfillment, or was skipped as unchanged, the row is skipped as a duplicate. The comparison ignores case.
4. The importer looks for a fulfillment on the order with the same tracking number, ignoring case.
5. An items cell that is not blank is checked. A bad items cell fails the row, even when the row would be skipped in step 7.
6. If no fulfillment is found, the importer creates a fulfilled fulfillment.
7. If one is found, the result depends on **Update existing fulfillments when the tracking number matches**:
    - Off: the row is skipped.
    - On: a locked fulfillment is not changed and the row fails. Otherwise the fulfillment is updated and marked as fulfilled, or the row is skipped as unchanged when nothing would change. A blank tracking URL cell keeps the stored URL.

When **Send shipment notification emails to customers** is on, each created or updated row fires a customer notification. A fulfillment that was not fulfilled before the row fires the "created" notification; one that was already fulfilled fires the "updated" notification. Skipped and failed rows send nothing. See [Notification actions](./hooks.md#notification-actions).

### Example

```csv
order_number,tracking_number,shipment_provider,tracking_url,items
1001,1Z999AA10123456784,UPS,https://www.ups.com/track?tracknum=1Z999AA10123456784,
1002,9400100000000000000000,usps,,57:1|sku:HOODIE-M:2
1003,LP00123456789,Local Courier,,
1001,1z999aa10123456784,UPS,,
```

- Order 1001 gets a fulfillment with all of its items that are left to fulfill, with UPS as the carrier and the given URL.
- Order 1002 gets a fulfillment with one unit of line item 57 and two units of the line item with the SKU `HOODIE-M`, with USPS as the carrier. If line item 57 or that SKU is not on the order, the row fails.
- Order 1003 gets a fulfillment with all items left to fulfill. `Local Courier` is not a known shipping provider, so it is saved as a custom carrier with that name.
- The last row repeats the order and tracking number of the first row in a different case, so it is skipped.

## Failed rows

The **Summary** step lists the result of each row with a message. When rows failed, **Download failed rows** saves a CSV file that holds:

- The original header and the failed rows as they were in the uploaded file.
- An extra **Import error** column with the reason for each row.

The file uses the same delimiter as the upload and is saved as UTF-8. A cell that a spreadsheet could run as a formula, such as one that starts with `=`, gets a leading `'`. Remove that `'` before you import the file again, or it is saved as part of the value. Fix the rows and import the file again. If you import the whole original file again instead, the rows that were already imported match their fulfillments by tracking number, so they are skipped or updated, not added twice. With **Update existing fulfillments when the tracking number matches** on, those rows overwrite changes made to the fulfillments since the first import.

Each failed row has a code. The REST API reference lists [every row failure code](/docs/apis/rest-api/v3/order-fulfillments#row-failure-codes) and when it happens. Two common cases:

- A fully refunded or fully fulfilled order has nothing left to fulfill, so a new fulfillment for it fails.
- Another import that changes the same order at the same time makes the row fail with `order_busy`. Import that row again a few minutes later.

## Limits and long imports

- **Chunk size**: each request imports 200 rows by default, and at most 25 while customers are notified, because each notified row can send an email. Change it with the [`woocommerce_fulfillments_csv_importer_chunk_size` filter](./hooks.md#csv-importer-filters).
- **One import per user**: each user has one import at a time. Uploading a new file replaces the user's earlier import.
- **Session lifetime**: an import that is not used for one hour expires, and each chunk restarts that hour. The uploaded file is deleted when the import finishes, when the user uploads a new file, or by a cleanup that runs a few minutes after the import expires. If the delete fails when the import finishes or is replaced, one more attempt is scheduled, as long as Action Scheduler accepts it. A delete that fails in that cleanup is not tried again, and the file stays on the server.
- **Multisite**: each site keeps its own imports and uploaded files.

The [REST API reference](/docs/apis/rest-api/v3/order-fulfillments#run-a-fulfillments-import) explains the order lock, how to send a chunk again after a lost response, and what happens when a chunk stops part way.
