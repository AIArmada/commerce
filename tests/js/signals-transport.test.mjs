import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { createSignalsTransport as create } from '../../packages/signals/resources/js/transport.js';
import { createSignalsPerformance } from '../../packages/signals/resources/js/performance.js';
import { createSignalsEngagement } from '../../packages/signals/resources/js/engagement.js';

const source = readFileSync(new URL('../../packages/signals/resources/js/transport.js', import.meta.url), 'utf8');
const performanceSource = readFileSync(new URL('../../packages/signals/resources/js/performance.js', import.meta.url), 'utf8');
const engagementSource = readFileSync(new URL('../../packages/signals/resources/js/engagement.js', import.meta.url), 'utf8');
const heatmapsSource = readFileSync(new URL('../../packages/signals/resources/js/heatmaps.js', import.meta.url), 'utf8');
const tracker = readFileSync(new URL('../../packages/signals/resources/js/tracker.js', import.meta.url), 'utf8');

function composeTracker() {
    return tracker.replace('__SIGNALS_TRANSPORT__', source.replace('export function createSignalsTransport', 'function createSignalsTransport')).replace('__SIGNALS_PERFORMANCE__', performanceSource.replace('export function createSignalsPerformance', 'function createSignalsPerformance')).replace('__SIGNALS_ENGAGEMENT__', engagementSource.replace('export function createSignalsEngagement', 'function createSignalsEngagement')).replace('__SIGNALS_HEATMAPS__', heatmapsSource.replace('export function createSignalsHeatmaps', 'function createSignalsHeatmaps')).replace('__SIGNALS_PAGE_VIEW_EVENT__', '"page_view"').replaceAll('__TRACKER_SCRIPT_PATTERN__', 'tracker\\.js');
}

class FakeElement {
    constructor(tag = 'div') {
        this.tagName = tag.toUpperCase();
        this.nodeType = 1;
        this.isConnected = true;
        this.attrs = {};
        this.dataset = {};
        this.className = '';
        this.id = '';
    }
    getAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null; }
    setAttribute(name, value) { this.attrs[name] = String(value); }
    hasAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attrs, name); }
    closest() { return null; }
    matches() { return false; }
    querySelectorAll() { return []; }
    contains() { return false; }
    getBoundingClientRect() { return { top: 0, height: 0 }; }
}

class FakeForm extends FakeElement {
    constructor(attrs = {}) {
        super('form');
        this.attrs = { ...attrs };
    }
    closest(selector) { return selector.includes('form[data-signal-form]') ? this : null; }
}
class FakeMedia extends FakeElement {}
class FakeAnchor extends FakeElement {}
class FakeHTMLElement extends FakeElement {}

function createEmitter() {
    const listeners = new Map();
    return {
        listeners,
        addEventListener(type, listener) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(listener);
        },
        removeEventListener(type, listener) {
            const list = listeners.get(type);
            if (!list) return;
            const index = list.indexOf(listener);
            if (index !== -1) list.splice(index, 1);
        },
        emit(type, event = {}) {
            if (!event.type) event.type = type;
            for (const listener of [...(listeners.get(type) || [])]) listener(event);
        },
        count(type, name) {
            return (listeners.get(type) || []).filter(listener => !name || listener.name === name).length;
        },
    };
}

