# C16G22C4C2 validation report

Local target: C:\Users\Belyazid\Desktop\image\Mrhbazhni\ops.mrhbazhni.com
Date: 2026-11-05. No staging or production deployment/access.

## Final qualification

```text
C16G22C4C2_PRIMARY_AUTH_SESSION=PASS
AUTHENTICATOR_TYPE=Symfony_AbstractLoginFormAuthenticator_with_narrow_OPS_adapter
CUSTOM_SECURITY_PRIMITIVES_IMPLEMENTED=NO
OPS_PROVIDER_WIRED=YES
OPS_USER_CHECKER_WIRED=YES
REMEMBER_ME_CONFIGURED=NO
LOGIN_ROUTE=GET_/login_UI;POST_/login_form_authentication
LOGIN_POST_ONLY=YES
LOGIN_CSRF_ENABLED=YES
EXPOSE_SECURITY_ERRORS=none
GENERIC_LOGIN_FAILURE=Identifiants incorrects ou accès indisponible.
UNKNOWN_USER_PASSWORD_COST_EQUALIZATION=PASS
LOGIN_THROTTLING_ENABLED=YES
LOGIN_THROTTLE_MAX_ATTEMPTS=5
LOGIN_THROTTLE_INTERVAL=15_MINUTES
LOGIN_THROTTLE_STORAGE_LOCAL=cache.rate_limiter;FilesystemAdapter
LOGIN_THROTTLE_STORAGE_PRODUCTION_FROZEN=NO
SESSION_FIXATION_STRATEGY=MIGRATE
SESSION_ID_ROTATES_AFTER_LOGIN=PASS
PRIMARY_AUTH_CHECKPOINT=GET_/auth/primary
PASSWORD_ONLY_BUSINESS_ACCESS=DENIED
LOGOUT_POST_ONLY=YES
LOGOUT_CSRF_ENABLED=YES
LOGOUT_INVALIDATES_SESSION=YES
SESSION_LIFETIME_GUARD_WIRED=YES
IDLE_TIMEOUT=15_MIN
ABSOLUTE_TIMEOUT=8_HOURS
POLLING_EXTENDS_IDLE_TIMEOUT=NO
IDLE_EXPIRY_COMPARISON=>=
ABSOLUTE_EXPIRY_COMPARISON=>=
SECURITY_VERSION_HTTP_REVOCATION=PASS
SUSPENDED_SESSION_REVOCATION=PASS
DISABLED_SESSION_REVOCATION=PASS
PASSWORD_REHASH_ON_LOGIN=PASS
LAST_LOGIN_AT_UPDATE_STAGE=DEFERRED_C4C3_FULL_MFA
SENSITIVE_AUTH_DATA_LOGGED=NO
DURABLE_SECURITY_AUDIT_IMPLEMENTED=NO
PRODUCTION_SESSION_STORAGE_FROZEN=NO
PRODUCTION_LOGIN_THROTTLE_STORAGE_FROZEN=NO
MFA_IMPLEMENTED=NO
TOTP_IMPLEMENTED=NO
MFA_ENROLLMENT_IMPLEMENTED=NO
RECOVERY_CODES_IMPLEMENTED=NO
WEBAUTHN_IMPLEMENTED=NO
FIRST_ADMIN_PROVISIONING_IMPLEMENTED=NO
PASSWORD_RESET_IMPLEMENTED=NO
BUSINESS_RBAC_IMPLEMENTED=NO
BUSINESS_AUDIT_IMPLEMENTED=NO
IDEMPOTENCY_IMPLEMENTED=NO
WORDPRESS_BRIDGE_IMPLEMENTED=NO
PROVISIONING_IMPLEMENTED=NO
OPS_USERS_DURABLE_COUNT=0
COMPOSER_VALIDATE=PASS
PLATFORM_REQUIREMENTS=PASS
COMPOSER_AUDIT=PASS
SECURITY_ADVISORIES_COUNT=0
ABANDONED_PACKAGES_COUNT=0
PHPUNIT=PASS (82 tests / 549 assertions per engine)
CONTAINER_LINT=PASS
YAML_LINT=PASS (16 files)
TWIG_LINT=PASS (4 files)
PHP_SYNTAX=PASS (26 files)
CPANEL_HTACCESS_UNCHANGED=YES
CPANEL_USER_INI_UNCHANGED=YES
CPANEL_PHP_INI_UNCHANGED=YES
C4B_INITIAL_MIGRATION_UNCHANGED=YES
C4C1_STATUS_MIGRATION_UNCHANGED=YES
C4C1_APPLICATION_SECURITY_CLASSES_UNCHANGED=YES
DOCKER_C4B_UNCHANGED=YES
DOCKER_LOCAL_RUNTIME_UNCHANGED=YES
DEPENDENCIES_CHANGED=NO
C4C_TEST_CONTAINERS_REMAINING=0
C4C_TEST_VOLUMES_REMAINING=0
C4C_TEST_NETWORKS_REMAINING=0
STAGING_ACCESSED=NO
PRODUCTION_ACCESSED=NO
REMOTE_DB_ACCESSED=NO
SAFE_TO_AUDIT_C16G22C4C2=YES
SAFE_TO_DEFINE_C16G22C4C3=YES
```

