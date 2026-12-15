# Audit Cache

Analyzes the cache backends and bins, the page cache settings and the cache
tag usage in custom code.

## Why This Matters

Drupal depends on its caches. A database-only backend, a page cache that
is off or has a very short max-age, and code that clears caches or uses
`max-age: 0` or generic list tags make pages slow and cause needless
invalidation.

## What It Checks

- **Cache Backend** (weight 35): the default backend and whether Redis or
  Memcache is installed (`DEFAULT_BACKEND_DATABASE`, `NO_FAST_BACKEND_MODULE`,
  warnings), Internal Page Cache and Dynamic Page Cache enabled
  (`PAGE_CACHE_DISABLED`, `DYNAMIC_PAGE_CACHE_DISABLED`, errors) and the
  page cache max-age (`PAGE_CACHE_MAX_AGE_ZERO` error, `PAGE_CACHE_MAX_AGE_LOW`
  warning below 3600 seconds).
- **Cache Bins** (weight 30): high-traffic bins that still use the database
  backend (`BIN_ON_DATABASE`): `cache_default`, `cache_render`,
  `cache_dynamic_page_cache`, `cache_page`, `cache_entity`, `cache_discovery`
  and `cache_data`. Bins are discovered from the container (`cache_bins`
  parameter). Each warning costs 15 points, down to 40.
- **Cache Tag Usage** (weight 35): scans custom PHP files (`php`, `module`,
  `inc`, `install`, `theme`) for patterns such as `CACHE_MAX_AGE_ZERO`,
  `PAGE_CACHE_KILL_SWITCH`, `CACHE_CLEAR_ALL`, `RENDERED_TAG_USED` (errors),
  `GENERIC_NODE_LIST_TAG`, `GENERIC_TAXONOMY_LIST_TAG`, `GENERIC_CONFIG_TAG`,
  `PERMANENT_CACHE_NO_TAGS`, `MISSING_URL_CONTEXT`, `EARLY_RENDERING`,
  `METADATA_BUBBLING_LOST`, `BLOCK_CACHE_LEAK_USER` and
  `BLOCK_CACHE_LEAK_REQUEST` (warnings), plus `MISSED_DRUPAL_STATIC` and
  `CACHE_BIN_OPPORTUNITY` (info).
- **Cache Bin Inventory**, **Cache Configuration Status** (informational): bins
  with their backend, and the status of page cache, dynamic page cache and the
  backend modules.
- **Cache Tag Invalidations** (informational): reads the `cachetags` table,
  reports table size (`CACHETAGS_TABLE_BLOAT`, `CACHETAGS_TABLE_GROWING`) and
  compares each tag's invalidation count with a stored snapshot. Tags at
  5x the average are reported as `TAG_HIGH_INVALIDATIONS` and at 20x as
  `TAG_EXCESSIVE_INVALIDATIONS`. The snapshot (state key
  `audit_cache.cachetag_snapshot`) is overwritten at most every 12 hours,
  so the first run only creates it.

## Configuration

Each section can be switched off in Audit Settings:

- Ignore cache bin analysis (`ignore_bin_analysis`, default off): skips the
  bin inventory and bin checks.
- Ignore cache backend analysis (`ignore_backend_analysis`, default off):
  skips the whole backend section, including the page cache checks.
- Accept the database cache backend (`ignore_fast_backend_warnings`, default
  off): for sites where database-only caching is intentional. The two backend
  warnings are listed as acknowledged information and do not affect the score.
  Page cache checks still run.
- Ignore cache tag usage analysis (`ignore_tag_analysis`, default off).
- Ignore cache tag invalidation analysis
  (`ignore_tag_invalidation_analysis`, default off).

The tag usage scan uses the `scan_directories` and `exclude_patterns` of the
main audit settings.

## Acknowledging Findings

- Tag usage findings honour inline `audit-ignore` markers and the static
  `rule_overrides` setting; see the main README.
- With `audit.settings:accept_environment_overrides` enabled in a development
  settings.php, a low page cache max-age that comes only from a
  configuration override is listed as acknowledged information when the
  stored value is at least 3600. See the main README.
- `page_cache`, `dynamic_page_cache`, or both `redis` and `memcache`, listed in
  `not_needed_modules` (main Audit settings) are acknowledged.
