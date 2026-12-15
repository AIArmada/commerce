import assert from 'node:assert/strict';
import test from 'node:test';
import { createHash, randomUUID } from 'node:crypto';
import { registerHooks } from 'node:module';

const databases = new Map();
const keys = new Map();
const requests = [];
const listeners = new Set();
const failures = new Map();
const deleteFailures = new Map();
const secureDeleteFailures = new Map();
const opened = new Map();
const closed = new Map();
const execLog = [];
const runLog = [];
const writeLog = [];
const vacuumLog = [];
const deleteCalls = [];
const keyDeletes = [];
let network = { type: 'wifi', isConnected: true, isInternetReachable: true };

function databaseState(name) {
    if (!databases.has(name)) {
        databases.set(name, { rows: new Map(), tables: new Set() });
    }
    return databases.get(name);
}

const modules = {
    'expo-crypto': {
        CryptoDigestAlgorithm: { SHA256: 'SHA-256' },
        digestStringAsync: async (_, value) => createHash('sha256').update(value).digest('hex'),
        getRandomBytesAsync: async size => new Uint8Array(size).fill(42),
        randomUUID,
    },
    'expo-secure-store': {
        WHEN_UNLOCKED_THIS_DEVICE_ONLY: 1,
        isAvailableAsync: async () => true,
        getItemAsync: async key => keys.get(key) ?? null,
        setItemAsync: async (key, value) => { keys.set(key, value); },
        deleteItemAsync: async (key, options) => {
            keyDeletes.push({ key, options });
            if ((secureDeleteFailures.get(key) ?? 0) > 0) {
                secureDeleteFailures.set(key, secureDeleteFailures.get(key) - 1);
                throw new Error('injected key delete failure');
            }
            keys.delete(key);
        },
    },
    'expo-sqlite': {
        openDatabaseAsync: async name => {
            opened.set(name, (opened.get(name) ?? 0) + 1);
            const state = databaseState(name);
            let isClosed = false;
            let snapshot = null;
            return {
                getFirstAsync: async (sql, ...params) => {
                    assert.equal(isClosed, false);
                    if (sql === 'PRAGMA cipher_version') return { cipher_version: '4' };
                    if (sql.startsWith('SELECT COUNT(*) AS count FROM signals_queue_items WHERE id <> ?')) {
                        let count = 0;
                        for (const row of state.rows.values()) if (row.id !== params[0]) count++;
                        return { count };
                    }
                    throw new Error('unexpected getFirstAsync SQL: ' + sql);
                },
                getAllAsync: async (sql, ...params) => {
                    assert.equal(isClosed, false);
                    if (!sql.startsWith('SELECT id, payload, expires_at, attempts FROM signals_queue_items')) {
                        throw new Error('unexpected getAllAsync SQL: ' + sql);
                    }
                    const [revision, anonymousId, now] = params;
                    return [...state.rows.values()]
                        .filter(row => row.revision === revision && row.anonymous_id === anonymousId && row.expires_at > now)
                        .sort((left, right) => left.created_at - right.created_at || (left.id < right.id ? -1 : left.id > right.id ? 1 : 0))
                        .map(row => ({ id: row.id, payload: row.payload, expires_at: row.expires_at, attempts: row.attempts }));
                },
                execAsync: async sql => {
                    assert.equal(isClosed, false);
                    execLog.push({ name, sql });
                    if (sql.startsWith('PRAGMA key') || sql.startsWith('PRAGMA busy_timeout')) return;
                    if (sql.startsWith('DROP TABLE IF EXISTS signals_queue')) {
                        state.tables.delete('signals_queue');
                        return;
                    }
                    if (sql.startsWith('CREATE TABLE IF NOT EXISTS signals_queue_items')) {
                        state.tables.add('signals_queue_items');
                        return;
                    }
                    if (sql.startsWith('CREATE INDEX IF NOT EXISTS signals_queue_items_order_idx')) return;
                    if (sql === 'BEGIN IMMEDIATE' || sql === 'BEGIN') {
                        snapshot = new Map(state.rows);
                        return;
                    }
                    if (sql === 'COMMIT') {
                        snapshot = null;
                        return;
                    }
                    if (sql === 'ROLLBACK') {
                        if (snapshot) state.rows = new Map(snapshot);
                        snapshot = null;
                        return;
                    }
                    if (sql === 'VACUUM') {
                        vacuumLog.push(name);
                        return;
                    }
                    throw new Error('unexpected execAsync SQL: ' + sql);
                },
                runAsync: async (sql, ...params) => {
                    assert.equal(isClosed, false);
                    runLog.push({ name, sql, params });
                    if (sql.startsWith('DELETE FROM signals_queue_items WHERE revision != ? OR anonymous_id != ? OR expires_at <= ?')) {
                        const [revision, anonymousId, expires] = params;
                        for (const [id, row] of [...state.rows.entries()]) {
                            if (row.revision !== revision || row.anonymous_id !== anonymousId || row.expires_at <= expires) state.rows.delete(id);
                        }
                        return { changes: 1 };
                    }
                    if (sql.startsWith('DELETE FROM signals_queue_items WHERE id IN')) {
                        for (const id of params) state.rows.delete(id);
                        return { changes: params.length };
                    }
                    if (sql === 'DELETE FROM signals_queue_items') {
                        state.rows.clear();
                        return { changes: 1 };
                    }
                    if (sql.startsWith('INSERT INTO signals_queue_items')) {
                        const [id, revision, anonymous_id, payload, attempts, expires_at, created_at] = params;
                        state.rows.set(id, { id, revision, anonymous_id, payload, attempts, expires_at, created_at });
                        writeLog.push({ name, op: 'insert', id });
                        return { changes: 1 };
                    }
                    if (sql.startsWith('UPDATE signals_queue_items SET attempts = ? WHERE id = ?')) {
                        const [attempts, id] = params;
                        const row = state.rows.get(id);
                        if (row) row.attempts = attempts;
                        writeLog.push({ name, op: 'update', id, attempts });
                        return { changes: row ? 1 : 0 };
                    }
                    throw new Error('unexpected runAsync SQL: ' + sql);
                },
                closeAsync: async () => {
                    assert.equal(isClosed, false);
                    if ((failures.get(name) ?? 0) > 0) {
                        failures.set(name, failures.get(name) - 1);
                        throw new Error('injected close failure');
                    }
                    isClosed = true;
                    closed.set(name, (closed.get(name) ?? 0) + 1);
                },
            };
        },
        deleteDatabaseAsync: async name => {
            deleteCalls.push(name);
            if ((deleteFailures.get(name) ?? 0) > 0) {
                deleteFailures.set(name, deleteFailures.get(name) - 1);
                throw new Error('injected delete failure');
            }
            databases.delete(name);
        },
    },
    'expo-application': { nativeApplicationVersion: '1.0.0', nativeBuildVersion: '42' },
    'expo-network': {
        getNetworkStateAsync: async () => network,
        addNetworkStateListener: listener => {
            listeners.add(listener);
            return { remove: () => listeners.delete(listener) };
        },
    },
    'react-native': {
        Platform: { OS: 'ios', isPad: true },
        AppState: { currentState: 'active', addEventListener: () => ({ remove() {} }) },
    },
    'expo/fetch': {
        fetch: async (url, init) => {
            const body = JSON.parse(init.body);
            requests.push({ url, init, body });
            return { ok: true, status: 202, json: async () => ({ receipts: body.events.map((_, index) => ({ index, status: 'pending' })) }) };
        },
    },
};
globalThis.__signalsExpoTestModules = modules;
const hooks = registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === './mobile.js' && context.parentURL?.endsWith('/packages/signals/resources/js/expo.ts')) return nextResolve('./mobile.ts', context);
        if (!Object.hasOwn(modules, specifier)) return nextResolve(specifier, context);
        const source = Object.keys(modules[specifier]).map(key =>
            'export const ' + key + ' = globalThis.__signalsExpoTestModules[' + JSON.stringify(specifier) + '][' + JSON.stringify(key) + '];'
        ).join('\n');
        return { url: 'data:text/javascript,' + encodeURIComponent(source), shortCircuit: true };
    },
});
const { createExpoQueueStorage, createExpoSignals, discardExpoSignals } = await import('../../packages/signals/resources/js/expo.ts');
hooks.deregister();

