# Audit Code Duplication

Detects duplicated code blocks (copy-paste clones) in custom modules and
themes with [jscpd](https://github.com/kucherenko/jscpd). Development only:
it is not part of `audit_all` and is not meant for production.

## Why This Matters

Copied code has to be fixed and changed in every copy. Clones show where a
shared service, trait, template or component would remove the repetition.

## What It Checks

- **Duplicated Code Clones**: each clone pair with both locations, line count
  and token count (`DUPLICATED_CODE`). A clone of at least twice the minimum
  lines is a warning, smaller ones are notices. If jscpd fails, the audit
  reports `JSCPD_ERROR`.
- **Score** (single factor, weight 100): computed from the global duplication
  percentage, not from the number of findings. Up to 3% stays at 90 or more,
  10% is about 70, 20% about 50, and 50% or more falls below 20.
- **Duplication by Language**, **Analysis Overview** (informational):
  per-language percentages, paths scanned, tool version.

Supported formats: PHP (`.php`, `.phtml`, `.module`, `.install`, `.theme`,
`.inc`, `.profile`, `.engine`), Twig, JavaScript and CSS. Files matching the
main `exclude_patterns` setting are skipped; its defaults include the test
patterns.

## Configuration

Scan directories, exclude patterns and the execution timeout come from the
main audit settings (`scan_directories`, `exclude_patterns`,
`execution_timeout`). Settings of this audit:

- `min_lines` (default 5): minimum consecutive lines of a clone.
- `min_tokens` (default 50): minimum tokens of a clone.
- `format_php`, `format_twig`, `format_javascript`, `format_css` (all on):
  formats to scan.
- `max_clones_display` (default 50): clone pairs listed in the report. It does
  not change the score.

## Requirements

jscpd is an npm package, not a Composer one. It is found in `vendor/bin` or on
the `PATH`:

```bash
ddev exec npm install -g jscpd   # with DDEV
npm install -g jscpd             # without DDEV
```

With DDEV the global install lives in the web container and is lost when the
container is rebuilt (`ddev delete`, `ddev debug rebuild`, a major DDEV
upgrade); run the command again. Check it with `jscpd --version`.
