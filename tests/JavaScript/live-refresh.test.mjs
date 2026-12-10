import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../assets/controllers/live-refresh_controller.js', import.meta.url), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", '')
    .replace("import { morphChildren } from '@hotwired/turbo';", '')
    .replace('export function', 'function')
    .replace('export default class', 'const LiveRefresh = class')
    + '\nreturn { hasUnsavedInput, LiveRefresh };';
const { hasUnsavedInput, LiveRefresh } = new Function('Controller', 'morphChildren', source)(class {}, () => {});

const field = (props) => ({ disabled: false, type: 'text', tagName: 'INPUT', value: '', defaultValue: '', ...props });
const root = (forms) => ({ querySelectorAll: () => forms.map(([method, elements]) => ({ getAttribute: () => method, elements })) });

test('a changed text field in a POST form counts as unsaved work', () => {
    assert.equal(hasUnsavedInput(root([['post', [field({ value: 'typed', defaultValue: '' })]]])), true);
    assert.equal(hasUnsavedInput(root([['post', [field({ value: 'same', defaultValue: 'same' })]]])), false);
});

test('search and filter forms never hold back live updates', () => {
    assert.equal(hasUnsavedInput(root([['get', [field({ value: 'Lily' })]]])), false);
    assert.equal(hasUnsavedInput(root([[null, [field({ value: 'Lily' })]]])), false);
    assert.equal(hasUnsavedInput(root([['post', [field({ type: 'search', value: 'x' }), field({ type: 'hidden', value: 'csrf' })]]])), false);
});

test('changed selects, checkboxes and chosen files count as unsaved', () => {
    const option = (selected, defaultSelected) => ({ selected, defaultSelected });
    assert.equal(hasUnsavedInput(root([['post', [field({ tagName: 'SELECT', type: 'select-one', options: [option(false, true), option(true, false)] })]]])), true);
    assert.equal(hasUnsavedInput(root([['post', [field({ type: 'checkbox', checked: true, defaultChecked: false })]]])), true);
    assert.equal(hasUnsavedInput(root([['post', [field({ type: 'file', files: [{}] })]]])), true);
});

test('ignores changes of other kinds and waits while the region is paused', () => {
    const controller = new LiveRefresh();
    controller.typesValue = ['announcement.changed'];
    controller.delayValue = 0;
    let scheduled = 0;
    controller.schedule = () => scheduled++;
    controller.receive({ type: 'chat.message' });
    assert.equal(scheduled, 0);
    controller.receive({ type: 'announcement.changed' });
    assert.equal(scheduled, 1);

    controller.element = { hasAttribute: (name) => name === 'data-live-refresh-paused', contains: () => false, querySelectorAll: () => [] };
    globalThis.document = { activeElement: null, body: {} };
    assert.equal(controller.isBusy(), true);
});
