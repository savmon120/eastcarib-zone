# Audit i18n

Analyzes the multilingual setup of a site: modules, interface translation
coverage and hreflang tags.

## Why This Matters

An incomplete multilingual setup shows untranslated text to visitors and
leaves search engines unable to tell which page belongs to which language.

## What It Checks

A site with a single language is reported as `MONOLINGUAL_SITE` and scores
100 on every factor. Otherwise:

- **Multilingual Modules** (scored, 40%): the required core modules Language,
  Interface Translation (`locale`), Content Translation and Configuration
  Translation. Each missing one raises `MISSING_REQUIRED_MODULE` (warning) and
  costs 25 points. Missing recommended modules (Drush Language) only raise
  `MISSING_RECOMMENDED_MODULE` (notice) and do not affect the score.
- **Translation Coverage** (scored, 40%): percentage of source strings with a
  translation, per language, when `locale` is enabled. English is skipped
  unless "translate English" is on in the locale settings; the default
  language is measured. A language at or above the minimum counts as 100%,
  one below it counts with its real percentage. Finding `TRANSLATION_COVERAGE`
  is a notice at or above the minimum, a warning up to 10 points below it and
  an error beyond that.
- **Hreflang SEO** (scored, 20%, only when the SEO option is on): score by
  implementation found: Hreflang module or Metatag: Hreflang `HREFLANG_OK` /
  `HREFLANG_METATAG` (100); only core Content Translation on translatable
  bundles `HREFLANG_CORE` (90: no x-default tag and no hreflang on pages that
  are not content entities, such as Views pages, user login and registration
  or custom routes; acknowledged and 100 when `accept_core_hreflang` is on);
  Metatag without its hreflang submodule `HREFLANG_METATAG_MISSING` (50,
  warning); nothing `HREFLANG_MISSING` (0, error). `HREFLANG_DUPLICATE`
  (warning) is raised when
  two implementations print tags for the same pages (core with the Hreflang
  module unless it defers to Content Translation, or Hreflang with Metatag:
  Hreflang).
- **Configured Languages** (informational): the list of languages.

## Configuration

- **Minimum translation percentage** (`min_translation_percentage`, default
  `80`): coverage required per language before it is flagged.
- **Analyze multilingual SEO configuration** (`check_multilingual_seo`,
  default on): turns the hreflang check and its score factor on or off.
- **Core hreflang is enough for this site** (`accept_core_hreflang`, default
  off): for sites that do not want an hreflang module. `HREFLANG_CORE` stays
  in the report as acknowledged information and the Hreflang SEO factor
  scores 100. No other hreflang finding is affected.
- Multilingual modules listed in `not_needed_modules` (main Audit settings)
  are acknowledged and left out of the Multilingual Modules factor.

## Requirements

- Interface translation coverage needs the core `locale` module; without it
  that section is empty.
