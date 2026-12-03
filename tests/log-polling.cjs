/**
 * Joup Queue
 * Verify log polling, visibility, safe text updates and request coordination.
 * File: log-polling.cjs
 * Copyright John Upchurch. MIT; retain copyright and license notices.
 */
'use strict';
const vm = require('node:vm');
const fs = require('node:fs');
const assert = require('node:assert/strict');
async function verifyLogPolling(expiryStatus) {
const listeners = {}, controls = {}, timers = new Map();
let sequence = 0, requests = 0, status = 200, release = null, loggedOut = false;
const control = name => controls[name] ||= {textContent: '', hidden: false, scrollHeight: 1000, scrollTop: 800, clientHeight: 200,
    addEventListener: (event, fn) => listeners[name + ':' + event] = fn, setAttribute() {}};
const panel = {dataset: {ajaxUrl: '/ajax', action: 'joup_queue_log', nonce: 'log-nonce'}, querySelector: control};
const document = {hidden: false, querySelector: () => panel, addEventListener: (name, fn) => listeners[name] = fn};
vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname, '../plugin/assets/js/log.js'), 'utf8'), {
    document, window: {addEventListener: (name, fn) => listeners[name] = fn}, AbortController, URLSearchParams, Error,
    setTimeout: (fn, delay) => {timers.set(++sequence, {fn, delay}); return sequence;},
    clearTimeout: id => timers.delete(id),
    fetch: async (url, args) => {
        requests++;
        assert.equal(url, '/ajax'); assert.equal(args.method, 'POST');
        assert.equal(args.body.get('action'), 'joup_queue_log'); assert.equal(args.body.get('_ajax_nonce'), 'log-nonce');
        assert.equal(args.cache, 'no-store');
        if (release) await release.promise;
        return {ok: status === 200, status, json: async () => status === 400 && loggedOut ? 0 : ({success: status === 200,
            data: status === 200 ? {text: '<script>plain log text</script>', message: ''} : {message: 'Session expired'}})};
    }
});
const flush = () => new Promise(resolve => setImmediate(resolve));
const scheduledRefresh = () => {
    const pending = [...timers.values()].find(timer => timer.delay === 5000);
    assert.ok(pending, 'A visible, unpaused viewer must schedule its next refresh');
    return pending.fn;
};

    assert.equal([...timers.values()][0].delay, 5000);
    assert.equal(listeners['[data-log-refresh]:click'], undefined);
    await scheduledRefresh()();
    assert.equal(control('[data-log-output]').textContent, '<script>plain log text</script>');
    assert.equal(control('[data-log-output]').scrollTop, 1000);
    control('[data-log-output]').scrollTop = 100;
    await scheduledRefresh()();
    assert.equal(control('[data-log-output]').scrollTop, 100);
    listeners['[data-log-pause]:click'](); assert.equal(timers.size, 0);
    const before = requests;
    await flush(); assert.equal(requests, before);
    listeners['[data-log-pause]:click'](); assert.equal(timers.size, 1);
    const staleTimer = scheduledRefresh();
    document.hidden = true; listeners.visibilitychange(); assert.equal(timers.size, 0);
    await staleTimer(); assert.equal(requests, before);
    document.hidden = false; listeners.visibilitychange(); assert.equal(timers.size, 1);
    let resolve; release = {promise: new Promise(done => resolve = done)};
    const overlapping = scheduledRefresh();
    overlapping(); overlapping(); await flush(); assert.equal(requests, before + 1);
    release = null; resolve(); await flush();
    status = 400; await scheduledRefresh()();
    assert.equal(timers.size, 1, 'Other bad requests must remain retryable');
    loggedOut = true; status = expiryStatus; await scheduledRefresh()();
    assert.equal(timers.size, 0); assert.match(control('[data-log-message]').textContent, /Log in and reload/);
    listeners.pagehide(); assert.equal(timers.size, 0);
    listeners.pageshow(); listeners['[data-log-pause]:click']();
    listeners['[data-log-pause]:click'](); listeners.visibilitychange();
    assert.equal(timers.size, 0, 'Session expiry prevents polling from restarting');
    console.log('PASS (HTTP ' + expiryStatus + '): Five-second log polling, nonce transport, safe text, scroll preservation, pause/resume and no manual Refresh control, visibility, no overlap and session-expiry stop');
}
(async () => {
    for (const status of [400, 401, 403]) await verifyLogPolling(status);
})().catch(error => {console.error(error); process.exitCode = 1;});
