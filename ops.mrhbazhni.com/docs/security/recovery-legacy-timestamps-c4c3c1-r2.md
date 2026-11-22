# C16G22C4C3C1-R2 - Legacy recovery timestamp pre-DDL hardening

Local narrow repair of the unfrozen Version20261106000300 migration.
No compensating migration, dependency operation or persistence/authentication
service change. No staging, production, remote database or WordPress access.

## Baseline and R1 finding

The unchanged C1/R1 project inventory before this repair contains 7,013 files:
`230bc9353d3ff711dd80e0437b25a320a08ce337f366df71029089b96ab7c29f`.
The vendor inventory remains 6,462 files:
`25e0a5573813940101edbcd7eb9d427d145a6b1f129084ab00cbc763a69b08e6`.

R1 found that an aggregate MIN(created_at)/MAX(used_at) check could miss
invalid dates and per-row backdating, especially inside mixed batches.
The migration has only run on disposable QA schemas and is not closed/frozen;
the repair therefore modifies it in place, not through a new migration.

## Exact pre-DDL order

1. Verify the MySQL-family platform.
2. Read explicit legacy columns id, ops_user_id, batch_id, created_at, used_at,
   ordered by id. A missing table/column fails this prerequisite read before DDL.
3. Stream every row through strict timestamp validation.
4. Only after the entire iterator succeeds, read aggregate batch history and
   preserve existing identifier, owner and multiple-unused-batch checks.
5. Only after all preflight checks succeed, queue the existing six SQL statements.
   All schema, backfill, pointer and FK SQL remains unchanged.

Every invalid timestamp throws Doctrine AbortMigration, with a stable category:
invalid_created_at, missing_used_at, invalid_used_at or used_before_created.
The diagnostic includes a validated row ID and batch ID (or [invalid]), never
code_hash, code plaintext, raw timestamp payload or credentials.
The SELECT does not fetch code_hash at all.

Preflight SELECTs are legitimate database reads. Invalid-history evidence reports
zero DDL statements queued/executed, NOT zero SQL queries overall.

## Accepted raw datetime forms

DBAL scalar strings only, explicit UTC interpretation:
- YYYY-MM-DD HH:MM:SS
- YYYY-MM-DD HH:MM:SS.ffffff (exactly six fractional digits)

Use the portable MySQL/MariaDB DATETIME year range 1000 through 9999.
Two-digit month/day/hour/minute/second fields and a real calendar date are
required. No spaces, timezone suffixes, partial dates, zero components,
calendar normalization, leap-second normalization or arbitrary fractional widths.

A whole-second representation receives .000000 only in the temporary comparison
value. Round-trip DateTimeImmutable parsing must reproduce that value exactly.
Nothing is written back to the legacy table and valid microseconds are retained.
created_at is required; used_at may be NULL. A non-NULL used_at must be valid
and greater than or equal to that SAME row's created_at, including microseconds.
Equality is allowed.

The old additional aggregate chronology gate remains, but it now compares parsed
datetime values. Focused QA caught that lexical comparison could reject equal
instants if one valid driver representation omitted .000000; that is corrected
within this same migration. Aggregates derive metadata only after row validation.

## Focused regression coverage

Memory connection double has no real driver/DB connection. It verifies exact
row-read SQL, refuses aggregates before the row iterator completes and rejects
all statement execution. Each invalid test asserts an empty migration SQL queue,
zero executed statements and at least one preflight read.

Coverage includes zero/missing/invalid dates and types, impossible calendars,
invalid clock fields, invalid fractions, microsecond backdating, mixed and fully
consumed histories whose aggregates hide backdating, duplicate unused batches,
cross-owner batch IDs and invalid identifiers. Valid cases cover whole seconds,
explicit/omitted zero fractions, microseconds, equality, leap day, unused,
mixed and fully consumed batches.

Real-engine tests run only on explicit disposable QA hosts guarded by the existing
RecoveryBatchFixture contract. Each test removes the C1 additive structures to
construct the actual legacy table, captures its schema/data, invokes the actual
migration and proves rejected history leaves schema and rows unchanged with zero
queued/executed DDL.

Zero-date and partial-date fixtures use sql_mode='' on the owned QA DML
connection only; its original mode is restored BEFORE migration preflight.
The migration connection retains its normal mode. No server/global mode changes.
These QA-only legacy fixtures are not repairs to application data.

Valid unused/mixed/fully-consumed/equal-time fixtures exercise up/down/up,
metadata dates/status, pointer presence, composite FKs, unchanged code hashes
and exact used_at/created_at values. Existing unsafe-down refusal and the entire
prior recovery/authentication/session/concurrency matrix are also rerun.

## Results

| Gate | MySQL 8.4.13 | MariaDB 11.4.13 |
| --- | --- | --- |
| Focused memory + actual legacy migration matrix | 63 tests / 470 assertions | 63 tests / 470 assertions |
| Full regression matrix | 304 tests / 2,284 assertions | 304 tests / 2,284 assertions |
| Nine invalid-history cases, zero queued/executed DDL | PASS | PASS |
| Valid unused/mixed/consumed/equal up/down/up | PASS | PASS |
| Legacy schema unchanged on rejection | PASS | PASS |
| Hashes / created_at / used_at unchanged | PASS | PASS |
| Composite FK and active pointer behavior | PASS | PASS |
| Existing unsafe-down refusal | PASS | PASS |
| All six security tables empty after QA | PASS | PASS |

