# Audit PHPCS

Runs PHP CodeSniffer with the Drupal and DrupalPractice coding standards on
custom code. Development use only.

## Why This Matters

Code that follows the Drupal coding standards is easier to read, review and
maintain, and the DrupalPractice sniffs catch common API misuse. Running
PHPCS can be resource-intensive, so enable this module on development or CI
environments, not on production.

## What It Checks

- **Coding Standards** (scored, 100%): every violation reported by `phpcs` for
  the files in the scan directories (`PHPCS_VIOLATION` findings; PHPCS errors
  and warnings are separate severities). Errors weigh double. The score is
  100 minus 2.5 times the weighted violations per analyzed file, as a
  percentage (minimum 0). Only files PHPCS really analyzes are counted.
- **Analysis Summary** (informational): files analyzed, settings used and most
  common violations, with how many are auto-fixable by `phpcbf`.
- **Project Configuration** (informational): reports a `phpcs.xml` or
  `phpcs.xml.dist` committed in the project and the rulesets it references.
  It is not used for the run, which always enforces Drupal and DrupalPractice.

A run that fails (timeout, memory, unreadable configuration, binary error) is
reported as `PHPCS_ANALYSIS_FAILED` instead of a perfect score. Other states:
`PHPCS_NOT_INSTALLED`, `DRUPAL_STANDARDS_NOT_INSTALLED`,
`INCOMPATIBLE_CODER_VERSION` and `NO_CUSTOM_CODE`.

## Configuration

- **File extensions to analyze** (`extensions`, default
  `php,module,inc,install,test,profile,theme,info,txt,yml`): Markdown is left
  out on purpose.
- **Minimum severity level** (`min_severity`, default `5`): 1 reports
  everything, higher values only the most serious issues.
- **Ignore warnings** (`ignore_warnings`, default off): report only errors.
- **Exclude specific rules** (`excluded_sniffs`, default none): sniffs to skip,
  such as `Drupal.Commenting.FunctionComment` or `Drupal.Files.LineLength`.
- **Parallel processes** (`parallel`, default `4`, 1 to 20) and **Enable
  caching** (`use_cache`, default on): speed. The cache lives in a private
  temporary directory.
- **Maximum violations to display** (`max_violations_display`, default
  `2000`, 0 is unlimited), **Report width** (`report_width`, default `120`) and
  **Show sniff codes** (`show_sniff_codes`, default on).
- Binary location, settings.php only (not in the form, so a configuration
  change cannot make the server run another program):
  `$settings['audit_phpcs_binary_path'] = '/path/to/phpcs';` and
  `$settings['audit_phpcbf_binary_path'] = '/path/to/phpcbf';`. Without them
  the binaries are found through `config.bin-dir` of `composer.json` and the
  usual `vendor/bin/` and `bin/` locations.

The directories to scan, the exclude patterns (default `*Test.php`,
`*TestBase.php`, `tests/`, `node_modules/`, `*.js`, `*.css`) and the execution
timeout come from the main Audit settings.

## Requirements

- `phpcs` and the `drupal/coder` package (Drupal and DrupalPractice
  standards registered). `phpcbf` is optional; without it auto-fix is not
  offered.
- Update 10002 moved the former `phpcs_binary_path` and `phpcbf_binary_path`
  configuration values to the settings.php keys above.
