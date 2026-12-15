import { useEffect, useState } from 'react';
import { Text, View, AppState, Platform } from 'react-native';
import * as Crypto from 'expo-crypto';
import { fetch as expoFetch } from 'expo/fetch';
import * as SQLite from 'expo-sqlite';
import { createExpoQueueStorage, createExpoSignals, discardExpoSignals } from '@aiarmada/signals/expo';
import * as Application from 'expo-application';
import { createMobileSignals, attachMobileLifecycle } from '@aiarmada/signals';

const writeKey = 'native-test-property';
const queueKey = 'signals:mobile:' + writeKey;
const assert = (condition: unknown, message: string) => { if (!condition) throw new Error(message); };

async function verifyNativeRedirectPolicy() {
    const source = 'http://127.0.0.1:8765';
    const target = 'http://127.0.0.1:8766';
    const request = { method: 'POST', credentials: 'omit' as const, redirect: 'error' as const, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ consent_token: 'synthetic-native-probe' }) };
    const seeded = await expoFetch(source + '/seed-cookie', { ...request, credentials: 'include' });
    assert(seeded.status === 200 && (await seeded.json()).ok === true, 'native cookie probe is reachable');
    for (const origin of [source, target]) {
        const response = await expoFetch(origin + '/control', request);
        assert(response.status === 200 && (await response.json()).ok === true, 'native redirect fixture is reachable');
    }
    for (const status of [301, 302, 303, 307, 308]) {
        let rejected = false;
        try { await expoFetch(source + '/redirect/' + status, request); } catch { rejected = true; }
        assert(rejected, 'native fetch must reject HTTP ' + status + ' instead of forwarding the body');
    }
}

async function verifyStorageApi() {
    const key = 'native-storage-probe';
    const probeKey = 'signals:mobile:' + key;
    const revision = 'e'.repeat(64);
    const anonymousId = 'probe-anonymous';
    const storage = await createExpoQueueStorage(key);
    const item = {
        event: { event_name: 'custom.mobile.probe', idempotency_key: 'probe-1', consent_revision: revision, anonymous_id: anonymousId },
        expiresAt: Date.now() + 300000,
        attempts: 0,
    };
    await storage.putItem(probeKey, revision, anonymousId, item);
    const loaded = await storage.loadItems(probeKey, revision, anonymousId);
    assert(loaded.length === 1 && String(loaded[0].event.idempotency_key) === 'probe-1', 'per-event item persisted');
    await storage.clear(probeKey);
    assert((await storage.loadItems(probeKey, revision, anonymousId)).length === 0, 'per-event clear removes rows');
    await storage.close();
    await discardExpoSignals(key);
}

