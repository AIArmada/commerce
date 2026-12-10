import { useEffect, useState } from 'react';
import { Text, View, AppState, Platform } from 'react-native';
import * as Crypto from 'expo-crypto';
import * as SQLite from 'expo-sqlite';
import { createExpoQueueStorage } from './sdk/expo';
import { createMobileSignals, attachMobileLifecycle } from './sdk/mobile';

const writeKey = 'native-test-property';
const queueKey = 'signals:mobile:' + writeKey;
const assert = (condition: unknown, message: string) => { if (!condition) throw new Error(message); };

export default function App() {
    const [status, setStatus] = useState('SIGNALS_STARTING');
    useEffect(() => {
        async function exercise() {
            const storage = await createExpoQueueStorage(writeKey);
            const existing = await storage.getItem(queueKey);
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
                    const body = JSON.parse(String(init?.body));
                    for (const event of body.events) received.push(event.idempotency_key);
                    return { ok: true, status: 202, json: async () => ({ receipts: body.events.map((_: unknown, index: number) => ({ index, status: 'pending' })) }) } as Response;
                }) as typeof fetch,
            };
            const client = await createMobileSignals(options);
            if (existing === null) {
                assert(await client.screen('native-screen'), 'offline screen');
                assert(await client.launch(), 'offline launch');
                const saved = await storage.getItem(queueKey);
                assert(saved && JSON.parse(saved).queue.length === 2, 'persisted events');
                assert(!saved!.includes(options.consentToken), 'no persisted token');
                const hash = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, writeKey);
                const raw = await SQLite.openDatabaseAsync('signals-' + hash + '.db', { useNewConnection: true });
                let rejected = false;
                try { await raw.getFirstAsync('SELECT value FROM signals_queue'); } catch { rejected = true; }
                finally { await raw.closeAsync(); }
                assert(rejected, 'unkeyed database must be unreadable');
                await client.suspend();
                await storage.close();
                setStatus('SIGNALS_PHASE_1');
                return;
            }
            const expected = JSON.parse(existing).queue.map((item: { event: { idempotency_key: string } }) => item.event.idempotency_key);
            assert(expected.length === 2, 'restored exactly two events');
            online = true;
            await client.flush();
            assert(JSON.stringify(received) === JSON.stringify(expected), 'restored stable keys');
            assert(await storage.getItem(queueKey) === null, 'acknowledged queue removed');
            online = false;
            assert(await client.screen('old-account'), 'old account event');
            const replacement = await createMobileSignals({ ...options, anonymousId: 'new-anonymous', consentRevision: 'c'.repeat(64) });
            assert(await client.screen('stale') === false, 'old lease disabled');
            await client.revoke();
            assert(await replacement.screen('new-account'), 'new account event');
            const data = JSON.parse((await storage.getItem(queueKey))!);
            assert(data.queue.length === 1 && data.anonymousId === 'new-anonymous', 'isolated queue');
            const detach = attachMobileLifecycle(replacement, AppState, error => setStatus('SIGNALS_FAIL ' + String(error)));
            setStatus('SIGNALS_PHASE_2');
            const timer = setInterval(async () => {
                try {
                    const value = await storage.getItem(queueKey);
                    const names = value ? JSON.parse(value).queue.map((item: { event: { event_name: string } }) => item.event.event_name) : [];
                    if (!names.includes('custom.mobile.background') || !names.includes('custom.mobile.foreground')) return;
                    clearInterval(timer);
                    detach();
                    await replacement.revoke();
                    assert(await storage.getItem(queueKey) === null, 'withdrawal clears native storage');
                    await storage.close();
                    setStatus('SIGNALS_NATIVE_OK');
                } catch (error) { clearInterval(timer); detach(); setStatus('SIGNALS_FAIL ' + String(error)); }
            }, 1000);
        }
        void exercise().catch(error => setStatus('SIGNALS_FAIL ' + String(error)));
    }, []);
    return <View style={{ flex: 1, justifyContent: 'center', alignItems: 'center' }}><Text>{status}</Text></View>;
}
