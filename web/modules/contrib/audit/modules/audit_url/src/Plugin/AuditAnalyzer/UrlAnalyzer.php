<?php

declare(strict_types=1);

namespace Drupal\audit_url\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Component\Utility\Html;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes URL aliases and redirects.
 *
 * Coverage depends on which modules are enabled: the redirect group runs
 * when the redirect module is present, the alias group when path_alias is
 * present, and the cross-cutting alias↔redirect conflict check only when
 * both are. Sub-score weights are renormalized at runtime so the analyzer
 * total stays on a 0-100 scale regardless of which groups are active.
 */
#[AuditAnalyzer(
  id: 'url',
  label: new TranslatableMarkup('URL Audit'),
  description: new TranslatableMarkup('Detects redirect loops, broken targets, alias collisions, route shadowing and other URL-routing issues.'),
  menu_title: new TranslatableMarkup('URL'),
  output_directory: 'url',
  weight: 3,
)]
class UrlAnalyzer extends AuditAnalyzerBase {

  /**
   * Sub-check identifiers.
   */
  public const CHECK_REDIRECT_LOOPS = 'redirect_loops';
  public const CHECK_REDIRECT_BROKEN = 'redirect_broken';
  public const CHECK_REDIRECT_DUPLICATES = 'redirect_duplicates';
  public const CHECK_ALIAS_DUPLICATES = 'alias_duplicates';
  public const CHECK_ALIAS_SHADOWING = 'alias_shadowing';
  public const CHECK_ALIAS_BROKEN = 'alias_broken';
  public const CHECK_ALIAS_MALFORMED = 'alias_malformed';
  public const CHECK_CROSS_CONFLICTS = 'cross_conflicts';
  public const CHECK_OVERVIEW = 'overview';

  /**
   * Aliases longer than this many characters are flagged as excessive.
   */
  protected const MAX_ALIAS_LENGTH = 128;

  /**
   * Rows read per page when streaming the redirect and path_alias tables.
   */
  protected const CHUNK_SIZE = 5000;

  /**
   * Maximum number of values bound in a single IN (...) condition.
   */
  protected const IN_CHUNK_SIZE = 1000;

  /**
   * Maximum rows rendered per findings table on the detail page.
   *
   * The analyze() output keeps every finding (Drush, DruScan, counters);
   * only the HTML table is capped, with a note telling how many are hidden.
   */
  protected const DISPLAY_LIMIT = 100;

  /**
   * Base sub-score weights when every module is active. Must sum to 100.
   *
   * Redistribution kicks in at runtime when redirect or path_alias is missing.
   */
  protected const BASE_WEIGHTS = [
    self::CHECK_REDIRECT_LOOPS => 32,
    self::CHECK_REDIRECT_BROKEN => 13,
    self::CHECK_REDIRECT_DUPLICATES => 5,
    self::CHECK_ALIAS_DUPLICATES => 25,
    self::CHECK_ALIAS_SHADOWING => 10,
    self::CHECK_ALIAS_BROKEN => 10,
    self::CHECK_ALIAS_MALFORMED => 3,
    self::CHECK_CROSS_CONFLICTS => 2,
  ];

  /**
   * Sub-checks that belong to the redirect group.
   */
  protected const REDIRECT_CHECKS = [
    self::CHECK_REDIRECT_LOOPS,
    self::CHECK_REDIRECT_BROKEN,
    self::CHECK_REDIRECT_DUPLICATES,
  ];

  /**
   * Sub-checks that belong to the alias group.
   */
  protected const ALIAS_CHECKS = [
    self::CHECK_ALIAS_DUPLICATES,
    self::CHECK_ALIAS_SHADOWING,
    self::CHECK_ALIAS_BROKEN,
    self::CHECK_ALIAS_MALFORMED,
  ];

  /**
   * Sub-checks that require both modules.
   */
  protected const CROSS_CHECKS = [
    self::CHECK_CROSS_CONFLICTS,
  ];

  /**
   * Maximum cycle length (in nodes) reported by the loop detector.
   *
   * Loops up to this size are flagged; longer cycles are abandoned by the
   * walker without being reported.
   */
  protected const MAX_LOOP_DEPTH = 5;

  /**
   * Resolution outcomes for redirect destinations.
   */
  protected const RESOLUTION_INTERNAL = 'internal';
  protected const RESOLUTION_ENTITY = 'entity';
  protected const RESOLUTION_EXTERNAL = 'external';
  protected const RESOLUTION_BROKEN = 'broken';
  protected const RESOLUTION_UNKNOWN = 'unknown';

  /**
   * Regexes that map canonical entity paths to (entity_type, id) pairs.
   *
   * Only the most common entity-type paths are inspected; anything that does
   * not match is left alone (we only flag when we can be sure).
   */
  protected const ENTITY_PATH_PATTERNS = [
    '#^/node/(\d+)$#' => 'node',
    '#^/user/(\d+)$#' => 'user',
    '#^/taxonomy/term/(\d+)$#' => 'taxonomy_term',
    '#^/media/(\d+)$#' => 'media',
    '#^/group/(\d+)$#' => 'group',
    '#^/commerce_product/(\d+)$#' => 'commerce_product',
  ];

  /**
   * The route provider.
   */
  protected RouteProviderInterface $routeProvider;

  /**
   * Cached map of "/path" => "route.name" for parameterless Drupal routes.
   *
   * Built once per analyze() run, then read by alias-shadowing detection and
   * internal-redirect validation in O(1).
   *
   * @var array<string, string>|null
   */
  protected ?array $staticRoutePaths = NULL;

  /**
   * Set of active aliases (alias string, with leading slash) to check against.
   *
   * Filled per redirect chunk with the active aliases that match the
   * "internal:" destinations of that chunk, so classifyBroken() can resolve
   * them without loading the whole path_alias table.
   *
   * @var array<string, true>
   */
  protected array $aliasPathSet = [];

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->database = $container->get('database');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->routeProvider = $container->get('router.route_provider');
    $instance->moduleHandler = $container->get('module_handler');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function checkRequirements(): array {
    $warnings = [];
    if (!$this->moduleHandler->moduleExists('redirect') && !$this->moduleHandler->moduleExists('path_alias')) {
      $warnings[] = (string) $this->t('Neither the Redirect module nor the Path Alias module is enabled. Enable at least one to get URL audit findings.');
    }
    return $warnings;
  }

  /**
   * Returns the active sub-check ids based on enabled modules.
   *
   * @return array<int, string>
   *   List of active check ids.
   */
  protected function activeChecks(): array {
    $has_redirect = $this->moduleHandler->moduleExists('redirect');
    $has_alias = $this->moduleHandler->moduleExists('path_alias');
    $checks = [];
    if ($has_redirect) {
      $checks = array_merge($checks, self::REDIRECT_CHECKS);
    }
    if ($has_alias) {
      $checks = array_merge($checks, self::ALIAS_CHECKS);
    }
    if ($has_redirect && $has_alias) {
      $checks = array_merge($checks, self::CROSS_CHECKS);
    }
    return $checks;
  }

  /**
   * Returns weights for active checks, renormalized so they sum to 100.
   *
   * @return array<string, int>
   *   Weights keyed by check id.
   */
  protected function activeWeights(): array {
    $active = $this->activeChecks();
    if (empty($active)) {
      return [];
    }
    $weights = [];
    $sum = 0;
    foreach ($active as $check) {
      $w = (int) (self::BASE_WEIGHTS[$check] ?? 0);
      $weights[$check] = $w;
      $sum += $w;
    }
    if ($sum === 0) {
      return [];
    }
    $renormalized = [];
    foreach ($weights as $check => $w) {
      $renormalized[$check] = (int) round($w * 100 / $sum);
    }
    // Push any rounding drift onto the largest weight so the total is 100.
    $diff = 100 - array_sum($renormalized);
    if ($diff !== 0) {
      $largest = array_keys($renormalized, max($renormalized), TRUE)[0];
      $renormalized[$largest] += $diff;
    }
    return $renormalized;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    // Reset per-run caches so prior calls in the same PHP process (e.g.
    // drush) do not leak state.
    $this->staticRoutePaths = NULL;
    $this->aliasPathSet = [];

    $has_redirect = $this->moduleHandler->moduleExists('redirect');
    $has_alias = $this->moduleHandler->moduleExists('path_alias');

    // Both tables are streamed in pages; only findings and the compact
    // maps the checks need (redirect sources and graph edges) are kept.
    $totals = [
      'redirects' => 0,
      'aliases' => 0,
      'redirect_loops' => 0,
      'redirect_broken' => 0,
      'redirect_duplicates' => 0,
      'alias_collisions' => 0,
      'alias_dup_per_entity' => 0,
      'alias_shadowing' => 0,
      'alias_stale' => 0,
      'alias_malformed' => 0,
      'cross_conflicts' => 0,
    ];
    $details = [];
    $sub_scores = [];

    $redirect_sources = [];
    $conflicts = [];
    if ($has_redirect) {
      $redirect_sources = $this->runRedirectGroup($has_alias, $totals, $details, $sub_scores);
    }
    if ($has_alias) {
      $conflicts = $this->runAliasGroup($redirect_sources, $totals, $details, $sub_scores);
    }
    unset($redirect_sources);
    if ($has_redirect && $has_alias) {
      $this->runCrossGroup($conflicts, $totals, $details, $sub_scores);
    }

    $weights = $this->activeWeights();

    return [
      '_files' => $this->buildFiles($this->buildItemsPerCheck($details)),
      'score' => [
        'factors' => $this->buildScoreFactors($sub_scores, $weights, $totals),
      ],
      'totals' => $totals,
      'sub_scores' => $sub_scores,
      'weights' => $weights,
      'modules' => [
        'redirect' => $has_redirect,
        'path_alias' => $has_alias,
      ],
      'details' => $details,
    ];
  }

  /* ------------------------------------------------------------------ */
  /* Redirect group                                                     */
  /* ------------------------------------------------------------------ */

