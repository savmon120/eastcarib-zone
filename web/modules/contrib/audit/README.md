# Audit

A comprehensive Drupal site auditing framework that analyzes your site's health
across multiple areas: performance, security, SEO, code quality, caching,
database, and more. Each audit produces a score from 0 to 100, and all scores
combine into a weighted **Project Score** that gives you a clear picture of your
site's overall status.

## What It Does

- Runs **real-time analysis** on demand (no stale data, no file storage).
- Generates detailed reports with actionable recommendations.
- Provides a unified **Project Score** dashboard with individual audit scores.
- Offers **Drush commands** with JSON output for CLI usage and automation.
- Supports **CLI filtering** to narrow results by severity, category, or code.
- With DruScan enabled, recalculates all audits via **Drupal cron** once a day
  and sends the scores in the background.
- Optionally sends audit data to **DruScan.com**, a centralized dashboard where
  you can monitor all your Drupal projects from a single place.

## Requirements

- Drupal 10.3+, 11 or 12
- PHP 8.1+
- Some submodules need extra core or contrib modules or external tools; see
  [Available Submodules](#available-submodules).

## Installation

### Step 1: Enable the base module

```bash
drush en audit
```

### Step 2: Enable the audits you need

You can enable individual audits based on your needs:

```bash
drush en audit_status audit_security audit_performance
```

Or enable **all production-ready audits at once**:

```bash
drush en audit_all
```

> `audit_all` enables all 20 production-ready audit submodules. It excludes
> developer-only modules (`audit_phpcs`, `audit_phpstan`, `audit_deprecations`,
> `audit_testing`, `audit_complexity`, `audit_duplication`), most of which
> require external CLI
> tools, and `audit_search_api` which requires the `search_api` contrib module.

### Step 3: Clear caches

```bash
drush cr
```

## Configuration

Navigate to **Administration > Reports > Audit > Settings**
(`/admin/reports/audit/settings`).

The settings page has three sections:

### 1. DruScan Integration

See the [DruScan Integration](#druscan-integration) section below for details.

### 2. General Settings

| Setting | Description | Default |
|---------|-------------|---------|
| **Primary user type** | Whether your site serves anonymous visitors, registered users, or both. Affects performance and caching recommendations. | Mixed |
| **Directories to scan** | Paths for code analysis audits, relative to the project root. One per line. | `web/modules/custom`, `web/themes/custom` |
| **Exclude patterns** | File/directory patterns to skip during scanning. One per line. Supports wildcards (`*Test.php`, `tests/`, `node_modules/`). A pattern without `/` is a file name glob (`*`, `?`) or a directory name; `dir/` matches that directory anywhere; a pattern with `/` inside it (`vendor/*`, `*/tests/*`, `src/Legacy/*.php`) is matched against the whole path from a directory boundary, where `*` may span directories and `?` is one character. The same patterns are handed to PHPCS, PHPStan, jscpd and phploc, which apply their own glob rules. | `*Test.php`, `*TestBase.php`, `tests/`, `node_modules/`, `*.js`, `*.css` |
| **Execution timeout** | Max seconds for external tools (PHPCS, PHPStan, Rector, phploc) to complete. Also limited by PHP `max_execution_time`. | 60 seconds |

#### Score Multipliers

Inside General Settings, a **Project Score Multipliers** sub-section controls
how much each audit contributes to the overall Project Score. The Project Score
is a weighted average: audits with higher multipliers have more influence.

- **5 (Critical)** to **1 (Low)**: Higher values mean more weight.
- **0 (Excluded)**: Completely excludes that audit from the Project Score.
- Each audit defaults to its plugin-defined weight (typically 3).

For example, if "Updates" is set to 5 and "Twig" is set to 2, security updates
will affect the Project Score 2.5 times more than Twig issues.

### 3. Audit Submodules Settings

Each enabled submodule that has configurable options exposes its settings in a
collapsible section here. If an audit requires an external tool that is not
installed, a warning will appear in its section.

## Usage

### Web Interface

Navigate to **Administration > Reports > Audit** (`/admin/reports/audit`).

- **Project Score**: Weighted average of all enabled audits.
- **Run all audits**: Execute every enabled audit and refresh scores.
- Click any individual audit tab to see its detailed results.

Each audit detail page shows:

- Issue lists with severity filters (errors, warnings, notices).
- Informational tables with configuration details.
- Score breakdown by factor explaining how the score was calculated.

### Cron

Cron only does work when the [DruScan integration](#druscan-integration) is
enabled; otherwise it empties the audit queues and scores are refreshed when
someone opens a report or runs `drush audit:run`. With DruScan enabled, cron
keeps at most one pending item per queue:

| Queue | Purpose | Cron budget |
|-------|---------|-------------|
| `audit_recalculate` | Runs every analyzer and recalculates the Project Score, at most once every 24 hours (skipped when the data is less than 12 hours old, for example after a manual run) | 90 seconds |
| `audit_druscan_sync` | Sends the scores to DruScan, at most once every 24 hours and only when there is a newer calculation than the last sync | 30 seconds |

Using separate queues ensures a slow or failing DruScan API connection cannot
block audit processing.

### Drush Commands

The module provides three Drush commands for CLI usage and automation.

#### `drush audit:list` (alias: `drush audit`)

Lists all available audit analyzers with their scores and last run time.

```bash
# Table output (default)
drush audit

# JSON output
drush audit --format=json
```

#### `drush audit:run <analyzer-id>`

Runs one or more audit analyzers and displays results. Analysis is always
executed in real-time (there is no caching of results).

```bash
# Run with JSON output (default)
drush audit:run status

# Run several analyzers, or every enabled one, in one call
drush audit:run status,security
drush audit:run all

# Exit with a non-zero code when a finding reaches a severity (CI gates)
drush audit:run security --fail-on=error

# Run with table output
drush audit:run status --format=table

# Filter results by severity
drush audit:run security --filter="severity:warning"

# Filter by multiple criteria (AND logic between fields)
drush audit:run security --filter="severity:error,category:security"

# Filter with OR logic (same field, multiple values)
drush audit:run views --filter="severity:error,severity:warning"

# Filter by issue code
drush audit:run views --filter="code:NO_CACHE"

# Filter by module or theme name
drush audit:run phpstan --filter="module:audit"
drush audit:run phpcs --filter="module:my_theme,severity:error"

# Filter by file path substring
drush audit:run twig --filter="file:themes/custom"
```

**Options:**

| Option | Description |
|--------|-------------|
| `--format` | Output format: `json` (default) or `table`. |
| `--filter` | Filter findings by `field:value` pairs, comma-separated. |
| `--fail-on` | Exit code 1 when findings reach `error`, `warning` or `any` severity. Default `never`. Acknowledged findings never count. |

`all` and comma-separated lists always return a combined JSON document with
`count`, `failed` (analyzers that could not run), `totals` and one entry per
analyzer in `results`.

**Filter logic:**

- **AND** across different fields: `severity:error,category:security` matches
  findings that are severity=error AND category=security.
- **OR** within the same field: `severity:error,severity:warning` matches
  findings that are severity=error OR severity=warning.
- Available filter fields: `severity`, `category`, `code`, `module`, `check`
  and `file` (substring match on the file path).

#### `drush audit:filters <analyzer-id>`

Discovers available filter values for a specific analyzer. Runs the analyzer
and inspects findings to show all filterable dimensions with their values and
occurrence counts.

```bash
# Table output (default)
drush audit:filters security

# JSON output
drush audit:filters security --format=json
```

This is useful to know which `--filter` values are available before running
`drush audit:run` with filters applied.

#### Drupal core CLI (`dr`)

On Drupal 11.4+ the same three commands, options and output are available
through core's CLI as `vendor/bin/dr audit:list`, `vendor/bin/dr audit:run <id>`
and `vendor/bin/dr audit:filters <id>`. On Drupal 12 (Drush 15+) this is the
only way to run them.

### Filtering by Module or Theme

The code-analysis audits (`phpstan`, `phpcs`, `deprecations`, `twig`,
`testing`, `complexity`) automatically detect which module or theme each issue belongs to by inspecting
the file path. This lets you filter results by module name:

```bash
# See which modules have issues
drush audit:filters phpstan

# Show only issues from the "audit" module
drush audit:run phpstan --filter="module:audit"

# Show only errors from a specific theme
drush audit:run phpcs --filter="module:my_theme,severity:error"

# Combine with other filters
drush audit:run twig --filter="module:my_module,severity:error,category:security"
```

The `module` filter uses the module or theme **machine name** (e.g., `audit`,
`paragraphs`, `my_theme`). In the web UI, the filter labels additionally show
whether the module is `[custom]` or `[contrib]`.

### Acknowledging Findings in Code

The static code scanners of the `security`, `performance`, `cache` and
`complexity` audits and the template checks of the `twig` audit honour an
inline `audit-ignore` marker, so an intentional finding can be acknowledged
next to the code instead of excluding the whole file with `exclude_patterns`.
Write it in any comment, with the finding code shown in the report and an
optional reason after `--`:

```php
// audit-ignore: CACHE_MAX_AGE_ZERO -- admin report backed by a log table.
'#cache' => ['max-age' => 0],

$db = \Drupal::database(); // audit-ignore: DIRECT_DB_CONNECTION -- batch
```

```twig
{# audit-ignore-next-line: INLINE_STYLE_ATTRIBUTE -- width set at runtime. #}
<th style="width: {{ width }}">
```

- `audit-ignore: CODE[, CODE...]` applies to its own line and to the next one.
- `audit-ignore-next-line: CODE` applies to the next line only.
- `audit-ignore-file: CODE` applies to the whole file.

Acknowledged findings stay in the report as informational items, with their
reason, and do not count towards the summary, the score or `--fail-on`. In the
JSON output they carry `acknowledged` and `acknowledged_reason` in their `data`,
and the summary includes an `acknowledged` count.

### Rule Overrides

For team-wide policies rather than single occurrences, the **Static rule
overrides** setting (General Settings, `audit.settings:rule_overrides`)
disables a code rule of the `security`, `performance`, `cache`, `complexity` or
`twig` audit, or changes its severity, for the whole site or for some paths.
One override per line:

```text
# RULE_ID [PATH_PATTERN] SEVERITY
CACHE_MAX_AGE_ZERO */src/Controller/Admin* notice
DIRECT_DB_CONNECTION web/modules/custom/migrate_tools/* disabled
T_FUNCTION_XSS disabled
```

- `SEVERITY` is `error`, `warning`, `notice` or `disabled`. A disabled rule
  is not reported; a changed severity is reported and scored at that level.
- `PATH_PATTERN` is matched against the whole file path relative to the
  project root, like `scan_directories`. `*` matches any characters, `/`
  included, and `?` a single character. Without a pattern the override
  applies everywhere.
- When several lines match a finding, the last one wins.

### Allowed Modules

Some sites keep a development or risky module enabled on purpose (for example
devel on a development environment). List those modules in the **Modules
allowed to be enabled** setting (General Settings,
`audit.settings:allowed_modules`), one machine name per line. The Modules and
Performance audits still list them, as acknowledged information, but they no
longer count as problems.

To allow a module on development environments only, set the value in that
environment's settings.php instead of exporting it:

```php
$config['audit.settings']['allowed_modules'] = "devel";
```

### Not Needed Modules

Some sites intentionally do not install a module that the audits recommend or
expect (for example BigPipe Sessionless, or Responsive Image on a site without
responsive images). It is the opposite of Allowed Modules. List those modules
in the **Modules not needed on this site** setting (General Settings,
`audit.settings:not_needed_modules`), one machine name per line. A listed
module that is missing is still shown in the report, as acknowledged
information, and does not affect any score. Only missing modules matter: if a
listed module is installed it is reported as usual.

| Audit | Modules honored |
|-------|------------------|
| Performance, Cache | `page_cache`, `dynamic_page_cache`, `big_pipe`, `big_pipe_sessionless`; `redis` and `memcache` (both must be listed) |
| Modules | every recommendation: `page_cache`, `dynamic_page_cache`, `big_pipe`, `big_pipe_sessionless`, `purge`, `varnish_purge`, `imageapi_optimize`, `fast_404`, `seckit`, `password_policy`, `flood_control`, `username_enumeration_prevention`, `session_limit`, `autologout`, `responsive_image`, `metatag`, `schema_metatag`, `pathauto`, `redirect`, `simple_sitemap`; "Memcache or Redis" only when both are listed |
| SEO | `metatag`, `pathauto`, `simple_sitemap`, `redirect` |
| Images | `responsive_image`, `imageapi_optimize`, `webp` |
| Internationalization | `language`, `locale`, `content_translation`, `config_translation`, `drush_language` |

It does not apply to the Config Checks audit: the modules declared there are
the site's own declaration.

To declare modules as not needed on one environment only, set the value in
that environment's settings.php instead of exporting it:

```php
$config['audit.settings']['not_needed_modules'] = "big_pipe\nbig_pipe_sessionless";
```

The former `audit_performance.settings:ignore_bigpipe_sessionless` and
`audit_modules.settings:ignored_recommendations` are migrated by the update
hook; a settings.php override of those old keys has no effect any more and
must be moved to this key.

### Watchdog Row Limit

The Watchdog audit reads only the newest entries allowed by the dblog
**Database log messages to keep** setting (`dblog.settings:row_limit`), the
same entries dblog's cron keeps. A log table that has grown beyond that limit
(cron not running, or failing) does not make the audit slow or run out of
memory. With the setting at "All" every entry is read.

### Environment Overrides

Development environments override some configuration on purpose: DDEV's
generated settings.ddev.php sets the error level to verbose, and local
settings often disable CSS/JS aggregation. Those values never reach
production, which uses the stored (exported) configuration. Enable
**Accept configuration overridden only in this environment**
(`audit.settings:accept_environment_overrides`) in that environment's
settings.php:

```php
$config['audit.settings']['accept_environment_overrides'] = TRUE;
```

The Performance, Security and Cache audits then list findings caused by an
override (error level, CSS/JS aggregation, gzip, page cache max-age) as
acknowledged information, as long as the stored configuration is
production-safe. When the stored value fails the check too, the finding keeps
its severity. Never set it in exported configuration: on production an
override in settings.php is a real problem.

Twig debug and auto_reload are container parameters (`twig.config`), not
configuration. Development environments turn them on with a services file
that only settings.local.php loads (such as `sites/development.services.yml`)
or with the **Development settings** form, which keeps them in the database.
With the setting enabled, the Performance audit lists them as acknowledged
information as long as the site's shared services file
(`sites/default/services.yml`), or the core defaults when there is none,
keeps them off.

### Ignored Log Entries

The Watchdog audit counts every error and warning in the database log. Known
entries that are not defects of the site can be left out with the **Ignored
log entries** setting (Watchdog settings, `audit_watchdog.settings:ignore_patterns`):
text fragments, one per line, matched against the message and its variables.
Matching entries are left out of the counts, the score and the listings.
Examples:

```
Attempting to re-run cron while it is already running
eval()'d code
```

The first one is Automated Cron starting while another cron run is still
active; the second one matches errors typed in `drush php:eval`. On
PostgreSQL only the message is matched, because the variables column cannot
be compared there.

### Per-Audit Settings for Intentional Choices

Besides the mechanisms above, several audits have their own settings for
choices a site makes on purpose. They are in each submodule's section of the
settings page; see the submodule README for details.

| Audit | Settings |
|-------|----------|
| [Blocks](modules/audit_blocks/README.md) | `ignored_blocks`: block placements allowed to have no cache |
| [Cache](modules/audit_cache/README.md) | `ignore_bin_analysis`, `ignore_backend_analysis`, `ignore_fast_backend_warnings`, `ignore_tag_analysis`, `ignore_tag_invalidation_analysis` |
| [Database](modules/audit_database/README.md) | `ignore_cache_backend_warnings`, `ignore_dblog_warnings` |
| [Entity](modules/audit_entity/README.md) | `ignored_bundles`: bundles allowed to be empty |
| [Fields](modules/audit_fields/README.md) | `ignored_fields`: fields allowed to be hidden in every display or form |
| [Images](modules/audit_images/README.md) | `require_responsive_image` |
| [Internationalization](modules/audit_i18n/README.md) | `accept_core_hreflang`: core hreflang is enough, no hreflang module wanted |
| [Menu](modules/audit_menu/README.md) | `excluded_menus` |
| [Modules](modules/audit_modules/README.md) | `ignore_ui_modules`, `shared_hosting` |
| [Security](modules/audit_security/README.md) | `trusted_roles`, `accepted_findings` |
| [SEO](modules/audit_seo/README.md) | `ignore_simple_sitemap`, `ignore_robots_sitemap`, `ignore_metatag`, `ignore_redirect`, `ignore_pathauto` (and per entity type) |
| [Twig](modules/audit_twig/README.md) | `ignore_cache_analysis`, `ignore_anti_patterns`, `ignore_field_sync`, `ignore_theme_suggestions`, `ignore_preprocess_analysis`, `ignore_external_libraries` |
| [Updates](modules/audit_updates/README.md) | `ignore_regular_updates` |
| [Views](modules/audit_views/README.md) | `cache_excluded_views`, `access_excluded_views`, `exclude_disabled_views`, `ignore_searchapi_mysql_warnings` |
| [Watchdog](modules/audit_watchdog/README.md) | `ignore_patterns` |
| [Deprecations](modules/audit_deprecations/README.md) | `php_version` |
| [PHPCS](modules/audit_phpcs/README.md) / [PHPStan](modules/audit_phpstan/README.md) / [Testing](modules/audit_testing/README.md) | `ignore_warnings`, `excluded_sniffs` / `ignore_errors` / `exclude_modules` |

## DruScan Integration

[DruScan](https://app.druscan.com) is a centralized dashboard where you can
monitor the audit scores of all your Drupal projects in one place. You can
create a **free account** to get started.

When DruScan integration is enabled, audit data (scores, module update status)
is sent to the DruScan API by cron, at most once a day (see [Cron](#cron)).
This allows you to:

- **Centralize monitoring** of multiple Drupal sites in a single dashboard.
- **Track score evolution** over time for each project and environment.
- **Get alerts** when scores drop below configurable thresholds.
- **Compare environments** (local, staging, production) side by side.

### Configuring DruScan

1. Navigate to `/admin/reports/audit/settings`.
2. Open the **DruScan Integration** section.
3. Check **Send audit data to DruScan** to enable the integration.
4. Enter your **Project API Key** and **Environment API Key** (found in your
   DruScan project account).
5. Click **Test Connection** to verify everything works.
6. Save the configuration.

### Recommended: Store API keys in settings.php

Since each environment (local, staging, production) should report to DruScan
with its own environment key, and because credentials should not be stored in
exported configuration, it is **strongly recommended** to set the API keys in
your `settings.php` or `settings.local.php` file:

```php
// In settings.php or settings.local.php
$config['audit.settings']['druscan']['project_api_key'] = 'your-project-api-key';
$config['audit.settings']['druscan']['environment_api_key'] = 'your-environment-api-key';
```

This approach ensures:

- **Each environment has its own keys**, so data is reported correctly per
  environment in the DruScan dashboard.
- **Keys are not exported** with `drush cex`, avoiding accidental exposure in
  version control.
- **Credentials stay out of the database**, following Drupal security best
  practices.

> You can still enter API keys directly in the admin form for quick testing,
> but for production use, `settings.php` is the recommended approach.

## AI-Powered Code Quality Automation

The Drush commands with `--format=json` are designed to be consumed by AI coding
agents (Claude, Cursor, Copilot, etc.) as a real-time feedback loop during code
generation.

Add these instructions to your AI agent's system prompt or project rules
(e.g., `CLAUDE.md`, `.cursorrules`, `.github/copilot-instructions.md`):

```markdown
## Code Quality Checks

After modifying PHP files, run these audits filtered by the module you modified.
Fix all errors before considering the task complete.

# Coding standards (Drupal + DrupalPractice)
drush audit:run phpcs --filter="module:MODULE_NAME" --format=json

# Static analysis (type errors, undefined methods)
drush audit:run phpstan --filter="module:MODULE_NAME" --format=json

# Deprecated Drupal and PHP APIs (each finding says if Rector can fix it)
drush audit:run deprecations --filter="module:MODULE_NAME" --format=json

# Template quality (after modifying Twig files)
drush audit:run twig --filter="module:MODULE_NAME" --format=json

## Workflow
1. Make your code changes.
2. Run the relevant audit commands filtered by your module name.
3. Parse the JSON output: check `summary.errors` and `summary.warnings`.
4. If there are errors, fix them and re-run until `summary.errors` is 0.
5. Warnings are advisory - fix them if straightforward.
```

### JSON Output Structure

All commands with `--format=json` return a consistent structure:

```json
{
  "audit_id": "phpstan",
  "status": "completed",
  "summary": {
    "errors": 2,
    "warnings": 5,
    "notices": 0,
    "total_issues": 7,
    "acknowledged": 0
  },
  "findings": [
    {
      "severity": "error",
      "category": "compatibility",
      "code": "TYPE_ERROR",
      "message": "Parameter $foo expects string, int given.",
      "file": "modules/custom/my_module/src/Service/MyService.php",
      "line": 42,
      "module": "my_module"
    }
  ],
  "score": {
    "total": 78,
    "max": 100,
    "grade": "C"
  }
}
```

Key fields for AI consumption:

- `summary.errors`: Number of errors found (target: 0).
- `findings[].severity`: Priority of the issue: `error`, `warning`, `notice`,
  or `info` for informational items and acknowledged findings, which are not
  counted in `summary`.
- `findings[].file` and `findings[].line`: Exact location to fix.
- `findings[].message`: What went wrong.
- `findings[].module`: Which module the issue belongs to.
- `filters_applied`: Confirms which filters were active (when using `--filter`).

## Available Submodules

### Production-Ready Audits (included in `audit_all`)

These 20 submodules are stable and all included when you enable `audit_all`.
Each one has a README with its score factors and settings.

| Module | Analyzer ID | What it checks |
|--------|-------------|----------------|
| [`audit_blocks`](modules/audit_blocks/README.md) | `blocks` | Block cache configuration and disabled block placements, plus block type and placement inventories. Requires `block`. |
| [`audit_cache`](modules/audit_cache/README.md) | `cache` | Cache bins and backends, page cache settings, cache tag usage in custom code and tag invalidation rates. |
| [`audit_config_checks`](modules/audit_config_checks/README.md) | `config_checks` | Configuration values and installed modules against the expectations declared for this environment, shown as a summary block and in the Navigation bar. |
| [`audit_cron`](modules/audit_cron/README.md) | `cron` | Cron execution status and queue backlogs, plus the `hook_cron` inventory. |
| [`audit_database`](modules/audit_database/README.md) | `database` | Database and table sizes, primary keys, fragmentation, orphaned field tables, cache bins and logging. Table checks need MySQL/MariaDB. |
| [`audit_entity`](modules/audit_entity/README.md) | `entity` | Content volume by entity type, bundle and language: empty and unpublished bundles, revision bloat and translation gaps. |
| [`audit_fields`](modules/audit_fields/README.md) | `fields` | Fields per bundle, view and form modes, unused and hidden fields, orphaned storages and missing descriptions. Requires `field`. |
| [`audit_i18n`](modules/audit_i18n/README.md) | `i18n` | Multilingual modules, interface translation coverage and hreflang tags. |
| [`audit_images`](modules/audit_images/README.md) | `images` | Responsive Image module, image field formatters, lazy loading and unused image styles. Requires `field` and `image`. |
| [`audit_menu`](modules/audit_menu/README.md) | `menu` | Menu depth, disabled links and empty menus. |
| [`audit_modules`](modules/audit_modules/README.md) | `modules` | Installed modules and themes: unused, duplicate and UI-only extensions, redundant themes, Composer patches and recommendations by project type. |
| [`audit_performance`](modules/audit_performance/README.md) | `performance` | Cache and aggregation settings, production settings (error display, Twig debug), development modules and cache/debug anti-patterns in custom code. Requires `audit_modules`. |
| [`audit_security`](modules/audit_security/README.md) | `security` | Permissions, error display, text formats, file system, trusted hosts, account creation, admin account, Views access, upload extensions, security headers and a static scan of custom code. |
| [`audit_seo`](modules/audit_seo/README.md) | `seo` | SEO modules, URL patterns, metatag configuration, robots.txt and image alt text. |
| [`audit_status`](modules/audit_status/README.md) | `status` | PHP and database versions and configuration, Drupal status report requirements, cron and update status. |
| [`audit_twig`](modules/audit_twig/README.md) | `twig` | Template anti-patterns, cache bubbling, field rendering against displays, external libraries, theme suggestions and preprocess anti-patterns. |
| [`audit_updates`](modules/audit_updates/README.md) | `updates` | Pending security and regular updates and the health of the update system. Requires `update`. |
| [`audit_url`](modules/audit_url/README.md) | `url` | URL aliases and redirects: loops, collisions, broken targets and route shadowing. Path Alias and Redirect are detected at runtime. |
| [`audit_views`](modules/audit_views/README.md) | `views` | Views displays: cache and cache tags, relationships, anonymous access to admin displays and Search API rendering and cache. Requires `views`. |
| [`audit_watchdog`](modules/audit_watchdog/README.md) | `watchdog` | Database log by time bucket: PHP errors, other errors, 404s, security events (failed logins, SQL errors) and log health. Requires `dblog`. |

> **Note**: `audit_all` is a meta-module with no code of its own. It simply
> declares dependencies on the 20 production-ready audit submodules above.

### Optional Audit (not in `audit_all`)

This submodule requires a contrib module that may not be present on every site.
Enable it individually when its requirements are met.

| Module | Analyzer ID | What it checks | Requires |
|--------|-------------|----------------|----------|
| `audit_search_api` | `search_api` | Search API index and server status and configuration. | `search_api` (contrib module) |

```bash
drush en audit_search_api
```

### Health Check Endpoint (not in `audit_all`)

`audit_health_check` exposes `/audit/health` for uptime monitors and load
balancers: `200 OK` while the selected audits reach their minimum scores and
the database, cron, files and cache checks pass, `503 FAIL` otherwise, with
one line per check. It always requires a secret and is not part of
`audit_all`. See its README for the settings.

```bash
drush en audit_health_check
```

### Developer-Only Audits (not in `audit_all`)

These audits require external CLI tools installed on the server. They are
**not included** in `audit_all` and are **not recommended for production**
environments as they can be resource-intensive.

| Module | Analyzer ID | What it checks | Required tool |
|--------|-------------|----------------|---------------|
| `audit_phpcs` | `phpcs` | Drupal and DrupalPractice coding standards compliance. | `phpcs` (via `composer require --dev drupal/coder`) |
| `audit_phpstan` | `phpstan` | Static analysis to detect potential bugs and type errors. | `phpstan` (via `composer require --dev phpstan/phpstan`) |
| `audit_deprecations` | `deprecations` | Deprecated Drupal, contrib and PHP APIs, with the version that removes them and whether Rector can fix each one. | `phpstan` with `mglaman/phpstan-drupal` and `phpstan/phpstan-deprecation-rules`; optional `rector/rector` with `palantirnet/drupal-rector`, and the Upgrade Status module |
| `audit_testing` | `testing` | Test structure analysis: counts test files per suite (Unit, Kernel, Functional, FunctionalJavascript) and flags custom modules without any tests. Tests are not executed; run them in CI/CD. | None (structural analysis only) |
| `audit_complexity` | `complexity` | Lines of code, cyclomatic complexity, maintainability index, and Drupal anti-patterns. | `phploc` (via `composer require --dev cmgmyr/phploc`) |
| `audit_duplication` | `duplication` | Duplicated code (copy-paste / clones) detection in custom modules and themes. | `jscpd` (via `npm install -g jscpd`) |

```bash
# Enable individually when needed
drush en audit_phpcs audit_phpstan audit_deprecations audit_testing audit_complexity audit_duplication
```

## Permissions

| Permission | Description |
|------------|-------------|
| `view audit results` | Access audit reports, run the analyzers and view their results, which include log messages, configuration values and security findings. Restricted to trusted roles. |
| `administer audit configuration` | Change audit settings and manage analyzer options. Restricted to trusted roles. |
| `view audit config checks` | View the configuration checks summary and the checks that are failing (provided by `audit_config_checks`). |

## Architecture

- **Plugin-based**: Each audit is a self-contained submodule with its own
  `AuditAnalyzer` plugin. Uses PHP 8 Attributes for plugin discovery.
- **Real-time analysis**: Results are generated fresh on each request, never
  stale. There is no result caching.
- **Score persistence**: Only scores are stored (in Drupal's State API) for the
  dashboard display. Full results are regenerated on demand.
- **Background processing**: With DruScan enabled, cron recalculates and
  syncs once a day through two separate queue workers.
- **Component UI**: Consistent rendering across all audits via the
  `AuditComponentBuilder` service.

## Uninstalling

Uninstalling the module cleans up all State API entries (stored scores and
index). If a legacy private directory (`private://audit`) exists, it is also
removed.

## Creating Custom Audits

You can extend the framework by creating your own analyzer plugin in a
submodule. See the `CLAUDE.md` file for full architecture documentation and
a complete plugin example.
