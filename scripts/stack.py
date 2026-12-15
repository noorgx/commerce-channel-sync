"""Helpers shared by e2e.py and load.py: docker compose, artisan, MySQL and simulator calls, convergence checks."""
import json
import subprocess
import time
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SIM = "http://localhost:4010"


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


