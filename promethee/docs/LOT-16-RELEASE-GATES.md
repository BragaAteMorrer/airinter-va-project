# Lot 16 — Operational release gates

The merged hardening PRs are not by themselves a production certification.
The operational regression workflow executes the PHP suites separately against
an isolated in-memory test database; its JUnit artifacts are the evidence of
execution, not merely a green syntax check.

## Required before reopening

- All operational regression matrix jobs pass on the combined master commit.
- Hermès and Argos CI pass on the intended release commit.
- On staging with the production database engine/version, use two independent
  pilot sessions to contend for the same aircraft and verify exclusivity.
- Repeat concurrent PIREP finance posting, rejection and recurring-expense
  processing; verify each journal against its transaction totals.
- Verify a migration rehearsal from a sanitized backup, with rollback tested.
- Exercise a full normal flight, an authorized maintenance ferry, a diversion,
  a simulator crash/resume, abandonment, and a repeated final filing.
- Verify that historical PIREPs cannot relocate aircraft after later movements.
- Check expired bids, paused reports, active reports and manual recovery.
- Verify pilot/admin permission boundaries, disabled company access, and SSO
  logout/revocation across Prométhée and Hermès.
- Record evidence (commit, simulator/version, database engine, test outcome)
  and explicitly approve reopening; do not infer readiness from CI alone.

SQLite tests do not establish MySQL/MariaDB row-lock semantics. Real simulator
certification and production backup/restore remain manual release gates.
