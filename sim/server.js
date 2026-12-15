// Channel simulator: the Shopify Admin GraphQL, TikTok Shop Open API and Amazon SP-API calls the sync makes,
// with each provider's documented rules (signatures, rate limits, compare-and-swap, per-SKU errors) and their
// webhooks back to the app. It keeps its own channel stock and lowers it on orders, as the real channels do.
// Every refused call is counted, so "stays within the rate limits" is a number, not a claim.
import crypto from 'node:crypto';
import Fastify from 'fastify';

const cfg = {
  appUrl: process.env.APP_URL ?? 'http://app:8000',
  shopify: { token: process.env.SHOPIFY_ACCESS_TOKEN ?? 'shpat_local_only', secret: process.env.SHOPIFY_WEBHOOK_SECRET ?? 'shpss_local_only',
    bucket: Number(process.env.SHOPIFY_BUCKET_POINTS ?? 2000), restore: Number(process.env.SHOPIFY_RESTORE_PER_SECOND ?? 100) },
  tiktok: { appKey: process.env.TIKTOK_APP_KEY ?? 'local_app_key', appSecret: process.env.TIKTOK_APP_SECRET ?? 'local_app_secret',
    token: process.env.TIKTOK_ACCESS_TOKEN ?? 'TTP_local_only', qps: Number(process.env.TIKTOK_QPS ?? 10), throttleCode: 36009004 },
  amazon: { patchRps: Number(process.env.AMAZON_PATCH_RPS ?? 5), patchBurst: Number(process.env.AMAZON_PATCH_BURST ?? 5),
    searchRps: Number(process.env.AMAZON_SEARCH_RPS ?? 0.0056), searchBurst: Number(process.env.AMAZON_SEARCH_BURST ?? 20) },
};

// ---------- token buckets (same model as the providers document) ----------
const bucket = (capacity, rate) => ({ capacity, rate, tokens: capacity, at: Date.now() });
function take(b, cost = 1) {
  const now = Date.now();
  b.tokens = Math.min(b.capacity, b.tokens + ((now - b.at) * b.rate) / 1000);
  b.at = now;
  if (b.tokens < cost) return false;
  b.tokens -= cost;
  return true;
}

// ---------- state ----------
let state;
function reset() {
  state = {
    stock: { shopify: {}, tiktok: {}, amazon: {} },   // external id -> { sku, available }
    idempotency: new Map(),                          // Shopify @idempotent keys
    orders: { tiktok: {}, amazon: {} },
    buckets: {
      shopify: bucket(cfg.shopify.bucket, cfg.shopify.restore),
      tiktok: bucket(cfg.tiktok.qps, cfg.tiktok.qps),
      amazonPatch: bucket(cfg.amazon.patchBurst, cfg.amazon.patchRps),
      amazonSearch: bucket(cfg.amazon.searchBurst, cfg.amazon.searchRps),
    },
    faults: { throttleUntil: {}, errorRate: {} },
    stats: { calls: {}, throttled: {}, rejected: {}, webhooks: { sent: 0, failed: 0 }, lastSetAt: {} },
    seq: 1000,
  };
}
reset();
const count = (kind, key) => { state.stats[kind][key] = (state.stats[kind][key] ?? 0) + 1; };
const storm = (ch) => (state.faults.throttleUntil[ch] ?? 0) > Date.now();
const flaky = (ch) => Math.random() < (state.faults.errorRate[ch] ?? 0);

// ---------- webhooks back to the app ----------
async function deliver(path, body, headers) {
  try {
    const r = await fetch(cfg.appUrl + path, { method: 'POST', headers: { 'content-type': 'application/json', ...headers }, body });
    if (!r.ok) throw new Error(`status ${r.status}`);
    state.stats.webhooks.sent++;
  } catch {
    state.stats.webhooks.failed++;
  }
}
function shopifyWebhook(topic, payload) {
  const body = JSON.stringify(payload);
  const hmac = crypto.createHmac('sha256', cfg.shopify.secret).update(body).digest('base64');
  return deliver('/webhooks/shopify', body, { 'x-shopify-hmac-sha256': hmac, 'x-shopify-topic': topic, 'x-shopify-webhook-id': crypto.randomUUID(),
    'x-shopify-event-id': crypto.randomUUID(), 'x-shopify-shop-domain': 'demo.myshopify.com', 'x-shopify-api-version': '2026-10' });
}
// TikTok ids are int64 JSON numbers, larger than JavaScript can hold exactly (2^53). Ids are kept as strings and
// written as bare digits, so the app receives the exact number TikTok would send.
const int64 = (digits) => `__INT64__${digits}`;
function tiktokWebhook(type, data) {
  const body = JSON.stringify({ type, tts_notification_id: String(++state.seq) + crypto.randomInt(1e6), shop_id: '7494049642642441621',
    timestamp: Math.floor(Date.now() / 1000), data }).replace(/"__INT64__(\d+)"/g, '$1');
  const sig = crypto.createHmac('sha256', cfg.tiktok.appSecret).update(cfg.tiktok.appKey + body).digest('hex');
  return deliver('/webhooks/tiktok', body, { authorization: sig });
}

