// Standalone browser-handler regression checks: node tests/volunteer-creation-details.cjs
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const nodes = new Map();
const handlers = new Map();
const form = '#eventadmin-create-volunteer-form';
function $(key) {
    if (typeof key === 'function') return key($);
    if (typeof key === 'object' && key.selector) return key;
    if (!nodes.has(key)) {
        const node = {
            selector: key, length: 0, value: '', props: {}, content: '',
            on(event, ...args) { handlers.set(key + ':' + event, args.at(-1)); return this; },
            trigger() { return this; }, css() { return this; },
            text(value) { if (value === undefined) return this.content; this.content = value; return this; },
            val(value) { if (value === undefined) return this.value; this.value = value; return this; },
            prop(name, value) { if (value === undefined) return this.props[name]; this.props[name] = value; return this; },
            find(selector) { return $(key + ' ' + selector); }, is() { return true; },
        };
        node[0] = {get value() { return node.value; }, focus() {}, select() { selected = true; }};
        nodes.set(key, node);
    }
    return nodes.get(key);
}
let request, done, fail, reloads = 0, selected = false, clipboard = '', fallbackWorks = true;
$.trim = value => value.trim();
$.ajax = options => { request = options; return {done(callback) { done = callback; return this; }, fail(callback) { fail = callback; return this; }}; };
const document = {execCommand() { return fallbackWorks; }};
const navigator = {clipboard: {writeText: async value => { clipboard = value; }}};
const cfg = {version: 'test', i18n: {error: 'Error', volunteer_created: 'Created'}, i18n_diagnostic: {copied: 'Copied', copy_failed: 'Copy manually', request_failed: 'Check the list'}};
vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname, '../assets/js/volunteer-list.js'), 'utf8'), {
    jQuery: $, EVENTADMIN_VOL: cfg, document, navigator,
    setTimeout() { reloads++; }, location: {},
});
const details = () => $('#eventadmin-create-volunteer-diagnostic').val();
const submit = () => handlers.get(form + ':submit').call($(form), {preventDefault() {}});
const xhr = status => ({status, responseText: 'private@example.com secret-token', getResponseHeader() { return '12345678-1234-1234-1234-123456789abc'; }});
(async () => {
    for (const [status, reason, expected] of [[403, 'error', 'http_error'], [429, 'error', 'http_error'], [500, 'error', 'http_error'], [200, 'parsererror', 'invalid_json'], [0, 'error', 'network_error']]) {
        submit(); fail(xhr(status), reason);
        assert(details().includes('Request result: ' + expected));
        assert(details().includes('HTTP status: ' + status));
        assert(!details().includes('secret-token'));
        assert.equal($('#eventadmin-create-volunteer-details').prop('hidden'), false);
    }
    submit(); done(null, 'success', xhr(200));
    assert(details().includes('unexpected_response'));
    submit(); done({success: false, data: {message: 'Failed', diagnostic: {stage: 'account_creation', code: 'db_insert_error'}}}, 'success', xhr(200));
    assert(details().includes('Error code: db_insert_error'));
    submit(); done({success: true, data: {mail_failed: true, diagnostic: {user_id: 42, stage: 'login_email', status: 'warning'}}}, 'success', xhr(200));
    assert(details().includes('Created user ID: 42'));
    assert.equal(reloads, 0, 'warning remains available to copy');
    const copy = handlers.get('#eventadmin-copy-creation-error:click');
    await copy(); assert.equal(clipboard, details());
    navigator.clipboard.writeText = async () => { throw Error('denied'); };
    await copy(); assert(selected); assert.equal($('#eventadmin-copy-creation-status').text(), 'Copied');
    fallbackWorks = false;
    await copy(); assert.equal($('#eventadmin-copy-creation-status').text(), 'Copy manually');
    submit(); assert.equal($('#eventadmin-create-volunteer-details').prop('hidden'), true); assert.equal(details(), '');
    done({success: true, data: {}}, 'success', xhr(200)); assert.equal(reloads, 1);
    console.log('PASS: HTTP/network/JSON failures, structured errors, email warning, clipboard fallback, retry reset and success');
})().catch(error => { console.error(error); process.exitCode = 1; });
