# WIPS Storage API

## Manual encrypted upload backups

Administrators can open `/backups` (or choose **Backups** in the dashboard) to
download SQL and encrypted file ZIPs, open Drive, and re-download recent exports.
Set `BACKUP_ADMIN_USER_IDS` to the authorized account IDs. SQL requires the configured
`BACKUP_MYSQL_DUMP_BINARY`. `BACKUP_GOOGLE_DRIVE_FOLDER_ID` is an optional folder
link only; uploads remain manual. SQL exports are not encrypted.

Set `BACKUP_ZIP_PASSWORD` in `.env` to a password of at least 12 characters, then
run `php artisan storage:backup` without prompts. The command saves an AES-256 encrypted ZIP in
`storage/app/private/backups` and prints its full path. Upload it to Google Drive
yourself. No Google API credentials, automatic schedule, or server-side upload is used.

The first ZIP includes all registered uploads; later ZIPs include new/changed files.
All entry contents, including the manifest and recovery instructions, are encrypted.
ZIP entry names remain visible. Keep every required incremental ZIP and its password,
plus a separate database backup. Keep `.env` private and preserve old passwords if you change the setting.
Use an AES-capable ZIP extractor. Temporary disk space must fit sources plus the ZIP.

`php artisan storage:backup-status` reports local export progress, not confirmed
Google Drive uploads. Use `--limit=100` for smaller archives; the default includes
all pending files. See [manual backup instructions](docs/manual-backups.md) for
setup, recovery, and retention details. PHP ZIP with AES support is required.

A small Laravel object-storage API with the core S3-style workflow:

- authenticated users create buckets;
- users upload objects as multipart form data;
- objects stay on a private filesystem disk;
- public objects are served through a public URL;
- private access uses an application-signed URL with an expiration time.

## Requirements

- PHP 8.2+
- Composer
- MySQL or MariaDB (local default); SQLite is used for isolated tests
- The PHP fileinfo extension

## Setup

~~~
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve
~~~

Before running migrations, create the MySQL database and configure `DB_*` in `.env`.
The local defaults use `127.0.0.1:3306`, database `rose_storage`, user `root`, and
an empty password for local XAMPP. Use your server's credentials when deploying.

~~~
CREATE DATABASE rose_storage CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
~~~

Set APP_URL to the URL clients will use. The default local disk stores files under storage/app/private, which is deliberately not web-readable. To use S3 or an S3-compatible service, set FILESYSTEM_DISK=s3 and the normal AWS_* variables. Keep the bucket private; the Laravel download endpoints enforce visibility and signatures.

## API

### HTTPS behind a reverse proxy

For this Windows production server, see the [Apache vhost and Cloudflare Tunnel
cutover instructions](docs/production-vhost.md).

When the proxy terminates HTTPS and connects to Laravel over HTTP, it must pass
`X-Forwarded-Proto: https` and preserve the public `Host` header. Rose Storage
trusts the forwarded scheme only from addresses in `TRUSTED_PROXIES`; the default
is `127.0.0.1,::1` for the local Cloudflare Tunnel origin. Keep that origin bound
to loopback. For a separate reverse proxy, configure its exact IPs or CIDR ranges.
Forwarded host, port and prefix headers are not trusted by this configuration.

Set `APP_URL` to the public HTTPS URL, then run `php artisan config:cache` after
deploying the proxy configuration. `APP_URL` alone does not change the scheme of
incoming HTTP requests. Both signed-URL creation and subsequent download requests
must pass through the trusted proxy with the correct forwarded scheme; otherwise
the URL can be HTTP or its absolute signature can fail validation. Direct local
HTTP development requests keep working without forwarded headers.

Test the complete private upload, link issuance, and token-free HTTPS download
when enabling an integration such as Rose Doc. Do not rewrite an already-issued
signed URL from HTTP to HTTPS: request a fresh link after the proxy fix.

All authenticated calls use Authorization: Bearer <token>.

Register:

~~~
POST /api/auth/register
Content-Type: application/json

{"name":"Ada","email":"ada@example.com","password":"a-strong-password","password_confirmation":"a-strong-password"}
~~~

Create a bucket:

~~~
POST /api/buckets
Authorization: Bearer <token>
Content-Type: application/json

{"name":"media"}
~~~

