# C16G22C4C3C2A: Restricted recovery authentication

## Baseline and scope

Local-only on the C1/R3 frozen 7,017-file manifest:
`776023ac147dda4132cee468ff8f98a85b75f0b43569682bd53bb95ac42639ec`.
Composer validation/platform/advisory checks and container/YAML/Twig lint
passed before implementation. No dependency, vendor, migration, cPanel,
C1 persistence or C3A crypto/replay change.

Recovery does not implement TOTP replacement, factor quarantine, version
revocation on code use, bootstrap, contact delivery or durable C4E auditing.
No recovery roles, capabilities or business access are granted. Production
recovery remains blocked.

## Installed authentication chain

The locked and installed Scheb bundle and backup-code package are v8.7.0.
The interface has these exact signatures:

```php
public function isBackupCode(object $user, string $code): bool;
public function invalidateBackupCode(object $user, string $code): void;
```

The sequence follows installed source, not an assumption about event names:

1. TwoFactorAuthenticator::authenticate dispatches ATTEMPT while a two-factor
   intermediate token is present. Existing identity, primary metadata and
   lifetime checks apply. The recovery form opts in with POST-body intent only.
2. During CheckPassportEvent, the native throttle (2080) and CSRF listener
   (512) precede the Scheb backup listener (16). AbstractCheckCodeListener
   requires the active provider to have been prepared.
3. CheckBackupCodeListener emits CHECK, invokes isBackupCode, then emits VALID
   before calling invalidateBackupCode. VALID is still only pre-verification.
   INVALID rejects explicit recovery attempts without falling back to TOTP.
4. Only after invalidateBackupCode returns does AbstractCheckCodeListener
   resolve the badge. A generic authentication exception aborts the passport,
   preventing token creation and COMPLETE.
5. TwoFactorAuthenticator creates the finished token. Symfony stores it and
   calls onAuthenticationSuccess, which emits SUCCESS then COMPLETE on the
   completed path, and invokes the success handler afterward. At COMPLETE,
   OPS consumes its own proof; it does not trust the finished Symfony token
   to imply normal MFA.

## Proof and persistence

OpsRecoveryBackupCodeManager uses the frozen formatter and never reads a
recovery credential from a query string. CHECK applies the recovery limiters
before cryptographic work. For a valid-format attempt, isBackupCode computes
one HMAC-SHA-256 and probes the unique owner/version/fingerprint index, joined
to the current ACTIVE pointer and unused code. It does not read or verify
password hashes. It pins the matching batch and row IDs in a WeakMap keyed by
the actual main Request. This read-only match is not consumption proof.

R2B adds nullable fingerprint and key-version columns. The fingerprint binds
the versioned domain, length-prefixed user ID and canonical 16 code bytes
using a dedicated, independent 32-byte CSPRNG key supplied as canonical
base64 in OPS_RECOVERY_LOOKUP_KEY. Existing password hashes are untouched.
New issuance and regeneration persist both the existing password hash and the
fingerprint. Legacy NULL fingerprints are deliberately ineligible online,
regardless of batch size. Before production enablement, operators must
identify current ACTIVE hash-only batches and have users regenerate them
through authorized normal MFA. Production key delivery and rotation are open
gates; this phase defines neither.

During invalidation, the same default DBAL connection must be in autocommit
mode and have no caller transaction. An outer transaction locks the owner,
checks ACTIVE/version/credential context, and pins the same expected batch.
It uses a CAS on the pinned row and the existing C1 final-code
exhaustion/pointer removal. A failed CAS, changed batch or storage failure
aborts authentication. Only after the outer commit returns successfully
does the manager mark consumption proof. The proof has no plaintext, hash,
fingerprint, cookie, query or form source; COMPLETE removes it on retrieval.

| Transaction outcome | Code | Authentication |
| --- | --- | --- |
| Definitely rolled back / commit not applied | Remains unused | No proof or recovery state |
| Confirmed commit | Consumed | Same request may complete restricted recovery |
| Unknown outcome (e.g. lost COMMIT acknowledgement) | May already be consumed | Fail closed: no proof, recovery state, MFA marker or last_login_at update |

Never infer authentication success from a later used_at read: it cannot
prove ownership of the transaction. A future durable, attempt-bound
idempotency record could enable reconciliation, but is not implemented.

A used code remains consumed if session rotation or later completion fails.
No remaining codes are revoked after a single successful use in C2A. The
final code exhausts its batch and removes the pointer without generating
another batch. C2B owns replacement and revocation of any remaining old codes.

## Restricted routes and time

The existing TOTP COMPLETE path still writes last_login_at, rotates the session
and sets the ordinary MFA marker. Its original success handler is delegated to
unchanged for normal authentication. The recovery branch only rotates and
sets server session metadata: user ID, security version, UTC authentication
instant and method=recovery. It clears the ordinary MFA marker, does not write
last_login_at, and does not advance security_version or change the TOTP factor.

