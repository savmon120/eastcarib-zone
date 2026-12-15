# Audit: Deprecations [DEV ONLY]

Reports deprecated code in the custom modules and themes: deprecated Drupal
core and contrib APIs, deprecated library APIs, deprecated PHP functions and
classes, and (with Upgrade Status) deprecated templates, libraries, routes,
CSS and views config. Each finding says whether Rector can fix it and with
which command.

This is the only place of the Audit module that reports deprecated code. The
PHPStan audit does not report, score or configure deprecations.

The audit never modifies code. It is meant for development and CI: it runs
PHPStan, and optionally Rector, on every run, which is resource-intensive.

## Requirements

Required:

- `phpstan/phpstan`, `phpstan/extension-installer`, `mglaman/phpstan-drupal`
  and `phpstan/phpstan-deprecation-rules`.

```bash
composer require --dev phpstan/phpstan phpstan/extension-installer \
  mglaman/phpstan-drupal phpstan/phpstan-deprecation-rules
```

When PHPStan is not installed, or one of the packages is missing, the audit
reports one error item and scores 0. The audit module stays usable.

Optional (reported in the "Tool coverage" section and in the `stats` key of
the result, never as an unmet requirement):

- **Rector** with `palantirnet/drupal-rector`: marks the findings it can fix
  and adds findings for the changes it proposes that PHPStan does not report.
  `composer require --dev palantirnet/drupal-rector`
- **Upgrade Status** (`drupal/upgrade_status`, enabled): adds the findings of
  its Twig, library, route, CSS and config analyzers. These findings are
  informational and do not affect the score.

## Usage

```bash
drush en audit_deprecations
drush audit:run deprecations --format=json
drush audit:run deprecations --filter="module:my_module" --format=json
```

The Drush JSON has a top-level `stats` key with the status of each tool:

```
stats.phpstan.status         ok | not_installed | missing_packages | failed
stats.rector.status          ok | not_installed | failed | timeout
stats.upgrade_status.status  ok | not_enabled | failed
```

Check `stats.rector.status` before trusting that no finding is fixable.

## Findings

Every finding of the first three sections has the same `details`: `file`
(relative to the docroot), `line`, `source` (`phpstan`, `rector` or
`upgrade_status`), `identifier`, `message`, `project`, `deprecated_in`,
`removed_in`, `replacement`, `auto_fixable`, `rector_rules`, `fix_command`,
`category`, and `module` / `module_type` when known.

| Code | Meaning |
|------|---------|
| `DRUPAL_DEPRECATION` | Deprecated Drupal core API. Severity `error` when it is removed in the next major version of the installed core. |
| `LIBRARY_DEPRECATION` | Deprecated API of a contrib module or a library. |
| `PHP_DEPRECATION` | Deprecated PHP-internal function or class. Rector cannot fix these. |
| `ASSET_DEPRECATION` | Deprecated template, library, route, CSS or config (Upgrade Status). |
| `ASSET_DEPRECATION_NOTE` | Note of an Upgrade Status analyzer; informational. |

Scoring: two factors, Drupal and library deprecations (65%) and PHP
deprecations (35%). Each is `100 - (findings / analyzed files * 100) * 2.5`.

## Fixing with Rector

`fix_command` is a complete shell command, with absolute paths. It changes to
the Composer project root first, because Rector fails from any other working
directory. It applies **every** Rector change in that file, not only the one
of the finding: review the diff in the "Rector fixes" section first. The rules
that apply to the file are in `rector_rules`; Rector reports them per file, not
per line.

The shipped `rector.php`:

- loads the drupal-rector sets of Drupal 10 up to the installed major version;
- disables the backward-compatibility wrappers, so a fix uses the newest API of
  the installed core. Code that must keep supporting several Drupal versions
  (this module supports ^10.3) must be fixed with the project's own Rector
  configuration instead;
- does not call `importNames()`, so import-only changes are not reported;
- receives the exclude patterns of the audit settings through the environment.

## Suppressing a finding

PHPStan findings are suppressed with the PHPStan ignore comment, using the
`identifier` of the finding:

```php
// @phpstan-ignore function.deprecated
hide($element);
```

### Backward-compatibility branches

Code that must keep supporting an older Drupal version keeps the deprecated
API on purpose, for example:

```php
if (class_exists(RequirementSeverity::class)) {
  $severity = RequirementSeverity::OK;
}
else {
  // audit-ignore: DRUPAL_DEPRECATION -- Required on Drupal < 11.2.
  $severity = REQUIREMENT_OK;
}
```

Rector proposes replacing the else-branch, so the audit reports it. Acknowledge
such a finding with the inline `audit-ignore` marker of the Audit module (the
same one the Security, Cache, Twig and Performance audits use), written in a
comment on the reported line or on the line above it:

- `audit-ignore: CODE -- reason` covers its own line and the next one;
- `audit-ignore-next-line: CODE -- reason` covers the next line only;
- `audit-ignore-file: CODE -- reason` covers the whole file.

`CODE` is the finding code shown in the report (`DRUPAL_DEPRECATION`,
`LIBRARY_DEPRECATION`, `PHP_DEPRECATION`); several codes are separated by
commas. The finding stays in the report as informational ("acknowledged", with
the reason) and no longer counts towards the summary or the score. It applies
to PHPStan findings and to Rector-only findings alike; a Rector-only finding is
reported on the first line of the change Rector proposes. The "Rule overrides"
setting of the Audit module (`audit.settings:rule_overrides`) also applies to
the findings of this audit.

## Settings

`audit_deprecations.settings:php_version`: the target PHP version as
`major.minor` (for example `8.4`). Empty means the PHP version of the server.
Which paths are scanned and which are excluded comes from the `audit.settings`
scan directories and exclude patterns.

## Limitations

- Rector-to-PHPStan matching is a heuristic. A PHPStan finding is marked
  fixable when its line is inside a Rector change, or up to 3 lines before one
  whose own removed lines contain the short name of the deprecated symbol as a
  whole word. When PHPStan reports a
  line after the end of a change, the same deprecation appears twice (once from
  PHPStan, once from Rector) until the fix is applied.
- Changes that Rector proposes and PHPStan does not report are scored as
  warnings, although nothing proves each Rector rule is a formal deprecation.
- A message is a deprecation when its PHPStan identifier contains
  "deprecat" (plus the plugin annotation `context` key rule); only a message
  without an identifier is decided by its text. A PHPStan report with a
  report-level error (for example an internal error) fails the analysis
  instead of being reported as clean.
- "Use of constant X is deprecated." is `PHP_DEPRECATION` when X is defined by
  PHP and is not a user constant (`FILTER_SANITIZE_STRING`).
- Deprecations of the PHP syntax (for example implicitly nullable parameters)
  are found by the PHPStan level rules, which this audit does not enable.
- PHP-internal detection never autoloads code. A function of a PHP extension
  that is not loaded in the web server is reported as `LIBRARY_DEPRECATION`
  instead of `PHP_DEPRECATION`.
- Rector runs once per audit, on all scan directories, with the execution
  timeout of the audit settings. On a large codebase the first run, without
  Rector's cache, can time out: `stats.rector.status` is then `timeout` and the
  PHPStan findings are reported without fix information. Increase the timeout
  in the audit settings.
- There is no cap on the number of findings.