const app = Fastify({ logger: false, bodyLimit: 1_048_576 });
app.addContentTypeParser('application/json', { parseAs: 'string' }, (req, body, done) => { req.rawBody = body; try { done(null, body ? JSON.parse(body) : {}); } catch (e) { done(e); } });
app.addContentTypeParser('application/x-www-form-urlencoded', { parseAs: 'string' }, (req, body, done) => done(null, Object.fromEntries(new URLSearchParams(body))));

// ---------- Shopify Admin GraphQL 2026-10 ----------
app.post('/shopify/admin/api/2026-10/graphql.json', async (req, reply) => {
  if (req.headers['x-shopify-access-token'] !== cfg.shopify.token) return reply.code(401).send({ errors: 'Invalid API key or access token' });
  const { query = '', variables = {} } = req.body;
  const cost = query.includes('inventorySetQuantities') ? 10 : 2;
  const b = state.buckets.shopify;
  count('calls', 'shopify');
  const costExt = (actual) => ({ cost: { requestedQueryCost: cost, actualQueryCost: actual,
    throttleStatus: { maximumAvailable: b.capacity, currentlyAvailable: Math.floor(b.tokens), restoreRate: b.rate } } });
  if (storm('shopify') || !take(b, cost)) {
    count('throttled', 'shopify');
    return { errors: [{ message: 'Throttled', extensions: { code: 'THROTTLED', documentation: 'https://shopify.dev/api/usage/rate-limits' } }], extensions: costExt(null) };
  }
  if (flaky('shopify')) return reply.code(502).send({ errors: 'Bad gateway' });

  if (query.includes('inventorySetQuantities')) {
    const key = variables.idempotencyKey;
    if (!key) return { errors: [{ message: '@idempotent key is required for this mutation since 2026-04' }], extensions: costExt(cost) };
    if (state.idempotency.has(key)) return state.idempotency.get(key);   // same key: same answer, applied once
    const q = variables.input.quantities[0];
    const item = state.stock.shopify[q.inventoryItemId];
    if (!item) return { data: { inventorySetQuantities: { inventoryAdjustmentGroup: null, userErrors: [{ code: 'INVALID_INVENTORY_ITEM', field: ['input'], message: 'not found' }] } }, extensions: costExt(cost) };
    if (!('changeFromQuantity' in q)) return { errors: [{ message: 'changeFromQuantity is required since 2026-04' }], extensions: costExt(cost) };
    let result;
    if (q.changeFromQuantity !== null && q.changeFromQuantity !== item.available) {
      result = { data: { inventorySetQuantities: { inventoryAdjustmentGroup: null,
        userErrors: [{ code: 'CHANGE_FROM_QUANTITY_STALE', field: ['input', 'quantities', '0', 'changeFromQuantity'], message: 'The quantity has changed' }] } }, extensions: costExt(cost) };
    } else {
      const delta = q.quantity - item.available;
      item.available = q.quantity;
      state.stats.lastSetAt[`shopify:${item.sku}`] = Date.now();
      result = { data: { inventorySetQuantities: { inventoryAdjustmentGroup: { changes: [{ name: 'available', delta, quantityAfterChange: q.quantity }] }, userErrors: [] } }, extensions: costExt(cost) };
    }
    state.idempotency.set(key, result);
    return result;
  }
  if (query.includes('inventoryItem')) {
    const item = state.stock.shopify[variables.item];
    return { data: { inventoryItem: item ? { inventoryLevel: { quantities: [{ name: 'available', quantity: item.available }] } } : null }, extensions: costExt(cost) };
  }
  return { errors: [{ message: 'query not supported by the simulator' }] };
});

