# APP-VPS-OPS-3A5: local operational source and execution boundary

## Qualification boundary

The provider now has a real DBAL read repository, qualified against synthetic
MariaDB data. This is NOT a deployed connection, a WordPress exporter, or a
working production provisioning bridge. Production DI remains disabled.
OPS and both legacy plugins remain byte-for-byte unchanged in this lot.

All legacy references below are relative to the local WordPress root
`C:/Users/Belyazid/Desktop/image/Mrhbazhni/mrhbazhni-staging`.
The provider root is its sibling `api.mrhbazhni.com`.

## Source authority map

| Field | Authority / local evidence | Provider treatment |
|---|---|---|
| tour_id | operational `tours.tour_id`; root `city-tours-booking/app/models/Tour.php:17` | V1 id as string |
| product_id | `tours.wc_product_id`; plugin `includes/class-organized-trip-repository.php:51` | reject ambiguous global mappings, including inactive duplicates |
| type | WP `_mzh_experience_type`; `wp-content/plugins/mrhbazhni-tours/includes/class-mzh-organized-trip-admin.php:11`, `:117`, `:479`; positive City custom WC type at booking plugin `includes/class-wc-product-tour.php:23`, `city-tours-booking.php:374` | ONE classifier; verified simple+organized_trip -> ORGANIZED; verified tour+blank -> CLASSIC; all others UNKNOWN, never default CLASSIC |
| operational_status | `tours.status` | no editorial publication writes |
| duration | `tours.duration_minutes`; provisioning writer `:87` | existing value, no new duration derivation |
| min/max capacity | `tours.min_capacity/max_capacity`; writer `:87` | representation only, no departure-capacity rule copied |
| price | tours base prices; root Tour `:24`; pricing resolver `:91`, `:99`, `:134` | base prices only; no seasonal/discount calculation copied |
| currency | Woo store currency; original executor `:187` | explicit verified operational fact, no EUR default |
| timezone | WordPress configuration; Organized domain `:196` | explicit verified operational fact, no guessed timezone |
| slots | `time_slots`; Organized repository `:157` | raw operational representation; no weekday selection copied |
| departures | `tour_departures`; repository `:82`, `:97`, `:112` | raw representation; no cutoff/bookability logic copied |
| pickups | `tour_pickup_points`; repository `:127`, `:142` | raw representation; no pickup selection copied |
| provisioning_state | no proven existing durable readiness authority | BACKEND_UNAVAILABLE; never infer READY from the mere existence of rows |
| revision | no reliable complete aggregate version established in available code | deterministic op1_ SHA-256 of explicit operational snapshot |

The authoritative data is split: operational DB plus WordPress operational
eligibility/type/currency/timezone facts. A direct SQL join to WordPress is NOT
introduced. CMS remains owner of content, SEO, media and publication. The
operational label is `tours.name`, not the WordPress editorial product title.
Publication eligibility affects provisioning and is a fact, not ownership of
editorial publication.

## Explicit source queries / columns

`src/Infrastructure/LegacyOperationalTourRepository.php` selects only:

* tours: tour_id, wc_product_id, name, ville, duration_minutes, min_capacity,
  max_capacity, base_price_adult, base_price_child, status.
* time_slots: slot_id, start_time, end_time, week_days, status, filtered by tour_id.
* tour_departures: departure_id, departure_date, reference_start_time,
  capacity_total, minimum_to_operate, booking_cutoff_datetime, status.
* tour_pickup_points: pickup_id, city, meeting_point, address, pickup_time,
  arrival_before_minutes, note, sort_order, status.
* tour_seasonal_pricing: season_name, season_type, start_date, end_date,
  adult_price, child_price, multiplier, status.
* pricing_rules: rule_id, rule_type, min_people, max_people, adjustment_type,
  adjustment_value, start_date, end_date.
* proposed `legacy_product_operational_facts`: wc_product_id, product_type,
  experience_type, currency, timezone, published, purchasable, in_stock,
  catalog_price, provenance.