function createTrackerEnvironment(config = {}) {
    const documentEmitter = createEmitter();
    const windowEmitter = createEmitter();
    const location = { href: 'https://example.test/', origin: 'https://example.test', pathname: '/', search: '' };
    const sessionValues = new Map();
    const sessionStorage = {
        get length() { return sessionValues.size; },
        key(index) { return [...sessionValues.keys()][index] ?? null; },
        getItem(key) { return sessionValues.has(key) ? sessionValues.get(key) : null; },
        setItem(key, value) { sessionValues.set(key, String(value)); },
        removeItem(key) { sessionValues.delete(key); },
    };
    const timeouts = new Map();
    const intervals = new Map();
    const clearedIntervals = [];
    const rafQueue = [];
    let timerId = 1;
    function scheduleTimeout(fn, delay = 0) {
        const id = timerId++;
        timeouts.set(id, { id, fn, delay: Number(delay) || 0 });
        return id;
    }
    function cancelTimeout(id) { timeouts.delete(id); }
    function scheduleInterval(fn, delay = 0) {
        const id = timerId++;
        intervals.set(id, { id, fn, delay: Number(delay) || 0 });
        return id;
    }
    function cancelInterval(id) {
        clearedIntervals.push(id);
        intervals.delete(id);
    }
    const requests = [];
    const fetch = async (_url, init) => {
        const data = JSON.parse(init.body);
        requests.push({ url: _url, init, body: data });
        return { ok: true, status: 200, json: async () => ({ receipts: data.events.map((_, index) => ({ index, status: 'processed' })) }) };
    };
    const heatmapPage = config.heatmapPage === false ? null : new FakeElement('main');
    if (heatmapPage) {
        heatmapPage.attrs['data-signals-heatmap-version'] = 'home-v1';
        heatmapPage.dataset.signalsHeatmapVersion = 'home-v1';
        heatmapPage.isConnected = true;
        heatmapPage.bounds = config.heatmapBounds ?? { top: 0, height: 1000 };
        heatmapPage.getBoundingClientRect = function () { return this.bounds; };
        heatmapPage.closest = function (selector) { return config.heatmapPrivate && selector.includes('data-signal-private') ? heatmapPage : null; };
    }
    let heatmapQueries = 0;
    const documentElement = new FakeElement('html');
    documentElement.scrollHeight = config.scrollHeight ?? 1000;
    const document = {
        visibilityState: 'visible',
        referrer: '',
        documentElement,
        currentScript: null,
        ...documentEmitter,
        querySelector(selector) {
            if (selector === '[data-signals-heatmap-version]') {
                heatmapQueries++;
                return heatmapPage;
            }
            return null;
        },
        querySelectorAll() { return []; },
    };
    const rules = config.rules ?? [{
        id: 'rule-1',
        slug: 'product-click',
        name: 'Product click',
        trigger_type: 'click',
        selector: 'button.product',
        event_name: 'custom.product.click',
        event_category: 'engagement',
        page_pattern: config.pagePattern ?? '/products/*',
    }];
    document.currentScript = {
        src: 'https://example.test/tracker.js',
        dataset: {
            writeKey: 'property',
            consentRevision: 'revision-1',
            grantedPurposes: JSON.stringify(config.grantedPurposes ?? ['analytics', 'marketing', 'experience_recording', 'identity_linkage']),
            analyticsBaseline: config.analyticsBaseline === true ? 'true' : 'false',
            heatmapBaseline: config.heatmapBaseline === true ? 'true' : 'false',
            heatmapsAvailable: config.heatmapsAvailable === false ? 'false' : 'true',
            identifyAvailable: config.identifyAvailable === false ? 'false' : 'true',
            anonymousId: 'anonymous-1',
            sessionId: config.sessionId ?? 'session-1',
            sessionStartedAt: '2026-01-01T00:00:00.000Z',
            batchEndpoint: 'https://example.test/collect/browser-batch',
            enableEngagement: config.engagement === false ? 'false' : 'true',
            enableHeatmaps: config.heatmaps === false ? 'false' : 'true',
            heatmapConfig: config.heatmaps === false || config.heatmapsAvailable === false ? undefined : JSON.stringify({
                sampling_percent: 100,
                pages: [
                    { path: '/', page_version: 'home-v1', origin: 'https://example.test' },
                    { path: '/products/1', page_version: 'home-v1', origin: 'https://example.test' },
                    { path: '/bfcache', page_version: 'home-v1', origin: 'https://example.test' },
                ],
            }),
            enablePerformance: 'false',
            enableGeolocation: 'false',
            inlineTracking: config.inlineTracking === false ? 'false' : 'true',
            interactionRules: JSON.stringify(rules),
            ...(config.dataset ?? {}),
        },
    };
    const history = {
        pushState(_state, _title, url) {
            const next = new URL(String(url), location.href);
            location.href = next.href;
            location.pathname = next.pathname;
            location.search = next.search;
        },
        replaceState(_state, _title, url) {
            const next = new URL(String(url), location.href);
            location.href = next.href;
            location.pathname = next.pathname;
            location.search = next.search;
        },
    };
    const window = {
        location,
        history,
        ...windowEmitter,
        innerHeight: config.innerHeight ?? 800,
        innerWidth: config.innerWidth ?? 1200,
        scrollY: 0,
        fetch,
        crypto: { getRandomValues(bytes) { bytes.fill(7); return bytes; } },
        setTimeout: scheduleTimeout,
        clearTimeout: cancelTimeout,
        setInterval: scheduleInterval,
        clearInterval: cancelInterval,
        requestAnimationFrame(callback) { rafQueue.push(callback); return rafQueue.length; },
        dispatchEvent(event) { windowEmitter.emit(event.type, event); },
    };
    window.window = window;
    const sandbox = {
        window,
        document,
        location,
        history,
        sessionStorage,
        navigator: { userAgent: 'Mozilla/5.0', sendBeacon: undefined, geolocation: undefined, globalPrivacyControl: config.gpc === true },
        performance: { now: config.now ?? (() => 1), getEntriesByType: () => [] },
        Element: FakeElement,
        HTMLElement: FakeHTMLElement,
        HTMLAnchorElement: FakeAnchor,
        HTMLFormElement: FakeForm,
        HTMLMediaElement: FakeMedia,
        Event: class Event { constructor(type) { this.type = type; } },
        AbortController,
        URL,
        URLSearchParams,
        TextEncoder: globalThis.TextEncoder,
        fetch,
        setTimeout: scheduleTimeout,
        clearTimeout: cancelTimeout,
        console,
    };
    sandbox.crypto = window.crypto;
    sandbox.window.setTimeout = scheduleTimeout;
    sandbox.window.clearTimeout = cancelTimeout;
    sandbox.window.setInterval = scheduleInterval;
    sandbox.window.clearInterval = cancelInterval;
    vm.runInNewContext(composeTracker(), sandbox);
    function runTimeouts(maxDelay = 0) {
        const due = [...timeouts.values()].filter(entry => entry.delay <= maxDelay).sort((left, right) => left.delay - right.delay);
        for (const entry of due) {
            if (!timeouts.has(entry.id)) continue;
            timeouts.delete(entry.id);
            entry.fn();
        }
    }
    function runRafs() {
        const callbacks = rafQueue.splice(0);
        for (const callback of callbacks) callback();
    }
    return {
        sandbox,
        window,
        document,
        location,
        history,
        timeouts,
        intervals,
        clearedIntervals,
        requests,
        rafQueue,
        heatmapPage,
        getHeatmapQueries: () => heatmapQueries,
        runTimeouts,
        runRafs,
        flushMicrotasks: () => new Promise(resolve => setImmediate(resolve)),
        documentEmitter,
        windowEmitter,
    };
}

async function flushedTrackerEvents(environment) {
    environment.runTimeouts(5000);
    await environment.flushMicrotasks();
    return environment.requests.flatMap(request => request.body.events);
}

function outboundAnchor(options = {}) {
    const anchor = new FakeAnchor('a');
    anchor.href = options.href ?? 'https://external.test/contact';
    anchor.origin = 'https://example.test';
    anchor.pathname = '/';
    anchor.attrs = { href: anchor.href };
    if (options.download) anchor.attrs.download = '';
    if (options.signalEvent) {
        anchor.attrs['data-signal-event'] = options.signalEvent;
        anchor.dataset.signalEvent = options.signalEvent;
    }
    if (options.disabled) anchor.matches = selector => selector === '[disabled], [aria-disabled="true"]';
    const ignored = options.ignore === 'self' ? anchor : options.ignore === 'ancestor' ? new FakeElement('section') : null;
    anchor.closest = function (selector) {
        if (selector === 'a[href]') return anchor;
        if (selector === '[data-signal-ignore-outbound]') return ignored;
        if (selector === '[data-signal-event]') return options.signalEvent ? anchor : null;
        if (selector === '[disabled], [aria-disabled="true"]') return null;
        if (selector.includes('data-signal-private')) return null;
        if (options.ruleSelector && selector === options.ruleSelector) return anchor;
        return null;
    };
    return anchor;
}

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
    const composed = composeTracker();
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

test('sizes a twenty-event flush with at most two JSON serializations', async () => {
    let sequence = 0;
    const requests = [];
    const transport = create({
        writeKey: 'property', consentRevision: 'revision', endpoint: '/batch', now: () => 1000,
        schedule: () => 1, cancel: () => {}, identifier: () => 'id-' + ++sequence,
        consentToken: () => 'fresh-token',
        fetch: async (_url, init) => {
            requests.push(JSON.parse(init.body));
            return { ok: true, status: 200, json: async () => ({ receipts: requests[0].events.map((_, index) => ({ index, status: 'processed' })) }) };
        },
    });
    for (let index = 0; index < 20; index++) {
        assert.equal(transport.enqueue({ event_name: 'custom.sized', sequence: index, payload: 'x'.repeat(200) }), true);
    }
    const original = JSON.stringify;
    let calls = 0;
    JSON.stringify = function (...args) {
        calls++;
        return original.apply(JSON, args);
    };
    try {
        await transport.flush();
    } finally {
        JSON.stringify = original;
    }
    assert.equal(requests.length, 1);
    assert.equal(requests[0].events.length, 20);
    assert.ok(calls <= 2, 'expected at most 2 JSON.stringify calls during flush, got ' + calls);
});