// ---------- TikTok Shop Open API ----------
function tiktokAuth(req) {
  const url = new URL(req.url, 'http://sim');
  const path = url.pathname.replace(/^\/tiktok/, '');
  const params = Object.fromEntries(url.searchParams);
  const sign = params.sign;
  delete params.sign; delete params.access_token;
  const base = Object.keys(params).sort().map((k) => k + params[k]).join('');
  const body = req.method === 'GET' ? '' : (req.rawBody ?? '');
  const expected = crypto.createHmac('sha256', cfg.tiktok.appSecret).update(cfg.tiktok.appSecret + path + base + body + cfg.tiktok.appSecret).digest('hex');
  if (params.app_key !== cfg.tiktok.appKey || sign !== expected) return { code: 106001, message: 'Invalid signature' };
  if (Math.abs(Date.now() / 1000 - Number(params.timestamp)) > 300) return { code: 106002, message: 'Timestamp expired' };
  if (req.headers['x-tts-access-token'] !== cfg.tiktok.token) return { code: 105002, message: 'Invalid access token' };
  return null;
}
function tiktokGate(req) {
  count('calls', 'tiktok');
  const bad = tiktokAuth(req);
  if (bad) return bad;
  if (storm('tiktok') || !take(state.buckets.tiktok)) { count('throttled', 'tiktok'); return { code: cfg.tiktok.throttleCode, message: 'Request too frequent' }; }
  return null;
}
app.post('/tiktok/product/202309/products/:productId/inventory/update', async (req, reply) => {
  const gate = tiktokGate(req);
  if (gate) return { ...gate, request_id: crypto.randomUUID() };
  if (flaky('tiktok')) return reply.code(503).send({ code: 1, message: 'service unavailable' });
  const errors = [];
  for (const sku of req.body.skus ?? []) {
    const item = state.stock.tiktok[sku.id];
    for (const inv of sku.inventory ?? []) {
      if (!item || item.warehouse !== inv.warehouse_id) {
        errors.push({ code: 12052990, message: 'Batch update inventory error.', detail: { sku_id: sku.id, extra_errors: [{ warehouse_id: inv.warehouse_id, code: 12052097, message: 'The warehouse does not exist' }] } });
        count('rejected', 'tiktok');
        continue;
      }
      item.available = inv.quantity;
      state.stats.lastSetAt[`tiktok:${item.sku}`] = Date.now();
    }
  }
  return { code: 0, message: 'Success', request_id: crypto.randomUUID(), data: errors.length ? { errors } : {} };
});
app.get('/tiktok/order/202507/orders', async (req) => {
  const gate = tiktokGate(req);
  if (gate) return gate;
  const ids = String(req.query.ids ?? '').split(',');
  return { code: 0, message: 'Success', data: { orders: ids.map((id) => state.orders.tiktok[id]).filter(Boolean) } };
});

// ---------- Amazon SP-API ----------
app.post('/amazon/auth/o2/token', async (req, reply) => {
  if (req.body.grant_type !== 'refresh_token' || !req.body.refresh_token) return reply.code(400).send({ error: 'invalid_grant' });
  return { access_token: 'Atza|sim-' + crypto.randomUUID(), token_type: 'bearer', expires_in: 3600 };
});
const amazonAuthed = (req) => String(req.headers['x-amz-access-token'] ?? '').startsWith('Atza|sim-');
app.patch('/amazon/listings/2021-08-01/items/:sellerId/:sku', async (req, reply) => {
  count('calls', 'amazon');
  if (!amazonAuthed(req)) return reply.code(403).send({ errors: [{ code: 'Unauthorized', message: 'Access to requested resource is denied.' }] });
  reply.header('x-amzn-RateLimit-Limit', String(cfg.amazon.patchRps));
  if (storm('amazon') || !take(state.buckets.amazonPatch)) { count('throttled', 'amazon'); return reply.code(429).send({ errors: [{ code: 'QuotaExceeded', message: 'You exceeded your quota for the requested resource.' }] }); }
  if (flaky('amazon')) return reply.code(500).send({ errors: [{ code: 'InternalFailure' }] });
  const { productType, patches } = req.body ?? {};
  const p = patches?.[0];
  const v = p?.value?.[0];
  if (!req.query.marketplaceIds || !productType || p?.path !== '/attributes/fulfillment_availability' || v?.fulfillment_channel_code !== 'DEFAULT' || !Number.isInteger(v?.quantity)) {
    count('rejected', 'amazon');
    return { sku: req.params.sku, status: 'INVALID', submissionId: crypto.randomUUID(), issues: [{ code: '90220', message: 'fulfillment_availability quantity is required', severity: 'ERROR' }] };
  }
  const item = state.stock.amazon[decodeURIComponent(req.params.sku)];
  if (!item) return reply.code(404).send({ errors: [{ code: 'NotFound', message: 'SKU not found' }] });
  item.available = v.quantity;
  state.stats.lastSetAt[`amazon:${item.sku}`] = Date.now();
  return { sku: req.params.sku, status: 'ACCEPTED', submissionId: crypto.randomUUID(), issues: [] };
});
app.get('/amazon/orders/2026-01-01/orders', async (req, reply) => {
  count('calls', 'amazonSearch');
  if (!amazonAuthed(req)) return reply.code(403).send({ errors: [{ code: 'Unauthorized' }] });
  if (!take(state.buckets.amazonSearch)) { count('throttled', 'amazonSearch'); return reply.code(429).send({ errors: [{ code: 'QuotaExceeded' }] }); }
  const since = req.query.lastUpdatedAfter ? Date.parse(req.query.lastUpdatedAfter) : 0;
  const all = Object.values(state.orders.amazon).filter((o) => Date.parse(o.lastUpdatedTime) > since).sort((a, b) => a.lastUpdatedTime.localeCompare(b.lastUpdatedTime));
  const start = Number(req.query.paginationToken ?? 0);
  const size = Number(req.query.maxResultsPerPage ?? 100);
  const page = all.slice(start, start + size);
  return { orders: page, pagination: start + size < all.length ? { nextToken: String(start + size) } : {}, lastUpdatedBefore: new Date().toISOString() };
});

