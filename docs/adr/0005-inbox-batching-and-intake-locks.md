# 5. Webhook inbox, batched TikTok fetches, insert-then-lock intake

Date: 2026-12-15. Status: accepted.

## Context
First load run, 40 orders/s for 60 s: **196 MySQL deadlocks**, one delivery lost, and a **192 s** drain. Causes:
`SELECT ... FOR UPDATE` on an order row that did not exist yet takes an InnoDB gap lock that concurrent inserts deadlock
on; TikTok order webhooks carry only id and status, and one Get Order Detail call per order spent TikTok's QPS budget.

## Decision
- Every webhook is verified on the raw body and stored once in `inbox` (unique provider delivery id) before any work.
- Intake inserts the order with `insertOrIgnore`, then locks the row that now exists; stock rows lock in variant order.
- TikTok order deliveries are claimed 50 at a time (`FOR UPDATE SKIP LOCKED`, 2-minute claim) and fetched with one
  call (the API takes up to 50 ids); each order is applied in its own short transaction.
- The reconciler (every minute) requeues pushes still owed and deliveries unprocessed after 2 minutes.

## Consequences
- Same load: **0 deadlocks, 0 failed jobs, drain 5.4 s**, TikTok calls 1,639 to about 500.
- Amazon has no HTTP webhooks: orders are polled with searchOrders every 3 minutes (its usage plan), with SQS
  ORDER_CHANGE notifications as the faster path in production (queue in Terraform).
