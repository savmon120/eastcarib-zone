<?php

declare(strict_types=1);

namespace Drupal\audit_testing\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit\StaticAnalysis\ScanDirectoriesTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes the PHPUnit test structure of custom modules.
 *
 * This analyzer does not execute PHPUnit (tests belong in CI/CD). It scans
 * the filesystem of custom modules and themes and reports:
 * - Custom modules without any test class (tests/src/<Type>/*Test.php)
 * - Test type distribution (Unit, Kernel, Functional, FunctionalJavascript)
 * - Test file and source file counts per module.
 *
 * @see https://phpunit.de/documentation.html
 */
#[AuditAnalyzer(
  id: 'testing',
  label: new TranslatableMarkup('Testing'),
  description: new TranslatableMarkup('Analyzes the test structure of custom modules: counts test files per suite (Unit, Kernel, Functional, FunctionalJavascript) and flags modules without any tests. Tests are not executed; run them in CI/CD.'),
  menu_title: new TranslatableMarkup('Testing'),
  output_directory: 'testing',
  weight: 2,
)]
class TestingAnalyzer extends AuditAnalyzerBase {

  use ScanDirectoriesTrait;

  /**
   * Score weights for different factors.
   *
   * Tests are not executed (use CI/CD for that), so the score is based on
   * the structural analysis only.
   */
  protected const SCORE_WEIGHTS = [
    'test_health' => 100,
  ];

  /**
   * Test type directories and their labels.
   */
  protected const TEST_TYPES = [
    'Unit' => 'Unit tests (no database, no Drupal bootstrap)',
    'Kernel' => 'Kernel tests (database, partial Drupal bootstrap)',
    'Functional' => 'Functional tests (full Drupal bootstrap, browser)',
    'FunctionalJavascript' => 'FunctionalJS tests (browser with JavaScript)',
  ];

  /**
   * List of module names to exclude from analysis.
   *
   * @var array<int, string>
   */
  protected array $excludeModules = [];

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
    $instance->configFactory = $container->get('config.factory');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function checkRequirements(): array {
    // No external tools required — this analyzer only scans directory
    // structure, it does not execute PHPUnit.
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $analysis_config = $this->loadAnalysisConfig();
    $this->excludeModules = $analysis_config['exclude_modules'];

    // Structural analysis only — no test execution.
    // Tests should be executed in CI/CD, not during site audits.
    $structure = $this->analyzeTestStructure($analysis_config);

    return $this->buildAnalyzeOutput($structure);
  }

  /**
   * Loads analysis configuration from module settings.
   *
   * @return array<string, mixed>
   *   Configuration array.
   */
  private function loadAnalysisConfig(): array {
    $config = $this->configFactory->get('audit_testing.settings');
    $audit_config = $this->configFactory->get('audit.settings');

    // Parse excluded modules list (one per line).
    $exclude_raw = $config->get('exclude_modules') ?? '';
    $exclude_modules = array_filter(array_map('trim', explode("\n", $exclude_raw)));

    return [
      'exclude_modules' => $exclude_modules,
      'scan_directories' => $this->getScanDirectories($audit_config),
    ];
  }

  /**
   * Analyzes test file structure across custom modules.
   *
   * This runs without executing PHPUnit — purely filesystem analysis.
   *
   * @param array<string, mixed> $analysis_config
   *   Analysis configuration.
   *
   * @return array<string, mixed>
   *   Structural analysis data.
   */
  protected function analyzeTestStructure(array $analysis_config): array {
    $scan_dirs = $analysis_config['scan_directories'];
    $modules_data = [];
    $modules_without_tests = [];
    $type_counts = array_fill_keys(array_keys(self::TEST_TYPES), 0);
    $total_test_files = 0;
    $total_source_files = 0;

    foreach ($scan_dirs as $scan_dir) {
      $this->scanDirectoryForModules(
        $scan_dir,
        $modules_data,
        $modules_without_tests,
        $type_counts,
        $total_test_files,
        $total_source_files
      );
    }

    return [
      'modules' => $modules_data,
      'modules_without_tests' => $modules_without_tests,
      'type_counts' => $type_counts,
      'total_test_files' => $total_test_files,
      'total_source_files' => $total_source_files,
      'total_modules' => count($modules_data),
      'modules_with_tests' => count($modules_data) - count($modules_without_tests),
    ];
  }

