import { Controller } from '@hotwired/stimulus';
import { morphChildren } from '@hotwired/turbo';

/*
 * Re-loads one region of the page in place when a matching live change arrives.
 *   <section id="announcements" data-controller="live-refresh"
 *            data-live-refresh-types-value='["announcement.changed"]'>
 * The current URL is fetched again and only this region is updated, so the rest of the page
 * and the scroll position stay. Modes:
 *   morph   (default) changes only what differs: best for plain lists;
 *   replace swaps the region's content so the scripts inside start fresh: use it when the
 *           region holds interactive widgets (paged tables, pickers, charts).
 * Nothing is replaced while someone is typing in the region, while one of its forms holds
 * unsaved input, or while it carries data-live-refresh-paused; the update is applied later.
 * Dispatches "live-refresh:updated" afterwards.
 */

/** True when a form in root (other than a search/filter form) has values the user changed. */
export function hasUnsavedInput(root) {
    for (const form of root.querySelectorAll('form')) {
        if ((form.getAttribute('method') || 'get').toLowerCase() === 'get') continue;
        for (const field of form.elements) {
            if (field.disabled || ['hidden', 'submit', 'button', 'search', 'reset'].includes(field.type)) continue;
            if (field.type === 'checkbox' || field.type === 'radio') {
                if (field.checked !== field.defaultChecked) return true;
            } else if (field.tagName === 'SELECT') {
                if ([...field.options].some((option) => option.selected !== option.defaultSelected)) return true;
            } else if (field.type === 'file') {
                if (field.files?.length) return true;
            } else if ('defaultValue' in field && field.value !== field.defaultValue) {
                return true;
            }
        }
    }
    return false;
}

export default class extends Controller {
    static values = { types: Array, delay: { type: Number, default: 400 }, mode: { type: String, default: 'morph' } };

    connect() {
        this.onMessage = (event) => this.receive(event.detail);
        this.onResume = () => this.resume();
        window.addEventListener('realtime:message', this.onMessage);
        for (const name of ['focusout', 'reset', 'live-refresh:resume']) this.element.addEventListener(name, this.onResume);
    }

    disconnect() {
        window.removeEventListener('realtime:message', this.onMessage);
        for (const name of ['focusout', 'reset', 'live-refresh:resume']) this.element.removeEventListener(name, this.onResume);
        clearTimeout(this.timer);
        this.request?.abort();
    }

    receive(detail) {
        if (!detail || !this.typesValue.includes(detail.type)) return;
        this.pending = true;
        this.schedule();
    }

    /** Applies a held-back update, e.g. once a search box is cleared. */
    resume() {
        if (this.pending) this.schedule();
    }

    schedule() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.refresh(), this.delayValue);
    }

    isBusy() {
        if (this.element.hasAttribute('data-live-refresh-paused')) return true;
        const active = document.activeElement;
        if (active && active !== document.body && this.element.contains(active) && active.matches('input, textarea, select, [contenteditable="true"]')) return true;
        return hasUnsavedInput(this.element);
    }

    async refresh() {
        if (!this.pending || !this.element.id) return;
        if (this.isBusy()) return; // retried on focusout / resume
        this.pending = false;
        this.request?.abort();
        this.request = new AbortController();
        try {
            const response = await fetch(window.location.href, {
                headers: { Accept: 'text/html' }, credentials: 'same-origin', cache: 'no-store', signal: this.request.signal,
            });
            if (!response.ok || response.redirected) return;
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = page.getElementById(this.element.id);
            if (!fresh) return;
            if (this.isBusy()) {
                this.pending = true;
                return;
            }
            if (this.modeValue === 'replace') this.element.replaceChildren(...[...fresh.childNodes].map((node) => document.importNode(node, true)));
            else morphChildren(this.element, fresh);
            // Scroll-in animations already ran for this region: show refreshed items at once.
            this.element.querySelectorAll('[data-reveal]').forEach((item) => item.classList.add('is-visible'));
            this.dispatch('updated');
        } catch {
            // Offline or aborted: the next change or page load catches up.
        }
    }
}
