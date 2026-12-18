<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Upload files and read objects with the Rose Storage API.">
    <title>Storage API guide — Rose Storage</title>
    <link rel="icon" href="{{ asset('brand/rose-logo-transparent.png') }}">
    <link rel="stylesheet" href="{{ asset('css/rose-brand.css') }}?v=2">
    <link rel="stylesheet" href="{{ asset('css/storage-api.css') }}">
</head>
<body class="home-page">
@include('partials.brand-icons')
<a class="skip-link" href="#main">Skip to content</a>
<header class="site-header shell">
    <a class="brand-lockup" href="{{ route('home') }}"><img src="{{ asset('brand/rose-logo-transparent.png') }}" alt="Rose Bakeshop" width="86" height="63"><span>Storage<span class="brand-caption">Developer guide</span></span></a>
    <nav aria-label="Main navigation"><a class="button button-small" href="{{ route('dashboard') }}">Open dashboard <svg><use href="#icon-arrow"/></svg></a></nav>
</header>
<main id="main" class="shell api-guide">
@php
    // Fail closed if an old cached public route still tries to render this view.
    abort_unless(request()->routeIs('api.documentation'), 404);
@endphp
    <div class="api-intro"><p class="eyebrow">STORAGE API</p><h1>Upload once.<br><span class="script">Read when you need it.</span></h1><p>A practical guide to uploading files and reading objects from your application.</p></div>
    <nav class="api-sections" aria-label="On this page"><a href="#guide-dashboard">Use the dashboard</a><a href="#guide-prepare">Before you start</a><a href="#guide-upload">Upload</a><a href="#guide-metadata">Read metadata</a><a href="#guide-download">Read file contents</a><a href="#guide-errors">Errors</a></nav>
    <section id="guide-dashboard"><p class="eyebrow">START IN THE DASHBOARD</p><h2>Create a bucket, upload, and share</h2>
        <ol><li>Open <strong>Buckets</strong> and create a bucket, such as <code>product-photos</code>. Names use lowercase letters, numbers, dots, or hyphens.</li><li>Select the bucket, choose a file, and select <strong>Private</strong> or <strong>Public</strong> before uploading. Private is the default.</li><li>Use the file row’s link button to copy a public URL or create a private link valid for 15 minutes. Use the download button to save the file.</li><li>For another application, copy the bucket ID and upload endpoint from the selected bucket. Create a scoped token under <strong>Access tokens</strong>, then follow the API examples below.</li></ol>
        <p>Use the bucket and credential page controls to reach older entries. Tokens have separate <strong>Active</strong>, <strong>Expired</strong>, and <strong>All credentials</strong> filters. This guide is available only to configured administrators signed in with full access.</p>
    </section>
    <section id="guide-prepare"><p class="eyebrow">01 / PREPARE</p><h2>Bring a bucket and an access token</h2>
        <ol><li>Sign in to the <a href="{{ route('dashboard') }}">dashboard</a>. Select an existing bucket and copy its <strong>Bucket ID</strong>.</li><li>Under <strong>Access tokens</strong>, create a token with <code>objects:write</code> for uploads and <code>objects:read</code> for metadata and private links. Copy the token when it is shown.</li><li>Use the origin of your storage installation as <code>BASE_URL</code>. This page is served from <code>{{ request()->getSchemeAndHttpHost() }}</code>.</li></ol>
        <p>Examples below use Bash and cURL. In Windows, use Git Bash or WSL. Replace the placeholder values before running them.</p>
        <div class="api-code"><button type="button" class="copy-code">Copy</button><pre><code>BASE_URL='{{ request()->getSchemeAndHttpHost() }}'
