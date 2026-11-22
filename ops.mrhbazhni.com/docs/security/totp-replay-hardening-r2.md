# C16G22C4C3A-R2 - TOTP replay hardening

Qualification: PASS for local security foundation repair only.
No MFA challenge/enrollment or production deployment is enabled.
This document supersedes the cache-replay sections of the historical C4C3A report.

## Baseline and integrity

- Pre-write project: 6,828 files.
- Full SHA-256 manifest (ordinal-sorted path|hash lines):
  `a7059fc637a9f3d6e44fcb5ab0e1f93df36f8a41c3dc0398a016e7e497c3c672`.
- This matched the R1 baseline exactly.
- Vendor: 6,324 files; SHA-256 manifest before and after implementation:
  `01816f85a70d1ad0d586910bce15b7316fc01e85c9cd681a2dadd46bb5f107d3`.
- Baseline and final Composer validate/platform/security and all lints passed.
- No dependency changes, recipe runs, vendor patches or package fork.
- Runtime: mrhbazhni-ops-php85:local, PHP 8.5.12.
- Composer JSON/lock, symfony.lock, environment files, C4B/C4C1/C4C3A
  migrations, C4C2 auth/session implementation and all historical Docker/cPanel
  artifacts are unchanged.

## Changeset

Existing files modified:
- config/packages/scheb_two_factor.yaml: remove the filesystem replay pool and
  set code_reuse_cache explicitly to null. TOTP provider remains enabled as a
  service; no firewall two_factor node was added.
- config/services.yaml: bind the separate optional replay-key environment input
  and the default OPS DBAL connection to the replay repository.
- config/services_test.yaml: private-service aliases for local QA only.
- src/Security/Mfa/OpsTotpVerificationIdentity.php: add getOpsUserId(), exposing
  only the already-held opaque user ID. No OpsUser or session-serialization edit.
- tests/Security/MfaFoundationTest.php: update expected cache configuration.
- tests/Infrastructure/Persistence/MfaPersistenceTest.php: scope the pre-existing
  FK assertion to its two owned MFA tables, allowing the additive replay FK.

New files:
- migrations/Version20261106000200.php
- src/Security/Mfa/OpsTotpCodeInput.php
- src/Security/Mfa/OpsTotpReplayFingerprint.php
- src/Security/Mfa/OpsTotpReplayFingerprinter.php
- src/Security/Mfa/OpsTotpReplayClaim.php
- src/Security/Mfa/OpsTotpReplayRepository.php
- src/Security/Mfa/OpsTotpReplaySubscriber.php
- tests/Security/MfaReplayFixture.php
- tests/Security/MfaReplayTest.php
- tests/Security/MfaReplayConfigurationTest.php
- tests/Infrastructure/Persistence/TotpReplayPersistenceTest.php
- docs/security/totp-replay-hardening-r2.md

Total: 6 existing application files changed, 12 new files, none deleted.

## Canonical input and fingerprint contract

OpsTotpCodeInput accepts exactly six ASCII decimal digits using
`/\A[0-9]{6}\z/D`. It returns the input unchanged. It rejects spaces, tabs,
newlines, full-width digits, NUL, empty input and wrong lengths. There is no trim,
Unicode conversion, separator removal or alternate accepted representation.

OpsTotpReplayFingerprinter uses PHP hash_hmac SHA-256 with raw 32-byte output.
The authenticated input has an unambiguous NUL-separated application/context/
version/user-ID/code structure:

`Mrhbazhni OPS + TOTP replay + v1 + opaque user ID + canonical code`

The only key input is OPS_MFA_REPLAY_KEY: strict canonical standard base64 encoding
of exactly 32 decoded bytes. It never falls back to OPS_MFA_ENCRYPTION_KEY,
APP_SECRET, database credentials, WordPress or a bridge key. Actual independent
per-environment secret delivery remains a future deployment control.
No real key is committed, generated for operational use or printed.

Version 1 is stored in the ledger. No automatic rotation is implemented.
Key changes must not invalidate replay tracking for still-valid codes; rotation
needs a separately reviewed overlap/drain procedure before real MFA use.

Fingerprints and key material are hidden from ordinary debug/JSON/export output;
replay material and services reject serialization. Only the DBAL bind boundary
reads digest bytes. No logger is added and driver exceptions are not chained
into externally surfaced authentication failures.

## Replay ledger schema

Only the new migration creates ops_mfa_totp_replays:

| Column | Definition |
| --- | --- |
| id | BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, primary key |
| ops_user_id | BIGINT UNSIGNED NOT NULL |
| code_fingerprint | BINARY(32) NOT NULL |
| key_version | SMALLINT UNSIGNED NOT NULL, CHECK >= 1 |
| used_at | DATETIME(6) NOT NULL, explicit application UTC |
| expires_at | DATETIME(6) NOT NULL, CHECK > used_at |

