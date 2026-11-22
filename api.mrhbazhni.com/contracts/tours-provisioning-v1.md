# Tours / provisioning HTTP contract

Version: /v1. Status: contract-only; no provider and no live OPS binding.
Origin reserved for the future provider: https://api.mrhbazhni.com
Machine contract: tours-provisioning-v1.openapi.json (OpenAPI 3.1).

## Scope and ownership

WordPress owns editorial titles/content, SEO, media and public publication.
API/OPS exchange operational snapshots only. Operational labels are not editorial commands.
No browser-provided type, product mapping, pricing, READY flag or Organized payload is trusted.
The API reads authoritative state and chooses CLASSIC or ORGANIZED itself.
UNKNOWN/invalid types never select Classic.

3A1 remains unchanged. Its empty catalog and disabled backends remain bound in services.yaml.
New integration classes are excluded from discovery and are constructed explicitly in tests.
There is no HTTP transport implementation, credential, API server, DB migration or runtime activation.
The default transport throws a sanitized BACKEND_UNAVAILABLE error without I/O.

## Exactly four HTTP operations

| Method | Path | Scope |
| --- | --- | --- |
| GET | /v1/tours | tours:read |
| GET | /v1/tours/{tourId} | tours:read |
| PUT | /v1/provisioning-operations/{operationId} | tours:provision |
| GET | /v1/provisioning-operations/{operationId} | tours:provision |

There is no POST, DELETE, callback, generic SQL endpoint or execution endpoint.
No experimental idempotency header is required.

All responses are application/json, private/no-store, including errors.
No redirects, automatic transport retries or credential forwarding to another origin.
GET never provisions. PUT creates an immutable provisioning-intent resource, not an editable
tour and not a command that can be overwritten with another payload under the same ID.

## Service authentication

Authorization: Bearer <service-credential>, injected by the future trusted transport.
HTTPS with certificate verification is mandatory. Origin must be pinned to the configured
API origin. No credential in URL, DTO, body, logs, exceptions, traces or user-facing text.
This document does not create or prescribe an actual key, signing algorithm or token service.
Stable service identity and least-privilege scopes survive credential rotation.
Operation ownership is attached to that stable identity, not to the rotating secret.
Missing/invalid credentials return 401; an authenticated service without scope returns 403.
Ownership failures disclose no foreign operation data. Backend authentication failures never
enable a WordPress/DB fallback. TLS/auth/rotation will be qualified in the provider lot.

## Read representation

GET /v1/tours accepts limit=1..100 (default 50) and an optional opaque base64url cursor.
Response: {"items":[Tour,...],"next_cursor":null or cursor}.
An empty items list is a genuine provider result, not a synthetic OPS seed.
GET /v1/tours/{tourId} returns one flat Tour object, not an editorial product.

All Tour fields below are required; nullable fields must be explicitly null when unknown:
- id: positive canonical decimal string, at most 20 digits; never cast to a PHP integer.
- operational_label: nonblank UTF-8 operational label, max 200 characters, no controls.
- type: CLASSIC or ORGANIZED only.
- operational_status: nullable lowercase status token, max 32 ASCII characters.
- provisioning_state: NOT_PROVISIONED, READY, BACKEND_UNAVAILABLE or UNKNOWN.
- product_id: nullable positive canonical decimal string.
- duration_minutes, min_capacity, max_capacity: nullable positive 32-bit integers.
- adult_price, child_price: nullable nonnegative decimal strings with exactly two places,
  max 10 integral digits; never JSON floats. No price computation/rounding is performed by OPS.
- currency: nullable three-letter uppercase currency. Required nonnull if either price exists.
- slots, departures, pickups: required lists, each bounded to 1000 items.
- revision: authoritative opaque token, 1..128 ASCII letters/digits/underscore/hyphen.
- timezone: IANA identifier defining the local calendar/clock fields below.

Slot: id, start_time, end_time, status.
Departure: id, departure_date, reference_start_time, capacity_total, status.
Pickup: id, city, meeting_point, pickup_time.
IDs are canonical decimal strings. Clocks are HH:MM:SS in 00:00:00..23:59:59, not durations.
Dates are valid Gregorian YYYY-MM-DD dates. Departure status is
open / confirmed / closed / cancelled. Labels/statuses follow the Tour text/token profiles.
Duplicate IDs within a list/page or across pages are refused by the prepared catalog.
The prepared catalog bounds traversal to 50 pages and rejects cursor cycles; it returns
no partial listing if traversal/validation fails.

