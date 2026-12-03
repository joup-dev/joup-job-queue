/** Joup JobQueue execution-mode controls. Copyright John Upchurch. MIT; retain attribution. */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const listeners = {};
const choices = ['disabled', 'single_process', 'multi_process'].map(value => ({
    value, checked: value === 'disabled', disabled: false,
    addEventListener(event, callback) { listeners[value] = callback; }
}));
const single = {dataset: {executionMode: 'single_process'}, hidden: false};
const multi = {dataset: {executionMode: 'multi_process'}, hidden: false};
const modeNote = {dataset: {executionMode: 'multi_process'}, hidden: false};
const parts = [single, multi, modeNote];
const input = (part, value, readOnly = false) => ({
    value, disabled: false, readOnly, required: true,
    closest: () => part
});
const singleRuntime = input(single, '30');
const multiRuntime = input(multi, '600');
const pathInput = input(multi, '/trusted/php', true);
const singleBuffer = input(single, '3');
const multiBuffer = input(multi, '7');
const controls = [singleRuntime, multiRuntime, pathInput, singleBuffer, multiBuffer];
const settings = {hidden: false, querySelectorAll: () => controls};
const form = {
    querySelectorAll: selector => selector === '[data-execution-mode-choice]' ? choices : parts,
    querySelector: () => settings
};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../plugin/assets/js/settings.js'), 'utf8'), {
    document: {getElementById: () => form}, Array
});
/** Select a mode as a browser radio group does. */
function select(value) {
    choices.forEach(choice => { choice.checked = choice.value === value; });
    listeners[value]();
}
assert.equal(settings.hidden, true);
assert.ok(controls.every(control => control.disabled));
select('single_process');
assert.equal(settings.hidden, false);
assert.equal(single.hidden, false);
assert.equal(multi.hidden, true);
assert.equal(modeNote.hidden, true);
assert.equal(singleRuntime.disabled, false);
assert.equal(singleBuffer.disabled, false);
assert.equal(multiBuffer.disabled, true);
assert.equal(multiRuntime.disabled, true);
select('multi_process');
assert.equal(single.hidden, true);
assert.equal(singleRuntime.disabled, true);
assert.equal(multi.hidden, false);
assert.equal(modeNote.hidden, false);
assert.equal(multiRuntime.disabled, false);
assert.equal(singleBuffer.disabled, true);
assert.equal(multiBuffer.disabled, false);
assert.equal(pathInput.readOnly, true);
select('disabled');
assert.equal(settings.hidden, true);
assert.ok(controls.every(control => control.disabled));
assert.ok(choices.every(choice => !choice.disabled));
select('single_process');
assert.equal(singleBuffer.value, '3');
assert.equal(multiBuffer.value, '7');
assert.equal(singleRuntime.value, '30');
assert.equal(multiRuntime.value, '600');
assert.equal(pathInput.value, '/trusted/php');
assert.equal(pathInput.readOnly, true);
console.log('PASS: Three modes show applicable settings, disable hidden inputs, preserve values and retain readonly restrictions');
