# Multichannel Stock & Order Sync: Shopify, TikTok Shop, Amazon

Showcase project (not client work). One warehouse ledger feeding three sales channels: orders from every channel
reserve the same stock, and every change goes back out to each channel within seconds, inside each provider's rate
limits. Stock edits made on a channel's own admin are either put back or applied, per channel rule.

Laravel 13 · PHP 8.5 · Octane (FrankenPHP) · Horizon · MySQL 8.4 · Valkey 8 · Filament 5 · Pest · Node simulator · k6 · Prometheus + Grafana · Terraform (AWS)

![Stock levels across the three channels](docs/screenshots/05-stock.png)

## Results

Measured on the local compose stack against the channel simulator (rules and limits copied from the 2026 API docs).

| What | Number |
|---|---|
| Oversell | 120 simultaneous orders across 3 channels: 237 of 237 units reserved, **0 oversold**, each order stored once |
| Load | 40 orders/s for 60 s (2,401 orders): **0 deadlocks, 0 failed jobs, 0 refused calls**, drained 5.4 s after the last order |
| Propagation p95 | Shopify 1.84 s, TikTok 1.90 s, Amazon 2.55 s (stock change to channel accepted) |
| Webhook ack | k6 p95 57 to 66 ms, 0 failed |
| Channel calls in that run | Shopify 1,016, TikTok 500 (batch fetch, 50 orders a call), Amazon 190 |
| Throttle storm | Shopify throttles for 6 s: every listing converged 12.0 s after it began, no job used a retry |
| Channel edits | TikTok +5 by a person: ledger 50 to 55 in 0.6 s. Shopify -3: put back in 27.6 s, ledger unchanged |
| False drift | 1 drift event for 1 real edit (was 44 before the settled-read check, ADR 3) |
| Full resync | 72 listings converged in 15.6 s |
| Tests | 115 Pest tests (unit, feature on MySQL + Valkey, Amazon contracts, every admin page rendered), Larastan level 6, Pint |

Fixes the e2e and load runs forced (all in the commits and ADRs): 196 deadlocks from gap locks (insert, then lock),
a 192 s drain (TikTok batch fetch), a corrective push Shopify replayed from cache (idempotency key names the change),
and 44 false drift events (settled live reads). Running e2e right after the load script found a forced push that
let the next real change look already pushed (fixed: forced pushes bump the stock version), and verifications that
died on one throttle wait. The screenshot pass found the admin and Horizon closed to everyone on the production image
(fixed: `is_admin` gate) and three admin pages failing (now all rendered in tests).

## Screenshots

Local stack after a fresh seed and the end-to-end run (Grafana: e2e then the 20 orders/s CI load gate).

| | |
|---|---|
| ![Dashboard](docs/screenshots/02-dashboard.png) **Dashboard:** orders, pushes owed, webhooks waiting, oversold, drift, dead letters | ![Channels](docs/screenshots/03-channels.png) **Channels:** buffer, share and edit rule per channel |
| ![Rules](docs/screenshots/04-channel-rules.png) **Channel rules:** only TikTok can apply edits to the warehouse | ![Stock](docs/screenshots/05-stock.png) **Stock:** ledger next to what each channel shows |
| ![Set count](docs/screenshots/06-set-count.png) **Set count:** a stock count goes through the ledger and out to every channel | ![Orders](docs/screenshots/07-orders.png) **Orders:** every channel's orders in one list, channel status kept |
| ![Events](docs/screenshots/08-sync-events.png) **Sync events:** the one Shopify edit put back, the TikTok edit applied | ![Dead letters](docs/screenshots/09-dead-letters.png) **Dead letters:** failed jobs with retry (0 after the run) |
| ![Grafana](docs/screenshots/10-grafana.png) **Grafana:** orders/s, pushes by outcome, propagation p50/p95, backlog, rate-limit waits | ![Horizon](docs/screenshots/11-horizon.png) **Horizon:** inbound and push pools, 0 failed |
| ![Login](docs/screenshots/01-login.png) **Login:** admins only (is_admin), Horizon behind the same rule | |

