# Audit Modules

Analyzes installed modules and themes: leftovers, development modules,
duplicates and missing recommended modules.

## Why This Matters

Development and UI modules left on in production add risk and overhead. Code
for modules and themes that are not enabled is dead weight, and missing core
performance or security modules leave easy gains unused.

## What It Checks

Seven weighted score factors:

- **Missing recommended modules** (30%): modules recommended for the
  configured user type (`user_type` in the main Audit settings). A missing
  required one is an error, a missing recommended one a notice
  (`RECOMMENDATION_MISSING`; Memcache or Redis is a grouped requirement,
  `GROUPED_REQUIREMENT_MISSING`). Recommendations cover caching (page cache,
  dynamic page cache, Purge), performance (BigPipe, ImageAPI Optimize),
  security (Seckit, Password Policy, Autologout...), SEO (Metatag, Pathauto,
  Redirect, Simple XML Sitemap...) and Responsive Image. A category is skipped
  unless its audit submodule is enabled (`audit_cache`, `audit_performance`,
  `audit_security`, `audit_seo`, `audit_images`).
- **Production readiness** (25%): `NOT_RECOMMENDED_MODULE` for enabled
  development or risky modules (Devel, Devel PHP, Kint and PHP Filter are
  errors; Stage File Proxy, Reroute Email, Masquerade and others are
  warnings).
- **Duplicate modules** (20%): `DUPLICATE_MODULE`, the same module found in
  several locations. Test modules under `tests/` are ignored unless
  `$settings['extension_discovery_scan_tests']` is on. Copies whose info file
  declares `lifecycle: deprecated` or `lifecycle: obsolete` are ignored while
  a maintained copy exists (a project that moved a submodule to its own
  project and still ships the old one).
- **Removable modules** (10%): `MODULE_REMOVABLE`, modules present in code but
  not enabled (core, test and hidden modules, submodules of enabled modules,
  Composer `require-dev` projects and projects required by another installed
  Composer package are not reported).
- **UI modules** (10%): `UI_MODULE_ACTIVE`, enabled modules whose name
  contains `_ui` or `ui_` (Field UI, Views UI...), minus a few false
  positives such as jQuery UI. Each one costs 10 points.
- **Redundant themes** (10%): `THEME_REDUNDANT`, enabled themes that are not
  the default, admin or a base theme.
- **Removable themes** (5%): `THEME_REMOVABLE`, themes present but not enabled.

Informational sections (not scored): active modules, active themes, the full
recommendations overview, and the patches declared in `composer.json`
(composer-patches 1.x and 2.x formats).

## Configuration

- **No server-level cache services available** (`shared_hosting`, default off):
  skips recommendations that need server installation (Memcache, Redis,
  Varnish).
- **Ignore UI modules warnings** (`ignore_ui_modules`, default off): lists UI
  modules as notices and scores the factor 100.

## Acknowledging Findings

- Recommended modules listed in `not_needed_modules` (main Audit settings)
  are kept as acknowledged information and do not affect the score;
  "Memcache or Redis" is acknowledged only when both are listed. Metatag,
  Schema.org Metatag, Pathauto, Redirect and Simple XML Sitemap also follow
  the `ignore_*` settings of the SEO audit, and Responsive Image the
  "Require responsive images" setting of the Images audit.
- A development module in the Audit setting `allowed_modules` (main Audit
  settings) is acknowledged instead of reported ("allowed in the audit
  settings"). See the main README.
