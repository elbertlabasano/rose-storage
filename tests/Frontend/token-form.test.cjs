const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

// Compile the actual Blade partial using the same database isolation as PHPUnit.
const source = execFileSync('php', [], {
    cwd: path.resolve(__dirname, '../..'),
    encoding: 'utf8',
    input: `<?php
        require 'tests/bootstrap.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
        echo view('partials.access-token-script')->render();
    `,
});

class Element {
    constructor() {
        this.dataset = {};
        this.listeners = new Map();
        this.children = [];
        this.value = '';
        this.hidden = false;
        this.disabled = false;
        this.options = [];
        this.classList = { contains: () => true };
    }
    set textContent(value) { this.text = String(value); this.children = []; }
    get textContent() { return (this.text || '') + this.children.map(child => child.textContent).join(''); }
    get selectedOptions() { return this.options.filter(option => option.value === this.value); }
    appendChild(child) { this.children.push(child); return child; }
    setAttribute() {}
    addEventListener(name, callback) {
        if (!this.listeners.has(name)) this.listeners.set(name, []);
        this.listeners.get(name).push(callback);
    }
    dispatch(name) {
        return Promise.all((this.listeners.get(name) || []).map(callback => callback({ preventDefault() {} })));
    }
}

function harness() {
    const elements = new Map();
    const element = id => {
        if (!elements.has(id)) elements.set(id, new Element());
        return elements.get(id);
    };
    element('tokenName').value = 'Production integration';
    element('tokenExpiry').options = ['3600', '86400', '604800', 'custom'].map(value => ({ value, disabled: false }));
    element('tokenExpiry').value = '86400';
    element('tokenStatusFilter').value = 'active';
    const permissions = [{ value: 'buckets:read', checked: true, disabled: false }];
    const meta = {
        server_now: new Date().toISOString(), current_token_id: 1,
        max_expiry_seconds: 31536000, default_expiry_seconds: 86400,
        available_abilities: ['buckets:read'], inherited_origins: [],
    };
    const creations = [];
    const context = {
        token: 'test-login-token',
        document: {
            getElementById: element,
            querySelectorAll: selector => selector.includes(':checked') ? permissions.filter(input => input.checked && !input.disabled) : permissions,
            createElement: () => new Element(),
        },
        api: async (url, options) => {
            if (options?.method === 'POST') {
                return new Promise((resolve, reject) => creations.push({ resolve, reject, payload: JSON.parse(options.body) }));
            }
            return { data: [], meta, pagination: { current_page: 1, last_page: 1, total: 0 } };
        },
        setInterval() {},
        setStatus() {},
    };
    vm.createContext(context);
    const initialize = () => vm.runInContext(source, context);
    initialize();
    const complete = request => request.resolve({
        token: 'test-new-token', warning: 'Copy this token.', data: { expires_at: new Date(Date.now() + 86400000).toISOString() },
    });

    return { context, element, meta, creations, initialize, complete, permissions };
}

test('repeated submits and a list refresh during creation issue one token request', async () => {
    const app = harness();
    const first = app.element('tokenForm').dispatch('submit');
    assert.equal(app.creations.length, 1);
    app.context.configureTokenForm(app.meta);
    assert.equal(app.element('createTokenButton').disabled, true);
    const repeated = app.element('tokenForm').dispatch('submit');
    assert.equal(app.creations.length, 1);
    app.complete(app.creations[0]);
    await Promise.all([first, repeated]);
    assert.equal(app.element('createTokenButton').disabled, false);
    assert.equal(app.element('newToken').hidden, false);
    assert.match(app.element('newToken').textContent, /test-new-token/);
});

test('initializing the form twice does not register a second creation handler', async () => {
    const app = harness();
    app.initialize();
    assert.equal(app.element('tokenForm').listeners.get('submit').length, 1);
    const submission = app.element('tokenForm').dispatch('submit');
    assert.equal(app.creations.length, 1);
    app.complete(app.creations[0]);
    await submission;
});

test('failed creation allows an explicit retry', async () => {
    const app = harness();
    const failed = app.element('tokenForm').dispatch('submit');
    app.creations[0].reject(new Error('Request failed'));
    await failed;
    assert.equal(app.element('createTokenButton').disabled, false);
    assert.equal(app.element('tokenFormStatus').textContent, 'Request failed');
    const retry = app.element('tokenForm').dispatch('submit');
    assert.equal(app.creations.length, 2);
    app.complete(app.creations[1]);
    await retry;
});

test('invalid permissions do not leave the form locked', async () => {
    const app = harness();
    app.permissions[0].checked = false;
    await app.element('tokenForm').dispatch('submit');
    assert.equal(app.creations.length, 0);
    app.permissions[0].checked = true;
    const retry = app.element('tokenForm').dispatch('submit');
    assert.equal(app.creations.length, 1);
    app.complete(app.creations[0]);
    await retry;
});

test('a creation response for an earlier login cannot display its secret', async () => {
    const app = harness();
    const submission = app.element('tokenForm').dispatch('submit');
    app.context.token = 'a-different-login';
    app.complete(app.creations[0]);
    await submission;
    assert.equal(app.element('newToken').hidden, true);
    assert.equal(app.element('newToken').textContent, '');
});
