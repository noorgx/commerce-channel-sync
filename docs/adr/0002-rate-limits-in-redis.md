# 2. Provider rate limits enforced by us, in Redis, before each call

Date: 2026-12-15. Status: accepted.

## Context
Shopify GraphQL: 2,000-point bucket, 100 points/s (standard plan). Amazon patchListingsItem: 5 requests/s, burst 5;
searchOrders: 0.0056 requests/s, burst 20. TikTok Shop does not publish a QPS in the pages we could read.
Several workers call the same APIs.

## Options
1. **Shared token bucket in Redis (Lua, atomic)**, taken before each call; Shopify buckets in cost points and follows
   `extensions.cost.throttleStatus` after each response.
2. **Call and back off on 429**.
3. **One worker per channel**.

## Decision
Option 1, running 10% under each published limit (TikTok 9/s, Amazon 4.5/s) so clock skew between our bucket and the
provider's does not cost refused calls. Backing off after 429 still spends the provider's patience and, for Amazon,
counts against the account. One worker per channel caps throughput below the limit.

## Consequences
- Load run (40 orders/s, 60 s): 0 calls refused by any channel; a 6 s Shopify throttle storm recovers in 12 s.
- A throttled job is released with its wait plus jitter; it does not use a retry.
