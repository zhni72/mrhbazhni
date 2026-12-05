# MRHBA-FINAL-02 — P1 Operational Continuity

Reference: MRHBA-ROADMAP-V4.1
Date: 2026-12-05

## Established evidence

- Booking REST and checkout access validated.
- WooCommerce order integration validated locally.
- SMTP CLI and PHP-FPM validated.
- Webmail and Gmail delivery confirmed.
- Historical cPanel mail hosting preserved.
- WordPress selective outbound HTTP policy active.
- Automatic code updates disabled.
- WordPress systemd cron recurrence validated.
- Booking lock cleanup validated.
- Divi and persistent media storage preserved.
- Site icon configured.
- WP-CLI pinned to version 3.0.1, SHA-512 verified.
- Selective Action Scheduler technical runner configured.

## Operational configuration

- DISABLE_WP_CRON=true.
- WP_HTTP_BLOCK_EXTERNAL=true.
- WP_ACCESSIBLE_HOSTS=api.wordpress.org.
- WordPress native cron runs via the existing systemd timer.
- Action Scheduler asynchronous dispatch remains disabled.
- Selected technical actions use the native WP-CLI runner.
- Production code updates remain administrator-controlled.
- PHP-FPM hardening and SELinux remain unchanged.

## Deferred functions and limitations

- Production payment gateways remain disabled.
- Commercial activation remains HOLD.
- Customer reminder execution remains deferred.
- Global Action Scheduler processing remains restricted.
- Non-selected actions require an authorized recovery policy.
- Historical fetch_patterns failures remain traceable.
- Action Scheduler notice formatting awaits compatible vendor fix.
- Historical HTTP 409 root cause remains undetermined.
- No new paid checkout qualification performed.

## Security

No credentials, private WordPress configuration,
database exports or customer data belong in GitHub.

Production deployment remains manual.

## Final administrative policy

- Dashboard application-file modifications disabled
  using the native WordPress file_mod_allowed filter.
- No FTP credentials required for the production
  maintenance workflow.
- Production releases remain administrator-controlled.
- Action Scheduler past-due notice formatting uses a
  temporary targeted compatibility filter.
- Actual warning counts and destination links preserved.
- Remove the compatibility filter after qualification
  of a compatible vendor fix.
- Existing selective Action Scheduler runner preserved.
- Historical failed actions and deferred commercial
  actions remain traceable.
- Payment gateways remain disabled.

