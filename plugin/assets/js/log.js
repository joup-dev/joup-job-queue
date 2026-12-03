/**
 * Joup Queue
 *
 * Refresh recent log text without replacing the logging configuration form.
 *
 * File: log.js
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 */
(function () {
    'use strict';
    const panel = document.querySelector('[data-log-viewer]');
    if (!panel || !panel.dataset.ajaxUrl) return;
    const output = panel.querySelector('[data-log-output]');
    const message = panel.querySelector('[data-log-message]');
    const pause = panel.querySelector('[data-log-pause]');
    let timer = null;
    let controller = null;
    let paused = false;
    let closed = false;
    let stopped = false;

    /** Poll only while the viewer is visible and its administrator session is valid. */
    function schedule() {
        clearTimeout(timer);
        if (!paused && !closed && !stopped && !document.hidden) timer = setTimeout(refresh, 5000);
    }

    /** Replace text safely, preserving scroll position unless already following the end. */
    async function refresh() {
        clearTimeout(timer);
        if (controller || closed || stopped || document.hidden) return;
        controller = new AbortController();
        try {
            const response = await fetch(panel.dataset.ajaxUrl, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                body: new URLSearchParams({ action: panel.dataset.action, _ajax_nonce: panel.dataset.nonce })
            });
            if (response.status === 401 || response.status === 403) stopped = true;
            const result = await response.json();
            if (response.status === 400 && result === 0) stopped = true;
            if (!response.ok || !result.success || typeof result.data?.text !== 'string') {
                throw new Error(result.data?.message || 'The log could not be refreshed.');
            }
            const follow = output.scrollHeight - output.scrollTop - output.clientHeight < 30;
            const position = output.scrollTop;
            output.textContent = result.data.text;
            output.scrollTop = follow ? output.scrollHeight : position;
            message.textContent = result.data.message || '';
            message.hidden = message.textContent === '';
        } catch (failure) {
            if (failure.name !== 'AbortError') {
                message.textContent = stopped ? 'Your session has expired. Log in and reload this page.' : failure.message;
                message.hidden = false;
            }
        } finally {
            controller = null;
            schedule();
        }
    }

    pause.addEventListener('click', function () {
        paused = !paused;
        pause.setAttribute('aria-pressed', String(paused));
        pause.textContent = paused ? 'Resume updates' : 'Pause updates';
        schedule();
    });
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            clearTimeout(timer);
            controller?.abort();
        } else {
            schedule();
        }
    });
    window.addEventListener('pagehide', function () {
        closed = true;
        clearTimeout(timer);
        controller?.abort();
    });
    window.addEventListener('pageshow', function () {
        closed = false;
        schedule();
    });
    schedule();
}());
