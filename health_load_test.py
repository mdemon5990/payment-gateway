#!/usr/bin/env python3
"""Bounded read-only HTTPS load test for /healthz or /api/health only.

/healthz measures Apache/container HTTP liveness. /api/health additionally makes
read-only Firebase health checks. Neither endpoint creates payment data.
This tool deliberately refuses /api/verify, /api/ingest, Admin, and arbitrary URLs.
"""
import argparse
import concurrent.futures
import json
import statistics
import threading
import time
import urllib.error
import urllib.request
from collections import Counter

DEFAULT_URL = "https://payment-gateway.go.altare.global/healthz"
ALLOWED_PATHS = ("/healthz", "/api/health")


def run_stage(url: str, workers: int, duration: float, cap: int):
    lock = threading.Lock()
    stop_at = time.monotonic() + duration
    latencies = []
    statuses = Counter()
    counts = {"attempted": 0, "ok": 0, "failed": 0}

    def worker():
        while time.monotonic() < stop_at:
            with lock:
                if counts["attempted"] >= cap:
                    return
                counts["attempted"] += 1
            started = time.perf_counter()
            status = 0
            success = False
            try:
                req = urllib.request.Request(
                    url,
                    headers={
                        "Accept": "application/json",
                        "Cache-Control": "no-cache",
                        "User-Agent": "PaymentGateway-Bounded-Health-Test/1.0",
                    },
                )
                with urllib.request.urlopen(req, timeout=8) as response:
                    status = response.status
                    response.read(4096)
                success = 200 <= status < 300
            except urllib.error.HTTPError as exc:
                status = exc.code
            except Exception:
                status = 0
            elapsed = (time.perf_counter() - started) * 1000.0
            with lock:
                latencies.append(elapsed)
                statuses[str(status or "network_error")] += 1
                if success:
                    counts["ok"] += 1
                else:
                    counts["failed"] += 1

    start = time.monotonic()
    with concurrent.futures.ThreadPoolExecutor(max_workers=workers) as pool:
        futures = [pool.submit(worker) for _ in range(workers)]
        for future in futures:
            future.result()
    actual = max(0.001, time.monotonic() - start)
    ordered = sorted(latencies)
    p95 = ordered[min(len(ordered) - 1, max(0, int(len(ordered) * 0.95) - 1))] if ordered else 0
    return {
        "workers": workers,
        "elapsed_seconds": round(actual, 2),
        "requests": len(latencies),
        "success": counts["ok"],
        "failed": counts["failed"],
        "status_counts": dict(statuses),
        "requests_per_second": round(len(latencies) / actual, 2),
        "estimated_requests_per_minute": round(len(latencies) / actual * 60),
        "avg_latency_ms": round(statistics.mean(latencies), 1) if latencies else None,
        "p95_latency_ms": round(p95, 1) if p95 else None,
    }


def main():
    parser = argparse.ArgumentParser(
        description="Bounded read-only HTTPS check; only /healthz or /api/health are allowed."
    )
    parser.add_argument("--url", default=DEFAULT_URL, help="Exact HTTPS URL ending /healthz or /api/health")
    parser.add_argument("--duration", type=float, default=8.0, help="Seconds per concurrency stage (max 15)")
    parser.add_argument("--max-per-stage", type=int, default=30, help="Request cap per stage (max 60; max 240 total)")
    args = parser.parse_args()
    if not args.url.startswith("https://") or not any(args.url.rstrip("/").endswith(path) for path in ALLOWED_PATHS):
        raise SystemExit("Safety check: HTTPS URL must end exactly with /healthz or /api/health.")
    duration = max(2.0, min(15.0, args.duration))
    cap = max(5, min(60, args.max_per_stage))
    print("Read-only load test. No payment, SMS ingestion, transaction verification, or Firebase writes are sent.")
    print("Target:", args.url)
    if args.url.rstrip("/").endswith("/api/health"):
        print("Note: /api/health performs a read-only Firebase connectivity check; use a low cap on production.")
    for workers in (1, 2, 4, 8):
        result = run_stage(args.url, workers, duration, cap)
        print(json.dumps(result, ensure_ascii=False))
        if result["failed"] > 0:
            print("Stopping early because the service returned errors/timeouts.")
            break
        time.sleep(2)
    print("Measured rate is for this selected read-only health endpoint only; it is not PBV verify or SMS ingestion capacity.")


if __name__ == "__main__":
    main()
