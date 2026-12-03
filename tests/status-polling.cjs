/** Joup JobQueue monitoring/cron control behavior. Copyright John Upchurch. MIT; retain attribution. */
'use strict';
const vm = require('node:vm');
const fs = require('node:fs');
const assert = require('node:assert/strict');
async function verifyStatusPolling(expiryStatus) {
const listeners = {}, controls = {}, timers = new Map(), requests = [];
let sequence = 0, cronStatus = 200, enabled = true, statusStatus = 200, loggedOut = false;
const control = name => controls[name] ||= {disabled: false, checked: false, hidden: false,
    addEventListener: (event, fn) => listeners[name + ':' + event] = fn, setAttribute() {}};
const content = { innerHTML: '', querySelectorAll: () => [] };
const panel = { dataset: { ajaxUrl: '/ajax', action: 'status', nonce: 's', cronUrl: '/wp-cron.php', cronEnabled: '0' },
    querySelector: selector => selector === '[data-status-content]' ? content : control(selector) };
const document = { hidden: false, getElementById: () => panel, addEventListener: (name, fn) => listeners[name] = fn };
const context = { document, window: { addEventListener: (name, fn) => listeners[name] = fn },
    AbortController, URLSearchParams, Set, Array, Error,
    setTimeout: (fn, delay) => { timers.set(++sequence, { fn, delay }); return sequence; },
    clearTimeout: id => timers.delete(id),
    fetch: async (url, args) => {
        const action = url === '/wp-cron.php' ? 'cron' : args.body.get('action'); requests.push(action);
        if (action === 'cron') { assert.equal(args.method, 'GET'); assert.equal(args.body, undefined); }
        return { ok: (action === 'cron' ? cronStatus : statusStatus) === 200, status: action === 'cron' ? cronStatus : statusStatus,
            json: async () => action === 'status'
                ? (statusStatus === 400 && loggedOut ? 0 : { success: statusStatus === 200, data: { html: 'snapshot', cronEnabled: enabled } })
                : { success: cronStatus === 200, data: { message: 'Trigger requested' } } };
    } };
vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname, '../plugin/assets/js/status.js'), 'utf8'), context);
const flush = () => new Promise(resolve => setImmediate(resolve));

    assert.equal(control('[data-cron-run]').disabled, true);
    assert.equal(control('[data-cron-auto]').disabled, true);
    await listeners['[data-refresh]:click']();
    assert.equal(control('[data-cron-run]').disabled, false);
    control('[data-cron-auto]').checked = true;
    listeners['[data-cron-auto]:change'](); await flush();
    assert.equal(requests.filter(action => action === 'cron').length, 1);
    assert.equal([...timers.values()].filter(timer => timer.delay === 60000).length, 1);
    const timer = [...timers.values()].find(timer => timer.delay === 60000);
    await timer.fn();
    assert.equal(requests.filter(action => action === 'cron').length, 2);
    listeners['[data-pause]:click']();
    assert.equal([...timers.values()].filter(timer => timer.delay === 5000).length, 0);
    assert.equal([...timers.values()].filter(timer => timer.delay === 60000).length, 1);
    control('[data-cron-auto]').checked = false; listeners['[data-cron-auto]:change']();
    assert.equal([...timers.values()].filter(timer => timer.delay === 60000).length, 0);
    await listeners['[data-cron-run]:click']();
    assert.equal(requests.filter(action => action === 'cron').length, 3);
    document.hidden = true; listeners.visibilitychange();
    await listeners['[data-cron-run]:click']();
    assert.equal(requests.filter(action => action === 'cron').length, 3);
    document.hidden = false; cronStatus = 502;
    await listeners['[data-cron-run]:click']();
    assert.match(control('[data-cron-message]').textContent, /HTTP 502/);
    enabled = false; await listeners['[data-refresh]:click']();
    assert.equal(control('[data-cron-run]').disabled, true);
    assert.equal(control('[data-cron-auto]').checked, false);
    enabled = true; cronStatus = 200;
    listeners['[data-pause]:click'](); await flush();
    await listeners['[data-refresh]:click']();
    control('[data-cron-auto]').checked = true;
    listeners['[data-cron-auto]:change'](); await flush();
    assert.ok([...timers.values()].some(timer => timer.delay === 60000));
    statusStatus = 400;
    await listeners['[data-refresh]:click']();
    assert.ok([...timers.values()].some(timer => timer.delay === 5000), 'Other bad requests remain retryable');
    loggedOut = true; statusStatus = expiryStatus;
    await listeners['[data-refresh]:click']();
    assert.equal(timers.size, 0);
    assert.equal(control('[data-cron-auto]').checked, false);
    assert.equal(control('[data-cron-auto]').disabled, true);
    assert.equal(control('[data-cron-run]').disabled, true);
    assert.match(control('[data-status-error]').textContent, /Log in and reload/);
    const stoppedRequests = requests.length;
    await listeners['[data-refresh]:click']();
    await listeners['[data-cron-run]:click']();
    listeners.visibilitychange();
    listeners.pageshow({persisted: true});
    await flush();
    assert.equal(requests.length, stoppedRequests);
    assert.equal(timers.size, 0);
    listeners.pagehide(); assert.equal(timers.size, 0);
    console.log('PASS (HTTP ' + expiryStatus + '): Immediate and 60-second triggers, independent status pause, manual trigger, visibility, server disable, and page cleanup');
}
(async () => {
    for (const status of [400, 401, 403]) await verifyStatusPolling(status);
})().catch(error => { console.error(error); process.exitCode = 1; });