  /**
   * Scans a directory for Drupal modules and their test files.
   *
   * @param string $scan_dir
   *   Directory to scan.
   * @param array<string, mixed> &$modules_data
   *   Module data accumulator.
   * @param array<int, string> &$modules_without_tests
   *   List of modules without tests.
   * @param array<string, int> &$type_counts
   *   Test type counter.
   * @param int &$total_test_files
   *   Total test file counter.
   * @param int &$total_source_files
   *   Total source file counter.
   */
  private function scanDirectoryForModules(
    string $scan_dir,
    array &$modules_data,
    array &$modules_without_tests,
    array &$type_counts,
    int &$total_test_files,
    int &$total_source_files,
  ): void {
    if (!is_dir($scan_dir) || !is_readable($scan_dir)) {
      return;
    }

    $entries = scandir($scan_dir);
    if ($entries === FALSE) {
      return;
    }

    foreach ($entries as $entry) {
      if ($entry === '.' || $entry === '..') {
        continue;
      }

      $module_path = $scan_dir . '/' . $entry;
      if (!is_dir($module_path)) {
        continue;
      }

      // Check if it's a Drupal module (has .info.yml).
      $info_files = glob($module_path . '/*.info.yml');
      if (empty($info_files)) {
        continue;
      }

      $module_name = $entry;

      // Check if this module is excluded from analysis.
      if ($this->isModuleExcluded($module_name, $module_path)) {
        continue;
      }

      $test_dir = $module_path . '/tests/src';
      $src_dir = $module_path . '/src';

      $source_count = $this->countPhpFiles($src_dir);
      $total_source_files += $source_count;

      $module_test_types = [];
      $module_test_files = 0;

      foreach (array_keys(self::TEST_TYPES) as $type) {
        $type_dir = $test_dir . '/' . $type;
        $count = $this->countPhpFiles($type_dir);
        if ($count > 0) {
          $module_test_types[$type] = $count;
          $type_counts[$type] += $count;
          $module_test_files += $count;
        }
      }

      $total_test_files += $module_test_files;

      // A module is tested when it has at least one test class of any type.
      $test_class_files = 0;
      foreach (array_keys(self::TEST_TYPES) as $type) {
        $test_class_files += $this->countPhpFiles($test_dir . '/' . $type, 'Test.php');
      }
      $has_tests = $test_class_files > 0;

      $modules_data[$module_name] = [
        'path' => $this->shortenFilePath($module_path),
        'source_files' => $source_count,
        'test_files' => $module_test_files,
        'test_types' => $module_test_types,
        'has_tests' => $has_tests,
      ];

      if (!$has_tests) {
        $modules_without_tests[] = $module_name;
      }
    }
  }

