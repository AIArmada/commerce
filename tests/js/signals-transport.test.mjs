import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createSignalsTransport as create } from '../../packages/signals/resources/js/transport.js';
import { createSignalsPerformance } from '../../packages/signals/resources/js/performance.js';

const source = readFileSync(new URL('../../packages/signals/resources/js/transport.js', import.meta.url), 'utf8');
const performanceSource = readFileSync(new URL('../../packages/signals/resources/js/performance.js', import.meta.url), 'utf8');
const engagementSource = readFileSync(new URL('../../packages/signals/resources/js/engagement.js', import.meta.url), 'utf8');
const tracker = readFileSync(new URL('../../packages/signals/resources/js/tracker.js', import.meta.url), 'utf8');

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
    const composed = tracker.replace('__SIGNALS_TRANSPORT__', source.replace('export function createSignalsTransport', 'function createSignalsTransport')).replace('__SIGNALS_PERFORMANCE__', performanceSource.replace('export function createSignalsPerformance', 'function createSignalsPerformance')).replace('__SIGNALS_ENGAGEMENT__', engagementSource.replace('export function createSignalsEngagement', 'function createSignalsEngagement')).replace('__SIGNALS_PAGE_VIEW_EVENT__', '"page_view"').replaceAll('__TRACKER_SCRIPT_PATTERN__', 'tracker\\.js');
    assert.doesNotThrow(() => new Function(composed));
});

test('restores unacknowledged mobile events without storing consent credentials', async () => {
    let snapshot = [];
    const requests = [];
    const options = { writeKey: 'property', consentRevision: 'revision', endpoint: '/batch', now: () => 1000,
        schedule: () => 1, cancel: () => {}, identifier: () => 'stable-id',
        consentToken: () => 'fresh-token', onQueueChanged: items => { snapshot = items; },
        fetch: async (url, init) => { requests.push(JSON.parse(init.body)); return { ok: true, json: async () => ({ receipts: [{ index: 0, status: 'processed' }] }) }; } };
    const first = create(options);
    assert.equal(first.enqueue({ event_name: 'custom.mobile.launch', consent_token: 'old-token' }), true);
    assert.equal(snapshot[0].event.consent_token, undefined);
    const restored = create({ ...options, initialQueue: snapshot });
    await restored.flush();
    assert.equal(requests[0].events[0].idempotency_key, 'stable-id');
    assert.equal(requests[0].events[0].consent_token, 'fresh-token');
    assert.deepEqual(snapshot, []);
    restored.clear();
    assert.deepEqual(snapshot, []);
});

test('calculates bounded navigation vitals without retaining DOM entries', () => {
    const metric = createSignalsPerformance();
    metric.observe('largest-contentful-paint', [{startTime: 100}, {startTime: 230}]);
    metric.observe('layout-shift', [{startTime: 10, value: .1}, {startTime: 800, value: .2}, {startTime: 1800, value: .15}, {startTime: 1900, value: .8, hadRecentInput: true}]);
    metric.observe('event', [{interactionId: 1, duration: 200}, {interactionId: 1, duration: 190}, {interactionId: 2, duration: 120}]);
    assert.equal(metric.snapshot(100).LCP, 230);
    assert.equal(Math.round(metric.snapshot(100).CLS), 300);
    assert.equal(metric.snapshot(50).INP, 120);
    assert.equal(metric.snapshot(100).INP, undefined);
    assert.equal(metric.snapshot(49.5).INP, undefined);
    assert.equal(metric.snapshot(undefined).INP, undefined);
});

test('distinguishes zero layout shift from unavailable observations and omits an unavailable INP rank', () => {
    const metric = createSignalsPerformance();
    assert.equal(metric.snapshot(0).CLS, undefined);
    metric.enable('layout-shift');
    assert.equal(metric.snapshot(0).CLS, 0);
    metric.observe('layout-shift', [{startTime: 100, value: .4, hadRecentInput: true}]);
    assert.equal(metric.snapshot(0).CLS, 0);
    metric.observe('event', Array.from({length: 12}, (_, index) => ({interactionId: index + 1, duration: 20 + index})));
    assert.equal(metric.snapshot(499).INP, 22);
    assert.equal(metric.snapshot(500).INP, undefined);
});

test('does not authorize redirects of consent-bearing batch requests', async () => {
    const requests = [];
    const transport = create({
        writeKey: 'property', consentRevision: 'revision', endpoint: 'https://example.test/batch', now: () => 1000,
        schedule: () => 1, cancel: () => {}, identifier: () => 'event',
        consentToken: () => 'private-grant',
        fetch: async (url, init) => {
            requests.push({ url, redirect: init.redirect, token: JSON.parse(init.body).events[0].consent_token });
            throw new Error('redirect refused');
        },
    });
    assert.equal(transport.enqueue({ event_name: 'custom.mobile.launch' }), true);
    await transport.flush();
    assert.deepEqual(requests, [{ url: 'https://example.test/batch', redirect: 'error', token: 'private-grant' }]);
    transport.clear();
});
