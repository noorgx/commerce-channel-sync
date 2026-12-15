"""Load run: orders at a fixed rate on Shopify and TikTok (k6 through the simulator), then measure how long the sync
needs to drain and converge, how many channel calls it made per order (coalescing), and whether any limit was broken.
   python scripts/load.py [rate] [duration]
"""
import json
import subprocess
import sys
import time

from stack import ROOT, artisan, listings, sim, sql, wait_converged

rate, duration = (sys.argv[1] if len(sys.argv) > 1 else "40"), (sys.argv[2] if len(sys.argv) > 2 else "60s")

print("setup: fresh data, deep stock (no oversell, so every order must reach every channel), simulator seeded")
# Queues first: a delayed job left from an earlier run must not fire against half-reset tables.
subprocess.run(["docker", "compose", "exec", "-T", "valkey", "valkey-cli", "flushall"], cwd=ROOT, check=True, capture_output=True)
artisan("migrate:fresh", "--seed", "--force")
sql("update stock_levels set on_hand = 100000")
sim("/sim/reset", {})
sim("/sim/seed", {"listings": [{"channel": l["channel"], "id": l["id"], "sku": l["sku"], "available": 0, "warehouse": l["warehouse"]} for l in listings()]})
artisan("channels:resync")
wait_converged("initial resync", timeout=180)
before = sim("/sim/state")["stats"]

started = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())
print(f"load: {rate} orders/s for {duration}")
k6 = subprocess.run(["docker", "run", "--rm", "--network", "channel-sync_default", "-e", f"RATE={rate}", "-e", f"DURATION={duration}",
                     "-v", f"{ROOT / 'loadtest'}:/s", "grafana/k6:1.4.2", "run", "--quiet", "/s/orders.js"], capture_output=True, text=True)
summary = [l for l in k6.stdout.splitlines() if any(k in l for k in ("http_req_duration", "http_req_failed", "iterations", "checks"))]
print("\n".join("  " + l.strip() for l in summary))
t_end = time.time()
drain = wait_converged("drain after load", timeout=300)

after = sim("/sim/state")["stats"]
orders = int(sql("select count(*) from channel_orders"))
calls = {k: after["calls"].get(k, 0) - before["calls"].get(k, 0) for k in after["calls"]}
refused = {k: after["throttled"].get(k, 0) - before["throttled"].get(k, 0) for k in after["throttled"]}
units = int(sql("select coalesce(sum(reserved),0) from stock_levels"))
print(f"result: {orders} orders, {units} units reserved, converged {drain:.1f} s after the last order")
print(f"  channel calls during the run: {calls}  (Shopify allows ~10 inventory mutations/s at 100 points/s)")
print(f"  calls refused by the channels: {refused or 'none'}")
print(f"  oversold: {sql('select count(*) from channel_orders where oversold = 1')}, failed jobs: {sql('select count(*) from failed_jobs')}")
owed = int(sql("select count(*) from channel_listings where dirty_version > pushed_version"))
print(f"  listings still owing a push after the drain: {owed}")
logs = subprocess.run(["docker", "compose", "logs", "--since", started, "horizon"], cwd=ROOT, capture_output=True, text=True).stdout
print(f"  deadlocks retried: {logs.count('1213 Deadlock')}, jobs failed: {logs.count(' FAIL')}")
print(json.dumps({"rate": rate, "duration": duration, "orders": orders, "drain_s": round(drain, 1), "calls": calls, "refused": refused}))
