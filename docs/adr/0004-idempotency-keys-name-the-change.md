# 4. Idempotency keys name the change, not just the attempt

Date: 2026-12-15. Status: accepted.

## Context
Shopify's `@idempotent` key (required since 2026-04) replays the cached answer for a repeated key. Keys were first
`listing{id}-v{version}`. After a channel edit, the corrective push ran at the same stock version, reused the key, and
Shopify (and the simulator) returned the old answer: the edit was never undone.

## Decision
Key = `listing{id}-v{version}-from{expected}`: the listing, the stock version, and the channel value being replaced.
A retry of the same request reuses the key (applied once); a new attempt against a different channel value gets a new
one. Pushes for one listing run one at a time (`WithoutOverlapping`): two overlapping pushes double-subtracted the same
pending delta.

## Consequences
- Found by the end-to-end run, fixed test-first (`StockPusherTest`), confirmed on compose.
- Same family, found later by running e2e right after the load script: a forced push (resync, edit to undo) used to
  invent a listing version one above the stock version for a SKU that had never changed (version 0). The next real
  change reached that same number, looked already pushed, and the channel kept the old quantity for good. Now
  `force()` bumps the stock version itself, so listing versions are always real stock versions. Test-first in
  `StockPusherTest`.
