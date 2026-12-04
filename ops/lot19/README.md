# Lot 19 — Infrastructure and release acceptance

This is a stacked change on top of lot 18. No production deployment is authorized by this branch.

## Release gates

1. **Runtime:** run preflight on the intended host from the checkout using the actual PHP binary; verify both apps use the same persistent cache across workers where required (Prométhée stores encrypted Argos credentials in cache).
2. **Security:** HTTPS certificate verification, production mode, debug off, keys and credentials outside Git. Verify Composer advisories and document remediation; do not suppress audit failures.
3. **Database:** rehearsal on an isolated restored MariaDB/MySQL snapshot. Verify migration status and concurrency with two sessions; no production migration until approval.
4. **Backups:** encrypted off-host database and application storage backup; retain APP_KEY and Passport keys separately in the secret store. Record checksum, restore time and data reconciliation. Never commit dumps.
5. **Observability:** run smoke.py against staging; record status and latency via monitoring; alert on 503 bursts, token verification errors and scheduler failures. Do not log tokens or profile payloads.
6. **Performance:** measure representative requests (p50/p95), telemetry batching, cache persistence and DB lock contention. Compare against agreed staging baseline; no invented performance certification.
7. **Acceptance:** all workflows green on the combined release SHA; full simulator flight, recovery, revocation and repeat filing; signed acceptance and rollback rehearsal. Lot 20 alone authorizes production rollout.

Commands:
```sh
bash ops/lot19/preflight.sh
python3 ops/lot19/smoke.py --argos https://argos-staging.example.org --promethee https://promethee-staging.example.org
```

Preflight is non-deploying. A successful smoke check only verifies anonymous API rejection, not authenticated user journeys. Existing sessions lacking the encrypted upstream credential must reconnect after lot 18 deployment. Cache eviction or an APP_KEY change may force reauthentication; do not flush cache during active flights without planning.

Rollback: keep services closed, restore prior application commit and compatible dependency lockfiles; if migration is incompatible, restore verified database/storage backup together. Never run destructive rollback automatically. Reconcile PIREPs and journals before reopening.
