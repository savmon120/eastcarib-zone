# Audit Module - Testing Guide

## Running Tests

### Unit Tests

Run all unit tests for the audit module and all 21 submodules:

```bash
./vendor/bin/phpunit --configuration web/modules/custom/audit/phpunit.xml.dist --testsuite unit --no-progress
```

Run a specific test file:

```bash
./vendor/bin/phpunit --configuration web/modules/custom/audit/phpunit.xml.dist web/modules/custom/audit/modules/audit_twig/tests/src/Unit/Plugin/AuditAnalyzer/TwigAnalyzerTest.php
```

### Code Coverage

Run tests with Xdebug code coverage:

```bash
php -d zend_extension=xdebug.so -d xdebug.mode=coverage \
  ./vendor/bin/phpunit --configuration web/modules/custom/audit/phpunit.xml.dist \
  --testsuite unit --no-progress --coverage-text
```

### PHPCS (Coding Standards)

Check coding standards compliance:

```bash
./vendor/bin/phpcs --standard=Drupal,DrupalPractice --extensions=php,module,install,theme,inc web/modules/custom/audit
```

Auto-fix coding standard violations:

```bash
./vendor/bin/phpcbf --standard=Drupal,DrupalPractice --extensions=php,module,install,theme,inc web/modules/custom/audit
```

### PHPStan (Static Analysis)

Run static analysis:

```bash
./vendor/bin/phpstan analyse web/modules/custom/audit --no-progress
```

## Current Metrics (March 2026)

### Summary

| Metric | Before | After |
|--------|--------|-------|
| Tests | 2,123 | 3,096 |
| Assertions | 6,392 | 8,987 |
| PHPUnit Errors | 1 | 0 |
| PHPUnit Failures | 0 | 0 |
| PHPCS Errors | 371 | 0 |
| PHPCS Warnings | 27 | 0 |
| PHPStan Errors | 259 | 0 |
| Line Coverage | 51.11% | 73.23% |
| Method Coverage | 32.74% | 57.11% |
| Class Coverage | 6.06% | 6.06% |

### Per-Analyzer Coverage

| Analyzer | Lines | Methods |
|----------|-------|---------|
| CacheAnalyzer | 97.90% | 92.59% |
| FieldsAnalyzer | 91.00% | 71.64% |
| ModulesAnalyzer | 89.11% | 75.23% |
| StatusAnalyzer | 86.57% | 74.74% |
| I18nAnalyzer | 81.02% | 38.71% |
| EntityAnalyzer | 79.96% | 62.32% |
| PerformanceAnalyzer | 78.96% | 65.52% |
| UpdatesAnalyzer | 78.88% | 72.86% |
| ImagesAnalyzer | 77.98% | 57.65% |
| ComplexityAnalyzer | 77.93% | 55.79% |
| SecurityAnalyzer | 77.67% | 40.91% |
| CronAnalyzer | 77.18% | 48.57% |
| PhpcsAnalyzer | 76.14% | 62.20% |
| WatchdogAnalyzer | 73.16% | 58.93% |
| SearchApiAnalyzer | 72.09% | 50.00% |
| TwigAnalyzer | 65.64% | 50.93% |
| SeoAnalyzer | 61.88% | 37.33% |
| ViewsAnalyzer | 61.07% | 53.19% |
| MenuAnalyzer | 61.20% | 47.62% |
| DatabaseAnalyzer | 58.96% | 41.67% |
| PhpstanAnalyzer | 55.00% | 30.17% |
| BlocksAnalyzer | 53.55% | 28.89% |

### Core Services Coverage

| Service | Lines | Methods |
|---------|-------|---------|
| DruscanClient | 99.13% | 90.00% |
| AuditScoreStorage | 98.90% | 92.86% |
| AuditComponentBuilder | 87.31% | 78.79% |
| AuditResultsController | 75.91% | 52.63% |
| AuditAnalyzerBase | 74.31% | 57.14% |
| AuditCommandHandler (CLI) | 94.70% | 76.92% |
| AuditRunner | 44.40% | 47.83% |

