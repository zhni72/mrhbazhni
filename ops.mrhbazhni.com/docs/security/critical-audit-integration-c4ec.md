# Critical security audit integration (C4E-C)

## Transaction and delivery contract

The identity bootstrap and RBAC mutation services inject the existing
OpsSecurityAuditWriter. Autowiring binds both the writer and mutation services
to doctrine.dbal.default_connection. Fixtures use the same Connection instance.
The writer remains transaction-neutral and its frozen schema/catalog is unchanged.

Identity bootstrap, RBAC bootstrap, effective assignment/reactivation and effective
revocation insert their SUCCESS event after preparing mutations and before the
existing COMMIT. Audit failure rolls the entire mutation back.

Each logical call generates one server-random operation ID. NOOPs write no event.
An ambiguous COMMIT reports generic failure, without a second audit attempt,
post-hoc success inference, or automatic retry.

OpsRbacMutationDenied is an internal canonical policy signal, not an external
error contract. OpsRbacTransaction preserves it only after a confirmed rollback.
The mutation service then attempts one DENIED append outside the transaction,
and always returns the existing generic refusal. A failed append cannot authorize
an operation. Infrastructure errors are not recategorized as policy denials.

For competing final-admin revocations the existing last-admin protection read
takes precedence over fresh-actor denial classification. No successful operation
bypasses the post-lock identity/version checks or the existing MFA-aware voter.
The dedicated last-admin event replaces, rather than supplements, generic denial.

## Trusted source channels

Bootstrap events use CLI. Current role-service calls use SYSTEM, even when a
test fixture holds a Request. No Request, header, session ID, argv, exception text
or caller-provided channel is persisted. Future HTTP propagation belongs to C4D-D.

No audit read route/UI, AUDIT_VIEW activation, authentication/MFA/recovery event,
new event code, grant expansion or asynchronous delivery is introduced.

## Qualification

CriticalSecurityAuditIntegrationTest covers four success operations, four
audit-failure rollbacks, four applied-COMMIT/lost-ack outcomes, canonical denials
with both available and failing audit storage, outside-transaction denial
appends, exact event counts, NOOPs and persisted-row secret canaries.

RbacMutationTest checks audit/transition correspondence in real SQL-lock races:
assign/assign, revoke/revoke, assign/revoke, competing last-admin revocations,
concurrent one-shot CLI bootstrap and stale-actor reauthorization.
The C3 standalone fixture retains its original checks with atomic event checks
and an added audit-failure injection. Audit reads/cleanup use QA admin accounts
only; runtime audit privileges remain INSERT-only.

Run on isolated MySQL 8.4 and MariaDB 11.4 with no published ports. The source
and vendor mounts are read-only; generated caches/logs live in disposable tmpfs.
Warm the disposable Symfony cache before measuring CLI lock contention.
Final evidence includes stable whole-project/security/vendor SHA-256 manifests.
