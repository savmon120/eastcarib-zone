<?php

declare(strict_types=1);

namespace Drupal\audit\Service;

use Drupal\audit\AuditAnalyzerInterface;
use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Psr\Log\LoggerInterface;

/**
 * Service for running audit analyzers.
 *
 * Executes analyzers and returns AI-optimized structured results.
 * Stores scores in State API for dashboard display.
 *
 * The returned array structure is designed to be consumed by both:
 * - Drush CLI (JSON output for AI/automation)
 * - Frontend UI (render arrays via AuditComponentBuilder)
 */
class AuditRunner {

  use WeightedScoreTrait;

  /**
   * Seconds after which a lock left by an analyzer run expires.
   *
   * Locks are also released at the end of the request that took them, so
   * this only matters if that request dies without running its shutdown
   * functions.
   */
  protected const LOCK_TIMEOUT = 3600;

  /**
   * Valid severity levels for findings.
   */
  protected const VALID_SEVERITIES = ['error', 'warning', 'notice', 'info'];

  /**
   * Valid category values for findings.
   */
  protected const VALID_CATEGORIES = [
    'security',
    'performance',
    'compatibility',
    'best_practice',
  ];

  /**
   * Constructs an AuditRunner.
   *
   * @param \Drupal\audit\AuditAnalyzerPluginManager $pluginManager
   *   The plugin manager.
   * @param \Drupal\audit\Service\AuditScoreStorage $scoreStorage
   *   The score storage service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param \Drupal\Core\Lock\LockBackendInterface|null $lock
   *   The lock backend, used to run each analyzer once at a time.
   */
  public function __construct(
    protected readonly AuditAnalyzerPluginManager $pluginManager,
    protected readonly AuditScoreStorage $scoreStorage,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly LoggerInterface $logger,
    protected readonly ?LockBackendInterface $lock = NULL,
  ) {}

  /**
   * Runs a specific analyzer and returns AI-optimized results.
   *
   * Returns a structured array with consistent, predictable fields optimized
   * for both human consumption (Drush CLI) and machine parsing (AI/API).
   *
   * The returned structure contains:
   * - audit_id: The analyzer plugin ID.
   * - audit_name: Human-readable label.
   * - description: What this analyzer checks.
   * - timestamp: ISO 8601 formatted execution time.
   * - status: "completed", "requirements_not_met", or "error".
   * - score: Object with total, max, grade, and factors array.
   * - summary: Counts of errors, warnings, notices, and total_issues.
   * - findings: Array of structured finding objects.
   * - metadata: Execution metrics (drupal_version, timing, memory).
   * - _files: (internal) Preserved for UI rendering, not for JSON output.
   *
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   * @param bool $save_score
   *   Whether to save the score to State API.
   *
   * @return array<string, mixed>|null
   *   The AI-optimized analysis results or NULL on failure.
   */
  public function runAnalyzer(string $analyzer_id, bool $save_score = TRUE): ?array {
    $start_time = microtime(TRUE);
    $start_memory = memory_get_usage(TRUE);

    $definitions = $this->pluginManager->getDefinitions();
    $definition = $definitions[$analyzer_id] ?? NULL;

    // Skip analyzers whose module has been disabled or uninstalled.
    if ($definition === NULL) {
      $this->logger->warning('Analyzer "@id" skipped: its module is not installed or has been disabled. Enable the corresponding submodule or remove stale queue items.', [
        '@id' => $analyzer_id,
      ]);
      return NULL;
    }

    $lock_name = 'audit_analyzer:' . $analyzer_id;
    if (!$this->acquireLock($lock_name)) {
      $this->logger->warning('Analyzer "@id" skipped: another run of the same analyzer did not finish in time.', [
        '@id' => $analyzer_id,
      ]);
      return NULL;
    }

    try {
      $analyzer = $this->createAnalyzerInstance($analyzer_id);
      if ($analyzer === NULL) {
        return NULL;
      }

      $warnings = $analyzer->checkRequirements();
      if (!empty($warnings)) {
        return $this->buildRequirementsNotMetResult(
          $analyzer_id,
          $definition,
          $warnings,
          $start_time,
          $start_memory
        );
      }

      return $this->executeAnalyzer(
        $analyzer,
        $analyzer_id,
        $definition,
        $save_score,
        $start_time,
        $start_memory
      );
    }
    finally {
      $this->lock?->release($lock_name);
    }
  }

