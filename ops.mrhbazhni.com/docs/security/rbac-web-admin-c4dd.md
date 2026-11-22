# RBAC web administration (C4D-D)

## Surface and authorization

The only new routes are GET /admin/security/rbac and POST
/admin/security/rbac/users/{userId}/roles/{roleCode}/{assign|revoke}.
The narrow prefix's ROLE_OPS_USER rule precedes the unchanged final catch-all.
Business roles are not Symfony roles.

The GET controller checks IDENTITIES_VIEW through the existing centralized
voter before reading identities. The read projection contains only ID, email,
display name, status and active predefined role codes. It uses prepared SQL,
deterministic ID ordering and at most 50 displayed identities (51-row lookahead).
Pages are integers from 1 to 10000; there is no arbitrary search or sorting.

POST controllers check action/target/role-bound Symfony CSRF, then call the
existing mutation service. They do not preempt ROLE_ASSIGN authorization or
look up targets. The service retains all existing identity, MFA, version,
catalog, last-admin, NOOP, transaction and audit checks.

## Trusted HTTP context and error mapping

The mutation service accepts an optional OpsAuditSourceChannel enum, defaulting
to SYSTEM. The controller always supplies the HTTP enum literal. No field,
header, query or browser operation ID is used as a trusted context.
Operation IDs are still generated once by the service.

For HTTP only, the service preserves the existing internal canonical policy
exception after its one audit append attempt. The controller maps it to a generic
403 without rendering its reason. SYSTEM/CLI callers retain their exact generic
RuntimeException contract. Infrastructure errors map to a generic 503; no
mutation/audit retry or post-hoc success inference is added.

Effective mutation and NOOP responses use 303 back to the GET page. No flash
convention exists in the current security pages, so none is introduced.
Self-revocation uses existing security-version invalidation with no workaround.
These interactive routes use the existing human-activity marker, not a new
session-lifetime implementation.

Twig autoescaping is retained; CSRF values appear only in form inputs.
The existing OpsMfaPage response renderer supplies no-store, CSP and related
security headers to the admin page and controlled errors. Its implementation,
the MFA/session machinery and existing templates are unchanged.

No identity creation/edit/status/password UI, dynamic role/permission editor,
audit reader, AUDIT_VIEW grant or business module is present.

## Evidence reuse and targeted qualification

OpsRbacTransaction, OpsSecurityAuditWriter, C3 bootstrap, voter, repositories,
catalogs, schema and privileges remain byte-identical to qualified C4E-C.
The modified mutation service differs only in trusted enum propagation and the
HTTP-only policy exception mapping. Reversing those explicit substitutions
in memory reproduces the exact qualified source. Existing transaction and
concurrency evidence is reused, not rerun.

New RbacAdmin tests cover HTTP access states, CSRF context binding, canonical
audit/source fields, spoofed input rejection, business denials, SQL audit
failure rollback, pagination, escaping and self-revocation invalidation.
Unit tests prove read projection/parameterization and authorization-before-query.

Directly affected non-concurrent RBAC/audit regressions and selected existing
authentication/recovery HTTP regressions run on MySQL 8.4 and MariaDB 11.4.
The complete 480-test matrices and frozen concurrency races are not repeated.
Final PRE/POST manifests bind the targeted results and reused evidence.

All execution is in owned disposable local Docker resources. There is no
persistent development server because the qualification requires zero remaining
QA containers/networks/volumes. Nothing is deployed to staging or production.
