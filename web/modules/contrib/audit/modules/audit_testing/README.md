# Audit Testing

Analyzes the test structure of custom modules and themes. Tests are not
executed.

## Why This Matters

Custom code without automated tests is hard to change safely. This analyzer
shows which custom modules have tests and of what kind, so gaps are visible
without running a test suite during the audit. Run the tests themselves in
CI/CD. Kernel tests are the usual choice for code that uses entities, services
or configuration; Unit tests suit pure logic.

This is a development-oriented analyzer: enable it on development or CI
environments only.

## What It Checks

- **Test Coverage** (scored, 100%): every custom module without at least one
  test class (a `*Test.php` file under `tests/src/Unit`, `Kernel`,
  `Functional` or `FunctionalJavascript`) raises a `MODULE_NO_TESTS` warning.
  Any test type counts. The score is 100 minus 5 per module without tests
  (maximum penalty 40). It is 0 when no custom module is found.
- **Test Structure** (informational, not scored): per module, the number of
  source files and of test files by type (Unit, Kernel, Functional,
  FunctionalJavascript), counted as PHP files under `tests/src/<Type>`.

Modules are discovered in the directories listed in the main Audit setting
`scan_directories` (default `web/modules/custom` and `web/themes/custom`); a
directory counts as a module when it contains a `*.info.yml` file.

## Configuration

- **Modules to exclude** (`exclude_modules`, default empty): one module name
  or path fragment per line. Excluded modules are not scanned and do not
  affect the score. Useful for helper modules, themes or generated code.

## Requirements

- Audit (`audit:audit`) only; no external tools.

## Upgrading from audit_phpunit

This module replaces the former `audit_phpunit` submodule (analyzer ID
`phpunit`, now `testing`).

- The update `audit_update_10010` migrates automatically: it installs
  `audit_testing`, copies the "Modules to exclude" setting, uninstalls
  `audit_phpunit` and moves the score multiplier and the stored score.
- `drush audit:run phpunit` is now `drush audit:run testing`.
- The report URL is now `/admin/reports/audit/testing`.
- `$config['audit_phpunit.settings']` overrides in `settings.php` must be
  renamed by hand to `$config['audit_testing.settings']`.
- Run `drush cex` after `drush updb` and commit before deploying: importing a
  `core.extension` that still lists `audit_phpunit` fails, because obsolete
  modules cannot be installed.
- The DruScan analyzer key changes from `phpunit` to `testing`.
