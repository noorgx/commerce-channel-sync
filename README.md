# Multichannel Stock & Order Sync: Shopify, TikTok Shop, Amazon

Showcase project (not client work). One warehouse ledger feeding three sales channels.

- **Shared stock:** orders from every channel reserve the same stock.
- **Push out:** every change goes back to each channel within seconds, inside each provider's rate limits (p95 1.84 to 2.55 s).
- **Channel edits:** stock edits made on a channel's own admin are either put back or applied, per channel rule.
- **Stack:** Laravel 13, PHP 8.5, Octane (FrankenPHP), Horizon, MySQL 8.4, Valkey 8, Filament 5, Pest, Node simulator, k6, Prometheus + Grafana, Terraform (AWS).

![Stock levels across the three channels](docs/screenshots/05-stock.png)

## Results

Measured on the local compose stack against the channel simulator (rules and limits copied from the 2026 API docs).

| What | Result |
|---|---|
| Oversell | 120 simultaneous orders across 3 channels: 237 of 237 units reserved, **0 oversold**, each order stored once |
| Load | 40 orders/s for 60 s (2,401 orders): **0 deadlocks, 0 failed jobs, 0 refused calls**, drained 5.4 s after the last order |
| Propagation p95 | Shopify **1.84 s**, TikTok **1.90 s**, Amazon **2.55 s** (stock change to channel accepted) |
| Webhook ack | k6 p95 **57 to 66 ms**, 0 failed |
| Channel calls in that run | Shopify 1,016, TikTok 500 (batch fetch, 50 orders a call), Amazon 190 |
| Throttle storm | Shopify throttles for 6 s: every listing converged **12.0 s** after it began, no job used a retry |
| Channel edits | TikTok +5 by a person: ledger 50 to 55 in 0.6 s. Shopify -3: put back in 27.6 s, ledger unchanged |
| False drift | **1** drift event for 1 real edit (was 44 before the settled-read check, ADR 3) |
| Full resync | 72 listings converged in **15.6 s** |
| Tests | **115** Pest tests (unit, feature on MySQL + Valkey, Amazon contracts, every admin page rendered), Larastan level 6, Pint |

## What testing found

Fixes the e2e and load runs forced (all in the commits and ADRs):

1. **196 deadlocks from gap locks.** Fixed: insert, then lock.
2. **A 192 s drain.** Cause: TikTok order fetch. Fixed with batch fetch (50 orders a call).
3. **A corrective push Shopify replayed from cache.** Fixed: the idempotency key names the change.
4. **44 false drift events.** Fixed with settled live reads (1 drift event for 1 real edit now).
5. **A forced push let the next real change look already pushed.** Found by running e2e right after the load script. Fixed: forced pushes bump the stock version.
6. **Verifications died on one throttle wait.** Found in the same run.
7. **Admin and Horizon closed to everyone on the production image.** Found in the screenshot pass. Fixed: `is_admin` gate.
8. **Three admin pages failing.** Found in the screenshot pass; all admin pages are now rendered in tests.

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

Amazon contracts: [contracts/amazon](contracts/amazon) (official SP-API models, Apache-2.0).

## Screenshots

Local stack after a fresh seed and the end-to-end run (Grafana: e2e then the 20 orders/s CI load gate).

<!-- gallery:screenshots:start -->
11 screenshots from local runs (showcase, not client data).

<table>
<tr><td width="50%" valign="top"><a href="docs/screenshots/01-login.png"><img src="docs/screenshots/01-login.png" alt="Login: admins only (is_admin), Horizon behind the same rule"></a><br><sub>Login: admins only (is_admin), Horizon behind the same rule</sub></td><td width="50%" valign="top"><a href="docs/screenshots/02-dashboard.png"><img src="docs/screenshots/02-dashboard.png" alt="Dashboard: orders, pushes owed, webhooks waiting, oversold, drift, dead letters"></a><br><sub>Dashboard: orders, pushes owed, webhooks waiting, oversold, drift, dead letters</sub></td></tr>
<tr><td width="50%" valign="top"><a href="docs/screenshots/03-channels.png"><img src="docs/screenshots/03-channels.png" alt="Channels: buffer, share and edit rule per channel"></a><br><sub>Channels: buffer, share and edit rule per channel</sub></td><td width="50%" valign="top"><a href="docs/screenshots/04-channel-rules.png"><img src="docs/screenshots/04-channel-rules.png" alt="Channel rules: only TikTok can apply edits to the warehouse"></a><br><sub>Channel rules: only TikTok can apply edits to the warehouse</sub></td></tr>
<tr><td width="50%" valign="top"><a href="docs/screenshots/05-stock.png"><img src="docs/screenshots/05-stock.png" alt="Stock: ledger next to what each channel shows"></a><br><sub>Stock: ledger next to what each channel shows</sub></td><td width="50%" valign="top"><a href="docs/screenshots/06-set-count.png"><img src="docs/screenshots/06-set-count.png" alt="Set count: a stock count goes through the ledger and out to every channel"></a><br><sub>Set count: a stock count goes through the ledger and out to every channel</sub></td></tr>
<tr><td width="50%" valign="top"><a href="docs/screenshots/07-orders.png"><img src="docs/screenshots/07-orders.png" alt="Orders: every channel's orders in one list, channel status kept"></a><br><sub>Orders: every channel's orders in one list, channel status kept</sub></td><td width="50%" valign="top"><a href="docs/screenshots/08-sync-events.png"><img src="docs/screenshots/08-sync-events.png" alt="Sync events: the one Shopify edit put back, the TikTok edit applied"></a><br><sub>Sync events: the one Shopify edit put back, the TikTok edit applied</sub></td></tr>
<tr><td width="50%" valign="top"><a href="docs/screenshots/09-dead-letters.png"><img src="docs/screenshots/09-dead-letters.png" alt="Dead letters: failed jobs with retry (0 after the run)"></a><br><sub>Dead letters: failed jobs with retry (0 after the run)</sub></td><td width="50%" valign="top"><a href="docs/screenshots/10-grafana.png"><img src="docs/screenshots/10-grafana.png" alt="Grafana: orders/s, pushes by outcome, propagation p50/p95, backlog, rate-limit waits"></a><br><sub>Grafana: orders/s, pushes by outcome, propagation p50/p95, backlog, rate-limit waits</sub></td></tr>
<tr><td width="50%" valign="top"><a href="docs/screenshots/11-horizon.png"><img src="docs/screenshots/11-horizon.png" alt="Horizon: inbound and push pools, 0 failed"></a><br><sub>Horizon: inbound and push pools, 0 failed</sub></td></tr>
</table>
<!-- gallery:screenshots:end -->

