# APP-VPS-OPS-3A6 - local facts push and atomic Organized receipts

## Frozen identity decision

ORGANIZED_CREATE_IDENTITY_MODEL=UNRESOLVED_CONTRACT_MISMATCH
ORGANIZED_REAL_EXECUTION=DISABLED
ORGANIZED_CREATE_ENABLED=NO
REAL_PROVISIONING_ENABLED=NO

The existing /v1 command addresses an EXISTING operational tour. Original
Organized CREATE V1 requires an UNMAPPED Woo product and generates a NEW tour.
These identities are not interchangeable. No existing-tour -> unmapped-product
mapping, inferred CREATE product, payload blueprint or changed validation is
introduced. The local receipt harness loads explicitly synthetic candidates by
operation_id, NOT from the existing tour's product mapping. That table is a test
fixture, not an application source or a proposed final business model.

Future creation needs a distinct contract, conceptually
CREATE_ORGANIZED_FROM_PRODUCT: authoritative product/candidate source identity
plus a generated result tour_id. Do not change /v1 or enable CREATE in this lot.

## Flow

```text
fresh WP-CLI collector (WP-side only, no hooks)
  -> coherent read-only WP snapshot + actual Woo methods
  -> durable pending export / monotonic per-tour source_sequence
  -> PUT /internal/v1/wp-tour-facts/{tourId}, scope wp-facts:write
  -> immutable facts + delivery + head in ONE provider transaction
  -> WpTourFactsRepository + LegacyOperationalTourRepository
  -> unchanged /v1 Tours contract

LOCAL HARNESS ONLY:
durable API intent -> RUNNING commit -> bounded worker
  -> authenticated HTTP test bridge, separate PHP/mysqli process
  -> operation lock -> durable RUNNING receipt claim
  -> original Organized preflight -> original product lock
  -> original transaction/mapping guards -> fresh revision check
  -> original writer -> original integrity checks
  -> SUCCEEDED receipt on EXACT SAME mysqli connection/transaction
  -> original COMMIT -> result lookup/reconciliation
```

No WordPress bootstrap/functions/classes are imported into Symfony application
code. The WP collector is in the local booking plugin and is never automatically
loaded by its bootstrap. The PHP bridge router and SQL-backed Woo/WordPress stubs
are test-only files, outside public/, mounted into a separate PHP 8.3 process.

## Facts contract v1

Immutable content (12 fields): schema_version=1, tour_id, product_id,
product_exists, wc_product_type, experience_type, currency, timezone, published,
purchasable, in_stock, catalog_price.

All fields are demonstrated by the 3A5 identity and original preflight/product
eligibility requirements. Labels, descriptions, content, SEO, media, customers,
cookies and sessions are not exported. Publication is a read eligibility fact;
the provider does not own or change editorial publication.

Delivery envelope adds source_revision, source_sequence and exported_at.
source_revision is wp1_ + SHA256 of sorted-key canonical JSON of the 12 content
fields; UTF-8/slashes are unescaped. Transport timestamps and sequence do not
create artificial content revisions. Content for a revision is immutable.
The sequence orders deliveries, not content revisions. A genuine return to
previous facts can activate the existing revision without duplicating content.

Unknown keys, missing fields, invalid types, bad hash, invalid IDs/currency/IANA
timezone/money/timestamp or inconsistent missing-product tombstone are rejected
before persistence. A tombstone carries false eligibility and null price; it
invalidates the combined source, never falling back to older facts.

## Durable exporter

Plugin includes/integration/class-wordpress-operational-facts-reader.php:
explicit fresh WP-CLI context only, no external object cache, six required WP
tables must be InnoDB. A consistent REPEATABLE READ / READ ONLY snapshot is used.
The collector calls Woo methods, not copied purchasability rules. It cross-checks
core Woo/cache values with the raw, prepared WP-side snapshot for product type,
status, price, stock, experience meta, store currency and IANA timezone. Ambiguous
meta/taxonomy or stale cache values fail closed; no cache is purged.

This is NOT an arbitrary SQL endpoint and these WP queries never run in Symfony.
Woo filters beyond the demonstrated core facts are not comprehensively audited.
The qualification uses SQL-backed WP/Woo ports, not a complete WordPress boot.
Actual WP-CLI deployment and site-specific filter compatibility remain gates.

