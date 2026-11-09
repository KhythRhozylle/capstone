import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../assets/controllers/document-type-suggestion_controller.js', import.meta.url), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", '')
    .replace('export default class', 'return class');

const labels = ['Certificate of Good Moral Character', 'Certificate of Enrollment (SAS)', 'SAS Certification', 'Referral letter', 'SAS clearance'];

function setup(value = '') {
    class Events {
        listeners = new Map();
        addEventListener(type, callback) {
            if (!this.listeners.has(type)) this.listeners.set(type, new Set());
            this.listeners.get(type).add(callback);
        }
        removeEventListener(type, callback) { this.listeners.get(type)?.delete(callback); }
        dispatchEvent(event) {
            event.target ??= this;
            for (const listener of [...(this.listeners.get(event.type) ?? [])]) listener(event);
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
            Object.assign(this, {
                tagName: tagName.toUpperCase(), children: [], attributes: {}, dataset: {}, style: {}, className: '',
                offsetWidth: 400, offsetHeight: 44, offsetTop: 0, scrollHeight: 240, clientHeight: 220, scrollTop: 0,
            });
        }
        append(child) { child.offsetTop = this.children.length * 44; this.children.push(child); child.parentNode = this; }
        remove() {
            if (this.parentNode) this.parentNode.children.splice(this.parentNode.children.indexOf(this), 1);
            this.parentNode = null;
        }
        setAttribute(name, content) { this.attributes[name] = String(content); }
        getAttribute(name) { return this.attributes[name] ?? null; }
        removeAttribute(name) { delete this.attributes[name]; }
        contains(target) {
            for (let current = target; current; current = current.parentNode) if (current === this) return true;
            return false;
        }
        closest(selector) {
            for (let current = this; current; current = current.parentNode) {
                if (selector.startsWith('.') && current.className.split(' ').includes(selector.slice(1))) return current;
            }
            return null;
        }
        focus() {
            if (document.activeElement !== this) {
                document.activeElement = this;
                this.dispatchEvent(new FakeEvent('focus'));
            }
        }
        getBoundingClientRect() { return {left: 50, top: 100, bottom: 150, width: 400}; }
    }
    document.body = new Element('body');
    document.createElement = (name) => new Element(name);
    const field = new Element('div');
    const input = Object.assign(new Element('input'), {id: 'document_type', value, disabled: false, readOnly: false});
    input.setAttribute('list', 'document_type_suggestions');
    const datalist = Object.assign(new Element('datalist'), {options: labels.map((label) => ({value: label}))});
    const toggle = Object.assign(new Element('button'), {hidden: true});
    field.append(input);
    field.append(datalist);
    field.append(toggle);
    document.body.append(field);
    const Controller = new Function('Controller', 'document', 'window', 'Node', 'Event', source)(
        class {}, document, window, Element, FakeEvent,
    );
    const controller = new Controller();
    Object.assign(controller, {element: field, inputTarget: input, suggestionsTarget: datalist, toggleTarget: toggle});
    for (const [eventName, method] of [['focus', 'suggest'], ['click', 'suggest'], ['input', 'filter'], ['keydown', 'keydown'], ['blur', 'blur']]) {
        input.addEventListener(eventName, (event) => controller[method](event));
    }
    const fire = (target, type, options = {}) => {
        const event = new FakeEvent(type, options);
        target.dispatchEvent(event);
        return event;
    };
    controller.connect();
    return {
        controller, document, window, input, toggle, field, fire,
        get menu() { return controller.menu; },
        open() { input.focus(); controller.suggest(); },
        type(text) { input.value = text; fire(input, 'input'); },
        key(key, extra = {}) { return fire(input, 'keydown', {key, ...extra}); },
        clickToggle() { controller.toggle(new FakeEvent('click')); },
    };
}