## Architecture

<!-- gallery:architecture:start -->
Nine draw.io diagrams; source in `docs/diagrams/architecture.drawio`. Click for full size.

<table>
<tr><td width="33%" valign="top"><a href="docs/diagrams/1-context.png"><img src="docs/diagrams/1-context.png" alt="1. System context"></a><br><sub>1. System context</sub></td><td width="33%" valign="top"><a href="docs/diagrams/2-containers.png"><img src="docs/diagrams/2-containers.png" alt="2. Containers"></a><br><sub>2. Containers</sub></td><td width="33%" valign="top"><a href="docs/diagrams/3-deployment.png"><img src="docs/diagrams/3-deployment.png" alt="3. Deployment (AWS)"></a><br><sub>3. Deployment (AWS)</sub></td></tr>
<tr><td width="33%" valign="top"><a href="docs/diagrams/4-data-flow.png"><img src="docs/diagrams/4-data-flow.png" alt="4. Data flow"></a><br><sub>4. Data flow</sub></td><td width="33%" valign="top"><a href="docs/diagrams/5-sequence.png"><img src="docs/diagrams/5-sequence.png" alt="5. Sequence"></a><br><sub>5. Sequence</sub></td><td width="33%" valign="top"><a href="docs/diagrams/6-use-cases.png"><img src="docs/diagrams/6-use-cases.png" alt="6. Use cases"></a><br><sub>6. Use cases</sub></td></tr>
<tr><td width="33%" valign="top"><a href="docs/diagrams/7-modules.png"><img src="docs/diagrams/7-modules.png" alt="7. Modules"></a><br><sub>7. Modules</sub></td><td width="33%" valign="top"><a href="docs/diagrams/8-data-model.png"><img src="docs/diagrams/8-data-model.png" alt="8. ERD"></a><br><sub>8. ERD</sub></td><td width="33%" valign="top"><a href="docs/diagrams/9-state-machines.png"><img src="docs/diagrams/9-state-machines.png" alt="9. State machines"></a><br><sub>9. State machines</sub></td></tr>
</table>
<!-- gallery:architecture:end -->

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

## Cloud version

Terraform in `deploy/terraform` (validates in CI; not applied, it costs money). Needs an image and an ACM certificate.

Cost estimate, AWS eu-west-2:

| Item | Monthly |
|---|---|
| Fargate ARM: 2 app + 2 Horizon (0.5 vCPU, 1 GB) + scheduler | ~$65 |
| RDS MySQL db.t4g.medium Multi-AZ, 50 GB | ~$115 |
| ElastiCache Valkey cache.t4g.small x2 | ~$50 |
| ALB + one NAT gateway | ~$60 plus traffic |
| Secrets Manager, CloudWatch logs, SQS | ~$10 |
| **Total** | **~$300** |

Single-AZ RDS and one Valkey node bring it to about $190 for a smaller shop. Channel APIs are free to call.

## Decisions

<!-- gallery:decisions:start -->
- [1. One stock ledger; channels get absolute quantities](docs/adr/0001-one-ledger-absolute-pushes.md)
- [2. Provider rate limits enforced by us, in Redis, before each call](docs/adr/0002-rate-limits-in-redis.md)
- [3. Channel edits: apply only where the channel says why; otherwise verify and put back](docs/adr/0003-drift-only-where-the-cause-is-known.md)
- [4. Idempotency keys name the change, not just the attempt](docs/adr/0004-idempotency-keys-name-the-change.md)
- [5. Webhook inbox, batched TikTok fetches, insert-then-lock intake](docs/adr/0005-inbox-batching-and-intake-locks.md)
<!-- gallery:decisions:end -->

## Limits

- TikTok Shop does not publish a QPS in the docs we could read: we cap at 9/s and the simulator enforces 10/s.
- Shopify and Amazon edits are never applied to the ledger (their webhooks do not say who changed stock).
- Amazon notifications need an SQS destination on the seller account; the code polls until then.
- Not deployed: Terraform validates in CI; applying it costs money.

Live accounts (todo, needs the owner):

| Needs | Change |
|---|---|
| Shopify custom app (Admin API token, webhook secret) | `SHOPIFY_*`; register orders and inventory_levels webhooks |
| TikTok Shop Partner app (app key, secret, shop cipher, token) | `TIKTOK_*`; subscribe webhooks 1, 11, 71 |
| Amazon SP-API developer + seller (LWA client, refresh token, seller id) | `AMAZON_*`; optional SQS destination |
| AWS account | `terraform apply` in deploy/terraform with an image and an ACM certificate |