Upload:

~~~
curl -X POST http://localhost:8000/api/buckets/{bucket_id}/objects \
  -H "Authorization: Bearer {token}" \
  -F "file=@./photo.jpg" \
  -F "visibility=public"
~~~

The upload response includes `public_url` only for public objects. Public images use
`/images/{bucket-name}/{object-id}.png` (or `.jpg`, `.gif`, `.webp`, based on the
detected image type). The bucket folder is its name, such as `product-photos`.
Use the returned URL directly:

~~~html
<img src="https://storage.rosebakeshop.net/images/product-photos/OBJECT_UUID.png" alt="Product photo">
~~~

Images are streamed inline in one request, without authentication or redirects.
The route verifies the bucket name, object ID, image format and public visibility.
Bucket names can repeat across users; the object UUID identifies the correct file.
Changing an image to private or deleting it makes its public URL return 404.
Existing `/api/objects/{object-id}/public` links keep working, and other public
file types continue to use that endpoint. No storage files need to be moved.
Rebuild any route cache when deploying the new image endpoint.

To issue a private URL:

~~~
POST /api/objects/{object_id}/private-url
Authorization: Bearer <token>
Content-Type: application/json

{"expires_in":3600}
~~~

expires_in is in seconds and is capped by PRIVATE_URL_MAX_SECONDS (24 hours by default). The returned URL contains Laravel's signed-route expires and signature parameters. It can be used without a bearer token until it expires:

~~~
curl -L "{private_url}" -o downloaded-file
~~~

Change visibility at any time:

~~~
PATCH /api/objects/{object_id}/visibility
Authorization: Bearer <token>
Content-Type: application/json

{"visibility":"private"}
~~~

## Security decisions

- Every bucket and object is owner-scoped. Unauthorized resources return 404 to avoid confirming that an ID exists.
- Object keys are server-generated UUID paths; client filenames are metadata only, so traversal and overwrite attacks are avoided.
- Uploads have an allowlist of file types and a configurable size limit (STORAGE_MAX_UPLOAD_MB, 50 MB by default). MIME type is detected from the uploaded content.
- Files are written to a private disk and streamed by Laravel with X-Content-Type-Options: nosniff.
- Private URLs are signed with APP_KEY, expire server-side, and are rate-limited when issued.
- Authentication, uploads, and URL issuance have separate rate limits.
- Login replaces prior api tokens for that user; logout revokes the current token, and Sanctum tokens expire after SANCTUM_DEFAULT_TOKEN_MINUTES (one day by default).
- Keep APP_DEBUG=false in production, serve only over HTTPS, rotate APP_KEY only with a migration plan, and use a least-privilege IAM user for S3.
- For production S3, use bucket-level public access blocks. The API's public URL is intentionally an application URL, not a public S3 object URL.

## Checks

Tests use `tests/bootstrap.php` to ignore the real configuration cache and force
SQLite `:memory:` before application providers boot. A test-only connection factory
rejects persistent databases, including explicitly requested/reconfigured MySQL
connections and disk-backed SQLite. `RefreshDatabase` operates only on in-memory
test data. Run tests through this repository's `phpunit.xml` (`composer test`,
`php artisan test`, or `php vendor/bin/phpunit`); the shared test base refuses to
boot without the safety bootstrap. This guard covers Laravel database connections
in tests, not direct PDO connections or manually run Artisan migration commands.

~~~
php artisan test
php artisan route:list --path=api
~~~

The token form's submit/refresh race checks use Node.js 18+ and the PHP CLI,
without browser packages or access to a persistent database:

~~~
node --test tests/Frontend/token-form.test.cjs
~~~


Never commit .env.
Keep your S3 bucket private and enable Block Public Access.
Use a least-privilege AWS IAM user.
Use HTTPS only.
Keep private URLs short-lived, such as 15–60 minutes.
Add storage quotas to prevent users filling the disk.
Consider antivirus/content scanning for untrusted uploads.
Never expose Sanctum bearer tokens in browser JavaScript or URLs.
## Dashboard and access tokens