Plugin includes/integration/class-wp-tour-facts-exporter.php:
reload existing tour/product mapping ONLY FOR FACT EXPORT. This is not CREATE
identity resolution. A per-tour DB lock serializes capture/sequence/publish.
wp_tour_facts_export_state persists the exact pending JSON before network I/O;
unknown response leaves it pending. Retry resends the same bytes. Only a matching
ack clears pending. An unchanged capture reuses the prior revision/sequence/time.
The single-row ledger is needed for durable retries and causal sequencing across
fresh CLI processes; it contains operational facts only, no credentials.

No transaction is held across WordPress and the provider, and no distributed
transaction/freshness-at-all-times guarantee is claimed. Pending facts may lag
new WP edits until acknowledged and the next capture runs. Source ledger/owner
restoration must preserve sequence; resetting it against a newer provider head
fails closed rather than silently overwriting that head.

The optional WP HTTP publisher is ENV-only and disabled by default:
MRHBA_WP_FACTS_EXPORT_ENABLED, MRHBA_WP_FACTS_API_URL,
MRHBA_WP_FACTS_API_TOKEN. It requires HTTPS, no URL credentials/query/fragment,
no redirects, certificate verification and a bounded timeout. No values are
configured in this lot, no hook/cron or real export is activated.

## Internal provider import and auth

PUT /internal/v1/wp-tour-facts/{tourId} is separate from the four OPS /v1 routes.
It requires the dedicated wp-facts:write scope, the existing Bearer hash format,
HTTPS and strict bounded JSON. OPS scopes/tours:provision do not grant this scope;
the new scope does not grant OPS read/write access. Credentials remain ENV-only.

WpTourFactsRepository imports under a per-tour DB lock and one DBAL transaction:
immutable content, immutable delivery and current head all commit or all roll
back. Same sequence + same canonical envelope is idempotent; different envelope
at the same sequence is 409. Known old retries return their accepted result but
do not move the head backward. Unknown stale sequence is 409. Producer identity
is pinned at the head; another service identity cannot replace it.

The content PK is (tour_id,source_revision): one facts row per content revision,
even for repeated delivery/reversion. The delivery PK is (tour_id,source_sequence)
and binds that sequence to an exact envelope hash. Separate heads reference a
delivery. These three roles avoid both duplicated content and rollback by stale
retry. source_revision alone is a content hash, not an ordering mechanism.

## Authoritative type and global revision

AuthoritativeTourTypeResolver is the sole provider mapping. Existing
LegacyOperationalTourRepository::classify delegates for compatibility.
Verified tour + blank experience meta -> CLASSIC; simple + organized_trip ->
ORGANIZED; otherwise UNKNOWN, never fallback Classic.

The combined repository takes an optional WpTourFactsRepository. With the new
test-only wp_facts mode there is NO fallback to the old marker-based 3A5 fixture
table. Missing/tombstoned/mismatched projection -> existing safe 503 profile.
It reads a complete immutable fact snapshot, reads the legacy operational
aggregate in its existing read-only transaction, then rechecks the fact sequence.
A concurrent head movement fails closed. Facts reads require autocommit to avoid
an old connection snapshot masking such a movement. This is not a distributed
transaction across source DBs. The resulting revision includes source_revision,
not exported/received timestamps or delivery sequence; editorial-only edits do
not change it. /v1 fields and intent/admission policy remain unchanged.

The previous 3A5 legacy_readonly test fixture mode remains compatible. Production
source/executor bindings are still disabled. Only the explicit test flag selects
the new combined projection source; there is no production provisioning wiring.

## Exact additive migrations (explicit invocation only)

API: migrations/Version20261122000200.php

* wp_tour_facts_projection: tour_id varchar20 + source_revision varchar68 PK;
  product_id varchar20, facts payload_fingerprint char64, payload_json TEXT,
  producer_id varchar80, first exported_at/received_at DATETIME(6).
* wp_tour_facts_deliveries: tour_id + source_sequence PK; source_revision FK to
  content, exact envelope fingerprint/JSON, exported/received DATETIME(6).
* wp_tour_facts_heads: tour_id PK, current source_sequence/revision, producer_id;
  FK to the current delivery. Sequence 1..2147483647, identifiers ASCII binary.

Legacy: migrations/class-migration-20261122-provisioning-integration.php

* organized_provisioning_receipts: operation_id CHAR36 ASCII binary PK;
  tour_id VARCHAR20, expected_revision VARCHAR128, command_fingerprint CHAR64,
  state RUNNING/SUCCEEDED/REJECTED/FAILED, result_code VARCHAR64, result_json TEXT,
  authoritative_revision VARCHAR128, created_at/completed_at DATETIME(6).