TOKEN='YOUR_ACCESS_TOKEN'
BUCKET_ID='YOUR_BUCKET_UUID'</code></pre></div>
        <aside>Keep the access token on your backend. Do not put it in public browser JavaScript, source control, or file URLs. The token can access only objects and buckets owned by its user.</aside>
        <h3>Choose an expiry and browser access</h3>
        <p>The dashboard offers expiry presets or a specific date and time. Expiry is fixed: using a token does not extend it. Expired credentials are shown in the <strong>Expired</strong> filter. To rotate a token, create its replacement, update your client, then revoke the old one.</p>
        <p>For browser integrations, you may list exact allowed origins such as <code>https://app.example.com</code> or <code>http://localhost:3000</code>, one per line. Include the scheme and port; paths and wildcards are not accepted. Restricted tokens require a matching <code>Origin</code> header; leave this field empty for backend clients. Non-browser clients can spoof this header, so keep tokens private and use limited permissions. Public and signed download links are separate sharing credentials.</p>
        <p>API token creation uses <code>POST /api/access-tokens</code> with <code>name</code>, <code>abilities</code>, optional <code>allowed_origins</code>, and either <code>expires_in</code> (seconds) or <code>expires_at</code> (ISO-8601 with timezone). Scoped token managers cannot grant permissions they lack or extend a delegated token past their own expiry. Revoking a parent also revokes its delegated tokens.</p>
    </section>
    <section id="guide-upload"><p class="eyebrow">02 / UPLOAD</p><h2>Send a file to your bucket</h2><p><span class="api-method">POST</span> <code>/api/buckets/{bucket_id}/objects</code> · Requires <code>objects:write</code></p>
        <p>Send <code>multipart/form-data</code> with a required <code>file</code> field. The optional <code>visibility</code> field accepts <code>private</code> (the default) or <code>public</code>. Let cURL set the multipart Content-Type and boundary.</p>
        <div class="api-code"><button type="button" class="copy-code">Copy</button><pre><code>curl --fail-with-body "$BASE_URL/api/buckets/$BUCKET_ID/objects" \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json' \
  -F 'file=@/path/to/photo.png' \
  -F 'visibility=private'</code></pre></div>
        <p>The current application limit is <strong>{{ config('storage.max_upload_mb') }} MB per file</strong>. Your web server or proxy may impose a smaller limit. Allowed file types: {{ implode(', ', config('storage.allowed_mimes')) }}. Validation checks the detected file type.</p>
        <h3>Successful response · 201 Created</h3><p>Save <code>data.id</code> as the object ID. It is different from the bucket ID. Example response (values abbreviated):</p>
        <div class="api-code"><button type="button" class="copy-code">Copy</button><pre><code>{
  "data": {
    "id": "OBJECT_UUID",
    "bucket_id": "BUCKET_UUID",
    "name": "photo.png",
    "mime_type": "image/png",
    "size": 18432,
    "checksum": "SHA256_HEX_DIGEST",
    "visibility": "private",
    "created_at": "2026-10-30T08:00:00.000000Z",
    "public_url": null
  }
}</code></pre></div>
    </section>
    <section id="guide-metadata"><p class="eyebrow">03 / METADATA</p><h2>Read an object's details</h2><p><span class="api-method">GET</span> <code>/api/objects/{object_id}</code> · Requires <code>objects:read</code></p><p>This returns JSON metadata in the same <code>data</code> structure as the upload response. File size is in bytes. It does not return the file contents.</p>
        <div class="api-code"><button type="button" class="copy-code">Copy</button><pre><code>OBJECT_ID='YOUR_OBJECT_UUID'

curl --fail-with-body "$BASE_URL/api/objects/$OBJECT_ID" \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json'</code></pre></div>
    </section>
    <section id="guide-download"><p class="eyebrow">04 / FILE CONTENTS</p><h2>Read or download the file</h2><h3>Public objects</h3><p>Upload with <code>visibility=public</code> to receive a <code>data.public_url</code>. Public images use <code>/images/{bucket-name}/{object_id}.png</code> (or <code>.jpg</code>, <code>.gif</code>, <code>.webp</code>, matching the image format). Use the returned URL directly in <code>&lt;img src="…"&gt;</code>. It loads in one request without a token. The bucket folder is its name, and the image must remain public. Other file types and existing public links use <code>GET /api/objects/{object_id}/public</code>.</p>
        <h3>Embed a public image</h3><p>Save the returned <code>data.public_url</code> in your application or database and use it as the image source. Replace the example object ID with the uploaded image’s ID:</p>
        <div class="api-code"><button type="button" class="copy-code">Copy</button><pre><code>&lt;img
  src="{{ request()->getSchemeAndHttpHost() }}/images/product-photos/OBJECT_UUID.png"
  alt="Product photo"
  width="300"
  loading="lazy"
