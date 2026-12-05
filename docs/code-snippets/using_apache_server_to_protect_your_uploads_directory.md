---
post_title: Using Apache server to protect your upload directory
sidebar_label: Apache server to protect upload directory

current wccom url: https://woocommerce.com/document/digital-downloadable-product-handling/#protecting-your-uploads-directory
---

# Using Apache server to protect your upload directory

WooCommerce adds an `.htaccess` file to the `woocommerce_uploads` directory to stop downloadable product files from being fetched directly by URL. Apache only applies that file when the server configuration allows it. If Site Health reports that files in the WooCommerce uploads directory can be accessed directly from the web on an Apache server, the server is most likely ignoring `.htaccess` files, usually because `AllowOverride` is set to `None`.

In that case, add the rule to the Apache server or virtual host configuration instead. The rules on this page can't go in an `.htaccess` file. If you can't edit the server configuration, for example on shared hosting, send your host a link to this page.

Some hosts put NGINX in front of Apache and let NGINX serve files such as PDFs and images directly. Apache never sees those requests, so neither the `.htaccess` file nor the rules on this page apply, even though Site Health links to this page. Follow [Using NGINX server to protect your upload directory](./using_nginx_server_to_protect_your_uploads_directory.md) on the NGINX server instead. If your server runs OpenLiteSpeed, see [OpenLiteSpeed](#openlitespeed) below.

The rule depends on your store's download method. To check it, go to **WooCommerce > Settings > Products > Downloadable products** and look at **File download method**. **Force downloads** is the default.

Before you start:

- Run `apachectl configtest` to check the configuration for errors before you reload Apache.
- If a cache such as Varnish sits in front of Apache, purge any cached copies of files in `woocommerce_uploads` after adding the rule. The cache keeps serving files it has already stored.

## X-Accel-Redirect/X-Sendfile or Force Downloads

If your store uses the **X-Accel-Redirect/X-Sendfile** or **Force Downloads** download method, add this to your Apache 2.4 server configuration and reload Apache:

```apache
# Block direct access to WooCommerce downloadable product files.
# Customers still get their files through WooCommerce download links.
<DirectoryMatch "/wp-content/uploads/(sites/[0-9]+/)?woocommerce_uploads(/|$)">
    Require all denied
</DirectoryMatch>
```

- Add the rule outside any `<VirtualHost>` section so it covers every virtual host. A rule inside one `<VirtualHost>` only protects requests to that host, for example HTTPS but not HTTP. Site Health only checks your site's own address, so it doesn't notice a host you missed.
- The rule covers folders inside `woocommerce_uploads` and multisite subsites (for example `/wp-content/uploads/sites/2/woocommerce_uploads/`). If your site moves the `wp-content` or uploads directory, change the path in the pattern to match.
- The pattern matches the directory's path on disk, not its URL. If an `Alias` serves the uploads from a directory elsewhere, match that directory instead, for example `<DirectoryMatch "^/mnt/uploads/woocommerce_uploads(/|$)">`.
- Use `Require all denied`, not `deny from all`. The older syntax only works on Apache 2.4 when the `mod_access_compat` module is loaded.
- Customer downloads keep working. With **Force Downloads**, WooCommerce reads the file and sends it itself. With **X-Accel-Redirect/X-Sendfile**, Apache sends the file internally, and this rule doesn't change how that works.
- `<Files>`, `<FilesMatch>` and `<Location>` sections are applied after `<DirectoryMatch>` sections, so one that grants access overrides this rule. For example, `<FilesMatch "\.pdf$"> Require all granted </FilesMatch>` makes PDFs downloadable again, and `<Location "/"> Require all granted </Location>` undoes the whole rule. Check the result as described below.
- For files stored on this server, use your site's own address in the downloadable file URL. If the URL reaches this server through another address, such as another domain name for the same site, WooCommerce treats it as a file on another server and fetches it over the web, and this rule blocks that request. The download then fails, even with **Allow using redirect mode (insecure) as a last resort** turned on, because that setting sends the customer to the same blocked URL.

## Redirect only

With the **Redirect only** download method, customers are sent straight to the file, so files can't be blocked. Don't use the rule above with this method, because every download would fail. To stop the directory from listing its files, add this instead:

```apache
<DirectoryMatch "/wp-content/uploads/(sites/[0-9]+/)?woocommerce_uploads(/|$)">
    Options -Indexes
</DirectoryMatch>
```

## Changing the download method

WooCommerce updates its own `.htaccess` file when you change the download method, but it can't change your server configuration. If you switch to or from **Redirect only**, update the rule in your server configuration at the same time.

## OpenLiteSpeed

OpenLiteSpeed ignores the `deny from all` line in the `.htaccess` file WooCommerce adds, and its server configuration doesn't use Apache's format. If your store uses **X-Accel-Redirect/X-Sendfile** or **Force Downloads**, add this context to the virtual host configuration, before the `/` context, and restart OpenLiteSpeed:

```text
context exp:^/wp-content/uploads/(sites/[0-9]+/)?woocommerce_uploads/ {
  allowBrowse 0
}
```

It blocks every request to the directory, so don't use it with **Redirect only**.

## Check your configuration

After reloading Apache, go to **Tools > Site Health** in your WordPress dashboard. The WooCommerce uploads directory check reports whether files in the WooCommerce uploads directory can be accessed directly from the web. With **Redirect only**, it reports whether the directory can be browsed instead.

If Site Health reports that WooCommerce could not verify uploads directory protection, the checks below show whether your configuration works.

Site Health only checks your site's own address, using a file it creates. It can't see rules that only apply to some file types, virtual hosts for other addresses, or copies held by a cache. So also:

- Unless your store uses **Redirect only**, open the URL of a downloadable file stored in the WooCommerce uploads directory, one whose URL contains `/woocommerce_uploads/`, directly in a private browser window. Apache should return a 403 Forbidden error.
- With **Redirect only**, take the URL of a downloadable file whose URL contains `/woocommerce_uploads/`, remove the file name, and open the folder that's left, such as `https://example.com/wp-content/uploads/woocommerce_uploads/2026/12/`. It shouldn't list files. Site Health checks the `woocommerce_uploads` directory itself and a test folder it creates inside it, not the folders that hold your files.
- Test a download from an order to make sure customers can still get their files.

The rules only cover the `woocommerce_uploads` directory. Downloadable files stored anywhere else, such as the media library, can be opened by anyone who has the URL.

If you do not know which web server you are using, please reach out to your host along with a link to this page.