  /**
   * Acquires the lock that lets one run of an analyzer happen at a time.
   *
   * Every page view, "Run all", cron run and Drush call runs the analyzer,
   * and some of them start external tools that use several processes and
   * gigabytes of memory. A request that finds the analyzer running waits
   * for that run to finish instead of starting another one in parallel.
   *
   * @param string $name
   *   The lock name.
   *
   * @return bool
   *   TRUE if the lock was acquired, or there is no lock backend.
   */
  private function acquireLock(string $name): bool {
    if ($this->lock === NULL || $this->lock->acquire($name, self::LOCK_TIMEOUT)) {
      return TRUE;
    }
    $wait = max(60, (int) ($this->configFactory->get('audit.settings')->get('execution_timeout') ?? 60));
    // wait() returns FALSE once the lock is free.
    return !$this->lock->wait($name, $wait) && $this->lock->acquire($name, self::LOCK_TIMEOUT);
  }

  /**
   * Creates an analyzer plugin instance.
   *
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   *
   * @return \Drupal\audit\AuditAnalyzerInterface|null
   *   The analyzer instance or NULL on failure.
   */
  private function createAnalyzerInstance(string $analyzer_id): ?AuditAnalyzerInterface {
    try {
      $analyzer = $this->pluginManager->createInstance($analyzer_id);
      assert($analyzer instanceof AuditAnalyzerInterface);
      return $analyzer;
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to create analyzer "@id". This usually means the module providing this analyzer was disabled or uninstalled after cron queued the task. Ensure the corresponding audit submodule is enabled or clear the queue with: drush queue:delete audit_processor', [
        '@id' => $analyzer_id,
      ]);
      return NULL;
    }
  }

  /**
   * Builds a result for unmet requirements.
   *
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   * @param array<string, mixed>|null $definition
   *   The plugin definition.
   * @param array<int, string> $warnings
   *   The requirement warnings.
   * @param float $start_time
   *   Start time from microtime().
   * @param int $start_memory
   *   Start memory from memory_get_usage().
   *
   * @return array<string, mixed>
   *   The requirements-not-met result.
   */
  private function buildRequirementsNotMetResult(
    string $analyzer_id,
    ?array $definition,
    array $warnings,
    float $start_time,
    int $start_memory,
  ): array {
    $this->logger->warning('Analyzer @id has unmet requirements: @warnings', [
      '@id' => $analyzer_id,
      '@warnings' => implode(', ', $warnings),
    ]);

    $execution_time_ms = (int) round((microtime(TRUE) - $start_time) * 1000);

    return [
      'audit_id' => $analyzer_id,
      'audit_name' => $definition ? (string) ($definition['label'] ?? $analyzer_id) : $analyzer_id,
      'description' => $definition ? (string) ($definition['description'] ?? '') : '',
      'timestamp' => (new \DateTime())->format(\DateTime::ATOM),
      'status' => 'requirements_not_met',
      'score' => NULL,
      'summary' => [
        'errors' => 0,
        'warnings' => count($warnings),
        'notices' => 0,
        'total_issues' => count($warnings),
      ],
      'findings' => array_map(static fn(string $warning): array => [
        'severity' => 'warning',
        'category' => 'compatibility',
        'message' => $warning,
        'recommendation' => NULL,
        'data' => [],
      ], $warnings),
      'metadata' => [
        'analyzer' => $analyzer_id,
        'timestamp' => (new \DateTime())->format(\DateTime::ATOM),
        'drupal_version' => \Drupal::VERSION,
        'execution_time_ms' => $execution_time_ms,
        'memory_usage_mb' => round((memory_get_usage(TRUE) - $start_memory) / 1048576, 1),
        'peak_memory_mb' => round(memory_get_peak_usage(TRUE) / 1048576, 1),
        'requirements_warnings' => $warnings,
      ],
      'results' => [],
    ];
  }

  /**
   * Executes the analyzer and processes results.
   *
   * @param \Drupal\audit\AuditAnalyzerInterface $analyzer
   *   The analyzer instance.
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   * @param array<string, mixed>|null $definition
   *   The plugin definition.
   * @param bool $save_score
   *   Whether to save the score.
   * @param float $start_time
   *   Start time from microtime().
   * @param int $start_memory
   *   Start memory from memory_get_usage().
   *
   * @return array<string, mixed>|null
   *   The normalized results or NULL on failure.
   */
  private function executeAnalyzer(
    AuditAnalyzerInterface $analyzer,
    string $analyzer_id,
    ?array $definition,
    bool $save_score,
    float $start_time,
    int $start_memory,
  ): ?array {
    try {
      $results = $analyzer->analyze();
      $normalized = $this->normalizeResults($analyzer_id, $results, $definition);

      $execution_time_ms = (int) round((microtime(TRUE) - $start_time) * 1000);
      $normalized['metadata']['execution_time_ms'] = $execution_time_ms;
      $normalized['metadata']['memory_usage_mb'] = round((memory_get_usage(TRUE) - $start_memory) / 1048576, 1);
      $normalized['metadata']['peak_memory_mb'] = round(memory_get_peak_usage(TRUE) / 1048576, 1);

      $this->saveAndSyncScore($analyzer_id, $normalized, $save_score);

      return $normalized;
    }
    catch (\Exception $e) {
      $this->logger->error('Analyzer @id failed: @message', [
        '@id' => $analyzer_id,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Saves the analyzer score to State API.
   *
   * Only stores the individual analyzer score. The project score
   * (weighted average) is recalculated separately — either by the
   * audit_processor queue (after all analyzers complete during cron)
   * or explicitly via the UI (Run All / detail page).
   *
   * DruScan API sync is handled by a dedicated queue worker
   * (audit_druscan_sync), completely decoupled from score calculation.
   *
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   * @param array<string, mixed> $normalized
   *   The normalized results.
   * @param bool $save_score
   *   Whether to save the score.
   */
  private function saveAndSyncScore(
    string $analyzer_id,
    array $normalized,
    bool $save_score,
  ): void {
    if (!$save_score || empty($normalized['score'])) {
      return;
    }

    $this->scoreStorage->saveScore(
      $analyzer_id,
      $normalized['score'],
      $normalized['summary']
    );
  }

  /**
   * Normalizes analyzer results into AI-optimized JSON structure.
   *
   * Transforms the raw analyzer output into a consistent, predictable
   * structure suitable for both Drush JSON output and UI rendering.
   *
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   * @param array<string, mixed> $results
   *   The raw analyzer results.
   * @param array<string, mixed>|null $definition
   *   The plugin definition, or NULL if unavailable.
   *
   * @return array<string, mixed>
   *   AI-optimized results structure with audit_id, score, findings, metadata.
   */
  protected function normalizeResults(string $analyzer_id, array $results, ?array $definition): array {
    $all_results = $this->collectAllResults($results);
    $summary = $this->countSeverities($all_results);
    $score = $this->buildScoreStructure($results['score'] ?? NULL);
    $findings = $this->buildFindings($all_results);

    $normalized = [
      'audit_id' => $analyzer_id,
      'audit_name' => $definition ? (string) ($definition['label'] ?? $analyzer_id) : $analyzer_id,
      'description' => $definition ? (string) ($definition['description'] ?? '') : '',
      'timestamp' => (new \DateTime())->format(\DateTime::ATOM),
      'status' => 'completed',
      'score' => $score,
      'summary' => $summary,
      'findings' => $findings,
      'metadata' => [
        'analyzer' => $analyzer_id,
        'timestamp' => (new \DateTime())->format(\DateTime::ATOM),
        'drupal_version' => \Drupal::VERSION,
        'execution_time_ms' => 0,
        'memory_usage_mb' => 0.0,
        'peak_memory_mb' => 0.0,
      ],
      // Preserve legacy 'results' key for backward compatibility with UI.
      'results' => $all_results,
    ];

    // Preserve _files for detailed results rendering (UI layer).
    if (isset($results['_files'])) {
      $normalized['_files'] = $results['_files'];
    }

    return $this->mergeAdditionalData($normalized, $results);
  }

  /**
   * Collects all result items from analyzer output.
   *
   * Handles both multi-section analyzers (with _files key) and single-section
   * analyzers (with results key directly). Each item from a multi-section
   * analyzer is tagged with its section key ('check'), so findings keep the
   * same grouping the detail page shows and can be filtered by check.
   *
   * Some analyzers show the same item in two sections, a full listing and
   * the list of issues. An item identical to one already collected from
   * another section is skipped, so it is exported and counted once.
   *
   * @param array<string, mixed> $results
   *   The raw analyzer results.
   *
   * @return array<int, array<string, mixed>>
   *   Flat array of all result items.
   */
  private function collectAllResults(array $results): array {
    if (!isset($results['_files'])) {
      return $results['results'] ?? [];
    }

    $all_results = [];
    $sections_by_item = [];
    foreach ($results['_files'] as $section_key => $file_data) {
      if (empty($file_data['results'])) {
        continue;
      }
      foreach ($file_data['results'] as $item) {
        $key = serialize($item);
        $first_section = $sections_by_item[$key] ?? NULL;
        if ($first_section !== NULL && $first_section !== (string) $section_key) {
          continue;
        }
        $sections_by_item[$key] = (string) $section_key;
        $item['check'] = (string) $section_key;
        $all_results[] = $item;
      }
    }
    return $all_results;
  }

  /**
   * Counts result items by severity level.
   *
   * Ensures consistency with AuditComponentBuilder::calculateCounters()
   * which is used on the detail page. Both use the severity field of each
   * result item as the source of truth.
   *
   * @param array<int, array<string, mixed>> $results
   *   The flat array of result items.
   *
   * @return array{errors: int, warnings: int, notices: int, total_issues: int, acknowledged: int}
   *   Summary counts by severity, plus the findings acknowledged by an inline
   *   audit-ignore marker, which are informational and not in total_issues.
   */
  private function countSeverities(array $results): array {
    $counts = ['error' => 0, 'warning' => 0, 'notice' => 0];
    $acknowledged = 0;

    foreach ($results as $result) {
      $severity = $result['severity'] ?? 'info';
      if (isset($counts[$severity])) {
        $counts[$severity]++;
      }
      if (!empty($result['details']['acknowledged'])) {
        $acknowledged++;
      }
    }

    return [
      'errors' => $counts['error'],
      'warnings' => $counts['warning'],
      'notices' => $counts['notice'],
      'total_issues' => $counts['error'] + $counts['warning'] + $counts['notice'],
      'acknowledged' => $acknowledged,
    ];
  }

  /**
   * Merges additional non-reserved keys from analyzer results.
   *
   * Copies any extra keys from the raw analyzer output into the normalized
   * structure, excluding reserved keys that are already handled.
   *
   * @param array<string, mixed> $normalized
   *   The normalized results structure.
   * @param array<string, mixed> $results
   *   The raw analyzer results.
   *
   * @return array<string, mixed>
   *   The normalized structure with additional data merged.
   */
  private function mergeAdditionalData(array $normalized, array $results): array {
    $reserved_keys = [
      '_files', '_filename', 'summary', 'score', 'results', 'metadata',
    ];

    foreach ($results as $key => $value) {
      if (!in_array($key, $reserved_keys, TRUE)) {
        $normalized[$key] = $value;
      }
    }

    return $normalized;
  }

  /**
   * Builds the AI-optimized score structure from raw score data.
   *
   * Enriches the raw score array with total, max, and grade fields while
   * preserving the original associative factors format for backward
   * compatibility with UI rendering and score storage.
   *
   * The factors remain keyed by factor ID (associative array) so that
   * buildDetailedResults() can access them via $score['factors'][$key].
   * Each factor is enriched with 'id' and 'max' fields.
   *
   * @param array<string, mixed>|null $raw_score
   *   The raw score from the analyzer with 'factors' key, or NULL.
   *
   * @return array<string, mixed>|null
   *   The enriched score structure or NULL if no score data.
   */
  protected function buildScoreStructure(?array $raw_score): ?array {
    if ($raw_score === NULL || empty($raw_score['factors'])) {
      return $raw_score;
    }

    $factors = $raw_score['factors'];
    $total = $this->calculateWeightedScore($factors);

    // Enrich each factor with 'id' and 'max' while preserving associative keys.
    $enriched_factors = [];
    foreach ($factors as $factor_id => $factor) {
      $enriched_factors[$factor_id] = [
        'id' => $factor_id,
        'score' => $factor['score'] ?? 0,
        'max' => 100,
        'weight' => $factor['weight'] ?? 1,
        'label' => $factor['label'] ?? $factor_id,
        'description' => $factor['description'] ?? '',
      ];
    }

    return [
      'total' => $total,
      'max' => 100,
      'grade' => $this->calculateGrade($total),
      'factors' => $enriched_factors,
    ];
  }

  /**
   * Calculates the weighted average score from factors.
   *
   * @param array<string, array<string, mixed>> $factors
   *   The factors array with 'score' and 'weight' for each factor.
   *
   * @return int
   *   The weighted average score (0-100).
   */
  protected function calculateWeightedScore(array $factors): int {
    return $this->weightedAverage($factors);
  }

  /**
   * Calculates a letter grade from a numeric score.
   *
   * @param int $score
   *   The numeric score (0-100).
   *
   * @return string
   *   The letter grade: A, B, C, D, or F.
   */
  protected function calculateGrade(int $score): string {
    return match (TRUE) {
      $score >= 90 => 'A',
      $score >= 80 => 'B',
      $score >= 70 => 'C',
      $score >= 60 => 'D',
      default => 'F',
    };
  }

  /**
   * Infers category from result code and message.
   *
   * @param array<string, mixed> $result
   *   The raw result item.
   *
   * @return string
   *   The inferred category.
   */
  protected function inferCategory(array $result): string {
    $code = strtolower($result['code'] ?? '');
    $message = strtolower($result['message'] ?? '');
    $combined = $code . ' ' . $message;

    return $this->matchCategoryByKeywords($combined);
  }

  /**
   * Keyword-to-category mapping for result classification.
   *
   * Each entry maps a list of keyword substrings to a category name.
   * The first matching category is returned.
   *
   * @var array<string, list<string>>
   */
  private const CATEGORY_KEYWORDS = [
    'security' => ['security', 'vulnerab', 'permission', 'auth'],
    'performance' => ['performance', 'cache', 'slow', 'memory'],
    'compatibility' => ['version', 'compat', 'deprecat', 'update', 'eol'],
  ];

  /**
   * Matches a combined text against category keyword patterns.
   *
   * @param string $combined
   *   The combined code and message text to match against.
   *
   * @return string
   *   The matched category, or 'best_practice' if no match.
   */
  private function matchCategoryByKeywords(string $combined): string {
    foreach (self::CATEGORY_KEYWORDS as $category => $keywords) {
      foreach ($keywords as $keyword) {
        if (str_contains($combined, $keyword)) {
          return $category;
        }
      }
    }
    return 'best_practice';
  }

  /**
   * Runs all available analyzers.
   *
   * @return array<string, array<string, mixed>|null>
   *   Array of AI-optimized results keyed by analyzer ID.
   */
  public function runAll(): array {
    $results = [];
    $definitions = $this->pluginManager->getDefinitions();

    foreach ($definitions as $id => $definition) {
      $results[$id] = $this->runAnalyzer((string) $id);
    }

    return $results;
  }

  /**
   * Gets all available analyzer definitions.
   *
   * @return array<string, array<string, mixed>>
   *   Array of plugin definitions.
   */
  public function getAnalyzerDefinitions(): array {
    return $this->pluginManager->getDefinitions();
  }

  /**
   * Gets stored score for an analyzer.
   *
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   *
   * @return array<string, mixed>|null
   *   The stored score data or NULL.
   */
  public function getStoredScore(string $analyzer_id): ?array {
    return $this->scoreStorage->getScore($analyzer_id);
  }

  /**
   * Gets all stored scores.
   *
   * @return array<string, array<string, mixed>>
   *   Array of scores keyed by analyzer ID.
   */
  public function getAllStoredScores(): array {
    return $this->scoreStorage->getAllScores();
  }

  /**
   * Transforms raw result items into AI-optimized findings.
   *
   * Each finding has a consistent structure with severity, category,
   * message, recommendation, and arbitrary data fields.
   *
   * @param array<int, array<string, mixed>> $results
   *   The raw result items from the analyzer.
   *
   * @return array<int, array<string, mixed>>
   *   Array of structured finding objects.
   */
  protected function buildFindings(array $results): array {
    $findings = [];
    foreach ($results as $result) {
      $findings[] = $this->buildSingleFinding($result);
    }
    return $findings;
  }

  /**
   * Builds a single structured finding from a raw result item.
   *
   * @param array<string, mixed> $result
   *   A raw result item from the analyzer.
   *
   * @return array<string, mixed>
   *   A structured finding with severity, category, code, message, and data.
   */
  private function buildSingleFinding(array $result): array {
    $severity = $this->resolveSeverity($result);
    $category = $this->resolveCategory($result);
    $data = $result['details'] ?? [];
    unset($data['category']);

    $file = $data['file'] ?? NULL;

    $finding = [
      'severity' => $severity,
      'category' => $category,
      'code' => $result['code'] ?? 'UNKNOWN',
      'message' => $result['message'] ?? '',
      'recommendation' => $result['recommendation'] ?? $data['recommendation'] ?? NULL,
      'file' => $file,
      'line' => $data['line'] ?? NULL,
      'check' => $result['check'] ?? NULL,
      'data' => $data,
    ];

    // Extract module/theme name from file path for CLI filtering.
    if ($file !== NULL && $file !== '') {
      $module = $this->extractModuleOrThemeFromPath($file);
      if ($module !== '') {
        $finding['module'] = $module;
      }
    }

    return $finding;
  }

  /**
   * Resolves and validates the severity for a result item.
   *
   * @param array<string, mixed> $result
   *   The raw result item.
   *
   * @return string
   *   A valid severity string.
   */
  private function resolveSeverity(array $result): string {
    $severity = $result['severity'] ?? 'notice';
    if (!in_array($severity, self::VALID_SEVERITIES, TRUE)) {
      return 'notice';
    }
    return $severity;
  }

  /**
   * Resolves and validates the category for a result item.
   *
   * @param array<string, mixed> $result
   *   The raw result item.
   *
   * @return string
   *   A valid category string.
   */
  private function resolveCategory(array $result): string {
    $category = $result['details']['category'] ?? $result['category'] ?? NULL;
    if ($category !== NULL && in_array($category, self::VALID_CATEGORIES, TRUE)) {
      return $category;
    }
    return $this->inferCategory($result);
  }

  /**
   * Extracts the module or theme machine name from a file path.
   *
   * Returns only the machine name (e.g., "audit", "paragraphs") without
   * any type suffix.
   *
   * @param string $file_path
   *   The file path (relative or absolute).
   *
   * @return string
   *   The module/theme machine name, or empty string if not detected.
   */
  protected function extractModuleOrThemeFromPath(string $file_path): string {
    $path = str_replace('\\', '/', $file_path);

    if (preg_match('#(?:modules|themes)/(?:custom|contrib)/([^/]+)#', $path, $matches)) {
      return $matches[1];
    }

    if (preg_match('#(?:modules|themes)/([^/]+)#', $path, $matches)) {
      $excluded = ['custom', 'contrib'];
      if (!in_array($matches[1], $excluded, TRUE)) {
        return $matches[1];
      }
    }

    return '';
  }

}
