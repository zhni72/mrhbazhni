# C16G22C4C3A-R3 - Expired TOTP replay collision hardening

Qualification: PASS for local security/correctness repair only.
No MFA enrollment/challenge is enabled. C4C3B is not authorized.
This supersedes only the expiry/correctness limitation documented in R2.

## Baseline and scope

- R2 project rehashed before edits: 6,840 files.
- Full baseline SHA-256 manifest:
  `42a39d61938dcb23268b697f81c22dcad44e1fe616277135b6c049312269e1b9`.
- It matches the reported R2 final manifest exactly.
- C16G22C4C3A_R2_REPLAY_HARDENING=PASS remains the verified starting baseline.
- Runtime: mrhbazhni-ops-php85:local, PHP 8.5.12.
- No dependency, environment, configuration, crypto, Scheb integration or
  migration change. All historical Docker/cPanel and C4C2 auth/session files
  remain byte-for-byte unchanged.
- Vendor: 6,324 files, unchanged manifest:
  `01816f85a70d1ad0d586910bce15b7316fc01e85c9cd681a2dadd46bb5f107d3`.

## Files changed

Existing files:
1. src/Security/Mfa/OpsTotpReplayRepository.php
   - add one parameterized, expiry-aware DELETE for the exact user/fingerprint;
   - keep the atomic INSERT and its UNIQUE constraint authoritative;
   - classify a duplicate as REUSED only when raised by INSERT;
   - classify every DELETE exception as INFRASTRUCTURE_FAILURE.
2. tests/Security/MfaReplayTest.php
   - update SQL-call expectations for DELETE followed by INSERT;
   - preserve exact replay, cache-failure, input and INSERT-failure regressions;
   - add native Passport rejection and direct classification tests for DELETE
     storage exceptions, including a synthetic unique exception during DELETE.
3. tests/Infrastructure/Persistence/TotpReplayPersistenceTest.php
   - controlled-clock expiry sequence and microsecond boundary cases;
   - user/fingerprint/active-row isolation;
   - synchronized no-history, expired-history and active-history workers.
4. tests/Infrastructure/Persistence/MfaPersistenceTest.php
   - one test-only ORDER BY ORDINAL_POSITION on metadata column inspection.

New file:
- docs/security/expired-totp-replay-collision-r3.md

No file removed. One application implementation file changed; three test files
changed. No new class, service, route, schema object or migration.

## Exact expiration contract

Expired means:

```text
expires_at <= injected now, converted to UTC with six fractional digits
```

The repository uses the same immutable now value for reclamation and insertion.
It does not use server-local time, NOW(), CURRENT_TIMESTAMP or wall-clock sleeps.
The existing subscriber still obtains now through ClockInterface and keeps its
120-second expiry policy.

For one exact scoped claim:

```sql
DELETE FROM ops_mfa_totp_replays
WHERE ops_user_id = ?
  AND code_fingerprint = ?
  AND expires_at <= ?
```

User ID, binary digest and UTC time are bound parameters. The existing composite
UNIQUE (ops_user_id, code_fingerprint) bounds this match to at most one row.
This is not a global expiry sweep; unrelated rows are not reclaimed.

The existing parameterized INSERT immediately follows. No SELECT-before-INSERT
security decision was added.

## Security and concurrency

- Active matching row: DELETE changes zero rows; INSERT hits UNIQUE -> REUSED.
- Expired matching row: DELETE removes the old row; INSERT creates a fresh claim.
- Immediate retry of the new claim: REUSED.
- Any DELETE failure: INFRASTRUCTURE_FAILURE; INSERT is not attempted.
- Any non-duplicate INSERT failure: INFRASTRUCTURE_FAILURE.
- Duplicate INSERT: REUSED.
- The outer-transaction / DBAL autocommit safety guard is unchanged.

The DELETE and INSERT remain DBAL-managed autocommitted statements. The UNIQUE
constraint arbitrates the competing INSERTs. A concurrent DELETE cannot remove a
fresh replacement whose expiry is later than the captured now.

Scheb still verifies cryptographic validity before the existing subscriber calls
claim(). Reused or failed claims still raise the same generic authentication
exception before native credentials resolution/MFA completion. No fallback to
cache, best effort or accepted authentication is added.