  /**
   * Runs the redirect-related checks.
   *
   * Enabled redirects are streamed in rid order, one page at a time. Per
   * page, destinations are resolved in batch and broken ones recorded; an
   * internal destination that no route or alias explains is only reported
   * once every page has been read, because it may still be the source of
   * another redirect (a chain). Only the source map and the graph edges are
   * kept across pages.
   *
   * @param bool $has_alias
   *   Whether path_alias is enabled (internal destinations may be aliases).
   * @param array<string, int> $totals
   *   Totals collector (modified by reference).
   * @param array<string, mixed> $details
   *   Details collector (modified by reference).
   * @param array<string, int> $sub_scores
   *   Sub-scores collector (modified by reference).
   *
   * @return array<string, array<string, array{rid: int, target: ?string}>>
   *   For the alias / redirect conflict check: normalized source path =>
   *   language => rid of the last row using that source in that language and
   *   its destination (see redirectTargetKey()).
   */
  protected function runRedirectGroup(bool $has_alias, array &$totals, array &$details, array &$sub_scores): array {
    $count = 0;
    /** @var array<string, string> $source_to_target */
    $source_to_target = [];
    $state = [
      'sources' => [],
      'dup_counts' => [],
      'broken' => [],
      'pending' => [],
      'by_language' => [],
    ];

    $fields = ['rid', 'redirect_source__path', 'redirect_redirect__uri', 'status_code', 'language'];
    foreach ($this->iterateEnabledRows('redirect', 'rid', 'enabled', $fields) as $page) {
      $redirects = $this->buildRedirectRows($page);
      unset($page);
      $count += count($redirects);

      $resolutions = $this->resolveAllRedirects($redirects);
      // First row wins for a source, across pages as within one.
      $source_to_target += $this->buildSourceToTargetMap($redirects, $resolutions);

      $this->aliasPathSet = $has_alias ? $this->loadExistingAliases($this->collectInternalPaths($resolutions)) : [];

      foreach ($redirects as $row) {
        $this->recordRedirectRow($row, $resolutions[(int) $row['rid']] ?? NULL, $state);
      }
    }
    $this->aliasPathSet = [];

    // Internal destinations are checked against the sources after the last
    // page, because they may be the source of a redirect on a later page.
    $broken = $this->finalizeBrokenRedirects($state['broken'], $state['pending'], $state['sources']);
    $loops = $this->findRedirectLoops($source_to_target);
    unset($source_to_target);
    $dups = $this->findDuplicateRedirectSources($state['sources'], $state['dup_counts']);

    $totals['redirects'] = $count;
    $totals['redirect_loops'] = count($loops);
    $totals['redirect_broken'] = count($broken);
    $totals['redirect_duplicates'] = count($dups);

    $details[self::CHECK_REDIRECT_LOOPS] = $loops;
    $details[self::CHECK_REDIRECT_BROKEN] = $broken;
    $details[self::CHECK_REDIRECT_DUPLICATES] = $dups;

    $sub_scores[self::CHECK_REDIRECT_LOOPS] = $this->computeLoopsScore(count($loops));
    $sub_scores[self::CHECK_REDIRECT_BROKEN] = $this->computeBrokenScore(count($broken), $count);
    $sub_scores[self::CHECK_REDIRECT_DUPLICATES] = $this->computeCountScore(count($dups), [2, 9]);

    return $state['by_language'];
  }

  /**
   * Converts a page of redirect table rows into normalized redirect arrays.
   *
   * @param array<int, \stdClass> $page
   *   Rows as yielded by iterateEnabledRows().
   *
   * @return array<int, array<string, mixed>>
   *   Redirects with rid, source, uri, status_code and language keys.
   */
  private function buildRedirectRows(array $page): array {
    $redirects = [];
    foreach ($page as $row) {
      $redirects[] = [
        'rid' => (int) $row->rid,
        'source' => $this->normalizePath((string) $row->redirect_source__path),
        'uri' => (string) $row->redirect_redirect__uri,
        'status_code' => (int) $row->status_code,
        'language' => (string) $row->language,
      ];
    }
    return $redirects;
  }

  /**
   * Lists the internal destinations that might be aliases, with leading slash.
   *
   * @param array<int, array<string, mixed>> $resolutions
   *   Resolution metadata keyed by rid.
   *
   * @return array<int, string>
   *   Distinct internal paths, each prefixed with a slash.
   */
  private function collectInternalPaths(array $resolutions): array {
    $internal_paths = [];
    foreach ($resolutions as $resolution) {
      if ($resolution['type'] === self::RESOLUTION_INTERNAL && $resolution['path'] !== NULL && $resolution['path'] !== '') {
        $internal_paths['/' . $resolution['path']] = TRUE;
      }
    }
    return array_keys($internal_paths);
  }

  /**
   * Records one redirect row in the streaming state of runRedirectGroup().
   *
   * Tracks the source usage, the per-language map and the broken or pending
   * (internal, checked after the last page) entries.
   *
   * @param array<string, mixed> $row
   *   The normalized redirect.
   * @param array<string, mixed>|null $resolution
   *   Its resolution metadata, if any.
   * @param array<string, array<mixed>> $state
   *   Streaming state with sources, dup_counts, broken, pending and
   *   by_language collectors (modified by reference).
   */
  private function recordRedirectRow(array $row, ?array $resolution, array &$state): void {
    $rid = (int) $row['rid'];
    $source = (string) $row['source'];
    if ($source !== '' && isset($state['sources'][$source])) {
      $state['dup_counts'][$source] = ($state['dup_counts'][$source] ?? 1) + 1;
    }
    $state['sources'][$source] = $rid;

    $state['by_language'][$source][(string) $row['language']] = [
      'rid' => $rid,
      'target' => $resolution === NULL ? NULL : $this->redirectTargetKey($resolution),
    ];
    if ($resolution === NULL) {
      return;
    }
    $reason = $this->classifyBroken($resolution, []);
    if ($reason === NULL) {
      return;
    }
    $entry = [
      'rid' => $rid,
      'source' => $source,
      'uri' => (string) $row['uri'],
      'reason' => $reason,
    ];
    if ($resolution['type'] === self::RESOLUTION_INTERNAL) {
      $state['pending'][$rid] = ['entry' => $entry, 'path' => (string) $resolution['path']];
      return;
    }
    $state['broken'][$rid] = $entry;
  }

  /**
   * Adds the pending internal redirects no source explains and sorts by rid.
   *
   * @param array<int, array<string, mixed>> $broken
   *   Broken entries keyed by rid.
   * @param array<int, array{entry: array<string, mixed>, path: string}> $pending
   *   Internal destinations still to check, keyed by rid.
   * @param array<string, int> $sources
   *   Redirect sources seen across all pages.
   *
   * @return array<int, array<string, mixed>>
   *   Broken entries in rid order.
   */
  private function finalizeBrokenRedirects(array $broken, array $pending, array $sources): array {
    foreach ($pending as $rid => $item) {
      if (!isset($sources[$item['path']])) {
        $broken[$rid] = $item['entry'];
      }
    }
    ksort($broken);
    return array_values($broken);
  }

  /**
   * Returns a comparable key for a resolved internal or entity destination.
   *
   * An entity destination gives "<entity type>/<id>" and any other internal
   * one its path, matching what aliasTargetKey() gives for an alias path.
   *
   * @param array<string, mixed> $resolution
   *   Resolution metadata.
   *
   * @return string|null
   *   The key, or NULL for external, route and broken destinations.
   */
  protected function redirectTargetKey(array $resolution): ?string {
    if (!in_array($resolution['type'], [self::RESOLUTION_INTERNAL, self::RESOLUTION_ENTITY], TRUE) || $resolution['path'] === NULL) {
      return NULL;
    }
    return (string) $resolution['path'];
  }

  /**
   * Returns the key of an alias system path, comparable to a redirect's.
   *
   * @param string $path
   *   The alias system path, e.g. "/node/3".
   */
  protected function aliasTargetKey(string $path): string {
    $parsed = $this->parseEntityPath($path);
    return $parsed !== NULL ? $parsed['type'] . '/' . $parsed['id'] : $this->normalizePath($path);
  }

  /**
   * Streams the enabled rows of a table in primary-key order, page by page.
   *
   * Keyset pagination (id > last id, ORDER BY id, LIMIT) keeps every query
   * cheap and the memory bounded by CHUNK_SIZE rows. A missing table yields
   * nothing, as if it were empty.
   *
   * @param string $table
   *   Table name.
   * @param string $id_field
   *   Integer primary key column.
   * @param string $status_field
   *   Column that must equal 1 for a row to be included.
   * @param array<int, string> $fields
   *   Columns to select (must include $id_field).
   *
   * @return \Generator<int, array<int, \stdClass>>
   *   Pages of result rows.
   */
  protected function iterateEnabledRows(string $table, string $id_field, string $status_field, array $fields): \Generator {
    $last_id = NULL;
    do {
      try {
        $query = $this->database->select($table, 't')
          ->fields('t', $fields)
          ->condition('t.' . $status_field, 1)
          ->orderBy('t.' . $id_field)
          ->range(0, static::CHUNK_SIZE);
        if ($last_id !== NULL) {
          $query->condition('t.' . $id_field, $last_id, '>');
        }
        $result = $query->execute();
        $rows = $result === NULL ? [] : $result->fetchAll();
      }
      catch (\Exception $e) {
        // Table not installed; treat as empty.
        return;
      }
      if ($rows === []) {
        return;
      }
      $last_id = (int) end($rows)->{$id_field};
      $page_size = count($rows);
      yield $rows;
      unset($rows);
    } while ($page_size === static::CHUNK_SIZE);
  }

  /**
   * Returns which of the given alias strings exist as active aliases.
   *
   * The database may compare case- or trailing-space-insensitively, so the
   * returned rows are re-checked in PHP: the result holds exact matches only.
   *
   * @param array<int, string> $aliases
   *   Alias strings (with leading slash) to look up.
   *
   * @return array<string, true>
   *   Set of the given alias strings that exist.
   */
  protected function loadExistingAliases(array $aliases): array {
    $set = [];
    foreach (array_chunk($aliases, static::IN_CHUNK_SIZE) as $chunk) {
      try {
        $result = $this->database->select('path_alias', 'pa')
          ->fields('pa', ['alias'])
          ->condition('pa.status', 1)
          ->condition('pa.alias', $chunk, 'IN')
          ->execute();
      }
      catch (\Exception $e) {
        // path_alias table not installed; no alias can match.
        return [];
      }
      if ($result === NULL) {
        continue;
      }
      foreach ($result as $row) {
        $value = (string) $row->alias;
        if ($value !== '') {
          $set[$value] = TRUE;
        }
      }
    }
    // Keep only exact matches of the requested strings.
    return array_intersect_key($set, array_flip($aliases));
  }

  /**
   * Resolves every redirect's destination URI in batch.
   *
   * URIs are classified by scheme in a single pass; entity references and
   * route names are collected and then validated with one grouped query
   * per entity type and one getRouteByName() call per distinct route, so
   * the cost is independent of the number of redirects.
   *
   * @param array<int, array<string, mixed>> $redirects
   *   Loaded redirects.
   *
   * @return array<int, array<string, mixed>>
   *   Resolution metadata keyed by rid.
   */
  protected function resolveAllRedirects(array $redirects): array {
    /** @var array<int, array{type: string, path: ?string, reason: ?string}> $resolutions */
    $resolutions = [];
    /** @var array<string, array<int, int>> $entity_refs */
    $entity_refs = [];
    /** @var array<string, array<int, int>> $route_refs */
    $route_refs = [];

    foreach ($redirects as $row) {
      $this->classifyRedirectUri((int) $row['rid'], trim((string) $row['uri']), $resolutions, $entity_refs, $route_refs);
    }

    foreach ($entity_refs as $type => $rid_to_id) {
      $exists = $this->checkEntityIdsExist($type, array_values(array_unique($rid_to_id)));
      foreach ($rid_to_id as $rid => $id) {
        $resolutions[$rid] = $this->resolveEntityRef($type, $id, $exists);
      }
    }

    foreach ($route_refs as $name => $rids) {
      $outcome = $this->resolveRouteName($name);
      foreach ($rids as $rid) {
        $resolutions[$rid] = $outcome;
      }
    }

    return $resolutions;
  }

