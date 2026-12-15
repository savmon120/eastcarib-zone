<?php

declare(strict_types=1);

namespace Drupal\audit_complexity\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\StaticAnalysis\ScanDirectoriesTrait;
use Drupal\Component\Utility\Html;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes code complexity metrics for custom modules and themes.
 *
 * This analyzer uses phploc to measure:
 * - Lines of Code (LOC): Production vs test code volume
 * - Cyclomatic Complexity (CCN): Code branching and decision paths
 * - Maintainability metrics: Classes, methods, functions structure.
 *
 * Additionally performs custom analysis for Drupal-specific anti-patterns:
 * - Service locators (\Drupal::service() calls)
 * - Deep arrays (3+ levels of nesting)
 * - Hardcoded entity IDs
 * - Direct database queries without DI
 *
 * @see https://dri.es/measuring-drupal-core-code-complexity
 * @see https://dbuytaert.github.io/drupal-core-metrics/
 */
#[AuditAnalyzer(
  id: 'complexity',
  label: new TranslatableMarkup('Code Complexity'),
  description: new TranslatableMarkup('Analyzes code complexity metrics (LOC, cyclomatic complexity, maintainability) and Drupal anti-patterns for custom modules and themes.'),
  menu_title: new TranslatableMarkup('Code Complexity'),
  output_directory: 'complexity',
  weight: 2,
)]
class ComplexityAnalyzer extends AuditAnalyzerBase {

  use ScanDirectoriesTrait;

  /**
   * Score weights for different factors.
   *
   * Weights reflect relative importance for code maintainability:
   * - Cyclomatic complexity: High CCN = hard to test/maintain
   * - Anti-patterns: Drupal-specific technical debt
   * - Code structure: Balance between classes/functions.
   */
  protected const SCORE_WEIGHTS = [
    'cyclomatic_complexity' => 30,
    'maintainability_index' => 20,
    'anti_patterns' => 30,
    'code_structure' => 20,
  ];

  /**
   * Default thresholds for complexity metrics.
   */
  protected const DEFAULT_CCN_WARNING = 10;
  protected const DEFAULT_CCN_ERROR = 20;
  protected const DEFAULT_MI_WARNING = 40;
  protected const DEFAULT_MI_ERROR = 20;
  protected const DEFAULT_DEEP_ARRAY_THRESHOLD = 5;
  protected const DEFAULT_TIMEOUT = 120;
  protected const DEFAULT_MAX_HOTSPOTS = 20;

  /**
   * Token ids left out of the Halstead counts.
   */
  private const HALSTEAD_SKIP_TOKENS = [
    T_WHITESPACE => TRUE,
    T_COMMENT => TRUE,
    T_DOC_COMMENT => TRUE,
    T_OPEN_TAG => TRUE,
    T_OPEN_TAG_WITH_ECHO => TRUE,
    T_CLOSE_TAG => TRUE,
    T_INLINE_HTML => TRUE,
  ];

  /**
   * Token ids counted as Halstead operands; every other token is an operator.
   */
  private const HALSTEAD_OPERAND_TOKENS = [
    T_VARIABLE => TRUE,
    T_STRING => TRUE,
    T_NAME_QUALIFIED => TRUE,
    T_NAME_FULLY_QUALIFIED => TRUE,
    T_NAME_RELATIVE => TRUE,
    T_CONSTANT_ENCAPSED_STRING => TRUE,
    T_ENCAPSED_AND_WHITESPACE => TRUE,
    T_LNUMBER => TRUE,
    T_DNUMBER => TRUE,
    T_NUM_STRING => TRUE,
    T_STRING_VARNAME => TRUE,
  ];

  /**
   * Required packages for complexity analysis.
   *
   * The original phploc/phploc by Sebastian Bergmann is abandoned and
   * incompatible with Symfony Console 6+/7+ (used by Drupal 10/11).
   * Use cmgmyr/phploc which is an actively maintained fork that supports
   * modern PHP and Symfony versions.
   *
   * @see https://github.com/cmgmyr/phploc
   * @see https://github.com/sebastianbergmann/phploc (abandoned)
   */
  protected const REQUIRED_PACKAGES = [
    'cmgmyr/phploc' => 'PHP Lines Of Code (maintained fork) - measures LOC, complexity, and structure metrics',
  ];

  /**
   * Known incompatible packages that cause fatal errors.
   *
   * The original phploc/phploc package is abandoned and its CLI Application
   * class does not implement the return type required by modern Symfony Console
   * (::doRun() must return int). This causes a PHP Fatal Error at runtime.
   */
  protected const INCOMPATIBLE_PACKAGES = [
    'phploc/phploc' => 'cmgmyr/phploc',
  ];

