import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../assets/select_menu.js', import.meta.url), 'utf8');

function setup(selectedIndex = 0) {
    class Events {
        listeners = new Map();
        addEventListener(type, callback) {
            if (!this.listeners.has(type)) this.listeners.set(type, new Set());
            this.listeners.get(type).add(callback);
        }
        removeEventListener(type, callback) { this.listeners.get(type)?.delete(callback); }
        dispatchEvent(event) {
            event.target ??= this;
            for (const callback of [...(this.listeners.get(event.type) ?? [])]) callback(event);
            return !event.defaultPrevented;
        }
        count(type) { return this.listeners.get(type)?.size ?? 0; }
    }
    class FakeEvent {
        constructor(type, options = {}) { Object.assign(this, {type, defaultPrevented: false}, options); }
        preventDefault() { this.defaultPrevented = true; }
    }
    const document = new Events();
    const window = Object.assign(new Events(), {innerWidth: 1200, innerHeight: 800});
    class Element extends Events {
        constructor(tagName) {
            super();
            Object.assign(this, {tagName: tagName.toUpperCase(), children: [], attributes: {}, dataset: {}, style: {}, className: '', offsetWidth: 400, offsetHeight: 320, scrollHeight: 900});
        }
        append(child) { this.children.push(child); child.parentNode = this; }
        remove() { this.parentNode.children.splice(this.parentNode.children.indexOf(this), 1); this.parentNode = null; }
        setAttribute(name, value) { this.attributes[name] = value; }
        getAttribute(name) { return this.attributes[name]; }
        insertAdjacentHTML() {}
        contains(target) {
            for (let current = target; current; current = current.parentNode) if (current === this) return true;
            return false;
        }
        closest(selector) {
            for (let current = this; current; current = current.parentNode) {
                if (selector === 'select' && current.tagName === 'SELECT') return current;
                if (selector.startsWith('.') && current.className.split(' ').includes(selector.slice(1))) return current;
            }
            return null;
        }
        focus() {
            document.activeElement = this;
            // Focusing an offscreen option scrolls its menu in the browser.
            if (this.tagName === 'BUTTON' && Number(this.dataset.index) > 4) scroll(this.parentNode);
        }
        getBoundingClientRect() { return {left: 50, top: 100, bottom: 140, width: 400}; }
    }
    class Select extends Element {
        constructor() {
            super('select');
            Object.assign(this, {multiple: false, size: 1, disabled: false, selectedIndex});
            for (let index = 0; index < 16; ++index) {
                const option = new Element('option');
                Object.assign(option, {index, value: `office-${index + 1}`, textContent: `SAS office ${index + 1}`, disabled: false});
                this.append(option);
            }
        }
        get value() { return this.children[this.selectedIndex].value; }
    }
    document.createElement = (tagName) => new Element(tagName);
    document.body = new Element('body');
    const select = new Select();
    document.body.append(select);
    // The application registers a capture listener on window for scroll events.
    const scroll = (target) => window.dispatchEvent(new FakeEvent('scroll', {target}));
    const fire = (target, type, options = {}) => target.dispatchEvent(new FakeEvent(type, options));
    new Function('window', 'document', 'HTMLSelectElement', 'Node', 'Event', source)(window, document, Select, Element, FakeEvent);
    return {
        window, document, select, scroll, fire,
        get menu() { return document.body.children.find((child) => child.className === 'select-menu'); },
        open() { fire(document, 'mousedown', {target: select, button: 0}); },
    };
}

function assertClosed(env) {
    assert.equal(env.menu, undefined);
    assert.equal(env.select.getAttribute('aria-expanded'), 'false');
    assert.equal(env.window.count('scroll'), 0);
    assert.equal(env.window.count('resize'), 0);
    assert.equal(env.document.count('turbo:before-cache'), 0);
    assert.equal(env.document.count('mousedown'), 1, 'only the permanent select opener remains');
}

test('scrolling the long office menu or a menu descendant keeps it open', () => {
    const env = setup();
    env.open();
    const menu = env.menu;
    assert.equal(menu.children.length, 16);
    for (const target of [menu, menu.children[12], menu.children[12].children[0]]) {
        menu.scrollTop = 600;
        env.scroll(target);
        assert.equal(env.menu, menu);
        assert.equal(env.select.getAttribute('aria-expanded'), 'true');
        assert.equal(menu.scrollTop, 600);
    }
});

test('keyboard navigation reaches the last office and selection updates the original form field', () => {
    const env = setup();
    const changes = [];
    for (const type of ['input', 'change']) env.select.addEventListener(type, (event) => changes.push([event.type, event.bubbles]));
    env.open();
    const menu = env.menu;
    for (let index = 1; index < 16; ++index) {
        env.fire(menu, 'keydown', {key: 'ArrowDown'});
        assert.equal(env.document.activeElement, menu.children[index]);
        assert.equal(env.menu, menu, 'focus-induced menu scrolling must not close it');
    }
    env.fire(menu, 'click', {target: menu.children[15].children[0]});
    assert.equal(env.select.value, 'office-16');
    assert.deepEqual(changes, [['input', true], ['change', true]]);
    assert.equal(env.document.activeElement, env.select);
    assertClosed(env);
});

test('opening an already selected office near the bottom survives initial focus scrolling', () => {
    const env = setup(15);
    env.fire(env.document, 'keydown', {target: env.select, key: 'Enter'});
    assert.ok(env.menu);
    assert.equal(env.document.activeElement, env.menu.children[15]);
    assert.equal(env.select.value, 'office-16');
    assert.equal(env.menu.children[15].getAttribute('aria-selected'), 'true');
});

test('scrolling the page, document or window still closes the floating menu and removes listeners', () => {
    for (const targetName of ['body', 'document', 'window']) {
        const env = setup();
        env.open();
        env.scroll(targetName === 'body' ? env.document.body : env[targetName]);
        assertClosed(env);
    }
});

test('resize, Turbo caching, outside click, Escape and Tab retain their existing close behavior', () => {
    for (const action of ['resize', 'cache', 'outside', 'escape', 'tab']) {
        const env = setup();
        env.open();
        if (action === 'resize') env.fire(env.window, 'resize');
        if (action === 'cache') env.fire(env.document, 'turbo:before-cache');
        if (action === 'outside') env.fire(env.document, 'mousedown', {target: env.document.body, button: 0});
        if (action === 'escape' || action === 'tab') env.fire(env.menu, 'keydown', {key: action === 'escape' ? 'Escape' : 'Tab'});
        assertClosed(env);
        env.open();
        assert.ok(env.menu, `${action} cleanup allows the menu to reopen`);
    }
});
