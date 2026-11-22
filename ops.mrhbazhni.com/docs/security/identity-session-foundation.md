# OPS identity and session foundation (C4C1)

This is a private DBAL-only application foundation, not an authentication flow.
There are no login/authenticator/logout, MFA, bootstrap-account or business-role
implementations. ROLE_OPS_USER is only a technical marker, never a business permission.

## Identity and identifiers

IDs remain positive canonical decimal strings through UINT64_MAX. No integer
narrowing or arithmetic is performed on IDs. Identity/security snapshot fields
are readonly. Only the hash and updated timestamp have a narrowly scoped rehash
mutation: Symfony PasswordUpgraderInterface requires the passed object to match
the successfully persisted hash. Rehash does not mean password change; it does
not bump security_version or credentials_changed_at. Future actual credential
changes must update these security fields atomically to revoke sessions.

V1 email identifiers are ASCII-only, syntactically validated using Symfony's
HTML5 email constraint, at most 254 bytes. All whitespace/control characters,
including surrounding whitespace, are rejected. ASCII strtolower is deterministic
and locale-independent. Dots and plus tags are preserved. There is no EAI, IDN,
provider-specific, DNS or network canonicalization.

All timestamps are immutable UTC objects. SQL DATETIME(6) is parsed explicitly
as UTC and writes convert to UTC with six fractional digits. Connections retain
their UTC initialization. DBAL query logging/profiling is disabled so bound
credential hashes do not enter SQL debug traces. Do not dump credential-bearing
repository results or authentication exceptions; sensitive arguments are marked.

## Passwords and rehash

Native intl normalizes UTF-8 to NFC before hashing and verification. Length is
15 through 128 Unicode code points after NFC. No trimming, lowercasing, altered
spaces, composition rules or expiry. The replaceable local blocklist has a small
exact-match seed only; a stronger offline compromised-password source remains
future work. Verification never applies a newly changed blocklist retroactively.
Future authenticators MUST normalize before creating Symfony PasswordCredentials,
or use OpsPasswordService consistently, without logging raw input.

Symfony auto and its existing production defaults are unchanged. Test-only costs
remain reduced. Rehash uses a prepared compare-and-swap on id, old hash, ACTIVE
status and expected security version. Failed/stale upgrades do not overwrite newer
credentials or mutate the user instance.

## Session comparison

The full password hash is replaced by its crc32c fingerprint in serialization,
following Symfony 7.4's documented pattern. Session-only snapshots cannot be
used for password verification or rehash. Repeated serialization does not hash
the fingerprint again. Debug output excludes the hash. EquatableInterface
compares identity, canonical identifier, ACTIVE status, security version,
credential-change timestamp and password fingerprint. Display name changes
alone do not revoke sessions. Actual Symfony ContextListener refresh is tested.

Reference: https://symfony.com/doc/7.4/security.html#understanding-how-users-are-refreshed-from-the-session

Production cookie: __Host-OPSSESSION, Secure, HttpOnly, SameSite=strict, Path=/,
no Domain, session lifetime cookie. Session payload stays server-side. No JWT,
remember-me, browser localStorage/sessionStorage or script-readable auth cookie.
HTTPS is required for realistic browser testing.

## Lifetime and future wiring

OpsSessionLifetimeGuard is a reusable service, deliberately NOT wired to routes
yet. C4C2 must call check() on every authenticated request before performing any
action. Only explicit human interactions pass true; polling/background requests
must pass false. Missing/malformed/future lifetime state invalidates the session.
Idle expires at 900 seconds, absolute at 28800 seconds. Human interaction cannot
extend the absolute deadline. These limits are NOT PHP garbage collection.

Rotate the session ID after successful primary authentication and again after
successful MFA; begin the authenticated lifetime only after the required full
authentication. Verify Symfony session migration and token clearing on lifetime
failure in C4C2. No rotation/login flow is implemented in C4C1.

## Migration and isolated QA

The new status CHECK preserves the frozen C4B migration. Its length predicates
reject PAD SPACE trailing-space aliases as well as unknown/lowercase states.
MySQL DROP CHECK and MariaDB DROP CONSTRAINT remove only this new constraint.
Both engines must pass up, invalid/valid statuses, down-new-only, schema
preservation, forward again and full tests. Identity fixtures exist only in
rollback transactions in explicitly opted-in ephemeral Docker databases.
No user creation API, real account or persistent fixture is included.

Default tests skip DB integration without OPS_DB_QA_ENABLED=1. Identity DB tests
also require an exact local QA host, runtime user and database name before
connecting. Never supply remote DSNs to QA. Run Docker with source readonly and
cache/build/log/share directories under tmpfs to avoid project artifacts.

## Future MFA decision, not installed

C4C3 candidates: scheb/2fa-bundle ^8 and scheb/2fa-totp ^8. Re-check maintenance,
security advisories, Symfony 7.4 and PHP 8.5 compatibility before installing.
Do not use abandoned scheb/two-factor-bundle or implement custom TOTP crypto.
RFC 6238 is the algorithm reference, not a request to implement it.
