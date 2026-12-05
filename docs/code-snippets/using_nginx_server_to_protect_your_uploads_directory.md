---
post_title: Using NGINX server to protect your upload directory
sidebar_label: NGINX server to protect upload directory

current wccom url: https://woocommerce.com/document/digital-downloadable-product-handling/#protecting-your-uploads-directory
---

# Using NGINX server to protect your upload directory

WooCommerce adds an `.htaccess` file to the `woocommerce_uploads` directory to stop downloadable product files from being fetched directly by URL. NGINX ignores `.htaccess` files, so stores running on NGINX need to add their own rule.

The rule depends on your store's download method. To check it, go to **WooCommerce > Settings > Products > Downloadable products** and look at **File download method**. **Force downloads** is the default.

Before you start:

- Add the rules to every `server` block that serves your site, for example separate blocks for HTTP and HTTPS or for other domain names. Site Health only checks your site's own address, so it doesn't notice a `server` block you missed.
- Run `nginx -t` to check the configuration for errors before you reload NGINX.
- If a cache such as Varnish sits in front of NGINX, purge any cached copies of files in `woocommerce_uploads` after adding the rules. The cache keeps serving files it has already stored.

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

Some configurations already have a `location` block for the uploads directory, such as `location ^~ /wp-content/uploads/`, a `location /wp-content/` block with regular expression locations inside it, or a block with its own `root` or `alias`. NGINX can then serve files without reaching the rule, or X-Accel-Redirect downloads fail. Put the rule inside that block as well, before any locations it already contains:

```nginx
location ^~ /wp-content/uploads/ {
    location ~* /woocommerce_uploads/ {
        internal;
    }
    # The block's existing directives stay here.
}
```

If you can't edit that block, for example because a hosting control panel manages it, add `location ^~ /wp-content/uploads/woocommerce_uploads/ { internal; }` to the `server` block instead. It only covers that exact path, so it doesn't protect multisite subsites or a moved uploads directory.

The rule matches the `woocommerce_uploads` directory wherever your uploads are stored, including multisite subsites (for example `/wp-content/uploads/sites/2/woocommerce_uploads/`) and sites that move the `wp-content` or uploads directory. If your configuration has WordPress's multisite rewrite rules, it also needs the block described below.

NGINX treats a request changed by a `rewrite` rule as internal, so `internal` lets it through. A rule such as `rewrite ^/files/(.*)$ /wp-content/uploads/$1 last;` makes `/files/woocommerce_uploads/ebook.pdf` downloadable. The block in the next section also stops these requests if you place it before your `rewrite` rules.

For files stored on this server, use your site's own address in the downloadable file URL. If the URL reaches this server through another address, such as another domain name for the same site, WooCommerce treats it as a file on another server and fetches it over the web, and this rule blocks that request. The download then fails, even with **Allow using redirect mode (insecure) as a last resort** turned on, because that setting sends the customer to the same blocked URL.

### Configurations with WordPress multisite rewrite rules

If your NGINX configuration has the rewrite rules WordPress uses for multisite networks with sites in subdirectories, such as `rewrite ^(/[^/]+)?(/wp-.*) $2 last;`, the rule above isn't enough. These rules turn a URL like `/shop/wp-content/uploads/sites/2/woocommerce_uploads/ebook.pdf` into `/wp-content/uploads/sites/2/woocommerce_uploads/ebook.pdf`, whatever the first part of the path is, and NGINX treats a rewritten request as internal, so `internal` lets it through. This applies to any site whose configuration has these rules, including a network with sites on subdomains or a single site that uses a multisite configuration. Add this to the same `server` block as well:

```nginx
# Block WooCommerce uploads reached through WordPress's multisite rewrites.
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

Place it **before** WordPress's multisite rewrite rules, the `if (!-e $request_filename)` block that contains `rewrite ^(/[^/]+)?(/wp-.*) $2 last;`. When those rules rewrite a request, NGINX skips any rewrite directives that come after them, so this block placed later would never run. If your configuration doesn't have these rewrite rules, you don't need this block.

If your uploads are served by a `location` block with its own `root` or `alias`, this block also stops X-Accel-Redirect downloads. Use **Force Downloads** in that case.

## Redirect only

With the **Redirect only** download method, customers are sent straight to the file, so files can't be blocked. Don't use the rules above with this method, because every download would fail. To stop the directory from listing its files, add:

```nginx
location ~* /woocommerce_uploads/ {
    autoindex off;
}
```

## Changing the download method

Changing the download method in WooCommerce doesn't change your NGINX configuration. If you switch to **Redirect only**, remove the `internal` rules and the multisite block at the same time, or downloads fail while Site Health still reports the directory as protected. If you switch from **Redirect only**, add them back.

## Check your configuration

After reloading NGINX, go to **Tools > Site Health** in your WordPress dashboard. The WooCommerce uploads directory check reports whether files in the WooCommerce uploads directory can be accessed directly from the web. With **Redirect only**, it reports whether the directory can be browsed instead.

If Site Health reports that WooCommerce could not verify uploads directory protection, the checks below show whether your configuration works.

Site Health only checks your site's own address, using a file it creates. It can't see rules that only apply to some file types, `server` blocks for other addresses, or copies held by a cache. So also:

- Unless your store uses **Redirect only**, open the URL of a downloadable file stored in the WooCommerce uploads directory, one whose URL contains `/woocommerce_uploads/`, directly in a private browser window. NGINX should return a 404 Not Found error.
- If your store doesn't use **Redirect only** and your configuration has WordPress's multisite rewrite rules, open that file URL again with an extra folder name, such as `test`, added just before `/wp-content`. For example, `https://example.com/wp-content/uploads/woocommerce_uploads/2026/12/ebook.pdf` becomes `https://example.com/test/wp-content/uploads/woocommerce_uploads/2026/12/ebook.pdf`. If WordPress is installed in a folder such as `/blog`, try the extra folder name both before and after it: `/test/blog/wp-content/...` and `/blog/test/wp-content/...`. NGINX should return 403 Forbidden or 404 Not Found, not the file. Other errors, such as 503 Service Unavailable, don't show that the file is blocked, so try again later.
- With **Redirect only**, take the URL of a downloadable file whose URL contains `/woocommerce_uploads/`, remove the file name, and open the folder that's left, such as `https://example.com/wp-content/uploads/woocommerce_uploads/2026/12/`. It shouldn't list files. Site Health checks the `woocommerce_uploads` directory itself and a test folder it creates inside it, not the folders that hold your files.
- Test a download from an order to make sure customers can still get their files.

The rules only cover the `woocommerce_uploads` directory. Downloadable files stored anywhere else, such as the media library, can be opened by anyone who has the URL.

If your store runs on Apache instead, see [Using Apache server to protect your upload directory](./using_apache_server_to_protect_your_uploads_directory.md). If you do not know which web server you are using, please reach out to your host along with a link to this page.
