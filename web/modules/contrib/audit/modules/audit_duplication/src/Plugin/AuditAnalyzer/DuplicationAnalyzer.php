<?php

declare(strict_types=1);

namespace Drupal\audit_duplication\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit\StaticAnalysis\ScanDirectoriesTrait;
use Drupal\Component\Utility\Html;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Detects duplicated code (clones / copy-paste) in custom modules and themes.
 *
 * Uses jscpd (an npm package) to scan PHP, Twig, JavaScript, and CSS files
 * for duplicated code blocks. Reports clone pairs with file locations, line
 * counts, and token counts to help identify refactoring opportunities.
 *
 * jscpd must be installed globally via npm. See checkRequirements() for
 * detection logic and getInstallationInstructions() for installation steps.
 *
 * @see https://github.com/kucherenko/jscpd
 */
#[AuditAnalyzer(
  id: 'duplication',
  label: new TranslatableMarkup('Code Duplication'),
  description: new TranslatableMarkup('Detects duplicated code (clones / copy-paste) in custom modules and themes using jscpd.'),
  menu_title: new TranslatableMarkup('Code Duplication'),
  output_directory: 'duplication',
  weight: 3,
)]
class DuplicationAnalyzer extends AuditAnalyzerBase {

  use ScanDirectoriesTrait;

  /**
   * Score weights for different factors.
   *
   * Single factor design: duplication_ratio covers the entire score with
   * weight 100. Using two factors (ratio + clone count) would add complexity
   * without meaningful differentiation — both metrics move together. A single
   * factor is simpler to reason about and easier to configure.
   */
  protected const SCORE_WEIGHTS = [
    'duplication_ratio' => 100,
  ];

  /**
   * Default configuration values.
   */
  protected const DEFAULT_MIN_LINES = 5;
  protected const DEFAULT_MIN_TOKENS = 50;
  protected const DEFAULT_MAX_CLONES_DISPLAY = 50;
  protected const DEFAULT_TIMEOUT = 600;

  /**
   * File extensions scanned per jscpd format.
   *
   * By default jscpd only scans .php and .phtml for PHP and ignores Drupal's
   * PHP extensions. The --formats-exts option replaces jscpd's whole extension
   * map, so every scanned format is listed here with its jscpd defaults.
   */
  protected const FORMAT_EXTENSIONS = [
    'php' => ['php', 'phtml', 'module', 'install', 'theme', 'inc', 'profile', 'engine'],
    'twig' => ['twig'],
    'javascript' => ['js', 'es', 'es6', 'mjs', 'cjs'],
    'css' => ['css', 'gss'],
  ];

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
   *
   * Validates jscpd binary availability.
   *
   * Detection order:
   * 1. vendor/bin/jscpd (unlikely for npm packages, but checked for parity).
   * 2. System PATH via ExecutableFinder (typical npm global install).
   * 3. If found, runs jscpd --version to verify it works.
   */
  public function checkRequirements(): array {
    $warnings = [];

    $jscpd_path = $this->findJscpdBinary();
    if (!$jscpd_path) {
      $warnings[] = (string) $this->t(
        'jscpd is not installed. With DDEV: <code>ddev exec npm install -g jscpd</code>. Without DDEV: <code>npm install -g jscpd</code>.'
      );
      return $warnings;
    }

    // Verify jscpd actually executes.
    try {
      $process = new Process([$jscpd_path, '--version']);
      $process->setTimeout(10);
      $process->run();

      if (!$process->isSuccessful()) {
        $error = $process->getErrorOutput() ?: $process->getOutput();
        $warnings[] = (string) $this->t(
          'jscpd is installed but not working properly. Error: @error. Try reinstalling: npm install -g jscpd@4.2.2',
          ['@error' => mb_substr($error, 0, 300)]
        );
      }
    }
    catch (\Exception $e) {
      $warnings[] = (string) $this->t(
        'Could not verify jscpd installation: @error. Try reinstalling: npm install -g jscpd',
        ['@error' => $e->getMessage()]
      );
    }

    return $warnings;
  }

  /**
   * Gets detailed installation instructions for jscpd.
   *
   * @return array<string, mixed>
   *   Associative array with keys: title, steps, notes, documentation.
   */
  protected function getInstallationInstructions(): array {
    return [
      'title' => (string) $this->t('How to install jscpd for code duplication analysis'),
      'steps' => [
        [
          'command' => 'ddev exec npm install -g jscpd',
          'description' => (string) $this->t('DDEV: Install jscpd globally inside the web container. Run this once from your host machine.'),
        ],
        [
          'command' => 'npm install -g jscpd',
          'description' => (string) $this->t('Without DDEV: Install jscpd globally on the host or container where Drupal runs. Requires Node.js and npm.'),
        ],
        [
          'command' => 'jscpd --version',
          'description' => (string) $this->t('Verify the installation. You should see the jscpd version number.'),
        ],
      ],
      'notes' => [
        (string) $this->t('jscpd is a copy-paste detector that supports PHP, Twig, JavaScript, CSS, and many other languages.'),
        (string) $this->t('DDEV note: the install is not persistent. If the web container is rebuilt (for example after <code>ddev delete</code> or <code>ddev debug rebuild</code>), re-run <code>ddev exec npm install -g jscpd</code>. A regular <code>ddev restart</code> does NOT lose it.'),
        (string) $this->t('Node.js and npm are required. They are already available in the DDEV web container.'),
        (string) $this->t('jscpd is a DEV-only tool. Do not install it on production servers.'),
      ],
      'documentation' => 'https://github.com/kucherenko/jscpd',
    ];
  }