export default function App() {
    const [status, setStatus] = useState('SIGNALS_STARTING');
    useEffect(() => {
        const fail = (error: unknown) => {
            console.error('SIGNALS_FAIL', error);
            setStatus('SIGNALS_FAIL ' + String(error));
        };
        async function exercise() {
            const storage = await createExpoQueueStorage(writeKey);
            const existing = await storage.loadItems(queueKey, 'a'.repeat(64), 'native-anonymous');
            let online = false;
            const received: string[] = [];
            const options = {
                endpoint: 'https://example.invalid/collect/browser-batch', writeKey,
                consentRevision: 'a'.repeat(64), consentToken: 'b'.repeat(64),
                anonymousId: 'native-anonymous', sessionId: 'native-session',
                sessionStartedAt: new Date().toISOString(),
                platform: Platform.OS as 'android' | 'ios',
                appVersion: '1.0.0', appBuild: '1', storage,
                identifier: () => Crypto.randomUUID(), online: () => online,
                fetch: (async (_url: unknown, init?: RequestInit) => {
                    assert(init?.redirect === 'error' && init.credentials === 'omit', 'native redirect and credential policy');
                    assert(new Headers(init?.headers).get('Origin') === 'https://example.invalid', 'native endpoint origin');
                    assert(new Headers(init?.headers).get('Content-Type') === 'application/json', 'native JSON content type');
                    const body = JSON.parse(String(init?.body));
                    for (const event of body.events) received.push(event.idempotency_key);
                    return { ok: true, status: 202, json: async () => ({ receipts: body.events.map((_: unknown, index: number) => ({ index, status: 'pending' })) }) } as Response;
                }) as typeof fetch,
            };
            const client = await createMobileSignals(options);
            if (existing.length === 0) {
                assert(await client.screen('native-screen'), 'offline screen');
                assert(await client.launch(), 'offline launch');
                const saved = await storage.loadItems(queueKey, options.consentRevision, options.anonymousId);
                assert(saved.length === 2, 'persisted events');
                assert(!JSON.stringify(saved).includes(options.consentToken), 'no persisted token');
                const hash = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, writeKey);
                const raw = await SQLite.openDatabaseAsync('signals-' + hash + '.db', { useNewConnection: true });
                let rejected = false;
                try { await raw.getFirstAsync('SELECT payload FROM signals_queue_items'); } catch { rejected = true; }
                finally { await raw.closeAsync(); }
                assert(rejected, 'unkeyed database must be unreadable');
                await client.suspend();
                await storage.close();
                setStatus('SIGNALS_PHASE_1');
                return;
            }
            const expected = existing.map(item => String(item.event.idempotency_key));
            assert(expected.length === 2, 'restored exactly two events');
            online = true;
            await client.flush();
            assert(JSON.stringify(received) === JSON.stringify(expected), 'restored stable keys');
            assert((await storage.loadItems(queueKey, options.consentRevision, options.anonymousId)).length === 0, 'acknowledged queue removed');
            online = false;
            assert(await client.screen('old-account'), 'old account event');
            const replacement = await createMobileSignals({ ...options, anonymousId: 'new-anonymous', consentRevision: 'c'.repeat(64) });
            assert(await client.screen('stale') === false, 'old lease disabled');
            await client.revoke();
            assert(await replacement.screen('new-account'), 'new account event');
            const replacementItems = await storage.loadItems(queueKey, 'c'.repeat(64), 'new-anonymous');
            assert(replacementItems.length === 1 && String(replacementItems[0].event.anonymous_id) === 'new-anonymous', 'isolated queue');
            const detach = attachMobileLifecycle(replacement, AppState, fail);
            setStatus('SIGNALS_PHASE_2');
            const timer = setInterval(async () => {
                try {
                    const items = await storage.loadItems(queueKey, 'c'.repeat(64), 'new-anonymous');
                    const names = items.map(item => item.event.event_name);
                    if (!names.includes('custom.mobile.background') || !names.includes('custom.mobile.foreground')) return;
                    clearInterval(timer);
                    detach();
                    await replacement.revoke();
                    assert((await storage.loadItems(queueKey, 'c'.repeat(64), 'new-anonymous')).length === 0, 'withdrawal clears native storage');
                    await storage.close();
                    const wrapperKey = 'native-wrapper-property';
                    const wrapperQueueKey = 'signals:mobile:' + wrapperKey;
                    const wrapperOptions = {
                        endpoint: options.endpoint, writeKey: wrapperKey,
                        consentRevision: options.consentRevision, consentToken: options.consentToken,
                        anonymousId: 'wrapper-account', sessionId: 'wrapper-session', sessionStartedAt: options.sessionStartedAt,
                        fetch: (async () => ({ ok: false, status: 503 } as Response)) as typeof fetch,
                        onError: fail,
                    };
                    const wrapper = await createExpoSignals(wrapperOptions);
                    assert(await wrapper.screen('wrapper-screen'), 'native wrapper accepts screen');
                    const wrapperStore = await createExpoQueueStorage(wrapperKey);
                    const persisted = await wrapperStore.loadItems(wrapperQueueKey, wrapperOptions.consentRevision, 'wrapper-account');
                    assert(persisted.length === 1, 'wrapper persisted item');
                    const properties = persisted[0].event.properties as { client_platform: string; app_version: string; app_build: string };
                    assert(properties.client_platform === (Platform.OS === 'ios' && Platform.isPad ? 'ipados' : Platform.OS), 'native platform metadata');
                    assert(properties.app_version === Application.nativeApplicationVersion, 'native app version metadata');
                    assert(properties.app_build === Application.nativeBuildVersion, 'native build metadata');
                    const next = await createExpoSignals({ ...wrapperOptions, anonymousId: 'wrapper-next', consentRevision: 'd'.repeat(64) });
                    assert(await wrapper.screen('retired-wrapper') === false, 'previous wrapper retired');
                    await wrapper.revoke();
                    assert(await next.screen('next-screen'), 'new wrapper accepts screen');
                    const nextItems = await wrapperStore.loadItems(wrapperQueueKey, 'd'.repeat(64), 'wrapper-next');
                    assert(nextItems.length === 1 && String(nextItems[0].event.anonymous_id) === 'wrapper-next', 'wrapper account isolation');
                    const probe = {
                        event: { event_name: 'custom.mobile.probe', idempotency_key: 'wrapper-probe', consent_revision: 'd'.repeat(64), anonymous_id: 'wrapper-next' },
                        expiresAt: Date.now() + 300000,
                        attempts: 0,
                    };
                    await wrapperStore.putItem(wrapperQueueKey, 'd'.repeat(64), 'wrapper-next', probe);
                    assert((await wrapperStore.loadItems(wrapperQueueKey, 'd'.repeat(64), 'wrapper-next')).length === 2, 'wrapper single item write');
                    await wrapperStore.clear(wrapperQueueKey);
                    assert((await wrapperStore.loadItems(wrapperQueueKey, 'd'.repeat(64), 'wrapper-next')).length === 0, 'wrapper clear removes rows');
                    await wrapperStore.putItem(wrapperQueueKey, 'd'.repeat(64), 'wrapper-next', { ...probe, event: { ...probe.event, idempotency_key: 'discard-probe' } });
                    await wrapperStore.close();
                    await discardExpoSignals(wrapperKey);
                    assert(await next.screen('after-discard') === false, 'discard disables active lease');
                    const fresh = await createExpoQueueStorage(wrapperKey);
                    assert((await fresh.loadItems(wrapperQueueKey, wrapperOptions.consentRevision, 'wrapper-account')).length === 0, 'discard leaves empty queue');
                    await fresh.putItem(wrapperQueueKey, 'd'.repeat(64), 'wrapper-next', { ...probe, event: { ...probe.event, idempotency_key: 'restart-probe' } });
                    await fresh.close();
                    await discardExpoSignals(wrapperKey);
                    const afterRestart = await createExpoQueueStorage(wrapperKey);
                    assert((await afterRestart.loadItems(wrapperQueueKey, 'd'.repeat(64), 'wrapper-next')).length === 0, 'restart retirement removes queue without initializing a client');
                    await afterRestart.close();
                    await discardExpoSignals(wrapperKey);
                    await verifyStorageApi();
                    await verifyNativeRedirectPolicy();
                    setStatus('SIGNALS_NATIVE_OK');
                } catch (error) { clearInterval(timer); detach(); fail(error); }
            }, 1000);
        }
        void exercise().catch(fail);
    }, []);
    return <View style={{ flex: 1, justifyContent: 'center', alignItems: 'center' }}><Text>{status}</Text></View>;
}