A DELETE can successfully remove an expired row before a later INSERT fails.
That request remains rejected; only expired history has been removed, never an
active replay claim.

## Clock and isolation tests

All expiry movement uses MockClock::modify(), not sleep().

The sequence explicitly proves:
1. claim a synthetic code;
2. retry while active -> REUSED;
3. move past expiry;
4. same user/fingerprint -> SUCCESS;
5. immediate retry -> REUSED.

Independent boundary fixtures prove:
- expiry minus one microsecond -> REUSED;
- exactly at expiry -> SUCCESS;
- expiry plus one microsecond -> SUCCESS.

An explicit +02:00 fixture verifies UTC conversion and DATETIME(6) precision.

Scope tests preserve:
- another expired digest under the same user;
- identical digest bytes under a different user;
- an unexpired matching active claim;
- the other user's and unrelated rows' original IDs/timestamps/data.

The identical-bytes, different-user fixture deliberately exercises the user-ID
SQL predicate, even though normal HMAC creation already binds the user ID.

## Real-worker concurrency evidence

Both PHP workers validate the same synthetic native TOTP. A priority-2048 VALID
event barrier stops them before the existing priority-1024 replay subscriber.
The parent waits for BOTH READY messages, then releases both GO messages.

| Initial scoped history | Required and observed result |
| --- | --- |
| No history | One SUCCESS, one REJECTED; one active row |
| Expired matching row | One fresh SUCCESS, one REJECTED; one active replacement row |
| Already-active matching row | Both REJECTED; original row ID/time preserved |

A subsequent direct claim is REUSED in every case. The active-row case correctly
has no new success because that code was already consumed before either worker.

These cases run against actual MySQL/MariaDB repositories, not mocked SQL.
No raw OTP, fingerprint or test key is printed by the worker protocol.

## Focused-before-full QA

| Gate | MySQL 8.4.13 | MariaDB 11.4.13 |
| --- | --- | --- |
| Focused replay tests | 49 tests / 254 assertions PASS | 49 tests / 254 assertions PASS |
| Final full suite | 160 tests / 945 assertions PASS | 160 tests / 945 assertions PASS |
| Exact expiry / future repeated code | PASS | PASS |
| Expired concurrent replacement | PASS | PASS |
| First-use and active-history concurrency | PASS | PASS |
| User/digest isolation | PASS | PASS |
| Recovery consume-once / concurrency | PASS | PASS |
| Users / TOTP / recovery / replay after QA | 0 / 0 / 0 / 0 | 0 / 0 / 0 / 0 |

The first MySQL full run exposed an older metadata test that assumed the order
of information_schema.COLUMNS without ORDER BY. The same columns were returned
in a different order; there was no migration defect. Only the test query gained
ORDER BY ORDINAL_POSITION. Its expected schema assertion was preserved.
The corrected test passed on both engines (1 test / 13 assertions each), then
both complete suites were rerun and passed.

Other gates:
- Composer validate --strict --no-check-publish: PASS.
- Composer check-platform-reqs: PASS.
- Current composer audit --locked --no-interaction: exit 0, 0 advisories,
  0 abandoned packages.
- Container lint: PASS.
- YAML: 18 files PASS.
- Twig: 4 files PASS.
- PHP syntax: 55 files PASS; the metadata test was linted again after its
  one-line query adjustment.

## Correctness versus storage maintenance

Scoped reclamation makes authentication correctness independent of global
cleanup. A legitimate future occurrence of a previously used numeric value can
obtain one fresh claim after expiry even if no maintenance job has run.

This is NOT complete retention management. Unused expired fingerprints may
remain in the table. A future bounded global maintenance job may reclaim them
for storage hygiene only. No job, cron or global DELETE is added here.

## Frozen behavior and boundaries

Unchanged:
- six ASCII digits, reject non-canonical input without transformation;
- HMAC-SHA256, OPS_MFA_REPLAY_KEY separation and key version;
- native Scheb CHECK/VALID event integration;
- six digits / 30 seconds / SHA1 / leeway zero;
- cache replay gate disabled;
- recovery-code implementation and its atomic consume-once contract;
- all four existing migrations and their constraints;
- C4C2 primary authentication/session enforcement.

