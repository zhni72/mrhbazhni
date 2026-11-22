# C16G22C4C1 validation report

Target: C:\Users\Belyazid\Desktop\image\Mrhbazhni\ops.mrhbazhni.com
Local verification date: 2026-11-05.

## Outcome

```text
C16G22C4C1_IDENTITY_SESSION_FOUNDATION=PASS
STATUS_CHECK_MIGRATION_CREATED=YES
STATUS_CHECK_MYSQL=PASS
STATUS_CHECK_MARIADB=PASS
OPS_USER_ID_PHP_TYPE=string
EMAIL_CANONICALIZATION_POLICY=ASCII_ONLY; MAX_254_BYTES; REJECT_WHITESPACE; HTML5_SYNTAX; ASCII_LOWERCASE; PRESERVE_DOTS_AND_PLUS; NO_DNS_EAI_OR_PROVIDER_TRANSFORMS
PASSWORD_MIN_LENGTH=15
PASSWORD_MAX_LENGTH=128
PASSWORD_NORMALIZATION=NFC
PASSWORD_TRIMMING=NO
PASSWORD_BLOCKLIST_NETWORK_CALLS=0
PASSWORD_BLOCKLIST_EXTENSIBLE=YES
PASSWORD_HASHER_CONFIG=auto
LOCAL_PASSWORD_ALGORITHM=bcrypt (Symfony default cost 13; not forced or tuned)
FULL_PASSWORD_HASH_IN_SESSION=NO
CUSTOM_DBAL_USER_PROVIDER=YES
PASSWORD_UPGRADER=YES
SECURITY_VERSION_REVOCATION_FOUNDATION=PASS
SESSION_COOKIE_NAME=__Host-OPSSESSION
SESSION_COOKIE_SECURE=true
SESSION_COOKIE_HTTPONLY=true
SESSION_COOKIE_SAMESITE=strict
SESSION_COOKIE_PATH=/
SESSION_COOKIE_DOMAIN=NONE
BROWSER_AUTH_MODEL=SERVER_SIDE_SESSION
IDLE_TIMEOUT=15_MIN
ABSOLUTE_TIMEOUT=8_HOURS
POLLING_EXTENDS_IDLE_TIMEOUT=NO
SESSION_ROTATION_POLICY_DEFINED=YES
MFA_LIBRARY_INSTALLED=NO
CUSTOM_TOTP_CRYPTO_IMPLEMENTED=NO
LOGIN_IMPLEMENTED=NO
MFA_IMPLEMENTED=NO
BUSINESS_RBAC_IMPLEMENTED=NO
OPS_USERS_DURABLE_COUNT=0
MYSQL_MATRIX_RESULT=PASS (MySQL 8.4.13)
MARIADB_MATRIX_RESULT=PASS (MariaDB 11.4.13)
COMPOSER_VALIDATE=PASS (--strict --no-check-publish)
PLATFORM_REQUIREMENTS=PASS
COMPOSER_AUDIT=PASS
SECURITY_ADVISORIES_COUNT=0
ABANDONED_PACKAGES_COUNT=0
PHPUNIT=PASS (59 tests / 210 assertions per database engine; zero skipped or notices in full matrices)
CONTAINER_LINT=PASS
YAML_LINT=PASS (14 files)
TWIG_LINT=PASS (1 file)
PHP_SYNTAX=PASS (20 PHP files across src, migrations and tests)
WORDPRESS_COUPLING_FOUND=0
BUSINESS_CODE_ADDED=NO
CPANEL_HTACCESS_UNCHANGED=YES
CPANEL_USER_INI_UNCHANGED=YES
CPANEL_PHP_INI_UNCHANGED=YES
C4B_FROZEN_MIGRATION_UNCHANGED=YES
C4B_DOCKER_UNCHANGED=YES
C4C_P0_RUNTIME_UNCHANGED=YES
COMPOSER_JSON_UNCHANGED=YES
COMPOSER_LOCK_UNCHANGED=YES
SYMFONY_LOCK_UNCHANGED=YES
C4C_TEST_CONTAINERS_REMAINING=0
C4C_TEST_VOLUMES_REMAINING=0
C4C_TEST_NETWORKS_REMAINING=0
STAGING_ACCESSED=NO
PRODUCTION_ACCESSED=NO
REMOTE_DB_ACCESSED=NO
SAFE_TO_AUDIT_C16G22C4C1=YES
SAFE_TO_DEFINE_C16G22C4C2=YES
```

## Baseline and integrity

The pre-write whole-project inventory contained 7674 entries.
Manifest SHA-256: 90f8fe658b4d4076edb08a5f7255045ce317aa4c48ba56b4b218a172b31cebd4.
No Git repository was present. Baseline validation, platform, audit and all
three Symfony lints passed before the first edit.

Only these existing files changed:
- `config/packages/doctrine.yaml`
- `config/packages/framework.yaml`
- `config/packages/security.yaml`
- `config/services.yaml`

