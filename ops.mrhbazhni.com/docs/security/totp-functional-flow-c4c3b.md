# C16G22C4C3B - Local functional TOTP flow

Qualification: PASS for local implementation and QA; ready for independent
security audit. This is not production approval or recovery-flow authorization.

## Baseline and scope

- Target: the local ops.mrhbazhni.com application only.
- Runtime: mrhbazhni-ops-php85:local, PHP 8.5.12.
- Starting R3/R4 inventory: 6,841 files, SHA-256 manifest
  `6a827e2c78e07affaf7fea15a5596c90ab554ab8400e67cdb7da75f887004fe0`.
- Before writes: Composer validate, platform requirements, current advisory
  audit, container/YAML/Twig lints all passed.
- 47 existing frozen files rehashed unchanged: identity, password, primary
  authentication/session implementation, original MFA implementation, replay
  implementation, migrations, Docker, cPanel files, environment files,
  config/bundles.php and symfony.lock. No new migration.
- Existing tests that asserted MFA was not wired were updated for the new
  phase; their cryptographic, replay and account-security assertions remain.
- Primary functional tests now expect enrollment as the fixed post-login
  destination for an unenrolled user. Password processing and session limits
  are not changed.

## Changed application files

Existing files modified:

- composer.json and composer.lock: authorized QR dependency addition only.
- config/services.yaml: provider decorator and firewall-specific login listener.
- config/packages/security.yaml: native Scheb firewall and ordered technical routes.
- config/packages/scheb_two_factor.yaml: OPS renderer and provisioning issuer.
- tests/Functional/PrimaryAuthenticationTest.php.
- tests/Security/MfaConfigurationTest.php.
- tests/Security/MfaFoundationTest.php.
- tests/Security/MfaReplayConfigurationTest.php.
- tests/Security/MfaReplayTest.php.

New implementation files:

- src/Controller/OpsMfaController.php.
- src/Security/Mfa/OpsMfaEnrollmentService.php.
- src/Security/Mfa/OpsMfaFlowGuard.php.
- src/Security/Mfa/OpsMfaFlowSubscriber.php.
- src/Security/Mfa/OpsMfaFormRenderer.php.
- src/Security/Mfa/OpsMfaPage.php.
- src/Security/Mfa/OpsMfaRequirement.php.
- src/Security/Mfa/OpsMfaSessionState.php.
- src/Security/Mfa/OpsTotpProvider.php.
- templates/security/mfa_enroll.html.twig.
- templates/security/mfa_challenge.html.twig.
- templates/security/mfa_complete.html.twig.
- templates/security/mfa_unavailable.html.twig.

New tests: tests/Functional/MfaFlowTest.php and
tests/Security/MfaSessionStateTest.php. This report is the remaining new file.
Overall, outside Composer-managed vendor: 10 existing files modified,
16 files created, no baseline file deleted.

## Functional contracts

### Native provider boundary

OpsUser remains unchanged, including its secret-free session serialization.
OpsTotpProvider decorates the native TOTP provider. It recognizes an ACTIVE
factor through the existing repository/factory, then delegates code validation
to the native provider with a request-local OpsTotpVerificationIdentity.
That transient identity is never placed in a security token/session.

Both confirmation and challenge retain the frozen chain:
strict six ASCII digits -> native Scheb/OTPHP verification -> VALID event ->
HMAC fingerprint -> committed DB replay claim. Only SUCCESS proceeds.
The native best-effort code-reuse cache remains disabled.

### Enrollment

GET /mfa/enroll never creates or rotates a secret. It initially presents a
CSRF-protected setup POST. POST /mfa/enroll creates an encrypted PENDING
factor using native generateSecret(); repeated setup POSTs converge on the
existing PENDING factor, including a database UNIQUE-conflict race.

Only an ACTIVE primary-authenticated OPS user without a complete MFA marker
and without an ACTIVE factor can enroll. A REVOKED row is not silently
replaced either; replacement/reset remains a separate high-risk workflow.

