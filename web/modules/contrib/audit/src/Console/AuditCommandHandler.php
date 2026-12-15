<?php

declare(strict_types=1);

namespace Drupal\audit\Console;

use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Service\AuditRunner;
use Drupal\audit\Service\AuditScoreStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * CLI logic for the Audit module, shared by both CLI front-ends.
 *
 * Provides CLI access to audit analyzers with JSON output optimized
 * for AI consumption and automation pipelines. It is framework-agnostic:
 * the front-ends build one instance per invocation and pass in the output,
 * the console style and the logger.
 */
final class AuditCommandHandler {

  /**
   * Exit code for a successful run.
   */
  public const EXIT_SUCCESS = 0;

  /**
   * Exit code for a failed run.
   */
  public const EXIT_FAILURE = 1;

  /**
   * JSON encoding flags for all command output.
   *
   * JSON_INVALID_UTF8_SUBSTITUTE keeps the output valid even when analyzer
   * findings contain invalid UTF-8 (analyzers ingest arbitrary file
   * contents); without it json_encode() returns FALSE and the command
   * would print nothing.
   */
  private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

  /**
   * Valid values for the --fail-on option.
   */
  private const FAIL_ON_VALUES = ['never', 'error', 'warning', 'any'];

  /**
   * Constructs a new AuditCommandHandler object.
   *
   * @param \Drupal\audit\Service\AuditRunner $runner
   *   The audit runner service.
   * @param \Drupal\audit\AuditAnalyzerPluginManager $pluginManager
   *   The audit analyzer plugin manager.
   * @param \Drupal\audit\Service\AuditScoreStorage $scoreStorage
   *   The audit score storage service.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output used for raw lines.
   * @param \Symfony\Component\Console\Style\SymfonyStyle $style
   *   The console style used to render titles, notes and tables.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger used for notices, warnings and errors.
   */
  public function __construct(
    private AuditRunner $runner,
    private AuditAnalyzerPluginManager $pluginManager,
    private AuditScoreStorage $scoreStorage,
    private OutputInterface $output,
    private SymfonyStyle $style,
    private LoggerInterface $logger,
  ) {}

  /**
   * Lists all available audit analyzers.
   *
   * Displays a table of all registered audit analyzer plugins with
   * their ID, name, description, and last run status.
   *
   * @param array<string, mixed> $options
   *   Command options.
   *
   * @return int
   *   The command exit code.
   */
  public function listAnalyzers(array $options = ['format' => 'table']): int {
    $definitions = $this->pluginManager->getDefinitions();

    if (empty($definitions)) {
      $this->logger->warning('No audit analyzers found. Enable audit submodules to add analyzers.');
      return self::EXIT_SUCCESS;
    }

    $format = $options['format'] ?? 'table';

    if ($format === 'json') {
      return $this->listAnalyzersJson($definitions);
    }

    return $this->listAnalyzersTable($definitions);
  }

  /**
   * Runs one or more audit analyzers.
   *
   * Executes the specified audit analyzers and outputs results. Use
   * --format=json for AI-optimized structured output. Use --filter to
   * narrow down findings, and --fail-on to gate CI pipelines on the
   * severity of what was found.
   *
   * @param string $analyzerId
   *   The analyzer plugin ID, a comma-separated list of IDs, or "all".
   * @param array<string, mixed> $options
   *   Command options.
   *
   * @return int
   *   The command exit code.
   */
  public function runAnalyzer(
    string $analyzerId,
    array $options = [
      'format' => 'json',
      'filter' => '',
      'fail-on' => 'never',
    ],
  ): int {
    $definitions = $this->pluginManager->getDefinitions();
    $ids = $this->resolveAnalyzerIds($analyzerId, $definitions);
    if ($ids === NULL) {
      return self::EXIT_FAILURE;
    }

    // The output shape follows the invocation, not the resolved count:
    // "all" and comma-separated lists always produce the combined shape,
    // so consumers get a predictable structure regardless of how many
    // analyzers happen to be enabled.
    $singleInvocation = strtolower(trim($analyzerId)) !== 'all'
      && !str_contains($analyzerId, ',');

    $format = $options['format'] ?? 'json';
    $failOn = (string) ($options['fail-on'] ?? 'never');
    if (!in_array($failOn, self::FAIL_ON_VALUES, TRUE)) {
      $this->logger->error(self::interpolate('Invalid --fail-on value "@value". Use one of: @values.', [
        '@value' => $failOn,
        '@values' => implode(', ', self::FAIL_ON_VALUES),
      ]));
      return self::EXIT_FAILURE;
    }

    $filters = NULL;
    $filterString = (string) ($options['filter'] ?? '');
    if ($filterString !== '') {
      $filters = $this->parseFilterString($filterString);
      if ($filters === NULL) {
        return self::EXIT_FAILURE;
      }
    }

    $failed = [];
    $results = $this->runAnalyzers($ids, $filters, $failed);

    if (empty($results)) {
      return self::EXIT_FAILURE;
    }

    $this->outputResults($results, $failed, $format, $singleInvocation);

    if (!empty($failed)) {
      return self::EXIT_FAILURE;
    }

    return $this->severityThresholdReached($results, $failOn)
      ? self::EXIT_FAILURE
      : self::EXIT_SUCCESS;
  }

