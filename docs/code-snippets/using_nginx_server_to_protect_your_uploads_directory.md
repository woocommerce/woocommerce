---
post_title: Using NGINX server to protect your upload directory
sidebar_label: NGINX server to protect upload directory

current wccom url: https://woocommerce.com/document/digital-downloadable-product-handling/#protecting-your-uploads-directory
---

# Using NGINX server to protect your upload directory

WooCommerce adds an `.htaccess` file to the `woocommerce_uploads` directory to stop downloadable product files from being fetched directly by URL. NGINX ignores `.htaccess` files, so stores running on NGINX need to add their own rule.

The rule depends on your store's download method. To check it, go to **WooCommerce > Settings > Products > Downloadable products** and look at **File download method**. **Force downloads** is the default.

## X-Accel-Redirect/X-Sendfile or Force Downloads

If your store uses the **X-Accel-Redirect/X-Sendfile** or **Force Downloads** download method, add this to your NGINX `server` block:

```nginx
# Block direct access to WooCommerce downloadable product files.
# Customers still get their files through WooCommerce download links.
location ~* /woocommerce_uploads/ {
    internal;
}
```

Place it **before** any other `location` block that uses a regular expression, such as a rule for static files like `location ~* \.(pdf|zip|jpg)$`. NGINX uses the first regular expression location that matches a request, so a static file rule placed earlier would serve downloadable files directly.

The rule matches the `woocommerce_uploads` directory wherever your uploads are stored, including multisite subsites (for example `/wp-content/uploads/sites/2/woocommerce_uploads/`) and sites that move the `wp-content` or uploads directory. A multisite network with sites in subdirectories also needs the block described below.

The **Allow using redirect mode (insecure) as a last resort** setting only applies to files hosted on another server, so this rule doesn't affect it.

### Multisite networks with sites in subdirectories

If your store is part of a multisite network that puts sites in subdirectories, such as `example.com/shop/`, the rule above isn't enough. WordPress's multisite rewrite rules turn a URL like `/shop/wp-content/uploads/sites/2/woocommerce_uploads/ebook.pdf` into `/wp-content/uploads/sites/2/woocommerce_uploads/ebook.pdf`, and NGINX treats a rewritten request as internal, so `internal` lets it through. Add this to the same `server` block as well:

```nginx
# Block WooCommerce uploads requested through a site's subdirectory.
# Real file paths, used by X-Accel-Redirect downloads, are not affected.
set $wc_uploads_block "";
if (!-e $request_filename) {
    set $wc_uploads_block "missing";
}
if ($uri ~* "/woocommerce_uploads/") {
    set $wc_uploads_block "${wc_uploads_block}-wc";
}
if ($wc_uploads_block = "missing-wc") {
    return 403;
}
```

Place it **before** WordPress's multisite rewrite rules, the `if (!-e $request_filename)` block that contains `rewrite ^(/[^/]+)?(/wp-.*) $2 last;`. When those rules rewrite a request, NGINX skips any rewrite directives that come after them, so this block placed later would never run. A single site doesn't need this block.

## Redirect only

With the **Redirect only** download method, customers are sent straight to the file, so files can't be blocked. Don't use the rules above with this method, because every download would fail. To stop the directory from listing its files, add:

```nginx
location ~* /woocommerce_uploads/ {
    autoindex off;
}
```

## Check your configuration

After reloading NGINX, go to **Tools > Site Health** in your WordPress dashboard. The WooCommerce uploads directory check reports whether files in the WooCommerce uploads directory can be accessed directly from the web. With **Redirect only**, it reports whether the directory can be browsed instead.

Site Health tests with a text file it creates, so it can't see rules that only apply to some file types. Unless your store uses **Redirect only**, also open the URL of one of your downloadable files directly in a private browser window and check that it's blocked. Then test a download from an order to make sure customers can still get their files.

If your store runs on Apache instead, see [Using Apache server to protect your upload directory](./using_apache_server_to_protect_your_uploads_directory.md). If you do not know which web server you are using, please reach out to your host along with a link to this page.
