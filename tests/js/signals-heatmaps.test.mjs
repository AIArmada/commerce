import assert from 'node:assert/strict';
import test from 'node:test';
import { createSignalsHeatmaps } from '../../packages/signals/resources/js/heatmaps.js';

const EXCLUDED = 'form,input,textarea,select,option,[contenteditable],[data-signal-private],[data-signal-block],iframe,canvas,video,audio,dialog';

class FakeElement {
    constructor(tag = 'div') {
        this.tagName = tag.toUpperCase();
        this.attrs = {};
        this.isConnected = true;
        this.rect = { left: 0, top: 0, width: 100, height: 50 };
        this.closestResults = new Map();
        this.containsSet = new Set([this]);
    }

    getAttribute(name) {
        return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null;
    }

    setAttribute(name, value) {
        this.attrs[name] = String(value);
    }

    closest(selector) {
        return this.closestResults.has(selector) ? this.closestResults.get(selector) : null;
    }

    getBoundingClientRect() {
        return { ...this.rect };
    }

    contains(other) {
        return this.containsSet.has(other) || other === this;
    }
}

function sampleBucket(key) {
    let hash = 2166136261;
    const value = `custom.engagement.heatmap:${key}`;
    for (let index = 0; index < value.length; index++) {
        hash ^= value.charCodeAt(index);
        hash = Math.imul(hash, 16777619);
    }
    return (hash >>> 0) % 100;
}

function createEnvironment(options = {}) {
    const listeners = new Map();
    const observerInstances = [];
    let now = 0;
    let timeoutId = 0;
    const timeouts = new Map();
    const rafs = [];
    let randomCounter = 0;

    const document = {
        visibilityState: 'visible',
        documentElement: new FakeElement('html'),
        body: null,
        addEventListener(type, listener) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(listener);
        },
        removeEventListener(type, listener) {
            const entries = listeners.get(type) || [];
            const index = entries.indexOf(listener);
            if (index !== -1) entries.splice(index, 1);
        },
        emit(type, event = {}) {
            for (const listener of [...(listeners.get(type) || [])]) listener(event);
        },
        count(type) {
            return (listeners.get(type) || []).length;
        },
        querySelector(selector) {
            return selector === '[data-signals-heatmap-version]' ? env.pageRoot : null;
        },
        querySelectorAll() { return []; },
    };

    const window = {
        innerWidth: options.width ?? 1200,
        innerHeight: options.height ?? 800,
        scrollX: 0,
        scrollY: 0,
        doNotTrack: undefined,
        location: {
            origin: 'https://storefront.example',
            pathname: options.path ?? '/',
            search: '',
            href: `https://storefront.example${options.path ?? '/'}`,
        },
        crypto: {
            getRandomValues(bytes) {
                randomCounter++;
                for (let index = 0; index < bytes.length; index++) {
                    bytes[index] = (randomCounter * 53 + index * 17) & 0xff;
                }
                return bytes;
            },
        },
        requestAnimationFrame(callback) {
            rafs.push(callback);
            return rafs.length;
        },
        cancelAnimationFrame() {},
        setTimeout(callback, delay = 0) {
            const id = ++timeoutId;
            timeouts.set(id, { due: now + Math.max(0, delay), callback });
            return id;
        },
        clearTimeout(id) {
            timeouts.delete(id);
        },
        scrollTo(x, y) {
            window.scrollX = x;
            window.scrollY = y;
        },
    };
    document.documentElement.scrollWidth = options.documentWidth ?? 1200;
    document.documentElement.scrollHeight = options.documentHeight ?? 3000;

    const pageRoot = new FakeElement('main');
    pageRoot.attrs['data-signals-heatmap-version'] = options.pageVersion ?? 'home-v1';

    class FakeMutationObserver {
        constructor(callback) {
            this.callback = callback;
            this.disconnected = false;
            observerInstances.push(this);
        }
        observe() {}
        disconnect() { this.disconnected = true; }
        trigger() {
            if (!this.disconnected) this.callback([], this);
        }
    }

    const env = {
        document,
        window,
        pageRoot,
        rafs,
        observerInstances,
        get now() { return now; },
        advance(milliseconds) { now += milliseconds; },
        runTimers(advance = 0) {
            const target = now + advance;
            while (true) {
                let earliestId = null;
                let earliest = null;
                for (const [id, timer] of timeouts) {
                    if (timer.due <= target && (earliest === null || timer.due < earliest.due)) {
                        earliestId = id;
                        earliest = timer;
                    }
                }
                if (earliestId === null || earliest === null) break;
                timeouts.delete(earliestId);
                now = Math.max(now, earliest.due);
                earliest.callback();
            }
            now = target;
        },
        runRafs() {
            let guard = 0;
            while (rafs.length > 0 && guard < 20) {
                const callback = rafs.shift();
                callback(now);
                guard++;
            }
        },
        setPath(path, version = 'home-v1') {
            window.location.pathname = path;
            window.location.href = `${window.location.origin}${path}`;
            pageRoot.attrs['data-signals-heatmap-version'] = version;
        },
    };

    env.install = () => {
        globalThis.document = document;
        globalThis.window = window;
        globalThis.Element = FakeElement;
        globalThis.MutationObserver = FakeMutationObserver;
        Object.defineProperty(globalThis, 'navigator', {
            value: { globalPrivacyControl: false, doNotTrack: '0' },
            configurable: true,
            writable: true,
        });
    };

    return env;
}

