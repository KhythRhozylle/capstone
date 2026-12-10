import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../assets/controllers/copy-link_controller.js', import.meta.url), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", '')
    .replace('export default class', 'const CopyLink = class')
    + '\nreturn CopyLink;';

const make = (clipboard) => {
    const CopyLink = new Function('Controller', 'navigator', 'window', source)(class {}, { clipboard }, { setTimeout: (fn) => fn });
    const controller = new CopyLink();
    controller.urlValue = 'http://192.168.1.5:8000/documentation/7';
    controller.element = { classList: new Set(), setAttribute(name, value) { this[name] = value; } };
    controller.element.classList.add = controller.element.classList.add.bind(controller.element.classList);
    controller.element.classList.remove = controller.element.classList.delete.bind(controller.element.classList);
    return controller;
};

test('copies the guide link and says so', async () => {
    let copied = null;
    const controller = make({ writeText: async (text) => { copied = text; } });
    await controller.copy();
    assert.equal(copied, 'http://192.168.1.5:8000/documentation/7');
    assert.ok(controller.element.classList.has('is-copied'));
    assert.equal(controller.element.title, 'Link copied');
});

test('when copying is blocked it shows the link so it can be copied by hand', async () => {
    let shown = null;
    const controller = make({ writeText: async () => { throw new Error('denied'); } });
    controller.fallback = (url) => { shown = url; };
    await controller.copy();
    assert.equal(shown, 'http://192.168.1.5:8000/documentation/7');
    assert.ok(!controller.element.classList.has('is-copied'));
});
