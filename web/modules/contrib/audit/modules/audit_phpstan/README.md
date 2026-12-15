# Audit PHPStan

Runs PHPStan static analysis, with Drupal support, on custom code.
Development use only.

## Why This Matters

Static analysis finds type mismatches and calls to undefined code before they
fail at runtime. Running PHPStan is resource-intensive and reveals code paths,
so enable this module on development or CI environments, not on production.

## What It Checks

Every PHPStan error is reported as `PHPSTAN_ERROR` and sorted into one of
two scored factors. The score of each factor is 100 minus 2.5 times the
number of its issues per 100 analyzed files (minimum 0), so several issues in
one file all count:

- **Type Errors** (70%): type mismatches, wrong argument or return types and
  every other error PHPStan reports (for example always-true conditions).
- **Undefined References** (30%): undefined methods, properties, variables
  and classes.

Deprecated code is reported by the "Audit: Deprecations" module
(`audit_deprecations`), not by this one.

Informational sections (not scored): **PHPStan Environment** (installed
packages, entity mappings, analysis summary) and **Project Configuration**
(`phpstan.neon` or `phpstan.neon.dist` and `phpstan-baseline.neon` found in
the project, with a warning when the baseline silences more than 50 errors).

A run that produces no report (timeout, out of memory, bad configuration) is
reported as `PHPSTAN_ANALYSIS_FAILED` instead of a perfect score. Other
states: `PHPSTAN_NOT_INSTALLED` and `NO_CUSTOM_CODE`.

## Configuration

- **Analysis level** (`level`, default `5`): PHPStan strictness, 0 to 10.
- **Memory limit** (`memory_limit`, default `512M`): 256M, 512M, 1G or 2G.
- **Maximum errors to display** (`max_errors_display`, default `500`).
- **Use the PHPStan configuration of each module and theme**
  (`respect_project_config`, default on): a module or theme that ships its own
  `phpstan.neon(.dist)` is analyzed in a separate run with it (level,
  excludes, ignored errors, baseline). The rest of the code uses the settings
  of this module.
- **Skip PHPDoc type inference** (`skip_phpdoc_types`) and **Skip entity type
  mapping** (`skip_entity_mapping`): both off by default, so both features are
  enabled.
- **Custom entity mappings** (`custom_entity_mapping`): one
  `entity_type_id: Full\Class\Name` per line, for entity types that are not
  detected automatically.
- **Report unmatched ignored errors** (`report_unmatched_ignored_errors`,
  default off) and **Error patterns to ignore** (`ignore_errors`): one regular
  expression per line, for known false positives.

The directories to scan, the exclude patterns and the execution timeout come
from the main Audit settings. Classes that exist only on newer cores or PHPUnit
versions (for example Hook attributes) are ignored automatically when the
installed version lacks them.

## Requirements

- `phpstan/phpstan`, plus `phpstan/extension-installer` and
  `mglaman/phpstan-drupal` for full Drupal support. Missing recommended
  packages are reported as a warning.
- The `phpstan` binary is found through `config.bin-dir` of `composer.json`
  and the usual `vendor/bin/` and `bin/` locations.
