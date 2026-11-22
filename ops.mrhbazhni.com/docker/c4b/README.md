# C4B local persistence QA

This runtime is local-only. It adds pdo_mysql to the pinned PHP 8.5 / Composer
baseline without changing Windows PHP, XAMPP, staging, or production.

```powershell
docker build --pull=false -t mrhbazhni-ops-c4b-php85:local -f docker/c4b/Dockerfile docker/c4b
```

Use official MySQL 8.4 LTS and MariaDB 11.4 LTS images, pinned to the verified
image digests for repeat runs. Use an internal Docker network, no published
ports, tmpfs database storage, and freshly generated synthetic credentials.
Remove only resources belonging to the current QA run when finished.

Qualified engine images (local matrix, not the unverified live server):

- MySQL 8.4.13: mysql@sha256:a81d043930e51745522bd5c430961cf8286f0a23f0a9a2a6e0108f7ea71b0902
- MariaDB 11.4.13: mariadb@sha256:d1891ede5a559f1086f55053bb8cc1569b0298338c4d72d71725a7f74f6ba620

Inject OPS_DATABASE_URL and OPS_MIGRATIONS_DATABASE_URL through the process
environment. Each QA URL must specify the actual SELECT VERSION() value using
serverVersion. Never persist credentials in an environment file. The migrations
credential belongs only to CLI/deployment processes, not the web process.

The default connection is runtime DML; migrations explicitly use the migrations
connection. Give ops_migrator the required DDL/DML rights only on the test schema.
After migration, give ops_runtime SELECT/INSERT/UPDATE/DELETE only on ops_users,
not on migration metadata. Neither account needs global administrative grants.

Run migration status, migrate, status, and up-to-date. Inspect actual DDL and
grants. Qualify down/up only on the disposable database, then qualify an engine
dump/restore into another disposable schema. This does not validate live cPanel
compatibility or make arbitrary MySQL DDL transactionally reversible.

The integration test is opt-in. Without OPS_DB_QA_ENABLED=1 it skips before
booting a database connection. Set OPS_DB_QA_HOST to the disposable container
name beginning with mrhbazhni-c4b-. It refuses a different database name or
runtime username. Supply both connection URLs only to the isolated QA process.

```text
php bin/phpunit --do-not-record-test-run-history --cache-directory /tmp/phpunit-cache --no-coverage
```

Run with the project mounted read-only and runtime caches/logs under container
tmpfs. Database tests cover service resolution, UTC sessions, transactional DML,
nested savepoints, rollback, unique canonical identifiers, and a denied CREATE
TABLE probe. An unexpected successful probe fails QA and requires migrator
cleanup of the disposable schema. All fixtures are synthetic and rollback-only.

The schema uses InnoDB, utf8mb4_bin, explicit indexes, UTC DATETIME(6), and a
positive security_version constraint supported by both tested engine families.
Canonicalization, identity services, authentication, MFA, permissions, audit,
idempotency, and the WordPress bridge are intentionally not implemented.
