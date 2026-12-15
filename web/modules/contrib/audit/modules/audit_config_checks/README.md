# Audit Config Checks

Checks that this environment matches the setup it is supposed to have, scores
it in the audit report, and shows the result where people actually look: a
block, and the Navigation bar.

## Why This Matters

Production sites drift. Caching gets disabled during an incident and never
re-enabled, error display is switched on to debug something, a development
module ships in a release. Nobody notices, because nobody opens the reports
page on a site that looks fine.

## What It Checks

Only things that are free to evaluate, so the summary can render on any page:

- **Configuration expectations**: any `config.object:key` compared against an
  expected value (aggregation, error display, cache lifetimes, third-party
  settings such as `shield` or `reroute_email`).
- **Module expectations**: modules that must be installed, and modules that
  must not be (devel, webprofiler, …).

Every check ends in one of three states, and the difference between the last
two is the point:

- **Passed** — the value matches what this environment declares.
- **Failed** — the value exists here and differs. A defect on this site.
- **Missing** — the value does not exist here (the configuration object is
  absent because its module is not installed, or the key is not defined). The
  expectation cannot be verified, which makes the expectation itself wrong on
  this environment, so it is reported in amber and scored at half weight.

Nothing here shells out or queries the database. A run costs a few
configuration reads, and the result carries the cache tags of everything it
inspected, so the block is fully cacheable and is invalidated the moment one
of those configuration objects or the module list changes.

Because the expectations live in configuration, each project and each
environment declares its own rules — for core, contrib or custom modules
alike. Aggregation must be on in production; Devel must be absent there and
present on development; a project specific custom module must stay enabled
here. The audit score, the block and the Navigation indicator all read that
same list, so they cannot disagree.

## What Ships By Default

Installing the module declares a production-shaped starting point. It is meant
to be edited, not obeyed: every project adds its own rules and drops the ones
that do not apply.

| Default | Why it ships |
|---|---|
| `system.performance:cache.page.max_age != 0` | Page caching must be on. `0` is the "no caching" option in the performance page; the actual lifetime is a project decision, so anything else passes |
| `system.performance:css.preprocess = true` | Aggregation must be on in production |
| `system.performance:js.preprocess = true` | Same |
| `system.logging:error_level = hide` | Errors must never be printed to the screen |
| Required: `page_cache`, `dynamic_page_cache`, `update` | The core caching layers a production site is expected to run, and security update notifications. BigPipe is checked by the Performance audit, where it can be declared not needed |
| Forbidden: `devel`, `devel_generate`, `devel_php`, `devel_entity_updates`, `entity_update`, `kint`, `webprofiler`, `stage_file_proxy`, `reroute_email`, `masquerade`, `shield`, `upgrade_status`, `php` | Tooling that must never reach production: `devel_php` and `php` execute arbitrary PHP, `reroute_email` swallows every outgoing mail, `masquerade` impersonates accounts, `shield` puts the site behind basic authentication |
| Forbidden: `automated_cron` | Runs cron at the end of page requests; production runs cron from crontab. Remove it from the list if the site relies on it |

Two rules of thumb behind that list, worth knowing before extending it:

- **Module rules are free.** A module that is absent is reported as absent, so
  listing one can never produce an unverifiable check. Be generous.
- **Configuration rules are not.** An expectation whose configuration object
  does not exist scores half a point, so only configuration that ships with
  core is declared by default.

Common additions that are deliberately *not* shipped, because the right value
is a project decision rather than a defect:

```
dblog.settings:row_limit = 1000
system.performance:cache.page.max_age = 21600
automated_cron.settings:interval = 10800
```

Out of reach of this mechanism, because they are not configuration: Twig
debug and null cache backends (`settings.php` and `services.yml` parameters),
and maintenance mode (State API). Twig debug is already scored by the
*Performance* analyzer. Comparisons are equality and inequality only — there
is no "greater than".

## Configuration

In the shared audit settings page, `/admin/reports/audit/settings`, under
*Config Checks Audit* — the same place every other submodule is configured
(permission: *administer audit configuration*).

Expectations are edited one per line, with `=` or `!=`:

```
system.performance:cache.page.max_age != 0
system.performance:css.preprocess = true
system.logging:error_level = hide
reroute_email.settings:enable = false
```

