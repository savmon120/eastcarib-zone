# Audit Watchdog

Analyzes the database log (watchdog) for PHP errors, log errors, 404 pages
and security signals, grouped by age.

## Why This Matters

The log shows what is going wrong on a live site: PHP errors nobody saw,
broken pages, probing and failed logins. A log full of critical entries
usually means a defect or an attack that is easy to miss otherwise.

## What It Checks

The log is split into three time buckets, each with its own score. The site
score is their weighted average.

- **Last 24 hours** (60% of the score), **Last week** (30%, the 7 days before
  the last 24 hours) and **Older entries** (10%).
- **Overview** (not scored): totals and per-bucket scores.

Each bucket is scored from five signals, weighted as follows:

- **PHP errors** (25): `php` entries of severity error (base score from the
  number of errors) and warning (a penalty). Listed as `WATCHDOG_PHP`.
- **Log errors** (20): error and warning entries of any other type except
  page not found, same scoring (`WATCHDOG_LOG`).
- **Not found** (15): `page not found` entries as a share of the bucket
  (50 from 20%, 70 from 10%, 85 above 100 entries) (`WATCHDOG_404`).
- **Security** (25): failed logins (messages containing "Login attempt
  failed" on the `user` and `security` channels) and SQL error messages in
  `php` and `database` entries, a sign of probing. Entries on the `security`
  channel are listed as `WATCHDOG_SECURITY` (notice). Above 10 events the
  score drops to 85, above 50 to 70, above 100 to 50.
- **Log health** (15): share of entries of severity error or worse
  (emergency to error). 5% lowers the score to 80, 10% to 60, 20% to 40.

The detail tables show at most 150 entries per signal.

## Configuration

- **Ignored log entries** (`audit_watchdog.settings:ignore_patterns`, default:
  empty): text fragments, one per line. Entries whose message or message
  variables contain one are left out of the counts, the score and the
  listings. Use it for known harmless entries, such as `Attempting to re-run
  cron while it is already running`. The SQL wildcards `%` and `_` are
  allowed.

The audit reads only the newest entries allowed by the dblog **Database log
messages to keep** setting (`dblog.settings:row_limit`), the same ones dblog's
cron keeps, so a log that grew past the limit does not slow the audit down.
With "All" every entry is read. See "Watchdog Row Limit" in the main README.

## Requirements

The core Database Logging (dblog) module.
