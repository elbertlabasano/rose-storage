    var tokenPage = 1;
    var tokenRequest = 0;
    var tokenClockOffset = 0;
    var tokenMaxSeconds = {{ max(60, (int) config('sanctum.token_max_seconds', 31536000)) }};
    var tokenDefaultSeconds = {{ min(max(60, (int) config('sanctum.token_default_seconds', 86400)), max(60, (int) config('sanctum.token_max_seconds', 31536000))) }};
    var tokenRows = [];
    var currentTokenId = null;
    var tokenFormConfigured = false;
    var abilityLabels = { 'buckets:read': 'Read buckets', 'buckets:write': 'Create buckets', 'objects:read': 'Read objects', 'objects:write': 'Upload / change visibility', 'objects:delete': 'Delete objects', 'tokens:manage': 'Manage tokens', '*': 'Full access' };

    function tokenNow() { return Date.now() + tokenClockOffset; }
    function tokenDate(value) { return new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }); }
    function localDateInput(date) { return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16); }
    function expiryChoice() {
        var value = document.getElementById('tokenExpiry').value;
        return value === 'custom' ? new Date(document.getElementById('tokenExpiresAt').value).getTime() : tokenNow() + Number(value) * 1000;
    }
    function updateExpiryPreview() {
        var custom = document.getElementById('tokenExpiry').value === 'custom';
        var input = document.getElementById('tokenExpiresAt');
        document.getElementById('tokenCustomExpiryField').hidden = !custom;
        input.required = custom;
        input.min = localDateInput(new Date(tokenNow() + 60000));
        input.max = localDateInput(new Date(tokenNow() + tokenMaxSeconds * 1000));
        var time = expiryChoice();
        document.getElementById('tokenExpiryPreview').textContent = !Number.isFinite(time) ? 'Choose a future date and time in your local time zone.' : 'Expires ' + tokenDate(time) + ' (' + Intl.DateTimeFormat().resolvedOptions().timeZone + '). Expiry is fixed; using the token does not extend it.';
    }
    function configureTokenForm(meta) {
        tokenClockOffset = Date.parse(meta.server_now) - Date.now();
        currentTokenId = meta.current_token_id;
        tokenMaxSeconds = meta.max_expiry_seconds;
        tokenDefaultSeconds = meta.default_expiry_seconds;
        var select = document.getElementById('tokenExpiry');
        Array.from(select.options).forEach(function (option) { option.disabled = option.value !== 'custom' && Number(option.value) > tokenMaxSeconds; });
        if (!tokenFormConfigured || !select.value || select.selectedOptions[0].disabled) {
            var preferred = Array.from(select.options).find(function (option) { return Number(option.value) === tokenDefaultSeconds && !option.disabled; });
            select.value = preferred ? preferred.value : 'custom';
        }
        tokenFormConfigured = true;
        var dateInput = document.getElementById('tokenExpiresAt');
        if (!dateInput.value && tokenMaxSeconds >= 60) dateInput.value = localDateInput(new Date(tokenNow() + tokenDefaultSeconds * 1000));
        document.querySelectorAll('input[name="ability"]').forEach(function (input) {
            input.disabled = meta.available_abilities.indexOf(input.value) < 0;
            if (input.disabled) input.checked = false;
        });
        document.getElementById('createTokenButton').disabled = document.getElementById('tokenForm').dataset.submitting === 'true' || tokenMaxSeconds < 60;
        var hint = document.getElementById('tokenDelegationHint');
        hint.hidden = !meta.inherited_origins.length;
        hint.textContent = 'Inherited browser origins: ' + meta.inherited_origins.join(', ') + '. Leave the field empty to keep these restrictions.';
        updateExpiryPreview();
    }
    function badge(text, type) {
        var span = document.createElement('span'); span.className = 'token-badge' + (type ? ' token-badge-' + type : ''); span.textContent = text; return span;
    }
    function renderTokens() {
        var list = document.getElementById('tokenList'); list.textContent = '';
        if (!tokenRows.length) {
            var empty = document.createElement('p'); empty.className = 'token-empty'; empty.textContent = 'No ' + (document.getElementById('tokenStatusFilter').value === 'all' ? '' : document.getElementById('tokenStatusFilter').value + ' ') + 'credentials to show.'; list.appendChild(empty); return;
        }
        tokenRows.forEach(function (item) {
            var expired = item.expires_at && Date.parse(item.expires_at) <= tokenNow();
            var row = document.createElement('article'); row.className = 'token-row' + (expired ? ' token-row-expired' : '');
            var heading = document.createElement('div'); heading.className = 'token-row-heading';
            var title = document.createElement('h3'); title.className = 'token-row-title'; title.appendChild(document.createTextNode(item.name));
            title.appendChild(badge(expired ? 'Expired' : 'Active', expired ? 'expired' : 'active'));
            if (String(item.id) === String(currentTokenId)) title.appendChild(badge('Current session'));
            if (item.parent_token_id) title.appendChild(badge('Delegated'));
            var revoke = document.createElement('button'); revoke.type = 'button'; revoke.className = 'token-revoke'; revoke.textContent = expired ? 'Remove' : 'Revoke'; revoke.setAttribute('aria-label', revoke.textContent + ' ' + item.name);
            revoke.addEventListener('click', async function () {
                if (!confirm('Revoke "' + item.name + '" and any tokens delegated from it?' + (String(item.id) === String(currentTokenId) ? ' This is your current dashboard token.' : ''))) return;
                revoke.disabled = true;
                try {
                    await api('/access-tokens/' + item.id, { method: 'DELETE' });
                    if (String(item.id) === String(currentTokenId)) {
                        token = ''; sessionStorage.removeItem('wips_dashboard_token'); tokenRows = []; list.textContent = ''; showLogin();
                    } else { await loadTokens(); }
                } catch (error) { setStatus(appStatus, error.message, true); revoke.disabled = false; }
            });
            heading.appendChild(title); heading.appendChild(revoke); row.appendChild(heading);
            var permissions = document.createElement('p'); permissions.className = 'token-row-permissions'; permissions.textContent = item.abilities.map(function (ability) { return abilityLabels[ability] || ability; }).join(' · '); row.appendChild(permissions);
            var origins = document.createElement('p'); origins.className = 'token-row-origins'; origins.textContent = item.allowed_origins.length ? 'Browser origins: ' + item.allowed_origins.join(', ') : 'Unrestricted origins · browser and server clients'; row.appendChild(origins);
            var footer = document.createElement('div'); footer.className = 'token-row-footer';
            var expiry = document.createElement('span'); expiry.textContent = item.expires_at ? (expired ? 'Expired ' : 'Expires ') + tokenDate(item.expires_at) : 'No expiry (legacy token; replace with an expiring token)';
            if (item.expires_at && !expired) {
                var minutes = Math.ceil((Date.parse(item.expires_at) - tokenNow()) / 60000);
                expiry.textContent += ' · ' + (minutes < 60 ? minutes + ' min left' : minutes < 1440 ? Math.floor(minutes / 60) + ' hr left' : Math.floor(minutes / 1440) + ' days left');
            }
            var used = document.createElement('span'); used.textContent = item.last_used_at ? 'Last used ' + tokenDate(item.last_used_at) : 'Never used';
            footer.appendChild(expiry); footer.appendChild(used); row.appendChild(footer); list.appendChild(row);
        });
    }
    async function loadTokens(page) {
        var request = ++tokenRequest;
        tokenPage = page || tokenPage;
        try {
            var response = await api('/access-tokens?status=' + document.getElementById('tokenStatusFilter').value + '&page=' + tokenPage);
            if (request !== tokenRequest) return;
            if (!response.data.length && response.pagination.current_page > response.pagination.last_page) return loadTokens(response.pagination.last_page);
            tokenRows = response.data; configureTokenForm(response.meta); renderTokens();
            document.getElementById('tokenTotal').textContent = response.pagination.total + ' credentials';
            document.getElementById('tokenPageLabel').textContent = 'Page ' + response.pagination.current_page + ' of ' + response.pagination.last_page;
            document.getElementById('previousTokenPage').disabled = tokenPage <= 1;
            document.getElementById('nextTokenPage').disabled = tokenPage >= response.pagination.last_page;
        } catch (error) { if (request === tokenRequest) setStatus(appStatus, error.message, true); }
    }
    document.getElementById('tokenExpiry').addEventListener('change', updateExpiryPreview);
    document.getElementById('tokenExpiresAt').addEventListener('input', updateExpiryPreview);
    document.getElementById('tokenStatusFilter').addEventListener('change', function () { loadTokens(1); });
    document.getElementById('refreshTokens').addEventListener('click', function () { loadTokens(); });
    document.getElementById('previousTokenPage').addEventListener('click', function () { loadTokens(tokenPage - 1); });
    document.getElementById('nextTokenPage').addEventListener('click', function () { loadTokens(tokenPage + 1); });
    var tokenForm = document.getElementById('tokenForm');
    async function createAccessToken(event) {
        event.preventDefault();
        if (tokenForm.dataset.submitting === 'true') return;
        var status = document.getElementById('tokenFormStatus'); status.textContent = '';
        var abilities = Array.from(document.querySelectorAll('input[name="ability"]:checked:not(:disabled)')).map(function (input) { return input.value; });
        if (!abilities.length) { status.textContent = 'Select at least one permission.'; return; }
        var payload = { name: document.getElementById('tokenName').value, abilities: abilities, allowed_origins: document.getElementById('tokenOrigins').value.split(/\r?\n/).map(function (value) { return value.trim(); }).filter(Boolean) };
        if (document.getElementById('tokenExpiry').value === 'custom') {
            var time = expiryChoice();
            if (!Number.isFinite(time) || time < tokenNow() + 60000 || time > tokenNow() + tokenMaxSeconds * 1000) { status.textContent = 'Choose an expiry at least one minute from now and within the permitted lifetime.'; return; }
            payload.expires_at = new Date(time).toISOString();
        } else { payload.expires_in = Number(document.getElementById('tokenExpiry').value); }
        tokenForm.dataset.submitting = 'true';
        var sequence = String(Number(tokenForm.dataset.creationSequence || 0) + 1);
        tokenForm.dataset.creationSequence = sequence;
        var submittingToken = token;
        function currentSubmission() { return tokenForm.dataset.creationSequence === sequence && token === submittingToken; }
        var button = document.getElementById('createTokenButton'); button.disabled = true; button.textContent = 'Generating…';
        var output = document.getElementById('newToken'); output.hidden = true; output.textContent = '';
        try {
            var response = await api('/access-tokens', { method: 'POST', body: JSON.stringify(payload) });
            if (!currentSubmission()) return;
            var warning = document.createElement('p'); warning.textContent = response.warning + ' Expires ' + tokenDate(response.data.expires_at) + '.';
            var secret = document.createElement('code'); secret.textContent = response.token;
            var hide = document.createElement('button'); hide.type = 'button'; hide.className = 'token-secondary'; hide.textContent = 'Hide secret'; hide.addEventListener('click', function () { output.textContent = ''; output.hidden = true; });
            output.appendChild(warning); output.appendChild(secret); output.appendChild(hide); output.hidden = false;
            document.getElementById('tokenStatusFilter').value = 'active'; await loadTokens(1);
        } catch (error) { if (currentSubmission()) status.textContent = error.message; }
        finally {
            if (currentSubmission()) {
                tokenForm.dataset.submitting = 'false';
                button.disabled = tokenMaxSeconds < 60; button.textContent = 'Generate token';
            }
        }
    }
    if (tokenForm.dataset.submitHandlerBound !== 'true') {
        tokenForm.dataset.submitHandlerBound = 'true';
        tokenForm.addEventListener('submit', createAccessToken);
    }
    updateExpiryPreview();
    setInterval(function () {
        if (!document.getElementById('tokensView').classList.contains('hidden') && token) {
            if (document.getElementById('tokenStatusFilter').value === 'active' && tokenRows.some(function (item) { return item.expires_at && Date.parse(item.expires_at) <= tokenNow(); })) loadTokens();
            else renderTokens();
            updateExpiryPreview();
        }
    }, 30000);
