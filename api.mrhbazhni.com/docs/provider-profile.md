# APP-VPS-OPS-3A3 provider profile

## Frozen contract and two explicit clarifications

3A1 and3A2 remain unmodified. contracts/ contains byte-identical snapshots.
There are exactly four operations:

| Method | Path | Fine scope |
| --- | --- | --- |
| GET | /v1/tours | tours:read |
| GET | /v1/tours/{tourId} | tours:read |
| PUT | /v1/provisioning-operations/{operationId} | provisioning:write |
| GET | /v1/provisioning-operations/{operationId} | provisioning:read |

3A2 used coarse tours:provision for both operation resources. For backward
compatibility an explicitly granted tours:provision authorizes both fine
provisioning scopes, but does not grant tours:read. New configurations should
grant only the fine permissions actually needed. A write-only credential
cannot read operations; a read-only credential cannot create them.
No scope is implicitly granted by the principal's name.

The3A3 example code/message envelope conflicts with the closed3A2 error
schema. The frozen wire shape therefore takes precedence:
{"error":{"code":"..."}} with an optional matching terminal operation on PUT.
No provider-supplied arbitrary message, debug detail or token is emitted.
OPS retains its fixed French messages. No semantic change to frozen3A2 is made.

## Authentication

API_SERVICE_CREDENTIALS is an environment JSON list of at most16 records:
service_id (stable ASCII identity), token_sha256 (64 lowercase hexadecimal),
scopes (closed string list). There is no raw token, real credential or
production seed in this repository. SHA-256 is appropriate for a high-entropy
service bearer credential, not for human passwords.
Authentication hashes the incoming credential and performs hash_equals
comparisons across configured records. Invalid/empty configuration denies.
Rotation uses distinct token hashes with the SAME stable service_id; durable
operation ownership survives rotation. Other owners see OPERATION_NOT_FOUND,
including a colliding PUT, without foreign operation data.
No sessions, cookies or redirects. Responses are JSON and private/no-store.
The application exception subscriber consumes errors before the framework
error logger, emits only closed machine codes, and never forwards causes.
A future web-server/proxy access-log policy is outside this local lot and
must independently exclude Authorization/request-body logging.

## Schema and immutability

provisioning_operations uses InnoDB:
- operation_id CHAR(36) ascii_bin PRIMARY KEY, canonical lowercase UUIDv4;
- service_identity VARCHAR(80) ascii_bin, stable authenticated owner;
- tour_id VARCHAR(20) ascii_bin, canonical positive decimal string;
- expected_revision VARCHAR(128) ascii_bin, immutable opaque revision;
- command_fingerprint CHAR(64) ascii_bin, deterministic SHA-256;
- state VARCHAR(16), closed five-state CHECK;
- result_code VARCHAR(40) nullable, machine code only;
- created_at, updated_at DATETIME(6), UTC;
- completed_at DATETIME(6) nullable;
- authoritative_revision VARCHAR(128) nullable.
Secondary index(state,created_at,operation_id) supports claiming.
CHECK constraints protect terminal completion and successful revision shape.
The application transition policy additionally validates legal transitions
and corresponding result codes.

Fingerprint input is exact canonical JSON with tour_id then expected_revision.
Payload key ordering is immaterial; string values are not coerced.
Owner binding, stored command fields AND constant-time fingerprint equality
are checked on replay. Client-supplied owner/type/pricing/mapping are refused.

Admission uses INSERT inside a short transaction protected by the global PK,
NOT a SELECT-then-INSERT race. Duplicate-key handling rolls back and reads
the committed winning row on a fresh snapshot; an identical command returns
the existing resource, a changed command409 OPERATION_ID_CONFLICT.
This lookup does not depend on today's revision or availability.
Commands and owners are never updated, overwritten, deleted or auto-expired.

## State machine and disabled processing

Allowed only:
PENDING -> RUNNING
RUNNING -> SUCCEEDED | REJECTED | FAILED

Terminal states never return to PENDING/RUNNING. Claims use FOR UPDATE SKIP
LOCKED. Transitions lock the row, verify expected state and policy, and commit
locally. Stale transition retries are no-ops, not a second execution.

PUT returns201 PENDING for a new committed identity. Same-ID replay returns
200 PENDING/RUNNING/SUCCEEDED, or409/422 with the matching terminal refusal.
GET returns200 for any known explicit state, including FAILED/REJECTED.
GET of an unknown/foreign operation returns404 and never inserts or executes.
Invalid UUID/body returns400; authentication/authorization401/403.
Runtime catalogue/detail return503 BACKEND_UNAVAILABLE, never fixture Tours.

The explicit CLI worker is intentionally named DisabledExecutionWorker.
It has NO executor execution method, network call or SUCCEEDED transition.
With unavailable authoritative source or disabled Classic/Organized executor
it records FAILED/PROVISIONING_FAILED because this implementation can prove
that no business effect was attempted. BACKEND_UNAVAILABLE cannot be stored
as a terminal REJECTED result under frozen3A2; a controlled definitive FAILED
preserves the frozen code/state profile without claiming provisioning success.
A known fixture-only unknown type or revision conflict can produce REJECTED.
No real revision is invented in runtime.

An unexpected exception after RUNNING, or ambiguous DB COMMIT, is NOT
automatically converted to FAILED. It remains durably observable or
temporarily uncertain; no automatic worker retry or state resurrection.
A claimed operation left RUNNING requires future explicit reconciliation.
No RUNNING timeout reset, scheduler or blanket recovery loop is provided.

## Lost response and database acknowledgement

A lost PUT response is recovered by GET of the SAME UUID. There is no server
replacement ID, new operation or mutation during recovery. A post-COMMIT
exception yields503 to the caller; it never causes a synthetic FAILED row.
Tests use a real SQL COMMIT followed by an injected acknowledgement exception,
then verify that GET recovers the committed PENDING row and replay remains
idempotent.

Durable identity idempotence is implemented and qualified here. Atomic
business-effect idempotence is NOT claimed: no business engine is connected.
Before future activation the selected branch must prove atomic effect,
revision advancement and operation finalization, plus per-tour fencing.
Classic and Organized transactions must never be merged or held open across
external network/WordPress calls.

## Migration and test ownership

Version20261122000100 is additive and does not alter existing tables.
Its down() refuses destructive reversal. No live data, real credentials,
editorial payloads, secret, DSN, exception or SQL text is stored in the registry.
DBAL prepared parameters are used for all data values.

The local QA network is internal, without published ports. Only resources
labelled for this lot may be removed. Database data is tmpfs, not a persistent
shared Docker volume. MariaDB11.4 is primary; existing MySQL8.4 is supplementary.
Both engines apply the actual migration in the owned empty QA schema.
No remote database or real HTTP API is accessed.
