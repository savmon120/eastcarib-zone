# Audit SEO

Analyzes SEO modules, Pathauto URL patterns, image alt text and robots.txt.

## Why This Matters

Without proper SEO setup, search engines can't effectively index your site.
Missing URL patterns, images without alt text and a robots.txt that blocks
important paths cost organic traffic and rankings.

## What It Checks

- **Essential SEO Modules** (40% of the score): Metatag, Pathauto, Simple XML
  Sitemap and Redirect. Each missing module is an error
  (`ESSENTIAL_MODULE_MISSING`, `PATHAUTO_NOT_INSTALLED`).
- **URL Pattern Issues** (30%): content, taxonomy, media and user bundles
  without a Pathauto pattern (`PATHAUTO_PATTERN_MISSING`) or with a pattern
  that does not cover every site language (`PATHAUTO_LANGUAGE_MISSING`). The
  score is the share of bundles that are fully configured.
- **Image Field Issues** (15%): image fields with alt text disabled
  (`IMAGE_ALT_DISABLED`). The score uses the alt text only; a disabled title
  (`IMAGE_TITLE_DISABLED`) is informational.
- **Robots.txt Issues** (15%): reads `robots.txt` from the docroot or its
  parent. A missing file is an error (`ROBOTS_NOT_FOUND`, score 50). Other
  findings: no `User-agent` (`ROBOTS_NO_USER_AGENT`), no `Sitemap` line
  (`ROBOTS_NO_SITEMAP`), important paths blocked (`ROBOTS_BLOCKING_IMPORTANT`,
  an error when `/` is blocked, otherwise a warning) and admin paths not
  blocked (`ROBOTS_ADMIN_NOT_BLOCKED`, notice). Each error costs 25 points
  and each warning 15.
- **Informational sections** (not scored): SEO Modules Status (essential and
  recommended modules: Schema.org Metatag, Metatag Open Graph, Metatag Twitter
  Cards, Easy Breadcrumb), URL Patterns Overview, Image Fields Overview and
  Robots.txt Analysis.

## Configuration

All settings live in `audit_seo.settings` and default to `false`. A checked
box turns the check off on purpose: it is reported as informational
(`PATHAUTO_IGNORED` for Pathauto) and does not affect the score.

- **Ignore Simple XML Sitemap module check** (`ignore_simple_sitemap`): for
  sites with another sitemap solution.
- **Ignore sitemap reference in robots.txt** (`ignore_robots_sitemap`): skips
  `ROBOTS_NO_SITEMAP`.
- **Ignore Metatag module check** (`ignore_metatag`).
- **Ignore Redirect module check** (`ignore_redirect`): the Modules audit
  follows it for its Redirect recommendation.
- **Ignore Pathauto** (`ignore_pathauto`): skips both the module check and
  all pattern checks.
- **Ignore Pathauto by entity type** (`ignore_pathauto_node`,
  `ignore_pathauto_taxonomy_term`, `ignore_pathauto_user`,
  `ignore_pathauto_media`): skips the pattern checks for one entity type.
  Only applies when `ignore_pathauto` is off.

Modules listed in `not_needed_modules` (main Audit settings) are
acknowledged instead of skipped: the finding stays in the report as
information and the module is left out of the Essential Modules factor; a
not-needed Pathauto scores the URL Structure factor 100.
