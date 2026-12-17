import assert from 'node:assert/strict';
import { createInterface } from 'node:readline';
import { createMobileSignals } from '../../packages/signals/resources/js/mobile.ts';

const lines = createInterface({ input: process.stdin })[Symbol.asyncIterator]();
const read = async () => JSON.parse((await lines.next()).value);
const rows = new Map();
let sequence = 0;
const storage = {
    async loadItems() { return [...rows.values()]; },
    async putItem(key, revision, anonymousId, item) { rows.set(item.event.idempotency_key, item); },
    async updateItems(key, items) { for (const item of items) rows.set(item.event.idempotency_key, item); },
    async deleteItems(key, ids) { for (const id of ids) rows.delete(id); },
    async clear() { rows.clear(); },
};

for (const [index, grant] of (await read()).entries()) {
    let online = false;
    const client = await createMobileSignals({
        ...grant, storage, platform: 'android', appVersion: '1.0.0', appBuild: '42',
        endpoint: 'https://localhost/api/signals/collect/browser-batch',
        sessionId: 'session-' + sequence, sessionStartedAt: new Date().toISOString(),
        identifier: () => 'native-' + ++sequence, online: () => online,
        fetch: async (url, init) => {
            assert.equal(init.method, 'POST');
            console.log(JSON.stringify({ url, headers: Object.fromEntries(init.headers), body: JSON.parse(init.body) }));
            const response = await read();
            return Response.json(response.body, { status: response.status });
        },
    });
    assert.equal(await client.screen('catalog'), true);
    assert.equal(rows.size, 1);
    online = true;
    await client.flush();
    assert.equal(rows.size, 0);
    online = false;
    assert.equal(await client.screen('offline'), index !== 0);
    assert.equal(rows.size, index === 0 ? 0 : 1);
    await client.revoke();
    assert.equal(rows.size, 0);
    assert.equal(await client.screen('retired'), false);
}