function options(writeKey) {
    return {
        endpoint: 'https://example.test/collect/browser-batch', writeKey,
        consentRevision: 'a'.repeat(64), consentToken: 'b'.repeat(64),
        anonymousId: 'native-anonymous', sessionId: 'native-session',
        sessionStartedAt: new Date().toISOString(),
        onError: error => { throw error; },
    };
}

function databaseName(writeKey) {
    return 'signals-' + createHash('sha256').update(writeKey).digest('hex') + '.db';
}

function keyName(writeKey) {
    return 'signals.queue.' + createHash('sha256').update(writeKey).digest('hex');
}

function queueItem(id, revision, anonymousId, eventName = 'custom.item') {
    return {
        event: { event_name: eventName, idempotency_key: id, consent_revision: revision, anonymous_id: anonymousId },
        expiresAt: Date.now() + 300000,
        attempts: 0,
    };
}

test('Expo defaults to the explicit native fetch with redirect and credential isolation', async () => {
    const client = await createExpoSignals(options('default-fetch'));
    await client.screen('catalog');
    await client.flush();
    const request = requests.at(-1);
    assert.equal(request.url, 'https://example.test/collect/browser-batch');
    assert.equal(request.init.credentials, 'omit');
    assert.equal(request.init.redirect, 'error');
    assert.equal(new Headers(request.init.headers).get('Origin'), 'https://example.test');
    assert.equal(request.body.events[0].properties.client_platform, 'ipados');
    assert.equal(request.body.events[0].consent_token, 'b'.repeat(64));
    await discardExpoSignals('default-fetch');
});

