import assert from 'node:assert/strict';
import http from 'node:http';
import { connect as netConnect } from 'node:net';
import test from 'node:test';
import { readFile } from 'node:fs/promises';
import {
    SNAPSHOT_LIMITS,
    buildHostResolverRules,
    buildPlaywrightProxy,
    clampElementBounds,
    handleSnapshotRoute,
    isAllowedSnapshotRequest,
    isRedirectStatus,
    parsePngDimensions,
    parseSnapshotRequest,
    startEgressProxy,
} from '../../packages/signals/resources/js/render-page-snapshot.mjs';

function fakePng(width, height) {
    const signature = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
    const ihdr = Buffer.alloc(25);
    ihdr.writeUInt32BE(13, 0);
    ihdr.write('IHDR', 4, 'ascii');
    ihdr.writeUInt32BE(width, 8);
    ihdr.writeUInt32BE(height, 12);
    const iend = Buffer.from([0x00, 0x00, 0x00, 0x00, 0x49, 0x45, 0x4e, 0x44, 0xae, 0x42, 0x60, 0x82]);
    return Buffer.concat([signature, ihdr, iend]);
}

function validRequest(overrides = {}) {
    return {
        url: 'https://shop.example/catalog',
        origin: 'https://shop.example',
        path: '/catalog',
        page_version: 'catalog-v2',
        viewport: { width: 1440, height: 900 },
        resolved_addresses: ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
        output_path: '/tmp/signals-snapshot-test.png',
        max_bytes: 1048576,
        timeout_ms: 45000,
        ...overrides,
    };
}

test('parses approved snapshot requests and rejects inconsistent targets', () => {
    const parsed = parseSnapshotRequest(validRequest());
    assert.equal(parsed.url, 'https://shop.example/catalog');
    assert.equal(parsed.origin, 'https://shop.example');
    assert.equal(parsed.host, 'shop.example');
    assert.equal(parsed.path, '/catalog');
    assert.equal(parsed.pageVersion, 'catalog-v2');
    assert.deepEqual(parsed.viewport, { width: 1440, height: 900 });
    assert.equal(parsed.maxBytes, 1048576);
    assert.equal(parsed.timeoutMs, 45000);

    const rejected = [
        [validRequest({ origin: 'https://other.example' }), 'snapshot_invalid_origin'],
        [validRequest({ path: '/other' }), 'snapshot_invalid_path'],
        [validRequest({ url: 'https://shop.example/catalog?preview=1' }), 'snapshot_invalid_path'],
        [validRequest({ url: 'https://shop.example/catalog#fragment' }), 'snapshot_invalid_path'],
        [validRequest({ url: 'https://user:pass@shop.example/catalog' }), 'snapshot_invalid_origin'],
        [validRequest({ page_version: 'bad version' }), 'snapshot_invalid_version'],
        [validRequest({ viewport: { width: 0, height: 900 } }), 'snapshot_invalid_viewport'],
        [validRequest({ resolved_addresses: [] }), 'snapshot_invalid_addresses'],
        [validRequest({ resolved_addresses: ['not-an-ip'] }), 'snapshot_invalid_addresses'],
        [validRequest({ output_path: 'relative.png' }), 'snapshot_invalid_output'],
        [validRequest({ max_bytes: SNAPSHOT_LIMITS.maxBytes + 1 }), 'snapshot_invalid_bytes'],
        [validRequest({ timeout_ms: SNAPSHOT_LIMITS.timeoutMs + 1 }), 'snapshot_invalid_timeout'],
    ];

    for (const [input, code] of rejected) {
        assert.throws(() => parseSnapshotRequest(input), new RegExp(code));
    }
});