Pending provisioning uses native getQRContent(), a locally generated SVG data
URI and the escaped manual secret. The issuer/server name is MRHBA ZHNI OPS;
the account label uses the canonical email, not an internal identifier.
Responses are private/no-store, no-referrer, frame-denied, with a CSP excluding
external resources. No remote QR request, script, font, analytics or pixel.

POST /mfa/enroll/confirm requires Symfony CSRF and the canonical code. Its
replay claim commits before the existing persister performs the atomic
PENDING-to-ACTIVE compare-and-swap. No outer transaction wraps replay checking.

If activation fails after the claim commits, enrollment fails closed, the
factor remains PENDING, and that code is consumed. A retry needs a new valid
code; no replay rollback, bypass or MFA grant occurs. This partial failure is
explicitly tested.

On success the token is cleared, the server session invalidated, and the
response redirects to /login. Confirmation itself never grants complete MFA
or writes last_login_at. The confirmation OTP cannot immediately be reused
at the subsequent challenge.

### Session and revocation

Only Scheb TwoFactorAuthenticationEvents::COMPLETE records the MFA marker.
Provider SUCCESS/VALID is not used as the application completion checkpoint.
The marker contains user_id, security_version, UTC mfa_completed_at and method.

A separate non-secret primary context binds user_id, security_version and
credentials_changed_at at every successful primary login. This is necessary
because Symfony's ContextListener does not run its AbstractToken/Equatable
comparison for Scheb's intermediate token. A refreshed user alone would lose
the pre-challenge security-version comparison. The flow guard checks the
primary context against a fresh ACTIVE identity before attempts/completion.

OpsMfaRequirement requires the authenticated OPS identity, no intermediate
TwoFactorToken, a valid primary/lifetime context and the matching MFA marker.
It grants no business role/capability. The original catch-all still denies
business routes, even after the technical MFA checkpoint succeeds.

Fresh primary login erases the complete marker. Logout/session invalidation
erase all metadata. Version/status revocation denies completion or subsequent
checkpoint access and clears stale MFA metadata. Anonymous cleanup runs after
ContextListener's response persistence; a routing error before firewall
initialization must not erase an authenticated context. The GET-logout 405
regression and protected POST logout are covered.

At COMPLETE, last_login_at is updated using the existing repository's
ACTIVE/security-version compare-and-swap and UTC DATETIME(6), then the Symfony
session is explicitly migrated before the marker is set. False writes,
exceptions or migration failures revoke the session and fail closed.
If session migration fails after the timestamp write, that operational
timestamp may already exist; no usable MFA session is granted. This is not a
durable audit system.

The absolute timer starts at primary authentication and is not reset on MFA
completion. The frozen 15-minute idle and 8-hour absolute limits remain.
Enrollment/challenge GET/HEAD and MFA POST attempts do not extend idle time;
the existing explicit human-activity checkpoints retain their frozen behavior.
Native Symfony throttling remains 5 attempts / 15 minutes; the sixth correct
challenge code is blocked after five failed attempts. No second limiter added.

## Effective production route matrix

| Route | Methods | Boundary |
| --- | --- | --- |
| /login | GET, POST | Public; native primary CSRF/throttling |
| /auth/primary | GET/HEAD | Existing primary-auth technical checkpoint only |
| /mfa/enroll | GET/HEAD, POST | ACTIVE primary user, not complete, no ACTIVE factor; POST CSRF |
| /mfa/enroll/confirm | POST | Same enrollment boundary and CSRF |
| /mfa/challenge | GET/HEAD | IS_AUTHENTICATED_2FA_IN_PROGRESS only |
| /mfa/check | POST | Native intermediate-token check, CSRF, throttling, replay |
| /auth/mfa-complete | GET/HEAD | OPS identity plus OpsMfaRequirement |
| /logout | POST | Native logout CSRF/session invalidation, including intermediate state |
| Business routes | Any | Still denied until C4D |

No reset, enrollment restart, recovery, registration, administrator bootstrap,
or generic /2fa demonstration route remains in the effective route set.
Logout's access rule is PUBLIC_ACCESS only so the native POST+CSRF logout
listener can operate during intermediate authentication.

