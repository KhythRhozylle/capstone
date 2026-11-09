import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../assets/controllers/flash-message_controller.js', import.meta.url), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", '')
    .replace('export default class', 'return class');

function clockEnvironment() {
    let now = 0;
    let nextId = 0;
    const timers = new Map();
    const setTimeout = (callback, delay) => {
        const id = ++nextId;
        timers.set(id, { callback, due: now + delay });
        return id;
    };
    const clearTimeout = (id) => timers.delete(id);
    const FlashMessage = new Function('Controller', 'window', 'setTimeout', 'clearTimeout', source)(
        class {}, { setTimeout, clearTimeout }, setTimeout, clearTimeout,
    );

    return {
        createMessage() {
            const controller = new FlashMessage();
            const element = { removals: 0, remove() { this.removals++; } };
            controller.element = element;
            return { controller, element };
        },
        get pending() { return timers.size; },
        tick(milliseconds) {
            const end = now + milliseconds;
            while (true) {
                const next = [...timers.entries()]
                    .filter(([, timer]) => timer.due <= end)
                    .sort((left, right) => left[1].due - right[1].due)[0];
                if (!next) break;
                const [id, timer] = next;
                now = timer.due;
                timers.delete(id);
                timer.callback();
            }
            now = end;
        },
    };
}

test('an alert remains visible until five seconds and then disappears', () => {
    const clock = clockEnvironment();
    const { controller, element } = clock.createMessage();
    controller.connect();

    clock.tick(4999);
    assert.equal(element.removals, 0);
    clock.tick(1);
    assert.equal(element.removals, 1);
    assert.equal(clock.pending, 0);
});

test('dismissal before Turbo caches a page removes the alert and cancels its timer', () => {
    const clock = clockEnvironment();
    const { controller, element } = clock.createMessage();
    controller.connect();
    clock.tick(2000);

    controller.dismiss();
    assert.equal(element.removals, 1);
    assert.equal(clock.pending, 0);
    clock.tick(5000);
    assert.equal(element.removals, 1);
});

test('disconnect cancels expiration and reconnect gives the alert a fresh five seconds', () => {
    const clock = clockEnvironment();
    const { controller, element } = clock.createMessage();
    controller.connect();
    clock.tick(2000);
    controller.disconnect();

    assert.equal(clock.pending, 0);
    clock.tick(5000);
    assert.equal(element.removals, 0);
    controller.connect();
    assert.equal(clock.pending, 1);
    clock.tick(4999);
    assert.equal(element.removals, 0);
    clock.tick(1);
    assert.equal(element.removals, 1);
});

test('multiple alerts expire independently without dismissing a newer alert early', () => {
    const clock = clockEnvironment();
    const first = clock.createMessage();
    const second = clock.createMessage();
    first.controller.connect();
    clock.tick(2000);
    second.controller.connect();

    clock.tick(3000);
    assert.equal(first.element.removals, 1);
    assert.equal(second.element.removals, 0);
    assert.equal(clock.pending, 1);
    clock.tick(2000);
    assert.equal(first.element.removals, 1);
    assert.equal(second.element.removals, 1);
    assert.equal(clock.pending, 0);
});
