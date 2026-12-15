# Audit Status

Checks that the server and the Drupal status report meet Drupal's
requirements.

## Why This Matters

Running Drupal on an unsupported PHP or database version, with a poorly tuned
PHP or MySQL configuration, or with failing status report items causes
security, performance and compatibility problems.

## What It Checks

- **System Information** (not scored): Drupal, PHP, database and web server
  versions.
- **PHP Version** (12% of the score): the PHP version against the support
  matrix of the installed Drupal minor version (`PHP_INCOMPATIBLE`,
  `PHP_UNKNOWN_DRUPAL`, `PHP_UPGRADE_AVAILABLE`). A supported version that is
  not the newest one scores 70.
- **PHP Configuration** (15%): OPcache (including memory, interned strings and
  key use: `PHP_OPCACHE_MEMORY_FULL`, `PHP_OPCACHE_KEYS_FULL`,
  `PHP_OPCACHE_WASTED`), realpath cache, memory and time limits, upload and
  post sizes, error display, `expose_php`, `allow_url_include`, session cookie
  flags, and required or recommended extensions (`gd`, `mbstring`, `curl`,
  `intl`, `apcu`, `sodium`). Codes are `PHP_CFG_<DIRECTIVE>` and
  `PHP_EXT_<NAME>`. Each directive has an impact that sets its penalty.
- **Database Version** (10%): MySQL, MariaDB, PostgreSQL or SQLite against the
  minimum for the installed Drupal major version (`DATABASE_INCOMPATIBLE`).
- **Database Configuration** (13%): MySQL and MariaDB server variables such as
  InnoDB buffer pool and redo log, `max_allowed_packet`, `max_connections`,
  `sql_mode`, character set and slow query log (`DB_CFG_<VARIABLE>`). Other
  databases are skipped and score 100. On MySQL 8.0.30 and later,
  `innodb_redo_log_capacity` is checked instead of `innodb_log_file_size`.
- **System Requirements** (30%): the items of the Drupal status report, read
  with `SystemManager::listRequirements()` (`REQ_<KEY>`). Each error costs 25
  points and each warning 10; the score is at least 0 with errors and 50 with
  only warnings.
- **Cron Status** (10%) and **Update Status** (10%): scored factors derived
  from the cron and update items of the status report (a cron error scores
  0, an update error 50).

From the command line (Drush, including Drush cron) the PHP configuration is
the CLI's, not the web server's. The findings are then informational, `PHP_CONFIG_MEASURED_IN_CLI` explains
why, and the PHP Configuration factor is left out of the score. Run the audit
from the web interface for real values.

## Configuration

This audit has no settings.