OpsRecoveryRequirement checks the current OPS identity/status/version, existing
absolute and idle limits, marker identity/method and absence of ordinary MFA.
It accepts age exactly 600 seconds, rejects a future marker or any greater age,
and never refreshes the recovery timestamp. /auth/recovery is a technical page
without operational data. The restricted session gate blocks existing primary,
enrollment and C1 management pages, as well as the normal MFA completion page.
Public login may begin a new primary session and clears any recovery marker.
POST+CSRF logout uses existing full-session invalidation. No generic fully
authenticated token or ROLE_OPS_USER grants business access: the original
catch-all requiring an ungranted role is unchanged.

## Throttle and generic failures

The explicit saved-code form shares the existing Scheb POST/CSRF check path,
not a new authentication endpoint. The recovery-specific Symfony rate limiters
reserve one verification attempt before the fingerprint lookup: five checks per canonical
identifier + IP and 25 per IP in 15 minutes. This conservatively charges
successful submissions too, so successes do not reset the recovery budget.
Native login/TOTP rate-limiter configuration is untouched. The recovery
cache pool is local, not a frozen shared production limiter or a claim of
cross-node locking. Generic failures omit all storage, hash and code details.

## Original C2A verification (before R2B)

The new RestrictedRecoveryTest suite exercises the installed event dispatcher
and firewall. It observes CHECK and VALID before any consumed row or proof,
then observes the committed row before the OPS COMPLETE branch. The storage
fault test uses a disposable database trigger after pre-verification. The
race uses separate browser clients/processes on real DB connections; both
wait at Scheb VALID before they are released to consume the same code.

The C1 configuration assertion expecting backup codes disabled was replaced
by a strict assertion of the enabled custom OPS manager. All other C1 and
normal TOTP assertions remain unchanged.

| Verification | Result |
| --- | --- |
| Targeted real-firewall suite | 28 tests, 376 assertions |
| Full MySQL 8.4.13 matrix | 332 tests, 2,660 assertions |
| Full MariaDB 11.4.13 matrix | 332 tests, 2,660 assertions |
| Concurrent same-code recovery | 1 restricted success, 1 rejection per engine |
| Storage failure after VALID | No COMPLETE, no session marker, no consumption |
| Hard expiry | 600 seconds accepted; 600 seconds + 1 microsecond rejected |
| Existing absolute upper bound | Independently verified with a one-second-old recovery marker |
| Composer validate / platform / locked audit | PASS; 0 advisories, 0 abandoned |
| Container / YAML / Twig / PHP syntax | PASS; 19 YAML, 12 Twig, 95 PHP files |
| Durable security rows and QA triggers | 0 in both schemas before teardown |
| Owned Docker resources | 0 containers, 0 volumes, 0 networks |

Full matrices completed with no skips, errors, warnings or notices. Test engines
were disposable tmpfs-only instances on an internal network with no published
ports. No staging, production, WordPress or remote database was contacted.

The inventory permits six existing-file changes (Scheb/security/services
configuration, the targeted COMPLETE branch, the challenge template, and the
single configuration test expectation) plus thirteen new implementation,
test or documentation files. No deletion. Removing the two injected
dependencies and the new branch reproduces the original C3B subscriber
SHA-256 exactly. Neutralizing the nineteen authorized paths reproduces the
full C1/R3 baseline manifest; all 6,462 vendor files remain byte-identical.

## R2B local verification

| Verification | MySQL 8.4.13 | MariaDB 11.4.13 |
| --- | --- | --- |
| Additive migration with preexisting legacy rows | Rows preserved, new columns NULL | Rows preserved, new columns NULL |
| Focused suite | 50 tests, 1,008 assertions | 50 tests, 1,008 assertions |
| Full suite | 346 tests, 2,945 assertions | 346 tests, 2,945 assertions |
| Discovery across ten observed scenarios | 1.066-2.772 ms (median 1.459 ms) | 1.753-4.401 ms (median 2.652 ms) |
| Same-code workers | One restricted success and one rejection | One restricted success and one rejection |
| Durable security rows and QA triggers before teardown | 0 | 0 |

Each instrumented discovery performed one HMAC and one indexed query, with
no password-hash scan. Legacy two- and twelve-code batches stayed unchanged.
Timings are local observations, not a guarantee of equal wall-clock duration.
The trigger test proves definite rollback. The test-only DBAL wrapper applies
a real commit and throws after closing the connection to simulate a lost
acknowledgement; the code stays consumed, without granting authentication.

Composer validation, platform checks and locked audit passed (zero advisories
and abandoned packages), as did both container lints, 20 YAML, 12 Twig and
100 PHP syntax checks. No owned Docker containers, volumes or networks
remain. No staging, production or remote DB was accessed.

R2B is ready for independent local audit. C2B, C4D and production recovery
remain blocked.