The independent memory-only run passed 50 tests / 323 assertions.
Both full matrices have zero skips, failures, errors, warnings or notices.
The new 63 tests account exactly for the increase from 241/1,814 to 304/2,284.

Both engines accepted the deliberately permissive QA session zero-date fixtures;
no engine-limitation fallback or skip was necessary. Their rejection occurred
under restored normal modes before any migration DDL, leaving the actual legacy
schema and row snapshots unchanged. No historical record was repaired in place.

All ten addSql argument expressions, including up/backfill/down, were compared
with PHP tokens against the original C1 migration (SHA-256
`ace668b0c7ffceac54966225dba4ef91da5b77e36f1294e14c5c6af838bb4d55`).
They are unchanged. The original unsafe-downgrade guard is unchanged.
Only the read-side timestamp preflight and its aggregate comparison were repaired.
A future deployment still needs controlled/quiescent legacy writers; this
local fix does not make MySQL-family DDL transactional or perform a live migration.

Composer validate --strict --no-check-publish, check-platform-reqs and the current
locked security audit passed, with zero advisories and abandoned packages.
Container lint, 18 YAML files, 11 Twig files and 85 PHP files passed.
No package operation, vendor modification or lockfile regeneration occurred.

## Exact changes and integrity

One existing file modified:
- migrations/Version20261106000300.php

Four files created:
- tests/Fixtures/RecoveryMigrationMemoryConnection.php
- tests/Security/RecoveryMigrationPreflightTest.php
- tests/Infrastructure/Persistence/RecoveryLegacyTimestampMigrationTest.php
- docs/security/recovery-legacy-timestamps-c4c3c1-r2.md

No files deleted. No unexpected changes. The full inventory, after neutralizing
only that migration change and those four additions, reproduces the exact
C1/R1 baseline manifest recorded above. Existing tests, application services,
routes, templates, code generation/canonicalization/hashers, MFA/session behavior,
C4B/C4C1/C3A migrations, crypto/replay, Docker historical files, Composer/Symfony
manifests, vendor and cPanel files remain byte-for-byte unchanged.

## Cleanup and qualification boundary

MySQL and MariaDB each reported zero ops_users, recovery batches/pointers/codes,
TOTP and replay rows after the complete suites. The exact ownership-verified R2
containers and internal network were removed; no Docker volumes were created.
Final R2 container/volume/network counts are 0/0/0. Unrelated Docker resources
were not modified.

The migration was executed only against disposable tmpfs QA databases, never
against a persistent application, staging, production, remote or WordPress DB.
Recovery authentication stays disabled. This R2 result permits independent
C1 re-audit, not C4C3C2 implementation or C4D.

## Final result

```text
C16G22C4C3C1_R2_LEGACY_TIMESTAMP_HARDENING=PASS
C4C3C1_MIGRATION_MODIFIED_IN_PLACE=YES
NEW_MIGRATION_CREATED=NO
ROW_LEVEL_TIMESTAMP_VALIDATION=YES
ROW_VALIDATION_BEFORE_FIRST_DDL=YES
ZERO_CREATED_AT_REJECTED=YES
ZERO_USED_AT_REJECTED=YES
ANTIDATED_USED_AT_REJECTED=YES
MIXED_BATCH_HIDDEN_ANTIDATED_ROW_REJECTED=YES
VALID_MIXED_BATCH=PASS
VALID_FULLY_CONSUMED_BATCH=PASS_EXHAUSTED
VALID_UNUSED_BATCH=PASS_ACTIVE
DATETIME6_PRECISION_PRESERVED=YES
AGGREGATES_USED_ONLY_AFTER_ROW_VALIDATION=YES
INVALID_HISTORY_DDL_STATEMENTS_QUEUED=0
INVALID_HISTORY_DDL_STATEMENTS_EXECUTED=0
MYSQL_INVALID_HISTORY_PRE_DDL_REJECTION=PASS
MARIADB_INVALID_HISTORY_PRE_DDL_REJECTION=PASS
LEGACY_TIMESTAMPS_AUTO_REPAIRED=NO
LEGACY_HASHES_REWRITTEN=NO
EXISTING_AMBIGUITY_GATES_REGRESSION=PASS
UNSAFE_DOWNGRADE_REFUSED=YES
MYSQL_MATRIX_RESULT=PASS_304_TESTS_2284_ASSERTIONS
MARIADB_MATRIX_RESULT=PASS_304_TESTS_2284_ASSERTIONS
COMPOSER_VALIDATE=PASS
PLATFORM_REQUIREMENTS=PASS
COMPOSER_AUDIT=PASS
SECURITY_ADVISORIES_COUNT=0
ABANDONED_PACKAGES_COUNT=0
PHPUNIT=PASS
CONTAINER_LINT=PASS
YAML_LINT=PASS_18_FILES
TWIG_LINT=PASS_11_FILES
PHP_SYNTAX=PASS_85_FILES
OPS_USERS_DURABLE_COUNT=0
DURABLE_RECOVERY_BATCHES_AFTER_QA=0
DURABLE_RECOVERY_CODES_AFTER_QA=0
C4C_TEST_CONTAINERS_REMAINING=0
C4C_TEST_VOLUMES_REMAINING=0
C4C_TEST_NETWORKS_REMAINING=0
STAGING_ACCESSED=NO
PRODUCTION_ACCESSED=NO
REMOTE_DB_ACCESSED=NO
SAFE_TO_REAUDIT_C16G22C4C3C1=YES
SAFE_TO_DEFINE_C16G22C4C3C2=NO
SAFE_TO_START_C16G22C4D=NO
```
