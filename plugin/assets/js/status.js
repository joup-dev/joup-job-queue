/**
 * Joup Queue
 *
 * Refresh live Queue status and request WP-Cron while the monitoring tab is visible.
 *
 * File: status.js
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 */
(function () {
    'use strict';
    const panel = document.getElementById('joup-queue-status');
    if (!panel) return;
    const content = panel.querySelector('[data-status-content]');
    const error = panel.querySelector('[data-status-error]');
    const pause = panel.querySelector('[data-pause]');
    const cronRun = panel.querySelector('[data-cron-run]');
    const cronAuto = panel.querySelector('[data-cron-auto]');
    const cronMessage = panel.querySelector('[data-cron-message]');
    let cronEnabled = panel.dataset.cronEnabled === '1';
    let cronTimer = null;
    let cronBusy = false;
    let timer = null;
    let controller = null;
    let paused = false;
    let stopped = false;
    let closed = false;

    /** Schedule only when the administrator can actually see live status. */
    function schedule() {
        clearTimeout(timer);
        if (!paused && !stopped && !closed && !document.hidden) timer = setTimeout(refresh, 5000);
    }

    /** Fetch one snapshot; requests never overlap and hidden pages stop polling. */
    async function refresh() {
        clearTimeout(timer);
        if (controller || stopped || closed || document.hidden) return;
        controller = new AbortController();
        try {
            const response = await fetch(panel.dataset.ajaxUrl, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                body: new URLSearchParams({ action: panel.dataset.action, _ajax_nonce: panel.dataset.nonce })
            });
            if (response.status === 401 || response.status === 403) stopped = true;
            const result = await response.json();
            if (response.status === 400 && result === 0) stopped = true;
            if (!response.ok || !result.success || typeof result.data?.html !== 'string') {
                throw new Error(result.data?.message || 'Status could not be loaded. Try refreshing the page.');
            }
            if (typeof result.data.cronEnabled === 'boolean') updateCronControls(result.data.cronEnabled);
            const open = new Set(Array.from(content.querySelectorAll('details[open]'), item => item.id));
            content.innerHTML = result.data.html; // Server renderer escapes all dynamic fields.
            content.querySelectorAll('details').forEach(item => { item.open = open.has(item.id); });
            error.hidden = true;
            error.textContent = '';
        } catch (failure) {
            if (failure.name !== 'AbortError') {
                if (stopped) updateCronControls(false);
                error.textContent = stopped ? 'Your session has expired. Log in and reload this page.' : failure.message;
                error.hidden = false;
            }
        } finally {
            controller = null;
            schedule();
        }
    }

    /** Enable triggers only while the saved WP-Cron setting and administrator session permit them. */
    function updateCronControls(enabled) {
        cronEnabled = enabled && !stopped;
        cronRun.disabled = !cronEnabled || cronBusy;
        cronAuto.disabled = !cronEnabled;
        if (!cronEnabled) {
            cronAuto.checked = false;
            clearTimeout(cronTimer);
        }
    }

    /** Request ordinary WP-Cron once; response confirms submission, never job completion. */
    async function triggerCron() {
        clearTimeout(cronTimer);
        if (!cronEnabled || cronBusy || document.hidden || closed || stopped) return;
        cronBusy = true;
        updateCronControls(cronEnabled);
        cronMessage.textContent = 'Requesting WP-Cron…';
        try {
            // Browser-origin request: server loopbacks may not reach the public URL in Docker.
            const response = await fetch(panel.dataset.cronUrl, {
                method: 'GET', credentials: 'same-origin', cache: 'no-store', redirect: 'error'
            });
            if (!response.ok) throw new Error('The WP-Cron request failed (HTTP ' + response.status + ').');
            cronMessage.textContent = 'WP-Cron requested. Due events run subject to WordPress cron locking.';
        } catch (failure) {
            cronMessage.textContent = failure.message;
        } finally {
            cronBusy = false;
            updateCronControls(cronEnabled);
            if (cronEnabled && cronAuto.checked && !document.hidden && !closed) cronTimer = setTimeout(triggerCron, 60000);
        }
    }
    cronRun.addEventListener('click', triggerCron);
    cronAuto.addEventListener('change', function () {
        clearTimeout(cronTimer);
        if (cronAuto.checked) triggerCron();
    });
    updateCronControls(cronEnabled);

    pause.addEventListener('click', function () {
        paused = !paused;
        pause.setAttribute('aria-pressed', String(paused));
        pause.textContent = paused ? 'Resume updates' : 'Pause updates';
        clearTimeout(timer);
        if (paused) controller?.abort();
        else refresh();
    });
    panel.querySelector('[data-refresh]').addEventListener('click', refresh);
    document.addEventListener('visibilitychange', function () {
        clearTimeout(timer);
        if (document.hidden) { controller?.abort(); clearTimeout(cronTimer); }
        else { if (!paused) refresh(); if (cronAuto.checked) triggerCron(); }
    });
    window.addEventListener('pagehide', function () {
        closed = true;
        clearTimeout(timer);
        clearTimeout(cronTimer);
        controller?.abort();
    });
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) { closed = false; if (!paused) refresh(); if (cronAuto.checked) triggerCron(); }
    });
    schedule();
}());
