# Tours / provisioning OPS 3A1

## Ownership and read baseline

WordPress retains editorial titles/content, SEO, media and public publication.
TourOperationalData is an OPS operational snapshot, not an editorial record.
Its label is an operational reference label, never an instruction to change WordPress.

No safe operational source or authenticated provisioning API is connected.
TourCatalog is therefore bound to EmptyTourCatalog: zero invented tours, isAvailable=false,
find returns null. The real listing is an explicit empty state; real detail URLs return 404
until a controlled read adapter provides data. Detail rendering is qualified with memory
fixtures confined to tests. No seed, import, DB table or migration is introduced.

Tour type must be supplied explicitly by a future trusted read adapter. The legacy
_mzh_experience_type marker is only a known classification source, not provisioning proof.
Unknown classification does not become Classic. Neither an active operational status nor
a product mapping synthesizes READY. Source provisioning state defaults to UNKNOWN.
A separate calculated availability shows BACKEND_UNAVAILABLE for known types today.

## Distinct branches and contracts

ToursApplicationService -> TourProvisioningFacade ->
ClassicTourProvisioningService OR OrganizedTripProvisioningService ->
their distinct backend interfaces, each bound to a disabled implementation.

The Organized service is an OPS boundary only. It does not include, copy or run the
WordPress executor, its payload, validation, advisory locks or transactions.
The Classic branch does not invent Classic provisioning rules.
There is no shared transaction, SQL, HTTP client, endpoint, token or enable flag.
The future api.mrhbazhni.com boundary remains a design target, not a callable endpoint.

Current outcomes are closed, typed refusals only:
PROVISIONING_BACKEND_UNAVAILABLE (503), UNKNOWN_TOUR_TYPE (409),
PROVISIONING_NOT_READY (409). A later approved API lot must establish the actual
command/response and committed/ambiguous-outcome contracts before adding success.
The present code cannot claim a successful provisioning.

## Access and mutations

GET /tours; GET /tours/{tourId}; POST /tours/{tourId}/provision.
IDs are canonical positive decimal identifiers. GET never provisions.

The one additional access_control entry uses the existing TOURS_VIEW and
ORGANIZED_TRIPS_VIEW attributes, not a new permission or a password-only role.
Symfony's firewall passes a Request subject, whereas the frozen OPS voter deliberately
accepts only null subjects. ToursRouteVoter adapts only these two attributes on the three
Tours routes by delegating a null-subject decision to the existing decision manager.
The nested decision does not match this adapter, so there is no recursion.
The existing OPS voter retains authenticated identity, valid primary session, normal
MFA, no restricted recovery/replacement, current role/version and closed-role checks.
No existing voter, authenticator, firewall, session or role definition is modified.

The application service checks permissions again before catalog/provisioner access.
Classic requires TOURS_VIEW / TOURS_MANAGE; Organized requires their ORGANIZED_TRIPS
equivalents. Unknown records require both view permissions to be seen and cannot be
managed. Listing filters each snapshot before computing its view.
Mutation also requires a per-tour CSRF token. The button exists only when permission,
explicit READY and backend availability all permit it; currently no real button is enabled.
A direct authorized POST receives the controlled unavailable response, not a fake success.

Templates escape data. Responses reuse the existing secured Twig response helper
(private/no-store, CSP, no-referrer, nosniff, frame denial). Technical exceptions from
catalogs/adapters are not returned to the browser. No security audit taxonomy or writer
is changed. A disabled backend refusal performs no durable mutation or remote command;
this baseline adds neither durable audit events nor a parallel audit mechanism.

## Qualification scope

Only new Tours unit/functional tests are run. Functional tests use the actual firewall,
OPS permission voter, MFA/session services and route adapter with a synthetic authenticated
session. Identity and role storage are memory doubles, with SQL writes forbidden.
No actual DB, WordPress, WooCommerce, remote API or production access is required.
Historical authentication/MFA/recovery/RBAC and database-engine matrices are not rerun.

## Remaining boundary

A later lot must validate a read/provisioning API, its authentication, authoritative type,
state and catalog sourcing, operation identity, idempotence and ambiguous commit behavior.
Only then replace the disabled adapters, without moving branch rules into the facade.
Reservations, guides, teams and staff are outside this lot.