New implementation/test/documentation files:
- `docs/security/identity-session-foundation.md`
- `migrations/Version20261105000100.php`
- `src/Security/Identity/OpsEmailCanonicalizer.php`
- `src/Security/Identity/OpsUser.php`
- `src/Security/Identity/OpsUserChecker.php`
- `src/Security/Identity/OpsUserProvider.php`
- `src/Security/Identity/OpsUserRepository.php`
- `src/Security/Identity/OpsUserStatus.php`
- `src/Security/Password/LocalOpsPasswordBlocklist.php`
- `src/Security/Password/OpsPasswordBlocklistInterface.php`
- `src/Security/Password/OpsPasswordPolicy.php`
- `src/Security/Password/OpsPasswordService.php`
- `src/Security/Session/OpsSessionLifetimeGuard.php`
- `tests/Infrastructure/Persistence/IdentityPersistenceTest.php`
- `tests/Security/IdentityFixture.php`
- `tests/Security/IdentityFoundationTest.php`
- `tests/Security/SessionFoundationTest.php`
- `docs/security/c4c1-validation.md` (this report)

Totals: 4 existing files modified, 18 new files, 0 deleted files.
No other pre-existing application file hash changed. No dependencies were installed;
all 95 locked packages remain unchanged. Public still contains only index.php.

Frozen hashes preserved:
- initial migration: 0b8d5d9da1b713bbd520248aa26e6b82813b050000139b7ca109ead7a8cb38eb
- .htaccess: e88269f149e0e5c5a7daa5c202e26ef75f99bfe7ad04f1696718f4745694a250
- .user.ini: 82d57b2384a8892b4dafa241d026f9bc394a6ca0aeb55dd5567678aa28258a63
- php.ini: 0c0294f2afbd64dd919759a9ccfe1419cbb20c81df2fb5039f21a345cdae2376

## Security implementation

The DBAL provider is registered on the existing lazy main firewall with the
status checker; there are no login mechanisms, access rules, user creation API
or authenticator. Hashing remains Symfony auto. Query logging/profiling are
disabled on the named DBAL connections so credential parameters cannot leak
through SQL tracing; connection URLs, UTC setup and privilege separation remain.

Identity and security state are readonly. The sole controlled mutation synchronizes
a successful persisted rehash and its updated timestamp, as required by Symfony.
Prepared compare-and-swap protects against stale version/status/hash updates.
Rehash does not simulate a password change. Future credential changes must bump
security_version and update credentials_changed_at.

Serialized users carry the Symfony-documented crc32c fingerprint, not the full
hash. Actual Symfony ContextListener tests prove equivalence for unchanged
security state and revocation for changed ID, identifier, password,
credentials timestamp, security version, suspended or disabled status.
Display-only changes remain equivalent. Repeated serialization remains stable.
Session-only snapshots cannot verify passwords or perform rehash.

Reference:
https://symfony.com/doc/7.4/security.html#understanding-how-users-are-refreshed-from-the-session

## Test results and isolation

Default, network-disabled execution: 59 tests, 145 assertions, 17 DB tests skipped
by explicit opt-in guard; no PHPUnit notices after correction of test doubles.
Each full engine matrix: 59 tests, 210 assertions, no skips or issues.

Each database passed:
1. Apply frozen initial migration plus the new status constraint.
2. Remove only the new migration.
3. Verify original columns, indexes and positive-security-version constraint remain.
4. Verify zero persisted users.
5. Reapply the new migration.
6. Run the complete suite, including valid and invalid statuses, trailing-space and
   case rejection, repository reads, canonical uniqueness, prepared rehash CAS,
   stale-version rejection, last-login capability and UTC microseconds.
7. Verify zero users after transaction rollbacks.

Both DBs used tmpfs, synthetic credentials and a dedicated internal Docker network.
There were no published database ports or persistent QA volumes. The runtime
account had DML only on ops_users; the migrator account had schema-scoped rights.
All project mounts were read-only and cache/build/log/share files lived in /tmp.
Cleanup verified exact resource labels before removing only the two C4C1 DB
containers and their network. Unrelated Docker resources were not removed.

## Safe local hasher measurement

Canonical image: mrhbazhni-ops-php85:local
Image ID: sha256:c9df4774d7d8c75e8e34bf7fd92ef4e59dde651adf611f1bc5db50a6a9c72f1d.
PHP 8.5.12; native intl/ICU unchanged from C4C-P0.

Effective PROD hasher configuration: auto, cost/time/memory overrides null.
A Symfony PasswordHasherFactory using that same auto configuration resolved to
MigratingPasswordHasher with native bcrypt, cost 13.
Three synthetic hash times: 680.47 ms, 657.30 ms, 698.37 ms.
PHP-managed peak memory: 4 MiB.
Native process RSS: 29080 KiB before / 29208 KiB peak.
These are local measurements, not production capacity sizing or parameter tuning.
No benchmark password/hash was printed or persisted.

## C4C2 / C4C3 boundaries

The lifetime guard is implemented and clock-tested but deliberately not wired to
request handling yet. C4C2 must invoke it before every authenticated action,
clear/deauthenticate on failure and explicitly mark human interactions; polling
must never refresh the human timestamp. Do not mistake garbage collection for
enforcement. The absolute deadline is never extended.

Rotate session ID after primary authentication and again after MFA, beginning the
full session lifetime only after required authentication completes. Browser/session
migration tests belong to C4C2. Ensure the future authenticator normalizes NFC
before password verification. No login, logout, MFA or first-user flow was added.

Future C4C3 candidates remain scheb/2fa-bundle ^8 and scheb/2fa-totp ^8. Recheck
maintenance, current advisories and PHP 8.5/Symfony 7.4 compatibility before any
installation. No MFA package or custom TOTP was added.
