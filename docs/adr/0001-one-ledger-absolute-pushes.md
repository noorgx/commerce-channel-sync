# 1. One stock ledger; channels get absolute quantities

Date: 2026-12-15. Status: accepted.

## Context
Three channels sell the same warehouse stock. Each has its own stock number and lowers it when it takes an order.

## Options
1. **Ledger plus absolute pushes**: the warehouse ledger is the truth; every change sends each channel its full sellable quantity.
2. **Deltas**: forward "+3 / -2" changes to each channel.
3. **Each channel is the truth for its share**: split stock up front.

## Decision
Option 1. An absolute value is safe to repeat and to receive late: replaying a push changes nothing, and a newer push
always wins (each push records the stock version it served). Deltas drift forever after one lost or doubled message.
Fixed splits strand stock on a slow channel. A per-channel buffer and share percentage (`Allocation::published`) give
the control a split would, without stranding units.

## Consequences
- Guarded reserve (`reserved <= on_hand`, CHECK constraint plus a locked read) gives 0 oversell under concurrency.
- A push is coalesced per listing: 120 changes queued for one SKU send one value, the latest.
