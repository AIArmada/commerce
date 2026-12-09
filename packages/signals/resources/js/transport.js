function createSignalsTransport(options) {
  var queue = [];
  var timer = null;
  var controller = null;
  var running = null;
  var inFlight = 0;
  var closed = false;
  var encoder = new TextEncoder();
  var terminal = new Set(['pending', 'processed', 'discarded', 'quarantined', 'rejected']);

  function schedule(delay) {
    if (closed || timer !== null || running || !queue.length) return;
    timer = options.schedule(function () {
      timer = null;
      flush();
    }, delay);
  }

  function envelope(items) {
    return JSON.stringify({ write_key: options.writeKey, events: items.map(function (item) { return item.event; }) });
  }

  function enqueue(data) {
    if (closed || queue.length + inFlight >= 200 || !data || typeof data.event_name !== 'string') return false;
    var key = options.identifier();
    if (!key) return false;
    try {
      var event = JSON.parse(JSON.stringify(data));
      delete event.write_key;
      delete event.consent_token;
      event.consent_revision = options.consentRevision;
      event.idempotency_key = key;
      if (encoder.encode(JSON.stringify(event)).length > 24000) return false;
      queue.push({ event: event, expiresAt: options.now() + 300000, attempts: 0 });
      schedule(500);
      return true;
    } catch (error) {
      return false;
    }
  }

  function flush() {
    if (timer !== null) { options.cancel(timer); timer = null; }
    if (closed || running) return running || Promise.resolve();
    queue = queue.filter(function (item) { return item.expiresAt > options.now() && item.attempts < 6; });
    if (!queue.length) return Promise.resolve();
    var selected = [];
    while (queue.length && selected.length < 20) {
      if (encoder.encode(envelope(selected.concat(queue[0]))).length > 60000) break;
      selected.push(queue.shift());
    }
    if (!selected.length) { queue.shift(); schedule(500); return Promise.resolve(); }
    selected.forEach(function (item) { item.attempts++; });
    inFlight = selected.length;
    controller = new AbortController();
    var retry = selected;
    running = Promise.resolve().then(function () {
      if (closed) return null;
      return options.fetch(options.endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: envelope(selected),
        credentials: 'same-origin',
        keepalive: true,
        signal: controller.signal
      });
    }).then(function (response) {
      if (!response || closed) return;
      if (!response.ok) {
        if (response.status >= 400 && response.status < 500 && response.status !== 429) retry = [];
        return;
      }
      return response.json().then(function (data) {
        if (!data || !Array.isArray(data.receipts)) return;
        var statuses = new Map();
        data.receipts.forEach(function (receipt) {
          if (receipt && Number.isInteger(receipt.index) && receipt.index >= 0 && receipt.index < selected.length && terminal.has(receipt.status)) {
            statuses.set(receipt.index, receipt);
          }
        });
        if (Array.from(statuses.values()).some(function (receipt) { return receipt.code === 'consent_denied'; })) {
          clear();
          if (typeof options.onConsentDenied === 'function') options.onConsentDenied();
          retry = [];
          return;
        }
        retry = selected.filter(function (item, index) { return !statuses.has(index); });
      });
    }).catch(function () {}).finally(function () {
      inFlight = 0;
      controller = null;
      running = null;
      if (closed) return;
      retry = retry.filter(function (item) { return item.expiresAt > options.now() && item.attempts < 6; });
      queue = retry.concat(queue);
      var delay = retry.length ? Math.min(30000, 1000 * Math.pow(2, retry[0].attempts - 1)) : 500;
      schedule(delay);
    });
    return running;
  }

  function clear() {
    closed = true;
    queue = [];
    if (timer !== null) { options.cancel(timer); timer = null; }
    if (controller) controller.abort();
  }

  return Object.freeze({ enqueue: enqueue, flush: flush, clear: clear });
}
