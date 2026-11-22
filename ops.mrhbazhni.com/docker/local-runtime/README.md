# OPS canonical local PHP runtime

Local development/QA only. This runtime uses the same pinned Composer/PHP 8.5
Alpine base as C4B and builds native pdo_mysql and intl with the official
docker-php-ext-install helper. ICU libraries and full locale data remain at
runtime; compiler dependencies are removed. Existing base extensions remain.

The historical docker/c4b artifacts and image are not replaced. No application
code is copied into this image. No web server, Node stack, Redis, PostgreSQL,
debugger, credentials, authentication, or identity policy is added.

## Build

Run from the OPS project root:

```powershell
docker build --pull=false -t mrhbazhni-ops-php85:local -f docker/local-runtime/Dockerfile docker/local-runtime
```

The parent image is digest-pinned. Alpine package repositories can receive
maintenance updates, so record the resulting image ID and actual PHP/ICU
versions for each qualification; do not claim byte-identical rebuilds across
repository changes. Reuse the qualified image ID for repeat QA runs.

## Read-only application QA

Use temporary container caches and a read-only project mount. No database
credentials or database server are needed for these foundation checks:

```powershell
$root = (Get-Location).Path
$qa = @(
    'run', '--rm', '--pull', 'never', '--read-only', '--network', 'none',
    '--tmpfs', '/tmp:rw,nosuid,nodev,size=256m',
    '--mount', "type=bind,source=$root,target=/app,readonly",
    '--workdir', '/app',
    '--env', 'APP_SECRET=local-qa-placeholder-not-production',
    '--env', 'APP_CACHE_DIR=/tmp/ops-qa/cache',
    '--env', 'APP_BUILD_DIR=/tmp/ops-qa/cache',
    '--env', 'APP_LOG_DIR=/tmp/ops-qa/log',
    '--env', 'APP_SHARE_DIR=/tmp/ops-qa/share',
    'mrhbazhni-ops-php85:local'
)
& docker @qa php bin/console --version
& docker @qa php bin/console about
& docker @qa composer --no-plugins --no-scripts check-platform-reqs
& docker @qa php bin/console lint:container
& docker @qa php bin/console lint:yaml config/
& docker @qa php bin/console lint:twig templates/
& docker @qa composer --no-plugins --no-scripts validate --strict --no-check-publish
```

Composer audit requires advisory-service network access. Run it separately with
the project read-only and COMPOSER_HOME/COMPOSER_CACHE_DIR under container /tmp;
do not install or update packages. Never pass production credentials to QA.

## Scope and parity

Qualification must verify native intl, Normalizer, IntlChar, an isolated NFC
smoke test, and the required PHP extension matrix. These checks do not define
email canonicalization or any authentication workflow.

No migrations, database creation, users, or persistent environment overrides are
part of this runtime phase. The sample APP_SECRET is a non-production process
placeholder only; do not persist it as an application secret.

PHP 8.5 and native intl parity cover the local prerequisite for C4C, not full
production parity. Target DB version, INI configuration, ICU/OS differences,
web SAPI, secrets, and deployment remain separate gates. No server access is
performed or authorized by this image.
