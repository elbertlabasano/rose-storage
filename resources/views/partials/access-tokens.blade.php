<section id="tokensView" class="view-panel hidden">
    <div><p class="eyebrow">SECURITY AND ACCESS</p><h1 class="mt-2 text-3xl font-extrabold tracking-tight text-slate-950 sm:text-4xl">Access tokens</h1><p class="mt-2 text-sm text-slate-500">Give each integration its own permissions, expiry, and browser access.</p></div>
    <div class="token-layout">
        <div class="token-card token-create">
            <h2>Create access token</h2><p class="token-muted">The secret is shown once. Store it securely.</p>
            <form id="tokenForm" class="token-form">
                <div><label for="tokenName">Token name</label><input id="tokenName" placeholder="Production uploader" required maxlength="80" autocomplete="off"></div>
                <div><label for="tokenExpiry">Expires after</label><select id="tokenExpiry" required>
                    <option value="3600">1 hour</option><option value="86400" selected>24 hours</option><option value="604800">7 days</option><option value="2592000">30 days</option><option value="7776000">90 days</option><option value="31536000">1 year</option><option value="custom">Choose date and time</option>
                </select><div id="tokenCustomExpiryField" class="token-custom-expiry" hidden><label for="tokenExpiresAt">Expiry date and time</label><input id="tokenExpiresAt" type="datetime-local"></div><p id="tokenExpiryPreview" class="token-help" aria-live="polite"></p></div>
                <div><label for="tokenOrigins">Allowed browser origins <span class="token-optional">Optional</span></label><textarea id="tokenOrigins" rows="3" placeholder="https://app.example.com&#10;http://localhost:3000" aria-describedby="tokenOriginsHelp"></textarea><p id="tokenOriginsHelp" class="token-help">One origin per line, including https:// and any port. No paths or wildcards. Leave empty for unrestricted use, including server clients. Restricted tokens require a matching Origin header; non-browser clients can spoof it. Shared download links are separate and aren’t restricted by this list.</p></div>
                <fieldset><legend>Permissions</legend><div class="token-permissions">
                    @foreach (['buckets:read' => 'Read buckets', 'buckets:write' => 'Create buckets', 'objects:read' => 'Read objects', 'objects:write' => 'Upload / change visibility', 'objects:delete' => 'Delete objects', 'tokens:manage' => 'Manage tokens'] as $ability => $label)
                        <label><input type="checkbox" name="ability" value="{{ $ability }}" @checked(in_array($ability, ['buckets:read', 'objects:read']))><span>{{ $label }}</span></label>
                    @endforeach
                </div></fieldset>
                <p id="tokenDelegationHint" class="token-help" hidden></p>
                <button id="createTokenButton" type="submit" class="button">Generate token</button>
                <p id="tokenFormStatus" class="token-form-status" role="status"></p>
            </form>
            <div id="newToken" class="token-secret" aria-live="polite" hidden></div>
        </div>
        <div class="token-card token-credentials">
            <div class="token-list-heading"><div><h2>Your credentials</h2><p class="token-muted">Expiry times are shown in your local time zone.</p></div><button id="refreshTokens" type="button" class="token-secondary">Refresh</button></div>
            <div class="token-list-toolbar"><label for="tokenStatusFilter">Show <select id="tokenStatusFilter"><option value="active">Active</option><option value="expired">Expired</option><option value="all">All credentials</option></select></label><span id="tokenTotal" class="token-muted" aria-live="polite"></span></div>
            <div id="tokenList" class="token-list" aria-live="polite"></div>
            <div class="token-pagination"><button id="previousTokenPage" type="button" class="token-secondary" disabled>Previous</button><span id="tokenPageLabel">Page 1</span><button id="nextTokenPage" type="button" class="token-secondary" disabled>Next</button></div>
        </div>
    </div>
</section>
