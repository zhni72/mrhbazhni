# OPS primary authentication and session enforcement (C4C2)

## Scope and route boundary

This phase implements primary email/password authentication, not operational
access or MFA completion. No administrator, password reset, enrollment,
registration, recovery, business capability, audit ledger or WordPress bridge
exists.

Production route matrix:

| Route | Methods | Classification | Access |
| --- | --- | --- | --- |
| /login | GET, POST | PUBLIC | GET renders; only form POST authenticates |
| /auth/primary | GET, HEAD | PRIMARY_AUTH_ONLY | ROLE_OPS_USER; no operational data |
| /logout | POST | PRIMARY_AUTH_ONLY | Symfony logout with CSRF |
| Any other matched route | any | MFA_FUTURE_REQUIRED | ROLE_OPS_MFA_COMPLETE, never granted in C4C2 |

The test environment adds only /_qa/denied to prove the catch-all rejects
a primary-authenticated user. It is absent from production. Unmatched paths
remain 404, not operational endpoints. No development firewall bypass exists.

ROLE_OPS_MFA_COMPLETE is a reserved technical gate only, NOT business RBAC.
OpsUser still grants only ROLE_OPS_USER. Password-only authentication is
insufficient for all future operational routes. C4C3 must integrate real MFA;
this marker must never be granted merely because the password succeeded.

## Authentication

The main firewall is explicitly stateful and retains the C4C1 DBAL provider and
status checker. OpsLoginAuthenticator extends Symfony AbstractLoginFormAuthenticator
only for the frozen input, cost equalization, failure and redirect contracts.

Form input uses email, password and _csrf_token. The authenticate CSRF token ID
is authenticate. Non-form login POSTs are rejected; GET/query credentials cannot
authenticate. Invalid scalar types become invalid credentials, not PHP type errors.
The UI does not redisplay a password or accept a target path.

The C4C1 email canonicalizer runs before the Passport identifier is constructed,
so case variants share Symfony's identifier+IP limiter key. C4C1 password
normalization runs before PasswordCredentials AND PasswordUpgradeBadge are created.
No trim, lowercasing or altered spaces are introduced.

Symfony checks throttling before CSRF and checks CSRF before invoking the user
loader. The custom loader delegates to the real OpsUserProvider. Unknown users
and inactive accounts exercise one current Symfony hasher operation using
ephemeral random input; its output is discarded. No fake DB account, plaintext
secret or dummy credential is persisted. This avoids a gross cost bypass,
not mathematically constant response timing.

The custom UserBadge loader is not a PasswordUpgraderInterface, so the
PasswordUpgradeBadge explicitly receives the existing provider. Symfony's
LoginSuccessEvent rehash listener can then persist a needed upgrade through
the C4C1 compare-and-swap path. Failed attempts never call that upgrade path.

Failures all redirect to /login with one boolean marker. The UI always renders
the same fixed French message: "Identifiants incorrects ou accès indisponible."
AuthenticationException objects and their messages are never rendered or
stored by the application failure handler. expose_security_errors is none.

The native DefaultAuthenticationSuccessHandler uses:
- always_use_default_target_path: true
- default_target_path: /auth/primary
- use_referer: false

Browser POST/query target paths, saved targets and referrers cannot select
the successful redirect destination.

## Throttling

Symfony login_throttling is enabled with 5 attempts / 15 minutes and
cache.rate_limiter. The built-in DefaultLoginRateLimiter retains both:
- canonical identifier + IP: 5 failures
- IP-global breadth protection: 25 failures across identifiers

Successful authentication resets the local identifier+IP limiter, not the
global IP protection. There is no permanent account lockout or external service.
Local limiter storage is the existing filesystem-backed Symfony cache pool.
Its persistence/shared-backend suitability is NOT frozen for production.
Local tests reset the isolated cache, never wait 15 minutes.

## Sessions

The native Symfony fixation strategy is explicitly migrate. The successful
primary login initializes the existing lifetime guard. Symfony then rotates
the pre-authentication CSRF session ID; the old session must not contain the
authenticated token. Native Symfony session/logout primitives are retained.

The lifetime guard's C4C1 implementation remains unchanged. C4C2 deliberately
starts the primary-session lifetime at primary password success. A future
MFA-complete transition must define/review the final lifetime and rotate again.

OpsSessionEnforcementSubscriber runs after the firewall on main requests. It
forces the normal user refresh, then checks the session lifetime. If access
control throws before that subscriber can run, its AccessDeniedException
handler checks expiry without marking human activity. Expiry invalidates the
server-side session, clears the authenticated token and redirects only to /login.

The route default _ops_human_activity=true opts /auth/primary GET into human
activity. HEAD/OPTIONS never refresh activity, even on that route. Other routes
must deliberately opt in; background routes must not. Neither query parameters
nor every authenticated request automatically extend the deadline.

Both expiry comparisons are >=:
- last human activity + 900 seconds: expired
- authenticated_at + 28800 seconds: expired

Human activity never moves authenticated_at. Garbage collection is not the policy.
Security-version changes and suspension/disabling are enforced by the existing
DB refresh + EquatableInterface comparison on subsequent authenticated requests.

Logout is matched by the POST-only route name, not a method-agnostic raw path.
It uses Symfony's logout CSRF ID logout and field _csrf_token. GET is 405 and
does not log out; missing/invalid CSRF is rejected without a logout.
Successful logout invalidates session state, removes authentication and redirects
to /login. A retired empty session cookie may be removed rather than replaced.

last_login_at remains deferred to C4C3: primary password success is not a
completed MFA login. No success/failure handler writes that field.

## Logging and storage boundaries

Only fixed technical event names are emitted on the ops_security channel:
primary_authentication_succeeded, primary_authentication_failed,
primary_authentication_throttled, primary_session_expired,
primary_session_logged_out (all prefixed ops.).

No user identifier, password/hash, CSRF token, session ID, cookie, authorization
header, request object or exception object is attached. Generic framework
security/request diagnostics are excluded from the configured log sinks because
they may carry identifiers, exceptions or request URIs. DBAL parameter logging
remains disabled. This is not a durable security/business audit; C4E owns that.

Production cookie flags remain the frozen C4C1 contract:
__Host-OPSSESSION; Secure; HttpOnly; SameSite=strict; Path=/; no Domain.
No remember-me, JWT or browser storage token is configured.

Native/files sessions remain unchanged. Before staging, audit cPanel save_path,
permissions, GC, cross-request persistence and the future VPS strategy.
Production session and limiter storage are explicitly NOT frozen; no Redis
or other new infrastructure dependency is installed here.

## QA safety and boundaries

Functional tests use Symfony KernelBrowser HTTP requests with HTTPS-origin
cookies and mock-file session persistence under temporary cache paths. They
exercise the actual firewall, provider, CSRF, native limiter, password migration
and status refresh against isolated DBAL fixtures. This is not a claim of
production browser/native-handler persistence readiness.

All DB tests require explicit local opt-in and validate the isolated host/user/
database contract before connecting. New QA containers reuse the frozen C4C1
hostname shape but carry distinct C4C2 ownership labels and a unique internal
network. No ports, remote DSNs, durable volumes or real customers are involved.
Each fixture transaction rolls back; final user count must be zero.

C4B/C4C1 migrations, all C4C1 application security classes, cPanel files,
Dockerfiles and dependencies remain untouched. The obsolete C4C1 test assertion
that login routes must not exist is replaced by the C4C2 route-boundary tests.