  /**
   * Drupal service locator patterns to detect.
   */
  protected const SERVICE_LOCATOR_PATTERNS = [
    '\\Drupal::service(' => 'Direct service container access',
    '\\Drupal::entityTypeManager(' => 'Direct entity type manager access',
    '\\Drupal::database(' => 'Direct database access',
    '\\Drupal::config(' => 'Direct config access',
    '\\Drupal::state(' => 'Direct state access',
    '\\Drupal::cache(' => 'Direct cache access',
    '\\Drupal::moduleHandler(' => 'Direct module handler access',
    '\\Drupal::currentUser(' => 'Direct current user access',
    '\\Drupal::languageManager(' => 'Direct language manager access',
    '\\Drupal::messenger(' => 'Direct messenger access',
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
   * Validates phploc binary availability and compatibility.
   *
   * This method performs three levels of checks:
   * 1. Binary existence: Is `phploc` available in vendor/bin/?
   * 2. Package compatibility: Is the installed package compatible with the
   *    current Symfony Console version? (The original phploc/phploc is
   *    abandoned and incompatible with Symfony Console 6+/7+.)
   * 3. Runtime verification: Does the binary actually execute without errors?
   *
   * Common failure scenarios and their solutions:
   * - phploc not installed → Install cmgmyr/phploc via Composer.
   * - phploc/phploc installed (abandoned) → Replace with cmgmyr/phploc.
   * - Symfony Console version mismatch → Replace with cmgmyr/phploc.
   */
  public function checkRequirements(): array {
    $warnings = [];

    // Step 1: Check if the incompatible phploc/phploc package is installed.
    // This is the most common cause of failures, so check it first to provide
    // a clear, actionable error message instead of a cryptic PHP Fatal Error.
    $incompatible_warning = $this->checkForIncompatiblePackage();
    if ($incompatible_warning) {
      $warnings[] = $incompatible_warning;
      return $warnings;
    }

    // Step 2: Check for phploc binary.
    $phploc_path = $this->findBinary('phploc');
    if (!$phploc_path) {
      $warnings[] = (string) $this->t(
        'phploc is not installed. Install the maintained fork: composer require --dev cmgmyr/phploc. Note: The original phploc/phploc package by Sebastian Bergmann is abandoned and incompatible with Drupal 10/11. See https://github.com/cmgmyr/phploc for details.'
      );
      return $warnings;
    }

    // Step 3: Verify phploc actually works at runtime.
    try {
      $process = new Process([$phploc_path, '--version']);
      $process->setTimeout(10);
      $process->run();

      if (!$process->isSuccessful()) {
        $error_output = $process->getErrorOutput();
        $warnings[] = $this->diagnosePhplocError($error_output);
      }
    }
    catch (\Exception $e) {
      $warnings[] = (string) $this->t(
        'Could not verify phploc installation: @error. Try reinstalling: composer remove --dev phploc/phploc cmgmyr/phploc && composer require --dev cmgmyr/phploc',
        ['@error' => $e->getMessage()]
      );
    }

    return $warnings;
  }

  /**
   * Checks if the incompatible phploc/phploc package is installed.
   *
   * The original phploc/phploc by Sebastian Bergmann is abandoned since 2023
   * and its CLI Application class does not declare the return type for
   * doRun(), which is required by Symfony Console 6+ (used in Drupal 10+).
   * This causes a PHP Fatal Error at runtime:
   *
   *   "Declaration of SebastianBergmann\PHPLOC\CLI\Application::doRun(...)
   *    must be compatible with Symfony\Component\Console\Application::doRun(
   *    ...): int"
   *
   * The maintained fork cmgmyr/phploc fixes this and supports PHP 8.x with
   * modern Symfony versions.
   *
   * @return string|null
   *   A warning message if an incompatible package is detected, or NULL.
   */
  protected function checkForIncompatiblePackage(): ?string {
    // Check if the abandoned phploc/phploc is installed by looking for its
    // unique namespace marker file.
    $incompatible_path = DRUPAL_ROOT . '/../vendor/phploc/phploc/src/CLI/Application.php';
    if (!file_exists($incompatible_path)) {
      $incompatible_path = dirname(DRUPAL_ROOT) . '/vendor/phploc/phploc/src/CLI/Application.php';
    }

    if (file_exists($incompatible_path)) {
      return (string) $this->t(
        'The installed phploc/phploc package is abandoned and incompatible with Drupal 10/11 (Symfony Console @symfony_version). It causes a PHP Fatal Error because its Application::doRun() method lacks the required ": int" return type. To fix this, replace it with the maintained fork: (1) composer remove --dev phploc/phploc (2) composer require --dev cmgmyr/phploc. See https://github.com/cmgmyr/phploc for more information.',
        ['@symfony_version' => $this->getSymfonyConsoleVersion()]
      );
    }

    return NULL;
  }

  /**
   * Diagnoses a phploc runtime error and provides an actionable message.
   *
   * Analyzes the stderr output from phploc to identify common failure patterns
   * and returns a user-friendly message with resolution steps, instead of
   * showing raw PHP stack traces.
   *
   * @param string $error_output
   *   The stderr output from the failed phploc process.
   *
   * @return string
   *   A diagnostic message with resolution steps.
   */
  protected function diagnosePhplocError(string $error_output): string {
    // Pattern 1: Symfony Console incompatibility (most common).
    // This happens when phploc/phploc is installed alongside Symfony 6+/7+.
    if (str_contains($error_output, 'must be compatible with') && str_contains($error_output, 'doRun')) {
      return (string) $this->t(
        'phploc failed due to Symfony Console incompatibility. The installed phploc version does not support Symfony Console @symfony_version used by Drupal. To fix: (1) composer remove --dev phploc/phploc (2) composer require --dev cmgmyr/phploc. The cmgmyr/phploc fork is actively maintained and compatible with modern Symfony and PHP versions.',
        ['@symfony_version' => $this->getSymfonyConsoleVersion()]
      );
    }

    // Pattern 2: PHP version incompatibility.
    if (str_contains($error_output, 'your php version') || str_contains($error_output, 'PHP version')) {
      return (string) $this->t(
        'phploc is not compatible with the current PHP version (@php_version). Install the maintained fork which supports PHP 8.x: composer require --dev cmgmyr/phploc',
        ['@php_version' => PHP_VERSION]
      );
    }

    // Pattern 3: Missing dependencies.
    if (str_contains($error_output, 'Class') && str_contains($error_output, 'not found')) {
      return (string) $this->t(
        'phploc has missing dependencies. Try reinstalling: composer remove --dev phploc/phploc cmgmyr/phploc && composer require --dev cmgmyr/phploc'
      );
    }

    // Fallback: unknown error, but still provide guidance.
    // Truncate the error to avoid displaying excessively long stack traces.
    $truncated_error = mb_substr($error_output, 0, 500);
    if (mb_strlen($error_output) > 500) {
      $truncated_error .= '...';
    }
    return (string) $this->t(
      'phploc is installed but not working properly. Error: @error. Recommended fix: (1) composer remove --dev phploc/phploc cmgmyr/phploc (2) composer require --dev cmgmyr/phploc',
      ['@error' => $truncated_error]
    );
  }

  /**
   * Gets the installed Symfony Console major version for diagnostic messages.
   *
   * Used in error messages to help users understand why their phploc version
   * is incompatible (e.g., "Symfony Console 7.x requires doRun(): int").
   *
   * @return string
   *   The Symfony major version string (e.g., "7.x"), or "6+/7+".
   */
  protected function getSymfonyConsoleVersion(): string {
    try {
      if (class_exists('\Symfony\Component\HttpKernel\Kernel')) {
        $major = Kernel::MAJOR_VERSION;
        return $major . '.x';
      }
    }
    catch (\Exception $e) {
      // Fall through to return default.
    }
    return '6+/7+';
  }

  /**
   * Gets detailed installation instructions for phploc.
   *
   * Provides step-by-step commands to install and verify phploc, including
   * guidance on replacing the abandoned phploc/phploc package if present.
   *
   * @return array<string, mixed>
   *   Associative array with keys:
   *   - title: (string) Section heading.
   *   - steps: (array) Ordered list of installation steps, each with:
   *     - command: (string) Shell command to run.
   *     - description: (string) What the command does.
   *   - notes: (array) Additional guidance strings.
   *   - documentation: (string) URL to the package documentation.
   */
  protected function getInstallationInstructions(): array {
    $steps = [];

    // If the incompatible package is installed, add removal step first.
    $incompatible_path = DRUPAL_ROOT . '/../vendor/phploc/phploc';
    if (!is_dir($incompatible_path)) {
      $incompatible_path = dirname(DRUPAL_ROOT) . '/vendor/phploc/phploc';
    }
    if (is_dir($incompatible_path)) {
      $steps[] = [
        'command' => 'composer remove --dev phploc/phploc',
        'description' => (string) $this->t('Remove the abandoned phploc/phploc package. This package is incompatible with Symfony Console 6+/7+ used by Drupal 10/11 and causes a PHP Fatal Error.'),
      ];
    }

    $steps[] = [
      'command' => 'composer require --dev cmgmyr/phploc',
      'description' => (string) $this->t('Install the maintained phploc fork by Chris Gmyr. This is a drop-in replacement that supports PHP 8.x and Symfony Console 6+/7+.'),
    ];

    $steps[] = [
      'command' => './vendor/bin/phploc --version',
      'description' => (string) $this->t('Verify installation. You should see: "phploc X.Y.Z by Chris Gmyr."'),
    ];

    return [
      'title' => (string) $this->t('How to install phploc for code complexity analysis'),
      'steps' => $steps,
      'notes' => [
        (string) $this->t('phploc is a lightweight tool that quickly measures the size and structure of PHP projects, including lines of code, cyclomatic complexity, and class/method statistics.'),
        (string) $this->t('IMPORTANT: Do NOT install phploc/phploc (the original by Sebastian Bergmann). It is abandoned since 2023 and incompatible with Drupal 10/11. Use cmgmyr/phploc instead.'),
        (string) $this->t('Cyclomatic complexity and the Maintainability Index are computed natively (no external tool required); phploc only adds aggregate size/structure metrics.'),
        (string) $this->t('The analysis focuses on custom modules and themes in modules/custom/ and themes/custom/ directories.'),
      ],
      'documentation' => 'https://github.com/cmgmyr/phploc',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $config = $this->configFactory->get('audit_complexity.settings');
    $audit_config = $this->configFactory->get('audit.settings');

    $timeout = (int) ($audit_config->get('execution_timeout') ?? 60);

    // Get paths from global audit configuration.
    $paths = $this->getScanDirectories($audit_config);
    $exclude_patterns = $this->getExcludePatterns();

    if (empty($paths)) {
      return $this->buildEmptyResults();
    }

    // Run phploc analysis.
    $phploc_results = $this->runPhploc($paths, $exclude_patterns, $timeout);

    // Run single-pass analysis: reads each file once and performs all
    // detections (anti-patterns, complexity hotspots, API usage) in one pass.
    $single_pass = $this->runSinglePassAnalysis($paths, $exclude_patterns, $config);

    $antipattern_results = $single_pass['antipatterns'];
    $hotspots = $single_pass['hotspots'];
    $mi_hotspots = $single_pass['mi_hotspots'];
    $api_usage = $single_pass['api_usage'];

    // Calculate scores.
    $scores = $this->calculateScores($phploc_results, $antipattern_results, $hotspots, $mi_hotspots, $config);

    return [
      '_files' => $this->buildAnalyzeFileSections($hotspots, $antipattern_results, $mi_hotspots),
      'score' => $scores,
      'phploc' => $phploc_results,
      'antipatterns' => $antipattern_results,
      'hotspots' => $hotspots,
      'mi_hotspots' => $mi_hotspots,
      'api_usage' => $api_usage,
      'paths_analyzed' => $paths,
      'exclude_patterns' => $exclude_patterns,
    ];
  }

  /**
   * Builds the _files section for analyze() results.
   *
   * @param array<string, mixed> $hotspots
   *   Hotspot analysis results.
   * @param array<string, mixed> $antipattern_results
   *   Anti-pattern analysis results.
   * @param array<string, mixed> $mi_hotspots
   *   Maintainability index hotspot results.
   *
   * @return array<string, mixed>
   *   The _files section array.
   */
  private function buildAnalyzeFileSections(array $hotspots, array $antipattern_results, array $mi_hotspots): array {
    return [
      'overview' => $this->createResult([], 0, 0, 0),
      'complexity_hotspots' => $this->createResultFromSection($hotspots),
      'maintainability_index' => $this->createResultFromSection($mi_hotspots),
      'anti_patterns' => $this->createResultFromSection($antipattern_results),
      'code_metrics' => $this->createResult([], 0, 0, 0),
      'api_usage' => $this->createResult([], 0, 0, 0),
    ];
  }

  /**
   * Runs all custom analyses in a single pass over the file system.
   *
   * Instead of three separate passes (analyzeAntiPatterns,
   * analyzeComplexityHotspots, analyzeApiUsage) each calling findPhpFiles()
   * and file_get_contents() independently, this method reads each file once
   * and runs all detections on the same content. Pre-computes lines array
   * and string ranges per file to avoid redundant work in sub-methods.
   *
   * @param list<string> $paths
   *   Paths to analyze.
   * @param list<string> $exclude_patterns
   *   Patterns to exclude from analysis.
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   Configuration object.
   *
   * @return array<string, mixed>
   *   Array with 'antipatterns', 'hotspots', and 'api_usage' keys.
   */
  protected function runSinglePassAnalysis(array $paths, array $exclude_patterns, $config): array {
    $detection_config = $this->loadDetectionConfig($config);
    $thresholds = [
      'ccn_warning' => (int) ($config->get('ccn_warning_threshold') ?? self::DEFAULT_CCN_WARNING),
      'ccn_error' => (int) ($config->get('ccn_error_threshold') ?? self::DEFAULT_CCN_ERROR),
      'mi_warning' => (int) ($config->get('mi_warning_threshold') ?? self::DEFAULT_MI_WARNING),
      'mi_error' => (int) ($config->get('mi_error_threshold') ?? self::DEFAULT_MI_ERROR),
    ];
    $max_hotspots = (int) ($config->get('max_hotspots_display') ?? self::DEFAULT_MAX_HOTSPOTS);
    $drupal_functions = $this->getDrupalFunctionsMap();

    $found = [
      'antipatterns' => [],
      'hotspots' => [],
      'mi_hotspots' => [],
      'hooks' => [],
      'preprocess' => [],
      'event_subscribers' => [],
      'global_functions' => [],
    ];
    foreach ($paths as $base_path) {
      foreach ($this->findPhpFiles($base_path, $exclude_patterns) as $file) {
        $this->scanFile($file, $detection_config, $thresholds, $drupal_functions, $found);
      }
    }

    // Build anti-pattern results. Acknowledged findings are listed but not
    // counted.
    $counts = $this->countFindings($found['antipatterns']);
    $antipattern_results = [
      'results' => $found['antipatterns'],
      'errors' => $counts['errors'],
      'warnings' => $counts['warnings'],
      'notices' => $counts['notices'],
      'total' => array_sum($counts),
    ];

    // Build hotspot results (sort + limit).
    $hotspots = $this->buildHotspotSection($this->limitHotspotItems($found['hotspots'], $max_hotspots, 'ccn', TRUE));

    // Build maintainability hotspot results (lowest MI first).
    $mi_hotspots = $this->buildHotspotSection($this->limitHotspotItems($found['mi_hotspots'], $max_hotspots, 'mi', FALSE));

    return [
      'antipatterns' => $antipattern_results,
      'hotspots' => $hotspots,
      'mi_hotspots' => $mi_hotspots,
      'api_usage' => $this->buildApiUsageResult($found['hooks'], $found['preprocess'], $found['event_subscribers'], $found['global_functions']),
    ];
  }

  /**
   * Reads one file once and runs every detection on its content.
   *
   * @param string $file
   *   The absolute file path.
   * @param array<string, mixed> $detection_config
   *   Detection configuration.
   * @param array<string, int> $thresholds
   *   The ccn_warning, ccn_error, mi_warning and mi_error thresholds.
   * @param array<string, mixed> $drupal_functions
   *   Map of Drupal global functions.
   * @param array<string, array<mixed>> $found
   *   Accumulator, modified by reference, with the keys antipatterns,
   *   hotspots, mi_hotspots, hooks, preprocess, event_subscribers and
   *   global_functions.
   */
  private function scanFile(string $file, array $detection_config, array $thresholds, array $drupal_functions, array &$found): void {
    $content = is_file($file) && is_readable($file) ? file_get_contents($file) : FALSE;
    if ($content === FALSE) {
      return;
    }

    $relative_path = str_replace(DRUPAL_ROOT . '/', '', $file);
    $extension = pathinfo($file, PATHINFO_EXTENSION);

    // Pre-compute string/comment byte ranges once per file (Optimization #5).
    $string_ranges = $this->precomputeStringRanges($content);

    $file_context = [
      'content' => $content,
      'file' => $file,
      'relative_path' => $relative_path,
      // Pre-compute lines array once per file (Optimization #6).
      'lines' => explode("\n", $content),
      'string_ranges' => $string_ranges,
    ];

    array_push($found['antipatterns'], ...$this->detectFileAntiPatterns($file_context, $detection_config));

    [$file_hotspots, $file_mi_hotspots] = $this->collectFileHotspots($content, $relative_path, $file, $thresholds['ccn_warning'], $thresholds['mi_warning']);
    array_push($found['hotspots'], ...$this->applyFileOverrides($this->buildHotspotItems($file_hotspots, $thresholds['ccn_error']), $content));
    array_push($found['mi_hotspots'], ...$this->applyFileOverrides($this->buildMiHotspotItems($file_mi_hotspots, $thresholds['mi_error']), $content));

    if (in_array($extension, ['module', 'install', 'theme'], TRUE)) {
      $this->detectHooks($content, $relative_path, $found['hooks'], $found['preprocess']);
    }
    if ($extension === 'php') {
      $this->detectEventSubscribers($content, $relative_path, $found['event_subscribers']);
    }
    $this->detectGlobalFunctions($content, $relative_path, $drupal_functions, $found['global_functions'], $string_ranges);
  }

  /**
   * Runs the anti-pattern detectors on one file.
   *
   * The detectors also update counters; they are recounted by the caller,
   * once overrides and audit-ignore markers have changed the severities.
   *
   * @param array<string, mixed> $file_context
   *   File context with 'content', 'file', 'relative_path', 'lines' and
   *   'string_ranges' keys.
   * @param array<string, mixed> $detection_config
   *   Detection configuration.
   *
   * @return array<int, array<string, mixed>>
   *   The findings of the file after overrides and audit-ignore markers.
   */
  private function detectFileAntiPatterns(array $file_context, array $detection_config): array {
    $file_results = [];
    $file_warnings = 0;
    $file_notices = 0;
    $this->detectServiceLocators($file_context, $detection_config, $file_results, $file_warnings);
    $this->detectDirectQueries($file_context, $detection_config, $file_results, $file_warnings);
    $this->detectHardcodedIds($file_context, $detection_config, $file_results, $file_notices);
    $this->detectDeepArrays($file_context, $detection_config, $file_results, $file_notices);
    $this->detectAdditionalAntiPatterns($file_context, $detection_config, $file_results, $file_notices);

    return $this->applyFileOverrides($file_results, $file_context['content']);
  }

  /**
   * Splits the functions of one file into complexity and MI hotspots.
   *
   * @param string $content
   *   The raw file content.
   * @param string $relative_path
   *   The file path relative to the Drupal root.
   * @param string $file
   *   The absolute file path.
   * @param int $ccn_warning
   *   The CCN warning threshold.
   * @param int $mi_warning
   *   The MI warning threshold.
   *
   * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
   *   The functions at or above the CCN threshold, and the functions below
   *   the MI threshold.
   */
  private function collectFileHotspots(string $content, string $relative_path, string $file, int $ccn_warning, int $mi_warning): array {
    $file_hotspots = [];
    $file_mi_hotspots = [];
    foreach ($this->extractFunctionsWithComplexity($content, $relative_path, $file) as $func) {
      if ($func['ccn'] >= $ccn_warning) {
        $file_hotspots[] = $func;
      }
      if ($func['mi'] < $mi_warning) {
        $file_mi_hotspots[] = $func;
      }
    }

    return [$file_hotspots, $file_mi_hotspots];
  }

  /**
   * Builds the API usage result, most used entries first.
   *
   * @param array<string, array<string, mixed>> $hooks
   *   Detected hook implementations.
   * @param array<string, array<string, mixed>> $preprocess
   *   Detected preprocess functions.
   * @param array<mixed> $event_subscribers
   *   Detected event subscribers.
   * @param array<string, array<string, mixed>> $global_functions
   *   Detected global function calls.
   *
   * @return array<string, mixed>
   *   The API usage data with a summary.
   */
  private function buildApiUsageResult(array $hooks, array $preprocess, array $event_subscribers, array $global_functions): array {
    uasort($hooks, fn($a, $b) => count($b['locations']) - count($a['locations']));
    uasort($preprocess, fn($a, $b) => count($b['locations']) - count($a['locations']));
    uasort($global_functions, fn($a, $b) => count($b['locations']) - count($a['locations']));

    return [
      'hooks' => $hooks,
      'preprocess' => $preprocess,
      'event_subscribers' => $event_subscribers,
      'global_functions' => $global_functions,
      'summary' => [
        'total_hooks' => count($hooks),
        'total_preprocess' => count($preprocess),
        'total_event_subscribers' => count($event_subscribers),
        'total_global_functions' => count($global_functions),
      ],
    ];
  }

  /**
   * Applies rule overrides and audit-ignore markers to one file's findings.
   *
   * Complexity items store details.file relative to the Drupal root, while
   * rule override path patterns are relative to the project root: the path
   * is swapped while the overrides are applied and restored afterwards, so
   * the reported paths do not change.
   *
   * @param array<int, array<string, mixed>> $items
   *   Result items found in one file.
   * @param string $content
   *   The raw file content, where the markers are read from.
   *
   * @return array<int, array<string, mixed>>
   *   The items without the disabled ones, with overridden severities, and
   *   acknowledged when a marker covers them.
   */
  private function applyFileOverrides(array $items, string $content): array {
    if ($items === []) {
      return [];
    }
    $project_root = dirname(DRUPAL_ROOT) . '/';
    foreach ($items as $index => $item) {
      $absolute = $item['details']['absolute_file'] ?? NULL;
      if (is_string($absolute) && str_starts_with($absolute, $project_root)) {
        $items[$index]['details']['file'] = substr($absolute, strlen($project_root));
      }
    }

    $kept = $this->applyFindingOverrides($items, $content);

    $docroot = DRUPAL_ROOT . '/';
    foreach ($kept as $index => $item) {
      $absolute = $item['details']['absolute_file'] ?? NULL;
      if (is_string($absolute)) {
        $kept[$index]['details']['file'] = str_starts_with($absolute, $docroot) ? substr($absolute, strlen($docroot)) : $absolute;
      }
    }
    return $kept;
  }

  /**
   * Counts findings by severity; acknowledged and informational are skipped.
   *
   * @param array<int, array<string, mixed>> $items
   *   Result items.
   *
   * @return array{errors: int, warnings: int, notices: int}
   *   The number of findings per severity.
   */
  private function countFindings(array $items): array {
    $counts = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    foreach ($items as $item) {
      match ($item['severity'] ?? '') {
        'error' => $counts['errors']++,
        'warning' => $counts['warnings']++,
        'notice' => $counts['notices']++,
        default => NULL,
      };
    }
    return $counts;
  }

  /**
   * Sorts hotspot items by a metric and keeps the first ones.
   *
   * Acknowledged items go last, so they do not take the place of findings
   * that still count.
   *
   * @param array<int, array<string, mixed>> $items
   *   Hotspot result items.
   * @param int $limit
   *   The maximum number of items.
   * @param string $metric
   *   The details key to sort by ('ccn' or 'mi').
   * @param bool $descending
   *   TRUE to list the highest values first.
   *
   * @return array<int, array<string, mixed>>
   *   The sorted and limited items.
   */
  private function limitHotspotItems(array $items, int $limit, string $metric, bool $descending): array {
    usort($items, function (array $a, array $b) use ($metric, $descending): int {
      $acknowledged = (int) !empty($a['details']['acknowledged']) <=> (int) !empty($b['details']['acknowledged']);
      if ($acknowledged !== 0) {
        return $acknowledged;
      }
      return $descending
        ? $b['details'][$metric] <=> $a['details'][$metric]
        : $a['details'][$metric] <=> $b['details'][$metric];
    });
    return array_slice($items, 0, $limit);
  }

  /**
   * Builds a hotspot section from result items.
   *
   * @param array<int, array<string, mixed>> $items
   *   Hotspot result items.
   *
   * @return array<string, mixed>
   *   Section data with results and severity counts. Acknowledged items are
   *   not counted.
   */
  private function buildHotspotSection(array $items): array {
    $counts = $this->countFindings($items);
    return [
      'results' => $items,
      'errors' => $counts['errors'],
      'warnings' => $counts['warnings'],
      'notices' => $counts['notices'],
      'total_hotspots' => array_sum($counts),
    ];
  }

  /**
   * Returns the map of Drupal global functions to detect.
   *
   * @return array<string, string>
   *   Map of function_name => description.
   */
  protected function getDrupalFunctionsMap(): array {
    return [
      't' => (string) $this->t('Translation function'),
      'drupal_flush_all_caches' => (string) $this->t('Cache flush'),
      'drupal_set_message' => (string) $this->t('Deprecated message function'),
      'watchdog' => (string) $this->t('Deprecated logging'),
      'format_date' => (string) $this->t('Deprecated date formatting'),
      'check_plain' => (string) $this->t('Deprecated sanitization'),
      'drupal_render' => (string) $this->t('Render function'),
      'drupal_get_path' => (string) $this->t('Deprecated path function'),
      'drupal_static' => (string) $this->t('Static variable storage'),
      'drupal_static_reset' => (string) $this->t('Static reset'),
      'module_load_include' => (string) $this->t('Module include'),
      'db_query' => (string) $this->t('Deprecated direct database query'),
      'db_select' => (string) $this->t('Deprecated database select'),
      'db_insert' => (string) $this->t('Deprecated database insert'),
      'db_update' => (string) $this->t('Deprecated database update'),
      'db_delete' => (string) $this->t('Deprecated database delete'),
      'entity_load' => (string) $this->t('Deprecated entity load'),
      'node_load' => (string) $this->t('Deprecated node load'),
      'user_load' => (string) $this->t('Deprecated user load'),
      'taxonomy_term_load' => (string) $this->t('Deprecated term load'),
      'file_save_data' => (string) $this->t('File save'),
      'file_prepare_directory' => (string) $this->t('Deprecated directory preparation'),
      'variable_get' => (string) $this->t('Deprecated D7 variable'),
      'variable_set' => (string) $this->t('Deprecated D7 variable'),
      'cache_get' => (string) $this->t('Deprecated cache get'),
      'cache_set' => (string) $this->t('Deprecated cache set'),
      'cache_clear_all' => (string) $this->t('Deprecated cache clear'),
    ];
  }

  /**
   * Pre-computes string and comment byte ranges using token_get_all().
   *
   * Uses PHP's tokenizer to build an array of [start, end] byte ranges
   * for all strings and comments in the file. This allows O(log n)
   * lookup via binary search instead of O(n) character-by-character scan.
   *
   * @param string $content
   *   The PHP file content.
   *
   * @return array<int, array{0: int, 1: int}>
   *   Array of [start_offset, end_offset] ranges, sorted by start_offset.
   */
  protected function precomputeStringRanges(string $content): array {
    $ranges = [];

    try {
      $tokens = token_get_all($content);
    }
    catch (\Exception $e) {
      return $ranges;
    }

    $string_comment_tokens = [
      T_CONSTANT_ENCAPSED_STRING => TRUE,
      T_ENCAPSED_AND_WHITESPACE => TRUE,
      T_COMMENT => TRUE,
      T_DOC_COMMENT => TRUE,
    ];

    // Track current byte offset to map tokens to positions.
    $offset = 0;

    foreach ($tokens as $token) {
      if (is_array($token)) {
        $token_text = $token[1];
        $token_len = strlen($token_text);

        if (isset($string_comment_tokens[$token[0]])) {
          $ranges[] = [$offset, $offset + $token_len - 1];
        }

        $offset += $token_len;
      }
      else {
        // Single-character tokens like ;, {, }, etc.
        $offset += strlen($token);
      }
    }

    return $ranges;
  }

  /**
   * Checks if a position is inside a string/comment using precomputed ranges.
   *
   * Uses binary search for O(log n) lookup instead of O(n)
   * character-by-character scan.
   *
   * @param array<int, array{0: int, 1: int}> $ranges
   *   Precomputed string/comment ranges from precomputeStringRanges().
   * @param int $position
   *   The byte position to check.
   *
   * @return bool
   *   TRUE if the position is inside a string or comment.
   */
  protected function isInsideStringOptimized(array $ranges, int $position): bool {
    $low = 0;
    $high = count($ranges) - 1;

    while ($low <= $high) {
      $mid = intdiv($low + $high, 2);
      [$start, $end] = $ranges[$mid];

      if ($position < $start) {
        $high = $mid - 1;
      }
      elseif ($position > $end) {
        $low = $mid + 1;
      }
      else {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Creates a result array from a section data array.
   *
   * Extracts results, errors, warnings, and notices with defaults.
   *
   * @param array<string, mixed> $section
   *   Section data with optional results, errors, warnings, notices keys.
   *
   * @return array<string, mixed>
   *   The result array from createResult().
   */
  private function createResultFromSection(array $section): array {
    return $this->createResult(
      $section['results'] ?? [],
      $section['errors'] ?? 0,
      $section['warnings'] ?? 0,
      $section['notices'] ?? 0
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'complexity_hotspots' => [
        'label' => $this->t('Complexity Hotspots'),
        'description' => $this->t('Functions and methods with high cyclomatic complexity that are difficult to test and maintain.'),
        'file_types' => ['php'],
        'affects_score' => TRUE,
        'file_key' => 'complexity_hotspots',
        'score_factor_key' => 'cyclomatic_complexity',
        'weight' => self::SCORE_WEIGHTS['cyclomatic_complexity'],
      ],
      'maintainability_index' => [
        'label' => $this->t('Maintainability Index'),
        'description' => $this->t('Functions with a low maintainability index (computed natively from per-function Halstead volume, lines of code and cyclomatic complexity, no external tool required).'),
        'file_types' => ['php'],
        'affects_score' => TRUE,
        'file_key' => 'maintainability_index',
        'score_factor_key' => 'maintainability_index',
        'weight' => self::SCORE_WEIGHTS['maintainability_index'],
      ],
      'anti_patterns' => [
        'label' => $this->t('Drupal Anti-Patterns'),
        'description' => $this->t('Code patterns that violate Drupal best practices: service locators, deep arrays, hardcoded IDs, direct queries.'),
        'file_types' => ['php', 'module'],
        'affects_score' => TRUE,
        'file_key' => 'anti_patterns',
        'score_factor_key' => 'anti_patterns',
        'weight' => self::SCORE_WEIGHTS['anti_patterns'],
      ],
      'overview' => [
        'label' => $this->t('Metrics Overview'),
        'description' => $this->t('Summary of code complexity metrics from phploc analysis.'),
        'file_types' => [],
        'affects_score' => FALSE,
        'file_key' => 'overview',
      ],
      'code_metrics' => [
        'label' => $this->t('Detailed Code Metrics'),
        'description' => $this->t('Detailed breakdown of lines of code, classes, methods, and functions.'),
        'file_types' => ['php'],
        'affects_score' => FALSE,
        'file_key' => 'code_metrics',
      ],
      'api_usage' => [
        'label' => $this->t('Drupal API Usage'),
        'description' => $this->t('Analysis of Drupal Core APIs used in custom code: hooks, preprocess functions, event subscribers, and global functions.'),
        'file_types' => ['php', 'module', 'theme', 'install'],
        'affects_score' => FALSE,
        'file_key' => 'api_usage',
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    return match ($check_id) {
      'overview' => $this->buildOverviewContent($data),
      'complexity_hotspots' => $this->buildHotspotsContent($data),
      'maintainability_index' => $this->buildMaintainabilityContent($data),
      'anti_patterns' => $this->buildAntiPatternsContent($data),
      'code_metrics' => $this->buildCodeMetricsContent($data),
      'api_usage' => $this->buildApiUsageContent($data),
      default => [],
    };
  }

  /**
   * Builds content for the overview section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildOverviewContent(array $data): array {
    $phploc = $data['phploc'] ?? [];

    if (empty($phploc) || !empty($phploc['error'])) {
      $error_msg = $phploc['error'] ?? (string) $this->t('No analysis data available.');
      return [
        'message' => $this->ui->message($error_msg, 'warning'),
        'instructions' => $this->buildInstallationInstructions(),
      ];
    }

    $metrics = $phploc['metrics'] ?? [];
    $paths = $data['paths_analyzed'] ?? [];

    return [
      'paths' => $this->buildAnalyzedPathsBox($paths),
      'table' => $this->buildOverviewMetricsTable($metrics),
    ];
  }

  /**
   * Builds the analyzed paths info box.
   *
   * @param array<int, string> $paths
   *   The paths that were analyzed.
   *
   * @return array<string, mixed>
   *   Render array for the paths box.
   */
  private function buildAnalyzedPathsBox(array $paths): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-info-box']],
      'text' => [
        '#markup' => '<p><strong>' . $this->t('Analyzed paths:') . '</strong> ' .
        implode(', ', array_map(fn($p) => '<code>' . Html::escape(basename($p)) . '</code>', $paths)) . '</p>',
      ],
    ];
  }

  /**
   * Builds the overview metrics summary table.
   *
   * @param array<string, mixed> $metrics
   *   The phploc metrics data.
   *
   * @return array<string, mixed>
   *   Render array for the metrics table.
   */
  private function buildOverviewMetricsTable(array $metrics): array {
    $headers = [
      $this->ui->header((string) $this->t('Metric'), 'left', '40%'),
      $this->ui->header((string) $this->t('Value'), 'right'),
      $this->ui->header((string) $this->t('Assessment'), 'left'),
    ];

    $avg_ccn = $metrics['ccn_avg'] ?? $metrics['ccnByLloc'] ?? 0;
    $ccn_assessment = $this->assessCcn($avg_ccn);

    $rows = [
      $this->buildMetricRow((string) $this->t('Lines of Code'), 'LOC', $metrics['loc'] ?? 0, $this->assessLoc($metrics['loc'] ?? 0)),
      $this->buildMetricRow((string) $this->t('Logical Lines'), 'LLOC', $metrics['lloc'] ?? 0, (string) $this->t('Executable statements')),
      $this->ui->row([
        $this->ui->itemName((string) $this->t('Avg. Cyclomatic Complexity'), 'CCN'),
        $this->ui->cell(number_format($avg_ccn, 2)),
        $this->ui->cell($ccn_assessment['label']),
      ], $ccn_assessment['severity']),
      $this->buildMetricRow((string) $this->t('Classes'), 'classes', $metrics['classes'] ?? 0, (string) $this->t('Total class definitions')),
      $this->buildMetricRow((string) $this->t('Methods'), 'methods', $metrics['methods'] ?? 0, (string) $this->t('Class methods')),
      $this->buildMetricRow((string) $this->t('Functions'), 'functions', $metrics['functions'] ?? 0, (string) $this->t('Standalone functions')),
    ];

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds a single metric row for the overview table.
   *
   * @param string $label
   *   The translatable metric label.
   * @param string $machine_name
   *   The metric machine name.
   * @param int|float $value
   *   The metric value.
   * @param string $assessment
   *   The assessment text.
   *
   * @return array<string, mixed>
   *   The table row render array.
   */
  private function buildMetricRow(string $label, string $machine_name, int|float $value, string $assessment): array {
    return $this->ui->row([
      $this->ui->itemName($label, $machine_name),
      $this->ui->cell(number_format($value)),
      $this->ui->cell($assessment),
    ]);
  }

  /**
   * Builds content for complexity hotspots section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildHotspotsContent(array $data): array {
    $hotspots = $data['hotspots'] ?? [];
    $results = $hotspots['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No complexity hotspots detected. All functions are within acceptable complexity thresholds.'),
          'success'
        ),
      ];
    }

    return $this->ui->buildIssueListFromResults(
      $results,
      (string) $this->t('All functions are within acceptable complexity thresholds.'),
      function (array $item, $ui): array {
        return $this->buildHotspotIssueItem($item, $ui);
      }
    );
  }

  /**
   * Builds a single hotspot issue item for the faceted list.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The issue item array.
   */
  private function buildHotspotIssueItem(array $item, AuditComponentBuilder $ui): array {
    $details = $item['details'] ?? [];
    $severity = $item['severity'] ?? 'warning';
    $resolved = $this->resolveHotspotDefaults($item, $details);

    $snippet_details = [
      'file' => $details['absolute_file'] ?? ($details['file'] ?? ''),
      'line' => $resolved['line'],
    ];

    $issue = [
      'severity' => $severity,
      'code' => $resolved['code'],
      'label' => $resolved['label'],
      'file' => $resolved['file'],
      'line' => $resolved['line'],
      'description' => ['#markup' => '<p>' . $this->t('Cyclomatic complexity: <strong>@ccn</strong>', ['@ccn' => $resolved['ccn']]) . '</p>'],
      'code_snippet' => $ui->buildIssueCodeSnippet($snippet_details, $severity),
      'tags' => ['complexity', 'refactor'],
    ];

    $module_data = $this->buildModuleCustomData($resolved['file']);
    if ($module_data !== []) {
      $issue['custom_data'] = $module_data;
    }

    return $issue;
  }

  /**
   * Resolves default values for a hotspot issue item.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param array<string, mixed> $details
   *   The item details.
   *
   * @return array{code: string, label: string, file: string, line: int|null, ccn: int}
   *   Resolved values with defaults applied.
   */
  private function resolveHotspotDefaults(array $item, array $details): array {
    return [
      'code' => $item['code'] ?? 'HIGH_CCN',
      'label' => $details['function'] ?? ($item['message'] ?? ''),
      'file' => $details['file'] ?? '',
      'line' => $details['line'] ?? NULL,
      'ccn' => $details['ccn'] ?? 0,
    ];
  }

  /**
   * Builds content for anti-patterns section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildAntiPatternsContent(array $data): array {
    $antipatterns = $data['antipatterns'] ?? [];
    $results = $antipatterns['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No Drupal anti-patterns detected. Code follows best practices.'),
          'success'
        ),
      ];
    }

    return $this->ui->buildIssueListFromResults(
      $results,
      (string) $this->t('No anti-patterns detected.'),
      function (array $item, $ui): array {
        return $this->buildAntiPatternIssueItem($item, $ui);
      }
    );
  }

  /**
   * Builds a single anti-pattern issue item for the faceted list.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The issue item array.
   */
  private function buildAntiPatternIssueItem(array $item, AuditComponentBuilder $ui): array {
    $details = $item['details'] ?? [];
    $severity = $item['severity'] ?? 'warning';
    $resolved = $this->resolveAntiPatternDefaults($item, $details);
    $description = $this->buildAntiPatternDescription($details);

    $custom_data = ['type' => $resolved['type']];
    $module_data = $this->buildModuleCustomData($resolved['file']);
    $custom_data = array_merge($custom_data, $module_data);

    return [
      'severity' => $severity,
      'code' => $resolved['code'],
      'label' => $resolved['label'],
      'file' => $resolved['file'],
      'line' => $resolved['line'],
      'description' => $description !== '' ? ['#markup' => $description] : NULL,
      'code_snippet' => $ui->buildIssueCodeSnippet(['file' => $resolved['absolute_file'], 'line' => $resolved['line']], $severity),
      'tags' => $this->getAntiPatternTags($resolved['type']),
      'custom_data' => $custom_data,
    ];
  }

  /**
   * Resolves default values for an anti-pattern issue item.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param array<string, mixed> $details
   *   The item details.
   *
   * @return array{code: string, label: string, file: string, absolute_file: string, line: int|null, type: string}
   *   Resolved values with defaults applied.
   */
  private function resolveAntiPatternDefaults(array $item, array $details): array {
    return [
      'code' => $item['code'] ?? 'ANTI_PATTERN',
      'label' => $item['message'] ?? '',
      'file' => $details['file'] ?? '',
      'absolute_file' => $details['absolute_file'] ?? ($details['file'] ?? ''),
      'line' => $details['line'] ?? NULL,
      'type' => $details['type'] ?? 'unknown',
    ];
  }

  /**
   * Returns tags for an anti-pattern type.
   *
   * @param string $pattern_type
   *   The anti-pattern type identifier.
   *
   * @return array<string>
   *   Array of tags for the pattern type.
   */
  private function getAntiPatternTags(string $pattern_type): array {
    $type_tags = [
      'service_locator' => 'dependency-injection',
      'deep_array' => 'structure',
      'hardcoded_id' => 'configuration',
      'direct_query' => 'database',
      'magic_render_key' => 'render-array',
      'global_variable' => 'global-state',
      'error_suppression' => 'error-handling',
    ];

    $tags = ['anti-pattern'];
    if (isset($type_tags[$pattern_type])) {
      $tags[] = $type_tags[$pattern_type];
    }

    return $tags;
  }

  /**
   * Builds the description HTML for an anti-pattern issue.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   *
   * @return string
   *   HTML description string.
   */
  private function buildAntiPatternDescription(array $details): string {
    $description = '';
    if (!empty($details['pattern'])) {
      $description .= '<p>' . $this->t('Pattern: <code>@pattern</code>', ['@pattern' => $details['pattern']]) . '</p>';
    }
    if (!empty($details['suggestion'])) {
      $description .= '<p><strong>' . $this->t('Suggestion:') . '</strong> ' . Html::escape((string) $details['suggestion']) . '</p>';
    }
    return $description;
  }

  /**
   * Builds content for detailed code metrics section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildCodeMetricsContent(array $data): array {
    $phploc = $data['phploc'] ?? [];
    $metrics = $phploc['metrics'] ?? [];

    if (empty($metrics)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No detailed metrics available. Run the analysis first.'),
          'info'
        ),
      ];
    }

    return [
      'size' => $this->buildSizeMetricsSection($metrics),
      'structure' => $this->buildStructureMetricsSection($metrics),
      'complexity' => $this->buildComplexityMetricsSection($metrics),
    ];
  }

  /**
   * Builds the size metrics section.
   *
   * @param array<string, mixed> $metrics
   *   The phploc metrics data.
   *
   * @return array<string, mixed>
   *   Render array for the size metrics section.
   */
  private function buildSizeMetricsSection(array $metrics): array {
    $rows = $this->buildMetricRows([
      [(string) $this->t('Lines of Code (LOC)'), $metrics['loc'] ?? 0],
      [(string) $this->t('Comment Lines of Code (CLOC)'), $metrics['cloc'] ?? 0],
      [(string) $this->t('Non-Comment Lines of Code (NCLOC)'), $metrics['ncloc'] ?? 0],
      [(string) $this->t('Logical Lines of Code (LLOC)'), $metrics['lloc'] ?? 0],
    ]);

    return $this->ui->section(
      (string) $this->t('Size Metrics'),
      $this->ui->table($this->getMetricTableHeaders(), $rows),
      ['open' => FALSE, 'count' => 4]
    );
  }

  /**
   * Builds the structure metrics section.
   *
   * @param array<string, mixed> $metrics
   *   The phploc metrics data.
   *
   * @return array<string, mixed>
   *   Render array for the structure metrics section.
   */
  private function buildStructureMetricsSection(array $metrics): array {
    $rows = $this->buildMetricRows([
      [(string) $this->t('Files'), $metrics['files'] ?? 0],
      [(string) $this->t('Directories'), $metrics['directories'] ?? 0],
      [(string) $this->t('Namespaces'), $metrics['namespaces'] ?? 0],
      [(string) $this->t('Interfaces'), $metrics['interfaces'] ?? 0],
      [(string) $this->t('Traits'), $metrics['traits'] ?? 0],
      [(string) $this->t('Classes'), $metrics['classes'] ?? 0],
      [(string) $this->t('Abstract Classes'), $metrics['abstractClasses'] ?? 0],
      [(string) $this->t('Concrete Classes'), $metrics['concreteClasses'] ?? 0],
    ]);

    return $this->ui->section(
      (string) $this->t('Structure Metrics'),
      $this->ui->table($this->getMetricTableHeaders(), $rows),
      ['open' => FALSE, 'count' => 8]
    );
  }

  /**
   * Builds the complexity and methods metrics section.
   *
   * @param array<string, mixed> $metrics
   *   The phploc metrics data.
   *
   * @return array<string, mixed>
   *   Render array for the complexity metrics section.
   */
  private function buildComplexityMetricsSection(array $metrics): array {
    $rows = [
      $this->ui->row([
        (string) $this->t('Average Complexity per LLOC'),
        number_format($metrics['ccnByLloc'] ?? 0, 2),
      ]),
      $this->ui->row([
        (string) $this->t('Average Complexity per Class'),
        number_format($metrics['ccnByNom'] ?? 0, 2),
      ]),
    ];

    $rows = array_merge($rows, $this->buildMetricRows([
      [(string) $this->t('Methods'), $metrics['methods'] ?? 0],
      [(string) $this->t('Non-Static Methods'), $metrics['nonStaticMethods'] ?? 0],
      [(string) $this->t('Static Methods'), $metrics['staticMethods'] ?? 0],
      [(string) $this->t('Public Methods'), $metrics['publicMethods'] ?? 0],
      [(string) $this->t('Protected Methods'), $metrics['protectedMethods'] ?? 0],
      [(string) $this->t('Private Methods'), $metrics['privateMethods'] ?? 0],
    ]));

    return $this->ui->section(
      (string) $this->t('Complexity & Methods'),
      $this->ui->table($this->getMetricTableHeaders(), $rows),
      ['open' => FALSE, 'count' => 8]
    );
  }

  /**
   * Returns standard headers for metric tables.
   *
   * @return array<int, array<string, mixed>>
   *   Array of header render arrays.
   */
  private function getMetricTableHeaders(): array {
    return [
      $this->ui->header((string) $this->t('Metric')),
      $this->ui->header((string) $this->t('Value'), 'right'),
    ];
  }

  /**
   * Builds metric table rows from label-value pairs.
   *
   * Labels should already be translated before passing to this method.
   *
   * @param array<int, array{0: string, 1: int|float}> $metric_pairs
   *   Array of [label, value] pairs where labels are pre-translated.
   *
   * @return array<int, array<string, mixed>>
   *   Array of table row render arrays.
   */
  private function buildMetricRows(array $metric_pairs): array {
    $rows = [];
    foreach ($metric_pairs as [$label, $value]) {
      $rows[] = $this->ui->row([
        $label,
        number_format((int) $value),
      ]);
    }
    return $rows;
  }

  /**
   * Builds content for Drupal API Usage section.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildApiUsageContent(array $data): array {
    $api_usage = $data['api_usage'] ?? [];

    if (empty($api_usage)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No API usage data available. Run the analysis first.'),
          'info'
        ),
      ];
    }

    $content = [];
    $content['summary'] = $this->buildApiUsageSummaryBox($api_usage['summary'] ?? []);

    $sections = $this->buildApiUsageSections($api_usage);
    $content = array_merge($content, $sections);

    if (empty($sections)) {
      $content['empty'] = $this->ui->message(
        (string) $this->t('No Drupal API usage detected in the analyzed code.'),
        'info'
      );
    }

    return $content;
  }

  /**
   * Builds the API usage summary info box.
   *
   * @param array<string, int> $summary
   *   Summary counts data.
   *
   * @return array<string, mixed>
   *   Render array for the summary box.
   */
  private function buildApiUsageSummaryBox(array $summary): array {
    $summary_text = $this->t('Found @hooks hooks, @preprocess preprocess functions, @events event subscribers, and @funcs global function usages.', [
      '@hooks' => $summary['total_hooks'] ?? 0,
      '@preprocess' => $summary['total_preprocess'] ?? 0,
      '@events' => $summary['total_event_subscribers'] ?? 0,
      '@funcs' => $summary['total_global_functions'] ?? 0,
    ]);

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-info-box']],
      'text' => ['#markup' => '<p>' . $summary_text . '</p>'],
    ];
  }

  /**
   * Builds the individual API usage sections (hooks, preprocess, etc.).
   *
   * @param array<string, mixed> $api_usage
   *   The full API usage data.
   *
   * @return array<string, array<string, mixed>>
   *   Keyed render arrays for each non-empty section.
   */
  private function buildApiUsageSections(array $api_usage): array {
    $sections = [];

    $hooks = $api_usage['hooks'] ?? [];
    if (!empty($hooks)) {
      $sections['hooks'] = $this->buildApiUsageTable(
        (string) $this->t('Hooks Implemented (@count)', ['@count' => count($hooks)]),
        $hooks,
        'hook'
      );
    }

    $preprocess = $api_usage['preprocess'] ?? [];
    if (!empty($preprocess)) {
      $sections['preprocess'] = $this->buildApiUsageTable(
        (string) $this->t('Preprocess Functions (@count)', ['@count' => count($preprocess)]),
        $preprocess,
        'preprocess'
      );
    }

    $event_subscribers = $api_usage['event_subscribers'] ?? [];
    if (!empty($event_subscribers)) {
      $sections['events'] = $this->buildEventSubscribersTable($event_subscribers);
    }

    $global_functions = $api_usage['global_functions'] ?? [];
    if (!empty($global_functions)) {
      $sections['global_functions'] = $this->buildGlobalFunctionsTable($global_functions);
    }

    return $sections;
  }

  /**
   * Builds a table for hooks or preprocess functions.
   *
   * @param string $title
   *   Section title.
   * @param array<string, mixed> $items
   *   Items to display.
   * @param string $type
   *   Type of items ('hook' or 'preprocess').
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildApiUsageTable(string $title, array $items, string $type): array {
    $headers = [
      $this->ui->header((string) $this->t('Name'), 'left', '30%'),
      $this->ui->header((string) $this->t('Description'), 'left', '25%'),
      $this->ui->header((string) $this->t('Uses'), 'center', '10%'),
      $this->ui->header((string) $this->t('Locations'), 'left', '35%'),
    ];

    $rows = [];
    foreach ($items as $item) {
      $name = $item[$type] ?? $item['hook'] ?? '';
      $locations = $item['locations'] ?? [];
      $count = count($locations);

      // Build locations as list items.
      $locations_html = '<ul class="audit-locations-list">';
      foreach ($locations as $loc) {
        $locations_html .= '<li>' . Html::escape((string) $loc['file']) . ':' . Html::escape((string) $loc['line']) . '</li>';
      }
      $locations_html .= '</ul>';

      $rows[] = $this->ui->row([
        $this->ui->cell(Html::escape((string) $name)),
        $this->ui->cell(Html::escape((string) ($item['description'] ?? ''))),
        $this->ui->cell((string) $count, ['align' => 'center']),
        $this->ui->cell($locations_html),
      ]);
    }

    return $this->ui->section(
      $title,
      $this->ui->table($headers, $rows),
      ['open' => TRUE, 'count' => count($items)]
    );
  }

  /**
   * Builds the event subscribers table.
   *
   * @param array<string, mixed> $subscribers
   *   Event subscribers data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildEventSubscribersTable(array $subscribers): array {
    $headers = [
      $this->ui->header((string) $this->t('Class'), 'left', '30%'),
      $this->ui->header((string) $this->t('Events'), 'left', '40%'),
      $this->ui->header((string) $this->t('Location'), 'left', '30%'),
    ];

    $rows = [];
    foreach ($subscribers as $subscriber) {
      $events_list = $subscriber['events'] ?? [];
      $events_str = !empty($events_list) ? implode(', ', $events_list) : '-';

      $rows[] = $this->ui->row([
        $this->ui->cell(Html::escape((string) ($subscriber['class'] ?? ''))),
        $this->ui->cell(Html::escape($events_str)),
        $this->ui->cell(Html::escape(($subscriber['file'] ?? '') . ':' . ($subscriber['line'] ?? ''))),
      ]);
    }

    return $this->ui->section(
      (string) $this->t('Event Subscribers (@count)', ['@count' => count($subscribers)]),
      $this->ui->table($headers, $rows),
      ['open' => TRUE, 'count' => count($subscribers)]
    );
  }

  /**
   * Builds the global functions table.
   *
   * @param array<string, mixed> $functions
   *   Global functions data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildGlobalFunctionsTable(array $functions): array {
    $headers = [
      $this->ui->header((string) $this->t('Function'), 'left', '20%'),
      $this->ui->header((string) $this->t('Description'), 'left', '25%'),
      $this->ui->header((string) $this->t('Uses'), 'center', '10%'),
      $this->ui->header((string) $this->t('Locations'), 'left', '45%'),
    ];

    $rows = [];
    foreach ($functions as $func) {
      $rows[] = $this->buildGlobalFunctionRow($func);
    }

    $total_usages = array_sum(array_map(fn($f) => count($f['locations'] ?? []), $functions));

    return $this->ui->section(
      (string) $this->t('Global Functions (@count unique, @uses usages)', [
        '@count' => count($functions),
        '@uses' => $total_usages,
      ]),
      $this->ui->table($headers, $rows),
      ['open' => TRUE, 'count' => count($functions)]
    );
  }

  /**
   * Builds a single row for the global functions table.
   *
   * @param array<string, mixed> $func
   *   Function data with function, is_deprecated, locations, description keys.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildGlobalFunctionRow(array $func): array {
    $func_name = $func['function'] ?? '';
    $is_deprecated = $func['is_deprecated'] ?? FALSE;
    $locations = $func['locations'] ?? [];
    $count = count($locations);

    $locations_html = $this->buildLocationsHtml($locations, $count);
    $display_name = Html::escape((string) $func_name) . '()';
    if ($is_deprecated) {
      $display_name = (string) $this->t('@function() [DEPRECATED]', ['@function' => (string) $func_name]);
    }

    $severity = $is_deprecated ? 'warning' : NULL;

    return $this->ui->row([
      $this->ui->cell($display_name),
      $this->ui->cell(Html::escape((string) ($func['description'] ?? ''))),
      $this->ui->cell((string) $count, ['align' => 'center']),
      $this->ui->cell($locations_html),
    ], $severity);
  }

  /**
   * Builds HTML list of locations, limited to a maximum of 10 items.
   *
   * @param array<int, array{file: string, line: int|string}> $locations
   *   Array of location data with file and line keys.
   * @param int $total_count
   *   Total number of locations.
   *
   * @return string
   *   HTML string with an unordered list of locations.
   */
  private function buildLocationsHtml(array $locations, int $total_count): string {
    $max_display = 10;
    $html = '<ul class="audit-locations-list">';
    $shown = 0;

    foreach ($locations as $loc) {
      if ($shown >= $max_display) {
        $html .= '<li><em>' . $this->formatPlural($total_count - $max_display, '... +1 more', '... +@count more') . '</em></li>';
        break;
      }
      $html .= '<li>' . Html::escape($loc['file']) . ':' . Html::escape((string) $loc['line']) . '</li>';
      $shown++;
    }
    $html .= '</ul>';

    return $html;
  }

  /**
   * Builds installation instructions render array.
   *
   * @return array<string, mixed>
   *   Render array for installation instructions.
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
      $steps_html .= '<code>' . $step['command'] . '</code>';
      $steps_html .= '<br><small>' . $step['description'] . '</small>';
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
   * Runs phploc on the specified paths.
   *
   * Executes the phploc binary as a subprocess and parses the JSON output.
   * If JSON parsing fails, falls back to text output parsing.
   *
   * This method handles several error scenarios gracefully:
   * - Binary not found → actionable installation instructions.
   * - Process execution failure → diagnosed error with fix suggestions.
   * - JSON parsing failure → fallback to text output parsing.
   * - Timeout → message with suggestion to increase timeout setting.
   *
   * @param list<string> $paths
   *   Absolute filesystem paths to analyze.
   * @param list<string> $exclude_patterns
   *   Patterns to exclude from analysis (directory names ending with /).
   * @param int $timeout
   *   Execution timeout in seconds.
   *
   * @return array<string, mixed>
   *   On success: ['metrics' => [...], 'raw_output' => '...']
   *   On error: ['error' => 'Human-readable error message']
   */
  protected function runPhploc(array $paths, array $exclude_patterns, int $timeout): array {
    $phploc_path = $this->findBinary('phploc');
    if (!$phploc_path) {
      return ['error' => (string) $this->t('phploc is not installed. Install the maintained fork: composer require --dev cmgmyr/phploc')];
    }

    // Build command.
    $command = [$phploc_path];

    // Add exclude patterns.
    foreach ($exclude_patterns as $pattern) {
      // Directory patterns (ending with /).
      if (str_ends_with($pattern, '/')) {
        $command[] = '--exclude=' . rtrim($pattern, '/');
      }
    }

    // Output format.
    $command[] = '--log-json';
    $command[] = 'php://stdout';

    // Add paths.
    foreach ($paths as $path) {
      $command[] = $path;
    }

    try {
      $process = new Process($command);
      $process->setTimeout($timeout);
      $process->run();

      // Check for process failure and provide diagnosed error.
      if (!$process->isSuccessful()) {
        $error_output = $process->getErrorOutput();
        if (!empty($error_output)) {
          return ['error' => $this->diagnosePhplocError($error_output)];
        }
      }

      $output = $process->getOutput();

      return $this->parsePhplocOutput($output);
    }
    catch (ProcessTimedOutException $e) {
      return [
        'error' => (string) $this->t(
        'phploc execution timed out after @timeout seconds. You can increase the timeout in the Complexity analyzer settings at /admin/reports/audit/settings.',
        ['@timeout' => $timeout]
        ),
      ];
    }
    catch (\Exception $e) {
      return [
        'error' => (string) $this->t(
        'Error running phploc: @error. If this persists, try reinstalling: composer remove --dev phploc/phploc cmgmyr/phploc && composer require --dev cmgmyr/phploc',
        ['@error' => $e->getMessage()]
        ),
      ];
    }
  }

  /**
   * Parses phploc output, trying JSON formats before falling back to text.
   *
   * Phploc 8.x (cmgmyr/phploc) outputs text report followed by JSON when
   * using --log-json php://stdout. This method tries multiple JSON extraction
   * strategies before falling back to text parsing.
   *
   * @param string $output
   *   The raw output from phploc.
   *
   * @return array<string, mixed>
   *   Parsed metrics with 'metrics' and 'raw_output' keys.
   */
  private function parsePhplocOutput(string $output): array {
    // Strategy 1: JSON block after text report ("\n{" marks JSON start).
    $json_start = strpos($output, "\n{");
    if ($json_start !== FALSE) {
      $json_data = json_decode(substr($output, $json_start + 1), TRUE);
      if (json_last_error() === JSON_ERROR_NONE && !empty($json_data)) {
        return ['metrics' => $json_data, 'raw_output' => $output];
      }
    }

    // Strategy 2: Full output is pure JSON.
    $trimmed = trim($output);
    $json_data = json_decode($trimmed, TRUE);
    if (json_last_error() === JSON_ERROR_NONE && !empty($json_data)) {
      return ['metrics' => $json_data, 'raw_output' => $output];
    }

    // Fallback: parse text output.
    return $this->parsePhplocTextOutput($output);
  }

  /**
   * Parses phploc text output when JSON is not available.
   *
   * @param string $output
   *   The text output from phploc.
   *
   * @return array<string, mixed>
   *   Parsed metrics.
   */
  protected function parsePhplocTextOutput(string $output): array {
    $metrics = [];

    // Common patterns in phploc text output.
    $patterns = [
      'loc' => '/Lines of Code \(LOC\)\s+([\d,]+)/i',
      'cloc' => '/Comment Lines of Code \(CLOC\)\s+([\d,]+)/i',
      'ncloc' => '/Non-Comment Lines of Code \(NCLOC\)\s+([\d,]+)/i',
      'lloc' => '/Logical Lines of Code \(LLOC\)\s+([\d,]+)/i',
      'classes' => '/Classes\s+([\d,]+)/i',
      'methods' => '/Methods\s+([\d,]+)/i',
      'functions' => '/Functions\s+([\d,]+)/i',
      'files' => '/(?:Directories|Files)\s+([\d,]+)/i',
      'ccnByLloc' => '/Average Complexity per LLOC\s+([\d.]+)/i',
    ];

    foreach ($patterns as $key => $pattern) {
      if (preg_match($pattern, $output, $matches)) {
        $value = str_replace(',', '', $matches[1]);
        $metrics[$key] = is_numeric($value) ? (float) $value : 0;
      }
    }

    return [
      'metrics' => $metrics,
      'raw_output' => $output,
    ];
  }

  /**
   * Loads anti-pattern detection configuration.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The configuration object.
   *
   * @return array<string, mixed>
   *   Detection configuration array.
   */
  private function loadDetectionConfig($config): array {
    return [
      'detect_service_locators' => (bool) ($config->get('detect_service_locators') ?? TRUE),
      'detect_deep_arrays' => (bool) ($config->get('detect_deep_arrays') ?? TRUE),
      'detect_hardcoded_ids' => (bool) ($config->get('detect_hardcoded_ids') ?? TRUE),
      'detect_direct_queries' => (bool) ($config->get('detect_direct_queries') ?? TRUE),
      'detect_magic_render_keys' => (bool) ($config->get('detect_magic_render_keys') ?? TRUE),
      'detect_global_variables' => (bool) ($config->get('detect_global_variables') ?? TRUE),
      'detect_error_suppression' => (bool) ($config->get('detect_error_suppression') ?? TRUE),
      'deep_threshold' => (int) ($config->get('deep_array_threshold') ?? self::DEFAULT_DEEP_ARRAY_THRESHOLD),
      'allow_procedural' => (bool) ($config->get('allow_service_locators_in_procedural') ?? TRUE),
    ];
  }

  /**
   * Detects service locator anti-patterns in a file.
   *
   * @param array<string, mixed> $file_context
   *   File context with 'content', 'file', and 'relative_path' keys.
   * @param array<string, mixed> $detection_config
   *   Detection configuration.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param int &$warnings
   *   Warnings counter.
   */
  private function detectServiceLocators(array $file_context, array $detection_config, array &$results, int &$warnings): void {
    if (!$detection_config['detect_service_locators']) {
      return;
    }

    if ($detection_config['allow_procedural'] && $this->isProceduralFile($file_context['file'])) {
      return;
    }

    $pre_lines = $file_context['lines'] ?? NULL;
    foreach (self::SERVICE_LOCATOR_PATTERNS as $pattern => $description) {
      $occurrences = $this->findPatternOccurrences($file_context['content'], preg_quote($pattern, '/'), $pre_lines);
      foreach ($occurrences as $occurrence) {
        if (!$this->isInCodeContext($occurrence)) {
          continue;
        }
        if ($this->isInsideStaticMethod($file_context['content'], $occurrence['line'], $pre_lines)) {
          continue;
        }
        $results[] = $this->createResultItem(
          'warning',
          'SERVICE_LOCATOR',
          $this->t('@pattern at line @line', [
            '@pattern' => $pattern,
            '@line' => $occurrence['line'],
          ]),
          [
            'file' => $file_context['relative_path'],
            'absolute_file' => $file_context['file'],
            'line' => $occurrence['line'],
            'type' => 'service_locator',
            'pattern' => $pattern,
            'suggestion' => (string) $this->t('Use dependency injection instead. Inject the service in the constructor.'),
          ]
        );
        $warnings++;
      }
    }
  }

  /**
   * Checks whether a file is procedural.
   *
   * Hooks (.module, .install, .theme, .inc, .profile), deploy hooks
   * (.deploy.php) and post updates (.post_update.php) are plain functions
   * where dependency injection is not available.
   *
   * @param string $file
   *   The file path.
   *
   * @return bool
   *   TRUE if the file is procedural.
   */
  protected function isProceduralFile(string $file): bool {
    return (bool) preg_match('/\.(module|install|theme|inc|profile|deploy\.php|post_update\.php)$/', $file);
  }

  /**
   * Detects direct database query anti-patterns in a file.
   *
   * @param array<string, mixed> $file_context
   *   File context with 'content', 'file', and 'relative_path' keys.
   * @param array<string, mixed> $detection_config
   *   Detection configuration.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param int &$warnings
   *   Warnings counter.
   */
  private function detectDirectQueries(array $file_context, array $detection_config, array &$results, int &$warnings): void {
    if (!$detection_config['detect_direct_queries']) {
      return;
    }

    $query_patterns = $this->getDirectQueryPatterns();
    $suggestion = (string) $this->t('Use dependency injection with Connection service');

    $pre_lines = $file_context['lines'] ?? NULL;
    foreach ($query_patterns as $pattern) {
      $occurrences = $this->findPatternOccurrences($file_context['content'], preg_quote($pattern, '/'), $pre_lines);
      foreach ($occurrences as $occurrence) {
        if (!$this->isInCodeContext($occurrence)) {
          continue;
        }
        $results[] = $this->createResultItem(
          'warning',
          'DIRECT_QUERY',
          $this->t('@pattern at line @line', [
            '@pattern' => $pattern,
            '@line' => $occurrence['line'],
          ]),
          [
            'file' => $file_context['relative_path'],
            'absolute_file' => $file_context['file'],
            'line' => $occurrence['line'],
            'type' => 'direct_query',
            'pattern' => $pattern,
            'suggestion' => $suggestion,
          ]
        );
        $warnings++;
      }
    }
  }

  /**
   * Returns the list of direct database query patterns to detect.
   *
   * Patterns are built dynamically to avoid the analyzer flagging
   * its own detection patterns as anti-pattern occurrences.
   *
   * @return array<string>
   *   Array of direct query function call patterns.
   */
  private function getDirectQueryPatterns(): array {
    $prefix = 'db_';
    $operations = ['query', 'select', 'insert', 'update', 'delete'];

    return array_map(
      static fn(string $op): string => $prefix . $op . '(',
      $operations
    );
  }

  /**
   * Detects hardcoded entity ID anti-patterns in a file.
   *
   * @param array<string, mixed> $file_context
   *   File context with 'content', 'file', and 'relative_path' keys.
   * @param array<string, mixed> $detection_config
   *   Detection configuration.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param int &$notices
   *   Notices counter.
   */
  private function detectHardcodedIds(array $file_context, array $detection_config, array &$results, int &$notices): void {
    if (!$detection_config['detect_hardcoded_ids']) {
      return;
    }

    // UID 1 is acceptable for security audit checks.
    $allowed_hardcoded_ids = [1];
    $pre_lines = $file_context['lines'] ?? NULL;
    $occurrences = $this->findPatternOccurrences($file_context['content'], '->load\s*\(\s*(\d+)\s*\)', $pre_lines);

    foreach ($occurrences as $occurrence) {
      if (!$this->isInCodeContext($occurrence)) {
        continue;
      }
      if (!preg_match('/->load\s*\(\s*(\d+)\s*\)/', $occurrence['match'], $id_match)) {
        continue;
      }
      $id = (int) $id_match[1];
      if ($id <= 0 || in_array($id, $allowed_hardcoded_ids, TRUE)) {
        continue;
      }
      $results[] = $this->createResultItem(
        'notice',
        'HARDCODED_ID',
        $this->t('Hardcoded entity ID @id at line @line', [
          '@id' => $id,
          '@line' => $occurrence['line'],
        ]),
        [
          'file' => $file_context['relative_path'],
          'absolute_file' => $file_context['file'],
          'line' => $occurrence['line'],
          'type' => 'hardcoded_id',
          'pattern' => "->load($id)",
          'suggestion' => (string) $this->t('Use configuration or machine names instead of hardcoded IDs.'),
        ]
      );
      $notices++;
    }
  }

  /**
   * Detects deep array nesting anti-patterns in a file.
   *
   * @param array<string, mixed> $file_context
   *   File context with 'content', 'file', and 'relative_path' keys.
   * @param array<string, mixed> $detection_config
   *   Detection configuration.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param int &$notices
   *   Notices counter.
   */
  private function detectDeepArrays(array $file_context, array $detection_config, array &$results, int &$notices): void {
    if (!$detection_config['detect_deep_arrays']) {
      return;
    }

    $deep_array_info = $this->findDeepArrayWithLine($file_context['content'], $detection_config['deep_threshold']);
    if ($deep_array_info === NULL) {
      return;
    }

    $results[] = $this->createResultItem(
      'notice',
      'DEEP_ARRAY',
      $this->t('Deep array nesting (@depth levels) at line @line', [
        '@depth' => $deep_array_info['depth'],
        '@line' => $deep_array_info['line'],
      ]),
      [
        'file' => $file_context['relative_path'],
        'absolute_file' => $file_context['file'],
        'line' => $deep_array_info['line'],
        'type' => 'deep_array',
        'depth' => $deep_array_info['depth'],
        'threshold' => $detection_config['deep_threshold'],
        'suggestion' => (string) $this->t('Consider restructuring to reduce nesting depth.'),
      ]
    );
    $notices++;
  }

  /**
   * Finds all occurrences of a pattern in content with line numbers.
   *
   * @param string $content
   *   The content to search.
   * @param string $pattern
   *   The regex pattern (without delimiters).
   * @param array<int, string>|null $pre_split_lines
   *   Optional pre-split lines array to avoid redundant explode() calls.
   *
   * @return list<array{line: int, match: string, position: int, line_content: string}>
   *   Array of occurrences with 'line' and 'match' keys.
   */
  protected function findPatternOccurrences(string $content, string $pattern, ?array $pre_split_lines = NULL): array {
    $occurrences = [];
    $lines = $pre_split_lines ?? explode("\n", $content);

    if (preg_match_all('/' . $pattern . '/', $content, $matches, PREG_OFFSET_CAPTURE)) {
      foreach ($matches[0] as $match) {
        $position = $match[1];
        $line_number = substr_count(substr($content, 0, $position), "\n") + 1;
        $line_content = $lines[$line_number - 1] ?? '';
        $occurrences[] = [
          'line' => $line_number,
          'match' => $match[0],
          'position' => $position,
          'line_content' => $line_content,
        ];
      }
    }

    return $occurrences;
  }

  /**
   * Checks if a pattern occurrence is in executable code context.
   *
   * Filters out false positives where the pattern appears inside:
   * - Comments (lines starting with //, *, or #)
   * - String literals used as array values (pattern inside quotes after =>).
   * - Constant/array definitions where pattern is a key or documentation value.
   *
   * @param array<string, mixed> $occurrence
   *   The occurrence data from findPatternOccurrences().
   *
   * @return bool
   *   TRUE if the occurrence is in executable code, FALSE if it's a
   *   false positive (comment, string, or constant definition).
   */
  protected function isInCodeContext(array $occurrence): bool {
    $line = trim($occurrence['line_content'] ?? '');

    // Skip empty lines.
    if ($line === '') {
      return FALSE;
    }

    // Skip comment lines (single-line and block comments).
    if (preg_match('/^\s*(\/\/|\/?\*|#)/', $line)) {
      return FALSE;
    }

    // Skip lines where the pattern is inside a string literal used as
    // an array value, constant definition, or recommendation text.
    $match = preg_quote($occurrence['match'], '/');
    if (preg_match('/[\'"].*' . $match . '.*[\'"]/', $line)) {
      // Check if this looks like an array value or variable assignment
      // rather than actual code execution.
      if (preg_match('/=>\s*[\'"]/', $line) || preg_match('/=\s*[\'"]/', $line)) {
        return FALSE;
      }
      // Also skip t() function calls containing the pattern as text.
      if (preg_match('/->t\s*\(/', $line) || preg_match('/\bt\s*\(/', $line)) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Checks if a line is inside a static method.
   *
   * Static methods (batch callbacks, default value callbacks, etc.) cannot
   * use dependency injection, so \Drupal::service() calls are valid there.
   *
   * @param string $content
   *   The full file content.
   * @param int $line_number
   *   The line number to check.
   * @param array<int, string>|null $pre_split_lines
   *   Optional pre-split lines array to avoid redundant explode() calls.
   *
   * @return bool
   *   TRUE if the line is inside a static method.
   */
  protected function isInsideStaticMethod(string $content, int $line_number, ?array $pre_split_lines = NULL): bool {
    $lines = $pre_split_lines ?? explode("\n", $content);
    // Search backwards from the given line to find the enclosing method.
    for ($i = $line_number - 1; $i >= 0; $i--) {
      $line = $lines[$i] ?? '';
      // Check if we hit a static function/method declaration.
      if (preg_match('/\bpublic\s+static\s+function\b|\bprotected\s+static\s+function\b|\bprivate\s+static\s+function\b|\bstatic\s+public\s+function\b|\bstatic\s+protected\s+function\b|\bstatic\s+private\s+function\b/', $line)) {
        return TRUE;
      }
      // Stop searching if we hit a non-static method or class declaration.
      if (preg_match('/\b(?:public|protected|private)\s+function\b/', $line) && !preg_match('/\bstatic\b/', $line)) {
        return FALSE;
      }
      if (preg_match('/^\s*(?:class|interface|trait)\s+/', $line)) {
        return FALSE;
      }
    }
    return FALSE;
  }

  /**
   * Finds deep array nesting with line number.
   *
   * @param string $content
   *   PHP file content.
   * @param int $threshold
   *   Depth threshold.
   *
   * @return array{depth: int, line: int}|null
   *   Array with 'depth' and 'line' or NULL if not found.
   */
  protected function findDeepArrayWithLine(string $content, int $threshold): ?array {
    $max_depth = 0;
    $max_depth_position = 0;
    $current_depth = 0;
    $string_state = ['in_string' => FALSE, 'char' => ''];

    $len = strlen($content);

    for ($i = 0; $i < $len; $i++) {
      $char = $content[$i];
      $prev = $i > 0 ? $content[$i - 1] : '';
      $string_state = $this->updateStringState($string_state, $char, $prev);

      if ($string_state['in_string']) {
        continue;
      }

      [$current_depth, $max_depth, $max_depth_position] = $this->updateBracketDepth(
        $char, $current_depth, $max_depth, $max_depth_position, $i
      );
    }

    if ($max_depth < $threshold) {
      return NULL;
    }

    return [
      'depth' => $max_depth,
      'line' => substr_count(substr($content, 0, $max_depth_position), "\n") + 1,
    ];
  }

  /**
   * Updates string tracking state for character-by-character parsing.
   *
   * @param array{in_string: bool, char: string} $state
   *   Current string tracking state.
   * @param string $char
   *   Current character.
   * @param string $prev
   *   Previous character.
   *
   * @return array{in_string: bool, char: string}
   *   Updated string tracking state.
   */
  private function updateStringState(array $state, string $char, string $prev): array {
    if (!$state['in_string'] && ($char === '"' || $char === "'")) {
      return ['in_string' => TRUE, 'char' => $char];
    }
    if ($state['in_string'] && $char === $state['char'] && $prev !== '\\') {
      return ['in_string' => FALSE, 'char' => ''];
    }
    return $state;
  }

  /**
   * Updates bracket depth tracking for array nesting detection.
   *
   * @param string $char
   *   Current character.
   * @param int $current_depth
   *   Current bracket depth.
   * @param int $max_depth
   *   Maximum depth found so far.
   * @param int $max_depth_position
   *   Position of maximum depth.
   * @param int $position
   *   Current position in content.
   *
   * @return array{0: int, 1: int, 2: int}
   *   Updated [current_depth, max_depth, max_depth_position].
   */
  private function updateBracketDepth(string $char, int $current_depth, int $max_depth, int $max_depth_position, int $position): array {
    if ($char === '[') {
      $current_depth++;
      if ($current_depth > $max_depth) {
        return [$current_depth, $current_depth, $position];
      }
    }
    elseif ($char === ']') {
      $current_depth = max(0, $current_depth - 1);
    }
    return [$current_depth, $max_depth, $max_depth_position];
  }

  /**
   * Builds the HIGH_CCN result items for complexity hotspots.
   *
   * @param array<int, array<string, mixed>> $hotspots
   *   The functions at or above the CCN warning threshold.
   * @param int $ccn_error
   *   The CCN threshold from which a finding is an error.
   *
   * @return array<int, array<string, mixed>>
   *   The result items.
   */
  private function buildHotspotItems(array $hotspots, int $ccn_error): array {
    $results = [];

    foreach ($hotspots as $hotspot) {
      $severity = $hotspot['ccn'] >= $ccn_error ? 'error' : 'warning';

      $results[] = $this->createResultItem(
        $severity,
        'HIGH_CCN',
        $this->t('@function has CCN of @ccn', [
          '@function' => $hotspot['function'],
          '@ccn' => $hotspot['ccn'],
        ]),
        [
          'function' => $hotspot['function'],
          'ccn' => $hotspot['ccn'],
          'file' => $hotspot['file'],
          'absolute_file' => $hotspot['absolute_file'] ?? NULL,
          'line' => $hotspot['line'] ?? NULL,
        ]
      );
    }

    return $results;
  }

  /**
   * Extracts functions/methods and calculates basic CCN.
   *
   * Uses PHP's token_get_all() to accurately detect function/method
   * definitions and calculate complexity without false positives from
   * 'function' keywords or decision keywords inside string literals
   * or comments.
   *
   * @param string $content
   *   PHP file content.
   * @param string $file_path
   *   Relative file path.
   * @param string|null $absolute_path
   *   Absolute file path for code snippets.
   *
   * @return list<array<string, mixed>>
   *   Array of functions with their complexity.
   */
  protected function extractFunctionsWithComplexity(string $content, string $file_path, ?string $absolute_path = NULL): array {
    $functions = [];

    // Use PHP tokenizer to find real function/method definitions and
    // calculate CCN entirely from the token stream. This avoids all
    // false positives from keywords inside strings or comments.
    $function_data = $this->analyzeFunctionsWithTokenizer($content);

    foreach ($function_data as $data) {
      $functions[] = [
        'function' => $data['name'],
        'file' => $file_path,
        'absolute_file' => $absolute_path,
        'line' => $data['line'],
        'ccn' => $data['ccn'],
        'loc' => $data['loc'],
        'volume' => $data['volume'],
        'mi' => $data['mi'],
      ];
    }

    return $functions;
  }

  /**
   * Analyzes functions/methods using PHP tokenizer for detection and CCN.
   *
   * This method uses token_get_all() to parse PHP code, identify real
   * function definitions (ignoring 'function' inside strings/comments),
   * find function body boundaries via brace matching in the token stream,
   * and calculate CCN by counting decision-point tokens.
   *
   * @param string $content
   *   PHP file content.
   *
   * @return list<array<string, mixed>>
   *   Array of function data, each with keys:
   *   - name: (string) Function/method name.
   *   - line: (int) Line number of the definition.
   *   - ccn: (int) Cyclomatic complexity number.
   */
  protected function analyzeFunctionsWithTokenizer(string $content): array {
    $results = [];

    try {
      $tokens = token_get_all($content);
    }
    catch (\Exception $e) {
      return $results;
    }

    if (empty($tokens)) {
      return $results;
    }

    $token_count = count($tokens);

    for ($i = 0; $i < $token_count; $i++) {
      $token = $tokens[$i];

      if (!is_array($token) || $token[0] !== T_FUNCTION) {
        continue;
      }

      $func_data = $this->extractFunctionDefinition($tokens, $i, $token_count, $token[2]);
      if ($func_data !== NULL) {
        $results[] = $func_data;
      }
    }

    return $results;
  }

  /**
   * Extracts a function definition from the token stream.
   *
   * Looks ahead from the T_FUNCTION token to find the function name
   * and opening brace, then calculates CCN.
   *
   * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens
   *   The full token array.
   * @param int $func_index
   *   Index of the T_FUNCTION token.
   * @param int $token_count
   *   Total number of tokens.
   * @param int $func_line
   *   The line number of the function definition.
   *
   * @return array{name: string, line: int, ccn: int, loc: int, volume: float, mi: float}|null
   *   The function data, or NULL if not a named function.
   */
  private function extractFunctionDefinition(array $tokens, int $func_index, int $token_count, int $func_line): ?array {
    [$func_name, $name_index] = $this->findFunctionName($tokens, $func_index, $token_count);

    if ($func_name === NULL) {
      return NULL;
    }

    $body_start_index = $this->findOpeningBrace($tokens, $name_index, $token_count);
    if ($body_start_index === NULL) {
      return NULL;
    }

    $ccn = $this->calculateCcnFromTokens($tokens, $body_start_index, $token_count);
    $loc = $this->calculateLocFromTokens($tokens, $body_start_index, $token_count);
    $volume = $this->calculateHalsteadFromTokens($tokens, $body_start_index, $token_count)['volume'];

    return [
      'name' => $func_name,
      'line' => $func_line,
      'ccn' => $ccn,
      'loc' => $loc,
      'volume' => $volume,
      'mi' => $this->calculateMaintainabilityIndex($volume, $ccn, $loc),
    ];
  }

  /**
   * Finds the function name token after a T_FUNCTION token.
   *
   * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens
   *   The full token array.
   * @param int $func_index
   *   Index of the T_FUNCTION token.
   * @param int $token_count
   *   Total number of tokens.
   *
   * @return array{0: string|null, 1: int}
   *   Tuple of [function_name, name_token_index].
   */
  private function findFunctionName(array $tokens, int $func_index, int $token_count): array {
    $func_name = NULL;
    $name_index = $func_index;

    for ($j = $func_index + 1; $j < $token_count; $j++) {
      $next_token = $tokens[$j];

      if (is_array($next_token) && $next_token[0] === T_WHITESPACE) {
        continue;
      }

      if (is_array($next_token) && $next_token[0] === T_STRING) {
        $func_name = $next_token[1];
        $name_index = $j;
      }

      break;
    }

    return [$func_name, $name_index];
  }

  /**
   * Finds the opening brace of a function body.
   *
   * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens
   *   The full token array.
   * @param int $start_index
   *   Index to start searching from.
   * @param int $token_count
   *   Total number of tokens.
   *
   * @return int|null
   *   The index of the opening brace, or NULL if not found.
   */
  private function findOpeningBrace(array $tokens, int $start_index, int $token_count): ?int {
    for ($k = $start_index + 1; $k < $token_count; $k++) {
      if (is_string($tokens[$k]) && $tokens[$k] === '{') {
        return $k;
      }
    }
    return NULL;
  }

  /**
   * Calculates CCN from a token stream starting at a function's opening brace.
   *
   * Scans tokens from the opening '{' of a function body, tracking brace
   * depth to find the matching '}', and counts decision-point tokens
   * within the body.
   *
   * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens
   *   The full token array from token_get_all().
   * @param int $brace_index
   *   Index of the opening '{' token in the array.
   * @param int $token_count
   *   Total number of tokens.
   *
   * @return int
   *   The cyclomatic complexity number.
   */
  protected function calculateCcnFromTokens(array $tokens, int $brace_index, int $token_count): int {
    $ccn = 1;
    $depth = 0;
    $decision_tokens = $this->getDecisionTokenMap();

    for ($i = $brace_index; $i < $token_count; $i++) {
      $token = $tokens[$i];

      if (is_string($token)) {
        $result = $this->processStringToken($token, $tokens, $i, $depth, $ccn);
        $depth = $result['depth'];
        $ccn = $result['ccn'];
        if ($result['break']) {
          break;
        }
      }
      elseif ($depth > 0 && isset($decision_tokens[$token[0]])) {
        $ccn++;
      }
    }

    return $ccn;
  }

  /**
   * Calculates source lines of code for a function body from tokens.
   *
   * Counts the distinct source lines that contain at least one code-bearing
   * token (excluding whitespace and comments) within the function body.
   *
   * @param array<int, mixed> $tokens
   *   The full token array from token_get_all().
   * @param int $brace_index
   *   Index of the opening '{' token of the function body.
   * @param int $token_count
   *   Total number of tokens.
   *
   * @return int
   *   The number of source lines of code in the body.
   */
  protected function calculateLocFromTokens(array $tokens, int $brace_index, int $token_count): int {
    $depth = 0;
    $lines = [];
    $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML];

    for ($i = $brace_index; $i < $token_count; $i++) {
      $token = $tokens[$i];

      if (is_string($token)) {
        if ($token === '{') {
          $depth++;
        }
        elseif ($token === '}') {
          $depth--;
          if ($depth === 0) {
            break;
          }
        }
        continue;
      }

      if ($depth > 0 && is_array($token) && !in_array($token[0], $skip, TRUE)) {
        $lines[$token[2]] = TRUE;
      }
    }

    return count($lines);
  }

  /**
   * Calculates the Halstead measures of a function body from tokens.
   *
   * Token classification (the body's outer braces are not counted):
   * - Skipped: whitespace, comments, docblocks, PHP open/close tags, inline
   *   HTML, and the closing tokens ")", "]" and "}" (each pairs with an
   *   opener that is already counted).
   * - Operands: variables, identifiers (T_STRING and qualified names),
   *   string and number literals, and the literal parts of interpolated
   *   strings. Distinct operands are distinct source texts.
   * - Operators: every other token (keywords such as "if", "return" or
   *   "new", assignment, arithmetic, comparison and logical operators, "->",
   *   "::", ",", ";", and the openers "(", "[" and "{"). Keywords are
   *   compared case-insensitively.
   *
   * The volume is V = N * log2(n), with N the total and n the distinct
   * number of operators plus operands. With fewer than two distinct tokens
   * log2(n) is not useful, so V falls back to N (0 for an empty body).
   *
   * @param array<int, mixed> $tokens
   *   The full token array from token_get_all().
   * @param int $brace_index
   *   Index of the opening '{' token of the function body.
   * @param int $token_count
   *   Total number of tokens.
   *
   * @return array{length: int, vocabulary: int, volume: float}
   *   The program length N, vocabulary n and volume V.
   */
  protected function calculateHalsteadFromTokens(array $tokens, int $brace_index, int $token_count): array {
    $depth = 0;
    $length = 0;
    $operators = [];
    $operands = [];

    for ($i = $brace_index; $i < $token_count; $i++) {
      $token = $tokens[$i];
      $id = is_array($token) ? $token[0] : NULL;
      $text = is_array($token) ? $token[1] : $token;

      $delta = $this->halsteadBraceDelta($id, $text);
      $depth += $delta;
      if ($delta < 0) {
        if ($depth === 0) {
          break;
        }
        continue;
      }
      if ($delta > 0 && $i === $brace_index) {
        continue;
      }

      $class = $this->classifyHalsteadToken($id, $text);
      if ($class === NULL) {
        continue;
      }

      $length++;
      if ($class[0] === 'operand') {
        $operands[$class[1]] = TRUE;
      }
      else {
        $operators[$class[1]] = TRUE;
      }
    }

    $vocabulary = count($operators) + count($operands);

    return [
      'length' => $length,
      'vocabulary' => $vocabulary,
      'volume' => $vocabulary < 2 ? (float) $length : $length * log($vocabulary, 2),
    ];
  }

  /**
   * Returns how a token changes the brace nesting depth.
   *
   * @param int|null $id
   *   The token id, or NULL for a single-character token.
   * @param string $text
   *   The token text.
   *
   * @return int
   *   -1 for a closing brace, 1 for an opening brace, 0 otherwise.
   */
  private function halsteadBraceDelta(?int $id, string $text): int {
    if ($id === NULL && $text === '}') {
      return -1;
    }
    if ($text === '{' || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
      return 1;
    }
    return 0;
  }

  /**
   * Classifies a token as a Halstead operand or operator.
   *
   * @param int|null $id
   *   The token id, or NULL for a single-character token.
   * @param string $text
   *   The token text.
   *
   * @return array{0: string, 1: string}|null
   *   ['operand', text] or ['operator', key], where keywords are lowercased;
   *   NULL for a token that is not counted.
   */
  private function classifyHalsteadToken(?int $id, string $text): ?array {
    if ($this->isHalsteadSkipped($id, $text)) {
      return NULL;
    }
    if ($id !== NULL && isset(self::HALSTEAD_OPERAND_TOKENS[$id])) {
      return ['operand', $text];
    }
    return ['operator', $id === NULL ? $text : strtolower($text)];
  }

  /**
   * Tells whether a token is left out of the Halstead counts.
   *
   * @param int|null $id
   *   The token id, or NULL for a single-character token.
   * @param string $text
   *   The token text.
   *
   * @return bool
   *   TRUE for whitespace, comments, tags, inline HTML and the closing ")"
   *   and "]" tokens.
   */
  private function isHalsteadSkipped(?int $id, string $text): bool {
    return ($id !== NULL && isset(self::HALSTEAD_SKIP_TOKENS[$id])) || $text === ')' || $text === ']';
  }

  /**
   * Calculates a Maintainability Index (0-100) for a function.
   *
   * Uses the SEI formula, MI = 171 - 5.2 * ln(V) - 0.23 * CC - 16.2 * ln(LOC),
   * normalized to the 0-100 scale (multiplied by 100 / 171, as Visual Studio
   * does) and clamped. V is the Halstead volume, CC the cyclomatic complexity
   * and LOC the source lines of code. Higher is better. A volume or LOC
   * below 1 is treated as 1 so the logarithms stay defined.
   *
   * @param float $volume
   *   Halstead volume of the function body.
   * @param int $ccn
   *   Cyclomatic complexity number.
   * @param int $loc
   *   Source lines of code.
   *
   * @return float
   *   The maintainability index, clamped to [0, 100].
   */
  protected function calculateMaintainabilityIndex(float $volume, int $ccn, int $loc): float {
    $raw = 171.0
      - (5.2 * log(max($volume, 1.0)))
      - (0.23 * $ccn)
      - (16.2 * log(max($loc, 1)));

    return max(0.0, min(100.0, $raw * 100.0 / 171.0));
  }

  /**
   * Builds the LOW_MI result items for maintainability hotspots.
   *
   * @param array<int, array<string, mixed>> $mi_hotspots
   *   The functions below the MI warning threshold.
   * @param int $mi_error
   *   The MI threshold below which a finding is an error.
   *
   * @return array<int, array<string, mixed>>
   *   The result items.
   */
  private function buildMiHotspotItems(array $mi_hotspots, int $mi_error): array {
    $results = [];

    foreach ($mi_hotspots as $hotspot) {
      $severity = $hotspot['mi'] < $mi_error ? 'error' : 'warning';

      $results[] = $this->createResultItem(
        $severity,
        'LOW_MI',
        $this->t('@function has a maintainability index of @mi (LOC @loc, CCN @ccn)', [
          '@function' => $hotspot['function'],
          '@mi' => round((float) $hotspot['mi'], 1),
          '@loc' => $hotspot['loc'],
          '@ccn' => $hotspot['ccn'],
        ]),
        [
          'function' => $hotspot['function'],
          'mi' => round((float) $hotspot['mi'], 1),
          'loc' => $hotspot['loc'],
          'ccn' => $hotspot['ccn'],
          'file' => $hotspot['file'],
          'absolute_file' => $hotspot['absolute_file'] ?? NULL,
          'line' => $hotspot['line'] ?? NULL,
          'suggestion' => (string) $this->t('Reduce size and branching: split into smaller functions and simplify conditionals.'),
        ]
      );
    }

    return $results;
  }

  /**
   * Detects additional Drupal anti-patterns (render keys, globals, @).
   *
   * @param array<string, mixed> $file_context
   *   File context with 'content', 'file', 'relative_path', 'lines' keys.
   * @param array<string, mixed> $detection_config
   *   Detection configuration.
   * @param array<int, mixed> $results
   *   Results array to append to, passed by reference.
   * @param int $notices
   *   Notices counter, passed by reference.
   */
  private function detectAdditionalAntiPatterns(array $file_context, array $detection_config, array &$results, int &$notices): void {
    $patterns = [];
    if ($detection_config['detect_magic_render_keys']) {
      $patterns['magic_render_key'] = [
        'regex' => '[\'"]#(?:markup|children)[\'"]\s*=>\s*\$',
        'code' => 'MAGIC_RENDER_KEY',
        'message' => (string) $this->t('Dynamic value assigned to a low-level render key (#markup/#children)'),
        'suggestion' => (string) $this->t('Prefer a #theme/#type with a template over assigning dynamic markup to #markup or #children.'),
      ];
    }
    if ($detection_config['detect_global_variables']) {
      $patterns['global_variable'] = [
        'regex' => '\bglobal\s+\$',
        'code' => 'GLOBAL_VARIABLE',
        'message' => (string) $this->t('Use of a global variable'),
        'suggestion' => (string) $this->t('Avoid global state; inject the needed service or value instead.'),
      ];
    }
    if ($detection_config['detect_error_suppression']) {
      $patterns['error_suppression'] = [
        'code' => 'ERROR_SUPPRESSION',
        'message' => (string) $this->t('Error suppression operator (@) used on a function call'),
        'suggestion' => (string) $this->t('Handle errors explicitly instead of silencing them with the @ operator.'),
      ];
    }

    $pre_lines = $file_context['lines'] ?? NULL;
    foreach ($patterns as $type => $def) {
      // The error suppression operator is found on PHP tokens: a regex over
      // the raw source also matches "@name (" inside strings (translation
      // placeholders) and comments.
      $lines = isset($def['regex'])
        ? $this->findCodePatternLines($file_context['content'], $def['regex'], $pre_lines)
        : $this->findErrorSuppressionLines($file_context['content']);
      foreach ($lines as $line) {
        $results[] = $this->createResultItem(
          'notice',
          $def['code'],
          $this->t('@message at line @line', [
            '@message' => $def['message'],
            '@line' => $line,
          ]),
          [
            'file' => $file_context['relative_path'],
            'absolute_file' => $file_context['file'],
            'line' => $line,
            'type' => $type,
            'suggestion' => $def['suggestion'],
          ]
        );
        $notices++;
      }
    }
  }

  /**
   * Finds the lines where a regex matches in executable code.
   *
   * @param string $content
   *   The file content.
   * @param string $regex
   *   The pattern, without delimiters.
   * @param array<int, string>|null $pre_lines
   *   Optional pre-split lines of the content.
   *
   * @return list<int>
   *   Line numbers of the occurrences that are not in a comment or string.
   */
  private function findCodePatternLines(string $content, string $regex, ?array $pre_lines): array {
    $lines = [];
    foreach ($this->findPatternOccurrences($content, $regex, $pre_lines) as $occurrence) {
      if ($this->isInCodeContext($occurrence)) {
        $lines[] = $occurrence['line'];
      }
    }
    return $lines;
  }

  /**
   * Finds the lines of error suppression operators applied to a function call.
   *
   * Works on PHP tokens, so an "@" inside a string literal or a comment is
   * never reported. "@trigger_error()" is the deprecation idiom and skipped.
   *
   * @param string $content
   *   The file content.
   *
   * @return list<int>
   *   Line numbers of the "@name(" occurrences.
   */
  private function findErrorSuppressionLines(string $content): array {
    $tokens = token_get_all($content);
    $lines = [];
    $line = 1;
    foreach ($tokens as $index => $token) {
      if ($token === '@' && $this->isFunctionCallAfter($tokens, $index) && !$this->isDeprecationTrigger($tokens, $index)) {
        $lines[] = $line;
      }
      $text = is_array($token) ? $token[1] : $token;
      $line += substr_count($text, "\n");
    }
    return $lines;
  }

  /**
   * Tells whether the tokens after an index are "name(".
   *
   * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens
   *   The token list.
   * @param int $index
   *   Index of the token before the name.
   *
   * @return bool
   *   TRUE when a plain function name followed by "(" comes next.
   */
  private function isFunctionCallAfter(array $tokens, int $index): bool {
    $name = $tokens[$index + 1] ?? NULL;
    if (!is_array($name) || $name[0] !== T_STRING) {
      return FALSE;
    }
    for ($next = $index + 2; isset($tokens[$next]); $next++) {
      if (is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
        continue;
      }
      return $tokens[$next] === '(';
    }
    return FALSE;
  }

  /**
   * Tells whether the function named after an index is trigger_error().
   *
   * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens
   *   The token list.
   * @param int $index
   *   Index of the token before the name.
   *
   * @return bool
   *   TRUE for "trigger_error".
   */
  private function isDeprecationTrigger(array $tokens, int $index): bool {
    $name = $tokens[$index + 1];
    return is_array($name) && $name[1] === 'trigger_error';
  }

  /**
   * Builds content for the maintainability index section.
   *
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildMaintainabilityContent(array $data): array {
    $mi_hotspots = $data['mi_hotspots'] ?? [];
    $results = $mi_hotspots['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No low-maintainability functions detected. All functions have an acceptable maintainability index.'),
          'success'
        ),
      ];
    }

    return $this->ui->buildIssueListFromResults(
      $results,
      (string) $this->t('All functions have an acceptable maintainability index.'),
      function (array $item, $ui): array {
        $details = $item['details'] ?? [];
        $severity = $ui->normalizeSeverity($item['severity'] ?? 'warning');
        $options = [
          'severity' => $severity,
          'code' => $item['code'] ?? 'LOW_MI',
          'file' => (string) ($details['file'] ?? ''),
          'line' => $details['line'] ?? NULL,
          'label' => $item['message'] ?? '',
          'description' => ['#markup' => '<p>' . htmlspecialchars((string) ($details['suggestion'] ?? ''), ENT_QUOTES, 'UTF-8') . '</p>'],
          'tags' => ['complexity', 'maintainability'],
        ];
        if (!empty($details['absolute_file']) && !empty($details['line'])) {
          $options['code_snippet'] = $ui->codeSnippet((string) $details['absolute_file'], (int) $details['line'], $severity ?? 'warning');
        }
        return $options;
      }
    );
  }

  /**
   * Returns the static map of decision-point token IDs.
   *
   * @return array<int, true>
   *   Map of token IDs representing decision points.
   */
  private function getDecisionTokenMap(): array {
    static $decision_tokens = NULL;
    if ($decision_tokens === NULL) {
      $decision_tokens = [
        T_IF => TRUE,
        T_ELSEIF => TRUE,
        T_ELSE => TRUE,
        T_SWITCH => TRUE,
        T_CASE => TRUE,
        T_FOR => TRUE,
        T_FOREACH => TRUE,
        T_WHILE => TRUE,
        T_DO => TRUE,
        T_CATCH => TRUE,
        T_THROW => TRUE,
        T_LOGICAL_AND => TRUE,
        T_LOGICAL_OR => TRUE,
        T_BOOLEAN_AND => TRUE,
        T_BOOLEAN_OR => TRUE,
        T_COALESCE => TRUE,
      ];
    }
    return $decision_tokens;
  }

  /**
   * Processes a string token during CCN calculation.
   *
   * Handles braces for depth tracking and ternary operator detection.
   *
   * @param string $token
   *   The string token character.
   * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens
   *   The full token array.
   * @param int $index
   *   The current index in the token array.
   * @param int $depth
   *   The current brace depth.
   * @param int $ccn
   *   The current CCN value.
   *
   * @return array{depth: int, ccn: int, break: bool}
   *   Updated depth, ccn, and whether to break the loop.
   */
  private function processStringToken(string $token, array $tokens, int $index, int $depth, int $ccn): array {
    $should_break = FALSE;

    if ($token === '{') {
      $depth++;
    }
    elseif ($token === '}') {
      $depth--;
      if ($depth === 0) {
        $should_break = TRUE;
      }
    }
    elseif ($token === '?' && $depth > 0) {
      if (!$this->isNullsafeOperator($tokens, $index)) {
        $ccn++;
      }
    }

    return ['depth' => $depth, 'ccn' => $ccn, 'break' => $should_break];
  }

  /**
   * Checks if a '?' token is part of a nullsafe operator (?->).
   *
   * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens
   *   The full token array.
   * @param int $index
   *   The index of the '?' token.
   *
   * @return bool
   *   TRUE if the '?' is a nullsafe operator.
   */
  private function isNullsafeOperator(array $tokens, int $index): bool {
    $next = $tokens[$index + 1] ?? NULL;
    if (is_string($next) && $next === '->') {
      return TRUE;
    }
    return is_array($next) && $next[0] === T_OBJECT_OPERATOR;
  }

  /**
   * Detects hook implementations in module/install/theme files.
   *
   * @param string $content
   *   File content.
   * @param string $relative_path
   *   Relative file path.
   * @param array<string, mixed> &$hooks
   *   Reference to hooks array.
   * @param array<string, mixed> &$preprocess
   *   Reference to preprocess array.
   */
  protected function detectHooks(string $content, string $relative_path, array &$hooks, array &$preprocess): void {
    // Get module/theme name from filename.
    $filename = basename($relative_path);
    $module_name = (string) preg_replace('/\.(module|install|theme)$/', '', $filename);

    // Pattern to find function definitions.
    $pattern = '/^\s*function\s+(' . preg_quote($module_name, '/') . '_\w+)\s*\(/m';

    if (preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE)) {
      foreach ($matches[1] as $match) {
        $function_name = $match[0];
        $position = $match[1];
        $line = substr_count(substr($content, 0, $position), "\n") + 1;

        // Check if it's a preprocess function.
        if (preg_match('/^' . preg_quote($module_name, '/') . '_preprocess_(.+)$/', $function_name, $preprocess_match)) {
          $hook_name = 'preprocess_' . $preprocess_match[1];
          if (!isset($preprocess[$hook_name])) {
            $preprocess[$hook_name] = [
              'hook' => $hook_name,
              'description' => $this->plainText($this->t('Preprocess for @hook', ['@hook' => $preprocess_match[1]])),
              'locations' => [],
            ];
          }
          $preprocess[$hook_name]['locations'][] = [
            'file' => $relative_path,
            'line' => $line,
            'function' => $function_name,
          ];
        }
        // Check if it's a hook implementation.
        elseif (preg_match('/^' . preg_quote($module_name, '/') . '_(.+)$/', $function_name, $hook_match)) {
          $potential_hook = $hook_match[1];
          // Skip internal functions (starting with underscore
          // after module name).
          if (!str_starts_with($potential_hook, '_')) {
            $hook_name = 'hook_' . $potential_hook;
            if (!isset($hooks[$hook_name])) {
              $hooks[$hook_name] = [
                'hook' => $hook_name,
                'description' => $this->getHookDescription($potential_hook),
                'locations' => [],
              ];
            }
            $hooks[$hook_name]['locations'][] = [
              'file' => $relative_path,
              'line' => $line,
              'function' => $function_name,
            ];
          }
        }
      }
    }
  }

  /**
   * Gets a description for common hooks.
   *
   * @param string $hook_name
   *   The hook name (without hook_ prefix).
   *
   * @return string
   *   Description of the hook.
   */
  protected function getHookDescription(string $hook_name): string {
    $descriptions = [
      'form_alter' => $this->t('Alter any form'),
      'form_FORM_ID_alter' => $this->t('Alter specific form'),
      'entity_presave' => $this->t('Before entity save'),
      'entity_insert' => $this->t('After entity insert'),
      'entity_update' => $this->t('After entity update'),
      'entity_delete' => $this->t('After entity delete'),
      'entity_view' => $this->t('Alter entity view'),
      'node_presave' => $this->t('Before node save'),
      'node_insert' => $this->t('After node insert'),
      'node_update' => $this->t('After node update'),
      'node_delete' => $this->t('After node delete'),
      'user_login' => $this->t('User login event'),
      'user_logout' => $this->t('User logout event'),
      'cron' => $this->t('Cron task'),
      'theme' => $this->t('Theme hook definitions'),
      'install' => $this->t('Module install'),
      'uninstall' => $this->t('Module uninstall'),
      'requirements' => $this->t('Requirements check'),
      'schema' => $this->t('Database schema'),
      'update_N' => $this->t('Update hook'),
      'help' => $this->t('Help page'),
      'permission' => $this->t('Permission definitions'),
      'menu_links_discovered_alter' => $this->t('Alter menu links'),
      'library_info_alter' => $this->t('Alter libraries'),
      'page_attachments' => $this->t('Page attachments'),
      'page_attachments_alter' => $this->t('Alter page attachments'),
      'theme_suggestions_alter' => $this->t('Alter theme suggestions'),
      'views_data' => $this->t('Views data definitions'),
      'views_data_alter' => $this->t('Alter views data'),
      'query_alter' => $this->t('Alter database query'),
      'entity_type_alter' => $this->t('Alter entity types'),
      'field_widget_form_alter' => $this->t('Alter field widgets'),
      'tokens' => $this->t('Token definitions'),
      'token_info' => $this->t('Token info'),
    ];

    // Check for pattern matches.
    foreach ($descriptions as $pattern => $desc) {
      if ($hook_name === $pattern || preg_match('/^' . str_replace('_N', '_\d+', preg_quote($pattern, '/')) . '$/', $hook_name)) {
        return (string) $desc;
      }
    }

    // Check for common patterns.
    if (str_starts_with($hook_name, 'form_') && str_ends_with($hook_name, '_alter')) {
      return (string) $this->t('Form alter');
    }
    if (str_ends_with($hook_name, '_alter')) {
      return (string) $this->t('Alter hook');
    }
    if (str_starts_with($hook_name, 'preprocess_')) {
      return (string) $this->t('Preprocess');
    }

    return (string) $this->t('Hook implementation');
  }

  /**
   * Detects event subscriber implementations.
   *
   * @param string $content
   *   File content.
   * @param string $relative_path
   *   Relative file path.
   * @param array<string, array<string, mixed>> $event_subscribers
   *   Reference to event subscribers array.
   */
  protected function detectEventSubscribers(string $content, string $relative_path, array &$event_subscribers): void {
    // Check if class implements EventSubscriberInterface.
    if (!str_contains($content, 'EventSubscriberInterface')) {
      return;
    }

    // Find class name.
    if (preg_match('/class\s+(\w+)\s+.*implements\s+[^{]*EventSubscriberInterface/s', $content, $class_match)) {
      $class_name = $class_match[1];
      $class_line = substr_count(substr($content, 0, strpos($content, $class_match[0]) ?: 0), "\n") + 1;

      // Find getSubscribedEvents method.
      $events = [];
      if (preg_match('/function\s+getSubscribedEvents\s*\(\s*\)[^{]*\{([^}]+)\}/s', $content, $method_match)) {
        // Extract event names from the method.
        if (preg_match_all('/[\'"]([A-Za-z_:\\\\]+)[\'"]/', $method_match[1], $event_matches)) {
          $events = $event_matches[1];
        }
      }

      $event_subscribers[$class_name] = [
        'class' => $class_name,
        'file' => $relative_path,
        'line' => $class_line,
        'events' => $events,
      ];
    }
  }

  /**
   * Detects usage of global Drupal functions.
   *
   * @param string $content
   *   File content.
   * @param string $relative_path
   *   Relative file path.
   * @param array<string, string> $drupal_functions
   *   Map of function_name => description to detect.
   * @param array<string, array<string, mixed>> $global_functions
   *   Reference to results array keyed by function name.
   * @param array<int, array{0: int, 1: int}>|null $string_ranges
   *   Optional precomputed string/comment byte ranges for optimized lookup.
   */
  protected function detectGlobalFunctions(string $content, string $relative_path, array $drupal_functions, array &$global_functions, ?array $string_ranges = NULL): void {
    foreach ($drupal_functions as $func_name => $description) {
      // Pattern for function calls (not definitions or string literals).
      $pattern = '/\b' . preg_quote($func_name, '/') . '\s*\(/';

      if (preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as $match) {
          $position = $match[1];

          // Skip if this is inside a string literal.
          if ($string_ranges !== NULL && $this->isInsideStringOptimized($string_ranges, $position)) {
            continue;
          }

          // Get the line content before the match.
          $line_start = strrpos(substr($content, 0, $position), "\n");
          if ($line_start === FALSE) {
            $line_start = 0;
          }
          $line_content = substr($content, $line_start, $position - $line_start);

          // Skip if it's part of a comment.
          if (str_contains($line_content, '//') || preg_match('/^\s*\*/', $line_content)) {
            continue;
          }

          $line = substr_count(substr($content, 0, $position), "\n") + 1;

          if (!isset($global_functions[$func_name])) {
            $global_functions[$func_name] = [
              'function' => $func_name,
              'description' => $description,
              'is_deprecated' => str_contains(strtolower($description), 'deprecated'),
              'locations' => [],
            ];
          }
          $global_functions[$func_name]['locations'][] = [
            'file' => $relative_path,
            'line' => $line,
          ];
        }
      }
    }
  }

  /**
   * Finds all PHP files in a directory recursively.
   *
   * @param string $directory
   *   Base directory to search.
   * @param array<int, string> $exclude_patterns
   *   Array of patterns to exclude from results.
   *
   * @return array<int, string>
   *   Array of file paths.
   */
  protected function findPhpFiles(string $directory, array $exclude_patterns = []): array {
    $files = [];

    if (!is_dir($directory)) {
      return $files;
    }

    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
      if ($file->isFile()) {
        $extension = $file->getExtension();
        if (in_array($extension, ['php', 'module', 'inc', 'install', 'theme'], TRUE)) {
          $filepath = $file->getPathname();

          // Check if file matches any exclude pattern.
          if ($this->isExcludedPath($filepath, $file->getFilename(), $exclude_patterns)) {
            continue;
          }

          $files[] = $filepath;
        }
      }
    }

    return $files;
  }

  /**
   * Calculates scores for all factors.
   *
   * @param array<string, mixed> $phploc_results
   *   Phploc analysis results.
   * @param array<string, mixed> $antipattern_results
   *   Anti-pattern analysis results.
   * @param array<string, mixed> $hotspots
   *   Complexity hotspots.
   * @param array<string, mixed> $mi_hotspots
   *   Maintainability index hotspots.
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   Configuration object.
   *
   * @return array<string, mixed>
   *   Score data with overall and factors.
   */
  protected function calculateScores(array $phploc_results, array $antipattern_results, array $hotspots, array $mi_hotspots, $config): array {
    return [
      'factors' => [
        'cyclomatic_complexity' => $this->calculateCcnScoreFactor($hotspots),
        'maintainability_index' => $this->calculateMiScoreFactor($mi_hotspots),
        'anti_patterns' => $this->calculateAntiPatternScoreFactor($antipattern_results),
        'code_structure' => $this->calculateStructureScoreFactor($phploc_results),
      ],
    ];
  }

  /**
   * Calculates the maintainability index score factor.
   *
   * @param array<string, int> $mi_hotspots
   *   Maintainability hotspots with 'errors' and 'warnings' counts.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateMiScoreFactor(array $mi_hotspots): array {
    $errors = $mi_hotspots['errors'] ?? 0;
    $warnings = $mi_hotspots['warnings'] ?? 0;
    $score = max(0, 100 - ($errors * 15) - ($warnings * 5));
    $total = $errors + $warnings;

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['maintainability_index'],
      'label' => (string) $this->t('Maintainability Index'),
      'description' => $total === 0
        ? (string) $this->t('All functions have an acceptable maintainability index')
        : $this->plainText($this->t('@count function(s) with low maintainability', ['@count' => $total])),
    ];
  }

  /**
   * Calculates the cyclomatic complexity score factor.
   *
   * @param array<string, int> $hotspots
   *   Complexity hotspots data with 'errors' and 'warnings' counts.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateCcnScoreFactor(array $hotspots): array {
    $errors = $hotspots['errors'] ?? 0;
    $warnings = $hotspots['warnings'] ?? 0;
    $score = max(0, 100 - ($errors * 15) - ($warnings * 5));
    $total = $errors + $warnings;

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['cyclomatic_complexity'],
      'label' => (string) $this->t('Cyclomatic Complexity'),
      'description' => $total === 0
        ? (string) $this->t('All functions within acceptable complexity')
        : $this->plainText($this->t('@count function(s) with high complexity', ['@count' => $total])),
    ];
  }

  /**
   * Calculates the anti-patterns score factor.
   *
   * @param array<string, int> $antipattern_results
   *   Anti-pattern results with 'warnings' and 'notices' counts.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateAntiPatternScoreFactor(array $antipattern_results): array {
    $warnings = $antipattern_results['warnings'] ?? 0;
    $notices = $antipattern_results['notices'] ?? 0;
    $score = max(0, 100 - ($warnings * 3) - $notices);
    $total = $warnings + $notices;

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['anti_patterns'],
      'label' => (string) $this->t('Drupal Best Practices'),
      'description' => $total === 0
        ? (string) $this->t('No anti-patterns detected')
        : $this->plainText($this->t('@count anti-pattern(s) found', ['@count' => $total])),
    ];
  }

  /**
   * Calculates the code structure score factor.
   *
   * @param array<string, mixed> $phploc_results
   *   Phploc analysis results with 'metrics' key.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateStructureScoreFactor(array $phploc_results): array {
    $metrics = $this->extractStructureMetrics($phploc_results);
    $score = $this->computeStructureScore($metrics);

    $description = $score === 100
      ? (string) $this->t('Good code organization')
      : (string) $this->t('Structure could be improved');

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['code_structure'],
      'label' => (string) $this->t('Code Structure'),
      'description' => $description,
    ];
  }

  /**
   * Extracts structure-related metrics from phploc results.
   *
   * @param array<string, mixed> $phploc_results
   *   Phploc results with optional 'metrics' key.
   *
   * @return array{classes: int, functions: int, loc: int, cloc: int}
   *   Extracted metrics with defaults.
   */
  private function extractStructureMetrics(array $phploc_results): array {
    $metrics = $phploc_results['metrics'] ?? [];

    return [
      'classes' => $metrics['classes'] ?? 0,
      'functions' => $metrics['functions'] ?? 0,
      'loc' => $metrics['loc'] ?? 0,
      'cloc' => $metrics['cloc'] ?? 0,
    ];
  }

  /**
   * Computes the structure score based on extracted metrics.
   *
   * @param array{classes: int, functions: int, loc: int, cloc: int} $metrics
   *   Extracted structure metrics.
   *
   * @return int
   *   Score from 0 to 100.
   */
  private function computeStructureScore(array $metrics): int {
    $score = 100;

    if ($metrics['classes'] === 0 && $metrics['functions'] > 10) {
      $score -= 20;
    }

    if ($metrics['loc'] > 0 && ($metrics['cloc'] / $metrics['loc']) < 0.05) {
      $score -= 10;
    }

    return max(0, $score);
  }

  /**
   * Builds empty results when no paths to analyze.
   *
   * @return array<string, mixed>
   *   Empty results structure.
   */
  protected function buildEmptyResults(): array {
    $message = (string) $this->t('No custom modules or themes found to analyze.');

    return [
      '_files' => [
        'overview' => $this->createResult([], 0, 0, 0),
        'complexity_hotspots' => $this->createResult([], 0, 0, 0),
        'maintainability_index' => $this->createResult([], 0, 0, 0),
        'anti_patterns' => $this->createResult([], 0, 0, 0),
        'code_metrics' => $this->createResult([], 0, 0, 0),
      ],
      'score' => [
        'factors' => [
          'cyclomatic_complexity' => [
            'score' => 100,
            'weight' => self::SCORE_WEIGHTS['cyclomatic_complexity'],
            'label' => (string) $this->t('Cyclomatic Complexity'),
            'description' => $message,
          ],
          'maintainability_index' => [
            'score' => 100,
            'weight' => self::SCORE_WEIGHTS['maintainability_index'],
            'label' => (string) $this->t('Maintainability Index'),
            'description' => $message,
          ],
          'anti_patterns' => [
            'score' => 100,
            'weight' => self::SCORE_WEIGHTS['anti_patterns'],
            'label' => (string) $this->t('Drupal Best Practices'),
            'description' => $message,
          ],
          'code_structure' => [
            'score' => 100,
            'weight' => self::SCORE_WEIGHTS['code_structure'],
            'label' => (string) $this->t('Code Structure'),
            'description' => $message,
          ],
        ],
      ],
      'phploc' => ['error' => $message],
      'antipatterns' => [],
      'hotspots' => [],
      'paths_analyzed' => [],
    ];
  }

  /**
   * Assesses LOC value.
   *
   * @param int|float $loc
   *   Lines of code.
   *
   * @return string
   *   Assessment text.
   */
  protected function assessLoc(int|float $loc): string {
    if ($loc < 1000) {
      return (string) $this->t('Small codebase');
    }
    elseif ($loc < 10000) {
      return (string) $this->t('Medium codebase');
    }
    elseif ($loc < 50000) {
      return (string) $this->t('Large codebase');
    }
    else {
      return (string) $this->t('Very large codebase');
    }
  }

  /**
   * Assesses CCN value.
   *
   * @param float $ccn
   *   Average cyclomatic complexity.
   *
   * @return array{label: string, severity: string|null}
   *   Assessment with label and severity.
   */
  protected function assessCcn(float $ccn): array {
    if ($ccn <= 4) {
      return [
        'label' => (string) $this->t('Excellent - Low complexity'),
        'severity' => NULL,
      ];
    }
    elseif ($ccn <= 7) {
      return [
        'label' => (string) $this->t('Good - Moderate complexity'),
        'severity' => NULL,
      ];
    }
    elseif ($ccn <= 10) {
      return [
        'label' => (string) $this->t('Acceptable - Higher complexity'),
        'severity' => 'warning',
      ];
    }
    else {
      return [
        'label' => (string) $this->t('High - Consider refactoring'),
        'severity' => 'error',
      ];
    }
  }

  /**
   * Finds a binary in vendor/bin directories.
   *
   * @param string $name
   *   Binary name.
   *
   * @return string|null
   *   Path to binary or NULL if not found.
   */
  protected function findBinary(string $name): ?string {
    $paths = [
      DRUPAL_ROOT . '/../vendor/bin/' . $name,
      DRUPAL_ROOT . '/vendor/bin/' . $name,
      dirname(DRUPAL_ROOT) . '/vendor/bin/' . $name,
    ];

    foreach ($paths as $path) {
      if (file_exists($path) && is_executable($path)) {
        return $path;
      }
      // Also check without executable permission (Windows).
      if (file_exists($path)) {
        return $path;
      }
    }

    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'scope' => $this->buildScopeFormSection($config),
      'thresholds' => $this->buildThresholdsFormSection($config),
      'antipatterns' => $this->buildAntiPatternsFormSection($config),
      'display' => $this->buildDisplayFormSection($config),
    ];
  }

  /**
   * Builds the analysis scope form section.
   *
   * @param array<string, mixed> $config
   *   Current configuration values.
   *
   * @return array<string, mixed>
   *   Form section render array.
   */
  private function buildScopeFormSection(array $config): array {
    return [
      '#type' => 'details',
      '#title' => $this->t('Analysis Scope'),
      '#open' => TRUE,
      'paths_info' => [
        '#type' => 'item',
        '#markup' => $this->t('Paths to analyze and exclude patterns are configured in the <a href=":url">main audit settings</a> (scan_directories and exclude_patterns).', [
          ':url' => Url::fromRoute('audit.settings')->toString(),
        ]),
      ],
    ];
  }

  /**
   * Builds the complexity thresholds form section.
   *
   * @param array<string, mixed> $config
   *   Current configuration values.
   *
   * @return array<string, mixed>
   *   Form section render array.
   */
  private function buildThresholdsFormSection(array $config): array {
    return [
      '#type' => 'details',
      '#title' => $this->t('Complexity Thresholds'),
      '#open' => FALSE,
      'ccn_warning_threshold' => [
        '#type' => 'number',
        '#title' => $this->t('CCN warning threshold'),
        '#description' => $this->t('Functions with cyclomatic complexity above this value will generate warnings. <strong>Recommended: 10</strong>'),
        '#default_value' => $config['ccn_warning_threshold'] ?? self::DEFAULT_CCN_WARNING,
        '#min' => 1,
        '#max' => 50,
      ],
      'ccn_error_threshold' => [
        '#type' => 'number',
        '#title' => $this->t('CCN error threshold'),
        '#description' => $this->t('Functions with cyclomatic complexity above this value will generate errors. <strong>Recommended: 20</strong>'),
        '#default_value' => $config['ccn_error_threshold'] ?? self::DEFAULT_CCN_ERROR,
        '#min' => 1,
        '#max' => 100,
      ],
      'mi_warning_threshold' => [
        '#type' => 'number',
        '#title' => $this->t('Maintainability index warning threshold'),
        '#description' => $this->t('Functions with a maintainability index below this value will generate warnings. The index is on a 0-100 scale (higher is better) and combines the Halstead volume, lines of code and cyclomatic complexity of each function. <strong>Recommended: 40</strong>'),
        '#default_value' => $config['mi_warning_threshold'] ?? self::DEFAULT_MI_WARNING,
        '#min' => 0,
        '#max' => 100,
      ],
      'mi_error_threshold' => [
        '#type' => 'number',
        '#title' => $this->t('Maintainability index error threshold'),
        '#description' => $this->t('Functions with a maintainability index below this value will generate errors. Same 0-100 scale as the warning threshold (Halstead volume, lines of code and cyclomatic complexity). <strong>Recommended: 20</strong>'),
        '#default_value' => $config['mi_error_threshold'] ?? self::DEFAULT_MI_ERROR,
        '#min' => 0,
        '#max' => 100,
      ],
      'deep_array_threshold' => [
        '#type' => 'number',
        '#title' => $this->t('Deep array threshold'),
        '#description' => $this->t('Arrays nested deeper than this level will be flagged. Recommended: 5 (Drupal render arrays commonly use 3-4 levels, so 5 avoids false positives).'),
        '#default_value' => $config['deep_array_threshold'] ?? self::DEFAULT_DEEP_ARRAY_THRESHOLD,
        '#min' => 2,
        '#max' => 10,
      ],
    ];
  }

  /**
   * Builds the anti-pattern detection form section.
   *
   * @param array<string, mixed> $config
   *   Current configuration values.
   *
   * @return array<string, mixed>
   *   Form section render array.
   */
  private function buildAntiPatternsFormSection(array $config): array {
    return [
      '#type' => 'details',
      '#title' => $this->t('Anti-Pattern Detection'),
      '#open' => FALSE,
      'detect_service_locators' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Detect service locators'),
        '#description' => $this->t('Flag usage of \\Drupal::service() and similar static calls. Use dependency injection instead.'),
        '#default_value' => $config['detect_service_locators'] ?? TRUE,
      ],
      'allow_service_locators_in_procedural' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Allow service locators in procedural files'),
        '#description' => $this->t('When enabled, \\Drupal:: calls in .module, .install, .theme, .inc, .profile, .deploy.php, and .post_update.php files will not be flagged. These files often cannot use dependency injection.'),
        '#default_value' => $config['allow_service_locators_in_procedural'] ?? TRUE,
      ],
      'detect_deep_arrays' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Detect deep array nesting'),
        '#description' => $this->t('Flag arrays with excessive nesting levels.'),
        '#default_value' => $config['detect_deep_arrays'] ?? TRUE,
      ],
      'detect_hardcoded_ids' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Detect hardcoded entity IDs'),
        '#description' => $this->t('Flag hardcoded numeric IDs in entity load calls.'),
        '#default_value' => $config['detect_hardcoded_ids'] ?? TRUE,
      ],
      'detect_direct_queries' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Detect direct database queries'),
        '#description' => $this->t('Flag usage of deprecated db_query() and similar functions.'),
        '#default_value' => $config['detect_direct_queries'] ?? TRUE,
      ],
      'detect_magic_render_keys' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Detect dynamic low-level render keys'),
        '#description' => $this->t('Flag dynamic values assigned to #markup or #children. Use #theme or #type with a template instead.'),
        '#default_value' => $config['detect_magic_render_keys'] ?? TRUE,
      ],
      'detect_global_variables' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Detect global variables'),
        '#description' => $this->t('Flag usage of the global keyword. Inject the needed service or value instead.'),
        '#default_value' => $config['detect_global_variables'] ?? TRUE,
      ],
      'detect_error_suppression' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Detect error suppression'),
        '#description' => $this->t('Flag function calls silenced with the @ operator (trigger_error() is allowed).'),
        '#default_value' => $config['detect_error_suppression'] ?? TRUE,
      ],
    ];
  }

  /**
   * Builds the display settings form section.
   *
   * @param array<string, mixed> $config
   *   Current configuration values.
   *
   * @return array<string, mixed>
   *   Form section render array.
   */
  private function buildDisplayFormSection(array $config): array {
    return [
      '#type' => 'details',
      '#title' => $this->t('Display Settings'),
      '#open' => FALSE,
      'max_hotspots_display' => [
        '#type' => 'number',
        '#title' => $this->t('Maximum hotspots to display'),
        '#description' => $this->t('Limit the number of complexity hotspots shown. <strong>Recommended: 20</strong>'),
        '#default_value' => $config['max_hotspots_display'] ?? self::DEFAULT_MAX_HOTSPOTS,
        '#min' => 5,
        '#max' => 100,
      ],
      'timeout_info' => [
        '#type' => 'item',
        '#markup' => $this->t('Execution timeout is configured globally in the <a href=":url">main audit settings</a>.', [
          ':url' => Url::fromRoute('audit.settings')->toString(),
        ]),
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    // Exclude informational form items that should not be persisted to config.
    // The 'paths_info' and 'timeout_info' elements are #type => item used to
    // display messages linking to the main audit settings.
    if (in_array($key, ['paths_info', 'timeout_info'], TRUE)) {
      return NULL;
    }

    return $value;
  }

}