test('offline changes are unknown and reconnect uses the coarse network category', async () => {
    const client = await createExpoSignals({ ...options('network-kind'), observeNetwork: true });
    network = { type: 'none', isConnected: false, isInternetReachable: false };
    for (const listener of listeners) listener(network);
    network = { type: 'wifi', isConnected: true, isInternetReachable: true };
    for (const listener of listeners) listener(network);
    await client.flush();
    const events = requests.filter(request => request.body.write_key === 'network-kind').flatMap(request => request.body.events);
    assert.deepEqual(events.map(event => event.properties.network_type), ['unknown', 'wifi']);
    await discardExpoSignals('network-kind');
});

test('a failed active lease close blocks collection and discard retries the same connection', async () => {
    const key = 'active-close';
    const name = databaseName(key);
    const client = await createExpoSignals(options(key));
    await client.screen('catalog');
    failures.set(name, 1);
    await assert.rejects(discardExpoSignals(key), /injected close failure/);
    assert.equal(await client.screen('retired'), false);
    await assert.rejects(createExpoSignals(options(key)), /injected close failure/);
    assert.equal(databases.has(name), true);
    assert.equal(keys.has(keyName(key)), true);
    await discardExpoSignals(key);
    assert.equal(databases.has(name), false);
    assert.equal(keys.has(keyName(key)), false);
    assert.equal(opened.get(name), closed.get(name));
    const next = await createExpoSignals(options(key));
    assert.equal(await next.screen('new-context'), true);
    await discardExpoSignals(key);
    assert.equal(databases.has(name), false);
    assert.equal(keys.has(keyName(key)), false);
});

test('restart discard retries a failed close without opening another database', async () => {
    const key = 'restart-close';
    const name = databaseName(key);
    const queueKey = 'signals:mobile:' + key;
    const store = await createExpoQueueStorage(key);
    await store.putItem(queueKey, 'revision', 'visitor', queueItem('saved-1', 'revision', 'visitor', 'custom.saved'));
    await store.close();
    failures.set(name, 1);
    await assert.rejects(discardExpoSignals(key), /injected close failure/);
    assert.equal(databases.has(name), true);
    assert.equal(keys.has(keyName(key)), true);
    const count = opened.get(name);
    await discardExpoSignals(key);
    assert.equal(opened.get(name), count);
    assert.equal(opened.get(name), closed.get(name));
    assert.equal(databases.has(name), false);
    assert.equal(keys.has(keyName(key)), false);
});

test('failed replacement retirement still allows discard to purge the suspended queue', async () => {
    const key = 'suspend-close';
    const name = databaseName(key);
    network = { type: 'none', isConnected: false, isInternetReachable: false };
    const client = await createExpoSignals(options(key));
    await client.screen('catalog');
    assert.equal(databases.has(name), true);
    failures.set(name, 1);
    await assert.rejects(createExpoSignals({ ...options(key), anonymousId: 'next-account' }), /injected close failure/);
    assert.equal(await client.screen('retired'), false);
    await discardExpoSignals(key);
    assert.equal(databases.has(name), false);
    assert.equal(keys.has(keyName(key)), false);
    assert.equal(opened.get(name), closed.get(name));
});

