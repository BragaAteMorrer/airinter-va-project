#!/usr/bin/env python3
"""Bounded, sequential anonymous staging checks. No traffic generation by default."""
import argparse
import json
import math
import time
from smoke import probe

def percentile(values, p):
    if not values:
        raise ValueError("No observations")
    return sorted(values)[math.ceil(len(values) * p / 100) - 1]

def measure(base, path, count, budget_ms):
    values = []
    failures = 0
    for _ in range(count):
        start = time.monotonic()
        try:
            if not probe(base, path, {401})["ok"]:
                failures += 1
        except (OSError, ValueError):
            failures += 1
        values.append(round((time.monotonic() - start) * 1000, 2))
        if failures >= 3:
            break
        time.sleep(0.25)
    p95 = percentile(values, 95)
    return {"path": path, "samples": len(values), "failures": failures,
            "p50_ms": percentile(values, 50), "p95_ms": p95,
            "ok": failures == 0 and len(values) == count and p95 <= budget_ms}

if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--argos", required=True)
    parser.add_argument("--promethee", required=True)
    parser.add_argument("--samples", type=int, default=10)
    parser.add_argument("--p95-budget-ms", type=float, required=True)
    args = parser.parse_args()
    if not 1 <= args.samples <= 30 or not math.isfinite(args.p95_budget_ms) or args.p95_budget_ms <= 0:
        parser.error("Use 1–30 samples and a finite positive latency budget")
    results = [measure(args.argos, "/api/v1/hermes/session", args.samples, args.p95_budget_ms),
               measure(args.promethee, "/api/v1/me", args.samples, args.p95_budget_ms)]
    print(json.dumps(results, indent=2))
    raise SystemExit(0 if all(result["ok"] for result in results) else 1)
