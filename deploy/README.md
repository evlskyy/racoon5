# Deploy `/s/<slug>` di Apache/Nginx

These configs are examples for other servers. The local Apache setup on
127.0.0.1:8099 already works. Adjust paths, server name and PHP handler.

## Apache 2.4

1. Enable the rewrite and PHP modules (e.g. `a2enmod rewrite php8.3`).
2. Copy `racoon.conf` into `sites-available/`, edit
   `DocumentRoot` / `ServerName`, then:
   ```bash
   sudo a2ensite racoon
   sudo apache2ctl configtest
   sudo systemctl reload apache2
   ```
3. If using PHP-FPM, replace the `<FilesMatch>` block with a proxy to your
   socket; keep the two `RewriteRule` lines.

## Nginx

1. Copy `racoon.conf` to `/etc/nginx/sites-available/racoon`,
   adjust `root`, `server_name` and the PHP-FPM socket.
2. Symlink into `sites-enabled/` (or include it in `nginx.conf`):
   ```bash
   sudo ln -s /etc/nginx/sites-available/racoon /etc/nginx/sites-enabled/
   sudo nginx -t
   sudo systemctl reload nginx
   ```

## Verify

```bash
curl -I http://HOST/s/<slug>
curl -I http://HOST/s/<slug>.json
```

Expect `200` with `text/html` for the first and `application/json` for the
second. If you get 404, check that the rewrite/regex location is actually
matched and that `public_share.php` is executable/readable by the web user.