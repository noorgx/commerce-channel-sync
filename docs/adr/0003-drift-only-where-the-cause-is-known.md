# 3. Channel edits: apply only where the channel says why; otherwise verify and put back

Date: 2026-12-15. Status: accepted.

## Context
People edit stock on a channel's own admin. The sync must notice and either undo the edit or move the warehouse.
First version: a stale Shopify compare-and-swap, or a Shopify inventory webhook that did not match, counted as an edit.
The end-to-end run then logged **44 drift events for 1 real edit**: a Shopify order lowers Shopify's stock before its
order webhook reaches us, and the inventory webhook is a snapshot that can be older than our last push.

## Options
1. **Infer edits from Shopify CAS or level webhooks** (rejected: cannot tell an order in flight from a person).
2. **Apply edits only where the provider names the cause**: TikTok webhook 71 has `trigger_source` per change;
   only `manual_adjustment` counts (`api_sync` is our own push, `order_*` the order webhooks).
3. For Shopify and Amazon: never apply; a mismatching level webhook schedules a **settled live read** (15 s, then again
   10 s later); a mismatch seen twice with no push owed is recorded as drift and the ledger value is pushed back.

## Decision
Options 2 and 3. `channel_adjusts_ledger` is offered for TikTok only (the admin form enforces it). A stale CAS is a
counted retry against the current value, never drift.

## Consequences
- End-to-end: exactly **1 drift event in 150 orders** (the real edit), TikTok edit applied in 0.6 s, Shopify edit put back in about 28 s.
- Orders a channel took are tracked as `pending_channel_delta`, so its expected value stays exact between pushes.
