# Technical Debt and Deliberate Decisions

Context file for developers and AI assistants working on this module. It
documents known issues that are **intentionally not fixed**, the reason for
each decision, and the condition that unblocks them. Read this before
"fixing" any of the items below — they are not oversights.

Status snapshot (2026-07-02): PHPStan level 8 (with deprecation rules)
0 errors · PHPCS (Drupal + DrupalPractice) 0 errors, 0 warnings · test
suites green (unit 3419, kernel 288 with 5 deliberate skips, functional 7)
· 0 deprecated core API usages · supported core range `^10.2 || ^11 || ^12`.

## Blocked by Drupal 10 support

The module supports Drupal 10.2, which ships PHPUnit 9. Everything in this
section becomes actionable the day Drupal 10 support is dropped.

### 1. PHPUnit annotations cannot be migrated to attributes

- **Symptom**: ~3200 PHPUnit deprecation warnings — "Metadata found in
  doc-comment ... will no longer be supported in PHPUnit 12".
- **Why not fixed**: `#[DataProvider]`, `#[Group]` and `#[CoversClass]`
  attributes are not recognized by PHPUnit 9 (Drupal 10.2). Migrating would
  break every data-provider test on Drupal 10. Annotations still work on
  PHPUnit 10/11 (Drupal 11/12), so the warnings are cosmetic for now.
- **Unblock condition**: drop Drupal 10 from `core_version_requirement`,
  then migrate all annotations to attributes in one pass.

### 2. `.module` files keep `#[LegacyHook]` shims

- **Symptom**: each hook exists twice, as a `#[Hook]` method in `src/Hook`
  and as a `#[LegacyHook]` shim in a `.module` file.
