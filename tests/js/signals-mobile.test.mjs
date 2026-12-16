import assert from 'node:assert/strict';
import test from 'node:test';
import { createMobileSignals, attachMobileLifecycle, createMobileContextRetirement } from '../../packages/signals/resources/js/mobile.ts';

function cloneItem(item) {
    return { event: JSON.parse(JSON.stringify(item.event)), expiresAt: item.expiresAt, attempts: item.attempts };
}

function createMemoryStorage(now) {
    const rows = new Map();
    const calls = { loadItems: 0, putItem: 0, updateItems: 0, deleteItems: 0, clear: 0, log: [] };
    let sequence = 0;
    return {
        rows,
        calls,
        async loadItems(key, revision, anonymousId) {
            calls.loadItems++;
            const kept = [];
            for (const [mapKey, row] of [...rows.entries()]) {
                if (row.key !== key) continue;
                if (row.revision !== revision || row.anonymousId !== anonymousId || row.item.expiresAt <= now()) {
                    rows.delete(mapKey);
                    continue;
                }
                kept.push(row);
            }
            kept.sort((left, right) => left.sequence - right.sequence);
            return kept.map(row => cloneItem(row.item));
        },
        async putItem(key, revision, anonymousId, item) {
            calls.putItem++;
            calls.log.push({ op: 'putItem', key, id: item.event.idempotency_key });
            const mapKey = key + '|' + item.event.idempotency_key;
            const existing = rows.get(mapKey);
            rows.set(mapKey, { key, revision, anonymousId, item: cloneItem(item), sequence: existing?.sequence ?? ++sequence });
        },
        async updateItems(key, items) {
            calls.updateItems++;
            calls.log.push({ op: 'updateItems', key, ids: items.map(item => item.event.idempotency_key), attempts: items.map(item => item.attempts) });
            for (const item of items) {
                const row = rows.get(key + '|' + item.event.idempotency_key);
                if (row) row.item.attempts = item.attempts;
            }
        },
        async deleteItems(key, ids) {
            calls.deleteItems++;
            calls.log.push({ op: 'deleteItems', key, ids: [...ids] });
            for (const id of ids) rows.delete(key + '|' + id);
        },
        async clear(key) {
            calls.clear++;
            calls.log.push({ op: 'clear', key });
            for (const [mapKey, row] of [...rows.entries()]) {
                if (row.key === key) rows.delete(mapKey);
            }
        },
        items(key) {
            return [...rows.values()].filter(row => row.key === key).sort((left, right) => left.sequence - right.sequence).map(row => cloneItem(row.item));
        },
        revisions(key) {
            return [...rows.values()].filter(row => row.key === key).sort((left, right) => left.sequence - right.sequence);
        },
    };
}

