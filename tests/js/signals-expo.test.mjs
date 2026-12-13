import assert from 'node:assert/strict';
import test from 'node:test';
import { createHash, randomUUID } from 'node:crypto';
import { registerHooks } from 'node:module';

const databases = new Map();
const keys = new Map();
const requests = [];
const listeners = new Set();
const failures = new Map();
const opened = new Map();
const closed = new Map();
let network = { type: 'wifi', isConnected: true, isInternetReachable: true };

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
    },
    'expo-sqlite': {
        openDatabaseAsync: async name => {
            opened.set(name, (opened.get(name) ?? 0) + 1);
            let isClosed = false;
            return {
                getFirstAsync: async sql => sql === 'PRAGMA cipher_version' ? { cipher_version: '4' } : databases.has(name) ? { value: databases.get(name) } : null,
                execAsync: async () => {},
                runAsync: async (sql, value) => {
                    assert.equal(isClosed, false);
                    if (sql.startsWith('DELETE')) databases.delete(name);
                    else databases.set(name, value);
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
    await discardExpoSignals(key);
    assert.equal(databases.has(name), false);
    assert.equal(opened.get(name), closed.get(name));
    const next = await createExpoSignals(options(key));
    assert.equal(await next.screen('new-context'), true);
    await discardExpoSignals(key);
});

test('restart discard retries a failed close without opening another database', async () => {
    const key = 'restart-close';
    const name = databaseName(key);
    const store = await createExpoQueueStorage(key);
    await store.setItem('signals:mobile:' + key, 'saved-observations');
    await store.close();
    failures.set(name, 1);
    await assert.rejects(discardExpoSignals(key), /injected close failure/);
    assert.equal(databases.has(name), false);
    const count = opened.get(name);
    await discardExpoSignals(key);
    assert.equal(opened.get(name), count);
    assert.equal(opened.get(name), closed.get(name));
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
    assert.equal(opened.get(name), closed.get(name));
});