The last table is a NEW NARROW PROJECTION CONTRACT, not a table found in the
legacy source. Its producer/exporter is deferred, not silently simulated in
application runtime. Missing/unverified facts fail closed. A future producer
must authenticate provenance, deliver coherent current facts, handle deletion,
and define freshness/reconciliation before real use; a string marker alone is
not a production trust mechanism. Read source credentials must have SELECT only.

No core legacy DDL was found in the available targeted models/migrations.
The QA column types are derived from their prepared SELECT/INSERT statements;
they are NOT claimed to be the exact remote production schema. The QA-only
seasonal surrogate `qa_row_id` deliberately makes no assertion about a legacy
seasonal primary-key name. Actual schema compatibility is a later prerequisite.

## Revision and catalog semantics

Reads use a dedicated connection, REPEATABLE READ and a READ ONLY transaction.
Values and row collections are canonicalized, keyed objects sorted, collection
order canonicalized, duplicate multiplicity preserved. Generic updated_at and
projection observed_at are excluded, as are editorial fields, SEO and media.
Changing base/seasonal/rule prices, status, type, mapping, duration, capacities,
slots, departure cutoff, pickup address/note or operational eligibility changes
the revision. V1 retains its exact field set; hidden operational fields still
participate in the fingerprint.

Pages use bounded keyset cursors `after_<tour_id>` and 1..100 rows. Detail absence
is null -> 404. Invalid/UNKNOWN/ambiguous/missing source data -> BACKEND_UNAVAILABLE
503, rather than leaking an UNKNOWN DTO rejected by the frozen 3A2 consumer.
Timezone identifiers follow the existing OPS IANA whitelist; a PHP-valid numeric
offset alone is rejected instead of emitting a DTO the frozen consumer rejects.
No partial successful page silently skips an invalid tour. Each relation is
bounded at 1000 rows; overflow fails closed instead of hashing truncated data.
Cursor traversal is not a cross-request catalog snapshot.

In test environment only, set API_LOCAL_OPERATIONAL_SOURCE=legacy_readonly and
API_LEGACY_READONLY_URL to a dedicated read-only source. This replaces the 3A4
fixture source for the SAME GET routes, without changing transport/scopes/wire.
Without the flag the previous test behavior remains; production stays disabled.

## Real executor boundaries (not yet connected)

Classic: MISSING_LEGACY_RULES / DISABLED. The available booking plugin demo
creation helpers at city-tours-booking.php:1504 and :1516 are disabled by default,
create fixed demo Woo products, and are not an authoritative Classic operational
provisioning engine. No Classic rules were invented or copied.

Organized: original `includes/class-organized-trip-provisioning-executor.php:43`
is the oracle, taking a full CREATE payload. It calls preflight, product advisory
GET_LOCK (:304), critical product revalidation (:176), begin_transaction (:77),
writer, integrity (:206), commit (:115), release (:314). It requires WordPress/Woo
product functions. It accepts no operationId or expectedRevision and owns COMMIT.

There is also a target-model gap: frozen API commands identify an EXISTING tour;
the original CREATE V1 executor creates a NEW tour for an UNMAPPED product and
rejects any existing mapping. No implicit existing-tour -> create-blueprint
mapping is invented. This must be resolved explicitly in the next design lot.

Future narrow bridge accepts ONLY operationId/tourId/expectedRevision, reloads
authoritative engine inputs, and invokes the existing executor, never SQL or
arbitrary WP calls from Symfony. No public bridge endpoint exists in 3A5.
If HTTP is later chosen: service authentication, no browser cookie/nonce,
bounded timeout, masked errors, narrow command/status methods only.

## Durable execution and recovery contract

`ProvisioningEngine` exposes lookup(command) and execute(command, branch).
Original UUID, tourId and expectedRevision reach this boundary unchanged.
Durable receipts must bind the immutable command fingerprint AND branch.
Required outcomes: NOT_EXECUTED, RUNNING (with stored branch), SUCCEEDED with
authoritative revision, REJECTED, proven rollback FAILED, or UNAVAILABLE.