test('queue database uses secure_delete with DELETE journal and per-event rows', async () => {
    const key = 'schema';
    const name = databaseName(key);
    const queueKey = 'signals:mobile:' + key;
    const store = await createExpoQueueStorage(key);
    const sql = execLog.filter(entry => entry.name === name).map(entry => entry.sql).join('\n');
    assert.ok(sql.includes('PRAGMA busy_timeout = 5000; PRAGMA secure_delete = ON; PRAGMA journal_mode = DELETE;'));
    assert.ok(!/journal_mode\s*=\s*WAL/i.test(sql));
    assert.ok(sql.includes('DROP TABLE IF EXISTS signals_queue'));
    assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS signals_queue_items (id TEXT PRIMARY KEY NOT NULL, revision TEXT NOT NULL, anonymous_id TEXT NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, expires_at INTEGER NOT NULL, created_at INTEGER NOT NULL)'));
    assert.ok(sql.includes('CREATE INDEX IF NOT EXISTS signals_queue_items_order_idx ON signals_queue_items (created_at, id)'));
    const revision = 'a'.repeat(64);
    await store.putItem(queueKey, revision, 'visitor', queueItem('one', revision, 'visitor', 'custom.one'));
    await store.putItem(queueKey, revision, 'visitor', queueItem('two', revision, 'visitor', 'custom.two'));
    let loaded = await store.loadItems(queueKey, revision, 'visitor');
    assert.deepEqual(loaded.map(item => item.event.idempotency_key), ['one', 'two']);
    await store.updateItems(queueKey, [{ ...loaded[0], attempts: 2 }]);
    loaded = await store.loadItems(queueKey, revision, 'visitor');
    assert.deepEqual(loaded.map(item => item.attempts), [2, 0]);
    await store.deleteItems(queueKey, ['one']);
    loaded = await store.loadItems(queueKey, revision, 'visitor');
    assert.deepEqual(loaded.map(item => item.event.idempotency_key), ['two']);
    await store.putItem(queueKey, revision, 'visitor', queueItem('three', revision, 'visitor', 'custom.three'));
    assert.equal((await store.loadItems(queueKey, 'b'.repeat(64), 'visitor')).length, 0);
    assert.equal((await store.loadItems(queueKey, revision, 'visitor')).length, 0);
    await store.putItem(queueKey, revision, 'visitor', { ...queueItem('expired', revision, 'visitor', 'custom.expired'), expiresAt: Date.now() - 1 });
    assert.equal((await store.loadItems(queueKey, revision, 'visitor')).length, 0);
    for (let index = 0; index < 200; index++) {
        await store.putItem(queueKey, revision, 'visitor', queueItem('bulk-' + index, revision, 'visitor', 'custom.bulk'));
    }
    await assert.rejects(store.putItem(queueKey, revision, 'visitor', queueItem('overflow', revision, 'visitor', 'custom.overflow')), /storage limit/);
    const huge = queueItem('huge', revision, 'visitor', 'custom.huge');
    huge.event.payload = 'x'.repeat(30000);
    await assert.rejects(store.putItem(queueKey, revision, 'visitor', huge), /storage limit/);
    const beforeEachClear = vacuumLog.length;
    await store.clear(queueKey);
    assert.ok(vacuumLog.slice(beforeEachClear).includes(name));
    assert.equal((await store.loadItems(queueKey, revision, 'visitor')).length, 0);
    await store.close();
    await discardExpoSignals(key);
    assert.equal(databases.has(name), false);
    assert.equal(keys.has(keyName(key)), false);
});

test('clear issues DELETE followed by VACUUM and discard removes database and SecureStore key residue', async () => {
    const key = 'erase';
    const name = databaseName(key);
    const queueKey = 'signals:mobile:' + key;
    const revision = 'a'.repeat(64);
    const store = await createExpoQueueStorage(key);
    await store.putItem(queueKey, revision, 'visitor', queueItem('erase-1', revision, 'visitor', 'custom.erase'));
    const runStart = runLog.length;
    const vacuumStart = vacuumLog.length;
    await store.clear(queueKey);
    const run = runLog.slice(runStart).filter(entry => entry.name === name);
    assert.equal(run[0].sql, 'DELETE FROM signals_queue_items');
    assert.ok(vacuumLog.slice(vacuumStart).includes(name));
    await store.close();
    await discardExpoSignals(key);
    assert.ok(deleteCalls.includes(name));
    assert.ok(keyDeletes.some(entry => entry.key === keyName(key)));
    assert.equal(databases.has(name), false);
    assert.equal(keys.has(keyName(key)), false);
});

test('discard retries database deletion without reopening a connection', async () => {
    const key = 'delete-retry';
    const name = databaseName(key);
    const queueKey = 'signals:mobile:' + key;
    const revision = 'a'.repeat(64);
    const store = await createExpoQueueStorage(key);
    await store.putItem(queueKey, revision, 'visitor', queueItem('retry-1', revision, 'visitor', 'custom.retry'));
    await store.close();
    deleteFailures.set(name, 1);
    await assert.rejects(discardExpoSignals(key), /injected delete failure/);
    assert.equal(databases.has(name), true);
    assert.equal(keys.has(keyName(key)), true);
    const openedCount = opened.get(name);
    await discardExpoSignals(key);
    assert.equal(opened.get(name), openedCount);
    assert.equal(opened.get(name), closed.get(name));
    assert.equal(databases.has(name), false);
    assert.equal(keys.has(keyName(key)), false);
});

test('discard retries SecureStore key deletion after database removal', async () => {
    const key = 'key-retry';
    const name = databaseName(key);
    const store = await createExpoQueueStorage(key);
    await store.close();
    secureDeleteFailures.set(keyName(key), 1);
    await assert.rejects(discardExpoSignals(key), /injected key delete failure/);
    assert.equal(databases.has(name), false);
    assert.equal(keys.has(keyName(key)), true);
    await discardExpoSignals(key);
    assert.equal(keys.has(keyName(key)), false);
    assert.equal(opened.get(name), closed.get(name));
});
