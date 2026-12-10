import { Controller } from '@hotwired/stimulus';

/*
 * Keeps one live connection to the Mercure hub and announces every change as a window event:
 *   realtime:message            (any change, detail = payload)
 *   realtime:<type-with-dashes> (e.g. realtime:notification-changed, realtime:chat-message)
 *   realtime:status             (detail = { connected })
 * The token travels in an Authorization header (fetch streaming), so the hub works from any
 * host or IP without cookies. The connection survives Turbo navigations.
 */

const MAX_DELAY = 30000;
const RENEW_BEFORE = 300; // seconds before token expiry

export function eventNameFor(type) {
    return `realtime:${String(type).replace(/[^a-z0-9]+/gi, '-')}`;
}

export function subscribeUrl(hubUrl, topics) {
    const url = new URL(hubUrl);
    (topics?.exact ?? []).forEach((topic) => url.searchParams.append('match', topic));
    (topics?.urlpattern ?? []).forEach((pattern) => url.searchParams.append('match_urlpattern', pattern));
    return url.toString();
}

/** Splits a text/event-stream chunk sequence into events; returns the unparsed remainder. */
export function parseEvents(buffer, onEvent) {
    const blocks = buffer.split(/\r?\n\r?\n/);
    const rest = blocks.pop();
    for (const block of blocks) {
        let id = null;
        const data = [];
        for (const line of block.split(/\r?\n/)) {
            if (line.startsWith('data:')) data.push(line.slice(5).replace(/^ /, ''));
            else if (line.startsWith('id:')) id = line.slice(3).trim();
        }
        if (data.length) onEvent({ id, data: data.join('\n') });
        else if (id) onEvent({ id, data: null });
    }
    return rest;
}

export class Connection {
    constructor(config, { fetchImpl, target, setTimer, clearTimer, now } = {}) {
        this.config = config;
        this.fetch = fetchImpl ?? ((...args) => fetch(...args));
        this.target = target ?? window;
        this.setTimer = setTimer ?? ((fn, ms) => setTimeout(fn, ms));
        this.clearTimer = clearTimer ?? ((id) => clearTimeout(id));
        this.now = now ?? (() => Date.now());
        this.delay = 1000;
        this.connected = false;
        this.lastEventId = null;
        this.stopped = true;
    }

    key() {
        return JSON.stringify([this.config.hubUrl, this.config.topics]);
    }

    start() {
        if (!this.stopped) return;
        this.stopped = false;
        this.open();
    }

    stop() {
        this.stopped = true;
        this.abort?.abort();
        this.clearTimer(this.retryTimer);
        this.setConnected(false);
    }

    setConnected(connected) {
        if (this.connected === connected) return;
        this.connected = connected;
        if (typeof window !== 'undefined') window.sasRealtime = { connected };
        this.target.dispatchEvent(new CustomEvent('realtime:status', { detail: { connected } }));
    }

    async renewTokenIfNeeded() {
        const { token, expiresAt, refreshUrl } = this.config;
        if (!token || !expiresAt || !refreshUrl) return;
        if (expiresAt - this.now() / 1000 > RENEW_BEFORE) return;
        const response = await this.fetch(refreshUrl, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error('token renewal failed');
        const fresh = await response.json();
        this.config = { ...this.config, token: fresh.token, expiresAt: fresh.expiresAt, hubUrl: fresh.hubUrl, topics: fresh.topics };
    }

    async open() {
        if (this.stopped) return;
        this.abort = new AbortController();
        try {
            await this.renewTokenIfNeeded();
            const headers = { Accept: 'text/event-stream' };
            if (this.config.token) headers.Authorization = `Bearer ${this.config.token}`;
            if (this.lastEventId) headers['Last-Event-ID'] = this.lastEventId;
            const response = await this.fetch(subscribeUrl(this.config.hubUrl, this.config.topics), {
                headers, cache: 'no-store', credentials: 'omit', signal: this.abort.signal,
            });
            if (!response.ok || !response.body) throw new Error(`hub answered ${response.status}`);
            this.setConnected(true);
            this.delay = 1000;
            this.scheduleRenewal();
            await this.read(response.body);
            throw new Error('stream closed');
        } catch {
            this.setConnected(false);
            if (this.stopped) return;
            const wait = this.delay;
            this.delay = Math.min(this.delay * 2, MAX_DELAY);
            this.retryTimer = this.setTimer(() => this.open(), wait);
        }
    }

    scheduleRenewal() {
        const { expiresAt } = this.config;
        this.clearTimer(this.renewTimer);
        if (!expiresAt) return;
        const ms = Math.max((expiresAt - RENEW_BEFORE) * 1000 - this.now(), 10000);
        // Reconnecting renews the token first; the stream itself keeps working until expiry.
        this.renewTimer = this.setTimer(() => this.abort?.abort(), ms);
    }

    async read(body) {
        const reader = body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        for (;;) {
            const { value, done } = await reader.read();
            if (done) return;
            buffer = parseEvents(buffer + decoder.decode(value, { stream: true }), (event) => this.handle(event));
        }
    }

    handle({ id, data }) {
        if (id) this.lastEventId = id;
        if (!data) return;
        let payload;
        try {
            payload = JSON.parse(data);
        } catch {
            return;
        }
        if (!payload || typeof payload.type !== 'string') return;
        this.target.dispatchEvent(new CustomEvent('realtime:message', { detail: payload }));
        this.target.dispatchEvent(new CustomEvent(eventNameFor(payload.type), { detail: payload }));
    }
}

let shared = null;
let closeTimer = null;

export default class extends Controller {
    static values = { config: Object, refreshUrl: String };

    connect() {
        if (typeof fetch !== 'function' || typeof ReadableStream === 'undefined') return;
        const config = { ...this.configValue, refreshUrl: this.refreshUrlValue || null };
        if (!config.hubUrl) return;
        clearTimeout(closeTimer);
        const next = new Connection(config);
        if (shared && shared.key() === next.key() && !shared.stopped) return; // same channels: keep the open stream
        shared?.stop();
        shared = next;
        shared.start();
    }

    disconnect() {
        // Turbo swaps the page body on navigation; keep the stream unless no page reconnects.
        clearTimeout(closeTimer);
        closeTimer = setTimeout(() => {
            if (!document.querySelector('[data-controller~="realtime"]')) {
                shared?.stop();
                shared = null;
            }
        }, 1000);
    }
}