  /**
   * Checks whether a module should be excluded from analysis.
   *
   * Matches against the module name or the full path.
   *
   * @param string $module_name
   *   The module directory name.
   * @param string $module_path
   *   The full path to the module directory.
   *
   * @return bool
   *   TRUE if the module should be excluded.
   */
  protected function isModuleExcluded(string $module_name, string $module_path): bool {
    foreach ($this->excludeModules as $pattern) {
      if ($pattern === '') {
        continue;
      }
      // Match by module name (exact).
      if ($pattern === $module_name) {
        return TRUE;
      }
      // Match by path (substring).
      if (str_contains($module_path, $pattern)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Counts PHP files recursively in a directory.
   *
   * @param string $dir
   *   Directory to count files in.
   * @param string $suffix
   *   Required file name suffix.
   *
   * @return int
   *   Number of matching PHP files.
   */
  protected function countPhpFiles(string $dir, string $suffix = '.php'): int {
    if (!is_dir($dir)) {
      return 0;
    }

    $count = 0;
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
      if ($file->isFile() && str_ends_with($file->getFilename(), $suffix)) {
        $count++;
      }
    }

    return $count;
  }

  /**
   * Shortens a file path by removing the DRUPAL_ROOT prefix.
   *
   * @param string $path
   *   The full file path.
   *
   * @return string
   *   The shortened path.
   */
  protected function shortenFilePath(string $path): string {
    $drupal_root = DRUPAL_ROOT;
    $project_root = dirname($drupal_root);

    if (str_starts_with($path, $drupal_root)) {
      return ltrim(substr($path, strlen($drupal_root)), '/');
    }
    if (str_starts_with($path, $project_root)) {
      return ltrim(substr($path, strlen($project_root)), '/');
    }

    return $path;
  }

  /**
   * Builds the final analyze output with all sections and scores.
   *
   * @param array<string, mixed> $structure
   *   Structural analysis data.
   *
   * @return array<string, mixed>
   *   Complete analysis output.
   */
  private function buildAnalyzeOutput(array $structure): array {
    $health_items = $this->buildHealthItems($structure);

    return [
      '_files' => [
        'test_health' => $this->createResult(
          $health_items,
          count(array_filter($health_items, static fn(array $i): bool => ($i['severity'] ?? '') === 'error')),
          count(array_filter($health_items, static fn(array $i): bool => ($i['severity'] ?? '') === 'warning')),
          count(array_filter($health_items, static fn(array $i): bool => ($i['severity'] ?? '') === 'notice'))
        ),
        'test_structure' => [
          'summary' => $this->buildTestStructureSummary($structure),
          'results' => [],
          'data' => $structure,
        ],
      ],
      'score' => $this->calculateScores($structure),
      'stats' => [
        'available' => TRUE,
        'modules_total' => $structure['total_modules'],
        'modules_with_tests' => $structure['modules_with_tests'],
        'modules_without_tests' => count($structure['modules_without_tests']),
      ],
    ];
  }

  /**
   * Builds the summary counters for the Test Structure section.
   *
   * @param array<string, mixed> $structure
   *   Structural analysis data.
   *
   * @return array<string, int>
   *   Summary with errors, warnings, notices counts.
   */
  private function buildTestStructureSummary(array $structure): array {
    $untested = count($structure['modules_without_tests'] ?? []);

    return [
      'errors' => 0,
      'warnings' => $untested,
      'notices' => 0,
    ];
  }

  /**
   * Builds result items for test health issues.
   *
   * Flags every custom module without any test.
   *
   * @param array<string, mixed> $structure
   *   Structural analysis data.
   *
   * @return array<int, array<string, mixed>>
   *   Result items.
   */
  private function buildHealthItems(array $structure): array {
    $items = [];

    foreach ($structure['modules_without_tests'] ?? [] as $module_name) {
      $items[] = $this->createResultItem(
        'warning',
        'MODULE_NO_TESTS',
        $this->t('Module @module has no automated tests. Add Kernel tests for code that uses entities, services or configuration, and Unit tests for pure logic.', [
          '@module' => $module_name,
        ]),
        ['module' => $module_name]
      );
    }

    return $items;
  }

  /**
   * Calculates the score from the test health factor.
   *
   * @param array<string, mixed> $structure
   *   Structural analysis data.
   *
   * @return array<string, mixed>
   *   Score data with overall and per-factor breakdown.
   */
  protected function calculateScores(array $structure): array {
    $health_score = $this->computeHealthScore($structure);

    return [
      'overall' => (int) round($health_score * self::SCORE_WEIGHTS['test_health'] / 100),
      'factors' => [
        'test_health' => [
          'score' => $health_score,
          'weight' => self::SCORE_WEIGHTS['test_health'],
          'label' => (string) $this->t('Test Health'),
          'description' => $this->buildHealthDescription($structure),
        ],
      ],
    ];
  }

  /**
   * Computes the test health score.
   *
   * Penalizes custom modules without tests.
   *
   * @param array<string, mixed> $structure
   *   Structural analysis data.
   *
   * @return int
   *   Score 0-100.
   */
  private function computeHealthScore(array $structure): int {
    // If no custom modules exist, nothing to score.
    if (($structure['total_modules'] ?? 0) === 0) {
      return 0;
    }

    // Penalize modules without tests (-5 each, max -40).
    $untested = count($structure['modules_without_tests'] ?? []);

    return 100 - min($untested * 5, 40);
  }

  /**
   * Builds description for test health score.
   *
   * @param array<string, mixed> $structure
   *   Structural analysis data.
   *
   * @return string
   *   Description text.
   */
  private function buildHealthDescription(array $structure): string {
    if (($structure['total_modules'] ?? 0) === 0) {
      return (string) $this->t('No custom modules found to analyze.');
    }

    $untested = count($structure['modules_without_tests'] ?? []);
    if ($untested > 0) {
      return $this->plainText($this->formatPlural($untested, '1 module without tests', '@count modules without tests'));
    }

    return (string) $this->t('All custom modules have tests');
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'test_health' => [
        'label' => $this->t('Test Coverage'),
        'description' => $this->t('Which custom modules have tests and which do not. Modules without any tests are flagged.'),
        'file_key' => 'test_health',
        'affects_score' => TRUE,
        'score_factor_key' => 'test_health',
        'weight' => self::SCORE_WEIGHTS['test_health'],
      ],
      'test_structure' => [
        'label' => $this->t('Test Structure'),
        'description' => $this->t('Test file distribution across custom modules. Lists all test types (Unit, Kernel, Functional) per module.'),
        'file_key' => 'test_structure',
        'affects_score' => FALSE,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];

    return match ($check_id) {
      'test_health' => $this->buildHealthContent($files),
      'test_structure' => $this->buildTestStructureContent($data),
      default => [],
    };
  }

  /**
   * Builds the test health section content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The _files data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildHealthContent(array $files): array {
    $section_data = $files['test_health'] ?? [];
    $results = $section_data['results'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $results,
      (string) $this->t('All custom modules have tests.'),
      function (array $item, $ui): array {
        return [
          'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
          'code' => $item['code'] ?? 'HEALTH_ISSUE',
          'file' => '',
          'label' => $item['message'] ?? '',
          'description' => ['#markup' => ''],
          'tags' => ['health', strtolower($item['code'] ?? 'unknown')],
        ];
      }
    );
  }

  /**
   * Builds the test structure section content (table).
   *
   * @param array<string, mixed> $data
   *   Full analysis data.
   *
   * @return array<string, mixed>
   *   Render array with table.
   */
  protected function buildTestStructureContent(array $data): array {
    $structure = $data['_files']['test_structure']['data'] ?? [];
    $modules = $structure['modules'] ?? [];

    if (empty($modules)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No custom modules found to analyze.'),
          'info'
        ),
      ];
    }

    // Modules without tests warning.
    $build = [];
    $without_tests = $structure['modules_without_tests'] ?? [];
    if (!empty($without_tests)) {
      $build['warning'] = $this->ui->message(
        (string) $this->t('@count module(s) have no tests: <strong>@modules</strong>', [
          '@count' => count($without_tests),
          '@modules' => implode(', ', $without_tests),
        ]),
        'warning'
      );
    }

    $type_summary = $this->buildTypeSummary($structure);
    if ($type_summary !== NULL) {
      $build['type_summary'] = $type_summary;
    }

    // Module table.
    $headers = [
      $this->ui->header((string) $this->t('Module')),
      $this->ui->header((string) $this->t('Source Files')),
      $this->ui->header((string) $this->t('Test Files')),
      $this->ui->header((string) $this->t('Test Types')),
    ];

    $rows = [];
    foreach ($modules as $name => $module_data) {
      $rows[] = $this->buildModuleRow((string) $name, $module_data);
    }

    $build['table'] = $this->ui->table($headers, $rows);

    return $build;
  }