test('emits granular queue mutations for add, update, remove and clear', async () => {
    let now = 1000;
    let sequence = 0;
    let response = { ok: true, status: 200, json: async () => ({ receipts: [{ index: 0, status: 'processed' }] }) };
    const mutations = [];
    const transport = create({
        writeKey: 'property', consentRevision: 'revision', endpoint: '/batch', now: () => now,
        schedule: () => 1, cancel: () => {}, identifier: () => 'id-' + ++sequence,
        onQueueMutation: mutation => mutations.push(mutation),
        fetch: async () => response,
    });
    assert.equal(transport.enqueue({ event_name: 'custom.first' }), true);
    assert.deepEqual(mutations.map(mutation => mutation.type), ['add']);
    assert.equal(mutations[0].item.event.idempotency_key, 'id-1');
    await transport.flush();
    assert.deepEqual(mutations.map(mutation => mutation.type), ['add', 'update', 'remove']);
    assert.equal(mutations[1].items[0].attempts, 1);
    assert.deepEqual(mutations[2].keys, ['id-1']);
    response = { ok: false, status: 422, json: async () => ({}) };
    assert.equal(transport.enqueue({ event_name: 'custom.rejected' }), true);
    await transport.flush();
    assert.deepEqual(mutations.slice(-2).map(mutation => mutation.type), ['update', 'remove']);
    assert.deepEqual(mutations.at(-1).keys, ['id-2']);
    response = { ok: true, status: 200, json: async () => ({ receipts: [{ index: 0, status: 'processed' }] }) };
    assert.equal(transport.enqueue({ event_name: 'custom.expired' }), true);
    now += 300001;
    assert.equal(transport.enqueue({ event_name: 'custom.fresh' }), true);
    assert.ok(mutations.some(mutation => mutation.type === 'remove' && mutation.keys.includes('id-3')));
    transport.clear();
    assert.equal(mutations.at(-1).type, 'clear');
});

test('urgent flush drains queued events during an in-flight flush without exposing consent tokens in URLs', async () => {
    let sequence = 0;
    let releaseFirst;
    let firstStarted;
    const started = new Promise(resolve => { firstStarted = resolve; });
    const requests = [];
    const transport = create({
        writeKey: 'property', consentRevision: 'revision', endpoint: 'https://example.test/collect/browser-batch?fixed=1', now: () => 1000,
        schedule: () => 1, cancel: () => {}, identifier: () => 'id-' + ++sequence,
        consentToken: () => 'private-grant',
        fetch: async (url, init) => {
            const data = JSON.parse(init.body);
            requests.push({ url, init, body: data });
            if (requests.length === 1) {
                firstStarted();
                return new Promise(resolve => { releaseFirst = () => resolve({ ok: true, status: 200, json: async () => ({ receipts: data.events.map((_, index) => ({ index, status: 'processed' })) }) }); });
            }
            return { ok: true, status: 200, json: async () => ({ receipts: data.events.map((_, index) => ({ index, status: 'processed' })) }) };
        },
    });
    assert.equal(transport.enqueue({ event_name: 'custom.first' }), true);
    const firstFlush = transport.flush();
    await started;
    assert.equal(transport.enqueue({ event_name: 'custom.second' }), true);
    assert.equal(transport.enqueue({ event_name: 'custom.third' }), true);
    await transport.flush(true);
    assert.equal(requests.length, 2);
    assert.equal(requests[1].init.keepalive, true);
    assert.equal(requests[1].init.redirect, 'error');
    assert.equal(requests[1].url, 'https://example.test/collect/browser-batch?fixed=1');
    assert.ok(!requests[1].url.includes('private-grant'));
    assert.ok(!requests[1].url.includes('consent_token'));
    assert.deepEqual(requests[1].body.events.map(event => event.event_name), ['custom.second', 'custom.third']);
    assert.equal(requests[1].body.events[0].consent_token, 'private-grant');
    releaseFirst();
    await firstFlush;
});

test('urgent flush splits large remaining queues into bounded keepalive batches', async () => {
    let sequence = 0;
    const requests = [];
    const transport = create({
        writeKey: 'property', consentRevision: 'revision', endpoint: 'https://example.test/collect/browser-batch', now: () => 1000,
        schedule: () => 1, cancel: () => {}, identifier: () => 'id-' + ++sequence,
        consentToken: () => 'private-grant',
        fetch: async (_url, init) => {
            const data = JSON.parse(init.body);
            requests.push({ init, body: data });
            return { ok: true, status: 200, json: async () => ({ receipts: data.events.map((_, index) => ({ index, status: 'processed' })) }) };
        },
    });
    for (let index = 0; index < 12; index++) {
        assert.equal(transport.enqueue({ event_name: 'custom.large', payload: 'x'.repeat(9000) }), true);
    }
    await transport.flush(true);
    assert.ok(requests.length >= 2);
    let total = 0;
    for (const request of requests) {
        assert.equal(request.init.keepalive, true);
        assert.equal(request.init.redirect, 'error');
        assert.ok(Buffer.byteLength(JSON.stringify(request.body)) <= 60000);
        total += request.body.events.length;
    }
    assert.equal(total, 12);
});