function assertClosed(env) {
    assert.equal(env.menu, null);
    assert.equal(env.input.getAttribute('aria-expanded'), 'false');
    assert.equal(env.toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(env.input.getAttribute('aria-activedescendant'), null);
}

test('enhancement retains an editable input and uses a native datalist again on disconnect', () => {
    const env = setup();
    assert.equal(env.input.getAttribute('list'), null, 'the browser and styled popup never open together');
    assert.equal(env.input.getAttribute('role'), 'combobox');
    assert.equal(env.input.getAttribute('aria-autocomplete'), 'list');
    assert.equal(env.toggle.hidden, false);
    env.open();
    assert.equal(env.menu.children.length, 5);
    assert.equal(env.document.activeElement, env.input);
    env.controller.disconnect();
    assert.equal(env.input.getAttribute('list'), 'document_type_suggestions');
    assert.equal(env.input.getAttribute('role'), null);
    assert.equal(env.toggle.hidden, true);
    assert.equal(env.document.count('pointerdown'), 0);
    assert.equal(env.document.count('turbo:before-cache'), 0);
    assert.equal(env.window.count('resize'), 0);
    assert.equal(env.window.count('scroll'), 0);
    env.controller.connect();
    env.open();
    assert.equal(env.menu.children.length, 5);
    assert.equal(env.document.count('pointerdown'), 1);
});

test('typing filters suggestions case insensitively and never replaces free text', () => {
    const env = setup();
    env.open();
    env.type('cerTIFicate');
    assert.deepEqual(env.menu.children.map((item) => item.textContent), labels.slice(0, 2));
    assert.equal(env.input.value, 'cerTIFicate');
    assert.equal(env.input.getAttribute('aria-activedescendant'), null);
    const enter = env.key('Enter');
    assert.equal(enter.defaultPrevented, false, 'Enter submits free text unless a suggestion was explicitly highlighted');
    assert.equal(env.input.value, 'cerTIFicate');
    env.type('My special office document');
    assertClosed(env);
    assert.equal(env.input.value, 'My special office document');
    assert.equal(env.key('Enter').defaultPrevented, false);
});

test('the dropdown button offers every suggestion even for an unmatched custom value', () => {
    const env = setup('Custom requirement');
    env.open();
    assertClosed(env);
    env.clickToggle();
    assert.deepEqual(env.menu.children.map((item) => item.textContent), labels);
    assert.equal(env.input.value, 'Custom requirement');
    assert.equal(env.document.activeElement, env.input);
    env.clickToggle();
    assertClosed(env);
    assert.equal(env.input.value, 'Custom requirement');
});

test('clicking a suggestion updates the original input and notifies form listeners once', () => {
    const env = setup('Custom requirement');
    const events = [];
    for (const type of ['input', 'change']) env.input.addEventListener(type, (event) => events.push([event.type, event.bubbles]));
    env.clickToggle();
    const menu = env.menu;
    const option = menu.children[3];
    const pointer = env.fire(menu, 'pointerdown', {target: option});
    assert.equal(pointer.defaultPrevented, true, 'pointer selection preserves input focus');
    env.fire(menu, 'click', {target: option});
    assert.equal(env.input.value, labels[3]);
    assert.deepEqual(events, [['input', true], ['change', true]]);
    assert.equal(env.document.activeElement, env.input);
    assertClosed(env);
});

test('arrow navigation highlights options while focus and typed text stay in the input until Enter', () => {
    const env = setup('Custom requirement');
    assert.equal(env.key('ArrowUp').defaultPrevented, true);
    assert.equal(env.document.activeElement, undefined);
    assert.equal(env.menu.children[4].getAttribute('aria-selected'), 'true');
    assert.equal(env.input.getAttribute('aria-activedescendant'), 'document_type_suggestion_4');
    assert.equal(env.input.value, 'Custom requirement');
    env.input.focus();
    env.key('ArrowDown');
    assert.equal(env.menu.children[0].getAttribute('aria-selected'), 'true');
    env.key('ArrowDown');
    assert.equal(env.menu.children[1].getAttribute('aria-selected'), 'true');
    assert.equal(env.menu.children[0].getAttribute('aria-selected'), 'false');
    assert.equal(env.document.activeElement, env.input);
    assert.equal(env.key('Enter').defaultPrevented, true);
    assert.equal(env.input.value, labels[1]);
    assertClosed(env);
});

test('typing after keyboard navigation clears active selection and composing Enter preserves text', () => {
    const env = setup();
    env.open();
    env.key('ArrowDown');
    env.type('sas');
    assert.equal(env.input.getAttribute('aria-activedescendant'), null);
    assert.equal(env.key('Enter').defaultPrevented, false);
    env.key('ArrowDown');
    assert.equal(env.key('Enter', {isComposing: true}).defaultPrevented, false);
    assert.equal(env.input.value, 'sas');
    assert.ok(env.menu);
});

test('Escape, Tab, blur, outside click, resize, page scroll and Turbo caching close without losing text', () => {
    for (const action of ['Escape', 'Tab', 'blur', 'outside', 'resize', 'scroll', 'cache']) {
        const env = setup('my document');
        env.clickToggle();
        if (action === 'Escape' || action === 'Tab') env.key(action);
        if (action === 'blur') env.fire(env.input, 'blur', {relatedTarget: env.document.body});
        if (action === 'outside') env.fire(env.document, 'pointerdown', {target: env.document.body});
        if (action === 'resize') env.fire(env.window, 'resize');
        if (action === 'scroll') env.fire(env.window, 'scroll', {target: env.document});
        if (action === 'cache') env.fire(env.document, 'turbo:before-cache');
        assertClosed(env);
        assert.equal(env.input.value, 'my document');
        env.clickToggle();
        assert.ok(env.menu, action + ' allows reopening');
    }
});

test('scrolling a menu or option leaves the dropdown open and outside clicks still close it', () => {
    const env = setup();
    env.open();
    const menu = env.menu;
    for (const target of [menu, menu.children[4]]) {
        env.fire(env.window, 'scroll', {target});
        assert.equal(env.menu, menu);
    }
    env.fire(env.document, 'pointerdown', {target: menu.children[1]});
    assert.equal(env.menu, menu);
    env.fire(env.document, 'pointerdown', {target: env.input});
    assert.equal(env.menu, menu);
    env.fire(env.document, 'pointerdown', {target: env.document.body});
    assertClosed(env);
});

test('labels remain plain text and disabled or read-only inputs do not offer selectable options', () => {
    const env = setup();
    env.controller.labels = ['<img src=x onerror=alert(1)>'];
    env.open();
    assert.equal(env.menu.children[0].textContent, '<img src=x onerror=alert(1)>');
    assert.equal(env.menu.children[0].children.length, 0);
    for (const property of ['disabled', 'readOnly']) {
        env.input[property] = true;
        env.controller.connect();
        assert.equal(env.toggle.hidden, true);
        env.controller.suggest();
        assertClosed(env);
        env.controller.disconnect();
        env.input[property] = false;
    }
});

test('the menu stays inside a narrow viewport and appears above an input near the bottom', () => {
    const env = setup();
    env.window.innerWidth = 320;
    env.window.innerHeight = 600;
    env.input.getBoundingClientRect = () => ({left: 100, top: 520, bottom: 570, width: 400});
    env.open();
    assert.equal(env.menu.style.width, '304px');
    assert.equal(env.menu.style.left, '8px');
    assert.equal(env.menu.style.maxHeight, '320px');
    assert.equal(env.menu.style.top, '470px');
});