- InnoDB, utf8mb4_bin table collation.
- UNIQUE uniq_ops_mfa_totp_replay_user_code (ops_user_id, code_fingerprint).
- INDEX idx_ops_mfa_totp_replay_expiry (expires_at).
- FK fk_ops_mfa_totp_replay_user -> ops_users.id, RESTRICT delete/update.
- No plaintext OTP, TOTP seed, replay key or SQL ENUM.
- down() drops only the replay table.

## Atomic and fail-closed storage

claim() performs one parameterized INSERT; no SELECT-before-INSERT, no
check-then-write, no cache fallback and no inline cleanup.

Outcomes:
- one committed row: SUCCESS;
- duplicate UNIQUE violation: REUSED;
- other storage exception, zero-row write, active caller transaction or disabled
  DBAL autocommit: INFRASTRUCTURE_FAILURE.

The connection must use DBAL-managed autocommit with no active outer transaction.
This prevents an authentication path from continuing on a claim that a later
outer rollback could erase. There is no new connection credential or DB engine.

The uniqueness key is per user. Two users may independently submit the same
numeric TOTP. The digest additionally binds the user ID for domain separation.

## Supported native integration and failure propagation

The autoconfigured application subscriber listens only to the installed Scheb
TOTP-specific events, priority 1024 for both:

1. TotpCodeEvents::CHECK -> reject non-canonical input before Scheb's whitespace
   removal, TOTP object construction or cryptographic validation.
2. Native Scheb/OTPHP validation returns valid.
3. TotpCodeEvents::VALID -> compute the HMAC and claim the ledger.
4. Only SUCCESS allows the provider to return true.

Installed Scheb 8.7 ordering:
- TotpAuthenticator::checkCode() dispatches VALID after verify(), before returning.
- CheckTwoFactorCodeListener calls the provider before generic CODE_VALID and
  before AbstractCheckCodeListener marks the credentials badge resolved.
- Symfony AuthenticatorManager checks the passport before token creation and
  catches AuthenticationException as authentication failure.

Unit tests traverse the actual native provider, CheckTwoFactorCodeListener and
Passport credentials badge. They prove that a storage exception after native
TOTP validity prevents generic CODE_VALID and badge resolution. It therefore
cannot advance to MFA completion/token creation through that chain.

All rejection causes use Scheb InvalidTwoFactorCodeException with its existing
code_invalid message key and no previous driver exception. Reuse, infrastructure
failure, missing key and invalid input are not distinguished to the user.
No UI or authentication-success handler is added.

Generic code_reuse_cache is null. Scheb may still show its default duration of
60 seconds in debug:config, but that cache is not a security gate and is not used
by OPS TOTP replay. Recovery-code paths are not coupled to these dedicated events.

## Retention and deferred work

TOTP remains six digits / SHA1 / 30 seconds / leeway zero.
Replay expiry is now +120 seconds, preserving microseconds and converting to UTC.
The UNIQUE constraint, not expiry lookup, is authoritative.

No inline UPDATE/DELETE, expiry reclamation, scheduled cleanup or cron is added.
Even an expired row still rejects a repeated digest until separately approved
cleanup. This is conservative: numeric-code collisions can otherwise cause
false rejections if old rows accumulate. Review bounded expired-row cleanup,
clock assumptions and key rotation before functional/production MFA.

## Explicit security regression evidence

| Required case | Evidence |
| --- | --- |
| R1_SPACED_CODE_BYPASS | Every non-canonical variant throws before the native factory is called |
| Unicode / tabs / newline / NUL | Rejected unchanged; no transform or SQL |
| EXACT_REPLAY | First valid native TOTP succeeds, second is rejected |
| R1_FAIL_OPEN_CACHE | Old native cache listener is simulated with read failure, write failure and unavailable cache; ledger still rejects replay |
| DB_FAILURE_FAIL_CLOSED | Failure during INSERT after valid TOTP propagates as generic authentication failure, unresolved badge, no generic success |
| Missing replay key | Valid TOTP is rejected before SQL; anonymous container boot remains possible |
| Uncommitted claim | Active outer transaction and disabled autocommit fail closed |
| Zero-row write | Fails closed |
| Event ordering | native validity -> committed claim -> generic code-valid -> badge resolution |
| DIFFERENT_USER_SCOPE | Two users with the same valid numeric code both succeed independently |
| CONCURRENT_DOUBLE_SUBMIT | Two real PHP workers reach a barrier AFTER crypto and BEFORE claim; parent waits for both READY, then releases both GO |
| Concurrency result | Exactly one SUCCESS and one REJECTED; exactly one ledger row; subsequent repository claim is REUSED |

