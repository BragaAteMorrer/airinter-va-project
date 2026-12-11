# Lot 20 — Production release and reopening

This branch is stacked on lot 19. It does not authorize or execute production deployment. Prométhée dependency remediation and all lot 19 gates must pass first.

## 20.1 — Release candidate

Freeze the combined revision on master after approved merges. Run the exact-revision CI, dependency audits, staging migration/rollback rehearsal and pilot journeys. Retain the evidence privately. Prepare the release manifest using:

```sh
bash ops/lot20/prepare_release.sh VERSION /secure/lot19-evidence.json /secure/release-candidate
```

Record the candidate SHA and lockfile hashes; never deploy an unreviewed newer revision. Use the existing Hermès build-public-release.ps1 with the selected version without -Publish to prepare artifacts.

## 20.2 — Backup before deployment

Announce the maintenance window and stop new flights; reconcile active sessions and queued telemetry. Stop scheduled writers and workers before taking a consistent encrypted database and storage backup. Preserve APP_KEY, Passport keys, application configuration and previous release separately. Verify backup digests and availability of the tested restoration procedure before touching production.

## 20.3–20.4 — Argos then Prométhée

Keep pilot access closed. Verify the PHP binary and extensions for the resolved locks. Deploy the reviewed revision with composer install --no-dev --prefer-dist --no-interaction (never composer update in production). Apply only rehearsed migrations with explicit operator approval. Preserve identity signing keys and client IDs; never regenerate keys on ordinary deploys. Verify HTTPS, database and persistent cache, then validate Argos and Prométhée separately. Keep maintenance bypass restricted to authorized testers. Do not start scheduled writers until operational readiness is verified.

## 20.5 — Hermès publication

Build the Windows installer, portable archive and MSFS 2024 EFB package from the same revision. Verify checksums and signing policy. Test installation and upgrade on a clean Windows machine. Publish only after explicit release approval; never overwrite existing release assets silently.

## 20.6–20.7 — Production acceptance and reopening

Use a controlled test pilot to validate SSO, reservations, OFP, PIREP, telemetry, recovery, FDM, accounting and aircraft state. Test revocation and reconnection. Record the results against the candidate SHA. Reopen only after all checks pass and a release owner explicitly approves. Resume workers and cron once, verify their next execution, and monitor errors, queues and finance reconciliation.

## Rollback

Keep services closed when a gate fails. Do not automatically reverse migrations. Restore the previous code, locks, configuration and compatible data using the rehearsed recovery procedure; reconcile operations before permitting pilot access. If any data changes occurred after backup, assess and reconcile them before restoring. Do not publish a release or tag merely because an artifact build succeeds.