// ---------- simulator controls (not part of any provider API) ----------
app.get('/sim/health', async () => ({ ok: true }));
app.post('/sim/reset', async () => { reset(); return { ok: true }; });
// listings: [{ channel, id, sku, available, warehouse? }]
app.post('/sim/seed', async (req) => {
  for (const l of req.body.listings ?? []) state.stock[l.channel][l.id] = { sku: l.sku, available: l.available, warehouse: l.warehouse };
  return { ok: true };
});
app.post('/sim/faults', async (req) => {
  const { channel, throttleSeconds = 0, errorRate } = req.body;
  if (throttleSeconds) state.faults.throttleUntil[channel] = Date.now() + throttleSeconds * 1000;
  if (errorRate !== undefined) state.faults.errorRate[channel] = errorRate;
  return { ok: true };
});
const bySku = (channel, sku) => Object.entries(state.stock[channel]).find(([, v]) => v.sku === sku);
// A customer buys on a channel: the channel lowers its own stock, then tells the app the way it really would.
app.post('/sim/orders', async (req) => {
  const { channel, sku, quantity = 1 } = req.body;
  const found = bySku(channel, sku);
  if (!found) return { ok: false, error: `no ${channel} listing for ${sku}` };
  const [extId, item] = found;
  item.available -= quantity;
  const id = String(++state.seq) + String(crypto.randomInt(1e6)).padStart(6, '0');
  const now = new Date();
  if (channel === 'shopify') {
    await shopifyWebhook('orders/create', { id: Number(id), name: `#${id}`, updated_at: now.toISOString(), created_at: now.toISOString(), cancelled_at: null,
      financial_status: 'paid', fulfillment_status: null, line_items: [{ sku, quantity }] });
    await shopifyWebhook('inventory_levels/update', { inventory_item_id: Number(extId.split('/').pop()), location_id: 1, available: item.available, updated_at: now.toISOString() });
  } else if (channel === 'tiktok') {
    state.orders.tiktok[id] = { id, status: 'AWAITING_SHIPMENT', update_time: Math.floor(now / 1000), line_items: Array.from({ length: quantity }, (_, i) => ({ id: `${id}-${i}`, sku_id: extId, seller_sku: sku })) };
    await tiktokWebhook(71, { event_id: `ev-${id}`, sku_id: int64(extId), change_detail: [{ idempotency_key: `ch-${id}`, trigger_source: 'order_created', available_quantity_delta: -quantity }] });
    await tiktokWebhook(1, { order_id: id, order_status: 'AWAITING_SHIPMENT', is_on_hold_order: false, update_time: Math.floor(now / 1000) });
  } else {
    state.orders.amazon[id] = { orderId: id, createdTime: now.toISOString(), lastUpdatedTime: now.toISOString(), fulfillment: { fulfillmentStatus: 'UNSHIPPED', fulfilledBy: 'MERCHANT' },
      orderItems: [{ orderItemId: `${id}-1`, quantityOrdered: quantity, product: { sellerSku: sku } }] };
  }
  return { ok: true, id };
});
// Someone edits stock directly on the channel.
app.post('/sim/adjust', async (req) => {
  const { channel, sku, delta } = req.body;
  const found = bySku(channel, sku);
  if (!found) return { ok: false };
  const [extId, item] = found;
  item.available += delta;
  if (channel === 'shopify') await shopifyWebhook('inventory_levels/update', { inventory_item_id: Number(extId.split('/').pop()), location_id: 1, available: item.available, updated_at: new Date().toISOString() });
  if (channel === 'tiktok') await tiktokWebhook(71, { event_id: `ev-adj-${++state.seq}`, sku_id: int64(extId), change_detail: [{ idempotency_key: `adj-${state.seq}`, trigger_source: 'manual_adjustment', available_quantity_delta: delta }] });
  return { ok: true, available: item.available };
});
app.get('/sim/state', async () => ({ stock: state.stock, stats: state.stats }));

app.listen({ host: '0.0.0.0', port: Number(process.env.PORT ?? 4010) }).then(() => console.log('channel simulator on :4010'));
export default app;
