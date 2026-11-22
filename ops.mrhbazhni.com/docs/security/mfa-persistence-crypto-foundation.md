# C16G22C4C3A - OPS MFA persistence / crypto foundation

Qualification: PASS for LOCAL foundation, not a functional MFA deployment.
Scope: local OPS application only. No functional MFA flow is enabled.

## Baseline and runtime

- Pre-edit project: 6,652 files. SHA-256 inventory manifest:
  `2743de835c1afc76ef772c0c24f461453285d6771e9d2e25a89ccee2af8f6051`.
- Baseline Composer validate/platform/security and container/YAML/Twig lints passed.
- Runtime: `mrhbazhni-ops-php85:local`, PHP 8.5.12.
- Native sodium, secretbox/open and random_bytes passed before installation.
- No runtime Dockerfile, cPanel configuration or frozen migration was changed.

## Dependency and Flex audit

Installed through Composer with plugins/scripts disabled and minimal changes:

| Package | Version |
| --- | --- |
| scheb/2fa-bundle | v8.7.0 |
| scheb/2fa-totp | v8.7.0 |
| scheb/2fa-backup-code | v8.7.0 |
| spomky-labs/otphp | 11.5.0 |
| paragonie/constant_time_encoding | v3.1.3 |

All 95 previously locked packages retain their versions and source references.
There were five additions, zero upgrades and zero removals.
A temporary solver experiment which proposed Symfony upgrades was discarded;
it was never applied to this project.

No Flex recipe or Composer auto-script was executed. The bundle registration,
configuration and dependency injection changes are explicit. symfony.lock is
unchanged. No ORM, entities, Maker, QR, JWT, OAuth, WebAuthn, email MFA,
Google-authenticator provider or trusted-device package was installed.