test('pins resolver rules and blocks cross-origin, unsafe, redirect, and non-asset requests', () => {
    assert.equal(
        buildHostResolverRules('shop.example', ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']),
        'MAP shop.example 93.184.216.34, MAP * ~NOTFOUND',
    );
    assert.equal(
        buildHostResolverRules('shop.example', ['2606:2800:220:1:248:1893:25c8:1946']),
        'MAP shop.example [2606:2800:220:1:248:1893:25c8:1946], MAP * ~NOTFOUND',
    );
    assert.throws(() => buildHostResolverRules('', ['93.184.216.34']), /snapshot_invalid_resolver_rules/);
    assert.throws(() => buildHostResolverRules('shop.example', []), /snapshot_invalid_resolver_rules/);
    assert.throws(() => buildHostResolverRules('shop.example', ['not-an-ip']), /snapshot_invalid_resolver_rules/);

    const expected = { origin: 'https://shop.example', href: 'https://shop.example/catalog' };

    assert.equal(isAllowedSnapshotRequest('https://shop.example/catalog', expected, 'document'), true);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/account', expected, 'document'), false);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/catalog', expected, 'document', 'POST'), false);
    assert.equal(isAllowedSnapshotRequest('https://analytics.example/script.js', expected, 'script'), false);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/assets/app.css', expected, 'stylesheet'), true);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/assets/app.js', expected, 'script'), true);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/hero.webp', expected, 'image'), true);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/font.woff2', expected, 'font'), true);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/api/fragment', expected, 'fetch'), true);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/api/fragment', expected, 'fetch', 'POST'), false);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/api/signals/collect/browser-batch', expected, 'fetch'), false);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/analytics/collect', expected, 'image'), false);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/socket', expected, 'websocket'), false);
    assert.equal(isAllowedSnapshotRequest('https://shop.example/video.mp4', expected, 'media'), false);
    assert.equal(isAllowedSnapshotRequest('data:image/png;base64,AAAA', expected, 'image'), true);
    assert.equal(isAllowedSnapshotRequest('data:font/woff2;base64,AAAA', expected, 'font'), true);
    assert.equal(isAllowedSnapshotRequest('data:text/html,<h1>x</h1>', expected, 'document'), false);
    assert.equal(isAllowedSnapshotRequest('data:image/svg+xml,<svg/>', expected, 'script'), false);
    assert.equal(isAllowedSnapshotRequest('file:///etc/passwd', expected, 'image'), false);
});

test('egress proxy only connects to the approved host and pinned address', async () => {
    const upstream = http.createServer((request, response) => {
        response.writeHead(200, { 'content-type': 'text/plain' });
        response.end('ok');
    });
    await new Promise(resolve => upstream.listen(0, '127.0.0.1', resolve));
    const upstreamPort = upstream.address().port;
    const expected = new URL(`http://shop.example:${upstreamPort}/`);
    const proxy = await startEgressProxy(expected, '127.0.0.1');

    const requestThroughProxy = path => new Promise((resolve, reject) => {
        const request = http.request({
            host: '127.0.0.1',
            port: proxy.port,
            method: 'GET',
            path,
            agent: false,
            headers: { host: `shop.example:${upstreamPort}`, connection: 'close' },
        }, response => {
            const chunks = [];
            response.on('data', chunk => chunks.push(chunk));
            response.on('end', () => resolve({ status: response.statusCode, body: Buffer.concat(chunks).toString('utf8') }));
        });
        request.on('error', reject);
        request.end();
    });

    const allowed = await requestThroughProxy(`http://shop.example:${upstreamPort}/asset.png`);
    const denied = await requestThroughProxy(`http://evil.example:${upstreamPort}/asset.png`);

    assert.equal(allowed.status, 200);
    assert.equal(allowed.body, 'ok');
    assert.equal(denied.status, 403);

    const connectResponse = await new Promise((resolve, reject) => {
        const socket = netConnect({ host: '127.0.0.1', port: proxy.port }, () => {
            socket.write('CONNECT 169.254.169.254:443 HTTP/1.1\r\nHost: 169.254.169.254:443\r\n\r\n');
        });
        socket.once('data', chunk => {
            socket.destroy();
            resolve(chunk.toString('utf8'));
        });
        socket.on('error', reject);
    });

    assert.match(connectResponse, /^HTTP\/1\.1 403 Forbidden/);

    proxy.server.closeAllConnections?.();
    await new Promise(resolve => proxy.server.close(() => resolve()));
    upstream.closeAllConnections?.();
    await new Promise(resolve => upstream.close(() => resolve()));
});