## Test Structure

Tests are located in each module's `tests/src/Unit/` directory:

```
web/modules/custom/audit/
+-- tests/src/Unit/                          # Main module tests
+-- modules/
    +-- audit_blocks/tests/src/Unit/         # BlocksAnalyzer tests
    +-- audit_cache/tests/src/Unit/          # CacheAnalyzer tests
    +-- audit_complexity/tests/src/Unit/     # ComplexityAnalyzer tests
    +-- audit_cron/tests/src/Unit/           # CronAnalyzer tests
    +-- audit_database/tests/src/Unit/       # DatabaseAnalyzer tests
    +-- audit_deprecations/tests/src/Unit/   # DeprecationsAnalyzer and parser tests
    +-- audit_entity/tests/src/Unit/         # EntityAnalyzer tests
    +-- audit_fields/tests/src/Unit/         # FieldsAnalyzer tests
    +-- audit_i18n/tests/src/Unit/           # I18nAnalyzer tests
    +-- audit_images/tests/src/Unit/         # ImagesAnalyzer tests
    +-- audit_menu/tests/src/Unit/           # MenuAnalyzer tests
    +-- audit_modules/tests/src/Unit/        # ModulesAnalyzer tests
    +-- audit_performance/tests/src/Unit/    # PerformanceAnalyzer tests
    +-- audit_phpcs/tests/src/Unit/          # PhpcsAnalyzer tests
    +-- audit_phpstan/tests/src/Unit/        # PhpstanAnalyzer tests
    +-- audit_search_api/tests/src/Unit/     # SearchApiAnalyzer tests
    +-- audit_security/tests/src/Unit/       # SecurityAnalyzer tests
    +-- audit_seo/tests/src/Unit/            # SeoAnalyzer tests
    +-- audit_status/tests/src/Unit/         # StatusAnalyzer tests
    +-- audit_twig/tests/src/Unit/           # TwigAnalyzer tests
    +-- audit_updates/tests/src/Unit/        # UpdatesAnalyzer tests
    +-- audit_views/tests/src/Unit/          # ViewsAnalyzer tests
    +-- audit_watchdog/tests/src/Unit/       # WatchdogAnalyzer tests
```

## Test Conventions

- All test classes extend `Drupal\Tests\UnitTestCase`
- Every test class has `@coversDefaultClass` annotation
- Every test method has `@covers ::methodName` annotation
- All test classes are in `@group audit`
- Dependencies are mocked (no database, filesystem, or external services)
- Data providers are used for multi-scenario testing
- `declare(strict_types=1)` in every file
- 2-space indentation (Drupal standard)

## Known Limitations

- **Class coverage is low (6.06%)**: PHPUnit counts a class as "covered" only
  when ALL methods are tested. Many analyzers have 20+ methods and not every
  method is unit-tested. Line and method coverage are more meaningful metrics.
- **Warnings (24)**: PHPUnit warnings are from deprecated test patterns in
  PHPUnit 10.x. They do not affect test results.
- **AuditSettingsForm (11.62% lines)**: The settings form has low coverage
  because form handling requires functional tests, not unit tests.
- **AuditRunner (44.40% lines)**: The runner service orchestrates analyzers
  and benefits more from integration tests than unit tests.

## Full Verification Command

Run all three tools in sequence to verify everything passes:

```bash
# 1. PHPUnit (0 errors, 0 failures)
./vendor/bin/phpunit --configuration web/modules/custom/audit/phpunit.xml.dist --testsuite unit --no-progress

# 2. PHPCS (0 errors)
./vendor/bin/phpcs --standard=Drupal,DrupalPractice --extensions=php,module,install,theme,inc web/modules/custom/audit

# 3. PHPStan (0 errors)
./vendor/bin/phpstan analyse web/modules/custom/audit --no-progress
```