- **Why not fixed**: Drupal 10 and 11.0 discover hooks only by function
  name, so the shims and the manual `Drupal\...\Hook\...` service entries
  are required there. On Drupal 11.1 and later the shims are skipped and
  the hook classes run directly; a `.module` file with only `#[LegacyHook]`
  functions raises no deprecation on Drupal 12. The Project Update Bot
  proposed a conversion in issue
  [#3595429](https://www.drupal.org/project/audit/issues/3595429).
  Score color and opacity are Twig functions
  (`src/Twig/AuditTwigExtension.php`), not preprocess hooks:
  `#[Hook('preprocess_*')]` is fatal on Drupal 11.1.0–11.1.7.
- **Unblock condition**: when the minimum core is 11.1.0 or higher (no OOP
  preprocess remains), delete
  the three `.module` files, the manual `Drupal\...\Hook\...` service
  entries and `ModuleFilesLegacyHookTest`.

## Deliberate tooling suppressions (not bugs)

### 3. `missingType.iterableValue` ignored for `*.module` / `*.install` / `*.theme` / `src/Hook/*`

- **Where**: `phpstan.neon` `ignoreErrors`.
- **Why**: genuine conflict between two standards. Drupal coder forbids
  duplicating `@param`/`@return` documentation on hook implementations,
  while PHPStan level 8 requires iterable value types in docblocks. The
  Drupal coding standard wins for hook files; PHPStan is silenced only for
  that rule and only in those files (`*.module`, `*.install`, `*.theme`,
  `src/Hook/*` and `modules/*/src/Hook/*`).

### 4. `\Drupal::` calls in `CacheAnalyzer` (~lines 1780-1810)

- **Why**: deliberate runtime introspection of the optional Redis/Memcache
  services inside try/catch blocks. The analyzer must inspect whatever
  backend the site has without declaring hard dependencies on optional
  modules. Covered by the DI ignore pattern in `phpstan.neon`.

### 5. `object` type hints in `ModulesAnalyzer` theme result builders

- **Where**: `buildActiveThemeResult()` / `buildRedundantThemeResult()`,
  with targeted `@phpstan-ignore method.notFound` comments.
- **Why**: narrowing to `\Drupal\Core\Extension\Extension` breaks the unit
  tests, which inject anonymous-class mocks (Extension is a concrete class
  that cannot be instantiated meaningfully in unit tests). Do not "fix" the
  type hints without converting those tests to kernel tests first.

### 6. Test doubles that stub external binary execution

- **Where**: `PhpcsAnalyzerTest` uses the shared
  `ConfigurablePhpcsAnalyzer` double (plus 4 anonymous classes that
  capture constructor arguments); `PhpstanAnalyzerTest` and
  `SearchApiAnalyzerTest` still use per-test anonymous classes.
- **Why**: these doubles override the protected methods that shell out to
  external binaries (phpcs, phpstan, jscpd). That is a legitimate unit-test
  pattern — converting them to kernel tests would execute real binaries.
  Do not confuse them with the database-simulation mocks, which WERE
  converted to kernel tests (see `EntityAnalyzerKernelTest`).

## Test architecture rules

- Pure PHP logic → Unit test.
- Anything touching services, entities, database or config → Kernel test.
- Route access, permissions, HTTP responses → Functional test
  (`AuditAccessTest` for access control, `AuditUiFlowsTest` for form
  submission and rendering flows).
- Kernel and Functional test classes MUST declare
  `#[RunTestsInSeparateProcesses]` (required since Drupal 11.3).
- Twig analyzer fixtures live in
  `modules/audit_twig/tests/fixtures/twig_templates/` — a stale duplicate
  at the module root was removed; do not recreate it.
- Reflection helpers (`setProtectedProperty()` / `invokeProtectedMethod()`)
  are shared via `Drupal\Tests\audit\Unit\AnalyzerReflectionTrait` — do not
  copy them into new test classes.
- Do not add per-analyzer tests for base-class behavior (`label()`,
  `description()`, `getOutputDirectory()`, default `checkRequirements()` /
  `processConfigurationValue()`): `AuditAnalyzerBaseTest` covers those
  generically. Only test what the analyzer overrides.
- Every analyzer submodule has a kernel smoke test extending
  `Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase`. It exercises the
  `create()` container wiring (which unit tests bypass via reflection
  injection), the audit checks contract and — where the analyzer does not
  shell out to binaries — a full `analyze()` cycle. New submodules must add
  one.
- PHPCS analyzer tests stub binary execution through the shared
  `Drupal\Tests\audit_phpcs\Unit\Double\ConfigurablePhpcsAnalyzer` double
  (stub map of method => value|closure) instead of per-test anonymous
  classes. A few tests that capture constructor arguments still use
  anonymous classes; that is acceptable. `PhpstanAnalyzerTest` could adopt
  the same recipe if it ever needs a cleanup.
- Prefer testing through the public API (`analyze()`,
  `buildCheckContent()`, `checkRequirements()`) over reflection on
  protected methods in NEW tests; reflection couples tests to
  implementation details. Prefer `assertSame()` over `assertEquals()` in
  new assertions.
- Analyzers use the standard EXPLICIT `create()` pattern (Drupal community
  idiom for plugins): call `parent::create()` first, then assign each
  service with `$container->get(...)`. A declarative service-map mechanism
  was tried and deliberately REVERTED — it sacrificed static verifiability
  and greppability, and reviewers expect explicit wiring. The base class
  declares the four most common properties (`configFactory`,
  `moduleHandler`, `entityTypeManager`, `database`) so analyzers assign
  but do not redeclare them; create() docblocks are plain `{@inheritdoc}`
  (types inherit from the base). The kernel smoke tests exercise every
  wiring.
- The duplication analyzer reports cross-analyzer clones for the explicit
  `create()` bodies, the `buildCheckContent()` match dispatch, result-file
  building loops and issue-item mappers. These are the deliberate
  plugin-contract idiom — 25 sibling plugins implementing the same
  interface shape with different values, exactly as Drupal core does
  across its own plugins. Do not introduce magic indirection just to
  silence jscpd.
- Code coverage cannot be measured in the default DDEV containers (no
  PCOV/Xdebug). To measure: `pecl install pcov`, then run the unit suite
  with `--coverage-text`. There is no FunctionalJavascript coverage for
  `js/audit-filters.js` for the same reason (no chromedriver service);
  add a WebDriverTestBase test if a chrome container becomes available.

## How to verify compatibility and quality

```bash
# Full test suites (DDEV: run inside the web container from the app root).
./vendor/bin/phpunit --configuration web/modules/contrib/audit/phpunit.xml.dist --testsuite unit
SIMPLETEST_DB=mysql://db:db@db/db SIMPLETEST_BASE_URL=http://localhost \
  ./vendor/bin/phpunit --configuration web/modules/contrib/audit/phpunit.xml.dist --testsuite kernel
SIMPLETEST_DB=mysql://db:db@db/db SIMPLETEST_BASE_URL=http://localhost \
  ./vendor/bin/phpunit --configuration web/modules/contrib/audit/phpunit.xml.dist --testsuite functional

# Static analysis. NOTE: the module's phpstan.neon follows the drupal.org
# GitLab CI layout (its includes expect a vendor/ directory next to the
# module) and does NOT resolve when the module is installed under
# modules/contrib. For local runs, use an equivalent config with absolute
# paths (level 8, treatPhpDocTypesAsCertain: false, scanDirectories: core,
# plus the ignoreErrors entries from phpstan.neon). Deprecation rules are
# auto-loaded by phpstan/extension-installer, so either run also detects
# deprecated core API usage.
./vendor/bin/phpstan analyse -c web/modules/contrib/audit/phpstan.neon

# Coding standards.
./vendor/bin/phpcs --standard=Drupal,DrupalPractice \
  --extensions=php,module,install,theme,inc,yml,js web/modules/contrib/audit
```

The drupal.org GitLab CI (`.gitlab-ci.yml`) opts in to previous-major
(Drupal 10), next-minor and next-major (Drupal 12) runs, so every push
validates the whole supported core range automatically.