Capacity per booking and total departure inventory are independent: no invented comparison
capacity_total <= max_capacity is enforced. Dates/prices are validated structurally only;
the API remains responsible for all bookability, cutoff and pricing rules.

The mapper rejects missing required fields, unknown types and all extra properties,
including editorial/SEO/media fields, at every modeled object level.
Strict objects are an intentional v1 profile. Adding a field requires a coordinated
contract release or a new API version, not silent interpretation by an older client.
No mapping defaults a missing type, revision or readiness.
Existing active status, product mapping and _mzh_experience_type are not provisioning proof.
The current four-state 3A1 tour display does not encode completed operation outcomes:
the operation resource below is authoritative for actual completion.

## Minimal command and operation identity

PUT body, exactly:
{"tour_id":"9","expected_revision":"r_17"}

operationId is an OPS-generated canonical lowercase UUIDv4 in the URL.
OPS must durably retain the command and operationId BEFORE first transmission. The same
user intent, double click, reconnect and retry MUST reuse that identity and original body.
The browser is not the authority for operationId, revision or the command payload.
ProvisioningCommand::plan() generates an identity but does not persist or transmit it.
Nothing wires this planning helper into 3A1. Durable intent retention belongs to the next lot.

Provider MUST enforce:
1. Global uniqueness of operationId and immutable ownership + original command binding.
2. Existing-ID lookup/binding comparison BEFORE checking the current tour revision.
   Same ID + same owner + same body returns the same operation without re-execution.
   Same ID + changed tour/revision returns 409 OPERATION_ID_CONFLICT, never an overwrite.
3. Authoritative tour loading/type selection, expected_revision checking and per-tour
   serialization/fencing. Different IDs racing the same revision cannot both apply effects.
4. One committed effect per identity; successful effect and resulting authoritative
   revision advance must be atomic with the final durable operation outcome in the
   selected branch's transaction. Classic and Organized transactions are never merged.
5. Crashes/worker retries cannot bypass the identity/fencing or repeat an already committed
   branch. If commit outcome is unknown, reconcile under that identity; never mark FAILED
   merely because acknowledgement was lost.
6. Operation IDs are never reused. Retain a queryable result or non-reusable archived
   binding/tombstone; no silent TTL expiry permits another execution.
7. Strongly consistent authenticated GET-by-ID from the durable registry, not a stale
   replica or an in-memory queue as the sole source of execution truth.

These are provider acceptance requirements, NOT claims of implemented DB guarantees here.
The frozen WordPress executor commits internally; it must gain a separately approved,
validated transaction/outcome integration point before the future provider can satisfy
these guarantees. This phase neither wraps it blindly nor copies its rules.

## Operation representation and states

Required fields:
operation_id, tour_id, expected_revision, state, created_at, completed_at,
result_code, authoritative_revision.

Timestamp profile: UTC YYYY-MM-DDTHH:MM:SS.ffffffZ.
completed_at is null for PENDING/RUNNING and mandatory for terminal states,
never earlier than created_at. Original expected_revision never changes.

| State | Result / meaning |
| --- | --- |
| PENDING | Durable admission only; result_code=null, completed_at=null. |
| RUNNING | Work/reconciliation in progress; result_code=null, completed_at=null. |
| SUCCEEDED | PROVISIONING_SUCCEEDED; authoritative_revision nonnull and advanced. |
| REJECTED | Explicit business refusal code, no applied provisioning effect. |
| FAILED | PROVISIONING_FAILED; provider has definitive evidence of rollback/no effect. |

Normal transitions: PENDING -> RUNNING -> terminal; admission-time business refusal may
produce REJECTED without RUNNING. Terminal outcomes and original command are immutable.
SUCCEEDED proves committed provisioning, not merely receipt of a request.
An already provisioned tour is a 409 PROVISIONING_ALREADY_COMPLETED refusal for a new intent;
it is not another successful execution. Same-ID successful replay remains SUCCEEDED.