for (const platform of ['ios', 'ipados', 'android']) {
    test(platform + ' offline queue, session rotation, lifecycle, account switch and withdrawal', async () => {
        let online = false, now = Date.parse('2026-10-01T12:00:00Z'), sequence = 0;
        const storage = createMemoryStorage(() => now);
        const queueKey = 'signals:mobile:property';
        const requests = [];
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
        const initial = storage.items(queueKey);
        const stored = JSON.stringify(initial);
        assert.ok(stored.includes('catalog'));
        assert.ok(!stored.includes('sensitive') && !stored.includes('user@example.test') && !stored.includes('hidden') && !stored.includes(options.consentToken));
        assert.equal(initial.length, 3);
        assert.ok(initial.every(item => item.event.os === platform && item.event.properties.client_platform === platform && item.event.device_type === (platform === 'ipados' ? 'tablet' : 'mobile')));
        assert.ok(initial.every(item => item.event.properties.client_origin === 'mobile' && item.event.properties.client_family === 'mobile' && item.event.properties.client_transport === 'api' && item.event.properties.app_version === '1.0.0' && item.event.properties.app_build === '42'));
        assert.ok(initial.every(item => item.attempts === 0));
        const resumed = await createMobileSignals(options);
        online = true;
        await resumed.flush();
        assert.deepEqual(requests[0].events.map(event => event.idempotency_key), initial.map(item => item.event.idempotency_key));
        assert.ok(requests[0].events.every(event => event.properties.client_family === 'mobile' && event.properties.client_transport === 'api'));
        assert.equal(storage.items(queueKey).length, 0);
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
        assert.equal(storage.items(queueKey).length, 0);
        online = false;
        const old = await createMobileSignals(options);
        await old.screen('old-account');
        const next = await createMobileSignals({ ...options, anonymousId: 'visitor-b', consentRevision: 'c'.repeat(64) });
        await next.screen('new-account');
        assert.equal(await old.screen('old-client-after-switch'), false);
        await old.revoke();
        const current = storage.items(queueKey);
        assert.equal(current.length, 1);
        assert.equal(current[0].event.anonymous_id, 'visitor-b');
        assert.equal(current[0].event.properties.screen, 'new-account');
        assert.equal(storage.revisions(queueKey)[0].revision, 'c'.repeat(64));
        online = true;
        await old.flush();
        await next.flush();
        assert.ok(!requests.flatMap(request => request.events).some(event => event.properties?.screen === 'old-account'));
        assert.ok(!requests.flatMap(request => request.events).some(event => event.properties?.screen === 'old-client-after-switch'));
        await next.revoke();
        assert.equal(storage.items(queueKey).length, 0);
        online = false;
        const later = await createMobileSignals(options);
        await later.screen('after-revoke');
        await next.revoke();
        assert.equal(storage.items(queueKey)[0].event.properties.screen, 'after-revoke');
        await later.revoke();
        assert.equal(storage.items(queueKey).length, 0);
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
    const now = Date.parse('2026-10-01T12:00:00Z');
    const memory = createMemoryStorage(() => now);
    const queueKey = 'signals:mobile:retirement-storage';
    let failClear = false, withdrawals = 0, sequence = 0;
    const storage = {
        ...memory,
        async clear(key) {
            if (failClear) throw new Error('storage unavailable');
            await memory.clear(key);
        },
    };
    const client = await createMobileSignals({
        endpoint: 'https://example.test/batch', writeKey: 'retirement-storage',
        consentRevision: 'a'.repeat(64), consentToken: 'b'.repeat(64),
        anonymousId: 'old-visitor', sessionId: 'old-session', sessionStartedAt: new Date().toISOString(),
        platform: 'android', appVersion: '1.0.0', appBuild: '1', online: () => false,
        identifier: () => 'event-' + ++sequence, now: () => now,
        fetch: async () => { throw new Error('offline'); },
        storage,
    });
    assert.equal(await client.screen('old-account'), true);
    failClear = true;
    const retire = createMobileContextRetirement(client, async () => { withdrawals++; });
    await assert.rejects(retire(), AggregateError);
    assert.equal(withdrawals, 1);
    assert.equal(await client.screen('blocked'), false);
    assert.equal(memory.items(queueKey).length, 1);
    failClear = false;
    await retire();
    assert.equal(memory.items(queueKey).length, 0);
    assert.equal(withdrawals, 1);
    assert.equal(await client.screen('still-blocked'), false);
});

test('twenty records use twenty single-row writes and no queue rewrites', async () => {
    const now = Date.parse('2026-10-01T12:00:00Z');
    const storage = createMemoryStorage(() => now);
    const queueKey = 'signals:mobile:writes';
    let sequence = 0;
    const client = await createMobileSignals({
        endpoint: 'https://example.test/batch', writeKey: 'writes',
        consentRevision: 'a'.repeat(64), consentToken: 'b'.repeat(64),
        anonymousId: 'visitor', sessionId: 'session', sessionStartedAt: new Date(now).toISOString(),
        platform: 'ios', appVersion: '1.0.0', appBuild: '1', online: () => false, now: () => now,
        identifier: () => 'id-' + ++sequence,
        fetch: async () => { throw new Error('offline'); },
        storage,
    });
    const before = { putItem: storage.calls.putItem, updateItems: storage.calls.updateItems, deleteItems: storage.calls.deleteItems, clear: storage.calls.clear };
    await Promise.all(Array.from({ length: 20 }, (_, index) => client.screen('screen-' + index)));
    assert.equal(storage.calls.putItem - before.putItem, 20);
    assert.equal(storage.calls.updateItems - before.updateItems, 0);
    assert.equal(storage.calls.deleteItems - before.deleteItems, 0);
    assert.equal(storage.calls.clear - before.clear, 0);
    const items = storage.items(queueKey);
    assert.equal(items.length, 20);
    assert.ok(items.every(item => item.attempts === 0));
    await client.revoke();
    assert.equal(storage.items(queueKey).length, 0);
});

test('flush persists attempts before sending and deletes only acknowledged ids', async () => {
    const now = Date.parse('2026-10-01T12:00:00Z');
    const storage = createMemoryStorage(() => now);
    const queueKey = 'signals:mobile:flush';
    let sequence = 0;
    let online = false;
    let attemptsAtFetch = null;
    const client = await createMobileSignals({
        endpoint: 'https://example.test/batch', writeKey: 'flush',
        consentRevision: 'a'.repeat(64), consentToken: 'b'.repeat(64),
        anonymousId: 'visitor', sessionId: 'session', sessionStartedAt: new Date(now).toISOString(),
        platform: 'android', appVersion: '1.0.0', appBuild: '1', online: () => online, now: () => now,
        identifier: () => 'id-' + ++sequence,
        fetch: async (_url, init) => {
            attemptsAtFetch = storage.items(queueKey).map(item => item.attempts);
            const data = JSON.parse(init.body);
            return { ok: true, status: 200, json: async () => ({ receipts: data.events.map((_, index) => ({ index, status: 'processed' })) }) };
        },
        storage,
    });
    await client.screen('first');
    await client.screen('second');
    const before = { putItem: storage.calls.putItem, updateItems: storage.calls.updateItems, deleteItems: storage.calls.deleteItems };
    online = true;
    await client.flush();
    assert.deepEqual(attemptsAtFetch, [1, 1]);
    assert.equal(storage.calls.putItem - before.putItem, 0);
    assert.equal(storage.calls.updateItems - before.updateItems, 1);
    assert.equal(storage.calls.deleteItems - before.deleteItems, 1);
    assert.equal(storage.calls.log.filter(entry => entry.op === 'updateItems')[0].ids.length, 2);
    assert.equal(storage.calls.log.filter(entry => entry.op === 'deleteItems')[0].ids.length, 2);
    assert.equal(storage.items(queueKey).length, 0);
    await client.revoke();
});

test('interrupted flush preserves attempts and idempotency keys across restart', async () => {
    const now = Date.parse('2026-10-01T12:00:00Z');
    const storage = createMemoryStorage(() => now);
    const queueKey = 'signals:mobile:recover';
    let sequence = 0;
    const base = {
        endpoint: 'https://example.test/batch', writeKey: 'recover',
        consentRevision: 'a'.repeat(64), consentToken: 'b'.repeat(64),
        anonymousId: 'visitor', sessionId: 'session', sessionStartedAt: new Date(now).toISOString(),
        platform: 'ios', appVersion: '1.0.0', appBuild: '1', online: () => true, now: () => now,
        identifier: () => 'id-' + ++sequence, storage,
    };
    const first = await createMobileSignals({ ...base, fetch: async () => { throw new Error('connection reset'); } });
    await first.screen('first');
    await first.screen('second');
    const originalKeys = storage.items(queueKey).map(item => item.event.idempotency_key);
    await first.flush();
    const recovered = storage.items(queueKey);
    assert.deepEqual(recovered.map(item => item.event.idempotency_key), originalKeys);
    assert.deepEqual(recovered.map(item => item.attempts), [1, 1]);
    const requests = [];
    let attemptsAtFetch = null;
    const second = await createMobileSignals({
        ...base,
        fetch: async (_url, init) => {
            attemptsAtFetch = storage.items(queueKey).map(item => item.attempts);
            const data = JSON.parse(init.body);
            requests.push(data);
            return { ok: true, status: 200, json: async () => ({ receipts: data.events.map((_, index) => ({ index, status: 'processed' })) }) };
        },
    });
    await second.flush();
    assert.deepEqual(attemptsAtFetch, [2, 2]);
    assert.deepEqual(requests[0].events.map(event => event.idempotency_key), originalKeys);
    assert.equal(storage.items(queueKey).length, 0);
    await second.revoke();
});

test('revocation during delayed attempt persistence prevents network delivery and storage resurrection', async () => {
    const now = Date.parse('2026-10-01T12:00:00Z');
    const memory = createMemoryStorage(() => now);
    const queueKey = 'signals:mobile:delayed-update';
    let releaseUpdate;
    let updateStarted;
    const started = new Promise(resolve => { updateStarted = resolve; });
    const storage = {
        ...memory,
        async updateItems(key, items) {
            updateStarted();
            await new Promise(resolve => { releaseUpdate = resolve; });
            await memory.updateItems(key, items);
        },
    };
    let fetches = 0;
    let sequence = 0;
    const client = await createMobileSignals({
        endpoint: 'https://example.test/batch', writeKey: 'delayed-update',
        consentRevision: 'a'.repeat(64), consentToken: 'b'.repeat(64),
        anonymousId: 'visitor', sessionId: 'session', sessionStartedAt: new Date(now).toISOString(),
        platform: 'android', appVersion: '1.0.0', appBuild: '1', online: () => true, now: () => now,
        identifier: () => 'id-' + ++sequence,
        fetch: async () => {
            fetches++;
            return { ok: true, status: 200, json: async () => ({ receipts: [] }) };
        },
        storage,
    });
    await client.screen('pending');
    const flush = client.flush();
    await started;
    const revoke = client.revoke();
    releaseUpdate();
    await Promise.allSettled([flush, revoke]);
    assert.equal(fetches, 0);
    assert.equal(memory.items(queueKey).length, 0);
    assert.equal(await client.screen('after-revoke'), false);
});

test('concurrent record, flush, suspend and revoke serialize without resurrecting revoked items', async () => {
    const now = Date.parse('2026-10-01T12:00:00Z');
    const storage = createMemoryStorage(() => now);
    const queueKey = 'signals:mobile:concurrent';
    let sequence = 0;
    let resolveFetch;
    let started;
    const fetchStarted = new Promise(resolve => { started = resolve; });
    const client = await createMobileSignals({
        endpoint: 'https://example.test/batch', writeKey: 'concurrent',
        consentRevision: 'a'.repeat(64), consentToken: 'b'.repeat(64),
        anonymousId: 'visitor', sessionId: 'session', sessionStartedAt: new Date(now).toISOString(),
        platform: 'ios', appVersion: '1.0.0', appBuild: '1', online: () => true, now: () => now,
        identifier: () => 'id-' + ++sequence,
        fetch: () => {
            started();
            return new Promise(resolve => { resolveFetch = () => resolve({ ok: true, status: 200, json: async () => ({ receipts: [] }) }); });
        },
        storage,
    });
    await client.screen('first');
    const flush = client.flush();
    await fetchStarted;
    const duringFlush = client.screen('second');
    const revoke = client.revoke();
    resolveFetch();
    await Promise.allSettled([flush, duringFlush, revoke]);
    assert.equal(storage.items(queueKey).length, 0);
    const log = storage.calls.log;
    const lastClear = log.map(entry => entry.op).lastIndexOf('clear');
    assert.ok(lastClear >= 0);
    assert.equal(lastClear, log.length - 1);
    assert.equal(await client.screen('after-revoke'), false);
    assert.equal(storage.items(queueKey).length, 0);

    let suspendSequence = 0;
    const suspendedStorage = createMemoryStorage(() => now);
    const suspendedQueueKey = 'signals:mobile:suspended';
    const suspended = await createMobileSignals({
        endpoint: 'https://example.test/batch', writeKey: 'suspended',
        consentRevision: 'a'.repeat(64), consentToken: 'b'.repeat(64),
        anonymousId: 'visitor', sessionId: 'session', sessionStartedAt: new Date(now).toISOString(),
        platform: 'ios', appVersion: '1.0.0', appBuild: '1', online: () => false, now: () => now,
        identifier: () => 'sid-' + ++suspendSequence,
        fetch: async () => { throw new Error('offline'); },
        storage: suspendedStorage,
    });
    const pendingRecord = suspended.screen('before-suspend');
    const suspend = suspended.suspend();
    await Promise.all([pendingRecord, suspend]);
    assert.equal(suspendedStorage.items(suspendedQueueKey).length, 1);
    assert.equal(await suspended.screen('during-suspension'), false);
    await suspended.revoke();
    assert.equal(suspendedStorage.items(suspendedQueueKey).length, 0);
});
