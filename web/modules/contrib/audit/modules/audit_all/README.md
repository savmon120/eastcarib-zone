# Audit All

Enables all production-ready audit submodules at once.

## Included Audits

Enabling `audit_all` enables these 20 submodules, plus the base `audit`
module:

- `audit_blocks`: block types, instances, placement and cache.
- `audit_cache`: cache bins, configuration and efficiency.
- `audit_config_checks`: scores the environment against the configuration it
  declares.
- `audit_cron`: cron tasks, queue workers and execution status.
- `audit_database`: database and table sizes.
- `audit_entity`: content volume, empty bundles, revision bloat and
  translation gaps.
- `audit_fields`: fields, bundles and view modes.
- `audit_i18n`: multilingual configuration and translation status.
- `audit_images`: image styles, responsive images and formatters.
- `audit_menu`: menu structure and depth.
- `audit_modules`: installed modules and themes, unused extensions.
- `audit_performance`: performance configuration and cache issues in code.
- `audit_security`: security configuration and static code analysis.
- `audit_seo`: SEO modules, URL patterns, images and robots.txt.
- `audit_status`: PHP, database and Drupal status requirements.
- `audit_twig`: Twig template quality and cache bubbling.
- `audit_updates`: pending security and regular updates.
- `audit_url`: URL aliases and redirects.
- `audit_views`: View displays, cache, access and Search API.
- `audit_watchdog`: database log analysis.

## Not Included

- Developer tools that are not meant for production: `audit_phpcs`,
  `audit_phpstan`, `audit_complexity` and `audit_duplication`, which need
  external binaries, and `audit_testing`, which needs none.
- `audit_search_api` (needs the Search API module) and `audit_health_check`
  (the `/audit/health` endpoint).

## Installation

```bash
drush en audit_all
```

Disabling this module does NOT disable the individual audit modules.
