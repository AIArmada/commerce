import { createSignalsTransport, type QueuedSignal } from './transport.js';

export interface SecureQueueStorage {
    getItem(key: string): Promise<string | null>;
    setItem(key: string, value: string): Promise<void>;
    removeItem(key: string): Promise<void>;
}

export interface MobileSignalsOptions {
    endpoint: string;
    writeKey: string;
    consentRevision: string;
    consentToken: string;
    anonymousId: string;
    sessionId: string;
    sessionStartedAt: string;
    platform: 'ios' | 'android';
    appVersion: string;
    appBuild: string;
    storage: SecureQueueStorage;
    identifier: () => string | null;
    fetch: typeof fetch;
    onStorageError?: (error: unknown) => void;
}

export async function createMobileSignals(options: MobileSignalsOptions) {
    if (!/^https:\/\//i.test(options.endpoint) || !/^[a-f0-9]{64}$/.test(options.consentRevision) || !/^[a-f0-9]{64}$/.test(options.consentToken)) {
        throw new Error('Mobile telemetry requires HTTPS and an active host consent grant.');
    }

    const key = 'signals:mobile:' + options.writeKey;
    const stored = await options.storage.getItem(key);
    let initialQueue: QueuedSignal[] = [];
    if (stored !== null) {
        try {
            const record = JSON.parse(stored);
            if (record.revision === options.consentRevision && Array.isArray(record.queue)) initialQueue = record.queue;
        } catch { /* invalid local data is discarded */ }
    }

    let active = true;
    let persistence = Promise.resolve();
    let failure: unknown = null;
    const save = (queue: QueuedSignal[]) => {
        persistence = persistence.catch(() => {}).then(async () => {
            try {
                if (queue.length && active) {
                    await options.storage.setItem(key, JSON.stringify({ revision: options.consentRevision, queue }));
                } else {
                    await options.storage.removeItem(key);
                }
                failure = null;
            } catch (error) {
                failure = error;
                options.onStorageError?.(error);
            }
        });
    };
    const transport = createSignalsTransport({
        endpoint: options.endpoint, writeKey: options.writeKey, consentRevision: options.consentRevision,
        consentToken: () => active ? options.consentToken : null,
        fetch: options.fetch, identifier: options.identifier, now: Date.now,
        schedule: setTimeout, cancel: clearTimeout,
        initialQueue, onQueueChanged: save, onConsentDenied: () => { active = false; save([]); },
    });

    async function track(name: string, properties: Record<string, unknown> = {}, category = 'engagement') {
        if (!active) return false;
        const queued = transport.enqueue({
            event_name: name, event_category: category, occurred_at: new Date().toISOString(),
            anonymous_id: options.anonymousId, session_identifier: options.sessionId,
            session_started_at: options.sessionStartedAt, os: options.platform, device_type: 'mobile',
            properties: { ...properties, client_origin: 'mobile', client_platform: options.platform, app_version: options.appVersion, app_build: options.appBuild },
        });
        await persistence;
        if (failure !== null) throw failure;
        return queued;
    }

    async function revoke() {
        active = false;
        transport.clear();
        await persistence;
        if (failure !== null) throw failure;
    }

    return Object.freeze({
        track,
        launch: () => track('custom.mobile.launch'),
        screen: (screen: string) => track('custom.mobile.screen', { screen }, 'screen_view'),
        foreground: () => track('custom.mobile.foreground'),
        background: async () => { await track('custom.mobile.background'); await transport.flush(); },
        flush: async () => { await transport.flush(); await persistence; if (failure !== null) throw failure; },
        revoke,
    });
}
