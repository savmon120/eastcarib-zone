# Redirect

Redirect lets site builders send old URLs to new ones. Each redirect is a `redirect` content entity (`src/Entity/Redirect.php`) with a source path and query, a destination link, a language and a status code.

## Architecture

- `redirect.repository` (`RedirectRepository`): finds the redirect for a path, query and language (`findMatchingRedirect()`), following chains and throwing `RedirectLoopException` on loops. Sources are matched by a hash of path, query and language (`Redirect::generateHash()`).
- `redirect.checker` (`RedirectChecker`): decides whether a request may be redirected (method, admin routes, maintenance mode, access).
- `redirect.request_subscriber` (`RedirectRequestSubscriber`): redirects matching requests.
- `redirect.route_normalizer_request_subscriber` (`RouteNormalizerRequestSubscriber`): redirects aliased paths to their canonical alias, when the `route_normalizer_enabled` setting is on.
- `redirect.prefix_list` (`RedirectPrefixList`): the path prefixes that have redirects, so most requests skip the database lookup.
- Hooks are OOP hook classes in `src/Hook/`. The source field has its own field type, widget and formatter (`RedirectSource*`), and `migrations/` migrates path redirects from Drupal 6 and 7.
- Submodules: `redirect_404` logs 404s (`redirect.not_found_storage`) and offers a "Fix 404 pages" UI; `redirect_domain` redirects between domains.

## Conventions

- The module supports Drupal 10.3 and later (`core_version_requirement`). Drupal 10 runs PHPUnit 9, which ignores attributes, so tests keep their `@group`, `@covers` and `@dataProvider` annotations next to the PHPUnit attributes until Drupal 10 support is dropped.
- phpcs follows core's own ruleset: CI copies `web/core/phpcs.xml.dist` into the project before running phpcs. Run phpcs locally with the same file (`cp web/core/phpcs.xml.dist .`).

## Checks

The project is set up for [ddev-drupal-contrib](https://github.com/ddev/ddev-drupal-contrib):

- `ddev phpunit <path>` (path first, e.g. `ddev phpunit web/modules/custom/<project>/tests/src/Kernel`)
- `ddev phpcs`
- `ddev phpstan` (uses the committed `phpstan.neon` and `phpstan-baseline.neon`; fix baseline entries rather than adding to them)

## Merge requests

Merge request titles are [Conventional Commits](https://www.conventionalcommits.org/) with the issue number: `<type>[(<scope>)][!]: #<issue> <description>`, e.g. `fix: #1234567 Prevent duplicate log messages`. The types are `feat`, `fix`, `docs`, `test`, `refactor`, `chore`, `ci`, `build`, `perf` and `revert`. The title becomes the merge commit's first line, and GitLab won't merge a merge request whose title doesn't match.