## Complete application route inventory

| Environment | Route | Methods | Classification | Result |
| --- | --- | --- | --- | --- |
| PROD/test | /login | GET, POST | PUBLIC | GET form; only form POST authenticates |
| PROD/test | /auth/primary | GET (HEAD supported) | PRIMARY_AUTH_ONLY | ROLE_OPS_USER, no operational data |
| PROD/test | /logout | POST | PRIMARY_AUTH_ONLY | Native logout CSRF/invalidation |
| test only | /_qa/denied | GET | MFA_FUTURE_REQUIRED | 403 for active primary-only user |
| Any future matched route | any | any | MFA_FUTURE_REQUIRED | Reserved ROLE_OPS_MFA_COMPLETE, never granted |

There are exactly three PROD routes. The protected test-only route is not
deployed in the PROD route collection. Unmatched paths remain 404. No operational
or business endpoint was added. The old development firewall bypass was removed.
The technical future-MFA marker is never returned by OpsUser.

## Integrity and changeset

Pre-write project file count: 6639.
Pre-write whole-project SHA-256 manifest:
ca1d84fe28c4cc48fb3cb643dbc98c1094a84cf637ead806a028245943ecfb14

The normalized post-write whole-project manifest matches the baseline: when
new application files are excluded and the five explicitly modified application
file hashes are replaced with their baseline hashes, the remaining file
manifest is identical. This also covers vendor and var files, not only source.

Five existing files modified:
- `config/services.yaml`
- `config/packages/framework.yaml`
- `config/packages/monolog.yaml`
- `config/packages/security.yaml`
- `tests/Security/SessionFoundationTest.php`

New files:
- `config/packages/test/monolog.yaml`
- `config/routes/test/primary_auth_qa.yaml`
- `docs/security/primary-authentication-foundation.md`
- `src/Controller/OpsAuthenticationController.php`
- `src/Security/Authentication/OpsLoginAuthenticator.php`
- `src/Security/Authentication/OpsPasswordCostEqualizer.php`
- `src/Security/Session/OpsSessionEnforcementSubscriber.php`
- `templates/security/layout.html.twig`
- `templates/security/login.html.twig`
- `templates/security/primary.html.twig`
- `tests/Functional/PrimaryAuthenticationTest.php`
- `tests/Security/PrimaryAuthenticationUnitTest.php`
- `docs/security/c4c2-validation.md` (this report)

Totals: 5 existing files modified, 13 files created, 0 deleted.
The SessionFoundationTest edit only removes the obsolete C4C1 assertion that
authentication routes must not exist; the frozen production cookie test remains.

Composer baseline hashes, unchanged after C4C2:
- `composer.json`: 621844e0c2e70e6a10d147e4f8e0ebe0921e03f6696ad46afa4dec6ff0f23111
- `composer.lock`: 0350e2f92e5f579826adf99109b23f99761051840e2150287960bd42fb99d65a
- `symfony.lock`: f61f8085c068daf35863951b4981d6e07fc82be5cafdc2c6004eeec5657563f2

No dependency installation, require/update/remove, migration-file change or
runtime image build occurred. The validated PHP 8.5 image was reused.

## Baseline and final static checks