function createModule(env, overrides = {}) {
    const events = [];
    const options = {
        config: {
            sampling_percent: 100,
            pages: [
                { path: '/', page_version: 'home-v1', origin: 'https://storefront.example' },
                { path: '/next', page_version: 'home-v1', origin: 'https://storefront.example' },
                { path: '/layout', page_version: 'home-v1', origin: 'https://storefront.example' },
                { path: '/layout', page_version: 'layout-v2', origin: 'https://storefront.example' },
            ],
        },
        samplingKey: 'write-key',
        enabled: () => true,
        now: () => env.now,
        track: (name, properties, path) => events.push({ name, properties, path }),
        ...overrides,
    };
    const module = createSignalsHeatmaps(options);
    return { module, events, options };
}

function click(env, module, target, properties = {}) {
    module.handleClick({
        type: 'click',
        target,
        clientX: properties.clientX ?? 100,
        clientY: properties.clientY ?? 100,
        button: 0,
        isTrusted: true,
    });
}

function pointEvents(events) {
    return events.filter(event => event.name === 'custom.engagement.heatmap.point');
}

function reachEvents(events) {
    return events.filter(event => event.name === 'custom.engagement.heatmap.reach');
}

test('emits initial reach, decile milestones, final unsent max, and caps reach at twelve per view', () => {
    const env = createEnvironment({ documentHeight: 3000 });
    env.install();
    const { module, events } = createModule(env);
    assert.equal(module.isActive(), true);
    env.runRafs();
    assert.equal(reachEvents(events).length, 1);
    assert.equal(reachEvents(events)[0].properties.reach_bp, 2667);
    assert.equal(reachEvents(events)[0].path, '/');
    assert.equal(reachEvents(events)[0].properties.page_version, 'home-v1');
    assert.equal(reachEvents(events)[0].properties.viewport_bucket, 'desktop');

    env.window.scrollY = 1000;
    module.onScroll();
    assert.equal(reachEvents(events).length, 2);
    assert.equal(reachEvents(events)[1].properties.reach_bp, 6000);
    module.onScroll();
    assert.equal(reachEvents(events).length, 2);

    env.window.scrollY = 1500;
    module.onHidden();
    assert.equal(reachEvents(events).length, 3);
    assert.equal(reachEvents(events)[2].properties.reach_bp, 7667);
    module.onPageHide();
    assert.equal(reachEvents(events).length, 3);

    env.window.scrollY = 2000;
    module.onPageHide();
    assert.equal(reachEvents(events).length, 4);
    assert.equal(reachEvents(events)[3].properties.reach_bp, 9333);

    const cappedEnv = createEnvironment({ documentHeight: 3000 });
    cappedEnv.install();
    const capped = createModule(cappedEnv);
    cappedEnv.runRafs();
    for (let step = 1; step <= 20; step++) {
        cappedEnv.window.scrollY = Math.min(2200, step * 150);
        capped.module.onHidden();
    }
    assert.equal(reachEvents(capped.events).length, 12);
    assert.ok(reachEvents(capped.events).every(event => event.properties.reach_bp <= 10000));
});