  /**
   * Classifies one redirect destination URI by its scheme.
   *
   * Directly decidable URIs are stored in $resolutions; entity and route
   * references are collected for the batch checks of resolveAllRedirects().
   *
   * @param int $rid
   *   The redirect ID.
   * @param string $uri
   *   The trimmed destination URI.
   * @param array<int, array<string, mixed>> $resolutions
   *   Resolution metadata keyed by rid (modified by reference).
   * @param array<string, array<int, int>> $entity_refs
   *   Entity IDs to check, by entity type and rid (modified by reference).
   * @param array<string, array<int, int>> $route_refs
   *   Redirect IDs by route name (modified by reference).
   */
  private function classifyRedirectUri(int $rid, string $uri, array &$resolutions, array &$entity_refs, array &$route_refs): void {
    if ($uri === '') {
      $resolutions[$rid] = $this->brokenResolution('empty URI');
    }
    elseif (str_starts_with($uri, 'http://') || str_starts_with($uri, 'https://')) {
      $resolutions[$rid] = ['type' => self::RESOLUTION_EXTERNAL, 'path' => NULL, 'reason' => NULL];
    }
    elseif (str_starts_with($uri, 'internal:') || str_starts_with($uri, 'base:')) {
      $this->classifyInternalUri($rid, $uri, $resolutions, $entity_refs);
    }
    elseif (str_starts_with($uri, 'entity:')) {
      $this->classifyEntityUri($rid, $uri, $resolutions, $entity_refs);
    }
    elseif (str_starts_with($uri, 'route:')) {
      $this->classifyRouteUri($rid, $uri, $resolutions, $route_refs);
    }
    else {
      $resolutions[$rid] = ['type' => self::RESOLUTION_UNKNOWN, 'path' => NULL, 'reason' => 'unrecognized URI scheme'];
    }
  }

  /**
   * Classifies an "internal:" or "base:" destination.
   *
   * A canonical entity path (/node/<id>, /taxonomy/term/<id>, …) is funnelled
   * through the entity-existence check; otherwise every such redirect would
   * be reported broken, because parametric routes are absent from
   * getStaticRoutePaths() and the alias index only stores alias strings, not
   * system paths.
   *
   * @param int $rid
   *   The redirect ID.
   * @param string $uri
   *   The destination URI.
   * @param array<int, array<string, mixed>> $resolutions
   *   Resolution metadata keyed by rid (modified by reference).
   * @param array<string, array<int, int>> $entity_refs
   *   Entity IDs to check, by entity type and rid (modified by reference).
   */
  private function classifyInternalUri(int $rid, string $uri, array &$resolutions, array &$entity_refs): void {
    $prefix_len = str_starts_with($uri, 'internal:') ? strlen('internal:') : strlen('base:');
    $path = $this->normalizePath($this->stripQueryAndFragment(substr($uri, $prefix_len)));
    $parsed = $this->parseEntityPath('/' . $path);
    if ($parsed !== NULL) {
      $entity_refs[$parsed['type']][$rid] = (int) $parsed['id'];
      return;
    }
    $resolutions[$rid] = [
      'type' => self::RESOLUTION_INTERNAL,
      'path' => $path,
      'reason' => NULL,
    ];
  }

  /**
   * Classifies an "entity:<type>/<id>" destination.
   *
   * @param int $rid
   *   The redirect ID.
   * @param string $uri
   *   The destination URI.
   * @param array<int, array<string, mixed>> $resolutions
   *   Resolution metadata keyed by rid (modified by reference).
   * @param array<string, array<int, int>> $entity_refs
   *   Entity IDs to check, by entity type and rid (modified by reference).
   */
  private function classifyEntityUri(int $rid, string $uri, array &$resolutions, array &$entity_refs): void {
    $remainder = substr($uri, strlen('entity:'));
    [$type, $id] = array_pad(explode('/', $remainder, 2), 2, '');
    if (!str_contains($remainder, '/') || $type === '' || $id === '' || !ctype_digit($id)) {
      $resolutions[$rid] = $this->brokenResolution('malformed entity URI');
      return;
    }
    $entity_refs[$type][$rid] = (int) $id;
  }

  /**
   * Classifies a "route:<name>" destination.
   *
   * @param int $rid
   *   The redirect ID.
   * @param string $uri
   *   The destination URI.
   * @param array<int, array<string, mixed>> $resolutions
   *   Resolution metadata keyed by rid (modified by reference).
   * @param array<string, array<int, int>> $route_refs
   *   Redirect IDs by route name (modified by reference).
   */
  private function classifyRouteUri(int $rid, string $uri, array &$resolutions, array &$route_refs): void {
    $name = explode(';', substr($uri, strlen('route:')), 2)[0];
    $name = explode('?', $name, 2)[0];
    if ($name === '') {
      $resolutions[$rid] = $this->brokenResolution('empty route name');
      return;
    }
    $route_refs[$name][] = $rid;
  }

  /**
   * Resolves one entity reference against the batch existence check.
   *
   * @param string $type
   *   The entity type ID.
   * @param int $id
   *   The entity ID.
   * @param array<int, mixed>|null $exists
   *   Existing IDs as keys, or NULL for an unknown entity type.
   *
   * @return array<string, mixed>
   *   Resolution metadata.
   */
  private function resolveEntityRef(string $type, int $id, ?array $exists): array {
    if ($exists === NULL) {
      return $this->brokenResolution('unknown entity type');
    }
    if (!isset($exists[$id])) {
      return $this->brokenResolution('entity not found');
    }
    return [
      'type' => self::RESOLUTION_ENTITY,
      'path' => $this->normalizePath($type . '/' . $id),
      'reason' => NULL,
    ];
  }

  /**
   * Resolves a route name through the route provider.
   *
   * @param string $name
   *   The route name.
   *
   * @return array<string, mixed>
   *   Resolution metadata.
   */
  private function resolveRouteName(string $name): array {
    try {
      $this->routeProvider->getRouteByName($name);
      return ['type' => self::RESOLUTION_INTERNAL, 'path' => NULL, 'reason' => NULL];
    }
    catch (RouteNotFoundException $e) {
      return $this->brokenResolution('route not found');
    }
    // Defensive: getRouteByName() only documents RouteNotFoundException,
    // but route resolution can fail at runtime for other reasons and must
    // never break the analyzer.
    // @phpstan-ignore catch.neverThrown
    catch (\Exception $e) {
      return $this->brokenResolution('route resolution error');
    }
  }

  /**
   * Builds the resolution of a destination that cannot work.
   *
   * @param string $reason
   *   Why the destination is broken.
   *
   * @return array<string, mixed>
   *   Resolution metadata.
   */
  private function brokenResolution(string $reason): array {
    return ['type' => self::RESOLUTION_BROKEN, 'path' => NULL, 'reason' => $reason];
  }

