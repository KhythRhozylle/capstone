import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../assets/controllers/realtime_controller.js', import.meta.url), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", '')
    .replaceAll('export function', 'function')
    .replace('export class', 'class')
    .replace('export default class', 'const RealtimeController = class')
    + '\nreturn { eventNameFor, subscribeUrl, parseEvents, Connection };';
const { eventNameFor, subscribeUrl, parseEvents, Connection } = new Function('Controller', source)(class {});

const encoder = new TextEncoder();

function streamOf(chunks) {
    let index = 0;
    return { getReader: () => ({ read: async () => (index < chunks.length ? { value: encoder.encode(chunks[index++]), done: false } : { done: true }) }) };
}

function harness(fetchImpl, config = {}) {
    const events = [];
    const timers = [];
    const target = { dispatchEvent: (event) => events.push([event.type, event.detail]) };
    const connection = new Connection({ hubUrl: 'http://192.168.1.20:3000/.well-known/mercure', token: 'abc', topics: { exact: ['https://sas.local/user/7'] }, ...config }, {
        fetchImpl, target, setTimer: (fn, ms) => timers.push([fn, ms]), clearTimer: () => {}, now: () => 1_000_000,
    });
    return { connection, events, timers };
}

test('event names use dashes so Stimulus actions can listen to them', () => {
    assert.equal(eventNameFor('notification.changed'), 'realtime:notification-changed');
    assert.equal(eventNameFor('chat.message'), 'realtime:chat-message');
});

test('subscribes to exact topics and URL patterns on the hub address given', () => {
    const url = new URL(subscribeUrl('http://10.0.0.5:3000/.well-known/mercure', { exact: ['https://sas.local/user/1', 'https://sas.local/announcements'], urlpattern: ['https://sas.local/unit/:id'] }));
    assert.equal(url.host, '10.0.0.5:3000');
    assert.deepEqual(url.searchParams.getAll('match'), ['https://sas.local/user/1', 'https://sas.local/announcements']);
    assert.deepEqual(url.searchParams.getAll('match_urlpattern'), ['https://sas.local/unit/:id']);
});

test('parses server-sent events split across chunks', () => {
    const seen = [];
    let rest = parseEvents('id: 1\ndata: {"type":"a"}\n\nid: 2\ndata: {"ty', (event) => seen.push(event));
    rest = parseEvents(rest + 'pe":"b"}\n\n:\n\n', (event) => seen.push(event));
    assert.deepEqual(seen, [{ id: '1', data: '{"type":"a"}' }, { id: '2', data: '{"type":"b"}' }]);
    assert.equal(rest, '');
});

test('sends the token in a header and announces each change as window events', async () => {
    let request;
    const { connection, events } = harness(async (url, options) => {
        request = { url, options };
        return { ok: true, body: streamOf(['id: x1\ndata: {"type":"chat.message","from":2,"to":7}\n\n']) };
    });
    connection.stopped = false;
    await connection.open();

    assert.equal(request.options.headers.Authorization, 'Bearer abc');
    assert.equal(request.options.credentials, 'omit');
    assert.deepEqual(events.slice(0, 3), [
        ['realtime:status', { connected: true }],
        ['realtime:message', { type: 'chat.message', from: 2, to: 7 }],
        ['realtime:chat-message', { type: 'chat.message', from: 2, to: 7 }],
    ]);
    assert.equal(connection.lastEventId, 'x1');
});

test('retries after 1s, 2s, 4s … but never waits longer than 30s', async () => {
    const { connection, timers, events } = harness(async () => { throw new Error('hub down'); });
    connection.stopped = false;
    for (let i = 0; i < 8; i++) await connection.open();

    assert.deepEqual(timers.map(([, ms]) => ms), [1000, 2000, 4000, 8000, 16000, 30000, 30000, 30000]);
    assert.ok(events.every(([type]) => type !== 'realtime:message'));
});

test('renews an expiring token before reconnecting', async () => {
    const calls = [];
    const { connection } = harness(async (url, options) => {
        calls.push([String(url), options.headers?.Authorization]);
        if (String(url) === '/api/realtime/token') return { ok: true, json: async () => ({ token: 'fresh', expiresAt: 5000, hubUrl: 'http://192.168.1.20:3000/.well-known/mercure', topics: { exact: ['https://sas.local/user/7'] } }) };
        return { ok: true, body: streamOf([]) };
    }, { expiresAt: 1000 + 60, refreshUrl: '/api/realtime/token' });
    connection.stopped = false;
    await connection.open();

    assert.equal(calls[0][0], '/api/realtime/token');
    assert.equal(calls[1][1], 'Bearer fresh');
});

test('anonymous visitors connect without an Authorization header', async () => {
    let headers;
    const { connection } = harness(async (url, options) => { headers = options.headers; return { ok: true, body: streamOf([]) }; }, { token: null });
    connection.stopped = false;
    await connection.open();
    assert.equal(headers.Authorization, undefined);
});