  /**
   * Runs the analyzers and applies the filters to each result.
   *
   * @param array<int, string> $ids
   *   The analyzer plugin IDs.
   * @param array<string, mixed>|null $filters
   *   The parsed filters, or NULL for none.
   * @param array<int, string> $failed
   *   Receives the IDs of the analyzers that failed.
   *
   * @return array<string, array<string, mixed>>
   *   The results keyed by analyzer ID.
   */
  private function runAnalyzers(array $ids, ?array $filters, array &$failed): array {
    $results = [];
    foreach ($ids as $id) {
      $this->logger->notice(self::interpolate('Running audit analyzer: @id...', ['@id' => $id]));
      $result = $this->runSingleAnalyzer($id);
      if ($result === NULL) {
        $failed[] = $id;
        continue;
      }
      if ($filters !== NULL) {
        $result = $this->applyFilters($result, $filters);
      }
      $results[$id] = $result;
    }
    return $results;
  }

  /**
   * Prints the analyzer results in the requested format.
   *
   * @param array<string, array<string, mixed>> $results
   *   The results keyed by analyzer ID.
   * @param array<int, string> $failed
   *   The IDs of the analyzers that failed.
   * @param mixed $format
   *   The output format: "json" or table.
   * @param bool $singleInvocation
   *   TRUE when one analyzer ID was requested (not "all" or a list).
   */
  private function outputResults(array $results, array $failed, mixed $format, bool $singleInvocation): void {
    if ($format === 'json') {
      if ($singleInvocation) {
        $this->outputJson(array_values($results)[0]);
      }
      else {
        $this->outputCombinedJson($results, $failed);
      }
      return;
    }

    foreach ($results as $result) {
      $this->outputTable($result);
    }
    if (!empty($failed)) {
      $this->logger->warning(self::interpolate('Failed analyzers: @ids', ['@ids' => implode(', ', $failed)]));
    }
  }

  /**
   * Resolves the analyzer ID argument into a list of valid plugin IDs.
   *
   * Accepts a single ID, a comma-separated list, or the keyword "all"
   * (every enabled analyzer, ordered by plugin weight).
   *
   * @param string $analyzerId
   *   The raw argument value.
   * @param array<string, array<string, mixed>> $definitions
   *   The plugin definitions.
   *
   * @return array<int, string>|null
   *   The resolved IDs, or NULL if any ID is unknown (already reported).
   */
  protected function resolveAnalyzerIds(string $analyzerId, array $definitions): ?array {
    if (strtolower(trim($analyzerId)) === 'all') {
      if (empty($definitions)) {
        $this->logger->error(self::interpolate('No audit analyzers found. Enable audit submodules to add analyzers.'));
        return NULL;
      }
      uasort($definitions, static fn(array $a, array $b): int => ($a['weight'] ?? 0) <=> ($b['weight'] ?? 0));
      return array_map('strval', array_keys($definitions));
    }

    $ids = array_values(array_filter(array_map('trim', explode(',', $analyzerId))));
    foreach ($ids as $id) {
      if (!isset($definitions[$id])) {
        $this->logger->error(self::interpolate('Audit analyzer "@id" not found.', ['@id' => $id]));
        $this->outputAvailableAnalyzers($definitions);
        return NULL;
      }
    }

    return $ids;
  }

