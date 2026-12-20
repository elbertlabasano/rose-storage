# Production Apache origin

The public application URL is `https://storage.jathnier.com`. Apache's existing
`Apache2.4` Windows service runs automatically and is configured to load
`C:/WebServer/apache/conf/extra/httpd-rose-storage.conf`. The reviewed source is
[`deploy/apache/rose-storage.conf`](../deploy/apache/rose-storage.conf).

The vhost binds only to `127.0.0.1:18010`, serves
`C:/productions/rose-storage/public`, and accepts `storage.jathnier.com`,
`storage.local`, and `storage.test`. Laravel routing is configured in the vhost;
this deployment does not depend on the ignored `public/.htaccess` file. XAMPP's
inherited admin aliases and diagnostic endpoints are denied on this listener.
PHP's upload limit is 50 MiB, matching the application's default, with a 64 MiB
multipart request limit. Access logs omit query strings and referrers to avoid
recording signed download credentials.

## Cloudflare cutover

Activate the installed configuration first. If the deployment shell cannot
control Windows services, open **PowerShell as Administrator** and run:

```powershell
& C:/WebServer/apache/bin/httpd.exe -t
if ($LASTEXITCODE -ne 0) { throw 'Apache configuration validation failed.' }
Restart-Service Apache2.4
curl.exe --fail http://127.0.0.1:18010/up -H "Host: storage.jathnier.com" -H "X-Forwarded-Proto: https"
```

Do not change the tunnel until that health check succeeds. Apache's `-k restart`
can log a Windows service access-denied error while returning exit code zero;
always verify the listener and health response after a reload.

After the new origin has passed its local checks, edit the existing published
application route in Cloudflare Tunnel:

| Setting | Value |
| --- | --- |
| Public hostname | `storage.jathnier.com` (keep existing DNS and hostname) |
| Service type | `HTTP` |
| Service URL | `127.0.0.1:18010` (full URL: `http://127.0.0.1:18010`) |
| Additional application settings > HTTP > HTTP Host Header | `storage.jathnier.com` |

The Host override must be the public hostname, without a scheme, path, or port.
Do not set it to `storage.local`: this application uses the request host for
public and signed URLs and deliberately does not trust `X-Forwarded-Host`.
Keep Cloudflare forwarding `X-Forwarded-Proto: https`. The origin is HTTP on the
same machine; no origin certificate or TLS-verification override is needed.

Confirm `https://storage.jathnier.com/up` returns 200, then check sign-in (including
SSO if used), upload, public preview, and issuing/downloading a fresh private URL.
Only after those checks, stop this project's `php artisan serve --port=8010`
process and remove its startup task. Do not stop other PHP apps or tunnels.
If cutover fails, restore the route's original service URL,
`http://127.0.0.1:8010`, while the old origin is still running.

## Environment and maintenance

Keep these production values in the private `.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://storage.jathnier.com
TRUSTED_PROXIES=127.0.0.1,::1
SESSION_SECURE_COOKIE=true
KEYCLOAK_REDIRECT_URI=https://storage.jathnier.com/auth/keycloak/callback
```

After changing `.env`, run `C:/WebServer/php/php.exe artisan config:cache` from
the project directory. Do not change the application key, credentials, public
hostname, or registered SSO redirect for this migration. Production login uses
HTTPS; secure session cookies are not sent to a plain HTTP local alias.

To update the vhost, copy the reviewed source to the installed config, validate
with `C:/WebServer/apache/bin/httpd.exe -t`, and reload using
`C:/WebServer/apache/bin/httpd.exe -k restart -n Apache2.4` from an elevated shell.
The include is appended after XAMPP's other configuration files. Preserve the
timestamped Apache configuration backups when making subsequent changes.

For a local health check without editing the hosts file:

```powershell
curl.exe -i http://127.0.0.1:18010/up -H "Host: storage.jathnier.com" -H "X-Forwarded-Proto: https"
```

An optional Windows hosts entry `127.0.0.1 storage.local storage.test` lets a local
browser resolve the aliases; include `:18010` in the URL. It is unnecessary for
the tunnel. Apache is managed by the existing Windows service; do not start
Artisan on port 18010.
