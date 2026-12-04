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

## Executable acceptance evidence

Verify the encrypted backup against a trusted, separately retained SHA-256 manifest:

```sh
python3 ops/lot19/verify_backup.py /path/to/backup /path/to/trusted-manifest.json
python3 ops/lot19/benchmark.py --argos https://argos-staging.example.org --promethee https://promethee-staging.example.org --p95-budget-ms 1000
```

On an isolated staging host only, restore a sanitized database into a dedicated database named lot19_rehearsal_*, configure the appropriate service to use it and explicitly confirm isolation before running:

```sh
LOT19_ISOLATED_RESTORE_CONFIRMED=yes php ops/lot19/migration_rehearsal.php promethee lot19_rehearsal_promethee
LOT19_ISOLATED_RESTORE_CONFIRMED=yes php ops/lot19/migration_rehearsal.php airinter-id lot19_rehearsal_argos
```

Review schema, application data and rollback separately; migration success alone does not establish restore or rollback success. Complete a private copy of release-evidence.example.json with independently verified evidence, then run:

```sh
python3 ops/lot19/release_gate.py --revision "$(git rev-parse HEAD)" /path/to/release-evidence.json
```

The gate checks evidence completeness, not authenticity. A human release owner must verify the underlying evidence. The 1000 ms budget above is an example, not an accepted production SLA.
