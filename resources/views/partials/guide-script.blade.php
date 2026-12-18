    async function loadGuide(silent) {
        var request = ++guideRequest;
        var content = document.getElementById('guideContent');
        var status = document.getElementById('guideStatus');
        var retry = document.getElementById('retryGuide');
        content.textContent = '';
        status.textContent = silent ? '' : 'Loading the API guide…';
        retry.hidden = true;
        try {
            var guide = await api('/documentation');
            if (request !== guideRequest) return;
            // This HTML is rendered by our authenticated admin-only endpoint.
            content.innerHTML = guide.html;
            status.textContent = '';
            document.querySelectorAll('[data-guide-nav]').forEach(function (button) { button.hidden = false; });
        } catch (error) {
            if (request !== guideRequest) return;
            content.textContent = '';
            document.querySelectorAll('[data-guide-nav]').forEach(function (button) { button.hidden = true; });
            if (!silent) {
                status.textContent = error.status === 403 ? 'The API guide is available to administrators signed in with full access.' : error.message;
                retry.hidden = error.status === 401 || error.status === 403;
            }
        }
    }
    document.getElementById('retryGuide').addEventListener('click', function () { loadGuide(); });
    document.getElementById('guideContent').addEventListener('click', async function (event) {
        var button = event.target.closest('.copy-code');
        if (!button) return;
        try {
            await navigator.clipboard.writeText(button.parentElement.querySelector('code').textContent);
            button.textContent = 'Copied';
        } catch (error) { button.textContent = 'Select and copy text'; }
        setTimeout(function () { button.textContent = 'Copy'; }, 2500);
    });