test('attributes clicks with scroll coordinates and approved elements, excludes private targets, and caps points', () => {
    const env = createEnvironment({ documentHeight: 3000 });
    env.install();
    env.window.scrollY = 1000;
    const { module, events } = createModule(env);
    env.runRafs();

    const target = new FakeElement('span');
    const marked = new FakeElement('button');
    marked.attrs['data-signal-heatmap-id'] = 'hero-explore-collection';
    marked.rect = { left: 50, top: 50, width: 200, height: 100 };
    env.pageRoot.containsSet.add(target);
    env.pageRoot.containsSet.add(marked);
    target.closestResults.set('[data-signal-heatmap-id]', marked);
    click(env, module, target);
    env.runTimers(500);

    const points = pointEvents(events);
    assert.equal(points.length, 1);
    const properties = points[0].properties;
    assert.equal(properties.page_version, 'home-v1');
    assert.equal(properties.viewport_bucket, 'desktop');
    assert.equal(properties.viewport_width, 1200);
    assert.equal(properties.viewport_height, 800);
    assert.equal(properties.document_width, 1200);
    assert.equal(properties.document_height, 3000);
    assert.equal(properties.scroll_x, 0);
    assert.equal(properties.scroll_y, 1000);
    assert.equal(properties.x_bp, 833);
    assert.equal(properties.y_bp, 3667);
    assert.equal(properties.element_key, 'hero-explore-collection');
    assert.equal(properties.element_x_bp, 2500);
    assert.equal(properties.element_y_bp, 5000);
    assert.match(properties.view_id, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
    assert.equal(properties.rage, false);
    assert.equal(properties.dead, true);

    const privateTarget = new FakeElement('span');
    env.pageRoot.containsSet.add(privateTarget);
    const privateAncestor = new FakeElement('section');
    privateTarget.closestResults.set(EXCLUDED, privateAncestor);
    click(env, module, privateTarget);
    env.runTimers(500);
    assert.equal(pointEvents(events).length, 1);

    const outside = new FakeElement('span');
    click(env, module, outside);
    env.runTimers(500);
    assert.equal(pointEvents(events).length, 1);

    const invalidKey = new FakeElement('button');
    invalidKey.attrs['data-signal-heatmap-id'] = 'Bad Key!';
    const invalidTarget = new FakeElement('span');
    env.pageRoot.containsSet.add(invalidKey);
    env.pageRoot.containsSet.add(invalidTarget);
    invalidTarget.closestResults.set('[data-signal-heatmap-id]', invalidKey);
    click(env, module, invalidTarget);
    env.runTimers(500);
    assert.equal(pointEvents(events).length, 2);
    assert.equal('element_key' in pointEvents(events)[1].properties, false);

    const cappedEnv = createEnvironment({ documentHeight: 3000 });
    cappedEnv.install();
    const capped = createModule(cappedEnv);
    cappedEnv.runRafs();
    const cappedTarget = new FakeElement('span');
    cappedEnv.pageRoot.containsSet.add(cappedTarget);
    for (let index = 0; index < 105; index++) {
        click(cappedEnv, capped.module, cappedTarget, { clientX: 10 + index, clientY: 20 });
    }
    cappedEnv.runTimers(600);
    assert.equal(pointEvents(capped.events).length, 100);
});

test('marks rage with cooldown and cancels dead detection on focus, mutation, target removal and URL change', () => {
    const env = createEnvironment({ documentHeight: 3000 });
    env.install();
    const { module, events } = createModule(env);
    env.runRafs();
    const target = new FakeElement('button');
    env.pageRoot.containsSet.add(target);

    for (let index = 0; index < 4; index++) {
        click(env, module, target, { clientX: 100, clientY: 100 });
        env.advance(100);
    }
    env.runTimers(500);
    const points = pointEvents(events);
    assert.equal(points.length, 4);
    assert.equal(points[0].properties.rage, false);
    assert.equal(points[1].properties.rage, false);
    assert.equal(points[2].properties.rage, true);
    assert.equal(points[3].properties.rage, false);

    const focusEnv = createEnvironment({ documentHeight: 3000 });
    focusEnv.install();
    const focus = createModule(focusEnv);
    focusEnv.runRafs();
    const focusTarget = new FakeElement('button');
    focusEnv.pageRoot.containsSet.add(focusTarget);
    env.runTimers(0);
    click(focusEnv, focus.module, focusTarget);
    focusEnv.document.emit('focusin', {});
    focusEnv.runTimers(500);
    assert.equal(pointEvents(focus.events)[0].properties.dead, false);

    const mutationEnv = createEnvironment({ documentHeight: 3000 });
    mutationEnv.install();
    const mutation = createModule(mutationEnv);
    mutationEnv.runRafs();
    const mutationTarget = new FakeElement('button');
    mutationEnv.pageRoot.containsSet.add(mutationTarget);
    click(mutationEnv, mutation.module, mutationTarget);
    mutationEnv.observerInstances.at(-1).trigger();
    mutationEnv.runTimers(500);
    assert.equal(pointEvents(mutation.events)[0].properties.dead, false);

    const removedEnv = createEnvironment({ documentHeight: 3000 });
    removedEnv.install();
    const removed = createModule(removedEnv);
    removedEnv.runRafs();
    const removedTarget = new FakeElement('button');
    removedEnv.pageRoot.containsSet.add(removedTarget);
    click(removedEnv, removed.module, removedTarget);
    removedTarget.isConnected = false;
    removedEnv.runTimers(500);
    assert.equal(pointEvents(removed.events)[0].properties.dead, false);

    const urlEnv = createEnvironment({ documentHeight: 3000 });
    urlEnv.install();
    const url = createModule(urlEnv);
    urlEnv.runRafs();
    const urlTarget = new FakeElement('button');
    urlEnv.pageRoot.containsSet.add(urlTarget);
    click(urlEnv, url.module, urlTarget);
    urlEnv.window.location.href = 'https://storefront.example/changed';
    urlEnv.runTimers(500);
    assert.equal(pointEvents(url.events)[0].properties.dead, false);
});

test('applies deterministic sampling, privacy opt-outs, withdrawal discard, and SPA/layout resets', () => {
    const baselineEnv = createEnvironment({ documentHeight: 3000 });
    baselineEnv.install();
    const baseline = createModule(baselineEnv);
    baselineEnv.runRafs();
    const viewId = reachEvents(baseline.events)[0].properties.view_id;
    const inputSuffix = `:${viewId}`;
    let sampledKey = null;
    let unsampledKey = null;
    for (let index = 0; index < 200 && (sampledKey === null || unsampledKey === null); index++) {
        const candidate = `key-${index}`;
        const bucket = sampleBucket(`${candidate}:/:home-v1${inputSuffix}`);
        if (bucket < 20 && sampledKey === null) sampledKey = candidate;
        if (bucket >= 20 && unsampledKey === null) unsampledKey = candidate;
    }
    assert.ok(sampledKey !== null && unsampledKey !== null);

    const sampledEnv = createEnvironment({ documentHeight: 3000 });
    sampledEnv.install();
    const sampled = createModule(sampledEnv, {
        samplingKey: sampledKey,
        config: { sampling_percent: 20, pages: [{ path: '/', page_version: 'home-v1', origin: 'https://storefront.example' }] },
    });
    assert.equal(sampled.module.isActive(), true);
    const unsampledEnv = createEnvironment({ documentHeight: 3000 });
    unsampledEnv.install();
    const unsampled = createModule(unsampledEnv, {
        samplingKey: unsampledKey,
        config: { sampling_percent: 20, pages: [{ path: '/', page_version: 'home-v1', origin: 'https://storefront.example' }] },
    });
    assert.equal(unsampled.module.isActive(), false);
    unsampledEnv.runRafs();
    assert.equal(unsampled.events.length, 0);

    const gpcEnv = createEnvironment({ documentHeight: 3000 });
    gpcEnv.install();
    globalThis.navigator.globalPrivacyControl = true;
    const gpc = createModule(gpcEnv);
    assert.equal(gpc.module.isActive(), true);
    gpcEnv.runRafs();
    assert.ok(reachEvents(gpc.events).length > 0);

    const gpcSuppressedEnv = createEnvironment({ documentHeight: 3000 });
    gpcSuppressedEnv.install();
    globalThis.navigator.globalPrivacyControl = true;
    const gpcSuppressed = createModule(gpcSuppressedEnv, { enabled: () => false });
    assert.equal(gpcSuppressed.module.isActive(), false);
    gpcSuppressedEnv.runRafs();
    assert.equal(gpcSuppressed.events.length, 0);

    const dntEnv = createEnvironment({ documentHeight: 3000 });
    dntEnv.install();
    globalThis.navigator.doNotTrack = '1';
    const dnt = createModule(dntEnv);
    assert.equal(dnt.module.isActive(), true);

    const withdrawEnv = createEnvironment({ documentHeight: 3000 });
    withdrawEnv.install();
    let allow = true;
    const withdraw = createModule(withdrawEnv, { enabled: () => allow });
    withdrawEnv.runRafs();
    const withdrawTarget = new FakeElement('button');
    withdrawEnv.pageRoot.containsSet.add(withdrawTarget);
    click(withdrawEnv, withdraw.module, withdrawTarget);
    allow = false;
    withdraw.module.stop();
    withdrawEnv.runTimers(500);
    assert.equal(pointEvents(withdraw.events).length, 0);

    const navEnv = createEnvironment({ documentHeight: 3000 });
    navEnv.install();
    const nav = createModule(navEnv);
    navEnv.runRafs();
    navEnv.window.scrollY = 1500;
    nav.module.onScroll();
    navEnv.setPath('/next');
    nav.module.pageChanged();
    navEnv.runRafs();
    const navReach = reachEvents(nav.events);
    assert.equal(navReach[0].path, '/');
    assert.equal(navReach[0].properties.reach_bp, 2667);
    assert.equal(navReach[1].path, '/');
    assert.equal(navReach[1].properties.reach_bp, 7667);
    assert.equal(navReach[2].path, '/next');
    assert.notEqual(navReach[0].properties.view_id, navReach[2].properties.view_id);

    const layoutEnv = createEnvironment({ documentHeight: 3000, path: '/layout' });
    layoutEnv.install();
    const layout = createModule(layoutEnv);
    layoutEnv.runRafs();
    layoutEnv.pageRoot.attrs['data-signals-heatmap-version'] = 'layout-v2';
    layout.module.onScroll();
    layoutEnv.runRafs();
    const layoutReach = reachEvents(layout.events);
    assert.equal(layoutReach[0].properties.page_version, 'home-v1');
    assert.equal(layoutReach[1].properties.page_version, 'layout-v2');
});

test('final reach emits the highest observed reach after scrolling back up', () => {
    const env = createEnvironment({ documentHeight: 10000 });
    env.install();
    const { module, events } = createModule(env);
    env.runRafs();
    env.window.scrollY = 1200;
    module.onScroll();
    env.window.scrollY = 2100;
    module.onScroll();
    env.window.scrollY = 1200;
    module.onScroll();
    assert.deepEqual(reachEvents(events).map(event => event.properties.reach_bp), [800, 2000]);
    module.onHidden();
    const reaches = reachEvents(events);
    assert.deepEqual(reaches.map(event => event.properties.reach_bp), [800, 2000, 2900]);
    assert.equal(reaches[2].properties.scroll_y, 2100);
    assert.equal(reaches[2].properties.document_height, 10000);
});

test('page change flushes stored reach without observing the new short page', () => {
    const env = createEnvironment({ documentHeight: 3000 });
    env.install();
    const { module, events } = createModule(env);
    env.runRafs();
    env.window.scrollY = 1000;
    module.onScroll();
    env.window.scrollY = 1200;
    module.onScroll();
    assert.deepEqual(reachEvents(events).map(event => event.properties.reach_bp), [2667, 6000]);
    env.setPath('/next');
    env.document.documentElement.scrollHeight = 900;
    module.pageChanged();
    env.runRafs();
    const reaches = reachEvents(events);
    assert.equal(reaches[2].path, '/');
    assert.equal(reaches[2].properties.reach_bp, 6667);
    assert.equal(reaches[2].properties.document_height, 3000);
    assert.equal(reaches[2].properties.scroll_y, 1200);
    assert.equal(reaches[2].properties.page_version, 'home-v1');
    assert.equal(reaches[3].path, '/next');
    assert.ok(!reaches.slice(0, 3).some(event => event.properties.reach_bp === 10000));
});

test('rejects missing and mismatched origins and accepts scheme-less origin with trailing slash', () => {
    const mismatchedEnv = createEnvironment({ documentHeight: 3000 });
    mismatchedEnv.install();
    const mismatched = createModule(mismatchedEnv, {
        config: { sampling_percent: 100, pages: [{ path: '/', page_version: 'home-v1', origin: 'https://other.example' }] },
    });
    assert.equal(mismatched.module.isActive(), false);
    mismatchedEnv.runRafs();
    assert.equal(mismatched.events.length, 0);

    const schemeEnv = createEnvironment({ documentHeight: 3000 });
    schemeEnv.install();
    const scheme = createModule(schemeEnv, {
        config: { sampling_percent: 100, pages: [{ path: '/', page_version: 'home-v1', origin: 'http://storefront.example' }] },
    });
    assert.equal(scheme.module.isActive(), false);

    const missingEnv = createEnvironment({ documentHeight: 3000 });
    missingEnv.install();
    const missing = createModule(missingEnv, {
        config: { sampling_percent: 100, pages: [{ path: '/', page_version: 'home-v1' }] },
    });
    assert.equal(missing.module.isActive(), false);
    missingEnv.runRafs();
    assert.equal(missing.events.length, 0);

    const schemelessEnv = createEnvironment({ documentHeight: 3000 });
    schemelessEnv.install();
    const schemeless = createModule(schemelessEnv, {
        config: { sampling_percent: 100, pages: [{ path: '/', page_version: 'home-v1', origin: 'storefront.example/' }] },
    });
    assert.equal(schemeless.module.isActive(), true);
    schemelessEnv.runRafs();
    assert.equal(reachEvents(schemeless.events).length, 1);
});