  /**
   * Runs a single analyzer, converting every failure into NULL.
   *
   * Catches \Throwable (not just \Exception) so a TypeError inside one
   * analyzer cannot abort a multi-analyzer run or leak a stack trace to
   * consumers parsing the output.
   *
   * @param string $analyzerId
   *   The analyzer plugin ID.
   *
   * @return array<string, mixed>|null
   *   The normalized result, or NULL on any failure (already logged).
   */
  protected function runSingleAnalyzer(string $analyzerId): ?array {
    try {
      $result = $this->runner->runAnalyzer($analyzerId);
      if ($result === NULL) {
        $this->logger->error(self::interpolate('Audit analyzer "@id" failed to execute.', [
          '@id' => $analyzerId,
        ]));
      }
      return $result;
    }
    catch (\Throwable $e) {
      $this->logger->error(self::interpolate('Error running audit "@id": @message', [
        '@id' => $analyzerId,
        '@message' => $e->getMessage(),
      ]));
      return NULL;
    }
  }

  /**
   * Outputs combined results for a multi-analyzer run as JSON.
   *
   * @param array<string, array<string, mixed>> $results
   *   Normalized results keyed by analyzer ID.
   * @param array<int, string> $failed
   *   IDs of analyzers that failed to run.
   */
  protected function outputCombinedJson(array $results, array $failed): void {
    $totals = ['errors' => 0, 'warnings' => 0, 'notices' => 0, 'total_issues' => 0, 'acknowledged' => 0];
    $cleaned = [];
    foreach ($results as $id => $result) {
      $summary = $result['summary'] ?? [];
      foreach ($totals as $key => $value) {
        $totals[$key] += (int) ($summary[$key] ?? 0);
      }
      $cleaned[$id] = $this->stripInternalKeys($result);
    }

    $output = [
      'timestamp' => (new \DateTime())->format(\DateTime::ATOM),
      'count' => count($cleaned),
      'failed' => $failed,
      'totals' => $totals,
      'results' => $cleaned,
    ];

    $this->output->writeln(
      (string) json_encode($output, self::JSON_FLAGS),
    );
  }

