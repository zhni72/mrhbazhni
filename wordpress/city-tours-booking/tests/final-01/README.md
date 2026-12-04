# FINAL-01 isolated qualification

Run `./run.ps1` from PowerShell with Docker Desktop and the local Node runtime.
No dependency is downloaded. Required cached images: `wordpress:php8.3-apache`
and `mariadb:11.4`. The OPS PHP 8.5 image is suitable for lint but has no mysqli.

The runner reads only core files and WooCommerce from the existing local staging
tree. It never imports its wp-config.php, uploads, original database configuration
or application data. Core and plugins are copied to an owned disposable volume.
Synthetic settings, credentials and salt values are gated by FINAL01_QA=1 and a
unique QA database hostname. These values must never be used outside this fixture.

Resources have unique `final01-*` names and an ownership label. The network is
internal. Tests use real HTTP over container loopback via a restricted PHP cURL
probe because Docker's published loopback port is unavailable on this Windows
host. MariaDB data is tmpfs. Cleanup verifies the ownership label before removing
containers, volume or network. No existing Docker resource is deleted.

The schema is a synthetic executable fixture of the constraints confirmed in the
mission, not an exact production DDL export. Additional empty guide tables are
read-model dependencies of the unchanged email sender. No fixture schema is a
production migration. `pre_wp_mail` short-circuits transport; no mail leaves QA.

The current flow is exercised through WordPress REST, WC AJAX, the actual WC cart,
WC checkout order construction and Store API. No gateway is enabled. The paid
Store API checkout test must fail rather than manufacture a successful payment.
No real payment or external mail delivery is claimed. Notifications/templates
remain unchanged; their historical positive payment qualification is retained,
not rerun by manufacturing a paid order.

Coverage: server pricing, mandatory base-price columns, invalid inputs, session/
token/product forgery, simultaneous last-place clients, simultaneous same-key
requests, SQL rollback, hold expiry/reacquisition, cart removal, TTL preservation,
exclusive order ownership, status replay, cancellation and Organized exclusion.
The focused JS suite covers duplicate submissions, initialization, transport,
JSON failures and configured URLs. Historical REST02 memory fixtures are retained
as historical proofs; this runner is the qualification for the changed flow.

Latest qualification: WordPress 7.1, WooCommerce 11.0.1, PHP 8.3.35, MariaDB 11.4.
38 integration + 15 domain + 13 JS + 4 cart error-boundary assertions passed. PHP syntax also checked
with the cached PHP 8.5 runtime. This is not production qualification.
