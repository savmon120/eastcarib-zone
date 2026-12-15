# Audit Performance

Analyzes caching and production performance settings, the cache modules in
use, and cache and performance anti-patterns in custom code.

## Why This Matters

Caching is the largest single factor in Drupal page speed. Disabled
aggregation, a short page cache, debug settings left on and cache-busting code
make pages slow, expose internals and defeat the cache for every visitor.

## What It Checks

Five weighted score factors:

- **System Configuration** (25%): CSS and JS aggregation off
  (`CSS_AGGREGATION_DISABLED`, `JS_AGGREGATION_DISABLED`, errors), page cache
  max-age off or below the recommended value (`PAGE_CACHE_DISABLED`,
  `PAGE_CACHE_BELOW_RECOMMENDED`, errors), Fast 404 not configured
  (`FAST_404_DISABLED`, warning), CSS/JS compression off (`GZIP_DISABLED`,
  notice, not scored). The `css.compress`/`js.compress` and older `gzip` keys
  are both read.
- **Production Settings** (20%): error messages shown to users
  (`ERROR_DISPLAY_VISIBLE`, error), Twig debug on (`TWIG_DEBUG_ENABLED`,
  error), Twig auto-reload on (`TWIG_AUTO_RELOAD_ENABLED`, warning), and the
  modules Devel, Kint (warnings) and Webprofiler (error).
- **Code Analysis** (20%): regex checks on PHP and Twig files of the scan
  directories. Cache problems (`CACHE_MAX_AGE_ZERO`, `PAGE_CACHE_KILL_SWITCH`,
  generic list tags such as `GENERIC_NODE_LIST_TAG`, `RENDERED_TAG_USED`,
  `PERMANENT_CACHE_NO_TAGS`, missing cache metadata...) and debug code
  (`DEBUG_*`, `TWIG_DEBUG_*`). These are heuristics: cache metadata bubbles up,
  so review each finding in context. `max-age` 0 in a controller that only
  serves administration routes is a notice.
- **Performance Anti-Patterns** (20%): `SAVE_IN_LOOP`, `QUERY_NO_RANGE`,
  `LOAD_MULTIPLE_ALL`, `QUERY_IN_PREPROCESS`, `MISSING_ACCESS_CHECK`,
  deprecated D7-style loaders, remote file calls when S3 is enabled, and
  YAML-based checks such as `VIEWS_NO_CACHE` and `USER_CACHE_CONTEXT_BROAD`.
- **Cache Modules** (15%): required modules missing lower the score (80 points
  for required ones, up to 20 for the optional ones). Page Cache, Dynamic Page
  Cache, BigPipe and BigPipe Sessionless are checked depending on the user
  type (anonymous, registered or mixed).

Per-finding penalties: production settings 25 per error and 10 per warning;
configuration 33 and 15; code 10 and 3; anti-patterns 15 and 5.
Findings on site-level settings say when the value comes from a `settings.php`
override. Informational sections (not scored): production settings status,
system configuration status and cache modules status.

## Configuration

- **Minimum page cache lifetime** (`recommended_cache_max_age`, default
  `21600`, seconds): a page cache max-age below this raises
  `PAGE_CACHE_BELOW_RECOMMENDED`.

The directories to scan and the exclude patterns come from the main Audit
settings.

## Acknowledging Findings

- Inline `audit-ignore` markers in PHP and Twig files and the main
  `rule_overrides` setting apply to the code and anti-pattern findings.
- `accept_environment_overrides` (main Audit setting, meant for the
  development environment's `settings.php`): findings caused by a value
  overridden only in that environment (error level, CSS/JS aggregation,
  compression, page cache max-age, Twig debug and auto-reload) are
  acknowledged when the stored or shared value is production-safe.
- Devel, Kint and Webprofiler listed in `allowed_modules` (main Audit
  settings) are acknowledged.
- Cache modules listed in `not_needed_modules` (main Audit settings) are
  acknowledged and left out of the Cache Modules factor; this is the only
  way to accept a missing `big_pipe` on a registered or mixed site.
- See the main README for the syntax of all three.

## Requirements

- Depends on `audit:audit` and `audit:audit_modules`.
