# APP-VPS-OPS-3A4 - Local HTTP adapters

## Activation boundary

Production OPS aliases remain exactly:
- TourCatalog -> EmptyTourCatalog
- ClassicTourProvisioningBackend -> DisabledClassicTourBackend
- OrganizedTripProvisioningBackend -> DisabledOrganizedTripBackend

New integration classes use Exclude. config/services_tours_http.yaml is imported
only by when@test. In prod it is not loaded, regardless of environment values.
The HTTP configuration also rejects every environment except test.

Explicit test environment:
- MRHBA_API_ENABLED=1 (missing/other value disables);
- MRHBA_API_BASE_URI: explicit local origin, no default;
- MRHBA_API_TOKEN: injected exclusively from external environment;
- MRHBA_API_TIMEOUT: optional seconds, default3, range0.1..10;
- MRHBA_API_INTENT_DIR: existing canonical absolute writable private directory,
  outside public/, with0700 permissions, required for provisioning.

Missing/invalid base URI or credential disables all network IO.
Missing intent storage disables provisioning, not read-only catalogue access.
Only localhost,127.0.0.1, explicit local QA container names and .test origins are
accepted. Userinfo, non-root path, query, fragment, whitespace and public domain
origins are refused. HTTPS verification remains enabled. HTTP is permitted only
inside this explicit test-local boundary.

No code or committed YAML contains a credential or production URL default.
No production activation is performed or made implicit. Future production
activation requires a separately approved binding/origin/security/storage lot,
not merely setting the environment variables on the current prod application.

## Frozen contract and application result bridge

The3A2 DTOs, strict mapper, API client, four resources and errors are reused
unchanged. Symfony HttpClient was already installed; no dependency was added.
The dedicated component client has no logger/profiler/retry wrapper and follows
zero redirects. It sends Authorization Bearer from ENV, limits response size
to4MiB and request time to the configured bound. Raw HTTP/JSON/transport
exceptions are replaced by fixed ToursApiException reasons without causes.
No body, URI, hostname, DSN or credential is forwarded to the UI.

The frozen3A1 ProvisioningResult enum contains exactly three refusals and its
interfaces return that enum. It cannot represent a truthful async admission or
unknown outcome. Its cases and interface signatures remain unchanged.
ProvisioningObservation is a new typed APPLICATION observation, not an HTTP
exception and not a claim of business success. Only that type is propagated by
the facade and rendered by the existing controller:
- recorded ->202, safe message and stable reference;
- refused ->409, safe explicit failure/refusal observation;
- unknown/unavailable ->503, safe recovery/unavailability observation.
All other backend exceptions keep the existing fail-closed behavior.
No protocol, network client or credential is introduced into the facade/services.
Existing access checks, CSRF, auth, MFA, recovery, RBAC and route rules are unchanged.
No new permission is created.

## Shared protocol, authoritative selection

Classic/Organized adapters implement the existing interfaces and share one
HttpProvisioningGateway. The catalogue uses the prepared strict3A2 mapper.
Type comes only from the authoritative API snapshot, never browser data.
The gateway re-reads that snapshot and uses its revision for a new intent.
Payload exactly tour_id and expected_revision; no type, prices or mapping.
UNKNOWN/malformed data is rejected without Classic fallback.
Catalogue failure yields an unavailable-source view; detail errors stay controlled.

## Intent journal and recovery

A stable numeric OpsUser identity scopes each journal to actor/tour, without
changing any identity/authentication implementation.
A private file keyed by actor/tour hash stores only version, target-origin hash,
actor hash, operation UUID, tour ID and original revision. No token, header,
email, pricing payload or body/debug log is stored.

First intent:
1. generate canonical UUIDv4 via the frozen3A2 helper;
2. hold an exclusive bounded file lock;
3. write immutable command and fsync file AND parent directory BEFORE network IO;
4. submit exactly one PUT;
5. if its result may be unknown, perform exactly one GET of the same UUID.

Later calls/process reconnect:
- load the existing original command;
- GET that UUID only, never PUT again automatically;
- GET404 remains an unknown observation;
- preserve identity even if current revision changes;
- corrupt/empty/foreign-origin records fail closed, never regenerate identity.

The current local lot deliberately retains one initial intent per actor/tour
and provides NO automatic reset/new-intent button, even after a terminal result.
A genuinely new intent for that same actor/tour requires a separately approved
explicit lifecycle/archival policy. Do not delete journal files to retry an
uncertain operation. Credential rotation does not change the journal key.
Loss of storage fails closed; it is not grounds for a new UUID.

The lock covers at most bounded HTTP observations, never a SQL transaction.
This is a single-instance filesystem journal qualification, not a distributed
multi-node intent-store or deployment qualification.

## HTTP errors

401 remains backend authentication unavailable.
403 remains backend authorization refused.
404 detail is unavailable tour;404 recovery remains uncertain.
409 is a typed business conflict;503/backend errors are controlled.
Malformed JSON or non-JSON responses cannot claim success.
No automatic GET retries or polling loop is added. Explicit repeated reads
are bounded single requests. Direct same-ID PUT replays in tests are deliberate
provider contract checks, not the runtime gateway retry policy.

## Local E2E harness

The API prod source and both executors remain disabled.
Only when@test can register the fixture source; it defaults back to Disabled
unless API_E2E_TOUR_SOURCE=fixtures is explicit.
The source has one Classic, one Organized and one intentionally invalid detail.
No runtime production seed, ORM, WordPress or WooCommerce is involved.

tests/E2E/router.php is a PRIVATE test-only front controller.
It refuses execution unless APP_ENV=test and API_E2E_LOCAL_HTTP=1.
For an isolated HTTP-only link it marks the SERVER request as the trusted HTTPS
front controller would, while keeping real Bearer/scopes validation intact.
This is not a TLS test, trusted-proxy deployment or modification of the frozen
API authentication/TLS rules. Do not deploy this router in public/.

The real local fault proxy receives the entire committed provider response,
then truncates PUT response bytes. GET is transparently forwarded.
OPS must recover the same operation through real HTTP. No HTTP mock is used
for final E2E qualification. Unit transport tests may use MockHttpClient.

Ephemeral high-entropy QA credentials are generated outside project code,
injected through environment and checked against provider hash configuration.
Request logs contain only server label, method, path and response status.
No Authorization/body logging. All controlled test/server logs are scanned
for ephemeral credentials before qualification.

The local harness uses a labelled internal Docker network without published
ports, MariaDB QA, provider processes, fault proxy and separate OPS processes.
Only owned labelled containers/volume/network may be cleaned up.
No public DNS/application call, remote DB, migration change, deployment,
dependency install/update, commit or push.
