# Audit Updates

Checks pending security and regular updates of modules and themes, and the
health of the Drupal Update module.

## Why This Matters

Security updates fix known vulnerabilities, and running outdated modules puts
the site at risk. This audit carries the largest weight of the update-related
checks: pending security updates are 60% of its score.

## What It Checks

- **Security Updates** (60% of the score): projects with a pending security
  release (`SECURITY_UPDATE`). Each one costs 25 points. If update
  information cannot be retrieved (`UPDATE_CHECK_FAILED`) the factor scores 0
  instead of passing.
- **Regular Updates** (25%): available non-security releases
  (`UPDATE_AVAILABLE`). Each one costs 5 points, down to a minimum of 50.
- **Update System Health** (15%): silent failures of the Update module, where
  the fetch queue and key-value stores are out of sync (see
  [issue #2920285](https://www.drupal.org/project/drupal/issues/2920285)):
  orphaned fetch tasks (`ORPHANED_FETCH_TASKS`, error), projects without
  release data (`NO_RELEASE_DATA`), update data never checked
  (`NEVER_CHECKED`) or older than one week (`STALE_DATA`).
- **Next Version Compatibility** (not scored): contributed and custom
  extensions that are not compatible with the next major Drupal version.

## Configuration

- **Ignore regular updates in scoring** (`audit_updates.settings:
  ignore_regular_updates`, default: off): regular updates are still listed,
  as notices, but the Regular Updates factor is removed and its weight moves
  to Security Updates.

## Requirements

The core Update module (enabled automatically as a dependency). Update data
comes from drupal.org, so cron must be able to reach it.
