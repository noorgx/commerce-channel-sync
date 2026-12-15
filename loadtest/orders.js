// Orders arriving on Shopify and TikTok Shop at a fixed rate, through the simulator: it lowers the channel's own stock
// and sends the real signed webhooks to the app, so http_req_duration includes the app's webhook acknowledgement.
//   docker run --rm --network channel-sync_default -e RATE=40 -e DURATION=60s -v ./loadtest:/s grafana/k6:1.4.2 run /s/orders.js
import http from 'k6/http';
import { check } from 'k6';

const SIM = __ENV.SIM || 'http://sim:4010';
const SKUS = (__ENV.SKUS || 'MUG-BLK,MUG-WHT,KETTLE-1,BEANS-ETH,BEANS-COL,GRINDER-M,DRIP-CER,FILT-100').split(',');

export const options = {
  scenarios: { orders: { executor: 'constant-arrival-rate', rate: Number(__ENV.RATE || 40), timeUnit: '1s',
    duration: __ENV.DURATION || '60s', preAllocatedVUs: 50, maxVUs: 200 } },
  thresholds: { http_req_failed: ['rate<0.01'], 'http_req_duration': ['p(95)<1000'], checks: ['rate>0.99'] },
};

export default function () {
  const channel = Math.random() < 0.5 ? 'shopify' : 'tiktok';
  const sku = SKUS[Math.floor(Math.random() * SKUS.length)];
  const r = http.post(`${SIM}/sim/orders`, JSON.stringify({ channel, sku, quantity: 1 }), { headers: { 'content-type': 'application/json' } });
  check(r, { 'order delivered to the app': (res) => res.status === 200 && res.json('ok') === true });
}
