# C16G22C4C3C1 - Recovery batch and generation foundation

Local OPS application only. This phase does not enable recovery authentication,
lost-device recovery, TOTP replacement, identity bootstrap, RBAC or business access.
No staging, production, WordPress or remote database connection is used.

## Baseline

Before writes: 6,995 files, manifest SHA-256
`6c3ed37744a06bd6ebf49c15f68010131a0e6e84f3ffd853695d7940b66cfb1e`.
Vendor: 6,462 files, manifest
`25e0a5573813940101edbcd7eb9d427d145a6b1f129084ab00cbc763a69b08e6`.
Composer private-application validation, platform requirements, locked advisory
audit, container, YAML and Twig lints passed before changes.
Runtime: `mrhbazhni-ops-php85:local`, PHP 8.5.12.
No dependencies, lockfiles or vendor files are changed.

## Existing schema and additive compatibility

Frozen `Version20261106000100` owns `ops_mfa_recovery_codes`:
unsigned BIGINT primary key and user FK; ASCII-binary CHAR(32) batch_id;
ASCII-binary VARCHAR(255) code_hash; UTC DATETIME(6) created_at and nullable used_at.
Unique (ops_user_id, code_hash), indexes (ops_user_id, used_at) and
(ops_user_id, batch_id), restrictive user FK.

New `Version20261106000300` adds retained batch metadata and active pointers.
There is no new plaintext column, ENUM or destructive code-row rewrite.
A unique nullable stored-generated active owner enforces at most one ACTIVE
metadata row/user. The pointer has user PK, unique batch ID and a composite
batch/owner/status FK. Its checked status is always ACTIVE: it cannot point
to a terminal batch or another user's batch.
The code table gains only an additive composite batch/owner FK and its index.

Legacy unused batches become ACTIVE; wholly consumed batches become EXHAUSTED.
Ambiguous multiple unused batches/user, cross-owner batch IDs or invalid legacy
identifiers/timestamps abort before DDL. Hashes and real used_at values remain
untouched. MySQL-family DDL is nontransactional; ambiguous history is rejected
before any statement is queued.

Down removes only C1-owned constraints, index and tables. It intentionally
refuses a downgrade while revoked batches retain unused hashes, because old
semantics could resurrect those codes. Reviewed archival is a separate task.
Frozen user/TOTP/replay schemas are unchanged.

## Issuance and lifecycle

- Generator: exactly ten unique canonical values, each from random_bytes(16).
  Uniqueness is checked before hashing. Duplicate candidates retry, with a bounded
  fail-closed limit. Batch identifiers use separate random bytes.
- Canonical syntax: exactly 32 uppercase ASCII hex characters or exactly four
  groups of eight separated by three ASCII hyphens. No trimming, case conversion,
  Unicode normalization or alternate separators. Display: 8HEX-8HEX-8HEX-8HEX.
- Existing OpsRecoveryCodeHasher and configured Symfony auto hasher are reused.
  Existing raw foundation verification remains backward-compatible; any future
  authentication adapter must canonicalize using OpsRecoveryCodeFormat first.
- The existing code repository is adapted to the additive FK/lifecycle, not
  copied. It locks the owner, reads only the current ACTIVE batch, preserves atomic
  consume-once and removes the pointer when the last unused hash is consumed.
  No HTTP/firewall path calls it for recovery authentication in this phase.
- Repository transitions are ACTIVE -> REVOKED or ACTIVE -> EXHAUSTED only,
  with status-qualified writes and no historical deletion/reactivation API.

Initial generation requires normal complete MFA with completion age <=300
seconds, using the injected clock and server UTC marker. Exactly 300 seconds is
accepted; 300 seconds plus one microsecond, future and malformed markers fail.
The same predicate is checked again after the owner lock. It never refreshes the
MFA timestamp. Stale users are directed to a fresh full authentication cycle.

All issuance is an independent transaction. Owner/version/credential snapshot and
current pointer are rechecked under lock. Initial generation requires no ACTIVE
batch and does not increment security_version. A caller-owned outer transaction
or disabled autocommit is rejected; plaintext cannot escape before actual commit.

Regeneration also requires CSRF, explicit confirmation and the exact current
batch identifier. Within the same transaction the old pointer is removed and the
old metadata revoked before inserting the new ACTIVE row. This ordering satisfies
the database one-active invariant at every statement, while rollback restores the
whole old state. New metadata/hashes/pointer and exactly one security_version
increment commit atomically. Old unused hashes remain with used_at NULL.
The current authenticated session is invalidated before the direct response.
Other sessions become invalid through the frozen version comparison.

## HTTP and plaintext policy

Only management routes were added:

- GET /mfa/recovery-codes: status/count only, no database writes.
- POST /mfa/recovery-codes/generate: CSRF + recent normal MFA.
- POST /mfa/recovery-codes/regenerate: same, explicit confirmation + expected lot.