  /**
   * Builds the test type distribution message.
   *
   * @param array<string, mixed> $structure
   *   The test structure data.
   *
   * @return array<string, mixed>|null
   *   The message render array, or NULL when no test type was found.
   */
  private function buildTypeSummary(array $structure): ?array {
    $type_counts = $structure['type_counts'] ?? [];
    $type_parts = [];
    foreach (self::TEST_TYPES as $type => $desc) {
      $count = $type_counts[$type] ?? 0;
      if ($count > 0) {
        $type_parts[] = $type . ': ' . $count;
      }
    }
    if (empty($type_parts)) {
      return NULL;
    }

    return $this->ui->message(
      (string) $this->t('Test type distribution: @types — @total test file(s) across @source source file(s).', [
        '@types' => implode(', ', $type_parts),
        '@total' => $structure['total_test_files'] ?? 0,
        '@source' => $structure['total_source_files'] ?? 0,
      ]),
      'info'
    );
  }

  /**
   * Builds the table row of one module.
   *
   * Modules without tests are highlighted as a warning; modules with tests
   * get no severity.
   *
   * @param string $name
   *   The module machine name.
   * @param array<string, mixed> $module_data
   *   The module test data.
   *
   * @return array<string, mixed>
   *   The table row.
   */
  private function buildModuleRow(string $name, array $module_data): array {
    $type_parts = [];
    foreach ($module_data['test_types'] ?? [] as $type => $count) {
      $type_parts[] = $type . ' (' . $count . ')';
    }
    $types_str = $type_parts === [] ? '—' : implode(', ', $type_parts);

    $severity = ($module_data['has_tests'] ?? FALSE) ? NULL : 'warning';

    return $this->ui->row([
      $this->ui->cell($name),
      $this->ui->cell((string) $module_data['source_files']),
      $this->ui->cell((string) $module_data['test_files']),
      $this->ui->cell($types_str),
    ], $severity);
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    $form = [];

    $form['exclude_modules'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Modules to exclude'),
      '#description' => $this->t('One module name per line. Excluded modules will not be scanned for tests and will not affect the score. Useful for simple helper modules, themes, or generated code that does not require testing.'),
      '#default_value' => $config['exclude_modules'] ?? '',
      '#rows' => 5,
      '#attributes' => [
        'placeholder' => "tailwindcss\nmy_simple_helper",
      ],
    ];

    return $form;
  }

}
