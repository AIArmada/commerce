import assert from 'node:assert/strict';
import test from 'node:test';
import { createMobileSignals, attachMobileLifecycle, createMobileContextRetirement } from '../../packages/signals/resources/js/mobile.ts';

for (const platform of ['ios', 'ipados', 'android']) {
    test(platform + ' offline queue, session rotation, lifecycle, account switch and withdrawal', async () => {
        const values = new Map();
        const storage = {
            getItem: async key => values.get(key) ?? null,
            setItem: async (key, value) => { values.set(key, value); },
            removeItem: async key => { values.delete(key); },
        };
        const requests = [];
        let online = false, now = Date.parse('2026-10-01T12:00:00Z'), sequence = 0;
        const options = {
            endpoint: 'https://example.test/collect/browser-batch', writeKey: 'property',
            consentRevision: 'a'.repeat(64), consentToken: 'b'.repeat(64),
            anonymousId: 'visitor-a', sessionId: 'initial-session', sessionStartedAt: new Date(now).toISOString(),
            platform, appVersion: '1.0.0', appBuild: '42', storage, now: () => now,
            online: () => online, identifier: () => 'id-' + ++sequence, customPropertyKeys: ['category', 'email', 'password'],
            fetch: async (url, init) => { assert.equal(init.redirect, 'error'); assert.equal(init.credentials, 'omit'); assert.equal(new Headers(init.headers).get('Origin'), 'https://example.test'); assert.equal(new Headers(init.headers).get('Content-Type'), 'application/json'); const data = JSON.parse(init.body); requests.push(data); return { ok: true, json: async () => ({ receipts: data.events.map((event, index) => ({ index, status: 'pending' })) }) }; },
        };
        const client = await createMobileSignals(options);
        assert.equal(await client.install(), true);
        assert.equal(await client.screen('catalog'), true);
        assert.equal(await client.deepLink('https://example.test/private'), false);
        assert.equal(await client.track('custom.mobile.fake'), false);
        assert.equal(await client.track('custom.product', { category: 'catalog', email: 'user@example.test', password: 'sensitive', arbitrary: 'hidden' }), true);
        await client.flush();
        assert.equal(requests.length, 0);
        const stored = [...values.values()][0];
        assert.ok(stored.includes('catalog'));
        assert.ok(!stored.includes('sensitive') && !stored.includes('user@example.test') && !stored.includes('hidden') && !stored.includes(options.consentToken));
        const initial = JSON.parse(stored);
        assert.equal(initial.queue.length, 3);
        assert.ok(initial.queue.every(item => item.event.os === platform && item.event.properties.client_platform === platform && item.event.device_type === (platform === 'ipados' ? 'tablet' : 'mobile')));
        assert.ok(initial.queue.every(item => item.event.properties.client_origin === 'mobile' && item.event.properties.client_family === 'mobile' && item.event.properties.client_transport === 'api' && item.event.properties.app_version === '1.0.0' && item.event.properties.app_build === '42'));
        assert.ok(initial.queue.every(item => item.attempts === 0));
        // Simulate the original process being gone: it is offline and cannot transmit.
        const resumed = await createMobileSignals(options);
        online = true;
        await resumed.flush();
        assert.deepEqual(requests[0].events.map(event => event.idempotency_key), initial.queue.map(item => item.event.idempotency_key));
        assert.ok(requests[0].events.every(event => event.properties.client_family === 'mobile' && event.properties.client_transport === 'api'));
        assert.equal(values.size, 0);
        let listener;
        const state = { currentState: 'active', addEventListener: (event, callback) => { listener = callback; return { remove: () => { listener = undefined; } }; } };
        const errors = [];
        const detach = attachMobileLifecycle(resumed, state, error => errors.push(error));
        listener('background');
        await new Promise(resolve => setImmediate(resolve));
        now += 1800001;
        listener('active');
        await new Promise(resolve => setImmediate(resolve));
        await resumed.flush();
        const events = requests.flatMap(request => request.events);
        assert.ok(events.some(event => event.event_name === 'custom.mobile.background'));
        assert.ok(events.some(event => event.event_name === 'custom.mobile.foreground' && event.session_identifier !== 'initial-session'));
        assert.deepEqual(errors, []);
        detach();
        assert.equal(listener, undefined);
        await resumed.revoke();
        assert.equal(await resumed.screen('blocked'), false);
        await client.revoke();
        assert.equal(values.size, 0);
        online = false;
        const old = await createMobileSignals(options);
        await old.screen('old-account');
        const next = await createMobileSignals({ ...options, anonymousId: 'visitor-b', consentRevision: 'c'.repeat(64) });
        await next.screen('new-account');
        assert.equal(await old.screen('old-client-after-switch'), false);
        await old.revoke();
        assert.equal(JSON.parse([...values.values()][0]).anonymousId, 'visitor-b');
        assert.equal(JSON.parse([...values.values()][0]).queue[0].event.properties.screen, 'new-account');
        online = true;
        await old.flush();
        await next.flush();
        assert.ok(!requests.flatMap(request => request.events).some(event => event.properties?.screen === 'old-account'));
        assert.ok(!requests.flatMap(request => request.events).some(event => event.properties?.screen === 'old-client-after-switch'));
        await next.revoke();
        assert.equal(values.size, 0);
        online = false;
        const later = await createMobileSignals(options);
        await later.screen('after-revoke');
        await next.revoke();
        assert.equal(JSON.parse([...values.values()][0]).queue[0].event.properties.screen, 'after-revoke');
        await later.revoke();
        assert.equal(values.size, 0);
    });
}