The **API guide** is available inside the dashboard to every signed-in, active
user. No administrator allowlist is required, and guide access does not grant
backup-export permissions. Its content is served by authenticated `GET /api/documentation` and
is never embedded in the public dashboard/login HTML. Guests, inactive users,
and expired or revoked credentials cannot retrieve it. The old
`/docs/storage-api` address redirects to `/dashboard#guide`; the public home page
has no guide link. Guide responses use `Cache-Control: private, no-store`.
Open `/dashboard#guide` after signing in. Clear or rebuild the route cache when
deploying this endpoint, then refresh the dashboard.

Open `/dashboard` after starting the app. Sign in with an API account to browse buckets, preview public images, upload files, create buckets, and request temporary links for private objects.

The dashboard also creates scoped Sanctum access tokens. A token is displayed only once. Give a client only the permissions it needs:

~~~
POST /api/access-tokens
Authorization: Bearer <full-access-token>
Content-Type: application/json

{
  "name": "Image uploader",
  "abilities": ["buckets:read", "objects:write"],
  "expires_in": 86400
}
~~~

Use the returned `token` as a bearer token from a core PHP client. Available abilities are `buckets:read`, `buckets:write`, `objects:read`, `objects:write`, `objects:delete`, and `tokens:manage`. List or revoke tokens with `GET /api/access-tokens` and `DELETE /api/access-tokens/{id}`. Never put an access token in a public URL or commit it to source control.

Token expiry is fixed and does not extend when used. Set `expires_in` (seconds,
minimum 60), or `expires_at` (an ISO-8601 date/time with a timezone), but not both.
Omitting both uses `SANCTUM_TOKEN_DEFAULT_SECONDS` (24 hours), capped by
`SANCTUM_TOKEN_MAX_SECONDS` (one year). Explicit null/zero lifetimes are rejected.
The dashboard offers presets and a custom date/time, shows the precise local expiry
and remaining lifetime, and lists active credentials separately from expired ones.
Existing legacy tokens keep their recorded expiry; tokens without one are labeled.
Rotate credentials by issuing a replacement, updating clients, then revoking the old token.

An optional `allowed_origins` array limits a token to exact browser origins:

~~~json
{
  "name": "Website reader",
  "abilities": ["buckets:read", "objects:read"],
  "expires_in": 604800,
  "allowed_origins": ["https://app.example.com", "http://localhost:3000"]
}
~~~

Origins include the scheme, hostname and optional port, with no path or wildcards.
Subdomains and different ports are separate origins. Restricted tokens require a
matching `Origin` header on every authenticated call; missing/invalid origins are
rejected with 401. CORS preflights work without a token and authorize no data access;
the actual request must pass authentication, origin and permission checks. Listed
token origins are enabled for CORS automatically, without sending browser cookies.
`CORS_ALLOWED_ORIGINS` still governs unrestricted tokens and unauthenticated APIs.
Leave the array empty/omit it for server integrations that do not send `Origin`.
**Origin restrictions do not authenticate a server:** non-browser clients can spoof
that header. Protect bearer tokens and use permission scopes. Public and signed
download URLs are separate sharing credentials and are not bound to token origins.

Scoped tokens with `tokens:manage` can issue only a subset of their permissions.
Delegated credentials inherit origin restrictions, cannot outlive their parent,
and are revoked with it (up to eight delegation levels). Full-access browser logins
create independent integration credentials so signing out preserves integrations.
Disabling a local account blocks all its bearer tokens immediately. Token history
accepts `?status=active|expired|all&page=1` and returns pagination and policy metadata.
All token creation/history responses and object downloads use `no-store`.

When deploying this update, run `php artisan migrate` to add the token origin and
delegation columns, and rebuild any configuration, route and view caches. Previously
cached public files may remain available until their old one-hour cache lifetime ends.
## Rose Account SSO

The login page also supports Rose Account sign-in through Keycloak. It links
existing active users by `users.idcode`; it does not provision accounts or grant
administrator access. See [SSO setup and account linking](docs/rose-sso.md) for
the client settings, local HTTP callback, production HTTPS setup, and logout policy.

## Local admin seeder

Set the optional `SEED_ADMIN_*` values in `.env`, then run:

~~~powershell
php artisan db:seed
~~~

The local defaults are `admin@example.com` / `ChangeMeNow!123`. Change `SEED_ADMIN_PASSWORD` before using the seeder. The seeder is disabled when `APP_ENV=production`.

& "D:\WebServer\php\php.exe" artisan serve --port=8006