Use `!=` when a single value is wrong and everything else is acceptable —
"page caching is on" is exactly that: not `0`, whatever the lifetime.

The `null` literal makes an unset key a comparable state: `some.config:key =
null` demands that the key stays unset, and `some.config:key != null` demands
that it is set to something. With any other expected value, an unset key is
reported as *Missing* — there is nothing to compare.

Saving checks the text against this environment and warns — without blocking,
because an expectation may target another environment — when a line names a
configuration object that does not exist here, a key that object does not
define, a boolean compared against something that is not `true`/`false`, or
the same `object:key` twice. All four are typos far more often than
intentions, and afterwards they are invisible: they turn into an amber row
that quietly costs half a point.

Values are compared as text: `true` / `false` for booleans, `null` for an
unset key. Lines starting with `#` are comments.

Keys whose path, or any key nested in their value, looks like a secret
(password, secret, token, salt, API or private key, credential) are still
compared, but the report and the Drush output show `(hidden)` instead of the
expected and found values, and the failure message does not quote them.

A line that cannot be parsed is reported as a failed check ("Not
parseable") instead of being skipped. Findings use the codes
`CONFIG_EXPECTATION_PASSED`, `CONFIG_EXPECTATION_FAILED` and
`CONFIG_EXPECTATION_MISSING`.

## The Audit Report

The *Config checks* analyzer scores the environment at
`/admin/reports/audit/config_checks`. It lists **every** declared expectation
in one table — state, check, expected value, actual value and details — with
the row coloured green, red or amber for the three states above. Passing rows
are shown too: on an environment that is correct, seeing which checks ran is
what makes a green score trustworthy.

Every check is worth one point: green earns it in full, red earns nothing and
amber earns half.

```
score = (passed + 0.5 * missing) / (passed + failed + missing) * 100
```

So a hundred declared checks that are all amber score 50, all red score 0, and
all green score 100. A site with nothing declared scores 100: there is nothing
to violate. Keep expectations for modules a project does not install out of
its list — an unverifiable expectation costs half a point.

It also works from the command line, like every other analyzer:

```bash
drush audit:run config_checks --format=json
```

## Per-Environment Expectations

`audit_config_checks.settings` is a plain configuration object, so the usual
per-environment mechanisms apply and the expectations can differ between
environments from a single codebase:

```php
// settings.local.php on a development environment. Give each list as one
// block of text, in the same syntax the settings page uses.
$config['audit_config_checks.settings']['config_expectations'] = <<<TXT
system.performance:cache.page.max_age != 0
system.logging:error_level = verbose
TXT;
$config['audit_config_checks.settings']['required_modules'] = 'devel';
$config['audit_config_checks.settings']['forbidden_modules'] = '';
```

The syntax is Drupal's own: `cache.page.max_age` is the key path
`Config::get()` takes, and `system.performance:cache.page.max_age` is exactly
how `drush config:get` prints it. So an override is a copy of what is on
screen, and the module parses both forms — the structured one it stores, and
the text one.

**Give lists as text, not as PHP arrays.** Drupal merges an override into a
stored list index by index instead of replacing it, so

```php
// Wrong: leaves the third and fourth stored expectations in place.
$config['audit_config_checks.settings']['config_expectations'] = [
  'system.performance:cache.page.max_age != 0',
  'system.logging:error_level = verbose',
];
```

silently keeps whatever the stored list had beyond the entries given. A
string is a scalar, so it replaces the value outright — which is what
declaring a different set per environment actually means.

The same result can come from a Config Split that ships its own version of
`audit_config_checks.settings`. The checks always run against the effective
(overridden) values, which is what the block, the audit score and the Drush
command all report.

The settings section edits the *stored* configuration, not the override — an
override keeps masking whatever is saved there. When one is active, the
section says so instead of leaving you wondering why an edit changed
nothing.

## Displaying the Summary

- **Block**: place *Audit: configuration checks* in any region. It is a
  compact indicator built from the audit report's own components — the score
  circle and the error/warning counter badges of a section header — and the
  whole indicator links to the analyzer's detail page. Viewers need the
  *view audit config checks* permission; the link only appears for those who
  may also see audit results.
- **Navigation**: the block is added to the footer of the core Navigation
  bar automatically, right above Help, whichever of the two modules is
  installed last. It can be moved from the Navigation layout UI like any
  other block. Uninstalling this module removes the block from the bar
  again.
