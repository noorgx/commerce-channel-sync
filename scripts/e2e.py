"""End to end on the compose stack: the app, its workers and the channel simulator.

1. Fresh connection: the simulator starts every listing at 0, a resync must bring all 72 listings to the ledger value.
2. Order burst: concurrent orders on Shopify, TikTok and Amazon arrive as real (signed) webhooks or through the
   Amazon poll; every channel must end at exactly what the ledger allows, with no oversell.
3. Channel edits: a TikTok Seller Center edit moves the ledger (channel_adjusts_ledger); a Shopify admin edit is
   put back (ledger_wins).
4. Throttle storm: Shopify refuses everything for a few seconds during more orders; the sync must still converge.
Checks read the database and the simulator's own state, not log lines. Exit 1 on any failure.
"""
import json
import random
import subprocess
import sys
import time
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SIM = "http://localhost:4010"
random.seed(20261215)


def sh(*args: str) -> str:
    return subprocess.run(["docker", "compose", *args], cwd=ROOT, capture_output=True, text=True, check=True).stdout


def artisan(*args: str) -> str:
    return sh("exec", "-T", "app", "php", "artisan", *args)


def sql(query: str) -> str:
    return sh("exec", "-T", "mysql", "mysql", "-usync", "-psync-local-only", "sync", "-N", "-e", query).strip()


def sim(path: str, body: dict | None = None) -> dict:
    req = urllib.request.Request(SIM + path, data=None if body is None else json.dumps(body).encode(),
                                 method="GET" if body is None else "POST", headers={"content-type": "application/json"})
    with urllib.request.urlopen(req, timeout=30) as r:
        return json.loads(r.read())


def listings() -> list[dict]:
    return json.loads(artisan("channels:export-listings"))


def mismatches() -> list[str]:
    stock = sim("/sim/state")["stock"]
    bad = []
    for l in listings():
        got = stock[l["channel"]].get(l["id"], {}).get("available")
        if got != l["expected"]:
            bad.append(f"{l['channel']}:{l['sku']} channel={got} expected={l['expected']}")
    return bad


def wait_converged(label: str, timeout: float = 120) -> float:
    t0 = time.time()
    while time.time() - t0 < timeout:
        pending = int(sql("select count(*) from inbox where processed_at is null"))
        bad = mismatches()
        if not bad and pending == 0:
            secs = time.time() - t0
            print(f"  {label}: converged in {secs:.1f} s")
            return secs
        time.sleep(1)
    raise SystemExit(f"FAIL {label}: not converged after {timeout} s: {mismatches()[:5]}")


failures = []


def check(ok: bool, what: str) -> None:
    print(("  ok   " if ok else "  FAIL ") + what)
    if not ok:
        failures.append(what)


print("1. fresh connection")
sim("/sim/reset", {})
sim("/sim/seed", {"listings": [{"channel": l["channel"], "id": l["id"], "sku": l["sku"], "available": 0, "warehouse": l["warehouse"]} for l in listings()]})
artisan("channels:resync")
wait_converged("resync of 72 listings")

print("2. order burst across 3 channels")
skus = sorted({l["sku"] for l in listings()})
orders = [(random.choice(["shopify", "tiktok", "amazon"]), random.choice(skus), random.randint(1, 3)) for _ in range(120)]
t0 = time.time()
with ThreadPoolExecutor(12) as pool:
    results = list(pool.map(lambda o: sim("/sim/orders", {"channel": o[0], "sku": o[1], "quantity": o[2]}), orders))
print(f"  placed {sum(r['ok'] for r in results)} orders in {time.time() - t0:.1f} s")
artisan("channels:poll-amazon")
wait_converged("after 120 orders")
expected_orders = sum(1 for r in results if r["ok"])
check(int(sql("select count(*) from channel_orders")) == expected_orders, f"{expected_orders} orders stored once each")
check(int(sql("select count(*) from stock_levels where reserved > on_hand")) == 0, "no SKU with reserved > on hand")
reserved = int(sql("select coalesce(sum(reserved),0) from stock_levels"))
ordered = sum(q for (_, _, q), r in zip(orders, results) if r["ok"])
oversold = int(sql("select count(*) from channel_orders where oversold = 1"))
check(reserved + int(sql("select coalesce(sum(quantity - reserved_quantity),0) from channel_order_lines")) == ordered, f"every ordered unit is reserved or flagged short ({reserved} reserved of {ordered})")
print(f"  oversold orders flagged: {oversold}")

print("3. channel edits")
before = int(sql("select on_hand from stock_levels s join variants v on v.id = s.variant_id where v.sku = 'MUG-BLK'"))
sim("/sim/adjust", {"channel": "tiktok", "sku": "MUG-BLK", "delta": 5})
time.sleep(3)
wait_converged("after TikTok edit")
after = int(sql("select on_hand from stock_levels s join variants v on v.id = s.variant_id where v.sku = 'MUG-BLK'"))
check(after == before + 5, f"TikTok +5 moved the ledger {before} -> {after} (channel_adjusts_ledger)")
k_before = int(sql("select on_hand from stock_levels s join variants v on v.id = s.variant_id where v.sku = 'KETTLE-1'"))
sim("/sim/adjust", {"channel": "shopify", "sku": "KETTLE-1", "delta": -3})
time.sleep(3)
wait_converged("after Shopify edit")
k_after = int(sql("select on_hand from stock_levels s join variants v on v.id = s.variant_id where v.sku = 'KETTLE-1'"))
check(k_after == k_before, "Shopify -3 was put back; ledger unchanged (ledger_wins)")
drifts = int(sql("select count(*) from sync_events where kind = 'drift'"))
check(drifts == 1, f"exactly one drift recorded, the Shopify edit (got {drifts}): 150 orders caused none")

print("4. throttle storm")
sim("/sim/faults", {"channel": "shopify", "throttleSeconds": 6})
more = [("shopify", random.choice(skus), 1) for _ in range(30)]
with ThreadPoolExecutor(6) as pool:
    list(pool.map(lambda o: sim("/sim/orders", {"channel": o[0], "sku": o[1], "quantity": o[2]}), more))
wait_converged("after a 6 s Shopify throttle storm", timeout=180)

stats = sim("/sim/state")["stats"]
print(f"  calls {stats['calls']}  refused {stats['throttled']}  webhooks {stats['webhooks']}")
check(stats["webhooks"]["failed"] == 0, "every webhook delivery accepted")
check(int(sql("select count(*) from failed_jobs")) == 0, "no failed jobs")
check(int(sql("select count(*) from inbox where processed_at is null")) == 0, "inbox fully processed")

if failures:
    sys.exit(f"e2e FAILED: {failures}")
print("e2e ok")