test('route handler fetches without redirects through the context proxy and aborts any 3xx', async () => {
    const expected = { origin: 'https://shop.example', href: 'https://shop.example/catalog' };

    assert.deepEqual(buildPlaywrightProxy(43123), { server: 'http://127.0.0.1:43123', bypass: '<-loopback>' });
    assert.throws(() => buildPlaywrightProxy(0), /snapshot_invalid_proxy/);
    assert.equal(isRedirectStatus(200), false);
    assert.equal(isRedirectStatus(301), true);
    assert.equal(isRedirectStatus(302), true);
    assert.equal(isRedirectStatus(308), true);
    assert.equal(isRedirectStatus(400), false);

    const fakeRoute = ({ url = 'https://shop.example/assets/app.js', method = 'GET', resourceType = 'script', status = 200, fetchError = null, redirectedFrom = null } = {}) => {
        const calls = { fetch: [], fulfill: [], abort: [], continue: 0 };
        const response = { status: () => status };
        const route = {
            request: () => ({
                url: () => url,
                method: () => method,
                resourceType: () => resourceType,
                redirectedFrom: () => redirectedFrom,
            }),
            fetch: async options => {
                calls.fetch.push(options);
                if (fetchError) {
                    throw fetchError;
                }
                return response;
            },
            fulfill: async argument => calls.fulfill.push(argument),
            abort: async reason => calls.abort.push(reason),
            continue: async () => {
                calls.continue += 1;
            },
        };
        return { route, calls, response };
    };

    const allowed = fakeRoute();
    await handleSnapshotRoute(allowed.route, expected);
    assert.deepEqual(allowed.calls.fetch, [{ maxRedirects: 0 }]);
    assert.deepEqual(allowed.calls.fulfill, [{ response: allowed.response }]);
    assert.deepEqual(allowed.calls.abort, []);

    for (const status of [301, 302, 307, 308]) {
        const redirected = fakeRoute({ status });
        await handleSnapshotRoute(redirected.route, expected);
        assert.deepEqual(redirected.calls.fetch, [{ maxRedirects: 0 }]);
        assert.deepEqual(redirected.calls.fulfill, []);
        assert.deepEqual(redirected.calls.abort, ['blockedbyclient']);
    }

    const crossOrigin = fakeRoute({ url: 'https://evil.example/app.js' });
    await handleSnapshotRoute(crossOrigin.route, expected);
    assert.deepEqual(crossOrigin.calls.fetch, []);
    assert.deepEqual(crossOrigin.calls.abort, ['blockedbyclient']);

    const post = fakeRoute({ method: 'POST' });
    await handleSnapshotRoute(post.route, expected);
    assert.deepEqual(post.calls.fetch, []);
    assert.deepEqual(post.calls.abort, ['blockedbyclient']);

    const redirectedFrom = fakeRoute({ redirectedFrom: {} });
    await handleSnapshotRoute(redirectedFrom.route, expected);
    assert.deepEqual(redirectedFrom.calls.fetch, []);
    assert.deepEqual(redirectedFrom.calls.abort, ['blockedbyclient']);

    const failedFetch = fakeRoute({ fetchError: new Error('egress denied') });
    await handleSnapshotRoute(failedFetch.route, expected);
    assert.deepEqual(failedFetch.calls.fulfill, []);
    assert.deepEqual(failedFetch.calls.abort, ['blockedbyclient']);

    const data = fakeRoute({ url: 'data:image/png;base64,AAAA', resourceType: 'image' });
    await handleSnapshotRoute(data.route, expected);
    assert.equal(data.calls.continue, 1);
    assert.deepEqual(data.calls.fetch, []);

    const source = await readFile(new URL('../../packages/signals/resources/js/render-page-snapshot.mjs', import.meta.url), 'utf8');
    assert.match(source, /chromiumSandbox:\s*true/);
    assert.match(source, /proxy:\s*buildPlaywrightProxy\(proxy\.port\)/);
    assert.doesNotMatch(source, /--proxy-server=/);
    assert.doesNotMatch(source, /--proxy-bypass-list=/);
});

test('validates PNG dimensions and clamps approved element bounds', () => {
    assert.deepEqual(parsePngDimensions(fakePng(1440, 1800)), { width: 1440, height: 1800 });
    assert.throws(() => parsePngDimensions(Buffer.from('not-a-png')), /snapshot_invalid_png/);
    assert.throws(() => parsePngDimensions(fakePng(16385, 900)), /snapshot_png_bounds/);
    assert.throws(() => parsePngDimensions(fakePng(16384, 60000)), /snapshot_png_bounds/);

    const bounds = clampElementBounds({
        valid: { x: 10, y: 20, width: 100, height: 50 },
        overflow: { x: -10, y: 890, width: 200, height: 50 },
        invalidKey: { x: 0, y: 0, width: 10, height: 10 },
        'Bad Key!': { x: 0, y: 0, width: 10, height: 10 },
        zero: { x: 0, y: 0, width: 0, height: 10 },
    }, 1440, 900);

    assert.deepEqual(bounds, {
        valid: { x: 10, y: 20, width: 100, height: 50 },
        overflow: { x: 0, y: 890, width: 200, height: 10 },
        invalidKey: { x: 0, y: 0, width: 10, height: 10 },
    });

    const many = {};
    for (let index = 0; index < 220; index++) {
        many[`element-${index}`] = { x: 0, y: 0, width: 10, height: 10 };
    }
    assert.equal(Object.keys(clampElementBounds(many, 1440, 900)).length, SNAPSHOT_LIMITS.maxElements);
});