## How it works

```
Shopify / TikTok webhook (HMAC on raw body) -> inbox (unique delivery id) -> 200 in ~40 ms
Amazon: searchOrders every 3 min (no HTTP webhooks; SQS in production)
inbound worker
  TikTok: claim 50 deliveries (SKIP LOCKED) -> one Get Order Detail call -> one short transaction per order
  intake: insertOrIgnore order, lock it, lines in variant order -> reserve (reserved <= on_hand, CHECK)
  stock version + 1 -> listings dirty
push worker (one per listing at a time, coalesced)
  token bucket in Valkey, 10% under each limit -> absolute quantity
  Shopify inventorySetQuantities with changeFromQuantity (CAS) + @idempotent key
  TikTok inventory/update, Amazon patchListingsItem
  stale CAS -> retry against the current value; throttled -> release after the wait
reconciler (every minute): pushes still owed, deliveries stuck > 2 min
```

| Channel edit rule | Channels | What happens |
|---|---|---|
| `ledger_wins` | all | edit verified with two live reads, recorded as drift, ledger value pushed back |
| `channel_adjusts_ledger` | TikTok only | webhook 71 `manual_adjustment` moves the ledger; our own `api_sync` and order changes are ignored |

## Run it

```bash
docker compose up -d --build --wait     # app :8000, Horizon, scheduler, simulator :4010, MySQL :3307, Valkey :6380
docker compose exec app php artisan migrate --seed
python scripts/e2e.py                   # resync, 120-order burst, channel edits, throttle storm
python scripts/load.py 40 60s           # k6 through the simulator, then drain and checks
scripts/test.sh                         # Pest on MySQL + Valkey
```

Admin: http://localhost:8000/admin (seeded user `admin@sync.local.test`, password from `ADMIN_PASSWORD`, local default in
`config/app.php`) · Horizon: /horizon · Grafana: http://localhost:3007 · Prometheus: http://localhost:9091

## Limits and assumptions

- TikTok Shop does not publish a QPS in the docs we could read: we cap at 9/s and the simulator enforces 10/s.
- Shopify and Amazon edits are never applied to the ledger (their webhooks do not say who changed stock).
- Amazon notifications need an SQS destination on the seller account; the code polls until then.
- Not deployed: Terraform validates in CI; applying it costs money (below).

## Live accounts (todo, needs the owner)

| Needs | Change |
|---|---|
| Shopify custom app (Admin API token, webhook secret) | `SHOPIFY_*`; register orders and inventory_levels webhooks |
| TikTok Shop Partner app (app key, secret, shop cipher, token) | `TIKTOK_*`; subscribe webhooks 1, 11, 71 |
| Amazon SP-API developer + seller (LWA client, refresh token, seller id) | `AMAZON_*`; optional SQS destination |
| AWS account | `terraform apply` in deploy/terraform with an image and an ACM certificate |

## Cost (estimate, AWS eu-west-2)

| Item | Monthly |
|---|---|
| Fargate ARM: 2 app + 2 Horizon (0.5 vCPU, 1 GB) + scheduler | ~$65 |
| RDS MySQL db.t4g.medium Multi-AZ, 50 GB | ~$115 |
| ElastiCache Valkey cache.t4g.small x2 | ~$50 |
| ALB + one NAT gateway | ~$60 plus traffic |
| Secrets Manager, CloudWatch logs, SQS | ~$10 |
| **Total** | **~$300** |

Single-AZ RDS and one Valkey node bring it to about $190 for a smaller shop. Channel APIs are free to call.

## Docs

- Diagrams: [docs/diagrams/architecture.drawio](docs/diagrams/architecture.drawio), 9 pages, PNGs beside it
  (context, containers, AWS deployment, data flow, sequence with failure paths, use cases, modules, ERD, state machines).
- ADRs: [docs/adr](docs/adr) (ledger and absolute pushes, rate limits, drift rules, idempotency keys, inbox and locks).
- Amazon contracts: [contracts/amazon](contracts/amazon) (official SP-API models, Apache-2.0).