test('engagement observes only the expected mutations, clears detached forms and stops media progress at completion', () => {
    class FakeMutationObserver {
        constructor(callback) { this.callback = callback; this.options = null; FakeMutationObserver.instances.push(this); }
        observe(_target, options) { this.options = options; }
        disconnect() {}
        trigger(records) { this.callback(records); }
        static instances = [];
    }
    class FakeIntersectionObserver {
        constructor(callback) { this.callback = callback; this.observed = new Set(); }
        observe(element) { this.observed.add(element); }
        unobserve(element) { this.observed.delete(element); }
        disconnect() { this.observed.clear(); }
    }
    FakeMutationObserver.instances = [];
    const documentEmitter = createEmitter();
    const document = {
        documentElement: { nodeType: 1 },
        ...documentEmitter,
        querySelectorAll: () => [],
    };
    const previous = {
        document: globalThis.document,
        MutationObserver: globalThis.MutationObserver,
        IntersectionObserver: globalThis.IntersectionObserver,
        HTMLFormElement: globalThis.HTMLFormElement,
        HTMLMediaElement: globalThis.HTMLMediaElement,
        location: globalThis.location,
        performance: globalThis.performance,
        setTimeout: globalThis.setTimeout,
        clearTimeout: globalThis.clearTimeout,
    };
    globalThis.document = document;
    globalThis.MutationObserver = FakeMutationObserver;
    globalThis.IntersectionObserver = FakeIntersectionObserver;
    globalThis.HTMLFormElement = FakeForm;
    globalThis.HTMLMediaElement = FakeMedia;
    globalThis.location = { href: 'https://example.test/', pathname: '/' };
    globalThis.performance = { now: () => 1 };
    globalThis.setTimeout = (fn, delay = 0) => ({ fn, delay });
    globalThis.clearTimeout = () => {};
    try {
        const events = [];
        const engagement = createSignalsEngagement({
            enabled: () => true,
            context: () => ({}),
            emit: (name, properties, context) => events.push({ name, properties, context }),
        });
        const mutations = FakeMutationObserver.instances.at(-1);
        assert.deepEqual(mutations.options.attributeFilter, ['data-signal-impression', 'data-signal-private', 'aria-expanded', 'hidden']);
        const form = new FakeForm({ 'data-signal-form': 'signup' });
        const name = new FakeElement('input');
        name.form = form;
        documentEmitter.emit('focusin', { target: name });
        assert.ok(events.some(event => event.name === 'custom.engagement.form_start'));
        form.isConnected = false;
        mutations.trigger([{ type: 'childList', addedNodes: [], removedNodes: [form] }]);
        engagement.abandon();
        assert.ok(!events.some(event => event.name === 'custom.engagement.form_abandon'));
        const media = new FakeMedia();
        media.duration = 100;
        media.currentTime = 100;
        media.attrs['data-signal-media'] = 'video';
        documentEmitter.emit('timeupdate', { target: media });
        assert.equal(events.filter(event => event.name === 'custom.engagement.media_progress').length, 4);
        media.markerCalls = 0;
        const originalGetAttribute = media.getAttribute.bind(media);
        media.getAttribute = function (name) {
            if (name === 'data-signal-media') this.markerCalls++;
            return originalGetAttribute(name);
        };
        documentEmitter.emit('timeupdate', { target: media });
        assert.equal(media.markerCalls, 0);
        assert.equal(events.filter(event => event.name === 'custom.engagement.media_progress').length, 4);
    } finally {
        for (const [name, value] of Object.entries(previous)) {
            if (value === undefined) delete globalThis[name];
            else globalThis[name] = value;
        }
    }
});

test('engagement starts forms only for enabled real form fields', () => {
    const documentEmitter = createEmitter();
    const document = {
        documentElement: { nodeType: 1 },
        ...documentEmitter,
        querySelectorAll: () => [],
    };
    const previous = {
        document: globalThis.document,
        HTMLFormElement: globalThis.HTMLFormElement,
        location: globalThis.location,
        performance: globalThis.performance,
    };
    globalThis.document = document;
    globalThis.HTMLFormElement = FakeForm;
    globalThis.location = { href: 'https://example.test/', pathname: '/' };
    globalThis.performance = { now: () => 1 };
    try {
        const events = [];
        const engagement = createSignalsEngagement({
            enabled: () => true,
            context: () => ({}),
            emit: (name, properties) => events.push({ name, properties }),
            impressions: false,
            forms: true,
            media: false,
            friction: false,
            outboundAndDownloads: false,
        });
        const makeField = (tag, attrs = {}, options = {}) => {
            const element = new FakeElement(tag);
            element.attrs = { ...attrs };
            if (options.disabled === true) element.disabled = true;
            if (Object.prototype.hasOwnProperty.call(options, 'form')) element.form = options.form;
            if (options.matchesDisabled) element.matches = selector => selector === ':disabled';
            const closestForm = Object.prototype.hasOwnProperty.call(options, 'ancestorForm')
                ? options.ancestorForm
                : (Object.prototype.hasOwnProperty.call(options, 'form') ? options.form : null);
            element.closest = selector => {
                if (options.privateSelector && selector.includes(options.privateSelector)) return element;
                if (options.ancestorAriaDisabled && selector.includes('[aria-disabled="true"]')) return options.ancestorAriaDisabled;
                if (options.select && selector === 'select') return options.select;
                if (closestForm && selector.includes('form[data-signal-form]')) return closestForm;
                return null;
            };
            return element;
        };
        const focus = target => documentEmitter.emit('focusin', { target });
        const starts = () => events.filter(event => event.name === 'custom.engagement.form_start').length;

        const nonFieldForm = new FakeForm({ 'data-signal-form': 'non-fields' });
        const nonFields = [
            makeField('p', { role: 'status', tabindex: '-1' }, { ancestorForm: nonFieldForm }),
            makeField('div', { role: 'alert', tabindex: '-1' }, { ancestorForm: nonFieldForm }),
            new FakeForm({ 'data-signal-form': 'self-form', tabindex: '-1' }),
            makeField('a', { href: '/privacy' }, { ancestorForm: nonFieldForm }),
            makeField('button', { type: 'button' }, { form: nonFieldForm }),
            makeField('button', { type: 'submit' }, { form: nonFieldForm }),
            makeField('div', { role: 'button' }, { ancestorForm: nonFieldForm }),
            makeField('input', { type: 'submit' }, { form: nonFieldForm }),
            makeField('input', { type: 'button' }, { form: nonFieldForm }),
            makeField('input', { type: 'reset' }, { form: nonFieldForm }),
            makeField('input', { type: 'image' }, { form: nonFieldForm }),
            makeField('input', { type: 'hidden' }, { form: nonFieldForm }),
            makeField('input', { type: 'SUBMIT' }, { form: nonFieldForm }),
            makeField('input', { disabled: '' }, { form: nonFieldForm }),
            makeField('input', {}, { form: nonFieldForm, disabled: true }),
            makeField('input', {}, { form: nonFieldForm, matchesDisabled: true }),
            makeField('input', { 'aria-disabled': 'true' }, { form: nonFieldForm }),
            makeField('input', {}, { form: nonFieldForm, ancestorAriaDisabled: new FakeElement('div') }),
            makeField('button', { type: 'button', role: 'switch', 'aria-disabled': 'true' }, { form: nonFieldForm }),
            makeField('input', {}, { form: nonFieldForm, privateSelector: 'data-signal-private' }),
            makeField('div', { contenteditable: 'true', role: 'textbox' }, { ancestorForm: nonFieldForm, privateSelector: 'contenteditable' }),
            makeField('input', { type: 'password' }, { form: nonFieldForm, privateSelector: 'input[type="password"]' }),
        ];
        nonFields.forEach(focus);
        assert.equal(starts(), 0);
        assert.equal(events.length, 0);

        const allowed = [
            ['input', {}],
            ['input', { type: 'email' }],
            ['input', { type: 'checkbox' }],
            ['input', { type: 'radio' }],
            ['input', { type: 'TEXT' }],
            ['select', {}],
            ['textarea', {}],
            ['button', { type: 'button', role: 'combobox' }],
            ['button', { type: 'button', role: 'switch' }],
            ['div', { role: 'textbox', tabindex: '0' }],
            ['div', { role: 'radio', tabindex: '-1' }],
            ['div', { role: 'custom-field textbox' }],
        ];
        allowed.forEach(([tag, attrs], index) => {
            const form = new FakeForm({ 'data-signal-form': 'allowed-' + index });
            const formAssociated = tag === 'input' || tag === 'select' || tag === 'textarea' || tag === 'button';
            focus(makeField(tag, attrs, formAssociated ? { form } : { ancestorForm: form }));
            assert.equal(starts(), index + 1, tag + ' ' + JSON.stringify(attrs));
        });

        const optionSelect = makeField('select', {}, { form: new FakeForm({ 'data-signal-form': 'option-form' }) });
        focus(makeField('option', {}, { select: optionSelect }));
        assert.equal(starts(), allowed.length + 1);

        const disabledSelect = makeField('select', { disabled: '' }, { form: new FakeForm({ 'data-signal-form': 'disabled-option-form' }) });
        focus(makeField('option', {}, { select: disabledSelect }));
        assert.equal(starts(), allowed.length + 1);

        const sharedForm = new FakeForm({ 'data-signal-form': 'shared' });
        focus(makeField('input', {}, { form: sharedForm }));
        focus(makeField('input', {}, { form: sharedForm }));
        assert.equal(starts(), allowed.length + 2);

        engagement.abandon();
        events.length = 0;

        const lifecycleForm = new FakeForm({ 'data-signal-form': 'lifecycle' });
        const lifecycleField = makeField('input', {}, { form: lifecycleForm });
        focus(lifecycleField);
        documentEmitter.emit('submit', { target: lifecycleForm });
        engagement.formCompleted('lifecycle');
        assert.equal(starts(), 1);
        assert.equal(events.filter(event => event.name === 'custom.engagement.form_submit').length, 1);
        assert.equal(events.filter(event => event.name === 'custom.engagement.form_complete').length, 1);
        focus(makeField('p', { role: 'status', tabindex: '-1' }, { ancestorForm: lifecycleForm }));
        assert.equal(starts(), 1);
        engagement.abandon();
        assert.equal(events.filter(event => event.name === 'custom.engagement.form_abandon').length, 0);
        focus(lifecycleField);
        assert.equal(starts(), 2);
        engagement.abandon();

        events.length = 0;
        const quickForm = new FakeForm({ 'data-signal-form': 'quick' });
        documentEmitter.emit('submit', { target: quickForm });
        assert.deepEqual(events.map(event => event.name), ['custom.engagement.form_start', 'custom.engagement.form_submit']);
        engagement.abandon();
        assert.equal(events.filter(event => event.name === 'custom.engagement.form_abandon').length, 0);

        events.length = 0;
        const trackedForm = new FakeForm({ 'data-signal-form': 'tracked-external' });
        const untrackedForm = new FakeForm();
        focus(makeField('input', {}, { form: trackedForm }));
        assert.equal(starts(), 1);
        focus(makeField('input', { form: 'other' }, { form: untrackedForm, ancestorForm: trackedForm }));
        focus(makeField('input', { form: 'missing' }, { form: null, ancestorForm: trackedForm }));
        assert.equal(starts(), 1);
    } finally {
        for (const [name, value] of Object.entries(previous)) {
            if (value === undefined) delete globalThis[name];
            else globalThis[name] = value;
        }
    }
});