  /**
   * Builds installation instructions render array.
   *
   * @return array<string, mixed>
   *   A render array with installation steps.
   */
  protected function buildInstallationInstructions(): array {
    $instructions = $this->getInstallationInstructions();

    $build = [
      '#type' => 'details',
      '#title' => $instructions['title'],
      '#open' => TRUE,
    ];

    $steps_html = '<ol>';
    foreach ($instructions['steps'] as $step) {
      $steps_html .= '<li>';
      $steps_html .= '<pre><code>' . htmlspecialchars($step['command'], ENT_QUOTES, 'UTF-8') . '</code></pre>';
      $steps_html .= '<small>' . $step['description'] . '</small>';
      $steps_html .= '</li>';
    }
    $steps_html .= '</ol>';

    $build['steps'] = ['#markup' => $steps_html];

    if (!empty($instructions['notes'])) {
      $notes_html = '<ul>';
      foreach ($instructions['notes'] as $note) {
        $notes_html .= '<li>' . $note . '</li>';
      }
      $notes_html .= '</ul>';
      $build['notes'] = [
        '#prefix' => '<p><strong>' . $this->t('Notes:') . '</strong></p>',
        '#markup' => $notes_html,
      ];
    }

    if (!empty($instructions['documentation'])) {
      $build['docs'] = [
        '#markup' => '<p>' . $this->t('Documentation: <a href="@url" target="_blank">@url</a>', [
          '@url' => $instructions['documentation'],
        ]) . '</p>',
      ];
    }

    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $config = $this->configFactory->get('audit_duplication.settings');
    $audit_config = $this->configFactory->get('audit.settings');

    $timeout = (int) ($audit_config->get('execution_timeout') ?? self::DEFAULT_TIMEOUT);

    // Get paths from global audit configuration.
    $paths = $this->getScanDirectories($audit_config);
    $exclude_patterns = $this->getExcludePatterns();

    if (empty($paths)) {
      return $this->buildEmptyResults();
    }

    // Run jscpd analysis.
    $jscpd_results = $this->runJscpd($paths, $exclude_patterns, $config, $timeout);

    if (isset($jscpd_results['error'])) {
      // Return error results without crashing the page.
      return $this->buildErrorResults($jscpd_results['error']);
    }

    $duplicates = $jscpd_results['duplicates'] ?? [];
    $statistics = $jscpd_results['statistics'] ?? [];
    $jscpd_version = $jscpd_results['version'] ?? '';

    $max_display = (int) ($config->get('max_clones_display') ?? self::DEFAULT_MAX_CLONES_DISPLAY);
    $min_lines = (int) ($config->get('min_lines') ?? self::DEFAULT_MIN_LINES);

    // Build clone result items.
    $clone_results = $this->buildCloneResults($duplicates, $min_lines, $max_display);

    // Calculate score from global duplication percentage.
    $global_percentage = (float) ($statistics['total']['percentage'] ?? 0.0);
    $score = $this->calculateDuplicationScore($global_percentage);

    $score_description = $this->plainText($this->t(
      'Global duplication: @pct%. @count clone pairs found.',
      [
        '@pct' => number_format($global_percentage, 1),
        '@count' => count($duplicates),
      ]
    ));

    return [
      '_files' => [
        'clones' => $this->createResult(
          $clone_results['results'],
          0,
          $clone_results['warnings'],
          $clone_results['notices']
        ),
        'language_breakdown' => $this->createResult([], 0, 0, 0),
        'overview' => $this->createResult([], 0, 0, 0),
      ],
      'score' => ['factors' => ['duplication_ratio' => $this->buildRatioFactor($score, $score_description)]],
      'duplicates' => $duplicates,
      'statistics' => $statistics,
      'paths_analyzed' => $paths,
      'jscpd_version' => $jscpd_version,
      'config' => [
        'min_lines' => $min_lines,
        'min_tokens' => (int) ($config->get('min_tokens') ?? self::DEFAULT_MIN_TOKENS),
      ],
    ];
  }