Installed v8.7.0 source is authoritative for interfaces and config names.
Supporting official references:
- [Scheb TOTP provider](https://symfony.com/bundles/SchebTwoFactorBundle/current/providers/totp.html)
- [Scheb configuration](https://symfony.com/bundles/SchebTwoFactorBundle/current/configuration.html)

## Application changes

Existing files modified:
- composer.json
- composer.lock
- config/bundles.php
- config/services.yaml

New implementation:
- migrations/Version20261106000100.php
- src/Security/Mfa/OpsEncryptedMfaSecret.php
- src/Security/Mfa/OpsMfaSecretCipher.php
- src/Security/Mfa/OpsTotpStatus.php
- src/Security/Mfa/OpsTotpEnrollment.php
- src/Security/Mfa/OpsTotpRepository.php
- src/Security/Mfa/OpsRecoveryCodeHasher.php
- src/Security/Mfa/OpsRecoveryCodeRepository.php
- src/Security/Mfa/OpsEncryptedTotpConfiguration.php
- src/Security/Mfa/OpsTotpVerificationIdentity.php
- src/Security/Mfa/OpsTotpVerificationFactory.php
- src/Security/Mfa/OpsSchebPersister.php
- config/packages/scheb_two_factor.yaml
- config/services_test.yaml

New tests:
- tests/Security/MfaFoundationTest.php
- tests/Security/MfaConfigurationTest.php
- tests/Infrastructure/Persistence/MfaPersistenceTest.php

No existing C4C2 controller, provider, authenticator, identity, session policy,
security configuration, route, template or test was modified. Test-only public
aliases make private MFA services observable without exposing them in production.

## Database ownership and migration

All MFA records belong to the future OPS database only. The new migration adds
two InnoDB tables using DBAL schema/SQL APIs. Existing identity migrations remain
byte-for-byte unchanged.

ops_mfa_totp:
- unsigned BIGINT id and ops_user_id;
- unique user enrollment;
- status VARCHAR(16), enforced PENDING / ACTIVE / REVOKED CHECK, including
  case and trailing-space rejection;
- secret_ciphertext BLOB, secret_nonce BINARY(24), positive key version;
- explicit UTC DATETIME(6) created_at / updated_at / nullable confirmed_at.

ops_mfa_recovery_codes:
- unsigned BIGINT id and ops_user_id;
- batch_id CHAR(32), code_hash VARCHAR(255), both ASCII binary;
- UTC DATETIME(6) created_at / nullable used_at;
- unique (ops_user_id, code_hash), unused-user and batch lookup indexes.

Both deterministic foreign keys reference ops_users.id with RESTRICT for
delete/update. No cascading deletion of security evidence. Normal user lifecycle
must use identity status rather than hard deletion. No SQL ENUM, plaintext secret
column, plaintext recovery column or MFA column in ops_users.

Repositories use explicit columns and bound parameters. They do not make
authentication/authorization decisions. Pending enrollment insertion cannot
silently replace an existing factor. Activation uses a ciphertext/nonce/version
compare-and-set; revocation retains history.

## Cryptography and secret lifetime

OpsMfaSecretCipher uses native sodium secretbox (XSalsa20-Poly1305).
Only OPS_MFA_ENCRYPTION_KEY supplies the key: strict canonical standard base64
of exactly 32 decoded bytes. No trimming, alternate encoding, default key,
APP_SECRET fallback or DB/WordPress credential reuse.

The configured key is resolved lazily. Missing/malformed keys fail closed at
crypto use, not at unrelated anonymous application boot. No real key was created
or written to project files. Tests inject synthetic process-memory values.

Every encryption uses a new CSPRNG 24-byte nonce. Version 1 is stored with the
ciphertext; unknown versions fail closed. No automatic rotation/keyring exists.
The authenticated payload also binds the secret to its OPS user ID, so moving
ciphertext to another owner's row does not produce a valid factor for that user.

Decoded key/payload buffers are wiped where possible. Errors are generic.
Debug output hides crypto state; cipher/configuration/transient identity reject
serialization. Unit tests check ordinary dumps, var_export, JSON and serialization.
The application retains no plaintext seed property. This is not a claim that a
privileged memory debugger cannot inspect a running PHP process.

## Scheb boundary and persister

Installed TOTP TwoFactorInterface requires:
- isTotpAuthenticationEnabled(): bool
- getTotpAuthenticationUsername(): ?string
- getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface

The config interface exposes getSecret/getAlgorithm/getPeriod/getDigits.
OpsUser is unchanged and remains a secret-free session identity. A separate,
non-serializable OpsTotpVerificationIdentity holds encrypted enrollment data;
its configuration decrypts only when Scheb/OTPHP requests getSecret(). Do not
place this transient adapter in a session or authentication token.

OpsSchebPersister implements persist(object): void through the DBAL TOTP
repository. It persists only explicitly staged, already-verified pending-factor
activation using compare-and-set. Unstaged input is a no-op; unsupported identities
and stale activation fail closed. It does not grant authentication. C4C3B must
verify a code before staging activation and reload the authoritative enrollment.

Backup-code provider is installed but disabled. Recovery persistence is ready;
future C4C3C must connect Scheb's backup-code API to the atomic repository.
A naive separate check/invalidate adapter would reintroduce a race and is not
implemented here.

## Recovery-code foundation

Only password-hasher output is accepted by saveHashes(). Existing Symfony
password hashing is reused; no bespoke hashing primitive or code generator.
A new unused batch cannot silently overwrite an existing unused batch.

verifyAndConsume() uses a transaction, native hash verification and an atomic
UPDATE with used_at IS NULL. A concurrent loser returns false. Two real parallel
PHP workers proved exactly one winner on each database engine.

Only fixed synthetic QA strings were hashed in tests. No actual recovery-code
batch was generated or shown to a user. Future generation must ensure unique
codes within a batch; salted hash uniqueness alone is not plaintext uniqueness.

## Configuration without functional MFA

- TOTP: six digits, 30 seconds, SHA1, leeway zero.
- Dedicated cache.ops_mfa_replay filesystem pool, Scheb reuse duration 60 seconds.
  This is a LOCAL foundation; production backend is not frozen.
- Scheb's native replay listener rejects a previously accepted code in unit QA.
  Its check/remember steps are not a proof of simultaneous-request atomicity.
  Persistent/multi-process/multi-node behavior needs review before deployment.
- Existing Symfony primary throttling remains five attempts / 15 minutes.
  No custom limiter or extra allowance was added. Future 2FA must remain on the
  same Symfony Security integration and be tested when the firewall is wired.
- Native future two_factor CSRF options are staged in a named parameter:
  enable_csrf=true, framework token manager, POST-only, _csrf_token / two_factor.
  Scheb 8.7 has no harmless disabled-firewall option for these settings:
  attaching the two_factor firewall node would activate the flow.
  Therefore CSRF options are PREPARED, NOT WIRED in C4C3A.
- Trusted-device provider is absent and its effective feature flag defaults false.
  No bypass cookie, email/SMS MFA, remember-device flow, enrollment/challenge form,
  QR/otpauth browser output or first-admin path exists.

Primary password login still reaches /auth/primary. Business access remains
denied and no ROLE_OPS_MFA_COMPLETE marker is granted. Missing enrollment is not
an authorization bypass.

## QA evidence

| Gate | Result |
| --- | --- |
| MySQL 8.4.13 migrations + complete suite | 111 tests / 691 assertions PASS |
| MariaDB 11.4.13 migrations + complete suite | 111 tests / 691 assertions PASS |
| Crypto | Round trip, nonce variation, wrong key/owner/version, tamper PASS |
| Schema | Unique user, status/version CHECKs, FK restriction, binary storage PASS |
| Recovery | Hash-only storage, duplicate hash rejection, exactly-once consumption PASS |
| Parallel recovery workers | One winner per engine PASS |
| Persister | No-op, activation, stale CAS, revocation, unsupported input PASS |
| Secret-free session / transient serialization | PASS |
| Missing key | DI service boot succeeds; crypto fails with generic configuration error |
| Production-like anonymous boot without MFA key | HTTP 200 |
| Composer validate private application | PASS |
| Composer platform requirements | PASS |
| Final Composer locked security audit | Exit 0, 0 advisories / 0 abandoned |
| Container lint | PASS |
| YAML lint | 18 files PASS |
| Twig lint | 4 files PASS |
| PHP syntax | 44 application/config/migration/test PHP files PASS |

The first matrix run exposed only a new test's incorrect public-container lookup
of the private CSRF manager. It was corrected to use Symfony's test container;
no security behavior was changed. A prod-like probe which emitted stdout before
session startup returned 500; the fresh, isolated HTTP probe returned 200.

Database targets were opt-in, guarded Docker-only hostnames with .invalid QA
identities. Runtime credentials had table-scoped DML only; migration credentials
had schema-scoped DDL. No published DB ports or persistent volumes.
All fixture data returned to zero before cleanup.

## Before C4C3B / staging

1. Review this foundation and the transient identity/session boundary.
2. Design mandatory enrollment/challenge without granting business access on
   missing factors. Wire the prepared native CSRF options only in that phase.
3. Keep code verification before persistence and use authoritative reloads.
4. Integrate recovery codes through the atomic consume operation in C4C3C.
5. Audit production replay storage, concurrency, MFA throttling and key delivery.
6. Define key backup/rotation and account recovery before real users.
7. Re-run enforcement/CSRF/replay/throttling/session tests with functional MFA.

No staging, production, remote database, WordPress, email or real user was touched.

The new migration passed down/up on both engines without changing the frozen
identity schema. Final user/TOTP/recovery counts were zero. Only the two
label-verified C3A containers and their internal network were removed. No QA
volume existed; remaining C3A containers/volumes/networks: 0/0/0. Other Docker
applications remained running and were not modified.

## Final qualification flags

```text
C16G22C4C3A_MFA_FOUNDATION=PASS

SCHEB_2FA_BUNDLE_VERSION=v8.7.0
SCHEB_2FA_TOTP_VERSION=v8.7.0
SCHEB_2FA_BACKUP_CODE_VERSION=v8.7.0

SODIUM_EXTENSION=PASS
SECRETBOX_AVAILABLE=PASS
CSPRNG_AVAILABLE=PASS
MFA_SECRET_CRYPTO=SODIUM_SECRETBOX_XSALSA20_POLY1305
MFA_SECRET_KEY_VERSIONING=YES

MFA_TABLES_CREATED=YES_EPHEMERAL_QA_ONLY
PLAINTEXT_TOTP_SECRET_PERSISTED=NO
TOTP_SECRET_IN_SESSION=NO
TOTP_SECRET_LOGGED=NO

SCHEB_CUSTOM_PERSISTER=YES_TOTP_FOUNDATION
ORM_REQUIRED=NO

TOTP_DIGITS=6
TOTP_PERIOD=30
TOTP_ALGORITHM=SHA1
TOTP_LEEWAY=0

TOTP_CODE_REUSE_PROTECTION_CONFIGURED=YES
PRODUCTION_MFA_REPLAY_CACHE_FROZEN=NO
MFA_THROTTLING_USES_SYMFONY_SECURITY=YES_CONFIGURATION_ONLY
MFA_CSRF_CONFIGURED=YES_STAGED_NOT_WIRED

TRUSTED_DEVICE_FEATURE=DISABLED
EMAIL_MFA=NO
SMS_MFA=NO

MFA_ENROLLMENT_IMPLEMENTED=NO
MFA_CHALLENGE_IMPLEMENTED=NO
MFA_COMPLETE_MARKER_GRANTED=NO
PASSWORD_ONLY_BUSINESS_ACCESS=DENIED

OPS_USERS_DURABLE_COUNT=0
DURABLE_MFA_RECORDS_AFTER_QA=0

MYSQL_MATRIX_RESULT=PASS_111_TESTS_691_ASSERTIONS
MARIADB_MATRIX_RESULT=PASS_111_TESTS_691_ASSERTIONS
NEW_MIGRATION_DOWN_UP_MYSQL=PASS
NEW_MIGRATION_DOWN_UP_MARIADB=PASS

COMPOSER_VALIDATE=PASS
PLATFORM_REQUIREMENTS=PASS
COMPOSER_AUDIT=PASS
COMPOSER_AUDIT_EXIT_CODE=0
SECURITY_ADVISORIES_COUNT=0
ABANDONED_PACKAGES_COUNT=0

PHPUNIT=PASS_BOTH_ENGINES
CONTAINER_LINT=PASS
YAML_LINT=PASS_18_FILES
TWIG_LINT=PASS_4_FILES
PHP_SYNTAX=PASS_44_FILES

C3A_TEST_CONTAINERS_REMAINING=0
C3A_TEST_VOLUMES_REMAINING=0
C3A_TEST_NETWORKS_REMAINING=0

CPANEL_HTACCESS_UNCHANGED=YES
CPANEL_USER_INI_UNCHANGED=YES
CPANEL_PHP_INI_UNCHANGED=YES
FROZEN_MIGRATIONS_UNCHANGED=YES
C4C2_SECURITY_IMPLEMENTATION_UNCHANGED=YES
SYMFONY_LOCK_UNCHANGED=YES
EXISTING_LOCKED_PACKAGES_CHANGED=0

STAGING_ACCESSED=NO
PRODUCTION_ACCESSED=NO
REMOTE_DB_ACCESSED=NO

SAFE_TO_AUDIT_C16G22C4C3A=YES
SAFE_TO_DEFINE_C16G22C4C3B=YES
```

