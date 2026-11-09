import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const baseSource = readFileSync(new URL('../../assets/controllers/notification-badge_controller.js', import.meta.url), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", '')
    .replace('export default class', 'return class');
const Base = new Function('Controller', baseSource)(class {});
const source = readFileSync(new URL('../../assets/controllers/chat-badge_controller.js', import.meta.url), 'utf8')
    .replace("import NotificationBadge from './notification-badge_controller.js';", '')
    .replace('export default class', 'return class');
const Badge = new Function('NotificationBadge', source)(Base);

function controller() {
    const instance = new Badge();
    instance.badgeTargets = [{ textContent: '', hidden: true }];
    instance.linkTargets = [{ attributes: { 'aria-label': 'Chat' }, setAttribute(name, value) { this.attributes[name] = value; } }];
    instance.statusTargets = [{ textContent: 'No unread messages' }];
    instance.urlValue = '/messages/count';
    return instance;
}

test('chat badge displays exact unread numbers and hides when all messages are read', () => {
    const badge = controller();
    badge.update(105);
    assert.equal(badge.badgeTargets[0].textContent, '105');
    assert.equal(badge.badgeTargets[0].hidden, false);
    assert.equal(badge.linkTargets[0].attributes['aria-label'], 'Chat');
    assert.equal(badge.linkTargets[0].attributes.title, 'Chat, 105 unread messages');
    assert.equal(badge.statusTargets[0].textContent, '105 unread messages');
    badge.update(1);
    assert.equal(badge.statusTargets[0].textContent, '1 unread message');
    badge.update(0);
    assert.equal(badge.badgeTargets[0].textContent, '');
    assert.equal(badge.badgeTargets[0].hidden, true);
    assert.equal(badge.statusTargets[0].textContent, 'No unread messages');
    assert.equal(badge.linkTargets[0].attributes.title, 'Chat');
});

test('automatic refresh fetches the private chat count and updates its badge', async () => {
    const oldDocument = globalThis.document;
    const oldFetch = globalThis.fetch;
    globalThis.document = { hidden: false };
    let requests = 0;
    globalThis.fetch = async (url, options) => {
        assert.equal(url, '/messages/count');
        assert.equal(options.cache, 'no-store');
        assert.equal(options.credentials, 'same-origin');
        requests++;
        return { ok: true, headers: new Headers({ 'content-type': 'application/json' }), json: async () => ({ unreadCount: 3 }) };
    };
    try {
        const badge = controller();
        await badge.refresh();
        assert.equal(requests, 1);
        assert.equal(badge.badgeTargets[0].textContent, '3');
        assert.equal(badge.statusTargets[0].textContent, '3 unread messages');
    } finally {
        globalThis.document = oldDocument;
        globalThis.fetch = oldFetch;
    }
});

test('unavailable or invalid count responses preserve the last unread number', async () => {
    const oldDocument = globalThis.document;
    const oldFetch = globalThis.fetch;
    globalThis.document = { hidden: false };
    const badge = controller();
    badge.update(4);
    try {
        for (const response of [
            { ok: false },
            { ok: true, headers: new Headers({ 'content-type': 'text/html' }) },
            { ok: true, headers: new Headers({ 'content-type': 'application/json' }), json: async () => ({ unreadCount: -1 }) },
        ]) {
            globalThis.fetch = async () => response;
            badge.lastRefresh = 0;
            await badge.refresh();
            assert.equal(badge.badgeTargets[0].textContent, '4');
        }
    } finally {
        globalThis.document = oldDocument;
        globalThis.fetch = oldFetch;
    }
});