  /**
   * Runs jscpd on the specified paths.
   *
   * Creates a temporary directory for jscpd JSON output, builds and executes
   * the jscpd command, parses the report, and cleans up the temp directory.
   *
   * Exit codes: 0 = success (no duplicates), 1 = success (duplicates found).
   * Any other exit code is treated as an error.
   *
   * @param array<int, string> $paths
   *   Absolute filesystem paths to scan.
   * @param array<int, string> $exclude_patterns
   *   Patterns to exclude.
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The module configuration.
   * @param int $timeout
   *   Execution timeout in seconds.
   *
   * @return array<string, mixed>
   *   On success: ['duplicates' => [...], 'statistics' => [...],
   *   'version' => '...'].
   *   On error: ['error' => 'Human-readable error message']
   */
  protected function runJscpd(array $paths, array $exclude_patterns, $config, int $timeout): array {
    $jscpd_path = $this->findJscpdBinary();
    if (!$jscpd_path) {
      return ['error' => (string) $this->t('jscpd is not installed. Install it globally via npm: npm install -g jscpd')];
    }

    // Determine which formats to scan.
    $formats = $this->resolveFormats($config);
    if (empty($formats)) {
      return ['error' => (string) $this->t('No file formats selected for scanning. Enable at least one format in the duplication settings.')];
    }

    // Detect jscpd version for display.
    $version = $this->detectJscpdVersion($jscpd_path);

    // Create temporary output directory.
    $tmp_dir = sys_get_temp_dir() . '/jscpd_' . uniqid('', TRUE);
    if (!mkdir($tmp_dir, 0700, TRUE)) {
      return ['error' => (string) $this->t('Could not create temporary directory for jscpd output.')];
    }

    try {
      $command = $this->buildJscpdCommand($jscpd_path, $tmp_dir, $formats, $paths, $exclude_patterns, $config);

      $process = new Process($command);
      $process->setTimeout($timeout);
      $process->run();

      $failure = $this->jscpdFailure($process);
      if ($failure !== NULL) {
        return $failure;
      }

      $loaded = $this->loadJscpdReport($tmp_dir);
      if (isset($loaded['error'])) {
        return $loaded;
      }

      return [
        'duplicates' => $loaded['report']['duplicates'] ?? [],
        'statistics' => $loaded['report']['statistics'] ?? [],
        'version' => $version,
      ];
    }
    catch (ProcessTimedOutException $e) {
      return [
        'error' => $this->plainText($this->t(
        'jscpd timed out after @seconds seconds. Increase the execution timeout in audit settings or reduce the number of paths to scan.',
        ['@seconds' => $timeout]
        )),
      ];
    }
    catch (\Exception $e) {
      return [
        'error' => $this->plainText($this->t(
        'jscpd encountered an unexpected error: @error',
        ['@error' => $e->getMessage()]
        )),
      ];
    }
    finally {
      // Always clean up the temp directory.
      $this->removeTempDir($tmp_dir);
    }
  }

  /**
   * Builds the jscpd command line.
   *
   * @param string $jscpd_path
   *   Path to the jscpd binary.
   * @param string $tmp_dir
   *   Directory where jscpd writes its report.
   * @param array<int, string> $formats
   *   The jscpd format identifiers to scan.
   * @param array<int, string> $paths
   *   Absolute filesystem paths to scan.
   * @param array<int, string> $exclude_patterns
   *   Patterns to exclude.
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The module configuration.
   *
   * @return array<int, string>
   *   The command and its arguments.
   */
  private function buildJscpdCommand(string $jscpd_path, string $tmp_dir, array $formats, array $paths, array $exclude_patterns, $config): array {
    $min_lines = (int) ($config->get('min_lines') ?? self::DEFAULT_MIN_LINES);
    $min_tokens = (int) ($config->get('min_tokens') ?? self::DEFAULT_MIN_TOKENS);

    $command = [
      $jscpd_path,
      '--silent',
      '--reporters', 'json',
      '--output', $tmp_dir,
      '--mode', 'mild',
      '--min-lines', (string) $min_lines,
      '--min-tokens', (string) $min_tokens,
      '--format', implode(',', $formats),
      '--formats-exts', $this->buildFormatsExts($formats),
      '--absolute',
    ];

    // The jscpd tool keeps only the LAST --ignore option, so all globs must be
    // passed comma-separated in a single one.
    $ignore = $this->buildIgnoreGlobs($exclude_patterns);
    if ($ignore !== '') {
      $command[] = '--ignore';
      $command[] = $ignore;
    }

    foreach ($paths as $path) {
      $command[] = $path;
    }

    return $command;
  }

  /**
   * Returns an error result when jscpd exited with an error code.
   *
   * Exit code 0 = no duplicates; exit code 1 = duplicates found. Both are
   * valid results. Anything else is an actual error.
   *
   * @param \Symfony\Component\Process\Process $process
   *   The finished jscpd process.
   *
   * @return array<string, string>|null
   *   The error result, or NULL when the exit code is valid.
   */
  private function jscpdFailure(Process $process): ?array {
    $exit_code = $process->getExitCode();
    if ($exit_code === 0 || $exit_code === 1) {
      return NULL;
    }

    $error_output = $process->getErrorOutput() ?: $process->getOutput();
    return [
      'error' => $this->plainText($this->t(
        'jscpd failed with exit code @code. Error: @error',
        [
          '@code' => (string) $exit_code,
          '@error' => mb_substr($error_output, 0, 500),
        ]
      )),
    ];
  }