  /**
   * Returns which IDs exist for a given entity type.
   *
   * Runs "SELECT id FROM <data_table> WHERE id IN (...)" in chunks of
   * IN_CHUNK_SIZE against the storage, avoiding full entity hydration. The
   * data table is preferred so translatable entities are matched on their
   * canonical row.
   *
   * @param string $type
   *   Entity type id.
   * @param array<int, int> $ids
   *   IDs to check.
   *
   * @return array<int, true>|null
   *   Map of existing IDs (id => TRUE), or NULL if the entity type is
   *   unknown or the storage is non-SQL (e.g. config entities).
   */
  protected function checkEntityIdsExist(string $type, array $ids): ?array {
    if (!$this->entityTypeManager->hasDefinition($type)) {
      return NULL;
    }
    if ($ids === []) {
      return [];
    }
    try {
      $definition = $this->entityTypeManager->getDefinition($type);
      if ($definition === NULL) {
        return [];
      }
      $table = $definition->getDataTable() ?: $definition->getBaseTable();
      $id_key = $definition->getKey('id');
      if (!is_string($table) || $table === '' || !is_string($id_key) || $id_key === '') {
        return NULL;
      }
      $out = [];
      // Chunked so large ID sets stay below driver placeholder limits.
      foreach (array_chunk($ids, static::IN_CHUNK_SIZE) as $chunk) {
        $found = $this->database->select($table, 't')
          ->fields('t', [$id_key])
          ->condition('t.' . $id_key, $chunk, 'IN')
          ->execute();
        if ($found !== NULL) {
          foreach ($found as $row) {
            $out[(int) $row->{$id_key}] = TRUE;
          }
        }
      }
      return $out;
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * Strips a single leading slash and trims whitespace.
   */
  protected function normalizePath(string $path): string {
    $path = trim($path);
    if ($path !== '' && $path[0] === '/') {
      $path = substr($path, 1);
    }
    return $path;
  }

  /**
   * Returns the path part of an internal URI, without ?query and #fragment.
   *
   * Url::fromUri() resolves "internal:/#top" to <front> with a fragment and
   * "internal:/news?page=1" to /news with a query, so only the path decides
   * whether the destination exists; the fragment never reaches the server.
   * The URI is cut at the first "?" or "#" instead of going through
   * parse_url(), which would read "//x" as a host name.
   *
   * @param string $path
   *   The URI after its "internal:" or "base:" scheme.
   */
  protected function stripQueryAndFragment(string $path): string {
    return preg_split('/[?#]/', $path, 2)[0] ?? $path;
  }

  /**
   * Builds the source → target map used for graph traversal.
   *
   * @param array<int, array<string, mixed>> $redirects
   *   Loaded redirects.
   * @param array<int, array<string, mixed>> $resolutions
   *   Resolution metadata keyed by rid.
   *
   * @return array<string, string>
   *   Map of normalized source path → normalized target path.
   */
  protected function buildSourceToTargetMap(array $redirects, array $resolutions): array {
    $map = [];
    foreach ($redirects as $row) {
      $rid = (int) $row['rid'];
      $resolution = $resolutions[$rid] ?? NULL;
      if ($resolution === NULL || $resolution['path'] === NULL) {
        continue;
      }
      if (!in_array($resolution['type'], [self::RESOLUTION_INTERNAL, self::RESOLUTION_ENTITY], TRUE)) {
        continue;
      }
      $source = (string) $row['source'];
      if ($source === '' || isset($map[$source])) {
        continue;
      }
      $map[$source] = (string) $resolution['path'];
    }
    return $map;
  }

  /**
   * Finds every cycle in the redirect graph up to MAX_LOOP_DEPTH nodes.
   *
   * Walks each node forward through source_to_target, recording a cycle
   * the first time the walk revisits one of its own nodes. Cycles are
   * deduplicated by canonical signature so the same cycle reached from
   * different entry points is reported once. Direct loops (A → A, length
   * 1) are included.
   *
   * @param array<string, string> $source_to_target
   *   Source path → target path map.
   *
   * @return array<int, array<string, mixed>>
   *   Loops with cycle (array of paths in walk order) and length (node
   *   count of the cycle).
   */
  protected function findRedirectLoops(array $source_to_target): array {
    $loops = [];
    /** @var array<string, bool> $seen */
    $seen = [];

    foreach (array_keys($source_to_target) as $start) {
      /** @var array<string, int> $visited_index */
      $visited_index = [];
      $chain = [];
      $current = $start;
      // A cycle of N nodes only closes on the (N+1)-th hop, so the bound
      // is inclusive: a loop of up to MAX_LOOP_DEPTH nodes is detected.
      $depth = 0;
      while ($depth <= self::MAX_LOOP_DEPTH) {
        if (isset($visited_index[$current])) {
          $cycle = array_slice($chain, $visited_index[$current]);
          $signature = $this->cycleSignature($cycle);
          if (!isset($seen[$signature])) {
            $seen[$signature] = TRUE;
            $loops[] = ['cycle' => $cycle, 'length' => count($cycle)];
          }
          break;
        }
        if (!isset($source_to_target[$current])) {
          break;
        }
        $visited_index[$current] = count($chain);
        $chain[] = $current;
        $current = $source_to_target[$current];
        $depth++;
      }
    }
    return $loops;
  }

  /**
   * Returns a canonical signature for a cycle.
   *
   * Rotates the cycle so it starts at its lexicographically smallest node,
   * making the same cycle hash identically regardless of entry point.
   *
   * @param array<int, string> $cycle
   *   Cycle members in walk order.
   */
  protected function cycleSignature(array $cycle): string {
    $min_index = 0;
    // A numeric path such as "123" becomes an integer array key on the way
    // here, which strcmp() refuses under strict types.
    $min_value = (string) $cycle[0];
    foreach ($cycle as $i => $node) {
      $node = (string) $node;
      if (strcmp($node, $min_value) < 0) {
        $min_value = $node;
        $min_index = $i;
      }
    }
    $rotated = array_merge(array_slice($cycle, $min_index), array_slice($cycle, 0, $min_index));
    return implode('|', $rotated);
  }

  /**
   * Renders a cycle as "A → B → … → A" for display.
   *
   * @param array<int, string> $cycle
   *   Cycle members in walk order.
   */
  protected function formatCycle(array $cycle): string {
    if ($cycle === []) {
      return '';
    }
    return implode(' → ', array_map('strval', $cycle)) . ' → ' . (string) $cycle[0];
  }

  /**
   * Returns a reason string when a resolution is broken.
   *
   * Pure-internal paths (resolved as RESOLUTION_INTERNAL) are accepted
   * when they appear in any of three in-memory sets: the redirect sources
   * themselves (a source path always "resolves" to its own redirect),
   * the parameterless Drupal route paths, or the active alias index.
   * Anything else is reported as unresolved. Entity-typed and external
   * resolutions reach this method already classified.
   *
   * @param array<string, mixed> $resolution
   *   Resolution metadata.
   * @param array<string, bool> $sources
   *   Map of redirect sources (normalized, no leading slash).
   */
  protected function classifyBroken(array $resolution, array $sources): ?string {
    if ($resolution['type'] === self::RESOLUTION_BROKEN || $resolution['type'] === self::RESOLUTION_UNKNOWN) {
      return (string) ($resolution['reason'] ?? 'unresolved');
    }
    if ($resolution['type'] !== self::RESOLUTION_INTERNAL || $resolution['path'] === NULL) {
      return NULL;
    }
    $path = (string) $resolution['path'];
    if ($path === '' || isset($sources[$path])) {
      return NULL;
    }
    $with_slash = '/' . $path;
    if (isset($this->getStaticRoutePaths()[$with_slash])) {
      return NULL;
    }
    if (isset($this->aliasPathSet[$with_slash])) {
      return NULL;
    }
    return 'internal path does not resolve';
  }

  /**
   * Returns (and lazy-loads) the parameterless route paths.
   *
   * Iterating the full route collection costs O(routes); the result is
   * cached for the rest of the analyze() run. The first occurrence wins
   * when several route names share the same path.
   *
   * @return array<string, string>
   *   Map of "/path" => "route.name" for routes without path parameters.
   */
  protected function getStaticRoutePaths(): array {
    if ($this->staticRoutePaths !== NULL) {
      return $this->staticRoutePaths;
    }
    $set = [];
    try {
      foreach ($this->routeProvider->getAllRoutes() as $name => $route) {
        $path = $route->getPath();
        if ($path === '' || str_contains($path, '{')) {
          continue;
        }
        if (!isset($set[$path])) {
          $set[$path] = (string) $name;
        }
      }
    }
    catch (\Exception $e) {
      // Provider error: callers handle an empty set as "no static routes".
    }
    return $this->staticRoutePaths = $set;
  }

  /**
   * Finds source paths used by more than one enabled redirect row.
   *
   * @param array<string, int> $sources
   *   Every normalized source (key) in order of first appearance.
   * @param array<string, int> $dup_counts
   *   Row count of each non-empty source used more than once.
   *
   * @return array<int, array<string, mixed>>
   *   Duplicate-source rows with source, count, ordered by count desc (ties
   *   in order of first appearance).
   */
  protected function findDuplicateRedirectSources(array $sources, array $dup_counts): array {
    $out = [];
    if ($dup_counts === []) {
      return $out;
    }
    // Iterating the map (not array_keys()) avoids copying every source.
    foreach ($sources as $source => $rid) {
      if (isset($dup_counts[$source])) {
        $out[] = ['source' => $source, 'count' => $dup_counts[$source]];
      }
    }
    usort($out, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
    return $out;
  }

  /* ------------------------------------------------------------------ */
  /* Alias group                                                        */
  /* ------------------------------------------------------------------ */

  /**
   * Runs the path-alias-related checks.
   *
   * Row-level checks (shadowing, stale targets, formatting, conflicts with
   * redirect sources) run on each page of the streamed path_alias table.
   * The two duplicate checks need whole groups, so SQL finds the candidate
   * groups and only their rows are loaded (see loadAliasesInDuplicateGroups).
   *
   * @param array<string, array<string, array{rid: int, target: ?string}>> $redirect_sources
   *   Normalized redirect source => language => rid and destination key, as
   *   returned by runRedirectGroup() (empty when redirect is disabled).
   * @param array<string, int> $totals
   *   Totals collector (modified by reference).
   * @param array<string, mixed> $details
   *   Details collector (modified by reference).
   * @param array<string, int> $sub_scores
   *   Sub-scores collector (modified by reference).
   *
   * @return array<int, array<string, mixed>>
   *   Alias / redirect source conflicts, for runCrossGroup().
   */
  protected function runAliasGroup(array $redirect_sources, array &$totals, array &$details, array &$sub_scores): array {
    $count = 0;
    $shadowing = [];
    $malformed = [];
    $conflicts = [];
    /** @var array<string, array<int, array<int, array<string, mixed>>>> $stale_by_type */
    $stale_by_type = [];
    foreach ($this->iterateEnabledRows('path_alias', 'id', 'status', ['id', 'alias', 'path', 'langcode']) as $page) {
      $aliases = array_map([$this, 'aliasRowToArray'], $page);
      unset($page);
      $count += count($aliases);
      foreach ($this->findAliasRouteShadows($aliases) as $entry) {
        $shadowing[] = $entry;
      }
      $this->collectStaleAliasTargets($aliases, $stale_by_type);
      foreach ($this->findMalformedAliases($aliases) as $entry) {
        $malformed[] = $entry;
      }
      foreach ($this->findAliasRedirectConflicts($redirect_sources, $aliases) as $entry) {
        $conflicts[] = $entry;
      }
    }
    unset($aliases);
    $stale = $this->flattenStaleAliasTargets($stale_by_type);
    unset($stale_by_type);

    $collisions = $this->findAliasCollisions($this->loadAliasesInDuplicateGroups('alias'));
    $dup_per_entity = $this->findDuplicateAliasesPerEntity($this->loadAliasesInDuplicateGroups('path'));

    $totals['alias_collisions'] = count($collisions);
    $totals['alias_dup_per_entity'] = count($dup_per_entity);
    $totals['alias_shadowing'] = count($shadowing);
    $totals['alias_stale'] = count($stale);
    $totals['alias_malformed'] = count($malformed);

    $details[self::CHECK_ALIAS_DUPLICATES] = [
      'collisions' => $collisions,
      'per_entity' => $dup_per_entity,
    ];
    $details[self::CHECK_ALIAS_SHADOWING] = $shadowing;
    $details[self::CHECK_ALIAS_BROKEN] = $stale;
    $details[self::CHECK_ALIAS_MALFORMED] = $malformed;

    $sub_scores[self::CHECK_ALIAS_DUPLICATES] = $this->computeCountScore(
      count($collisions) + count($dup_per_entity),
      [2, 9],
    );
    $sub_scores[self::CHECK_ALIAS_SHADOWING] = $this->computeCountScore(count($shadowing), [1, 5]);
    $sub_scores[self::CHECK_ALIAS_BROKEN] = $this->computeBrokenScore(count($stale), max(1, $count));
    $sub_scores[self::CHECK_ALIAS_MALFORMED] = $this->computeCountScore(count($malformed), [5, 20]);

    $totals['aliases'] = $count;
    return $conflicts;
  }

  /**
   * Converts a path_alias result row into the array shape used by checks.
   *
   * @param \stdClass $row
   *   Result row with id, alias, path and langcode.
   *
   * @return array{id: int, alias: string, path: string, langcode: string}
   *   Alias row.
   */
  protected function aliasRowToArray(\stdClass $row): array {
    return [
      'id' => (int) $row->id,
      'alias' => (string) $row->alias,
      'path' => (string) $row->path,
      'langcode' => (string) $row->langcode,
    ];
  }

  /**
   * Loads the active aliases whose (field, langcode) group has several rows.
   *
   * SQL finds the groups (GROUP BY field, langcode HAVING COUNT(*) > 1) and
   * only their rows are loaded, in id order. The SQL grouping may be
   * case- and trailing-space-insensitive (MySQL collations), so it can
   * return a superset; findAliasCollisions() and
   * findDuplicateAliasesPerEntity() regroup the rows with exact string
   * comparison, giving the same result as grouping the whole table in PHP.
   *
   * @param string $field
   *   Column to group on: 'alias' (collisions) or 'path' (several aliases
   *   per system path).
   *
   * @return array<int, array{id: int, alias: string, path: string, langcode: string}>
   *   Alias rows in id order.
   */
  protected function loadAliasesInDuplicateGroups(string $field): array {
    $values = [];
    try {
      $query = $this->database->select('path_alias', 'pa')
        ->condition('pa.status', 1)
        ->groupBy('pa.' . $field)
        ->groupBy('pa.langcode')
        ->having('COUNT(*) > 1');
      $query->addField('pa', $field, 'value');
      $result = $query->execute();
      if ($result !== NULL) {
        foreach ($result as $row) {
          $values[(string) $row->value] = TRUE;
        }
      }
    }
    catch (\Exception $e) {
      // path_alias table not installed; treat as no aliases.
      return [];
    }

    $rows = [];
    foreach (array_chunk(array_map('strval', array_keys($values)), static::IN_CHUNK_SIZE) as $chunk) {
      $result = $this->database->select('path_alias', 'pa')
        ->fields('pa', ['id', 'alias', 'path', 'langcode'])
        ->condition('pa.status', 1)
        ->condition('pa.' . $field, $chunk, 'IN')
        ->execute();
      if ($result === NULL) {
        continue;
      }
      foreach ($result as $row) {
        // Keyed by id: a row matched by two case variants is kept once.
        $rows[(int) $row->id] = $this->aliasRowToArray($row);
      }
    }
    ksort($rows);
    return array_values($rows);
  }

  /**
   * Finds aliases used by more than one distinct system path.
   *
   * The paths are collected in PHP rather than with GROUP_CONCAT, which
   * truncates silently at group_concat_max_len; the rows are pre-filtered
   * in SQL by loadAliasesInDuplicateGroups().
   *
   * @param array<int, array<string, mixed>> $aliases
   *   Loaded aliases.
   *
   * @return array<int, array<string, mixed>>
   *   Collisions with alias, langcode, paths (array), path_count, ordered
   *   by path_count desc.
   */
  protected function findAliasCollisions(array $aliases): array {
    /** @var array<string, array{alias: string, langcode: string, paths: array<string, true>}> $groups */
    $groups = [];
    foreach ($aliases as $alias) {
      $value = (string) $alias['alias'];
      $langcode = (string) $alias['langcode'];
      $path = (string) $alias['path'];
      if ($value === '') {
        continue;
      }
      $key = $value . "\0" . $langcode;
      if (!isset($groups[$key])) {
        $groups[$key] = ['alias' => $value, 'langcode' => $langcode, 'paths' => []];
      }
      $groups[$key]['paths'][$path] = TRUE;
    }
    $out = [];
    foreach ($groups as $entry) {
      if (count($entry['paths']) <= 1) {
        continue;
      }
      $out[] = [
        'alias' => $entry['alias'],
        'langcode' => $entry['langcode'],
        'path_count' => count($entry['paths']),
        'paths' => array_keys($entry['paths']),
      ];
    }
    usort($out, static fn (array $a, array $b): int => $b['path_count'] <=> $a['path_count']);
    return $out;
  }

  /**
   * Finds system paths with more than one active alias.
   *
   * @param array<int, array<string, mixed>> $aliases
   *   Loaded aliases.
   *
   * @return array<int, array<string, mixed>>
   *   Duplicates with path, langcode, alias_count, aliases (array), ordered
   *   by alias_count desc.
   */
  protected function findDuplicateAliasesPerEntity(array $aliases): array {
    /** @var array<string, array{path: string, langcode: string, aliases: array<int, string>}> $groups */
    $groups = [];
    foreach ($aliases as $alias) {
      $path = (string) $alias['path'];
      $langcode = (string) $alias['langcode'];
      $value = (string) $alias['alias'];
      if ($path === '') {
        continue;
      }
      $key = $path . "\0" . $langcode;
      if (!isset($groups[$key])) {
        $groups[$key] = ['path' => $path, 'langcode' => $langcode, 'aliases' => []];
      }
      $groups[$key]['aliases'][] = $value;
    }
    $out = [];
    foreach ($groups as $entry) {
      $count = count($entry['aliases']);
      if ($count <= 1) {
        continue;
      }
      $out[] = [
        'path' => $entry['path'],
        'langcode' => $entry['langcode'],
        'alias_count' => $count,
        'aliases' => $entry['aliases'],
      ];
    }
    usort($out, static fn (array $a, array $b): int => $b['alias_count'] <=> $a['alias_count']);
    return $out;
  }

  /**
   * Finds aliases whose path collides with a static Drupal route.
   *
   * Uses the cached path => route_name map so each alias is an O(1) hash
   * lookup against the route table.
   *
   * @param array<int, array<string, mixed>> $aliases
   *   Loaded aliases.
   *
   * @return array<int, array<string, mixed>>
   *   Shadows with alias, route_name, path, langcode.
   */
  protected function findAliasRouteShadows(array $aliases): array {
    $static_routes = $this->getStaticRoutePaths();
    if ($static_routes === []) {
      return [];
    }
    $out = [];
    foreach ($aliases as $alias) {
      $alias_path = (string) $alias['alias'];
      if ($alias_path === '' || !isset($static_routes[$alias_path])) {
        continue;
      }
      $out[] = [
        'alias' => $alias_path,
        'route_name' => $static_routes[$alias_path],
        'path' => (string) $alias['path'],
        'langcode' => (string) $alias['langcode'],
      ];
    }
    return $out;
  }

  /**
   * Finds aliases whose target entity has been deleted (stale alias).
   *
   * Unpublished entities are intentionally not flagged: an alias may
   * legitimately stay attached to an entity that is unpublished.
   *
   * @param array<int, array<string, mixed>> $aliases
   *   Loaded aliases.
   *
   * @return array<int, array<string, mixed>>
   *   Stale alias entries, each carrying entity_type and entity_id.
   */
  protected function findStaleAliasTargets(array $aliases): array {
    $stale_by_type = [];
    $this->collectStaleAliasTargets($aliases, $stale_by_type);
    return $this->flattenStaleAliasTargets($stale_by_type);
  }

  /**
   * Adds the stale aliases of one page of rows to an accumulator.
   *
   * The accumulator is grouped by entity type (in order of first appearance
   * of the type among all parsed aliases) and then by entity id (in order of
   * first appearance), so feeding the table page by page yields the same
   * order as processing it in one go.
   *
   * @param array<int, array<string, mixed>> $aliases
   *   Alias rows of one page.
   * @param array<string, array<int, array<int, array<string, mixed>>>> $stale_by_type
   *   Accumulator: type => entity id => stale alias rows (by reference).
   */
  protected function collectStaleAliasTargets(array $aliases, array &$stale_by_type): void {
    /** @var array<string, array<int, array<int, array<string, mixed>>>> $by_type */
    $by_type = [];
    foreach ($aliases as $alias) {
      $parsed = $this->parseEntityPath((string) $alias['path']);
      if ($parsed === NULL) {
        continue;
      }
      $stale_by_type[$parsed['type']] ??= [];
      $by_type[$parsed['type']][(int) $parsed['id']][] = $alias;
    }
    foreach ($by_type as $type => $aliases_by_id) {
      // NULL means we cannot prove staleness (unknown type or non-SQL
      // storage); skip the bucket rather than report false positives.
      $exists = $this->checkEntityIdsExist($type, array_keys($aliases_by_id));
      if ($exists === NULL) {
        continue;
      }
      foreach ($aliases_by_id as $id => $rows) {
        if (isset($exists[$id])) {
          continue;
        }
        foreach ($rows as $alias_row) {
          $stale_by_type[$type][$id][] = $alias_row + ['entity_type' => $type, 'entity_id' => (int) $id];
        }
      }
    }
  }

  /**
   * Flattens the stale-alias accumulator into a list.
   *
   * @param array<string, array<int, array<int, array<string, mixed>>>> $stale_by_type
   *   Accumulator filled by collectStaleAliasTargets().
   *
   * @return array<int, array<string, mixed>>
   *   Stale alias entries.
   */
  protected function flattenStaleAliasTargets(array $stale_by_type): array {
    $stale = [];
    foreach ($stale_by_type as $aliases_by_id) {
      foreach ($aliases_by_id as $rows) {
        foreach ($rows as $row) {
          $stale[] = $row;
        }
      }
    }
    return $stale;
  }

  /**
   * Parses a canonical entity path into ['type' => ..., 'id' => ...].
   *
   * @return array{type: string, id: string}|null
   *   Parsed type/id or NULL if the path does not match a known pattern.
   */
  protected function parseEntityPath(string $path): ?array {
    foreach (self::ENTITY_PATH_PATTERNS as $pattern => $type) {
      if (preg_match($pattern, $path, $matches)) {
        return ['type' => $type, 'id' => $matches[1]];
      }
    }
    return NULL;
  }

  /**
   * Finds aliases with formatting issues.
   *
   * @param array<int, array<string, mixed>> $aliases
   *   Loaded aliases.
   *
   * @return array<int, array<string, mixed>>
   *   Issues with alias, path, langcode, issues (array of strings).
   */
  protected function findMalformedAliases(array $aliases): array {
    $out = [];
    foreach ($aliases as $alias) {
      $value = (string) $alias['alias'];
      $issues = $this->aliasFormatIssues($value);
      if (empty($issues)) {
        continue;
      }
      $out[] = [
        'alias' => $value,
        'path' => (string) $alias['path'],
        'langcode' => (string) $alias['langcode'],
        'issues' => $issues,
      ];
    }
    return $out;
  }

  /**
   * Returns a list of format issues for a single alias string.
   *
   * Only structural problems that maintainers consistently act on are
   * reported: empty alias, missing leading slash, consecutive slashes and
   * excessive length. Cosmetic heuristics (mixed case, double hyphens,
   * percent-encoded or whitespace characters) were dropped because they
   * produced findings that were routinely ignored as noise.
   *
   * @return array<int, string>
   *   Human-readable issue tags.
   */
  protected function aliasFormatIssues(string $alias): array {
    if ($alias === '') {
      return ['empty alias'];
    }
    $issues = [];
    if ($alias[0] !== '/') {
      $issues[] = 'missing leading slash';
    }
    if (str_contains($alias, '//')) {
      $issues[] = 'consecutive slashes';
    }
    if (mb_strlen($alias) > self::MAX_ALIAS_LENGTH) {
      $issues[] = 'excessive length';
    }
    return $issues;
  }

  /* ------------------------------------------------------------------ */
  /* Cross group                                                        */
  /* ------------------------------------------------------------------ */

  /**
   * Runs the cross-cutting check (alias ↔ redirect source).
   *
   * @param array<int, array<string, mixed>> $conflicts
   *   Conflicts collected by runAliasGroup() while streaming the aliases.
   * @param array<string, int> $totals
   *   Totals collector (modified by reference).
   * @param array<string, mixed> $details
   *   Details collector (modified by reference).
   * @param array<string, int> $sub_scores
   *   Sub-scores collector (modified by reference).
   */
  protected function runCrossGroup(array $conflicts, array &$totals, array &$details, array &$sub_scores): void {
    $totals['cross_conflicts'] = count($conflicts);
    $details[self::CHECK_CROSS_CONFLICTS] = $conflicts;
    // A redirect hidden by an alias to the same target changes nothing for
    // visitors: it is listed, but only the others lower the score.
    $real = array_filter($conflicts, static fn (array $entry): bool => empty($entry['same_target']));
    $sub_scores[self::CHECK_CROSS_CONFLICTS] = $this->computeCountScore(count($real), [2, 9]);
  }

  /**
   * Finds aliases that hide a redirect with the same source path.
   *
   * On a request, the redirect module first runs the inbound path
   * processors, which turn an alias into its system path, and only then
   * looks the result up as a redirect source (RedirectRequestSubscriber). So
   * where both match, the alias wins and the redirect never fires. Both
   * lookups use the request language with "und" as the fallback
   * (AliasRepository::addLanguageFallback(),
   * RedirectRepository::findMatchingRedirect()), so a pair only meets when
   * the languages are equal or either side is "und"; an alias and a redirect
   * in two different languages answer different requests.
   *
   * When the redirect leads to the alias's own system path, the hidden
   * redirect changes nothing for visitors: it is flagged as same_target.
   *
   * @param array<string, array<string, array{rid: int, target: ?string}>> $sources
   *   Normalized redirect source => language => rid and destination key.
   * @param array<int, array<string, mixed>> $aliases
   *   Alias rows (one page or the whole set).
   *
   * @return array<int, array<string, mixed>>
   *   Conflicts with normalized_path, rid, alias_id, alias_target, langcode
   *   (of the alias), redirect_langcode and same_target.
   */
  protected function findAliasRedirectConflicts(array $sources, array $aliases): array {
    $out = [];
    if ($sources === [] || $aliases === []) {
      return $out;
    }
    foreach ($aliases as $alias) {
      $alias_norm = $this->normalizePath((string) $alias['alias']);
      if (!isset($sources[$alias_norm])) {
        continue;
      }
      $langcode = (string) $alias['langcode'];
      $target = $this->aliasTargetKey((string) $alias['path']);
      foreach ($sources[$alias_norm] as $redirect_langcode => $redirect) {
        $redirect_langcode = (string) $redirect_langcode;
        if (!$this->languagesOverlap($langcode, $redirect_langcode)) {
          continue;
        }
        $out[] = [
          'normalized_path' => $alias_norm,
          'rid' => $redirect['rid'],
          'alias_id' => (int) $alias['id'],
          'alias_target' => (string) $alias['path'],
          'langcode' => $langcode,
          'redirect_langcode' => $redirect_langcode,
          'same_target' => $redirect['target'] === $target,
        ];
      }
    }
    return $out;
  }

  /**
   * Tells whether an alias and a redirect can match the same request.
   *
   * @param string $alias_langcode
   *   The alias language.
   * @param string $redirect_langcode
   *   The redirect language.
   */
  protected function languagesOverlap(string $alias_langcode, string $redirect_langcode): bool {
    return $alias_langcode === $redirect_langcode
      || $alias_langcode === LanguageInterface::LANGCODE_NOT_SPECIFIED
      || $redirect_langcode === LanguageInterface::LANGCODE_NOT_SPECIFIED;
  }

  /* ------------------------------------------------------------------ */
  /* Scoring                                                            */
  /* ------------------------------------------------------------------ */

  /**
   * Computes the redirect-loops sub-score.
   *
   * Treated as critical: any loop drops the score immediately, more loops
   * push it further down.
   */
  protected function computeLoopsScore(int $loops): int {
    return match (TRUE) {
      $loops === 0 => 100,
      $loops <= 2 => 50,
      $loops <= 5 => 30,
      default => 10,
    };
  }

  /**
   * Score derived from a "broken/total" percentage.
   */
  protected function computeBrokenScore(int $broken, int $total): int {
    if ($total === 0 || $broken === 0) {
      return 100;
    }
    $pct = ($broken / $total) * 100;
    return match (TRUE) {
      $pct >= 20 => 30,
      $pct >= 10 => 50,
      $pct >= 5 => 70,
      default => 85,
    };
  }

  /**
   * Score derived from a count using two thresholds.
   *
   * @param int $count
   *   Offending count.
   * @param array{0: int, 1: int} $thresholds
   *   Low/high thresholds.
   */
  protected function computeCountScore(int $count, array $thresholds): int {
    if ($count === 0) {
      return 100;
    }
    if ($count <= $thresholds[0]) {
      return 80;
    }
    if ($count <= $thresholds[1]) {
      return 60;
    }
    return 40;
  }

  /* ------------------------------------------------------------------ */
  /* Audit-module structures                                            */
  /* ------------------------------------------------------------------ */

  /**
   * {@inheritdoc}
   *
   * Forces section order (redirect group → alias group → cross → overview).
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array keyed by check id in the desired order.
   */
  public function buildDetailedResults(array $data): array {
    $build = parent::buildDetailedResults($data);
    $sorted = [];
    foreach (array_keys($this->getAuditChecks()) as $check_id) {
      if (isset($build[$check_id])) {
        $sorted[$check_id] = $build[$check_id];
      }
    }
    foreach ($build as $check_id => $section) {
      if (!isset($sorted[$check_id])) {
        $sorted[$check_id] = $section;
      }
    }
    return $sorted;
  }

  /**
   * {@inheritdoc}
   *
   * Sections appear conditionally based on which modules are enabled.
   */
  public function getAuditChecks(): array {
    $weights = $this->activeWeights();
    $checks = [];

    if ($this->moduleHandler->moduleExists('redirect')) {
      $checks[self::CHECK_REDIRECT_LOOPS] = $this->buildCheckMeta(
        self::CHECK_REDIRECT_LOOPS,
        $this->t('Redirect loops'),
        $this->t('Cycles in the redirect graph of up to @n nodes: direct self-redirects (A → A), 2-node loops (A → B → A) and longer cycles. Any cycle traps the browser in an infinite redirect and breaks the affected URL.', ['@n' => self::MAX_LOOP_DEPTH]),
        $weights,
      );
      $checks[self::CHECK_REDIRECT_BROKEN] = $this->buildCheckMeta(
        self::CHECK_REDIRECT_BROKEN,
        $this->t('Redirect broken destinations'),
        $this->t('Enabled redirects whose destination cannot be resolved: empty URI, malformed entity reference, target entity that has been deleted, route name that no longer exists, or internal path that matches no Drupal route or alias. Visiting these URLs returns a 404.'),
        $weights,
      );
      $checks[self::CHECK_REDIRECT_DUPLICATES] = $this->buildCheckMeta(
        self::CHECK_REDIRECT_DUPLICATES,
        $this->t('Redirect duplicate sources'),
        $this->t('A single source path mapped by more than one enabled redirect row. Drupal will use whichever row wins the lookup, leaving the others as silent dead config that is hard to audit and easy to break inadvertently when editing one of them.'),
        $weights,
      );
    }

    if ($this->moduleHandler->moduleExists('path_alias')) {
      $checks[self::CHECK_ALIAS_DUPLICATES] = $this->buildCheckMeta(
        self::CHECK_ALIAS_DUPLICATES,
        $this->t('Alias duplicates'),
        $this->t('Two situations are reported here: the same alias mapped to several system paths (navigation roulette — the same URL serves different content depending on which row wins) and the same system path with several alternative aliases (content reachable from multiple URLs, which dilutes SEO and confuses link sharing).'),
        $weights,
      );
      $checks[self::CHECK_ALIAS_SHADOWING] = $this->buildCheckMeta(
        self::CHECK_ALIAS_SHADOWING,
        $this->t('Alias route shadowing'),
        $this->t('Alias paths that collide with a static Drupal route (e.g. an alias on /admin or /user/login). The router resolves the route first, so the alias becomes unreachable and the configured target is effectively orphaned.'),
        $weights,
      );
      $checks[self::CHECK_ALIAS_BROKEN] = $this->buildCheckMeta(
        self::CHECK_ALIAS_BROKEN,
        $this->t('Alias broken targets'),
        $this->t('Aliases whose system path points to an entity that no longer exists (stale aliases left behind after the original node, term or user was deleted). Unpublished entities are intentionally NOT flagged: an alias may legitimately stay attached to an unpublished entity.'),
        $weights,
      );
      $checks[self::CHECK_ALIAS_MALFORMED] = $this->buildCheckMeta(
        self::CHECK_ALIAS_MALFORMED,
        $this->t('Alias formatting issues'),
        $this->t('Aliases with structural problems: empty, missing the leading slash, containing consecutive slashes (//) or exceeding a reasonable length. These typically indicate Pathauto patterns with empty tokens or malformed aliases entered manually.'),
        $weights,
      );
    }

    if ($this->moduleHandler->moduleExists('redirect') && $this->moduleHandler->moduleExists('path_alias')) {
      $checks[self::CHECK_CROSS_CONFLICTS] = $this->buildCheckMeta(
        self::CHECK_CROSS_CONFLICTS,
        $this->t('Alias / redirect conflicts'),
        $this->t('Paths that exist both as a redirect source and as a path alias in overlapping languages (the same language, or either one language-neutral). The alias wins and the redirect never fires; this hides bugs because deleting the wrong one looks harmless until the surviving rule is changed. A redirect to the same target as the alias is only reported as a notice and does not lower the score.'),
        $weights,
      );
    }

    $checks[self::CHECK_OVERVIEW] = [
      'label' => $this->t('Overview'),
      'description' => $this->t('Combined view of all URL checks with totals and per-check scores.'),
      'file_key' => self::CHECK_OVERVIEW,
      'affects_score' => FALSE,
    ];

    return $checks;
  }

  /**
   * Builds a single check definition.
   *
   * @param string $check_id
   *   Check id.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   Section label.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $description
   *   Section description.
   * @param array<string, int> $weights
   *   Active weights map.
   *
   * @return array<string, mixed>
   *   Check definition.
   */
  protected function buildCheckMeta(string $check_id, TranslatableMarkup $label, TranslatableMarkup $description, array $weights): array {
    $weight = (int) ($weights[$check_id] ?? 0);
    return [
      'label' => $label,
      'description' => $this->t('@desc Weighted at @w% in the analyzer total.', [
        '@desc' => $description,
        '@w' => $weight,
      ]),
      'file_key' => $check_id,
      'affects_score' => TRUE,
      'score_factor_key' => $check_id,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    return match ($check_id) {
      self::CHECK_OVERVIEW => $this->buildOverviewContent($data),
      self::CHECK_REDIRECT_LOOPS => $this->buildRedirectLoopsContent($data),
      self::CHECK_REDIRECT_BROKEN => $this->buildRedirectBrokenContent($data),
      self::CHECK_REDIRECT_DUPLICATES => $this->buildRedirectDuplicatesContent($data),
      self::CHECK_ALIAS_DUPLICATES => $this->buildAliasDuplicatesContent($data),
      self::CHECK_ALIAS_SHADOWING => $this->buildAliasShadowingContent($data),
      self::CHECK_ALIAS_BROKEN => $this->buildAliasBrokenContent($data),
      self::CHECK_ALIAS_MALFORMED => $this->buildAliasMalformedContent($data),
      self::CHECK_CROSS_CONFLICTS => $this->buildCrossConflictsContent($data),
      default => [],
    };
  }

  /**
   * Builds the score factors structure.
   *
   * @param array<string, int> $sub_scores
   *   Sub-scores keyed by check id.
   * @param array<string, int> $weights
   *   Active weights keyed by check id.
   * @param array<string, int> $totals
   *   Counters for description text.
   *
   * @return array<string, array<string, mixed>>
   *   Score factors.
   */
  protected function buildScoreFactors(array $sub_scores, array $weights, array $totals): array {
    $factors = [];
    foreach ($weights as $check_id => $weight) {
      $factors[$check_id] = [
        'score' => $sub_scores[$check_id] ?? 100,
        'weight' => $weight,
        'label' => $this->getCheckShortLabel($check_id),
        'description' => $this->getFactorDescription($check_id, $totals),
      ];
    }
    return $factors;
  }

  /**
   * Returns the short label of a check (used in score factors).
   */
  protected function getCheckShortLabel(string $check_id): string {
    return match ($check_id) {
      self::CHECK_REDIRECT_LOOPS => (string) $this->t('Redirect loops'),
      self::CHECK_REDIRECT_BROKEN => (string) $this->t('Redirect broken'),
      self::CHECK_REDIRECT_DUPLICATES => (string) $this->t('Redirect duplicates'),
      self::CHECK_ALIAS_DUPLICATES => (string) $this->t('Alias duplicates'),
      self::CHECK_ALIAS_SHADOWING => (string) $this->t('Alias shadowing'),
      self::CHECK_ALIAS_BROKEN => (string) $this->t('Alias broken'),
      self::CHECK_ALIAS_MALFORMED => (string) $this->t('Alias malformed'),
      self::CHECK_CROSS_CONFLICTS => (string) $this->t('Alias/redirect conflicts'),
      default => $check_id,
    };
  }

  /**
   * Builds a one-line factor description.
   *
   * @param string $check_id
   *   Check id.
   * @param array<string, int> $totals
   *   Counters from analyze().
   */
  protected function getFactorDescription(string $check_id, array $totals): string {
    return match ($check_id) {
      self::CHECK_REDIRECT_LOOPS => $this->plainText($this->t('@n loops', [
        '@n' => $totals['redirect_loops'] ?? 0,
      ])),
      self::CHECK_REDIRECT_BROKEN => $this->plainText($this->t('@n broken of @t', [
        '@n' => $totals['redirect_broken'] ?? 0,
        '@t' => $totals['redirects'] ?? 0,
      ])),
      self::CHECK_REDIRECT_DUPLICATES => $this->plainText($this->t('@n duplicate sources', [
        '@n' => $totals['redirect_duplicates'] ?? 0,
      ])),
      self::CHECK_ALIAS_DUPLICATES => $this->plainText($this->t('@c collisions, @d per entity', [
        '@c' => $totals['alias_collisions'] ?? 0,
        '@d' => $totals['alias_dup_per_entity'] ?? 0,
      ])),
      self::CHECK_ALIAS_SHADOWING => $this->plainText($this->t('@n shadowing route', [
        '@n' => $totals['alias_shadowing'] ?? 0,
      ])),
      self::CHECK_ALIAS_BROKEN => $this->plainText($this->t('@n stale aliases', [
        '@n' => $totals['alias_stale'] ?? 0,
      ])),
      self::CHECK_ALIAS_MALFORMED => $this->plainText($this->t('@n malformed', [
        '@n' => $totals['alias_malformed'] ?? 0,
      ])),
      self::CHECK_CROSS_CONFLICTS => $this->plainText($this->t('@n conflicts', [
        '@n' => $totals['cross_conflicts'] ?? 0,
      ])),
      default => '',
    };
  }

  /**
   * Severity assigned to each kind of finding.
   *
   * Used by buildItemsPerCheck() so detection methods don't need to repeat
   * severity classification. The same constant drives the listing-page
   * counters, so changing a value here updates both sides at once.
   */
  protected const FINDING_SEVERITIES = [
    'redirect_loop' => 'error',
    'redirect_broken' => 'error',
    'redirect_duplicate_source' => 'warning',
    'alias_collision' => 'error',
    'alias_duplicate_per_entity' => 'warning',
    'alias_route_shadow' => 'error',
    'alias_stale' => 'error',
    'alias_malformed' => 'notice',
    'alias_redirect_conflict' => 'warning',
    'alias_redirect_conflict_same_target' => 'notice',
  ];

  /**
   * Result item code of each kind of finding (keys as FINDING_SEVERITIES).
   */
  protected const FINDING_CODES = [
    'redirect_loop' => 'REDIRECT_LOOP',
    'redirect_broken' => 'REDIRECT_BROKEN',
    'redirect_duplicate_source' => 'REDIRECT_DUPLICATE_SOURCE',
    'alias_collision' => 'ALIAS_COLLISION',
    'alias_duplicate_per_entity' => 'ALIAS_DUPLICATE_PER_ENTITY',
    'alias_route_shadow' => 'ALIAS_ROUTE_SHADOW',
    'alias_stale' => 'ALIAS_STALE',
    'alias_malformed' => 'ALIAS_MALFORMED',
    'alias_redirect_conflict' => 'ALIAS_REDIRECT_CONFLICT',
    'alias_redirect_conflict_same_target' => 'ALIAS_REDIRECT_CONFLICT',
  ];

  /**
   * Builds per-check result items ready for the audit runner.
   *
   * The runner derives the listing-page totals (errors / warnings /
   * notices) by counting severities of items in _files[$check]['results'],
   * so detail-page findings only show up in those counters if they are
   * also emitted here.
   *
   * @param array<string, mixed> $details
   *   Detail data from analyze().
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Result items keyed by check id.
   */
  protected function buildItemsPerCheck(array $details): array {
    $alias_duplicates = $details[self::CHECK_ALIAS_DUPLICATES] ?? [];
    // Each group: check id, finding kind (see FINDING_SEVERITIES), entries.
    $groups = [
      [self::CHECK_REDIRECT_LOOPS, 'redirect_loop', $details[self::CHECK_REDIRECT_LOOPS] ?? []],
      [self::CHECK_REDIRECT_BROKEN, 'redirect_broken', $details[self::CHECK_REDIRECT_BROKEN] ?? []],
      [self::CHECK_REDIRECT_DUPLICATES, 'redirect_duplicate_source', $details[self::CHECK_REDIRECT_DUPLICATES] ?? []],
      [self::CHECK_ALIAS_DUPLICATES, 'alias_collision', $alias_duplicates['collisions'] ?? []],
      [self::CHECK_ALIAS_DUPLICATES, 'alias_duplicate_per_entity', $alias_duplicates['per_entity'] ?? []],
      [self::CHECK_ALIAS_SHADOWING, 'alias_route_shadow', $details[self::CHECK_ALIAS_SHADOWING] ?? []],
      [self::CHECK_ALIAS_BROKEN, 'alias_stale', $details[self::CHECK_ALIAS_BROKEN] ?? []],
      [self::CHECK_ALIAS_MALFORMED, 'alias_malformed', $details[self::CHECK_ALIAS_MALFORMED] ?? []],
      [self::CHECK_CROSS_CONFLICTS, 'alias_redirect_conflict', $details[self::CHECK_CROSS_CONFLICTS] ?? []],
    ];

    $items = [];
    foreach ($groups as [$check_id, $kind, $entries]) {
      foreach ($entries as $entry) {
        $items[$check_id][] = $this->buildFindingItem($kind, $entry);
      }
    }
    return $items;
  }

  /**
   * Builds the result item of one finding.
   *
   * @param string $kind
   *   Finding kind, a key of FINDING_SEVERITIES.
   * @param array<string, mixed> $entry
   *   The detail entry of the finding.
   *
   * @return array<string, mixed>
   *   Result item.
   */
  private function buildFindingItem(string $kind, array $entry): array {
    if ($kind === 'alias_redirect_conflict' && !empty($entry['same_target'])) {
      $kind = 'alias_redirect_conflict_same_target';
    }
    return $this->createResultItem(
      self::FINDING_SEVERITIES[$kind],
      self::FINDING_CODES[$kind],
      $this->formatFindingMessage($kind, $entry),
      $entry,
    );
  }

  /**
   * Builds the plain-text message of one finding.
   *
   * @param string $kind
   *   Finding kind, a key of FINDING_SEVERITIES.
   * @param array<string, mixed> $entry
   *   The detail entry of the finding.
   */
  private function formatFindingMessage(string $kind, array $entry): string {
    return match ($kind) {
      'redirect_loop', 'redirect_broken', 'redirect_duplicate_source' => $this->formatRedirectFindingMessage($kind, $entry),
      'alias_redirect_conflict', 'alias_redirect_conflict_same_target' => $this->formatConflictFindingMessage($kind, $entry),
      default => $this->formatAliasFindingMessage($kind, $entry),
    };
  }

  /**
   * Builds the plain-text message of a redirect finding.
   *
   * @param string $kind
   *   Finding kind, a key of FINDING_SEVERITIES.
   * @param array<string, mixed> $entry
   *   The detail entry of the finding.
   */
  private function formatRedirectFindingMessage(string $kind, array $entry): string {
    return match ($kind) {
      'redirect_loop' => sprintf('Redirect loop (%d %s): %s', (int) ($entry['length'] ?? 0), ($entry['length'] ?? 0) === 1 ? 'node' : 'nodes', $this->formatCycle((array) ($entry['cycle'] ?? []))),
      'redirect_broken' => sprintf('Redirect from "%s" → %s (%s)', (string) $entry['source'], (string) $entry['uri'], (string) ($entry['reason'] ?? 'unresolved')),
      default => sprintf('Source "%s" used by %d redirect rows', (string) $entry['source'], (int) ($entry['count'] ?? 0)),
    };
  }

  /**
   * Builds the plain-text message of an alias finding.
   *
   * @param string $kind
   *   Finding kind, a key of FINDING_SEVERITIES.
   * @param array<string, mixed> $entry
   *   The detail entry of the finding.
   */
  private function formatAliasFindingMessage(string $kind, array $entry): string {
    return match ($kind) {
      'alias_collision' => sprintf('Alias "%s" maps to %d paths: %s', (string) $entry['alias'], (int) ($entry['path_count'] ?? 0), $this->joinStrings($entry['paths'] ?? [])),
      'alias_duplicate_per_entity' => sprintf('System path "%s" has %d aliases: %s', (string) $entry['path'], (int) ($entry['alias_count'] ?? 0), $this->joinStrings($entry['aliases'] ?? [])),
      'alias_route_shadow' => sprintf('Alias "%s" shadows route "%s"', (string) $entry['alias'], (string) ($entry['route_name'] ?? '')),
      'alias_stale' => sprintf('Alias "%s" → %s (%s %d not found)', (string) $entry['alias'], (string) $entry['path'], (string) ($entry['entity_type'] ?? '?'), (int) ($entry['entity_id'] ?? 0)),
      default => sprintf('Alias "%s": %s', (string) $entry['alias'], $this->joinStrings($entry['issues'] ?? [])),
    };
  }

  /**
   * Builds the plain-text message of an alias / redirect conflict finding.
   *
   * @param string $kind
   *   Finding kind, a key of FINDING_SEVERITIES.
   * @param array<string, mixed> $entry
   *   The detail entry of the finding.
   */
  private function formatConflictFindingMessage(string $kind, array $entry): string {
    $format = $kind === 'alias_redirect_conflict_same_target'
      ? 'Path "%s" exists as both a redirect source (rid %d) and a path alias to the same target; the alias wins and the redirect never fires'
      : 'Path "%s" exists as both a redirect source (rid %d) and a path alias; the alias wins and the redirect never fires';
    return sprintf($format, (string) $entry['normalized_path'], (int) ($entry['rid'] ?? 0));
  }

  /**
   * Joins a list of values into a comma-separated string.
   *
   * @param mixed $values
   *   The values; a non-array is treated as a one-element list.
   */
  private function joinStrings(mixed $values): string {
    return implode(', ', array_map('strval', (array) $values));
  }

  /**
   * Builds the _files structure consumed by the audit module.
   *
   * @param array<string, array<int, array<string, mixed>>> $items_per_check
   *   Result items keyed by check id.
   *
   * @return array<string, array<string, mixed>>
   *   Files structure keyed by check id.
   */
  protected function buildFiles(array $items_per_check): array {
    $files = [self::CHECK_OVERVIEW => $this->createResult([], 0, 0, 0)];
    foreach (array_keys(self::BASE_WEIGHTS) as $check_id) {
      $items = $items_per_check[$check_id] ?? [];
      $counts = ['error' => 0, 'warning' => 0, 'notice' => 0];
      foreach ($items as $item) {
        $severity = (string) ($item['severity'] ?? '');
        if (isset($counts[$severity])) {
          $counts[$severity]++;
        }
      }
      $files[$check_id] = $this->createResult($items, $counts['error'], $counts['warning'], $counts['notice']);
    }
    return $files;
  }

  /* ------------------------------------------------------------------ */
  /* Render helpers                                                     */
  /*                                                                    */
  /* buildXxxContent() must return only the INNER render array; the     */
  /* outer fieldset is added by AuditAnalyzerBase::buildCheckSection    */
  /* from the metadata in getAuditChecks(). Wrapping again here would   */
  /* duplicate the fieldset.                                            */
  /* ------------------------------------------------------------------ */

  /**
   * Renders a findings table, or an "empty" message when there are none.
   *
   * At most DISPLAY_LIMIT rows are rendered; when there are more, a note
   * with the exact number of hidden findings follows the table.
   *
   * @param array<int, array<string, mixed>> $findings
   *   Findings to render.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $empty_message
   *   Message shown when there are no findings.
   * @param array<int, array{label: string|\Drupal\Core\StringTranslation\TranslatableMarkup, align?: string}> $columns
   *   Column definitions in left-to-right order.
   * @param callable $row_builder
   *   Callback fn(array $finding): array<int, mixed> returning cell values in
   *   the same order as $columns.
   * @param string|null $row_severity
   *   Row severity for visual highlight ('error' / 'warning' / 'notice'),
   *   or NULL for no highlight.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function renderFindingsTable(
    array $findings,
    TranslatableMarkup $empty_message,
    array $columns,
    callable $row_builder,
    ?string $row_severity = NULL,
  ): array {
    if (empty($findings)) {
      return ['#type' => 'html_tag', '#tag' => 'p', '#value' => $empty_message];
    }
    $headers = [];
    foreach ($columns as $column) {
      $headers[] = $this->ui->header((string) $column['label'], $column['align'] ?? 'left');
    }
    $rows = [];
    foreach (array_slice($findings, 0, static::DISPLAY_LIMIT) as $finding) {
      $cells = [];
      foreach ($row_builder($finding) as $i => $value) {
        $align = $columns[$i]['align'] ?? 'left';
        // Finding values are site-derived plain text (aliases, paths, URIs).
        $cells[] = $this->ui->cell(Html::escape((string) $value), $align === 'right' ? ['align' => 'right'] : []);
      }
      $rows[] = $this->ui->row($cells, $row_severity);
    }
    $table = $this->ui->table($headers, $rows);
    $total = count($findings);
    if ($total <= static::DISPLAY_LIMIT) {
      return $table;
    }
    return [
      'table' => $table,
      'more' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Showing the first @shown of @total findings; @more more are not listed. Run "drush audit:run url --format=json" for the complete list.', [
          '@shown' => static::DISPLAY_LIMIT,
          '@total' => $total,
          '@more' => $total - static::DISPLAY_LIMIT,
        ]),
      ],
    ];
  }

  /* ------------------------------------------------------------------ */
  /* Render: section builders                                           */
  /* ------------------------------------------------------------------ */

  /**
   * Builds the overview section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildOverviewContent(array $data): array {
    $totals = $data['totals'] ?? [];
    $weights = $data['weights'] ?? [];
    $modules = $data['modules'] ?? ['redirect' => FALSE, 'path_alias' => FALSE];

    $headers = [
      $this->ui->header((string) $this->t('Check')),
      $this->ui->header((string) $this->t('Findings'), 'right'),
    ];

    $rows = [];
    foreach (array_keys($weights) as $check_id) {
      $check_id = (string) $check_id;
      $rows[] = $this->ui->row([
        $this->ui->cell($this->getCheckShortLabel($check_id)),
        $this->ui->cell(Html::escape($this->getFactorDescription($check_id, $totals)), ['align' => 'right']),
      ]);
    }

    $module_state = $this->t('Detected modules: redirect=@r, path_alias=@a.', [
      '@r' => $modules['redirect'] ? $this->t('on') : $this->t('off'),
      '@a' => $modules['path_alias'] ? $this->t('on') : $this->t('off'),
    ]);

    $summary = $this->t('Analyzed @r redirects and @a aliases.', [
      '@r' => number_format((int) ($totals['redirects'] ?? 0)),
      '@a' => number_format((int) ($totals['aliases'] ?? 0)),
    ]);

    return [
      'modules' => [
        '#type' => 'inline_template',
        '#template' => '<p>{{ msg }}</p>',
        '#context' => ['msg' => $module_state],
      ],
      'summary' => [
        '#type' => 'inline_template',
        '#template' => '<p>{{ msg }}</p>',
        '#context' => ['msg' => $summary],
      ],
      'table' => $this->ui->table($headers, $rows),
    ];
  }

  /**
   * Builds the redirect-loops section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildRedirectLoopsContent(array $data): array {
    return $this->renderFindingsTable(
      (array) ($data['details'][self::CHECK_REDIRECT_LOOPS] ?? []),
      $this->t('No redirect loops detected.'),
      [
        ['label' => $this->t('Cycle')],
        ['label' => $this->t('Length'), 'align' => 'right'],
      ],
      fn ($entry) => [
        $this->formatCycle((array) ($entry['cycle'] ?? [])),
        (string) (int) ($entry['length'] ?? 0),
      ],
      'error',
    );
  }

  /**
   * Builds the redirect broken-destinations section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildRedirectBrokenContent(array $data): array {
    return $this->renderFindingsTable(
      (array) ($data['details'][self::CHECK_REDIRECT_BROKEN] ?? []),
      $this->t('No broken redirect destinations detected.'),
      [
        ['label' => $this->t('Source')],
        ['label' => $this->t('Destination URI')],
        ['label' => $this->t('Reason')],
      ],
      fn ($entry) => [
        (string) $entry['source'],
        (string) $entry['uri'],
        (string) ($entry['reason'] ?? ''),
      ],
      'error',
    );
  }

  /**
   * Builds the redirect duplicate-sources section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildRedirectDuplicatesContent(array $data): array {
    return $this->renderFindingsTable(
      (array) ($data['details'][self::CHECK_REDIRECT_DUPLICATES] ?? []),
      $this->t('No duplicate redirect sources detected.'),
      [
        ['label' => $this->t('Source')],
        ['label' => $this->t('Occurrences'), 'align' => 'right'],
      ],
      fn ($entry) => [
        (string) $entry['source'],
        number_format((int) $entry['count']),
      ],
      'warning',
    );
  }

  /* ------------------------------------------------------------------ */
  /* Render: alias sections                                             */
  /* ------------------------------------------------------------------ */

  /**
   * Builds the alias-duplicates section (collisions + per-entity).
   *
   * The two sub-tables appear sequentially under inline H3 headings; no
   * extra fieldset is wrapped, since the outer section already provides
   * one (see the "Render helpers" block).
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildAliasDuplicatesContent(array $data): array {
    $details = $data['details'][self::CHECK_ALIAS_DUPLICATES] ?? ['collisions' => [], 'per_entity' => []];
    $collisions = (array) ($details['collisions'] ?? []);
    $per_entity = (array) ($details['per_entity'] ?? []);

    if (empty($collisions) && empty($per_entity)) {
      return [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('No alias duplicates detected.'),
      ];
    }
    $content = [];
    if (!empty($collisions)) {
      $content['collisions_heading'] = [
        '#type' => 'html_tag',
        '#tag' => 'h3',
        '#value' => $this->t('Same alias on multiple paths (@n)', ['@n' => count($collisions)]),
      ];
      $content['collisions_table'] = $this->renderAliasCollisionsTable($collisions);
    }
    if (!empty($per_entity)) {
      $content['per_entity_heading'] = [
        '#type' => 'html_tag',
        '#tag' => 'h3',
        '#value' => $this->t('Multiple aliases per entity (@n)', ['@n' => count($per_entity)]),
      ];
      $content['per_entity_table'] = $this->renderAliasPerEntityTable($per_entity);
    }
    return $content;
  }

  /**
   * Renders the alias collisions table (no wrapping fieldset).
   *
   * @param array<int, array<string, mixed>> $collisions
   *   Collision entries (assumed non-empty by caller).
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function renderAliasCollisionsTable(array $collisions): array {
    return $this->renderFindingsTable(
      $collisions,
      $this->t('No alias collisions.'),
      [
        ['label' => $this->t('Alias')],
        ['label' => $this->t('Language')],
        ['label' => $this->t('Mapped to')],
        ['label' => $this->t('Distinct paths'), 'align' => 'right'],
      ],
      fn ($entry) => [
        (string) $entry['alias'],
        (string) $entry['langcode'],
        implode(', ', array_map('strval', (array) ($entry['paths'] ?? []))),
        (string) (int) ($entry['path_count'] ?? 0),
      ],
      'error',
    );
  }

  /**
   * Renders the per-entity duplicate-aliases table (no wrapping fieldset).
   *
   * @param array<int, array<string, mixed>> $entries
   *   Per-entity duplicate entries (assumed non-empty by caller).
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function renderAliasPerEntityTable(array $entries): array {
    return $this->renderFindingsTable(
      $entries,
      $this->t('No system paths with multiple aliases.'),
      [
        ['label' => $this->t('System path')],
        ['label' => $this->t('Language')],
        ['label' => $this->t('Aliases')],
        ['label' => $this->t('Count'), 'align' => 'right'],
      ],
      fn ($entry) => [
        (string) $entry['path'],
        (string) $entry['langcode'],
        implode(', ', array_map('strval', (array) ($entry['aliases'] ?? []))),
        (string) (int) ($entry['alias_count'] ?? 0),
      ],
      'warning',
    );
  }

  /**
   * Builds the alias-shadowing section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildAliasShadowingContent(array $data): array {
    return $this->renderFindingsTable(
      (array) ($data['details'][self::CHECK_ALIAS_SHADOWING] ?? []),
      $this->t('No aliases shadow Drupal routes.'),
      [
        ['label' => $this->t('Alias')],
        ['label' => $this->t('Shadowed route')],
        ['label' => $this->t('Pointing to')],
        ['label' => $this->t('Language')],
      ],
      fn ($entry) => [
        (string) $entry['alias'],
        (string) $entry['route_name'],
        (string) $entry['path'],
        (string) $entry['langcode'],
      ],
      'error',
    );
  }

  /**
   * Builds the alias broken-targets section (stale aliases only).
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildAliasBrokenContent(array $data): array {
    return $this->renderFindingsTable(
      (array) ($data['details'][self::CHECK_ALIAS_BROKEN] ?? []),
      $this->t('No aliases pointing to deleted entities.'),
      [
        ['label' => $this->t('Alias')],
        ['label' => $this->t('System path')],
        ['label' => $this->t('Entity type')],
        ['label' => $this->t('Entity ID'), 'align' => 'right'],
      ],
      fn ($entry) => [
        (string) $entry['alias'],
        (string) $entry['path'],
        (string) ($entry['entity_type'] ?? ''),
        (string) (int) ($entry['entity_id'] ?? 0),
      ],
      'error',
    );
  }

  /**
   * Builds the alias-malformed section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildAliasMalformedContent(array $data): array {
    return $this->renderFindingsTable(
      (array) ($data['details'][self::CHECK_ALIAS_MALFORMED] ?? []),
      $this->t('No alias formatting issues detected.'),
      [
        ['label' => $this->t('Alias')],
        ['label' => $this->t('System path')],
        ['label' => $this->t('Issues')],
      ],
      fn ($entry) => [
        (string) $entry['alias'],
        (string) $entry['path'],
        implode(', ', array_map('strval', (array) ($entry['issues'] ?? []))),
      ],
      'notice',
    );
  }

  /**
   * Builds the cross-conflicts section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildCrossConflictsContent(array $data): array {
    return $this->renderFindingsTable(
      (array) ($data['details'][self::CHECK_CROSS_CONFLICTS] ?? []),
      $this->t('No paths exist as both a redirect source and a path alias.'),
      [
        ['label' => $this->t('Path')],
        ['label' => $this->t('Redirect rid'), 'align' => 'right'],
        ['label' => $this->t('Alias resolves to')],
        ['label' => $this->t('Alias language')],
        ['label' => $this->t('Redirect language')],
      ],
      fn ($entry) => [
        (string) $entry['normalized_path'],
        (string) (int) ($entry['rid'] ?? 0),
        (string) ($entry['alias_target'] ?? ''),
        (string) ($entry['langcode'] ?? ''),
        (string) ($entry['redirect_langcode'] ?? ''),
      ],
      'warning',
    );
  }

}
