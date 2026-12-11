# Fleet-V2 Capstone Documentation (Phase 7)

This folder documents how Fleet-V2 stores, secures, retrieves, backs up and restores its data, and how a release should be prepared for HostForge. It was written from the `feat/capstone-corrections` branch at commit `b0b60c8`.

Production facts that could not be confirmed from the repository are marked **pending**. Nothing in this folder was verified against the production server, database, HostForge console or backups.

## Evidence labels

Every claim in these documents uses one of these labels.

| Label | Meaning |
|---|---|
| **[RV] Repository verified** | Read directly from code, configuration, migrations, Docker files or Git history in this branch. |
| **[TV] Automated-test verified** | Covered by a Pest or Node test in this branch that passed. The baseline was 4,218 PHP passed, 1 skipped; JS 82/82. Tests run on SQLite `:memory:`. |
| **[PP] Production verification pending** | Has to be confirmed by the system owner on the real HostForge environment. |
| **[PO] Proposed operational policy** | A recommendation. It is not in place until the owner adopts it. |

SQLite test results do not prove MySQL or MariaDB behaviour, such as locking, deadlocks, strict mode or collation. Those claims stay **[PP]** until they are checked in an isolated MySQL or MariaDB environment.

## Documents

| Document | Purpose |
|---|---|
| [DATABASE-ARCHITECTURE.md](DATABASE-ARCHITECTURE.md) | Where data lives, configuration inventory, storage, cache/session/queue, data flows |
| [DATABASE-SCHEMA-AND-ERD.md](DATABASE-SCHEMA-AND-ERD.md) | High-level and detailed ERDs (Mermaid), table catalogue, migration inventory since `ad3f634` |
| [DATABASE-DATA-DICTIONARY.md](DATABASE-DATA-DICTIONARY.md) | Field-level dictionary for the core and corrected tables, stored vs computed values |
| [DATABASE-SECURITY-AND-BACKUP.md](DATABASE-SECURITY-AND-BACKUP.md) | Security controls, raw SQL review, encryption distinctions, backup strategy, restore and disaster-recovery runbook |
| [HOSTFORGE-DEPLOYMENT-RUNBOOK.md](HOSTFORGE-DEPLOYMENT-RUNBOOK.md) | Pre-deployment, deployment and post-deployment steps for a release |
| [PRODUCTION-VERIFICATION-CHECKLIST.md](PRODUCTION-VERIFICATION-CHECKLIST.md) | Safe read-only commands for the system owner, plus the scheduler and notification verification plan |
| [INTEGRATION-ARCHITECTURE.md](INTEGRATION-ARCHITECTURE.md) | LOG1, LOG2, Clinical 1, Finance, Clinical 2 status, dispatch decision support and route optimization |
| [CAPSTONE-CORRECTIONS-TRACEABILITY.md](CAPSTONE-CORRECTIONS-TRACEABILITY.md) | Panel corrections mapped to commits, files, tests and remaining verification |
| [RELEASE-READINESS-RISKS.md](RELEASE-READINESS-RISKS.md) | Release risk register with severity, blocking status, owner and phase |
| [CAPSTONE-DEFENSE-GUIDE.md](CAPSTONE-DEFENSE-GUIDE.md) | A plain-language explanation for the panel defense |

## Ground rules for these documents

- They contain no credentials, keys, tokens, passwords or `.env` values. Environment variables appear **by name only**.
- They do not state a data-centre location, database version, backup schedule or retention period for production, because none is recorded in the repository.
- Existing root-level runbooks (`CLINICAL1-*.md`, `FINANCE-EXPENSE-RELEASE-RUNBOOK.md`) are earlier project documentation. They are cited, not replaced.