## Dependencies

Preflight checked the current package metadata, PHP requirement and security
status before installing endroid/qr-code 6.2.0 directly (no Symfony QR bundle).
PHP ^8.5 is supported/required; SVG rendering does not need GD.

Authorized additions, with zero existing package version updates/removals:

- endroid/qr-code 6.2.0.
- bacon/bacon-qr-code v3.1.1.
- dasprid/enum 1.0.7.

No vendor source was patched manually. Composer necessarily changes generated
autoload/installed metadata and adds package files: the vendor tree is NOT
byte-identical to R4 (6,462 files versus 6,324). A raw VENDOR_FILES_CHANGED=0
would therefore be misleading. The no-vendor-patch contract is preserved.
Flex-generated demonstration route/config files were removed; symfony.lock
and config/bundles.php match their original hashes.

References: https://packagist.org/packages/endroid/qr-code and
https://symfony.com/bundles/SchebTwoFactorBundle/current/brute_force_protection.html.

## QA evidence

BrowserKit exercises the actual Symfony HTTP kernel, native firewall, CSRF,
throttling, session persistence and DBAL repositories. This is not an external
web-server/browser/TLS deployment test.

| Final gate | Result |
| --- | --- |
| MySQL 8.4.13 full suite | PASS, 192 tests / 1,259 assertions |
| MariaDB 11.4.13 full suite | PASS, 192 tests / 1,259 assertions |
| Composer private-app validate / platform | PASS / PASS |
| Current locked Composer audit | PASS, exit 0; 0 advisories / 0 abandoned |
| Container lint | PASS, repeated after final service change |
| YAML / Twig | PASS, 18 / 8 files |
| PHP syntax | PASS, 66 files; final subscriber lint repeated |

Coverage includes natural enrollment/relogin/challenge/completion, pending
reuse, encrypted storage and private QR/manual responses, consumed confirmation
code, same-code replay after a fresh login, secret-free session state, fixed
redirects, native CSRF failures, canonical/noncanonical/Unicode/NUL inputs,
wrong native OTP, six-attempt throttling, anonymous/direct/primary-only access,
active-factor replacement denial, intermediate/post-MFA version/status
revocation, logout, lifetime boundaries, replay storage failure, activation
failure after a committed claim, and last-login write failure. The complete
frozen replay/concurrency and recovery suites also passed on both engines.

The final runs have no failures, warnings, notices or deprecations. Earlier
iterations exposed and corrected the intermediate-token version gap, obsolete
configuration assertions, an imprecise DOM selector and pre-firewall cleanup
on a 405 response. No existing security assertion was relaxed to accept them.

After both final runs, SELECT counts on EACH engine returned:
users=0, TOTP=0, recovery=0, replay=0.
The two owned C4C3B DB containers and internal network were label-verified and
destroyed. No persistent QA volume existed; remaining owned resources are 0/0/0.
Other Docker applications were left running and untouched.

## Production gates still open

Production encryption/replay-key delivery, reviewed rotation/drain procedure,
replay retention maintenance, session and limiter storage, cPanel secret
management, backup/restore, TLS/vhost validation and server clock/NTP validation.
No real user, first administrator, recovery UX, trusted device, reset workflow,
business RBAC, durable audit, WordPress bridge or deployment is introduced.

## Final flags