## HTTP / error correspondence

New valid admission: 201 and a PENDING snapshot, after durable registration and before
request-driven execution. 201 means operation creation, NOT provisioning completion.
Worker progress can already have advanced when a later GET reads the resource.

Same-ID identical PUT replay: 200 for PENDING/RUNNING/SUCCEEDED.
Same-ID REJECTED/FAILED replay: matching 409/422 error plus the operation representation,
not a misleading 200 mutation success.
GET of any known operation: 200 with its explicit state, including REJECTED/FAILED.
This is successful resource retrieval, not a successful provisioning claim.

Pre-admission refusals may have no operation resource. Their body is {"error":{"code":"..."}}.
PUT errors may also include "operation": Operation or null when a matching terminal record exists.
Error objects contain only the machine code; never server exception text or arbitrary messages.
OPS supplies its own fixed French messages. Invalid/non-JSON responses are local INVALID_RESPONSE.

| Status | Codes |
| --- | --- |
| 400 | INVALID_REQUEST |
| 401 | UNAUTHENTICATED |
| 403 | FORBIDDEN |
| 404 | TOUR_NOT_FOUND / OPERATION_NOT_FOUND (resource-specific) |
| 409 | REVISION_CONFLICT, PROVISIONING_NOT_READY, PROVISIONING_ALREADY_COMPLETED, OPERATION_ID_CONFLICT, PROVISIONING_FAILED |
| 422 | UNKNOWN_TOUR_TYPE, PROVISIONING_REJECTED |
| 503 | BACKEND_UNAVAILABLE |

PROVISIONING_SUCCEEDED is an operation result, not an error code.
INVALID_RESPONSE is client-only and MUST NOT be sent as a provider error code.

## Ambiguous outcome and recovery

Timeout, lost response, invalid response, intermediary error or PUT 5xx:
SubmissionOutcome.outcomeUnknown=true, original command retained, operation=null.
This observation never creates a provider FAILED state.
There is no automatic retry, recursive submission or regenerated operationId.
Explicit recover(command) makes exactly one GET using the original operationId and
checks tour_id and expected_revision against the retained command.

A GET 404 after uncertain PUT may race first admission that has not committed yet.
It means not currently observable, not definite non-execution. Keep the identity and
remain uncertain. Auth failures or recovery transport failures likewise do not erase
a possibly committed operation. Later explicit polling may recover the real outcome.
An explicitly authorized retransmission can only reuse the same ID and original body;
a changed revision requires a separate, deliberately new intent after resolution,
not an automatic retry or an ID replacement to evade a conflict.

The contract's PUT semantics follow RFC 9110 sections 9.2.2 and 9.3.4: repeated identical
PUT requests have the same intended effect; creation uses 201 and an existing-resource
response can use 200. This profile additionally forbids automatic client retries and
requires a durable operation registry for recovery. HTTP method choice alone does
not establish crash-safe business idempotence.

References:
- https://www.rfc-editor.org/rfc/rfc9110.html#section-9.2.2
- https://www.rfc-editor.org/rfc/rfc9110.html#section-9.3.4

## Prepared OPS adapters

PreparedApiTourCatalog implements TourCatalog and defaults to disabled. Its explicit
constructor opt-in is exercised only with fake transports; no service binding activates it.
PreparedClassicTourBackend and PreparedOrganizedTripBackend implement their corresponding
3A1 interfaces but always report unavailable and return the existing refusal. Their
command() helpers accept a typed authoritative snapshot and an existing operationId;
they never serialize the Organized business payload or choose the remote branch.

3A1 ProvisioningResult intentionally represents refusals only. Do not collapse a PENDING,
RUNNING, SUCCEEDED or uncertain API operation into one of those refusal enums.
New operation DTOs remain separate. Future approved wiring needs an operation-aware
application/result presentation bridge and durable OPS intent retention; it must not
rewrite branch rules or controllers to perform remote SQL/WordPress work.

This lot qualifies formats, mapping and client behavior against scripted transports.
It does not qualify the future server, credentials, durable uniqueness, transactions
or real network behavior. No runtime endpoint or server route is added.