test('tracker consolidates click and scroll listeners, applies bfcache, Livewire, heartbeat and consent lifecycle', async () => {
    assert.equal((tracker.match(/document\.addEventListener\('click'/g) || []).length, 1);
    assert.equal((tracker.match(/window\.addEventListener\('scroll'/g) || []).length, 1);
    assert.equal((tracker.match(/new RegExp\(/g) || []).length, 1);
    assert.equal((tracker.match(/transport\.flush\(true\)/g) || []).length, 2);
    assert.ok(tracker.includes("document.addEventListener('livewire:navigated'"));
    assert.ok(tracker.includes("window.addEventListener('pageshow'"));
    assert.ok(tracker.includes("window.addEventListener('signals:consent-granted'"));
    assert.ok(engagementSource.includes("attributeFilter: ['data-signal-impression', 'data-signal-private', 'aria-expanded', 'hidden']"));
    const environment = createTrackerEnvironment();
    try {
        assert.equal(environment.documentEmitter.count('click', 'dispatchClick'), 1);
        assert.equal(environment.windowEmitter.count('scroll', 'onScroll'), 1);
        assert.equal(environment.intervals.size, 1);
        assert.equal(environment.sandbox.window.Signals.track('custom.before'), true);
        environment.runTimeouts(5000);
        await environment.flushMicrotasks();
        assert.ok(environment.requests.some(request => request.body.events.some(event => event.event_name === 'page_view' && event.path === '/')));
        environment.window.scrollY = 100;
        environment.heatmapPage.bounds = { top: -150, height: 1000 };
        environment.windowEmitter.emit('scroll');
        environment.runRafs();
        const queriesAfterFirstScroll = environment.getHeatmapQueries();
        assert.equal(queriesAfterFirstScroll, 1);
        environment.window.scrollY = 200;
        environment.heatmapPage.bounds = { top: -200, height: 1000 };
        environment.windowEmitter.emit('scroll');
        environment.runRafs();
        assert.equal(environment.getHeatmapQueries(), 1);
        assert.equal(environment.windowEmitter.count('scroll', 'onScroll'), 1);
        environment.location.pathname = '/products/1';
        environment.documentEmitter.emit('livewire:navigated', {});
        environment.runTimeouts(0);
        assert.equal(environment.windowEmitter.count('scroll', 'onScroll'), 1);
        environment.location.pathname = '/bfcache';
        environment.windowEmitter.emit('pageshow', { persisted: true });
        environment.runTimeouts(5000);
        await environment.flushMicrotasks();
        assert.ok(environment.requests.some(request => request.body.events.some(event => event.event_name === 'page_view' && event.path === '/bfcache')));
        const heartbeatId = [...environment.intervals.keys()][0];
        environment.windowEmitter.emit('signals:consent-withdrawn', {});
        assert.equal(environment.intervals.size, 0);
        assert.ok(environment.clearedIntervals.includes(heartbeatId));
        assert.equal(environment.sandbox.window.Signals.track('custom.withdrawn'), false);
        environment.windowEmitter.emit('signals:consent-granted', { detail: { consentRevision: 'revision-2' } });
        assert.equal(environment.intervals.size, 0);
        environment.windowEmitter.emit('signals:consent-granted', { detail: { consentRevision: 'revision-2', purposes: ['analytics', 'marketing', 'experience_recording', 'identity_linkage'], anonymousId: 'anonymous-2', sessionId: 'session-2', sessionStartedAt: '2026-01-01T00:00:00.000Z', externalId: 'external-2', enableMarketing: true } });
        assert.equal(environment.intervals.size, 1);
        assert.equal(environment.documentEmitter.count('click', 'dispatchClick'), 1);
        assert.equal(environment.windowEmitter.count('scroll', 'onScroll'), 1);
        assert.equal(environment.sandbox.window.Signals.track('custom.regranted'), true);
        environment.windowEmitter.emit('signals:consent-granted', { detail: { consentRevision: 'revision-3', purposes: ['analytics'], anonymousId: 'anonymous-3', sessionId: 'session-3', sessionStartedAt: '2026-01-01T00:00:00.000Z' } });
        assert.equal(environment.intervals.size, 1);
        assert.equal(environment.documentEmitter.count('click', 'dispatchClick'), 1);
    } finally {
        for (const callback of [...environment.timeouts.values()]) { void callback; }
    }
});

test('tracker emits one canonical scroll stream alongside visual heatmap reach events', async () => {
    const attributed = createTrackerEnvironment();
    attributed.window.scrollY = 200;
    attributed.windowEmitter.emit('scroll');
    attributed.runRafs();
    const attributedEvents = await flushedTrackerEvents(attributed);
    const attributedScroll = attributedEvents.filter(event => event.event_name === 'custom.engagement.scroll');

    assert.deepEqual(attributedScroll.map(event => event.properties), [
        { depth_percent: 25 },
        { depth_percent: 50 },
        { depth_percent: 75 },
        { depth_percent: 100 },
    ]);
    assert.equal(attributedEvents.filter(event => event.event_name === 'custom.engagement.heatmap_scroll').length, 0);
    assert.equal(attributedEvents.filter(event => event.event_name === 'custom.engagement.heatmap_click').length, 0);
    const attributedReach = attributedEvents.find(event => event.event_name === 'custom.engagement.heatmap.reach');
    assert.ok(attributedReach);
    assert.equal(attributedReach.anonymous_id, 'anonymous-1');
    assert.equal(attributedReach.session_identifier, 'session-1');
    assert.equal(attributedReach.properties.page_version, 'home-v1');
    assert.equal(attributed.getHeatmapQueries(), 1);
    assert.equal(attributed.windowEmitter.count('scroll', 'onScroll'), 1);

    const analyticsOnly = createTrackerEnvironment({ heatmaps: false, heatmapsAvailable: false });
    analyticsOnly.window.scrollY = 200;
    analyticsOnly.windowEmitter.emit('scroll');
    analyticsOnly.runRafs();
    const analyticsOnlyEvents = await flushedTrackerEvents(analyticsOnly);
    const analyticsOnlyScroll = analyticsOnlyEvents.filter(event => event.event_name === 'custom.engagement.scroll');
    assert.deepEqual(analyticsOnlyScroll.map(event => event.properties.depth_percent), [25, 50, 75, 100]);
    analyticsOnly.heatmapPage.contains = () => true;
    analyticsOnly.documentEmitter.emit('click', { target: new FakeElement('div'), isTrusted: true, button: 0, clientX: 10, clientY: 10 });
    const analyticsOnlyAfterClick = await flushedTrackerEvents(analyticsOnly);
    assert.equal(analyticsOnlyAfterClick.filter(event => event.event_name === 'custom.engagement.heatmap_click' || event.event_name === 'custom.engagement.heatmap.point').length, 0);
    assert.equal(analyticsOnlyEvents.filter(event => event.event_name === 'custom.engagement.heatmap.reach').length, 0);

    const noPage = createTrackerEnvironment({ heatmapPage: false });
    noPage.window.scrollY = 100;
    noPage.windowEmitter.emit('scroll');
    noPage.runRafs();
    noPage.window.scrollY = 150;
    noPage.windowEmitter.emit('scroll');
    noPage.runRafs();
    assert.equal(noPage.getHeatmapQueries(), 1);

    for (const fallbackConfig of [
        { heatmapPage: false },
        { heatmapPrivate: true },
        { heatmapBounds: { top: 0, height: 500 } },
    ]) {
        const fallback = createTrackerEnvironment(fallbackConfig);
        fallback.window.scrollY = 200;
        fallback.windowEmitter.emit('scroll');
        fallback.runRafs();
        const fallbackEvents = await flushedTrackerEvents(fallback);
        const fallbackScroll = fallbackEvents.filter(event => event.event_name === 'custom.engagement.scroll');

        assert.deepEqual(fallbackScroll.map(event => event.properties), [
            { depth_percent: 25 },
            { depth_percent: 50 },
            { depth_percent: 75 },
            { depth_percent: 100 },
        ]);
        assert.equal(fallbackEvents.filter(event => event.event_name === 'custom.engagement.heatmap_scroll').length, 0);
    }
});

test('tracker suppresses visual heatmaps when GPC policy suppresses experience_recording', async () => {
    const suppressed = createTrackerEnvironment({
        gpc: true,
        dataset: {
            gpcMode: 'override_all',
            gpcSuppressedPurposes: JSON.stringify(['experience_recording']),
        },
    });
    suppressed.window.scrollY = 200;
    suppressed.windowEmitter.emit('scroll');
    suppressed.runRafs();
    const suppressedEvents = await flushedTrackerEvents(suppressed);
    assert.ok(suppressedEvents.some(event => event.event_name === 'page_view'));
    assert.equal(suppressedEvents.filter(event => event.event_name.startsWith('custom.engagement.heatmap.')).length, 0);

    const granted = createTrackerEnvironment({
        gpc: true,
        dataset: {
            gpcMode: 'suppress_implicit',
            gpcSuppressedPurposes: JSON.stringify(['experience_recording']),
        },
    });
    granted.window.scrollY = 200;
    granted.windowEmitter.emit('scroll');
    granted.runRafs();
    const grantedEvents = await flushedTrackerEvents(granted);
    assert.ok(grantedEvents.some(event => event.event_name === 'custom.engagement.heatmap.reach'));
});

test('tracker preserves exempt heatmaps across unrelated consent updates and activates required heatmaps after a grant', async () => {
    const exemptHeatmaps = createTrackerEnvironment({ heatmapBaseline: true });
    exemptHeatmaps.windowEmitter.emit('signals:consent-granted', {
        detail: {
            consentRevision: 'revision-2',
            purposes: ['analytics', 'marketing'],
            anonymousId: 'anonymous-1',
            sessionId: 'session-1',
            sessionStartedAt: '2026-01-01T00:00:00.000Z',
        },
    });
    exemptHeatmaps.window.scrollY = 200;
    exemptHeatmaps.windowEmitter.emit('scroll');
    exemptHeatmaps.runRafs();
    const exemptEvents = await flushedTrackerEvents(exemptHeatmaps);
    assert.ok(exemptEvents.some(event => event.event_name === 'custom.engagement.heatmap.reach'));

    const requiredHeatmaps = createTrackerEnvironment({
        analyticsBaseline: true,
        heatmapBaseline: false,
        dataset: {
            enableHeatmaps: 'false',
            grantedPurposes: JSON.stringify(['analytics']),
        },
    });
    requiredHeatmaps.windowEmitter.emit('signals:consent-granted', {
        detail: {
            consentRevision: 'revision-2',
            purposes: ['analytics', 'experience_recording'],
            anonymousId: 'anonymous-1',
            sessionId: 'session-1',
            sessionStartedAt: '2026-01-01T00:00:00.000Z',
        },
    });
    requiredHeatmaps.window.scrollY = 200;
    requiredHeatmaps.windowEmitter.emit('scroll');
    requiredHeatmaps.runRafs();
    const requiredEvents = await flushedTrackerEvents(requiredHeatmaps);
    assert.ok(requiredEvents.some(event => event.event_name === 'custom.engagement.heatmap.reach'));
    assert.equal(requiredEvents.find(event => event.event_name === 'custom.engagement.heatmap.reach').anonymous_id, 'anonymous-1');
    assert.equal(requiredEvents.find(event => event.event_name === 'custom.engagement.heatmap.reach').session_identifier, 'session-1');
});

test('tracker suppresses duplicate outbound events while preserving downloads and ordinary external links', async () => {
    async function namesFor(anchor, config = {}) {
        const environment = createTrackerEnvironment(config);
        environment.documentEmitter.emit('click', { target: anchor, isTrusted: true, button: 0 });
        const events = await flushedTrackerEvents(environment);
        return events.map(event => event.event_name);
    }

    assert.ok((await namesFor(outboundAnchor())).includes('custom.engagement.outbound'));
    assert.equal((await namesFor(outboundAnchor(), {})).filter(name => name === 'custom.engagement.outbound').length, 1);
    assert.ok(!(await namesFor(outboundAnchor({ ignore: 'self' }))).includes('custom.engagement.outbound'));
    assert.ok(!(await namesFor(outboundAnchor({ ignore: 'ancestor' }))).includes('custom.engagement.outbound'));

    const signalsOwned = await namesFor(outboundAnchor({ signalEvent: 'custom.host.click' }));
    assert.ok(signalsOwned.includes('custom.host.click'));
    assert.ok(!signalsOwned.includes('custom.engagement.outbound'));

    const inlineDisabled = await namesFor(outboundAnchor({ signalEvent: 'custom.host.click' }), { inlineTracking: false });
    assert.ok(inlineDisabled.includes('custom.engagement.outbound'));

    const disabledOwned = await namesFor(outboundAnchor({ signalEvent: 'custom.host.click', disabled: true }));
    assert.ok(disabledOwned.includes('custom.engagement.outbound'));
    assert.ok(!disabledOwned.includes('custom.host.click'));

    const ruleOwned = await namesFor(outboundAnchor({ ruleSelector: 'a.product' }), {
        rules: [{
            id: 'rule-product-link',
            slug: 'product-link',
            name: 'Product link',
            trigger_type: 'click',
            selector: 'a.product',
            event_name: 'custom.product.click',
            event_category: 'engagement',
            page_pattern: null,
        }],
    });
    assert.ok(ruleOwned.includes('custom.product.click'));
    assert.ok(!ruleOwned.includes('custom.engagement.outbound'));

    const nonMatchingRule = await namesFor(outboundAnchor({ ruleSelector: 'a.product' }), {
        rules: [{
            id: 'rule-product-link-page',
            slug: 'product-link-page',
            name: 'Product link page',
            trigger_type: 'click',
            selector: 'a.product',
            event_name: 'custom.product.click',
            event_category: 'engagement',
            page_pattern: '/products/*',
        }],
    });
    assert.ok(nonMatchingRule.includes('custom.engagement.outbound'));
    assert.ok(!nonMatchingRule.includes('custom.product.click'));

    const download = await namesFor(outboundAnchor({ href: 'https://external.test/report.pdf', ignore: 'self' }));
    assert.ok(download.includes('custom.engagement.download'));
    assert.ok(!download.includes('custom.engagement.outbound'));
});

test('tracker skips selector matching when the precompiled page pattern does not match', () => {
    const environment = createTrackerEnvironment({ pagePattern: '/products/*' });
    const central = [...environment.documentEmitter.listeners.get('click')].find(listener => listener.name === 'dispatchClick');
    let closestCalls = 0;
    const target = {
        closest() { closestCalls++; return null; },
    };
    central({ target });
    assert.equal(closestCalls, 0);
    environment.location.pathname = '/products/42';
    central({ target });
    assert.equal(closestCalls, 1);
});

test('transport honors configured flushIntervalMs and maxBatchSize while keeping 60KB keepalive cap', async () => {
    const scheduledDelays = [];
    const sent = [];
    const t = create({
        writeKey: 'wk',
        endpoint: 'https://example.test/collect',
        flushIntervalMs: 5000,
        maxBatchSize: 50,
        now: () => 1000,
        schedule(fn, delay) {
            scheduledDelays.push(delay);
            return scheduledDelays.length;
        },
        cancel() {},
        identifier: (() => { let i = 0; return () => 'id-' + (++i); })(),
        fetch: async (_url, init) => {
            const parsed = JSON.parse(init.body);
            sent.push(parsed.events.length);
            assert.ok(Buffer.byteLength(init.body, 'utf8') <= 60000);
            return { ok: true, status: 200, json: async () => ({ receipts: parsed.events.map((_, index) => ({ index, status: 'processed' })) }) };
        },
    });
    for (let i = 0; i < 60; i++) {
        assert.equal(t.enqueue({ event_name: 'custom.click', properties: { pad: 'x'.repeat(2000) } }), true);
    }
    assert.equal(scheduledDelays[0], 5000);
    await t.flush();
    assert.ok(sent[0] > 20 && sent[0] < 50);
});

test('tracker supports heartbeat disable, raised maxActiveDurationMs, scroll toggle, and deterministic session sampling', async () => {
    const disabledHb = createTrackerEnvironment({
        dataset: { engagementHeartbeatIntervalMs: '0', engagementScroll: 'false' },
        heatmaps: false,
    });
    assert.equal(disabledHb.intervals.size, 0);
    assert.equal(disabledHb.windowEmitter.count('scroll', 'onScroll'), 0);

    let clock = 1000;
    const customHb = createTrackerEnvironment({
        now: () => clock,
        dataset: { engagementHeartbeatIntervalMs: '120000' },
        heatmaps: false,
    });
    assert.equal(customHb.intervals.size, 1);
    const interval = [...customHb.intervals.values()][0];
    assert.equal(interval.delay, 120000);
    clock = 150000;
    interval.fn();
    customHb.runTimeouts(5000);
    await customHb.flushMicrotasks();
    const activeEvent = customHb.requests
        .flatMap(r => r.body.events)
        .find(e => e.event_name === 'custom.engagement.active');
    assert.ok(activeEvent);
    assert.equal(activeEvent.active_duration_milliseconds, 120000);

    const dropped = createTrackerEnvironment({
        dataset: {
            samplingRates: JSON.stringify({ 'custom.engagement.heatmap.point': 0, 'custom.performance.metric': 0, 'custom.engagement.media_progress': 0 }),
        },
    });
    assert.equal(dropped.sandbox.window.Signals.track('custom.engagement.heatmap.point', {}), false);
    assert.equal(dropped.sandbox.window.Signals.track('custom.performance.metric', {}), false);
    assert.equal(dropped.sandbox.window.Signals.track('custom.engagement.media_progress', {}), false);
    assert.equal(dropped.sandbox.window.Signals.track('custom.keep_me', {}), true);
    assert.equal(dropped.sandbox.window.Signals.track('page_view', {}), true);

    const sampleA1 = createTrackerEnvironment({
        sessionId: 'stable-session-abc',
        dataset: { samplingRates: JSON.stringify({ 'custom.sample': 0.5 }) },
    });
    const sampleA2 = createTrackerEnvironment({
        sessionId: 'stable-session-abc',
        dataset: { samplingRates: JSON.stringify({ 'custom.sample': 0.5 }) },
    });
    assert.equal(
        sampleA1.sandbox.window.Signals.track('custom.sample.event', {}),
        sampleA2.sandbox.window.Signals.track('custom.sample.event', {}),
    );
});

test('transport sampling matches exact event names and dot namespaces only', () => {
    let sequence = 0;
    const transport = create({
        writeKey: 'property', consentRevision: 'revision', endpoint: '/batch', now: () => 1000,
        schedule: () => 1, cancel: () => {}, identifier: () => 'id-' + ++sequence,
        samplingRates: [['page', 0], ['custom.form', 0], ['scroll', 0], ['custom.engagement', 0]],
        samplingIdentity: () => 'visitor-1',
        fetch: async () => ({ ok: true, json: async () => ({ receipts: [] }) }),
    });

    assert.equal(transport.enqueue({ event_name: 'page_view' }), true);
    assert.equal(transport.enqueue({ event_name: 'custom.format' }), true);
    assert.equal(transport.enqueue({ event_name: 'checkout.scroll_cta_clicked' }), true);
    assert.equal(transport.enqueue({ event_name: 'custom.engagement.scroll' }), false);
    assert.equal(transport.enqueue({ event_name: 'custom.engagement.heatmap.point' }), false);
    assert.equal(transport.enqueue({ event_name: 'custom.engagement' }), false);
});

test('engagement observes mutations for dead_click detection when impressions and forms are disabled but friction is on', () => {
    class FakeMutationObserver {
        constructor(callback) { this.callback = callback; FakeMutationObserver.instances.push(this); }
        observe() {}
        disconnect() {}
        trigger(records) { this.callback(records); }
        static instances = [];
    }
    FakeMutationObserver.instances = [];
    const documentEmitter = createEmitter();
    const document = {
        documentElement: { nodeType: 1 },
        ...documentEmitter,
        querySelectorAll: () => [],
    };
    const previous = {
        document: globalThis.document,
        MutationObserver: globalThis.MutationObserver,
        HTMLFormElement: globalThis.HTMLFormElement,
        HTMLMediaElement: globalThis.HTMLMediaElement,
        location: globalThis.location,
        performance: globalThis.performance,
        setTimeout: globalThis.setTimeout,
        clearTimeout: globalThis.clearTimeout,
    };
    const timers = [];
    globalThis.document = document;
    globalThis.MutationObserver = FakeMutationObserver;
    globalThis.HTMLFormElement = FakeForm;
    globalThis.HTMLMediaElement = FakeMedia;
    globalThis.location = { href: 'https://example.test/', pathname: '/' };
    globalThis.performance = { now: () => 1 };
    globalThis.setTimeout = (fn, delay = 0) => { const entry = { fn, delay }; timers.push(entry); return entry; };
    globalThis.clearTimeout = () => {};
    try {
        const events = [];
        createSignalsEngagement({
            enabled: () => true,
            context: () => ({}),
            emit: (name, properties, context) => events.push({ name, properties, context }),
            impressions: false,
            forms: false,
            friction: true,
            media: false,
            outboundAndDownloads: false,
        });

        assert.equal(FakeMutationObserver.instances.length, 1);

        const element = new FakeElement();
        element.attrs['data-signal-friction'] = 'cta-1';
        element.closest = function (selector) {
            return selector.includes('data-signal-friction') ? this : null;
        };

        const click = target => documentEmitter.emit('click', { target, isTrusted: true, button: 0 });
        const fireTimers = () => { for (const entry of timers.splice(0)) entry.fn(); };

        click(element);
        fireTimers();
        assert.equal(events.filter(event => event.name === 'custom.engagement.dead_click').length, 1);

        const mutatedElement = new FakeElement();
        mutatedElement.attrs['data-signal-friction'] = 'cta-2';
        mutatedElement.closest = element.closest;
        click(mutatedElement);
        FakeMutationObserver.instances[0].trigger([{ type: 'childList', addedNodes: [new FakeElement()], removedNodes: [] }]);
        fireTimers();

        assert.equal(events.filter(event => event.name === 'custom.engagement.dead_click').length, 1);
    } finally {
        for (const [name, value] of Object.entries(previous)) {
            if (value === undefined) delete globalThis[name];
            else globalThis[name] = value;
        }
    }
});
