# Audit Code Complexity

Measures the code size and complexity of custom modules and themes and flags
Drupal anti-patterns. Development only: it is not part of `audit_all` and is
not meant for production.

## Why This Matters

Functions with high cyclomatic complexity or a low maintainability index are
hard to test and change, and anti-patterns such as service locators make code
harder to reuse and test.

## What It Checks

- **Cyclomatic Complexity** (weight 30): functions and methods above the CCN
  thresholds (`HIGH_CCN`, warning or error). Each error costs 15 points and
  each warning 5.
- **Maintainability Index** (weight 20): functions below the maintainability
  index thresholds (`LOW_MI`), computed natively per function (see
  "Maintainability Index" below). Same penalties as above.
- **Drupal Anti-Patterns** (weight 30): `SERVICE_LOCATOR` and `DIRECT_QUERY`
  (warnings, 3 points each), `HARDCODED_ID`, `DEEP_ARRAY`, `MAGIC_RENDER_KEY`
  (dynamic values in `#markup` or `#children`), `GLOBAL_VARIABLE` and
  `ERROR_SUPPRESSION` (notices, 1 point each).
- **Code Structure** (weight 20): loses 20 points for procedural-only code
  (no classes, more than 10 functions) and 10 points when comments are under
  5% of the lines.
- **Metrics Overview**, **Detailed Code Metrics** (informational): phploc
  size metrics. **Drupal API Usage** (informational): hooks, preprocess
  functions and event subscribers found in the code.

## Maintainability Index

Each function gets the SEI maintainability index, normalized to 0-100 (higher
is better) as Visual Studio does:

    MI = max(0, min(100, (171 - 5.2 ln(V) - 0.23 CC - 16.2 ln(LOC)) * 100 / 171))

- `V` is the Halstead volume `N * log2(n)` of the function body, where `N` is
  the total and `n` the distinct number of operators plus operands. Operands
  are variables, identifiers and string/number literals; operators are every
  other token (keywords, operators, `->`, `::`, `,`, `;` and the openers
  `(`, `[`, `{`). Whitespace, comments and closing brackets are ignored.
- `CC` is the cyclomatic complexity and `LOC` the source lines of code (lines
  with at least one code token) of the function body.

Default thresholds: warning below 40, error below 20. They were calibrated on
Drupal core (node, user and the Entity API, about 2,200 functions): the
median function scores 74, 40 is about the 2nd percentile (and equals the
classic SEI limit of 65 on the 0-171 scale), and 20 is below nearly all of
core. Visual Studio uses 20 as the lower bound of "good" and 10 as "low". Raise
the thresholds for a stricter audit.

## Configuration

Directories to analyze come from the main audit settings (`scan_directories`,
`exclude_patterns`, `execution_timeout`). To analyze test files, remove the
test patterns from `exclude_patterns`. Settings of this audit:

- `ccn_warning_threshold` / `ccn_error_threshold` (10 / 20).
- `mi_warning_threshold` / `mi_error_threshold` (40 / 20, scale 0-100, higher
  is better). See "Maintainability Index" below.
- `max_hotspots_display` (20): hotspots listed per section.
- `deep_array_threshold` (5): nesting level that counts as a deep array.
- `detect_service_locators`, `detect_deep_arrays`, `detect_hardcoded_ids`,
  `detect_direct_queries`, `detect_magic_render_keys`,
  `detect_global_variables`, `detect_error_suppression` (all on): switch
  each anti-pattern check on or off.
- `allow_service_locators_in_procedural` (on): do not flag `\Drupal::` calls
  in procedural files, which cannot use dependency injection: `.module`,
  `.install`, `.theme`, `.inc`, `.profile`, `.deploy.php` (deploy hooks) and
  `.post_update.php` (post updates).

## Acknowledging Findings

All findings with a file and a line (`HIGH_CCN`, `LOW_MI` and the
anti-patterns) honour inline `audit-ignore` markers and the static
`rule_overrides` setting; see the main README. A function-level finding is
reported on the line of the function declaration, so the marker goes in the
function's docblock as its last line:

```php
/**
 * Renders the section.
 *
 * audit-ignore-next-line: LOW_MI -- section content, no logic
 */
public function build(): array {
```

Acknowledged findings stay in the report as informational items and are not
counted in the factor scores nor in the summary.

## Requirements

The maintained phploc fork must be installed on the server:
`composer require --dev cmgmyr/phploc`. The original `phploc/phploc` is
abandoned and incompatible with Drupal 10 and 11; the audit reports it as a
requirement error.
