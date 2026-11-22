# Mrhbazhni Tours API

Private, autonomous Symfony 7.4 / PHP >=8.5 provider. Doctrine DBAL only.
No ORM, WordPress, WooCommerce, OPS runtime dependency, Node or HTML UI.
The public document root is public/. No deployment is performed by this lot.

## Scope

Exactly four V1 HTTP operations are registered. Runtime Tours source and both
provisioning executors are disabled. There is no business execution method in
the executor interfaces in this phase, and the worker has no success path.
OPS bindings and the frozen 3A1/3A2 applications remain unchanged.

Read [the provider profile](docs/provider-profile.md) and the byte-identical
[frozen V1 contract](contracts/tours-provisioning-v1.md).
The frozen OpenAPI snapshot is contracts/tours-provisioning-v1.openapi.json.

## Configuration (no real credential supplied)

- APP_SECRET: external, nonempty application secret.
- API_DATABASE_URL: dedicated provider database DSN; never a WordPress/OPS DB.
- API_SERVICE_CREDENTIALS: JSON list containing service_id, token_sha256, scopes.
  Only SHA-256 digests of high-entropy service credentials are accepted.
  Raw bearer credentials must never be persisted or passed in URLs.
- APP_ENV=prod and APP_DEBUG=0 outside local QA.

Empty/invalid credential configuration denies authentication. No browser
session is configured. HTTPS is mandatory; do not trust arbitrary proxy
headers. Any future reverse-proxy configuration requires a separate approved
deployment qualification; X-Forwarded-Proto is not trusted by default.

Install from composer.lock using PHP >=8.5 and ext-pdo_mysql in an approved
environment. This local build reused existing installed dependency packages
without network access; no application files from OPS were copied.

## Local migration and controlled drain

After independently validating the dedicated provider DSN:
- php vendor/doctrine/migrations/bin/doctrine-migrations migrate --no-interaction
- php bin/console api:provisioning:drain --limit=1

Neither command is run against a remote database in this phase.
The migration only adds provisioning_operations (plus Doctrine's own version
metadata if executed via the migration runner). It is non-transactional DDL on
MariaDB/MySQL and irreversible by design: IDs must not become reusable.

PUT only admits a durable PENDING intent and returns201.
The explicit CLI drain claims PENDING -> RUNNING in one short transaction;
it settles the known disabled backend as FAILED/PROVISIONING_FAILED in a
second short transaction, with definitive no-effect evidence. No scheduling,
HTTP execution endpoint or implicit processing during GET is added.

## Targeted tests

PHPUnit tests require an explicitly owned ephemeral qa_3a3 database on either
api-3a3-mariadb or api-3a3-mysql; other host/database combinations are rejected.
Tests create/drop QA-only triggers and remove QA operation rows.
Race tests use two separate PHP processes and real independent SQL connections,
a shared start barrier and a short insert-delay trigger.
HTTP is exercised in-process through Symfony Kernel; no HTTP server/network
request is used.

Frozen-contract compatibility tests additionally mount the existing OPS tree
read-only and set API_OPS_CONTRACT_ROOT. This is a test-only reference, not a
runtime or deployment dependency.

No provider executor may be activated without a separately qualified
authoritative Tours source, per-tour fencing and branch-local atomic
business-effect/result integration.
