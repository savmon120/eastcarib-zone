# Audit Twig

Analyzes Twig templates, preprocess hooks and `*.libraries.yml` files for
cache, quality and performance problems.

## Why This Matters

Poor template code can break Drupal's caching system and slow down pages.
Common mistakes are putting logic in templates that belongs in PHP, drilling
into render arrays, or rendering fields one by one without `{{ content }}`,
which stops cache metadata from bubbling and can show stale content.

## What It Checks

- **Twig Anti-Patterns** (40% of the score): problematic template code, plus
  anti-patterns in preprocess hooks (`drupal_render()`, renderer `render()`,
  debug functions), which count in the same factor. Examples:
  `KINT_IN_TWIG`, `DUMP_IN_TWIG`, `DB_QUERY_IN_TWIG`, `RENDER_ARRAY_DRILLING`,
  `T_FILTER_ON_VARIABLE`, `ATTRIBUTES_AS_STRING` (errors),
  `RAW_FILTER_FIELD_VALUE`, `RAW_FILTER_CONTENT`, `INCLUDE_WITHOUT_ISOLATION`,
  `NODE_LOAD_DEPRECATED`, `INLINE_CSS_IN_TWIG`, `INLINE_STYLE_ATTRIBUTE`
  (warnings), `MISSING_TEMPLATE_DOCUMENTATION` (notice) and
  `STATIC_SERVICE_CALL` (informational). Each error costs 15 points, each
  warning 8 and each notice 3.
- **Cache Bubbling** (30%): entity templates that print fields individually
  without rendering `{{ content }}` (`MISSING_CONTENT_RENDER`,
  `DOCUMENTED_CONTENT_NOT_USED`, `COMMENTED_CONTENT_RENDER`). Templates that
  extend, include or embed another template count as rendering `content`,
  unless `only` or `with_context = false` stops it from being passed.
- **Field Rendering Optimization** (15%): fields used in a template compared
  with the view mode configuration (`FIELD_CONFIGURED_NOT_USED`,
  `FIELD_USED_NOT_CONFIGURED`, `FIELD_EXCLUDABLE_IN_VIEWMODE`). Template names
  are mapped back to view modes (`node--page--teaser-embedded` is
  `teaser_embedded`); a view mode display is used only when it exists and is
  enabled.
- **External Libraries** (15%): CSS and JS loaded from external URLs in
  `*.libraries.yml` (`EXTERNAL_LIBRARY`).
- **Theme Suggestions** (not scored): custom theme suggestion hooks
  (`THEME_SUGGESTIONS_HOOK`).
- **Preprocess Anti-Patterns**: listed as its own section; its findings are
  counted in the Twig Anti-Patterns factor above.

## Configuration

Templates are found with the general **Directories to scan** and **Exclude
patterns** settings (`audit.settings:scan_directories`, `exclude_patterns`).

Each analysis can be turned off in `audit_twig.settings` (all default to
`false`). A skipped analysis does not affect the score.

- **Ignore cache bubbling analysis** (`ignore_cache_analysis`)
- **Ignore anti-patterns analysis** (`ignore_anti_patterns`)
- **Ignore field synchronization analysis** (`ignore_field_sync`)
- **Ignore theme suggestions analysis** (`ignore_theme_suggestions`)
- **Ignore preprocess anti-patterns analysis**
  (`ignore_preprocess_analysis`)
- **Ignore external libraries analysis** (`ignore_external_libraries`)

Rule overrides (`audit.settings:rule_overrides`) can change the severity of a
finding code or disable it, per path. See the main README.

## Acknowledging Findings

All Twig findings (anti-patterns, cache bubbling, field sync, preprocess and
external libraries) honour inline `audit-ignore` markers, for example
`{# audit-ignore-next-line: INLINE_STYLE_ATTRIBUTE -- width set at runtime. #}`
in templates, or `// audit-ignore: CODE` in PHP and `# audit-ignore-file: CODE`
in YAML. Acknowledged findings stay listed as information and do not lower the
score. See "Acknowledging Findings in Code" in the main README.
