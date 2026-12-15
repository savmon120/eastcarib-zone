# Audit Security

Detects security configuration errors and source-level vulnerability patterns
in custom code.

## Why This Matters

Open registration, dangerous permissions, unsafe text formats or a missing
trusted host list are among the most common ways a Drupal site gets
compromised. Insecure patterns in custom code (`unserialize()`, unescaped
markup, open routes) are not caught by any configuration screen.

## What It Checks

All sections below affect the score. The weight is the share of the total.

- **Static Code Security** (22): scans custom PHP, `.module`, `.inc`, `.theme`
  and `*.routing.yml` files with the rules in `rules/static_security_rules.yml`.
  Rules are grouped as code injection (`INSECURE_UNSERIALIZE`,
  `DANGEROUS_EXEC`, `EVAL_USAGE`), SQL injection (`CONCATENATED_QUERY`,
  `DIRECT_GET_POST_IN_QUERY`), XSS (`RENDER_ARRAY_MARKUP_XSS`,
  `T_FUNCTION_XSS`), access control (`ROUTE_ACCESS_TRUE`,
  `CUSTOM_ROUTE_ACCESS`) and unsafe practices (`FORM_TOKEN_DISABLED`,
  `HTTP_CLIENT_NO_VERIFY`, `SESSION_DIRECT_ACCESS`, and others). Each error
  costs 30 points, each warning 12 and each notice 4. The rules are
  heuristic: review each finding in context.
- **Administrative Permissions** (12): permissions flagged `restrict access`
  granted to untrusted roles (`ADMIN_PERMISSIONS`).
- **File System Security** (12): private file path missing or inside the
  webroot, public files `.htaccess` missing, writable or modified, writable
  `settings.php`, backup copies of files in the site directory (`*~`, `.bak`,
  `.orig`, `.swp`), and a `vendor` directory inside the webroot
  (`FILE_SYSTEM`).
- **Text Formats** (10): formats open to untrusted roles with no HTML
  filtering or with unsafe tags allowed, such as `script`, `iframe` or
  `object` (`INPUT_FORMATS`). Webform's `webform_default` format is skipped
  while the Webform module is enabled, because Webform disables it outside
  its own HTML editor.
- **Security Headers** (8): `X-Frame-Options`, `X-Content-Type-Options`,
  `Content-Security-Policy` and `Strict-Transport-Security` in a request to
  the site (`MISSING_SECURITY_HEADER`).
- **Upload Security** (7): file and image fields that allow executable,
  script, HTML, SVG or XML extensions (`UPLOAD_EXTENSIONS`).
- **Trusted Hosts** (7): `trusted_host_patterns` missing or accepting any
  host such as `.*` (`TRUSTED_HOSTS`).
- **Views Access Control** (6): View displays with no access control
  (`VIEWS_ACCESS`). Routes that other modules protect and views listed in the
  Views audit setting `access_excluded_views` are treated as protected.
- **Error Reporting** (6): error messages shown to users
  (`ERROR_REPORTING`).
- **Account Creation** (5): visitors can register without administrator
  approval (`OPEN_REGISTRATION`; `REGISTRATION_WITH_APPROVAL` is
  informational).
- **Admin Account** (5): UID 1 is active (`ADMIN_USER_ACTIVE`) or has an
  obvious name such as `admin` (`ADMIN_USER_OBVIOUS`). Passes when the super
  user is disabled with the `security.enable_super_user` container parameter.

Notes:

- The headers check makes a request to the site itself. On a web request it
  runs only when `trusted_host_patterns` is set and does not accept any host;
  from Drush it needs `--uri`. When it cannot run it is reported as
  `HEADERS_CHECK_SKIPPED` and left out of the score.
- An unreadable directory in the scan paths is skipped and reported as a
  notice (`UNREADABLE_DIRECTORY`) instead of stopping the audit.
- A writable `settings.php` is a warning, not an error, when
  `skip_permissions_hardening` is set.

## Configuration

- **Trusted roles** (`audit_security.settings:trusted_roles`, default: none,
  so the roles marked as administrator in Drupal are pre-selected in the
  form): roles not checked for dangerous permissions or unsafe text formats.
  Roles with Drupal's "Administrator role" flag are always trusted.
- **Accepted findings** (`audit_security.settings:accepted_findings`,
  default: none): `OPEN_REGISTRATION` and `ADMIN_USER_ACTIVE` can be accepted
  on purpose. An accepted finding stays in the report as acknowledged
  information and is left out of the summary and the score.
  `ADMIN_USER_OBVIOUS` and `REGISTRATION_WITH_APPROVAL` are unaffected.
  Example: `$config['audit_security.settings']['accepted_findings'] =
  ['OPEN_REGISTRATION'];`.
- **Scan directories** and **exclude patterns** (`audit.settings:
  scan_directories`, `exclude_patterns`): where the static code scan looks.
  Defaults are `web/modules/custom` and `web/themes/custom`; tests,
  `node_modules/`, `*.js` and `*.css` are excluded, and so is the audit module
  itself, whose rule definitions would match their own rules. Only paths
  inside the project are used.
- **Static rule overrides** (`audit.settings:rule_overrides`): disable a
  static rule or change its severity, optionally per path. See the main
  README.
- **Accept environment overrides**
  (`audit.settings:accept_environment_overrides`): meant for the development
  environment's `settings.php`:
  `$config['audit.settings']['accept_environment_overrides'] = TRUE;`. An
  error level overridden there (for example by DDEV) is accepted when the
  stored value hides errors. See the main README.

## Acknowledging Findings

Static code findings honour inline `audit-ignore`, `audit-ignore-next-line`
and `audit-ignore-file` markers with the finding code and an optional reason;
they stay in the report as informational and do not affect the score. See
"Acknowledging Findings in Code" in the main README.