The secret-bearing result is constructed only after COMMIT. It has one consumable
display accessor, redacted debug output, no serializable representation and no
clone operation. Plaintext exists only in transient memory and the intended POST
response body. No session flash, persistence, redirect bridge or redisplay API.
Responses reuse the frozen private/no-store, no-referrer, restrictive CSP and
DENY frame policy. No external assets, scripts, analytics or download mechanism.
The one-time template does not require an authenticated session after regeneration.
If commit succeeds but the HTTP response is lost, codes cannot be recovered:
perform a future authorized regeneration after a fresh complete login.
There is no persisted saved-code acknowledgement or authentication evidence.

Persistence failures roll back without a plaintext result. Infrastructure errors
are replaced by a fixed error without an SQL/hash-bearing previous exception.
No recovery plaintext, hash, CSRF or session ID is deliberately logged. No durable
security audit/C4E implementation is claimed.

## Frozen boundaries

The only existing application security configuration changes are additive
management access rules and explicit default-connection service definitions.
C4C3B COMPLETE, C4C2 authentication/session, C3A crypto/replay, old migrations,
Scheb backup_codes=false and cPanel configuration remain unchanged.
The existing recovery persistence test needs an additive FK-count expectation
and fixture cleanup of the two new tables; old behavior assertions remain.

## NIST benchmark, not certification

