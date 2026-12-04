---
post_title: Using Apache server to protect your upload directory
sidebar_label: Apache server to protect upload directory

current wccom url: https://woocommerce.com/document/digital-downloadable-product-handling/#protecting-your-uploads-directory
---

# Using Apache server to protect your upload directory

WooCommerce adds an `.htaccess` file to the `woocommerce_uploads` directory to stop downloadable product files from being fetched directly by URL. Apache only applies that file when the server configuration allows it. If Site Health reports that files in the WooCommerce uploads directory can be accessed directly from the web on an Apache server, the server is most likely ignoring `.htaccess` files, usually because `AllowOverride` is set to `None`.

In that case, add the rule to the Apache server or virtual host configuration instead. The rules on this page can't go in an `.htaccess` file. If you can't edit the server configuration, for example on shared hosting, send your host a link to this page.

The rule depends on your store's download method. To check it, go to **WooCommerce > Settings > Products > Downloadable products** and look at **File download method**. **Force downloads** is the default.

## X-Accel-Redirect/X-Sendfile or Force Downloads

If your store uses the **X-Accel-Redirect/X-Sendfile** or **Force Downloads** download method, add this to your Apache 2.4 server or virtual host configuration and reload Apache:

```apache
# Block direct access to WooCommerce downloadable product files.
# Customers still get their files through WooCommerce download links.
<DirectoryMatch "/wp-content/uploads/(sites/[0-9]+/)?woocommerce_uploads(/|$)">
    Require all denied
</DirectoryMatch>
```

- The rule covers folders inside `woocommerce_uploads` and multisite subsites (for example `/wp-content/uploads/sites/2/woocommerce_uploads/`). If your site moves the `wp-content` or uploads directory, change the path in the pattern to match.
- Use `Require all denied`, not `deny from all`. The older syntax only works on Apache 2.4 when the `mod_access_compat` module is loaded.
- Customer downloads keep working. With **Force Downloads**, WooCommerce reads the file and sends it itself. With **X-Accel-Redirect/X-Sendfile**, Apache sends the file internally, and this rule doesn't change how that works.
- `<Files>`, `<FilesMatch>` and `<Location>` sections are applied after `<DirectoryMatch>` sections, so one that grants access overrides this rule. For example, `<FilesMatch "\.pdf$"> Require all granted </FilesMatch>` makes PDFs downloadable again, and `<Location "/"> Require all granted </Location>` undoes the whole rule. Check the result as described below.

## Redirect only

With the **Redirect only** download method, customers are sent straight to the file, so files can't be blocked. Don't use the rule above with this method, because every download would fail. To stop the directory from listing its files, add this instead:

```apache
<DirectoryMatch "/wp-content/uploads/(sites/[0-9]+/)?woocommerce_uploads(/|$)">
    Options -Indexes
</DirectoryMatch>
```

## Changing the download method

WooCommerce updates its own `.htaccess` file when you change the download method, but it can't change your server configuration. If you switch to or from **Redirect only**, update the rule in your server configuration at the same time.

## NGINX in front of Apache

Some hosts put NGINX in front of Apache and let NGINX serve files such as PDFs and images directly. Apache never sees those requests, so neither the `.htaccess` file nor the rules on this page apply. Follow [Using NGINX server to protect your upload directory](./using_nginx_server_to_protect_your_uploads_directory.md) instead.

## Check your configuration

After reloading Apache, go to **Tools > Site Health** in your WordPress dashboard. The WooCommerce uploads directory check reports whether files in the WooCommerce uploads directory can be accessed directly from the web. With **Redirect only**, it reports whether the directory can be browsed instead.

Site Health tests with a text file it creates, so it can't see rules that only apply to some file types. Unless your store uses **Redirect only**, also open the URL of one of your downloadable files directly in a private browser window and check that it's blocked. Then test a download from an order to make sure customers can still get their files.

If you do not know which web server you are using, please reach out to your host along with a link to this page.