No MFA route, enrollment, QR, recovery UI, completion marker or administrator
bootstrap was added. Password-only business access remains denied.

## Cleanup and external safety

Only local Docker schemas were used, with owned .invalid fixtures, an internal
network, no published DB port and tmpfs data. Runtime accounts retained
table-scoped DML rights; migration accounts were schema-scoped.

Both R3 database containers and their network were checked by exact names and
ownership labels before targeted deletion. No persistent volume existed.
Owned QA containers/volumes/networks remaining: 0/0/0. Other Docker applications
were left running and untouched.

No staging, production, remote database, live WordPress, email, payment, order or
reservation was accessed or modified.

## Final flags

```text
C16G22C4C3A_R3_EXPIRED_REPLAY_FIX=PASS
REPLAY_EXPIRY_COMPARISON=EXPIRES_AT_LE_INJECTED_UTC_NOW
EXPIRED_MATCH_RECLAMATION_IMPLEMENTED=YES
EXPIRED_REPLAY_RECLAMATION_FAILURE=FAIL_CLOSED
SAME_CODE_BEFORE_EXPIRY=REUSED
SAME_CODE_AFTER_EXPIRY=PASS
REPLAY_EXPIRY_BOUNDARY=PASS
EXPIRED_REPLAY_CONCURRENCY_MYSQL=PASS
EXPIRED_REPLAY_CONCURRENCY_MARIADB=PASS
ACTIVE_REPLAY_CONCURRENCY_REGRESSION=PASS
REPLAY_RECLAMATION_DB_FAILURE_FAIL_CLOSED=PASS
REPLAY_USER_SCOPE_ISOLATION=PASS
GLOBAL_REPLAY_CLEANUP_REQUIRED_FOR_CORRECTNESS=NO
GLOBAL_RETENTION_MAINTENANCE_DEFERRED=YES
AUTH_CORRECTNESS_DEPENDS_ON_GLOBAL_CLEANUP=NO
TOTP_INPUT_CANONICAL_FORM=6_ASCII_DIGITS_EXACT
REPLAY_STORAGE_FAILURE_BEHAVIOR=FAIL_CLOSED
SCHEB_CODE_REUSE_CACHE_SECURITY_GATE=DISABLED
TOTP_DIGITS=6
TOTP_PERIOD=30
TOTP_ALGORITHM=SHA1
TOTP_LEEWAY=0
RECOVERY_CODE_REGRESSION=PASS
VENDOR_FILES_CHANGED=0
NEW_MIGRATIONS=0
EXISTING_MIGRATIONS_CHANGED=0
MFA_CHALLENGE_IMPLEMENTED=NO
MFA_ENROLLMENT_IMPLEMENTED=NO
MFA_COMPLETE_MARKER_GRANTED=NO
PASSWORD_ONLY_BUSINESS_ACCESS=DENIED
MYSQL_MATRIX_RESULT=PASS_160_TESTS_945_ASSERTIONS
MARIADB_MATRIX_RESULT=PASS_160_TESTS_945_ASSERTIONS
COMPOSER_VALIDATE=PASS
PLATFORM_REQUIREMENTS=PASS
COMPOSER_AUDIT=PASS
SECURITY_ADVISORIES_COUNT=0
ABANDONED_PACKAGES_COUNT=0
PHPUNIT=PASS_BOTH_ENGINES
CONTAINER_LINT=PASS
YAML_LINT=PASS_18_FILES
TWIG_LINT=PASS_4_FILES
PHP_SYNTAX=PASS_55_FILES
OPS_USERS_DURABLE_COUNT=0
DURABLE_REPLAY_ROWS_AFTER_QA=0
C4C_TEST_CONTAINERS_REMAINING=0
C4C_TEST_VOLUMES_REMAINING=0
C4C_TEST_NETWORKS_REMAINING=0
STAGING_ACCESSED=NO
PRODUCTION_ACCESSED=NO
REMOTE_DB_ACCESSED=NO
SAFE_TO_FINAL_AUDIT_C16G22C4C3A=YES
SAFE_TO_DEFINE_C16G22C4C3B=NO
```