Before the first edit, Composer strict private-application validation, platform
requirements, advisory audit and container/YAML/Twig lints all passed.
Final validation repeated these checks on the current lockfile without updates.
Both advisory audit responses contained empty advisories and abandoned arrays.

Final PHP lint covered all 26 PHP files in src, tests and migrations.
The effective PROD firewall confirms: stateful main, existing OPS provider and
checker, expose_security_errors none, fixation migrate, native login_throttling
5 / 15 minutes and native POST-route logout with CSRF.

Effective cache.rate_limiter class: Symfony FilesystemAdapter.
The QA pool was under /tmp/c2/share/prod/pools/app in the isolated runtime.
Production persistence, shared behavior and concurrency/locking remain future
hosting audit work; no Lock/Redis service or dependency was introduced.
The framework security logger has no handlers attached, while the dedicated
ops_security channel emits only fixed messages without sensitive context.
General request diagnostics are also excluded from configured sinks.

## Full HTTP / DB evidence

MySQL 8.4.13: 82 tests / 549 assertions, PASS.
MariaDB 11.4.13: 82 tests / 549 assertions, PASS.
No skipped tests, notices, failures or errors in either final matrix.

Coverage includes:
- GET-only rendering and no authentication through GET/query credentials.
- Valid form login with NFC-equivalent password and fixed primary destination.
- Browser target path, saved target and external referrer cannot select a redirect.
- Identical public failure status, destination, template and fixed French message
  for unknown, wrong-password, suspended and disabled accounts.
- Missing/invalid login CSRF, and rejection of JSON authentication.
- Current expensive hasher operation for unavailable accounts (unit spy proves
  invocation); no durable dummy account or stored dummy secret.
- Five-failure local threshold, sixth throttled, controlled cache reset and success.
- Identifier/IP separation plus global 25-failure breadth limit.
- Symfony session ID migration and absence of authentication under the old ID.
- Anonymous checkpoint rejection and primary-only business-boundary denial.
- Logout GET 405 without logout; missing/invalid CSRF 403 without logout;
  successful POST removes authentication and lifetime state.
- Exact idle boundary at 899/900 seconds; polling HEAD and non-human attribute
  do not refresh the human timestamp; explicit human interaction does.
- Exact absolute boundary at 28799/28800 seconds despite human activity.
- Expired primary session redirects to /login even on a denied path.
- Actual HTTP session revocation after DB version increment, suspension or disabling.
- Actual successful-login rehash through explicit PasswordUpgradeBadge/provider;
  persistence, in-memory consistency and version semantics remain intact.
- No failed-login hash/last-login writes; last_login_at remains deferred to MFA.
- Dedicated security event messages contain no sensitive context.

The first targeted HTTP run found two test-helper errors: they assumed an empty
retired session always receives a replacement cookie. Symfony correctly removes
that cookie. Only the test helper/assertions were corrected; the final matrices
passed. No failed application security behavior was hidden or bypassed.

## Database and resource safety

Both frozen migrations were applied only to ephemeral databases to prepare the
integration schema. Runtime rights were DML only on the isolated ops_users table.
All synthetic users were inserted inside rollback transactions. Final independent
queries returned OPS_USERS_DURABLE_COUNT=0 on both engines.

No remote database was accessed. Local QA databases used tmpfs, an internal
network and no published ports. No durable volumes or real customers were used.
The C4C2 ownership labels and exact resource names were verified before deleting
the two QA DB containers and their network. All three remaining-resource counts
were zero. Unrelated Docker resources were not removed.

KernelBrowser uses HTTPS-origin requests with Symfony test mock-file sessions.
The tests prove the framework HTTP lifecycle, not production native-handler
cross-request persistence on cPanel. All project mounts were read-only; generated
cache/build/log/share files lived in temporary container storage.

## Remaining boundaries before staging or C4C3

Only primary authentication is implemented. No account was provisioned and
password authentication grants no operational access. C4C3 must implement real
MFA before the reserved technical gate can ever be granted, re-test ID rotation,
and decide the final last_login_at semantics.

Before staging, independently audit cPanel session.save_path, permissions, cleanup,
cross-request persistence and limiter persistence/atomicity across workers.
No claim of production storage readiness or durable audit is made by C4C2.