  /**
   * Checks whether findings reach the --fail-on severity threshold.
   *
   * @param array<string, array<string, mixed>> $results
   *   Normalized results keyed by analyzer ID.
   * @param string $failOn
   *   One of the FAIL_ON_VALUES.
   *
   * @return bool
   *   TRUE when the exit code should signal failure.
   */
  protected function severityThresholdReached(array $results, string $failOn): bool {
    if ($failOn === 'never') {
      return FALSE;
    }

    foreach ($results as $result) {
      $summary = $result['summary'] ?? [];
      $errors = (int) ($summary['errors'] ?? 0);
      $warnings = (int) ($summary['warnings'] ?? 0);
      $total = (int) ($summary['total_issues'] ?? 0);

      $reached = match ($failOn) {
        'error' => $errors > 0,
        'warning' => $errors > 0 || $warnings > 0,
        'any' => $total > 0,
        default => FALSE,
      };
      if ($reached) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Shows available filters for a specific audit analyzer.
   *
   * Runs the analyzer and inspects the findings to display all available
   * filter dimensions with their possible values and occurrence counts.
   *
   * @param string $analyzerId
   *   The audit analyzer plugin ID.
   * @param array<string, mixed> $options
   *   Command options.
   *
   * @return int
   *   The command exit code.
   */
  public function showFilters(string $analyzerId, array $options = ['format' => 'table']): int {
    // Validate the analyzer exists.
    $definitions = $this->pluginManager->getDefinitions();
    if (!isset($definitions[$analyzerId])) {
      $this->logger->error(self::interpolate('Audit analyzer "@id" not found.', ['@id' => $analyzerId]));
      $this->outputAvailableAnalyzers($definitions);
      return self::EXIT_FAILURE;
    }

    $this->logger->notice(self::interpolate('Running audit analyzer "@id" to discover filters...', ['@id' => $analyzerId]));

    try {
      $result = $this->runner->runAnalyzer($analyzerId, TRUE);

      if ($result === NULL) {
        $this->logger->error(self::interpolate('Audit analyzer "@id" failed to execute.', [
          '@id' => $analyzerId,
        ]));
        return self::EXIT_FAILURE;
      }

      $filterData = $this->extractFilterData($result['findings'] ?? []);

      $format = $options['format'] ?? 'table';
      if ($format === 'json') {
        return $this->outputFiltersJson($analyzerId, $filterData);
      }

      return $this->outputFiltersTable($analyzerId, $filterData);
    }
    catch (\Throwable $e) {
      $this->logger->error(self::interpolate('Error running audit "@id": @message', [
        '@id' => $analyzerId,
        '@message' => $e->getMessage(),
      ]));
      return self::EXIT_FAILURE;
    }
  }

  /**
   * Outputs analyzer list as a formatted table.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   The plugin definitions.
   *
   * @return int
   *   The command exit code.
   */
  protected function listAnalyzersTable(array $definitions): int {
    $rows = [];

    // Sort definitions by weight for consistent ordering.
    uasort($definitions, static function (array $a, array $b): int {
      return ($a['weight'] ?? 0) <=> ($b['weight'] ?? 0);
    });

    foreach ($definitions as $id => $definition) {
      $lastRun = $this->scoreStorage->getLastUpdate((string) $id);
      $score = $this->scoreStorage->getTotalScore((string) $id);

      $rows[] = [
        (string) $id,
        (string) ($definition['label'] ?? $id),
        $this->truncateDescription((string) ($definition['description'] ?? '')),
        $score !== NULL ? $score . '/100' : '-',
        $lastRun !== NULL ? date('Y-m-d H:i', $lastRun) : 'Never',
      ];
    }

    $io = $this->style;
    $io->title('Audit Analyzers');
    $io->table(['ID', 'Name', 'Description', 'Score', 'Last Run'], $rows);
    $io->note((string) self::interpolate('Run a specific analyzer: drush audit:run <analyzer-id>'));
    $io->note((string) self::interpolate('JSON output: drush audit:run <analyzer-id> --format=json'));

    return self::EXIT_SUCCESS;
  }

  /**
   * Outputs analyzer list as JSON.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   The plugin definitions.
   *
   * @return int
   *   The command exit code.
   */
  protected function listAnalyzersJson(array $definitions): int {
    $analyzers = [];

    foreach ($definitions as $id => $definition) {
      $lastRun = $this->scoreStorage->getLastUpdate((string) $id);
      $score = $this->scoreStorage->getTotalScore((string) $id);

      $analyzers[] = [
        'id' => (string) $id,
        'label' => (string) ($definition['label'] ?? $id),
        'description' => (string) ($definition['description'] ?? ''),
        'weight' => $definition['weight'] ?? 0,
        'score' => $score,
        'last_run' => $lastRun !== NULL ? date(\DateTime::ATOM, $lastRun) : NULL,
      ];
    }

    $output = [
      'timestamp' => (new \DateTime())->format(\DateTime::ATOM),
      'count' => count($analyzers),
      'analyzers' => $analyzers,
    ];

    $this->output->writeln(
      (string) json_encode($output, self::JSON_FLAGS),
    );

    return self::EXIT_SUCCESS;
  }

  /**
   * Outputs audit results as JSON.
   *
   * Filters out internal keys (prefixed with underscore) that are
   * only used for UI rendering.
   *
   * @param array<string, mixed> $result
   *   The audit result data.
   *
   * @return int
   *   The command exit code.
   */
  protected function outputJson(array $result): int {
    $this->output->writeln(
      (string) json_encode($this->stripInternalKeys($result), self::JSON_FLAGS),
    );

    return self::EXIT_SUCCESS;
  }

  /**
   * Removes internal keys not meant for machine-readable output.
   *
   * Drops keys prefixed with underscore (UI rendering data) and the
   * legacy 'results' key (replaced by 'findings').
   *
   * @param array<string, mixed> $result
   *   The audit result data.
   *
   * @return array<string, mixed>
   *   The cleaned result.
   */
  protected function stripInternalKeys(array $result): array {
    $cleaned = array_filter(
      $result,
      static fn(string $key): bool => !str_starts_with($key, '_'),
      ARRAY_FILTER_USE_KEY,
    );
    unset($cleaned['results']);

    return $cleaned;
  }

  /**
   * Outputs audit results as a formatted table.
   *
   * @param array<string, mixed> $result
   *   The audit result data.
   *
   * @return int
   *   The command exit code.
   */
  protected function outputTable(array $result): int {
    $auditName = $result['audit_name'] ?? $result['audit_id'] ?? 'Unknown';
    $io = $this->style;

    $io->title((string) self::interpolate('Audit: @name', ['@name' => $auditName]));
    $this->output->writeln((string) self::interpolate('Status: @status', ['@status' => $result['status'] ?? 'unknown']));

    $this->outputScore($result['score'] ?? NULL);
    $this->outputSummary($result['summary'] ?? []);
    $this->outputFindings($result['findings'] ?? []);
    $this->outputMetadata($result['metadata'] ?? []);

    return self::EXIT_SUCCESS;
  }

  /**
   * Outputs the score section of audit results.
   *
   * @param array<string, mixed>|null $score
   *   The score data, or NULL if no score available.
   */
  protected function outputScore(?array $score): void {
    if ($score === NULL) {
      return;
    }

    $this->output->writeln((string) self::interpolate('Score: @total/@max (Grade: @grade)', [
      '@total' => $score['total'] ?? 0,
      '@max' => $score['max'] ?? 100,
      '@grade' => $score['grade'] ?? '-',
    ]));

    $this->outputScoreFactors($score['factors'] ?? []);
  }

  /**
   * Outputs the score factors table.
   *
   * @param array<string, array<string, mixed>> $factors
   *   The score factors.
   */
  protected function outputScoreFactors(array $factors): void {
    if (empty($factors)) {
      return;
    }

    $factorRows = [];
    foreach ($factors as $factor) {
      $factorRows[] = [
        $factor['label'] ?? $factor['id'] ?? '-',
        ($factor['score'] ?? 0) . '/' . ($factor['max'] ?? 100),
        'w:' . ($factor['weight'] ?? 1),
        $factor['description'] ?? '',
      ];
    }
    $this->output->writeln('');
    $this->output->writeln((string) self::interpolate('Score Factors:'));
    $this->style->table(['Factor', 'Score', 'Weight', 'Description'], $factorRows);
  }

  /**
   * Outputs the summary section of audit results.
   *
   * @param array<string, int> $summary
   *   The summary data with error/warning/notice counts.
   */
  protected function outputSummary(array $summary): void {
    if (empty($summary)) {
      return;
    }

    $this->output->writeln('');
    $this->output->writeln((string) self::interpolate('Summary: @errors errors, @warnings warnings, @notices notices (@total total)', [
      '@errors' => $summary['errors'] ?? 0,
      '@warnings' => $summary['warnings'] ?? 0,
      '@notices' => $summary['notices'] ?? 0,
      '@total' => $summary['total_issues'] ?? 0,
    ]));
  }

  /**
   * Outputs the findings section of audit results.
   *
   * @param array<int, array<string, mixed>> $findings
   *   The findings list.
   */
  protected function outputFindings(array $findings): void {
    if (empty($findings)) {
      return;
    }

    $this->output->writeln('');
    $this->output->writeln((string) self::interpolate('Findings (@count):', ['@count' => count($findings)]));

    $findingRows = [];
    foreach ($findings as $finding) {
      $findingRows[] = [
        strtoupper((string) ($finding['severity'] ?? 'notice')),
        (string) ($finding['category'] ?? '-'),
        $this->truncateDescription((string) ($finding['message'] ?? ''), 60),
      ];
    }
    $this->style->table(['Severity', 'Category', 'Message'], $findingRows);
  }

  /**
   * Outputs the metadata section of audit results.
   *
   * @param array<string, mixed> $metadata
   *   The metadata with execution time and memory usage.
   */
  protected function outputMetadata(array $metadata): void {
    if (empty($metadata['execution_time_ms'])) {
      return;
    }

    $this->output->writeln('');
    $this->output->writeln((string) self::interpolate('Execution time: @time ms | Memory: @mem MB | Peak: @peak MB', [
      '@time' => $metadata['execution_time_ms'],
      '@mem' => $metadata['memory_usage_mb'] ?? 0,
      '@peak' => $metadata['peak_memory_mb'] ?? 0,
    ]));
  }

  /**
   * Truncates a description string to a maximum length.
   *
   * @param string $text
   *   The text to truncate.
   * @param int $maxLength
   *   The maximum length. Defaults to 50.
   *
   * @return string
   *   The truncated text with ellipsis if needed.
   */
  protected function truncateDescription(string $text, int $maxLength = 50): string {
    if (strlen($text) <= $maxLength) {
      return $text;
    }

    return substr($text, 0, $maxLength - 3) . '...';
  }

  /**
   * Filterable fields in findings for the --filter option.
   *
   * Maps filter names to finding array keys. These are the dimensions
   * that users can filter on via --filter="field:value".
   */
  protected const FILTERABLE_FIELDS = [
    'severity' => 'severity',
    'category' => 'category',
    'code' => 'code',
    'module' => 'module',
    'check' => 'check',
    'file' => 'file',
  ];

  /**
   * Filter fields matched by substring instead of exact equality.
   *
   * File paths are never typed in full on the command line, so the file
   * filter matches any finding whose path CONTAINS the given value
   * (e.g. --filter="file:modules/custom").
   */
  protected const SUBSTRING_FILTER_FIELDS = ['file'];

  /**
   * Outputs the list of available analyzers.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   The plugin definitions.
   */
  protected function outputAvailableAnalyzers(array $definitions): void {
    $this->output->writeln('');
    $this->output->writeln((string) self::interpolate('Available analyzers:'));

    foreach ($definitions as $id => $definition) {
      $this->output->writeln((string) self::interpolate('  - @id: @label', [
        '@id' => $id,
        '@label' => (string) ($definition['label'] ?? $id),
      ]));
    }
  }

  /**
   * Parses a filter string into an associative array.
   *
   * Accepts a comma-separated list of field:value pairs. Multiple values
   * for the same field are combined (OR logic within a field).
   *
   * @param string $filterString
   *   The filter string, e.g. "severity:warning,category:security".
   *
   * @return array<string, array<int, string>>|null
   *   Array of filter field => values, or NULL if parsing failed.
   */
  protected function parseFilterString(string $filterString): ?array {
    $filters = [];
    $parts = array_map('trim', explode(',', $filterString));

    foreach ($parts as $part) {
      if ($part === '') {
        continue;
      }

      $colonPos = strpos($part, ':');
      if ($colonPos === FALSE) {
        $this->logger->error(self::interpolate('Invalid filter format "@part". Use field:value format (e.g., severity:warning).', [
          '@part' => $part,
        ]));
        $this->outputFilterHelp();
        return NULL;
      }

      $field = strtolower(substr($part, 0, $colonPos));
      $value = substr($part, $colonPos + 1);

      if (!isset(self::FILTERABLE_FIELDS[$field])) {
        $this->logger->error(self::interpolate('Unknown filter field "@field".', ['@field' => $field]));
        $this->outputFilterHelp();
        return NULL;
      }

      if (!isset($filters[$field])) {
        $filters[$field] = [];
      }
      $filters[$field][] = strtolower($value);
    }

    return $filters;
  }

  /**
   * Outputs help text for available filter fields.
   */
  protected function outputFilterHelp(): void {
    $this->output->writeln('');
    $this->output->writeln((string) self::interpolate('Available filter fields:'));
    $this->output->writeln((string) self::interpolate('  - severity: Filter by finding severity (error, warning, notice, info)'));
    $this->output->writeln((string) self::interpolate('  - category: Filter by finding category (security, performance, compatibility, best_practice)'));
    $this->output->writeln((string) self::interpolate('  - code: Filter by issue code (e.g., NO_CACHE, ADMIN_PERMISSIONS)'));
    $this->output->writeln((string) self::interpolate('  - module: Filter by module/theme machine name (e.g., audit, paragraphs, my_theme)'));
    $this->output->writeln((string) self::interpolate('  - check: Filter by analyzer check/section key (as shown on the detail page)'));
    $this->output->writeln((string) self::interpolate('  - file: Filter by file path substring (e.g., file:modules/custom)'));
    $this->output->writeln('');
    $this->output->writeln((string) self::interpolate('Usage: --filter="field:value[,field:value,...]"'));
    $this->output->writeln((string) self::interpolate('Example: --filter="severity:warning,category:security"'));
    $this->output->writeln((string) self::interpolate('Example: --filter="module:audit"'));
    $this->output->writeln((string) self::interpolate('Use "drush audit:filters <analyzer-id>" to see all available filter values.'));
  }

  /**
   * Applies filters to audit results, keeping only matching findings.
   *
   * Filters use AND logic across different fields and OR logic within
   * the same field. For example, "severity:error,severity:warning"
   * matches errors OR warnings, while "severity:error,category:security"
   * matches findings that are both errors AND in the security category.
   *
   * @param array<string, mixed> $result
   *   The full audit result.
   * @param array<string, array<int, string>> $filters
   *   The parsed filters array.
   *
   * @return array<string, mixed>
   *   The filtered result with updated findings and summary.
   */
  protected function applyFilters(array $result, array $filters): array {
    $findings = $result['findings'] ?? [];
    $filtered = [];

    foreach ($findings as $finding) {
      if ($this->findingMatchesFilters($finding, $filters)) {
        $filtered[] = $finding;
      }
    }

    $result['findings'] = $filtered;
    $result['summary'] = $this->recalculateSummary($filtered);
    $result['filters_applied'] = $this->buildAppliedFiltersInfo($filters);

    return $result;
  }

  /**
   * Checks if a single finding matches all filter criteria.
   *
   * @param array<string, mixed> $finding
   *   The finding to check.
   * @param array<string, array<int, string>> $filters
   *   The filters to apply.
   *
   * @return bool
   *   TRUE if the finding matches all filters.
   */
  protected function findingMatchesFilters(array $finding, array $filters): bool {
    foreach ($filters as $field => $values) {
      $findingKey = self::FILTERABLE_FIELDS[$field] ?? $field;
      $findingValue = strtolower((string) ($finding[$findingKey] ?? ''));

      // OR logic: the finding must match at least one of the values.
      if (in_array($field, self::SUBSTRING_FILTER_FIELDS, TRUE)) {
        $matched = FALSE;
        foreach ($values as $value) {
          if ($value !== '' && str_contains($findingValue, $value)) {
            $matched = TRUE;
            break;
          }
        }
        if (!$matched) {
          return FALSE;
        }
        continue;
      }

      if (!in_array($findingValue, $values, TRUE)) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Recalculates the summary counts from filtered findings.
   *
   * @param array<int, array<string, mixed>> $findings
   *   The filtered findings.
   *
   * @return array{errors: int, warnings: int, notices: int, total_issues: int, acknowledged: int}
   *   Updated summary counts.
   */
  protected function recalculateSummary(array $findings): array {
    $counts = ['error' => 0, 'warning' => 0, 'notice' => 0];
    $acknowledged = 0;

    foreach ($findings as $finding) {
      // Acknowledged findings are informational: like in the unfiltered
      // summary, they do not count towards the severities or total_issues.
      if (!empty($finding['data']['acknowledged'])) {
        $acknowledged++;
        continue;
      }
      $severity = $finding['severity'] ?? 'notice';
      if (isset($counts[$severity])) {
        $counts[$severity]++;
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
   * Builds info about applied filters for inclusion in output.
   *
   * @param array<string, array<int, string>> $filters
   *   The parsed filters.
   *
   * @return array<string, array<int, string>>
   *   The filters info for output.
   */
  protected function buildAppliedFiltersInfo(array $filters): array {
    return $filters;
  }

  /**
   * Extracts available filter dimensions and values from findings.
   *
   * Inspects all findings to discover which filter dimensions have data
   * and counts occurrences for each value.
   *
   * @param array<int, array<string, mixed>> $findings
   *   The findings array from audit results.
   *
   * @return array<string, array<string, int>>
   *   Array keyed by filter field, containing arrays of value => count.
   */
  protected function extractFilterData(array $findings): array {
    $filterData = [];

    foreach (self::FILTERABLE_FIELDS as $filterName => $findingKey) {
      $filterData[$filterName] = [];
    }

    foreach ($findings as $finding) {
      foreach (self::FILTERABLE_FIELDS as $filterName => $findingKey) {
        $value = $finding[$findingKey] ?? NULL;
        if ($value === NULL || $value === '') {
          continue;
        }
        $value = (string) $value;
        if (!isset($filterData[$filterName][$value])) {
          $filterData[$filterName][$value] = 0;
        }
        $filterData[$filterName][$value]++;
      }
    }

    // Remove empty filter dimensions.
    return array_filter(
      $filterData,
      static fn(array $values): bool => !empty($values),
    );
  }

  /**
   * Outputs filter data as a formatted table.
   *
   * @param string $analyzerId
   *   The analyzer ID.
   * @param array<string, array<string, int>> $filterData
   *   The filter data.
   *
   * @return int
   *   The command exit code.
   */
  protected function outputFiltersTable(string $analyzerId, array $filterData): int {
    $io = $this->style;
    $io->title((string) self::interpolate('Available Filters for "@id"', ['@id' => $analyzerId]));

    if (empty($filterData)) {
      $io->note((string) self::interpolate('No filterable findings found for this analyzer.'));
      return self::EXIT_SUCCESS;
    }

    foreach ($filterData as $filterName => $values) {
      $this->output->writeln('');
      $this->output->writeln((string) self::interpolate('Filter: @name', ['@name' => $filterName]));

      $rows = [];
      // Sort by count descending.
      arsort($values);
      foreach ($values as $value => $count) {
        $rows[] = [(string) $value, (string) $count];
      }
      $io->table(['Value', 'Count'], $rows);
    }

    $this->output->writeln('');
    $io->note((string) self::interpolate('Usage: drush audit:run @id --filter="field:value"', ['@id' => $analyzerId]));
    $io->note((string) self::interpolate('Example: drush audit:run @id --filter="severity:warning"', ['@id' => $analyzerId]));
    $io->note((string) self::interpolate('Multiple filters: drush audit:run @id --filter="severity:error,category:security"', ['@id' => $analyzerId]));

    return self::EXIT_SUCCESS;
  }

  /**
   * Outputs filter data as JSON.
   *
   * @param string $analyzerId
   *   The analyzer ID.
   * @param array<string, array<string, int>> $filterData
   *   The filter data.
   *
   * @return int
   *   The command exit code.
   */
  protected function outputFiltersJson(string $analyzerId, array $filterData): int {
    $output = [
      'analyzer_id' => $analyzerId,
      'timestamp' => (new \DateTime())->format(\DateTime::ATOM),
      'filters' => [],
    ];

    foreach ($filterData as $filterName => $values) {
      $filterValues = [];
      arsort($values);
      foreach ($values as $value => $count) {
        $filterValues[] = [
          'value' => (string) $value,
          'count' => $count,
        ];
      }

      $output['filters'][] = [
        'field' => $filterName,
        'total_values' => count($filterValues),
        'values' => $filterValues,
      ];
    }

    $output['usage'] = [
      'filter_option' => '--filter="field:value[,field:value,...]"',
      'examples' => [
        'drush audit:run ' . $analyzerId . ' --filter="severity:warning"',
        'drush audit:run ' . $analyzerId . ' --filter="severity:error,category:security"',
      ],
    ];

    $this->output->writeln(
      (string) json_encode($output, self::JSON_FLAGS),
    );

    return self::EXIT_SUCCESS;
  }

  /**
   * Interpolates "@placeholder" tokens in a CLI message, without translation.
   *
   * @param string $message
   *   The message with placeholders.
   * @param array<string, mixed> $args
   *   The replacements, keyed by placeholder.
   *
   * @return string
   *   The interpolated message.
   */
  private static function interpolate(string $message, array $args = []): string {
    $replace = [];
    foreach ($args as $key => $value) {
      if (!is_array($value) && (!is_object($value) || method_exists($value, '__toString'))) {
        $replace[$key] = (string) $value;
      }
    }
    return strtr($message, $replace);
  }

}