This design treats codes as saved recovery / look-up secrets:
CSPRNG generation, 128-bit entropy, hash-only storage, protected recent-MFA
delivery and eventual one-time verification.
Reference: [NIST SP 800-63B-4, look-up secrets and saved recovery codes](https://pages.nist.gov/800-63-4/sp800-63b.html).
No NIST certification or AAL conformance is claimed. Future verification needs
throttling; replacement/recovery notification and security-contact delivery remain
explicit future production gates. This local foundation implements neither.

## QA record

Only tmpfs databases, an internal Docker network and read-only project mounts
were used; no ports or durable Docker volumes.

## QA results

| Gate | MySQL 8.4.13 | MariaDB 11.4.13 |
| --- | --- | --- |
| New focused matrix | 49 tests / 553 assertions | 49 tests / 553 assertions |
| Full suite | 241 tests / 1,814 assertions | 241 tests / 1,814 assertions |
| Real synchronized generate/generate | PASS | PASS |
| Real synchronized regenerate/regenerate | PASS | PASS |
| Real synchronized generate/regenerate | PASS | PASS |
| Eight rollback injections | PASS | PASS |
| Migration up/down/up and legacy backfill | PASS | PASS |
| Frozen schema comparison and unsafe-down guard | PASS | PASS |
| HTTP recent MFA / CSRF / one-time response / session revocation | PASS | PASS |
| Zero rows in all six security tables after suite | PASS | PASS |

No skipped tests, warnings, failures or PHPUnit notices in the final complete
suites. Synchronized workers announce READY before the parent releases both with
GO. Their outputs contain only SUCCESS/REJECTED, never generated secrets.
Failure injection covers batch/code/pointer inserts in both issuance modes,
revocation, and the security-version update. No failed transaction returns an
issuance result.

Private-response checks verify ten exact-format codes, hash-only database
storage, no secrets in session/headers/application logs, no GET redisplay,
second-generation conflict, no external URLs/assets and no recovery-code
authentication through the frozen TOTP firewall. Anonymous, primary-only and
intermediate sessions cannot manage codes; business access remains denied.

Composer validate --strict --no-check-publish, platform requirements and the
current locked security audit passed (0 advisories, 0 abandoned packages).
Container lint, 18 YAML files, 11 Twig files and 82 PHP entrypoint/source/test/
migration/config files passed. No package operation was run.

One initial QA harness attempt used PHPUnit's reserved count() name; it was
renamed to rowCount(). A mock declaration was changed to a stub to remove notices.
A shell quoting issue in the PHP lint command was replaced by a stdin-driven
PHP lint runner. These were corrected before the final passing matrices.

## Exact local change inventory

Five existing files changed:
- `config/services.yaml`
- `config/services_test.yaml`
- `config/packages/security.yaml`
- `src/Security/Mfa/OpsRecoveryCodeRepository.php`
- `tests/Infrastructure/Persistence/MfaPersistenceTest.php`

Eighteen new files:
- `migrations/Version20261106000300.php`
- `src/Security/Mfa/OpsRecoveryBatchRepository.php`
- `src/Security/Mfa/OpsRecoveryBatchConflict.php`
- `src/Security/Mfa/OpsRecoveryBatchService.php`
- `src/Security/Mfa/OpsRecoveryCodeFormat.php`
- `src/Security/Mfa/OpsRecoveryCodeGenerator.php`
- `src/Security/Mfa/OpsRecoveryCodeIssue.php`
- `src/Security/Mfa/OpsRecentMfaRequirement.php`
- `src/Controller/OpsRecoveryCodesController.php`
- `templates/security/recovery_status.html.twig`
- `templates/security/recovery_once.html.twig`
- `templates/security/recovery_unavailable.html.twig`
- `tests/Security/RecoveryCodeFoundationTest.php`
- `tests/Fixtures/RecoveryBatchFixture.php`
- `tests/Fixtures/recovery_batch_worker.php`
- `tests/Infrastructure/Persistence/RecoveryBatchPersistenceTest.php`
- `tests/Functional/RecoveryManagementTest.php`
- `docs/security/recovery-batch-generation-c4c3c1.md`

No files deleted. No unexpected files changed. There is no Git repository at
this application root, so qualification uses SHA-256 inventories rather than
Git status. Neutralizing only the five declared modifications and excluding only
the eighteen declared additions reproduces the exact pre-write full inventory:
`6c3ed37744a06bd6ebf49c15f68010131a0e6e84f3ffd853695d7940b66cfb1e`.
This also covers existing local var files. All 6,462 vendor files, three
Composer/Symfony manifests, old migrations, frozen COMPLETE/crypto/replay/
authentication/session files, old MFA templates, Docker and cPanel files retain
their baseline bytes.

## Cleanup and qualification boundary

Both engines reported zero ops_users, recovery batches/pointers/codes, TOTP
enrollments and replay rows before teardown. Database containers had tmpfs-only
storage, no volume mounts and no published ports. Only the exact name/label-
verified C1 containers and internal network were removed. Final owned container,
volume and network counts are all zero; unrelated Docker resources were untouched.

No persistent application database was migrated. The new migration was executed
only on the owned disposable QA databases. No remote, staging or production
environment was contacted. This is a local foundation ready for independent audit,
not a deployable recovery-authentication or notification feature.

## Final machine-readable result

```text
C16G22C4C3C1_RECOVERY_BATCH_FOUNDATION=PASS
RECOVERY_BATCH_TABLE_CREATED=YES_IN_MIGRATION_AND_EPHEMERAL_QA
RECOVERY_ACTIVE_POINTER_MODEL=OWNER_AND_ACTIVE_STATUS_BOUND
ONE_ACTIVE_BATCH_DB_INVARIANT=PASS
RECOVERY_CODE_COUNT=10
RECOVERY_CODE_ENTROPY_BITS=128
RECOVERY_CODE_FORMAT=8HEX-8HEX-8HEX-8HEX
RECOVERY_CODE_CANONICALIZATION=STRICT_UPPER_ASCII_HEX32
RECOVERY_CODE_GENERATOR=CSPRNG_RANDOM_BYTES_16
PLAINTEXT_UNIQUENESS_CHECK=YES
RECOVERY_CODE_HASHER=SYMFONY_PASSWORD_HASHER_AUTO
RECOVERY_PLAINTEXT_PERSISTED=NO
RECENT_MFA_REQUIREMENT=PASS_EXACT_300_SECONDS
RECOVERY_CODE_GENERATION_STEP_UP_WINDOW=5_MIN
INITIAL_GENERATION_SECURITY_VERSION_INCREMENT=NO
ONE_TIME_DISPLAY=PASS
LOST_RESPONSE_REDISPLAY=IMPOSSIBLE_BY_DESIGN
REGENERATION_ATOMIC=PASS
OLD_BATCH_AFTER_REGENERATION=REVOKED
NEW_BATCH_AFTER_REGENERATION=ACTIVE
REGENERATION_SECURITY_VERSION_INCREMENT=YES
REGENERATION_REQUIRES_RELOGIN=YES
RECOVERY_BATCH_STATE_MACHINE=PASS
RECOVERY_BATCH_CONCURRENCY_MYSQL=PASS
RECOVERY_BATCH_CONCURRENCY_MARIADB=PASS
RECOVERY_CODE_AUTHENTICATION_ENABLED=NO
RECOVERY_AUTHENTICATED_STATE_IMPLEMENTED=NO
TOTP_REPLACEMENT_IMPLEMENTED=NO
BOOTSTRAP_IMPLEMENTED=NO
PASSWORD_ONLY_BUSINESS_ACCESS=DENIED
MFA_COMPLETE_BUSINESS_ACCESS=DENIED_UNTIL_C4D
MYSQL_MATRIX_RESULT=PASS_241_TESTS_1814_ASSERTIONS
MARIADB_MATRIX_RESULT=PASS_241_TESTS_1814_ASSERTIONS
COMPOSER_VALIDATE=PASS
PLATFORM_REQUIREMENTS=PASS
COMPOSER_AUDIT=PASS
SECURITY_ADVISORIES_COUNT=0
ABANDONED_PACKAGES_COUNT=0
PHPUNIT=PASS
CONTAINER_LINT=PASS
YAML_LINT=PASS_18_FILES
TWIG_LINT=PASS_11_FILES
PHP_SYNTAX=PASS_82_FILES
OPS_USERS_DURABLE_COUNT=0
DURABLE_RECOVERY_BATCHES_AFTER_QA=0
DURABLE_RECOVERY_CODES_AFTER_QA=0
C4C_TEST_CONTAINERS_REMAINING=0
C4C_TEST_VOLUMES_REMAINING=0
C4C_TEST_NETWORKS_REMAINING=0
STAGING_ACCESSED=NO
PRODUCTION_ACCESSED=NO
REMOTE_DB_ACCESSED=NO
PRODUCTION_RECOVERY_READY=NO
SAFE_TO_AUDIT_C16G22C4C3C1=YES
SAFE_TO_DEFINE_C16G22C4C3C2=YES
SAFE_TO_START_C16G22C4D=NO
```