test('context retirement disables collection immediately and retries only unfinished withdrawal steps', async () => {
    let local = 0, server = 0;
    const retire = createMobileContextRetirement({ revoke: async () => { local++; } }, async () => {
        if (++server === 1) throw new Error('offline');
    });
    const first = retire();
    assert.equal(retire(), first);
    await assert.rejects(first, AggregateError);
    assert.equal(local, 1);
    await retire();
    await retire();
    assert.equal(local, 1);
    assert.equal(server, 2);
});

test('context retirement still withdraws the server grant when local storage fails', async () => {
    let local = 0, server = 0;
    const retire = createMobileContextRetirement({ revoke: async () => {
        if (++local === 1) throw new Error('storage unavailable');
    } }, async () => { server++; });
    await assert.rejects(retire(), AggregateError);
    assert.equal(server, 1);
    await retire();
    assert.equal(local, 2);
    assert.equal(server, 1);
});

test('context retirement still withdraws the server grant when revocation throws synchronously', async () => {
    let local = 0, server = 0;
    const retire = createMobileContextRetirement({ revoke: () => {
        if (++local === 1) throw new Error('synchronous storage failure');
        return Promise.resolve();
    } }, async () => { server++; });
    await assert.rejects(retire(), AggregateError);
    assert.equal(server, 1);
    await retire();
    assert.equal(local, 2);
    assert.equal(server, 1);
});

test('context retirement retries a failed real queue purge without admitting more events', async () => {
    const values = new Map();
    let failRemoval = false, withdrawals = 0, sequence = 0;
    const client = await createMobileSignals({
        endpoint: 'https://example.test/batch', writeKey: 'retirement-storage',
        consentRevision: 'a'.repeat(64), consentToken: 'b'.repeat(64),
        anonymousId: 'old-visitor', sessionId: 'old-session', sessionStartedAt: new Date().toISOString(),
        platform: 'android', appVersion: '1.0.0', appBuild: '1', online: () => false,
        identifier: () => 'event-' + ++sequence,
        fetch: async () => { throw new Error('offline'); },
        storage: {
            getItem: async key => values.get(key) ?? null,
            setItem: async (key, value) => { values.set(key, value); },
            removeItem: async key => {
                if (failRemoval) throw new Error('storage unavailable');
                values.delete(key);
            },
        },
    });
    assert.equal(await client.screen('old-account'), true);
    failRemoval = true;
    const retire = createMobileContextRetirement(client, async () => { withdrawals++; });
    await assert.rejects(retire(), AggregateError);
    assert.equal(withdrawals, 1);
    assert.equal(await client.screen('blocked'), false);
    assert.equal(values.size, 1);
    failRemoval = false;
    await retire();
    assert.equal(values.size, 0);
    assert.equal(withdrawals, 1);
    assert.equal(await client.screen('still-blocked'), false);
});