The existing API registry is already a durable intent/queue. No extra outbox or
job table is necessary here. The optional recoverable worker uses a bounded
candidate scan and per-operation DB session lock. API PENDING -> RUNNING commits
before engine execution; no API transaction encloses a business transaction.
Known terminal engine receipts are consulted BEFORE current revision checks.
A RUNNING receipt resumes its stored branch, never a newly classified source.
New execution compares expectedRevision first; the engine must compare again
under its own aggregate fence to prevent the check/execute race.

| Crash window | Recovery |
|---|---|
| A: intent committed before RUNNING | bounded worker claims existing original operation |
| B: RUNNING before engine admission | lookup NOT_EXECUTED, validate source, execute original command |
| engine RUNNING admission before effect | resume same durable receipt/branch under engine lock |
| C: business effect committed, response lost | lookup terminal receipt; settle API, NO second effect, even when source revision advanced |
| D: rejection committed, response lost | lookup durable rejection; settle REJECTED without reexecution |
| ambiguous transport/commit/exception | leave API RUNNING; no guessed failure or success |

A disabled engine's lookup is UNAVAILABLE, not evidence of an absent receipt.
Disabling a bridge therefore cannot falsely settle an old RUNNING intent FAILED.
This does not change the frozen default 3A3 disabled worker behavior.

Exactly-once is NOT asserted for HTTP or for the current legacy executor. The
test bridge demonstrates logical single-effect semantics via a UNIQUE operation
receipt, engine operation lock, aggregate fence, and an atomic business-effect +
terminal-receipt commit. Its toy capacity-counter effect is NOT provisioning.

For the REAL engine, adding a receipt after the original executor returns would
leave crash C unsafe. Minimum future approved work: durable engine receipt and
immutable request binding, plus an isolated integration point that persists the
terminal receipt in the executor's OWN business transaction BEFORE COMMIT; expose
its durable result lookup. Keep preflight, original lock, writer, integrity and
transaction ownership unchanged. Do not wrap the current executor in an outer
transaction or claim its CREATE duplicate rejection proves operation idempotence.

No engine-side receipt migration is applied here. Durable receipt/effect DDL is
QA-only. Production source projection/receipt deployment needs separate approval.
The recoverable worker is a foundation, not a production daemon: actual bridge
timeouts, stale-RUNNING reconciliation/fairness beyond a 100-candidate scan and
operational monitoring remain deployment gates. Default production drain is the
previous disabled worker; only its injected interface was generalized.

## Local qualification

OperationalQualificationTest uses real MariaDB, synthetic fixtures and a
SELECT-only reader, the existing V1 OPS response mapper, same API routes,
revision mutations, malformed/UNKNOWN data, missing source, durable engine
receipts, A-D response-loss windows, engine admission restart, and two separate
PHP processes for both provider-worker and direct-engine races.

SyntheticDurableEngine is under tests only, never production DI. For its toy
effect the new revision is computed using the exact source fingerprint over
the engine transaction's own writes. It does not recalculate pricing, pickups,
weekday rules or legacy provisioning validations.

The isolated legacy oracle invokes the ORIGINAL preflight/executor/writer on
PHP 8.3 with mysqli (existing local image), using test-only Woo fact stubs.
It loads only those three original files, NOT WordPress. Observations assert
preflight invocation, original lock and active transaction around writer,
successful commit, repeated CREATE rejection, invalid-clock rejection, original
lock contention, and rollback after an injected pickup write failure. This is
an oracle harness, not a deployable legacy bridge or real Woo integration proof.

No OPS/auth/MFA/RBAC matrix is reopened. No remote data or requests, no customer
fixtures, no credentials or dump copied, no dependency updates, no deployment.

## Next lot / decision

Safe to continue local design: YES. Provider ready for real provisioning or
production deployment: NO. First resolve the existing-tour/CREATE target model,
approve coherent operational facts projection/export, then specify the atomic
engine receipt integration. Classic remains disabled until authoritative rules
exist. Keep the two branches and their transactions separate.