&gt;</code></pre></div>
        <p>The browser requests the image directly; no separate metadata API call or bearer token is needed each time it displays. Images currently use <code>no-store</code>, so repeat loads download the bytes again and use server bandwidth. Public image URLs have no expiry, but return 404 after the object is made private or deleted.</p>
        <p>The bucket folder in the URL is an application route. Uploads remain in private storage outside the public web directory, and the application checks visibility before serving them.</p>
        <div class="api-code"><button type="button" class="copy-code">Copy</button><pre><code>curl --fail-with-body "$BASE_URL/api/objects/$OBJECT_ID/public" \
  --output photo.png</code></pre></div>
        <h3>Private objects</h3><p>First request a signed download URL from your backend:</p><p><span class="api-method">POST</span> <code>/api/objects/{object_id}/private-url</code> · Requires <code>objects:read</code></p>
        <div class="api-code"><button type="button" class="copy-code">Copy</button><pre><code>curl --fail-with-body -X POST "$BASE_URL/api/objects/$OBJECT_ID/private-url" \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  --data '{"expires_in": 300}'</code></pre></div>
        <p>Returns <code>200 OK</code> with top-level <code>url</code> and <code>expires_at</code> fields (no <code>data</code> wrapper). <code>expires_in</code> is in seconds, defaults to {{ min(3600, config('storage.private_url_max_seconds')) }}, and accepts 1–{{ config('storage.private_url_max_seconds') }} seconds.</p>
        <div class="api-code"><button type="button" class="copy-code">Copy</button><pre><code>{
  "url": "{{ request()->getSchemeAndHttpHost() }}/api/objects/OBJECT_UUID/private?expires=...&amp;signature=...",
  "expires_at": "2026-10-30T08:05:00.000000Z"
}</code></pre></div>
        <p>Copy the full returned <code>url</code> and download it without an Authorization header. Keep its query string intact and quote it in your shell.</p>
        <div class="api-code"><button type="button" class="copy-code">Copy</button><pre><code>DOWNLOAD_URL='PASTE_THE_FULL_RETURNED_URL_HERE'
curl --fail-with-body "$DOWNLOAD_URL" --output photo.png</code></pre></div>
        <aside>A signed URL grants access to anyone who has it until it expires. Use a short lifetime and avoid logging or publicly sharing it. Generate a new URL when it expires.</aside>
        <p>The <code>/images/…</code> route displays supported public images inline. The public and private <code>/api/objects/…</code> download routes return an attachment filename, so a browser normally downloads the file when you open them.</p>
    </section>
    <section id="guide-errors"><p class="eyebrow">WHEN A REQUEST FAILS</p><h2>Common responses</h2><dl class="api-errors"><dt>401 Unauthorized</dt><dd>The bearer token is missing, invalid, revoked, or expired.</dd><dt>403 Forbidden</dt><dd>The token lacks the required ability, or the signed download link is invalid or expired.</dd><dt>404 Not Found</dt><dd>The object or bucket does not exist or belongs to another user. Public downloads also return this for private objects.</dd><dt>422 Unprocessable Content</dt><dd>Check the JSON <code>errors</code> fields for invalid files, visibility, or expiry values.</dd><dt>413 Payload Too Large</dt><dd>The upload exceeds a web server or proxy request limit.</dd><dt>429 Too Many Requests</dt><dd>Uploads or private-link requests have hit their rate limit. Wait before retrying.</dd></dl><p>Metadata and upload requests should include <code>Accept: application/json</code> to receive API error responses.</p></section>