  /**
   * Reads and decodes the JSON report written by jscpd.
   *
   * @param string $tmp_dir
   *   Directory where jscpd wrote its report.
   *
   * @return array<string, mixed>
   *   ['report' => array] on success, ['error' => string] otherwise.
   */
  private function loadJscpdReport(string $tmp_dir): array {
    $report_file = $tmp_dir . '/jscpd-report.json';
    if (!file_exists($report_file)) {
      // Jscpd may write to a different filename depending on version.
      $json_files = glob($tmp_dir . '/*.json');
      if (empty($json_files)) {
        return ['error' => (string) $this->t('jscpd did not produce a JSON report. Check that jscpd version 4.x is installed.')];
      }
      $report_file = reset($json_files);
    }

    $json_content = file_get_contents($report_file);
    if ($json_content === FALSE) {
      return ['error' => (string) $this->t('Could not read jscpd JSON report.')];
    }

    $report = json_decode($json_content, TRUE);
    if (!is_array($report)) {
      return ['error' => (string) $this->t('Could not parse jscpd JSON report. Verify jscpd is version 4.x.')];
    }

    return ['report' => $report];
  }

  /**
   * Reads the location of one side of a jscpd clone pair.
   *
   * @param array<string, mixed> $file
   *   The raw jscpd "firstFile" or "secondFile" entry.
   *
   * @return array{path: string, start: int, end: int}
   *   The file path and the first and last line of the clone.
   */
  private function cloneLocation(array $file): array {
    $start = (int) ($file['start'] ?? ($file['startLoc']['line'] ?? 1));

    return [
      'path' => (string) ($file['name'] ?? ''),
      'start' => $start,
      'end' => (int) ($file['end'] ?? ($file['endLoc']['line'] ?? $start)),
    ];
  }

