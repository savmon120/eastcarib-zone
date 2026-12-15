# Audit Health Check

Exposes `/audit/health` for uptime monitors and load balancers. It answers
`200 OK` while every enabled check passes and `503 FAIL` otherwise, so a
monitor can alert as soon as a production environment breaks or drifts from
the setup it is supposed to have.

Enabling the module creates the endpoint; uninstalling it removes it. It is
not part of Audit: All, because it adds a URL that must be configured.

## Configuration

In the shared audit settings page, `/admin/reports/audit/settings`, under
*Health check endpoint* (permission: *administer audit configuration*). The
section shows the full URL to give to the monitor.

- **Secret**: required, and generated when the module is installed. Requests
  must pass it as `?secret=...`; without it the endpoint answers `404`, as if
  it did not exist. The endpoint is never public, because its answer tells
  which checks fail. At least 16 letters,
  digits, hyphens or underscores.
- **Minimum score of each audit**: the check fails when the audit scores
  lower. Leave a score empty to leave that audit out.
- **Database, cron, files and cache checks**: each can be turned off; cron
  takes the maximum number of hours since its last run.
- **Show the time the answer was generated**: on by default.
- **Show the result of every check**: off by default. Turn it on to find out
  what fails.

## Checks

Every check is run on every request, so they all cost next to nothing:

| Check | Fails when |
|---|---|
| `config_checks` | The *Config Checks Audit* scores below its minimum (100 by default: any failing or unverifiable check). It only reads configuration and the module list. Other audits are not supported yet. |
| `database` | The database does not answer a trivial query. A page can be served from Redis without the database, so a successful request alone does not prove it works. |
| `cron` | Cron never ran, or not for longer than the maximum (24 hours by default). |
| `files` | The public files directory, or the private one when it is configured, is not writable. |
| `cache` | The default cache backend cannot store and return a small entry, for example an unreachable Redis or Memcache server. |

## Responses

`200 OK` or `503 FAIL`, in plain text. By default it is followed by the time
the answer was generated (ISO 8601, UTC):

```
OK
2026-10-14T15:02:11+00:00
```

With *Show the result of every check*, one line per enabled check follows:

```
FAIL
2026-10-14T15:02:11+00:00
config_checks: FAIL (score 79, minimum 100)
database: OK
cron: OK (last run 2 h ago, maximum 24 h)
files: OK
cache: OK
```

- The lines say which check fails, never which setting or module is wrong;
  the audit report does.
- If the time does not change between requests, a CDN or proxy in front of
  the site is caching the answer.
- Keeps answering in maintenance mode, which is not configuration, so a load
  balancer does not drop every instance during a deployment.
- Never redirected by the Redirect module's route normalizer, since many
  monitors do not follow redirects.
- Never cached: the route is excluded from the page cache, the response from
  the dynamic page cache, and external caches get `Cache-Control: no-store`.
  A cached answer would hide changes made in `settings.php`, which invalidate
  no cache tag, and a monitor must reach Drupal itself.

## Per-Environment Settings

Like any configuration, the settings can be overridden per environment, for
example to require a stricter score in production:

```php
$config['audit_health_check.settings']['min_scores']['config_checks'] = 100;
```

Settings defined in settings.php are shown on the settings page as defined
there and are not saved with the form, so the stored and exported
configuration does not receive them. The secret is never shown on the page
when it is overridden, which makes settings.php the place to keep it out of
the exported configuration:

```php
$config['audit_health_check.settings']['secret'] = 'a-long-random-string';
```
