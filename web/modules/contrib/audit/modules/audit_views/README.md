# Audit Views

Analyzes View displays for cache configuration, relationships, anonymous
access and Search API rendering.

## Why This Matters

Views without caching can cause severe performance problems on high-traffic
pages, views with many relationships are slow, and administration views open
to anonymous users are a security risk.

## What It Checks

Findings are per view display (`VIEW_DISPLAY`). Frontend displays count fully
and administration displays (all paths under `/admin`) count half. Displays
of views excluded in the settings are left out of the matching factor.

- **Cache Configuration** (35% of the score): displays with no cache
  (`NO_CACHE`) or a results or output lifespan below 5 minutes
  (`LOW_CACHE_TIME`).
- **Cache Tags** (15%): tag-based caches that use generic list tags such as
  `node_list` or `taxonomy_term_list`, which invalidate too often.
- **Relationships** (10%): displays with more relationships than the
  threshold.
- **Anonymous Access** (10%): administration displays that anonymous users can
  reach (`ANON_ACCESS_ADMIN`), and displays with no access restriction
  (`ANON_ACCESS_UNRESTRICTED`). Each administration display costs 25 points.
  A route added by another module that protects the page, or an attachment
  whose host displays are protected, counts as protected.
- **Search API Rendering** (20%, only when Search API is enabled): views that
  render fields from the database instead of the index
  (`SEARCHAPI_MYSQL_RENDER`). A warning costs 10 points.
- **Search API Cache** (10%, only when Search API is enabled): views without
  facets that have no cache (`SEARCHAPI_CACHE`).
- **View Displays Overview** and **Search API Cache Overview** (not scored):
  complete listings with cache configuration and render modes.

The master display of an administration view is listed without findings and
left out of the statistics when other displays are enabled.

## Configuration

Settings are in `audit_views.settings`.

- **Relationships warning threshold** (`relationships_threshold`, default:
  3): relationships per display above which a warning is shown.
- **Exclude disabled views** (`exclude_disabled_views`, default: on): ignore
  disabled views entirely. When off they are audited and flagged as disabled.
- **Views excluded from cache audit** (`cache_excluded_views`, default:
  `watchdog` and `redirect_404`): machine names, one per line, that
  intentionally have no cache and do not affect the cache factors.
- **Views excluded from anonymous access audit** (`access_excluded_views`,
  default: `media_library`): machine names, one per line, whose access is
  enforced by other means.
- **Ignore Search API MySQL rendering warnings**
  (`ignore_searchapi_mysql_warnings`, default: off; shown only with Search
  API): lists those findings as acknowledged information. They do not
  lower the Search API Rendering factor.

## Requirements

The core Views module. The Search API factors need the Search API module.