Concurrency uses real MySQL/MariaDB claims, not a mocked repository. Synthetic
keys are passed to isolated child processes through stdin, never command-line
arguments, files or logs. Worker output contains only barrier/result labels.
All fixtures use example.invalid addresses and are explicitly cleaned up.

The first unit run caught an incorrect DBAL API name; it was corrected to the
installed isAutoCommit() API before qualification. PHPUnit notices about mock
expectations were resolved by asserting the exact two INSERT attempts.

## Final QA

| Gate | Result |
| --- | --- |
| No-DB replay unit / effective-config tests | 34 tests / 114 assertions PASS |
| MySQL 8.4.13 full suite | 150 tests / 859 assertions PASS |
| MariaDB 11.4.13 full suite | 150 tests / 859 assertions PASS |
| Old recovery consume-once / concurrency tests | PASS in both full suites; mechanism files unchanged |
| New replay migration down/up | PASS on both engines |
| Old three table DDL before/after down/up | Identical on both engines |
| Users / enrollment / recovery / replay rows after QA | 0 / 0 / 0 / 0 |
| Composer validate private application | PASS |
| Platform requirements | PASS |
| Current locked Composer audit | Exit 0, 0 advisories, 0 abandoned packages |
| Container lint | PASS |
| YAML / Twig lint | 18 / 4 files PASS |
| PHP syntax | 55 files PASS |
| Effective event subscribers | Exactly one onCheck and one onValid, both priority 1024 |
| Vendor integrity | All 6,324 files unchanged |

Docker databases used schema-scoped migrator credentials and table-scoped DML
runtime credentials, an internal-only network, tmpfs data, no published ports
and no persistent volumes. The two R2 containers and their network were verified
by exact names/ownership labels before targeted removal. Other Docker applications
were not changed. Remaining owned QA containers/volumes/networks: 0/0/0.

## Unchanged enforcement boundary

No challenge/enrollment route, QR, recovery UX, administrator bootstrap, MFA
completion marker or business-access grant exists. Primary login/session behavior
and OpsUser session serialization remain frozen. A transient TOTP adapter is used
only in controlled tests; it is not stored in a session.

No staging, production, remote database, live WordPress, order, payment or email
was accessed or changed. Ready for a fresh read-only C4C3A audit; NOT authorized
to define or enable C4C3B in this phase.

## Final flags

```text
C16G22C4C3A_R2_REPLAY_HARDENING=PASS
VENDOR_FILES_CHANGED=0
TOTP_INPUT_CANONICAL_FORM=6_ASCII_DIGITS_EXACT
TOTP_INPUT_NORMALIZATION=REJECT_NON_CANONICAL_NOT_TRANSFORM
SCHEB_CODE_REUSE_CACHE_SECURITY_GATE=DISABLED
REPLAY_LEDGER_TABLE_CREATED=YES_EPHEMERAL_QA_ONLY
REPLAY_FINGERPRINT_PRIMITIVE=HMAC_SHA256
MFA_REPLAY_KEY_SEPARATE=YES
MFA_REPLAY_KEY_PERSISTED=NO
CUSTOM_CRYPTO_IMPLEMENTED=NO
REPLAY_INTEGRATION_POINT=SCHEB_TOTP_CHECK_AND_VALID_EVENTS
REPLAY_CHECK_BEFORE_MFA_COMPLETION=PASS
REPLAY_STORAGE_FAILURE_BEHAVIOR=FAIL_CLOSED
DB_REPLAY_FAILURE_FAIL_CLOSED=PASS
EXACT_REPLAY_REJECTED=YES
SPACED_CODE_BYPASS_CLOSED=YES
UNICODE_DIGIT_BYPASS_CLOSED=YES
CACHE_FAILURE_BYPASS_CLOSED=YES
TOTP_REPLAY_CONCURRENCY_MYSQL=PASS_SYNCHRONIZED_BARRIER
TOTP_REPLAY_CONCURRENCY_MARIADB=PASS_SYNCHRONIZED_BARRIER
REPLAY_LEDGER_RETENTION=120_SECONDS_EXPIRY_CLEANUP_DEFERRED
PLAINTEXT_TOTP_CODE_PERSISTED=NO
MFA_REPLAY_DATA_IN_SESSION=NO
RECOVERY_CODE_REGRESSION=PASS
MFA_CHALLENGE_IMPLEMENTED=NO
MFA_ENROLLMENT_IMPLEMENTED=NO
MFA_COMPLETE_MARKER_GRANTED=NO
PASSWORD_ONLY_BUSINESS_ACCESS=DENIED
MYSQL_MATRIX_RESULT=PASS_150_TESTS_859_ASSERTIONS
MARIADB_MATRIX_RESULT=PASS_150_TESTS_859_ASSERTIONS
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
SAFE_TO_REAUDIT_C16G22C4C3A=YES
SAFE_TO_DEFINE_C16G22C4C3B=NO
```

