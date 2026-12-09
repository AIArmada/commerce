import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../packages/signals/resources/js/transport.js', import.meta.url), 'utf8');
const tracker = readFileSync(new URL('../../packages/signals/resources/js/tracker.js', import.meta.url), 'utf8');
const create = runInNewContext(source + '\ncreateSignalsTransport', { TextEncoder, AbortController });

test('retains the same event key through an ambiguous failure and partial receipt response', async () => {
    let sequence = 0;
    const requests = [];
    const transport = create({
        writeKey: 'property', consentRevision: 'revision', endpoint: '/batch', now: () => 1000,
        schedule: () => 1, cancel: () => {}, identifier: () => String(++sequence),
        fetch: async (url, options) => {
            requests.push(JSON.parse(options.body));
            if (requests.length === 1) throw Error('connection lost after commit');
            if (requests.length === 2) return { ok: true, json: async () => ({ receipts: [{ index: 0, status: 'processed' }] }) };
            return { ok: true, json: async () => ({ receipts: [{ index: 0, status: 'pending' }] }) };
        }
    });
    assert.equal(transport.enqueue({ event_name: 'custom.first', consent_token: 'do-not-store' }), true);
    assert.equal(transport.enqueue({ event_name: 'custom.second' }), true);
    await transport.flush();
    await transport.flush();
    await transport.flush();
    assert.deepEqual(requests[0], requests[1]);
    assert.equal(requests[0].events[0].consent_token, undefined);
    assert.equal(requests[0].events[0].consent_revision, 'revision');
    assert.equal(requests[2].events.length, 1);
    assert.equal(requests[2].events[0].idempotency_key, requests[0].events[1].idempotency_key);
});

test('drops expired events and stops accepting after consent withdrawal', async () => {
    let now = 1000;
    let requests = 0;
    const transport = create({
        writeKey: 'property', consentRevision: 'revision', endpoint: '/batch', now: () => now,
        schedule: () => 1, cancel: () => {}, identifier: () => 'key',
        fetch: async () => { requests++; return { ok: true, json: async () => ({ receipts: [{ index: 0, status: 'rejected', code: 'consent_denied' }] }) }; }
    });
    transport.enqueue({ event_name: 'custom.expired' });
    now += 300001;
    await transport.flush();
    assert.equal(requests, 0);
    transport.enqueue({ event_name: 'custom.denied' });
    await transport.flush();
    assert.equal(requests, 1);
    assert.equal(transport.enqueue({ event_name: 'custom.after-withdrawal' }), false);
});

test('composed browser asset is valid JavaScript', () => {
    const composed = tracker.replace('__SIGNALS_TRANSPORT__', source).replace('__SIGNALS_PAGE_VIEW_EVENT__', '"page_view"').replaceAll('__TRACKER_SCRIPT_PATTERN__', 'tracker\\.js');
    assert.doesNotThrow(() => new Function(composed));
});
