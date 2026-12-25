import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { gzipSync } from 'node:zlib';
import { setTimeout as delay } from 'node:timers/promises';
import test from 'node:test';

const require = createRequire(import.meta.url);
const puppeteer = require(process.env.SIGNALS_BROWSER_NODE_MODULES + '/puppeteer');
const directory = new URL('../../packages/signals/resources/js/', import.meta.url);
const asset = (name) => readFileSync(new URL(name, directory), 'utf8');
const source = asset('tracker.js')
    .replace('__SIGNALS_TRANSPORT__', asset('transport.js').replace('export function createSignalsTransport', 'function createSignalsTransport'))
    .replace('__SIGNALS_PERFORMANCE__', asset('performance.js').replace('export function createSignalsPerformance', 'function createSignalsPerformance'))
    .replace('__SIGNALS_ENGAGEMENT__', asset('engagement.js').replace('export function createSignalsEngagement', 'function createSignalsEngagement'))
    .replace('__SIGNALS_HEATMAPS__', asset('heatmaps.js').replace('export function createSignalsHeatmaps', 'function createSignalsHeatmaps'))
    .replace('__SIGNALS_PAGE_VIEW_EVENT__', '"page_view"')
    .replaceAll('__TRACKER_SCRIPT_PATTERN__', 'tracker\\.js');