  /**
   * Builds the duplication ratio score factor.
   *
   * @param int $score
   *   The factor score.
   * @param string $description
   *   The factor description.
   *
   * @return array<string, mixed>
   *   The score factor.
   */
  private function buildRatioFactor(int $score, string $description): array {
    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['duplication_ratio'],
      'label' => (string) $this->t('Duplication Ratio'),
      'description' => $description,
    ];
  }

  /**
   * Detects the installed jscpd version string.
   *
   * @param string $jscpd_path
   *   Path to the jscpd binary.
   *
   * @return string
   *   The version string, or empty string if not detectable.
   */
  protected function detectJscpdVersion(string $jscpd_path): string {
    try {
      $process = new Process([$jscpd_path, '--version']);
      $process->setTimeout(10);
      $process->run();
      return trim($process->getOutput() ?: $process->getErrorOutput());
    }
    catch (\Exception $e) {
      return '';
    }
  }

  /**
   * Removes a temporary directory and all its contents.
   *
   * @param string $dir
   *   The directory path to remove.
   */
  protected function removeTempDir(string $dir): void {
    if (!is_dir($dir)) {
      return;
    }
    foreach (glob($dir . '/*') ?: [] as $file) {
      if (is_file($file)) {
        unlink($file);
      }
    }
    rmdir($dir);
  }

  /**
   * Resolves the list of jscpd format identifiers from configuration.
   *
   * Maps the boolean config flags (format_php, format_twig, etc.) to the
   * jscpd format names expected on the command line.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The module configuration.
   *
   * @return array<int, string>
   *   List of jscpd format strings, e.g. ['php', 'twig', 'javascript', 'css'].
   */
  protected function resolveFormats($config): array {
    $format_map = [
      'format_php' => 'php',
      'format_twig' => 'twig',
      'format_javascript' => 'javascript',
      'format_css' => 'css',
    ];

    $formats = [];
    foreach ($format_map as $config_key => $jscpd_format) {
      if ((bool) ($config->get($config_key) ?? TRUE)) {
        $formats[] = $jscpd_format;
      }
    }

    return $formats;
  }

  /**
   * Builds the value of the jscpd --formats-exts option.
   *
   * @param array<int, string> $formats
   *   Enabled jscpd format names, as returned by resolveFormats().
   *
   * @return string
   *   Value like "php:php,module;twig:twig" listing only the enabled formats.
   */
  protected function buildFormatsExts(array $formats): string {
    $parts = [];
    foreach ($formats as $format) {
      $parts[] = $format . ':' . implode(',', self::FORMAT_EXTENSIONS[$format]);
    }

    return implode(';', $parts);
  }

  /**
   * Builds the value of the jscpd --ignore option.
   *
   * Mirrors AuditAnalyzerBase::isExcludedPath(): a pattern excludes a file
   * when the file name matches the glob ("*Test.php") or when the path
   * contains the pattern as a directory ("tests/", "node_modules/"). jscpd
   * needs the glob "any directory, then p" for the first case and "any
   * directory, then p, then anything below" for the second, because a glob
   * ending in a slash matches no file.
   *
   * @param array<int, string> $patterns
   *   Exclude patterns, one glob or directory per item.
   *
   * @return string
   *   Comma-separated globs, or an empty string when there is nothing to
   *   exclude. Patterns containing a comma are skipped, as jscpd could not
   *   tell them apart from the separator.
   */
  protected function buildIgnoreGlobs(array $patterns): string {
    $globs = [];
    foreach ($patterns as $pattern) {
      $pattern = trim(trim($pattern), '/');
      if ($pattern === '' || str_contains($pattern, ',')) {
        continue;
      }
      $globs[] = '**/' . $pattern;
      $globs[] = '**/' . $pattern . '/**';
    }

    return implode(',', $globs);
  }

  /**
   * Builds clone result items from raw jscpd duplicate data.
   *
   * @param array<int, array<string, mixed>> $duplicates
   *   Raw jscpd duplicates array.
   * @param int $min_lines
   *   Minimum lines threshold (used to determine severity).
   * @param int $max_display
   *   Maximum number of clones to include in results.
   *
   * @return array<string, mixed>
   *   Array with 'results', 'warnings', and 'notices' keys.
   */
  protected function buildCloneResults(array $duplicates, int $min_lines, int $max_display): array {
    $results = [];
    $warnings = 0;
    $notices = 0;

    foreach (array_slice($duplicates, 0, max($max_display, 0)) as $duplicate) {
      $item = $this->buildCloneItem($duplicate, $min_lines);
      if ($item['severity'] === 'warning') {
        $warnings++;
      }
      else {
        $notices++;
      }
      $results[] = $item;
    }

    return [
      'results' => $results,
      'warnings' => $warnings,
      'notices' => $notices,
    ];
  }

  /**
   * Builds the result item of one jscpd clone pair.
   *
   * @param array<string, mixed> $duplicate
   *   One raw jscpd duplicate.
   * @param int $min_lines
   *   Minimum lines threshold; a clone of twice that size is a warning.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  private function buildCloneItem(array $duplicate, int $min_lines): array {
    $first = $this->cloneLocation($duplicate['firstFile'] ?? []);
    $second = $this->cloneLocation($duplicate['secondFile'] ?? []);
    $lines = (int) ($duplicate['lines'] ?? 0);
    $tokens = (int) ($duplicate['tokens'] ?? 0);

    $first_path = $first['path'];
    $second_path = $second['path'];
    $first_start = $first['start'];
    $second_start = $second['start'];

    return $this->createResultItem(
      ($lines >= $min_lines * 2) ? 'warning' : 'notice',
      'DUPLICATED_CODE',
      $this->t(
        '@file1:@line1 <-> @file2:@line2 (@lines lines, @tokens tokens)',
        [
          '@file1' => basename($first_path),
          '@line1' => $first_start,
          '@file2' => basename($second_path),
          '@line2' => $second_start,
          '@lines' => $lines,
          '@tokens' => $tokens,
        ]
      ),
      [
        'first_file' => $first_path,
        'first_start' => $first_start,
        'first_end' => $first['end'],
        'second_file' => $second_path,
        'second_start' => $second_start,
        'second_end' => $second['end'],
        'lines' => $lines,
        'tokens' => $tokens,
        'format' => (string) ($duplicate['format'] ?? ''),
        'relative_first' => $this->makeRelativePath($first_path),
        'relative_second' => $this->makeRelativePath($second_path),
      ]
    );
  }

  /**
   * Calculates a score from 0-100 based on global duplication percentage.
   *
   * Scoring thresholds (industry-standard for acceptable duplication):
   * - 0-3%: Excellent (score 100-90)
   * - 3-10%: Good (score 90-70)
   * - 10-20%: Acceptable (score 70-50)
   * - 20-50%: Poor (score 50-20)
   * - 50%+: Very poor (score 20-0)
   *
   * @param float $percentage
   *   Global duplication percentage from jscpd.
   *
   * @return int
   *   Score from 0 to 100.
   */
  protected function calculateDuplicationScore(float $percentage): int {
    if ($percentage <= 0) {
      return 100;
    }
    if ($percentage <= 3) {
      // 0-3%: score 100 to 90.
      return (int) round(100 - ($percentage / 3) * 10);
    }
    if ($percentage <= 10) {
      // 3-10%: score 90 to 70.
      return (int) round(90 - (($percentage - 3) / 7) * 20);
    }
    if ($percentage <= 20) {
      // 10-20%: score 70 to 50.
      return (int) round(70 - (($percentage - 10) / 10) * 20);
    }
    if ($percentage <= 50) {
      // 20-50%: score 50 to 20.
      return (int) round(50 - (($percentage - 20) / 30) * 30);
    }
    // 50%+: score 20 down to 0.
    return (int) max(0, round(20 - (($percentage - 50) / 50) * 20));
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'clones' => [
        'label' => $this->t('Duplicated Code Clones'),
        'description' => $this->t('Clone pairs detected by jscpd. Each entry shows two locations with identical or near-identical code blocks.'),
        'file_types' => ['php', 'twig', 'js', 'css'],
        'affects_score' => TRUE,
        'file_key' => 'clones',
        'score_factor_key' => 'duplication_ratio',
        'weight' => self::SCORE_WEIGHTS['duplication_ratio'],
      ],
      'language_breakdown' => [
        'label' => $this->t('Duplication by Language'),
        'description' => $this->t('Per-language breakdown of files scanned and duplication percentages.'),
        'file_types' => [],
        'affects_score' => FALSE,
        'file_key' => 'language_breakdown',
        'score_factor_key' => NULL,
      ],
      'overview' => [
        'label' => $this->t('Analysis Overview'),
        'description' => $this->t('Summary of the analysis: paths scanned, tool version, and global duplication percentage.'),
        'file_types' => [],
        'affects_score' => FALSE,
        'file_key' => 'overview',
        'score_factor_key' => NULL,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    return match ($check_id) {
      'clones' => $this->buildClonesContent($data),
      'language_breakdown' => $this->buildLanguageBreakdownContent($data),
      'overview' => $this->buildOverviewContent($data),
      default => [],
    };
  }

  /**
   * Builds content for the clones section.
   *
   * @param array<string, mixed> $data
   *   Full analysis data.
   *
   * @return array<string, mixed>
   *   Render array with faceted issue list.
   */
  protected function buildClonesContent(array $data): array {
    $files = $data['_files'] ?? [];
    $clones_data = $files['clones'] ?? [];
    $results = $clones_data['results'] ?? [];

    if (!empty($data['error'])) {
      return [
        'message' => $this->ui->message(Html::escape((string) $data['error']), 'warning'),
        'instructions' => $this->buildInstallationInstructions(),
      ];
    }

    return $this->ui->buildIssueListFromResults(
      $results,
      (string) $this->t('No duplicated code detected. Excellent DRY compliance.'),
      function (array $item, $ui): array {
        return $this->buildCloneIssueItem($item, $ui);
      }
    );
  }

  /**
   * Builds a single clone issue item for the faceted list.
   *
   * @param array<string, mixed> $item
   *   The result item from buildCloneResults().
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The issue item array for buildIssueListFromResults().
   */
  private function buildCloneIssueItem(array $item, AuditComponentBuilder $ui): array {
    $details = $item['details'] ?? [];
    $severity = $item['severity'] ?? 'notice';
    $first_path = (string) ($details['first_file'] ?? '');
    $second_path = (string) ($details['second_file'] ?? '');
    $first_start = (int) ($details['first_start'] ?? 1);
    $second_start = (int) ($details['second_start'] ?? 1);
    $lines = (int) ($details['lines'] ?? 0);
    $tokens = (int) ($details['tokens'] ?? 0);
    $relative_first = (string) ($details['relative_first'] ?? $first_path);
    $relative_second = (string) ($details['relative_second'] ?? $second_path);

    $description_markup = '<p>' . (string) $this->t(
      'Second location: <code>@file:@line</code> (@lines lines, @tokens tokens)',
      [
        '@file' => $relative_second,
        '@line' => $second_start,
        '@lines' => $lines,
        '@tokens' => $tokens,
      ]
    ) . '</p>';

    return [
      'severity' => $severity,
      'code' => 'DUPLICATED_CODE',
      'file' => $relative_first,
      'label' => $item['message'] ?? '',
      'description' => ['#markup' => $description_markup],
      'code_snippet' => $ui->buildIssueCodeSnippet(
        ['file' => $first_path, 'line' => $first_start],
        $severity
      ),
      'tags' => ['duplication', 'dry', 'refactor'],
      'custom_data' => $this->buildModuleCustomData($first_path),
    ];
  }

  /**
   * Builds content for the language breakdown section.
   *
   * @param array<string, mixed> $data
   *   Full analysis data.
   *
   * @return array<string, mixed>
   *   Render array with a table of per-language statistics.
   */
  protected function buildLanguageBreakdownContent(array $data): array {
    $statistics = $data['statistics'] ?? [];
    $formats_data = $statistics['formats'] ?? [];

    if (empty($formats_data)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No language breakdown available. Run the analysis to populate this section.'),
          'info'
        ),
      ];
    }

    $headers = [
      $this->ui->header((string) $this->t('Language')),
      $this->ui->header((string) $this->t('Files'), 'right'),
      $this->ui->header((string) $this->t('Duplication %'), 'right'),
    ];

    $rows = [];
    foreach ($formats_data as $format => $format_stats) {
      $total = $format_stats['total'] ?? [];
      $pct = isset($total['percentage']) ? number_format((float) $total['percentage'], 1) . '%' : '0%';
      $files = (int) ($total['sourceFilesCount'] ?? $total['files'] ?? 0);

      $rows[] = $this->ui->row([
        $this->ui->cell(htmlspecialchars(ucfirst($format), ENT_QUOTES, 'UTF-8')),
        $this->ui->cell((string) $files),
        $this->ui->cell($pct),
      ]);
    }

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds content for the overview section.
   *
   * @param array<string, mixed> $data
   *   Full analysis data.
   *
   * @return array<string, mixed>
   *   Render array with analysis summary.
   */
  protected function buildOverviewContent(array $data): array {
    if (!empty($data['error'])) {
      return [
        'message' => $this->ui->message(Html::escape((string) $data['error']), 'warning'),
        'instructions' => $this->buildInstallationInstructions(),
      ];
    }

    $statistics = $data['statistics'] ?? [];
    $total = $statistics['total'] ?? [];
    $paths = $data['paths_analyzed'] ?? [];
    $version = (string) ($data['jscpd_version'] ?? '');
    $duplicates = $data['duplicates'] ?? [];

    $global_pct = number_format((float) ($total['percentage'] ?? 0.0), 2);
    $total_clones = count($duplicates);
    $total_tokens = (int) ($total['duplicatedTokens'] ?? 0);

    $paths_html = '<ul>';
    foreach ($paths as $path) {
      $paths_html .= '<li><code>' . htmlspecialchars($path, ENT_QUOTES, 'UTF-8') . '</code></li>';
    }
    $paths_html .= '</ul>';

    $markup = '<div class="audit-info-box">';
    $markup .= '<p><strong>' . $this->t('Global duplication:') . '</strong> ' . $global_pct . '%</p>';
    $markup .= '<p><strong>' . $this->t('Total clone pairs:') . '</strong> ' . $total_clones . '</p>';
    $markup .= '<p><strong>' . $this->t('Duplicated tokens:') . '</strong> ' . number_format($total_tokens) . '</p>';

    if ($version !== '') {
      $markup .= '<p><strong>' . $this->t('jscpd version:') . '</strong> ' . htmlspecialchars($version, ENT_QUOTES, 'UTF-8') . '</p>';
    }

    $markup .= '<p><strong>' . $this->t('Paths analyzed:') . '</strong></p>' . $paths_html;
    $markup .= '</div>';

    return [
      'summary' => ['#markup' => $markup],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'scope' => [
        '#type' => 'details',
        '#title' => $this->t('Analysis Scope'),
        '#open' => TRUE,
        'paths_info' => [
          '#type' => 'item',
          '#markup' => $this->t('Paths to analyze and exclude patterns are configured in the <a href=":url">main audit settings</a> (scan_directories and exclude_patterns).', [
            ':url' => Url::fromRoute('audit.settings')->toString(),
          ]),
        ],
        'min_lines' => [
          '#type' => 'number',
          '#title' => $this->t('Minimum duplicated lines'),
          '#description' => $this->t('Minimum number of consecutive lines to consider as a clone. Lower values find more clones but increase false positives.'),
          '#default_value' => $config['min_lines'] ?? self::DEFAULT_MIN_LINES,
          '#min' => 3,
          '#max' => 200,
        ],
        'min_tokens' => [
          '#type' => 'number',
          '#title' => $this->t('Minimum duplicated tokens'),
          '#description' => $this->t('Minimum number of tokens (code units) in a clone block. Token-based matching is more accurate than line-based.'),
          '#default_value' => $config['min_tokens'] ?? self::DEFAULT_MIN_TOKENS,
          '#min' => 20,
          '#max' => 500,
        ],
      ],
      'formats' => [
        '#type' => 'details',
        '#title' => $this->t('File Formats'),
        '#open' => TRUE,
        'format_php' => [
          '#type' => 'checkbox',
          '#title' => $this->t('PHP (.php, .module, .install, .theme, .inc, .profile)'),
          '#default_value' => $config['format_php'] ?? TRUE,
        ],
        'format_twig' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Twig templates (.twig)'),
          '#default_value' => $config['format_twig'] ?? TRUE,
        ],
        'format_javascript' => [
          '#type' => 'checkbox',
          '#title' => $this->t('JavaScript (.js)'),
          '#default_value' => $config['format_javascript'] ?? TRUE,
        ],
        'format_css' => [
          '#type' => 'checkbox',
          '#title' => $this->t('CSS (.css)'),
          '#default_value' => $config['format_css'] ?? TRUE,
        ],
      ],
      'display' => [
        '#type' => 'details',
        '#title' => $this->t('Display Options'),
        '#open' => FALSE,
        'max_clones_display' => [
          '#type' => 'number',
          '#title' => $this->t('Maximum clones to display'),
          '#description' => $this->t('Limits the number of clone pairs shown in the report. Does not affect score calculation.'),
          '#default_value' => $config['max_clones_display'] ?? self::DEFAULT_MAX_CLONES_DISPLAY,
          '#min' => 5,
          '#max' => 500,
        ],
        'timeout_info' => [
          '#type' => 'item',
          '#markup' => $this->t('Execution timeout is configured in the <a href=":url">main audit settings</a> (execution_timeout). Default is @default seconds — increase for large codebases.', [
            ':url' => Url::fromRoute('audit.settings')->toString(),
            '@default' => self::DEFAULT_TIMEOUT,
          ]),
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    // Exclude informational form items that should not be persisted to config.
    if (in_array($key, ['paths_info', 'timeout_info'], TRUE)) {
      return NULL;
    }

    return $value;
  }

  /**
   * Builds empty results when no paths are configured.
   *
   * @return array<string, mixed>
   *   Full results structure with score 100 and empty sections.
   */
  protected function buildEmptyResults(): array {
    $factors = [
      'duplication_ratio' => [
        'score' => 100,
        'weight' => self::SCORE_WEIGHTS['duplication_ratio'],
        'label' => (string) $this->t('Duplication Ratio'),
        'description' => (string) $this->t('No custom modules or themes found to analyze.'),
      ],
    ];

    return [
      '_files' => [
        'clones' => $this->createResult([], 0, 0, 0),
        'language_breakdown' => $this->createResult([], 0, 0, 0),
        'overview' => $this->createResult([], 0, 0, 0),
      ],
      'score' => ['factors' => $factors],
      'duplicates' => [],
      'statistics' => [],
      'paths_analyzed' => [],
      'jscpd_version' => '',
    ];
  }

  /**
   * Builds error results when jscpd fails to execute.
   *
   * Returns a valid result structure so the detail page renders without
   * crashing, with a single warning issue explaining the error.
   *
   * @param string $error_message
   *   The error message to display.
   *
   * @return array<string, mixed>
   *   Full results structure with an error notice.
   */
  protected function buildErrorResults(string $error_message): array {
    $error_item = $this->createResultItem(
      'warning',
      'JSCPD_ERROR',
      $error_message,
      []
    );

    $factors = [
      'duplication_ratio' => [
        'score' => 0,
        'weight' => self::SCORE_WEIGHTS['duplication_ratio'],
        'label' => (string) $this->t('Duplication Ratio'),
        'description' => $this->plainText($this->t('Analysis failed: @error', ['@error' => $error_message])),
      ],
    ];

    return [
      '_files' => [
        'clones' => $this->createResult([$error_item], 0, 1, 0),
        'language_breakdown' => $this->createResult([], 0, 0, 0),
        'overview' => $this->createResult([], 0, 0, 0),
      ],
      'score' => ['factors' => $factors],
      'duplicates' => [],
      'statistics' => [],
      'paths_analyzed' => [],
      'jscpd_version' => '',
      'error' => $error_message,
    ];
  }

  /**
   * Finds the jscpd binary.
   *
   * Extends the vendor/bin check from the parent pattern by also checking
   * the system PATH via ExecutableFinder. This is necessary because jscpd
   * is an npm package installed globally, not via Composer.
   *
   * Detection order:
   * 1. vendor/bin/jscpd (unlikely but consistent with other analyzers).
   * 2. System PATH (typical for npm global installs).
   *
   * @return string|null
   *   Path to the jscpd binary, or NULL if not found.
   */
  protected function findJscpdBinary(): ?string {
    // Check vendor/bin locations first (consistency with base pattern).
    $vendor_paths = [
      DRUPAL_ROOT . '/../vendor/bin/jscpd',
      DRUPAL_ROOT . '/vendor/bin/jscpd',
      dirname(DRUPAL_ROOT) . '/vendor/bin/jscpd',
    ];

    foreach ($vendor_paths as $path) {
      if (file_exists($path) && is_executable($path)) {
        return $path;
      }
      // Also check without executable permission (Windows compatibility).
      if (file_exists($path)) {
        return $path;
      }
    }

    // Check system PATH via ExecutableFinder (npm global install location).
    $finder = new ExecutableFinder();
    $found = $finder->find('jscpd');
    if ($found !== NULL) {
      return $found;
    }

    return NULL;
  }

  /**
   * Makes a file path relative to DRUPAL_ROOT for display.
   *
   * @param string $path
   *   The absolute file path.
   *
   * @return string
   *   The relative path, or the original path if it is not under DRUPAL_ROOT.
   */
  protected function makeRelativePath(string $path): string {
    $root = DRUPAL_ROOT . '/';
    if (str_starts_with($path, $root)) {
      return substr($path, strlen($root));
    }
    $project_root = dirname(DRUPAL_ROOT) . '/';
    if (str_starts_with($path, $project_root)) {
      return substr($path, strlen($project_root));
    }
    return $path;
  }

}