```text
C16G22C4C3B_TOTP_FUNCTIONAL_FLOW=PASS
SCHEB_TWO_FACTOR_FIREWALL_ENABLED=YES
MFA_CHECK_POST_ONLY=YES
MFA_CHALLENGE_CSRF_ENABLED=YES
PASSWORD_ONLY_COUNTS_AS_MFA_COMPLETE=NO
MFA_SESSION_MARKER_SERVER_SIDE=YES
MFA_COMPLETE_EVENT=SCHEB_AUTHENTICATION_COMPLETE
LAST_LOGIN_AT_UPDATE_STAGE=MFA_COMPLETE
ENROLLMENT_ROUTES=GET_POST_ENROLL_AND_POST_CONFIRM
ENROLLMENT_REFRESH_ROTATES_SECRET=NO
ENROLLMENT_SECRET_ENCRYPTED_AT_REST=YES
QR_LIBRARY=endroid/qr-code
QR_LIBRARY_VERSION=6.2.0
QR_LIBRARY_SECURITY_AUDIT=PASS
QR_RENDERING=LOCAL_ONLY
EXTERNAL_QR_SERVICE_CALLS=0
ENROLLMENT_CACHE_CONTROL=NO_STORE
ENROLLMENT_REFERRER_POLICY=NO_REFERRER
ENROLLMENT_CONFIRMATION_REPLAY_PROTECTED=YES
ENROLLMENT_DIRECTLY_GRANTS_MFA_COMPLETE=NO
POST_ENROLLMENT_RELOGIN_REQUIRED=YES
ACTIVE_TOTP_DETECTED_BY_SCHEB=YES
TOTP_SECRET_IN_OPSUSER_SESSION=NO
MFA_CHALLENGE_ACCESS_STATE=IS_AUTHENTICATED_2FA_IN_PROGRESS
MFA_CHALLENGE_CSRF_EFFECTIVE=PASS
MFA_THROTTLING_EFFECTIVE=PASS
MFA_MAX_ATTEMPTS=5
MFA_THROTTLE_INTERVAL=15_MINUTES
REPLAY_HTTP_FLOW=PASS
MFA_COMPLETE_CHECKPOINT=PASS
MFA_GATE_READY_FOR_C4D=YES
SESSION_ID_ROTATES_AFTER_MFA=YES
MFA_RESETS_ABSOLUTE_SESSION_TIMER=NO
SECURITY_VERSION_DURING_MFA_REVOCATION=PASS
SUSPENDED_DURING_MFA_REVOCATION=PASS
DISABLED_DURING_MFA_REVOCATION=PASS
LAST_LOGIN_AT_UPDATE=PASS_FAIL_CLOSED_ON_FAILURE
RECOVERY_CODE_AUTHENTICATION_ENABLED=NO
RECOVERY_CODE_UX_IMPLEMENTED=NO
FIRST_ADMIN_CREATED=NO
PUBLIC_REGISTRATION=NO
PASSWORD_ONLY_BUSINESS_ACCESS=DENIED
MFA_COMPLETE_BUSINESS_ACCESS=DENIED_UNTIL_C4D
MYSQL_MATRIX_RESULT=PASS_192_TESTS_1259_ASSERTIONS
MARIADB_MATRIX_RESULT=PASS_192_TESTS_1259_ASSERTIONS
COMPOSER_VALIDATE=PASS
PLATFORM_REQUIREMENTS=PASS
COMPOSER_AUDIT=PASS
SECURITY_ADVISORIES_COUNT=0
ABANDONED_PACKAGES_COUNT=0
PHPUNIT=PASS_BOTH_ENGINES
CONTAINER_LINT=PASS
YAML_LINT=PASS_18_FILES
TWIG_LINT=PASS_8_FILES
PHP_SYNTAX=PASS_66_FILES
OPS_USERS_DURABLE_COUNT=0
DURABLE_MFA_RECORDS_AFTER_QA=0
DURABLE_REPLAY_ROWS_AFTER_QA=0
DURABLE_RECOVERY_ROWS_AFTER_QA=0
C4C_TEST_CONTAINERS_REMAINING=0
C4C_TEST_VOLUMES_REMAINING=0
C4C_TEST_NETWORKS_REMAINING=0
VENDOR_FILES_CHANGED=COMPOSER_MANAGED_ONLY
VENDOR_MANUAL_PATCHES=0
EXISTING_PACKAGE_VERSION_UPDATES=0
STAGING_ACCESSED=NO
PRODUCTION_ACCESSED=NO
REMOTE_DB_ACCESSED=NO
PRODUCTION_MFA_READY=NO
SAFE_TO_AUDIT_C16G22C4C3B=YES
SAFE_TO_DEFINE_C16G22C4C3C=YES
```

C4C3C may be designed locally; recovery implementation/activation is not
authorized by this phase and should follow independent C4C3B security review.