test('real Chromium exercises privacy-safe engagement, SPA navigation and withdrawal', async () => {
    const events = [];
    const server = createServer(async (request, response) => {
        if (request.url === '/tracker.js') {
            response.writeHead(200, { 'Content-Type': 'application/javascript' });
            return response.end("performance.mark('signals-start');\n" + source + "\nperformance.mark('signals-end'); performance.measure('signals-init','signals-start','signals-end');");
        }
        if (request.url === '/collect/browser-batch') {
            let body = '';
            for await (const chunk of request) body += chunk;
            const data = JSON.parse(body);
            events.push(...data.events);
            response.writeHead(202, { 'Content-Type': 'application/json' });
            return response.end(JSON.stringify({ receipts: data.events.map((event, index) => ({ index, status: 'pending' })) }));
        }
        response.writeHead(200, { 'Content-Type': 'text/html' });
        response.end('<!doctype html><html><body><div data-signal-impression="hero" style="height:80px">Impression</div><form data-signal-form="signup"><input id="name" name="name" value="SECRET-FORM-VALUE"><button>Submit</button><p id="status" role="status" tabindex="-1">Done</p></form><form data-signal-form="private" data-signal-private><input id="private" value="SECRET-PRIVATE"></form><div id="friction" data-signal-friction="diagram" style="height:50px">Static</div><script defer src="/tracker.js" data-write-key="property" data-consent-revision="revision" data-anonymous-id="visitor" data-session-id="session" data-batch-endpoint="/collect/browser-batch" data-enable-engagement="true" data-enable-performance="true" data-performance-release="release-test"></script></body></html>');
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const browser = await puppeteer.launch({ executablePath: process.env.SIGNALS_BROWSER_CHROME, headless: true, args: ['--no-sandbox', '--disable-setuid-sandbox'] });
    try {
        const page = await browser.newPage();
        await page.goto('http://127.0.0.1:' + server.address().port + '/');
        await page.waitForFunction(() => !!window.Signals);
        await page.evaluate(() => {
            window.dispatchEvent(new ErrorEvent('error', { message: 'SECRET-ERROR-MESSAGE' }));
            window.dispatchEvent(new PromiseRejectionEvent('unhandledrejection', { promise: Promise.resolve(), reason: 'SECRET-REJECTION' }));
            const image = document.createElement('img');
            image.src = '/invalid-image?secret=SECRET-RESOURCE';
            document.body.appendChild(image);
        });
        for (let attempt = 0; attempt < 50 && !['error', 'unhandledrejection', 'resource_error'].every(kind => events.some(event => event.event_name === 'custom.performance.error' && event.properties?.error_kind === kind)); attempt++) await delay(100);
        for (const kind of ['error', 'unhandledrejection', 'resource_error']) {
            assert.ok(events.some(event => event.event_name === 'custom.performance.error' && event.properties?.error_kind === kind && event.properties?.release_version === 'release-test'), kind);
        }
        await page.click('#name');
        await page.click('#private');
        await page.click('#friction');
        await page.click('#friction');
        await page.click('#friction');
        await page.evaluate(() => { window.Signals.search(0); history.pushState({}, '', '/next'); });
        for (let attempt = 0; attempt < 50 && !events.some(event => event.event_name === 'page_view' && event.path === '/next'); attempt++) await delay(100);
        await page.evaluate(() => {
            window.Signals.formCompleted('signup');
            document.getElementById('status').focus();
        });
        const expected = ['page_view', 'custom.engagement.impression', 'custom.engagement.form_start', 'custom.engagement.form_abandon', 'custom.engagement.form_complete', 'custom.engagement.search', 'custom.engagement.search_empty', 'custom.engagement.rage_click'];
        for (let attempt = 0; attempt < 50 && !expected.every(name => events.some(event => event.event_name === name)); attempt++) await delay(100);
        for (const name of expected) assert.ok(events.some(event => event.event_name === name), name);
        assert.equal(events.filter(event => event.event_name === 'custom.engagement.form_start').length, 1);
        assert.equal(events.filter(event => event.event_name === 'custom.engagement.form_abandon').length, 1);
        assert.ok(events.some(event => event.event_name === 'page_view' && event.path === '/next'));
        const browserVitals = await page.evaluate(() => {
            const navigation = performance.getEntriesByType('navigation')[0];
            const paint = performance.getEntriesByName('first-contentful-paint')[0];
            const expected = {
                TTFB: Math.round(navigation.responseStart - navigation.startTime),
                DOM_CONTENT_LOADED: Math.round(navigation.domContentLoadedEventEnd - navigation.startTime),
                LOAD: Math.round(navigation.loadEventEnd - navigation.startTime),
                FCP: Math.round(paint.startTime)
            };
            window.dispatchEvent(new Event('pagehide'));
            return expected;
        });
        for (let attempt = 0; attempt < 50 && ![...Object.keys(browserVitals), 'CLS'].every(name => events.some(event => event.event_name === 'custom.performance.metric' && event.properties?.metric_name === name)); attempt++) await delay(100);
        const navigationEvents = events.filter(event => event.event_name === 'custom.performance.metric');
        for (const [name, value] of Object.entries(browserVitals)) {
            const matches = navigationEvents.filter(event => event.properties?.metric_name === name);
            assert.equal(matches.length, 1, name);
            assert.equal(matches[0].properties.metric_value, value, name);
            assert.equal(matches[0].properties.metric_unit, 'ms', name);
        }
        const cls = navigationEvents.filter(event => event.properties?.metric_name === 'CLS');
        assert.equal(cls.length, 1);
        assert.equal(cls[0].properties.metric_unit, 'cls_milli');
        for (const event of navigationEvents) {
            assert.equal(event.path, '/', 'navigation metrics retain the original path after SPA transitions');
            assert.equal(event.properties.release_version, 'release-test');
            assert.ok(Number.isSafeInteger(event.properties.metric_value) && event.properties.metric_value >= 0);
        }
        assert.equal(new Set(navigationEvents.map(event => event.properties.metric_name)).size, navigationEvents.length);
        await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
        await delay(100);
        assert.equal(events.filter(event => event.event_name === 'custom.engagement.form_start').length, 1);
        assert.equal(events.filter(event => event.event_name === 'custom.engagement.form_abandon').length, 1);
        assert.equal(events.filter(event => event.event_name === 'custom.performance.metric').length, navigationEvents.length);
        assert.ok(!JSON.stringify(events).includes('SECRET-'));
        assert.ok(!events.some(event => event.properties?.interaction_key === 'private'));
        const metrics = await page.evaluate(() => performance.getEntriesByName('signals-init').map(entry => entry.duration));
        assert.equal(metrics.length, 1);
        console.log('Signals real-browser SDK bytes:', Buffer.byteLength(source), 'gzip:', gzipSync(source).length, 'init_ms:', metrics[0]);
        assert.ok(gzipSync(source).length < 40000);
        await page.evaluate(() => window.dispatchEvent(new Event('signals:consent-withdrawn')));
        assert.equal(await page.evaluate(() => window.Signals.search(1)), false);
        assert.equal(await page.evaluate(() => window.Signals.track('custom.after.withdrawal')), false);
    } finally {
        await browser.close();
        await new Promise(resolve => server.close(resolve));
    }
});
