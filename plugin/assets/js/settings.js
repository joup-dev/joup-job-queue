/**
 * Joup Queue
 *
 * Show and submit only the configuration controls for the selected execution mode.
 *
 * File: settings.js
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 */
(() => {
    'use strict';
    const form = document.getElementById('joup-queue-settings-form');
    if (!form) return;
    const choices = form.querySelectorAll('[data-execution-mode-choice]');
    const settings = form.querySelector('[data-execution-settings]');
    if (!choices.length || !settings) return;

    /** Hidden inputs are disabled so validation and submission use only the selected mode. */
    function updateMode() {
        const mode = Array.from(choices).find(choice => choice.checked)?.value;
        if (!mode) return;
        settings.hidden = mode === 'disabled';
        form.querySelectorAll('[data-execution-mode]').forEach(part => {
            part.hidden = part.dataset.executionMode !== mode;
        });
        settings.querySelectorAll('input, select, textarea').forEach(input => {
            const part = input.closest('[data-execution-mode]');
            input.disabled = mode === 'disabled' || (part !== null && part.dataset.executionMode !== mode);
        });
    }
    choices.forEach(choice => choice.addEventListener('change', updateMode));
    updateMode();
})();