* wp_tour_facts_export_state: tour_id BIGINT PK, source_sequence, exact pending
  payload fingerprint/JSON, pending flag. One ledger row per existing export tour.

No existing business column, pricing table or index is changed. No FK conflates
the command tour identity with the generated CREATE result tour. Exact SQL is in
the two migration files and the delivered diff. Migrations are executed ONLY in
ephemeral synthetic QA, never against WordPress/staging/production data.

## Atomic receipt point and execution semantics

The original executor's provision(array) uses its original path with null receipt.
The new provision_with_receipt path requires the exact same mysqli connection,
owned per-operation DB lock and all affected tables (including receipt) InnoDB.
Original preflight, product lock, mapping checks, writer and integrity are reused.
The optional context rechecks the injected current revision immediately before
the writer. It records success only AFTER integrity and BEFORE original COMMIT.
No Symfony transaction wraps the legacy transaction.

The engine claim commits RUNNING before any business execution. The receipt PK
plus operation lock protects two callers. A terminal receipt is returned BEFORE
preflight/revision/payload reload. Same UUID with different tour/revision conflicts;
it cannot rebind the durable command. RUNNING can resume only after the previous
DB session's lock is gone. A process death before COMMIT rolls back business and
terminal receipt together; the original committed claim remains resumable.

If the success receipt write fails, business writes roll back. If COMMIT was
attempted and its outcome is uncertain, the new path returns UNAVAILABLE with
transaction_committed=null, never a guessed FAILED. A fresh lookup reconciles
durable SUCCEEDED. Only no-effect/rolled-back outcomes are settled REJECTED/FAILED.
No pricing, departure/pickup, lock or writer rule is copied into Symfony.

Bridge execution remains guarded by ALL of: explicit harness opt-in, APP_ENV=test,
QA_3A6_HARNESS=1 and actual DB name qa_3a6. It is not bootstrapped or exposed in WP.
The command is exactly operation_id/tour_id/expected_revision; no SQL/table/column,
free payload, price, pickup, arbitrary action or browser-controlled type is accepted.
The test candidate lookup by operation_id is not a production source model.

## Qualification and crash evidence

MariaDB QA is real; provider PHP8.5 and bridge PHP8.3/mysqli run as separate
processes/containers. WordPress/Woo read ports are SQL-backed synthetic fixtures;
original legacy preflight/executor/writer are called. Credentials are random ENV
values and provider auth stores only their hashes. HTTP tests use the existing
isolated HTTPS-front-controller simulation, not real TLS/DNS qualification.

Facts: Classic/Organized, repeat, editorial-only unchanged, operational change,
reversion, unknown/tombstone, bad credentials/scope/producer, invalid/incomplete
JSON, stale sequence, exact replay, head-write rollback and lost export ACK.

Receipts: same command result reuse, immutable conflict, original preflight
rejection, late revision mismatch, receipt-write failure/business rollback,
durable claim restart, disabled real path, SQL COMMIT acknowledgement lost,
two independent worker processes and two simultaneous direct bridge callers.

A: durable provider PENDING, worker restarts -> original command, one effect.
B: durable provider RUNNING before engine call -> lookup/claim/resume, one effect.
C: original business + receipt COMMIT, HTTP response lost -> API stays RUNNING,
   lookup returns SUCCEEDED, even if current source revision changed, no replay.
D: original preflight rejection receipt COMMIT, response lost -> REJECTED from
   receipt on retry, zero effects. SQL COMMIT ambiguity is tested separately.
E: concurrent worker/bridge calls -> one created tour/mapping and one receipt.

Original no-receipt executor oracle is rerun only because its file changed. No
historical OPS auth/MFA/RBAC or infrastructure matrix is reopened. Final counts,
hashes, exact diff and owned-resource cleanup are in the accompanying QA report.

## Next contract gate

Classic remains MISSING_LEGACY_RULES_DISABLED. Do not implement it here.
Next lot must define the explicit CREATE source identity versus generated result
identity. Real WP-CLI/site integration and controlled deployment are separate
gates. No declaration of real CREATE readiness follows from this harness PASS.
If 3A7 retains the mismatch, deployment readiness may refer ONLY to fail-closed
read/API components, with ORGANIZED_CREATE_ENABLED=NO and
REAL_PROVISIONING_ENABLED=NO. No commit, push, deployment or remote access here.
