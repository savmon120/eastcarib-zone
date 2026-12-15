<?php

declare(strict_types=1);

namespace Drupal\audit_phpstan\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\StaticAnalysis\PhpstanSupportTrait;
use Drupal\audit\StaticAnalysis\ProjectFileLocatorTrait;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs PHPStan static analysis.
 */
#[AuditAnalyzer(
  id: 'phpstan',
  label: new TranslatableMarkup('PHPStan Analysis'),
  description: new TranslatableMarkup('Runs PHPStan static analysis to detect potential bugs and type errors.'),
  menu_title: new TranslatableMarkup('PHPStan'),
  output_directory: 'phpstan',
  weight: 2,
)]
class PhpstanAnalyzer extends AuditAnalyzerBase {

  use PhpstanSupportTrait;
  use ProjectFileLocatorTrait;

  /**
   * Score weights for different factors.
   *
   * Weights sum to 100 and reflect relative importance:
   * - Type errors are the most critical (incorrect code behavior)
   * - Undefined issues indicate missing code/typos.
   *
   * Each factor has a corresponding visible section in getAuditChecks().
   */
  protected const SCORE_WEIGHTS = [
    'type_errors' => 70,
    'undefined_issues' => 30,
  ];

  /**
   * Penalty multiplier applied to issue percentage.
   *
   * With multiplier 2.5:
   * - 4% issues → score 90
   * - 10% issues → score 75
   * - 20% issues → score 50
   * - 40%+ issues → score 0
   */
  protected const PENALTY_MULTIPLIER = 2.5;

  /**
   * Default PHPStan level.
   */
  protected const DEFAULT_LEVEL = 5;

  /**
   * Default max errors to display.
   */
  protected const DEFAULT_MAX_ERRORS = 500;

  /**
   * PHPStan level descriptions.
   */
  protected const LEVEL_DESCRIPTIONS = [
    0 => 'Basic checks, unknown types, undefined variables',
    1 => 'Possibly undefined variables, dead code checks',
    2 => 'Unknown methods, validates @var annotations',
    3 => 'Return types, assigned types validation',
    4 => 'Type hints, dead catch analysis',
    5 => 'Argument types validation (recommended starting point)',
    6 => 'Reports missing type hints',
    7 => 'Union types checked',
    8 => 'Nullable types must be null-checked',
    9 => 'Full strictness, mixed type rules',
    10 => 'Bleeding edge (max experimental)',
  ];

  /**
   * Required packages for full Drupal support.
   */
  protected const REQUIRED_PACKAGES = [
    'phpstan/phpstan' => 'Core PHPStan tool',
    'phpstan/extension-installer' => 'Auto-discovers PHPStan extensions',
    'mglaman/phpstan-drupal' => 'Drupal-specific rules and type coverage',
  ];

  /**
   * Candidate filenames for the project-level PHPStan configuration.
   */
  protected const PROJECT_CONFIG_CANDIDATES = ['phpstan.neon', 'phpstan.neon.dist'];

  /**
   * Candidate filenames for the project-level PHPStan baseline.
   */
  protected const PROJECT_BASELINE_CANDIDATES = ['phpstan-baseline.neon'];

  /**
   * Baseline entries above this count are flagged as accumulated debt.
   */
  protected const BASELINE_WARNING_THRESHOLD = 50;

  /**
   * The logger channel factory.
   */
  protected LoggerChannelFactoryInterface $loggerFactory;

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
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->loggerFactory = $container->get('logger.factory');
    $app_root = $container->getParameter('app.root');
    $instance->appRoot = is_string($app_root) ? $app_root : '';
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    $form = [];
    $form['basic'] = $this->buildBasicSettingsForm($config);
    $form['ignore_options'] = $this->buildIgnoreOptionsForm($config);
    $form['entity_mapping'] = $this->buildEntityMappingForm($config);
    $form['advanced'] = $this->buildAdvancedSettingsForm($config);

    return $form;
  }

  /**
   * Builds the basic settings section of the configuration form.
   *
   * @param array<string, mixed> $config
   *   The plugin configuration.
   *
   * @return array<string, mixed>
   *   The form element array.
   */
  private function buildBasicSettingsForm(array $config): array {
    $level_options = $this->buildLevelOptions();

    $section = [
      '#type' => 'details',
      '#title' => $this->t('Basic Settings'),
      '#open' => TRUE,
    ];

    $section['level'] = [
      '#type' => 'select',
      '#title' => $this->t('Analysis level'),
      '#description' => $this->t('PHPStan strictness level (0-10). <strong>Recommended: Level 5</strong> for most Drupal projects. Higher levels detect more issues but may report false positives. Start with level 5 and increase gradually as you fix errors.'),
      '#options' => $level_options,
      '#default_value' => $config['level'] ?? self::DEFAULT_LEVEL,
    ];

    $section['memory_limit'] = [
      '#type' => 'select',
      '#title' => $this->t('Memory limit'),
      '#description' => $this->t('Maximum memory PHPStan can use during analysis. Increase this if you get "out of memory" errors. <strong>Recommended: 512M</strong> for most projects, 1G for large codebases.'),
      '#options' => [
        '256M' => $this->t('256 MB'),
        '512M' => $this->t('512 MB (@recommended)', ['@recommended' => $this->t('recommended')]),
        '1G' => $this->t('1 GB'),
        '2G' => $this->t('2 GB'),
      ],
      '#default_value' => $config['memory_limit'] ?? '512M',
    ];

    $section['max_errors_display'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum errors to display'),
      '#description' => $this->t('Limit the number of errors shown in the detailed results. Set a lower value for faster page loading if you have many errors.'),
      '#default_value' => $config['max_errors_display'] ?? self::DEFAULT_MAX_ERRORS,
      '#min' => 10,
      '#max' => 2000,
    ];

    return $section;
  }

  /**
   * Builds level options for the select field.
   *
   * @return array<int, string>
   *   The level options keyed by level number.
   */
  private function buildLevelOptions(): array {
    $level_options = [];
    foreach (self::LEVEL_DESCRIPTIONS as $level => $description) {
      $label = $level;
      if ($level === 5) {
        $label .= ' (' . $this->t('recommended') . ')';
      }
      elseif ($level === 10) {
        $label .= ' (max)';
      }
      $level_options[$level] = $label . ' - ' . $description;
    }
    return $level_options;
  }

  /**
   * Builds the ignore options section of the configuration form.
   *
   * @param array<string, mixed> $config
   *   The plugin configuration.
   *
   * @return array<string, mixed>
   *   The form element array.
   */
  private function buildIgnoreOptionsForm(array $config): array {
    $section = [
      '#type' => 'details',
      '#title' => $this->t('Ignore Options'),
      '#description' => $this->t('By default, all recommended analysis features are enabled. Check the options below to <strong>disable</strong> specific features.'),
      '#open' => FALSE,
    ];

    $section['skip_phpdoc_types'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Skip PHPDoc type inference'),
      '#description' => $this->t('Check this to <strong>ignore</strong> @var, @param, and @return annotations. <em>Not recommended</em> - Drupal APIs rely heavily on PHPDoc for type information.'),
      '#default_value' => $config['skip_phpdoc_types'] ?? FALSE,
    ];

    $section['skip_entity_mapping'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Skip entity type mapping'),
      '#description' => $this->t('Check this to <strong>disable</strong> Drupal entity type mapping. <em>Not recommended</em> - entity mapping reduces false positives when working with entities.'),
      '#default_value' => $config['skip_entity_mapping'] ?? FALSE,
    ];

    return $section;
  }

  /**
   * Builds the entity mapping section of the configuration form.
   *
   * @param array<string, mixed> $config
   *   The plugin configuration.
   *
   * @return array<string, mixed>
   *   The form element array.
   */
  private function buildEntityMappingForm(array $config): array {
    $section = [
      '#type' => 'details',
      '#title' => $this->t('Entity Type Mapping (Auto-detected)'),
      '#description' => $this->t('Entity type mappings are automatically detected based on installed modules. PHPStan will use these mappings to better understand your Drupal code.'),
      '#open' => FALSE,
      '#states' => [
        'visible' => [
          ':input[name="audit_phpstan[ignore_options][skip_entity_mapping]"]' => ['checked' => FALSE],
        ],
      ],
    ];

    $entity_type_info = $this->detectAvailableEntityTypes();
    $active_types = array_filter($entity_type_info['details'], fn(array $info): bool => $info['active']);
    $inactive_types = array_filter($entity_type_info['details'], fn(array $info): bool => !$info['active']);

    if (!empty($active_types)) {
      $section['active_types'] = $this->buildActiveEntityTypesTable($active_types);
    }

    if (!empty($inactive_types)) {
      $section['inactive_info'] = $this->buildInactiveEntityTypesInfo($inactive_types);
    }

    $section['custom_entity_mapping'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Custom entity mappings'),
      '#description' => $this->ui->explanation([
        'text' => $this->t('Add mappings for custom entity types not listed above. Format: one mapping per line as <code>entity_type_id: Full\\Class\\Name</code>.'),
        'example' => 'my_custom_entity: Drupal\\my_module\\Entity\\MyCustomEntity',
      ]),
      '#default_value' => $config['custom_entity_mapping'] ?? '',
      '#rows' => 3,
    ];

    return $section;
  }

  /**
   * Builds the active entity types table.
   *
   * @param array<string, array<string, mixed>> $active_types
   *   The active entity type details keyed by type ID.
   *
   * @return array<string, mixed>
   *   The table render array.
   */
  private function buildActiveEntityTypesTable(array $active_types): array {
    $rows = [];
    foreach ($active_types as $type_id => $info) {
      $rows[] = [
        'data' => [
          ['data' => $type_id, 'class' => ['audit-entity-type-id']],
          ['data' => $info['label']],
          ['data' => $info['module']],
          ['data' => ['#markup' => '<span class="color-success">✓ ' . $this->t('Active') . '</span>']],
        ],
      ];
    }

    return [
      '#type' => 'table',
      '#caption' => $this->t('Active Entity Type Mappings'),
      '#header' => [
        $this->t('Entity Type'),
        $this->t('Label'),
        $this->t('Module'),
        $this->t('Status'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No active entity types detected.'),
      '#attributes' => ['class' => ['audit-entity-mapping-table']],
    ];
  }

  /**
   * Builds the inactive entity types information.
   *
   * @param array<string, array<string, mixed>> $inactive_types
   *   The inactive entity type details keyed by type ID.
   *
   * @return array<string, mixed>
   *   The container render array.
   */
  private function buildInactiveEntityTypesInfo(array $inactive_types): array {
    $inactive_list = [];
    foreach ($inactive_types as $info) {
      $inactive_list[] = $info['label'] . ' (' . $info['module'] . ')';
    }

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-inactive-types']],
      'label' => [
        '#markup' => '<p><strong>' . $this->t('Not installed:') . '</strong> ' .
        implode(', ', $inactive_list) . '</p>',
      ],
      'note' => [
        '#markup' => '<p class="description">' .
        $this->t('These entity types will be automatically mapped when their modules are installed.') .
        '</p>',
      ],
    ];
  }

  /**
   * Builds the advanced settings section of the configuration form.
   *
   * @param array<string, mixed> $config
   *   The plugin configuration.
   *
   * @return array<string, mixed>
   *   The form element array.
   */
  private function buildAdvancedSettingsForm(array $config): array {
    $section = [
      '#type' => 'details',
      '#title' => $this->t('Advanced Settings'),
      '#open' => FALSE,
    ];

    $section['respect_project_config'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Use the PHPStan configuration of each module and theme'),
      '#description' => $this->t('Modules and themes that ship a phpstan.neon or phpstan.neon.dist (as drupal.org GitLab CI uses) are analyzed with it: its level, excludes, ignored errors and baseline. The rest of the code uses the settings of this form.'),
      '#default_value' => $config['respect_project_config'] ?? TRUE,
    ];

    $section['report_unmatched_ignored_errors'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Report unmatched ignored errors'),
      '#description' => $this->t('When enabled, PHPStan will report if any ignored error patterns no longer match any errors. Useful to keep your ignored errors list clean.'),
      '#default_value' => $config['report_unmatched_ignored_errors'] ?? FALSE,
    ];

    $section['ignore_errors'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Error patterns to ignore'),
      '#description' => $this->ui->explanation([
        'text' => $this->t('Patterns of errors to ignore (one per line). Use regular expressions.'),
        'example' => '#Access to an undefined property Drupal\\\\Core\\\\Entity\\\\EntityInterface::\\$field_name#',
        ['text' => $this->t('This is useful for known false positives or errors you plan to fix later.')],
      ]),
      '#default_value' => $config['ignore_errors'] ?? '',
      '#rows' => 4,
    ];

    $section['excluded_paths_info'] = [
      '#type' => 'item',
      '#markup' => $this->t('Paths to exclude are configured globally in the <a href=":url">main audit settings</a> (exclude patterns). PHPStan uses the same exclude patterns as all other analyzers.', [
        ':url' => Url::fromRoute('audit.settings')->toString(),
      ]),
    ];

    return $section;
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    // Skip informational elements that should not be persisted to config.
    if ($key === 'excluded_paths_info') {
      return NULL;
    }

    return $value;
  }

  /**
   * {@inheritdoc}
   */
  public function checkRequirements(): array {
    $warnings = [];

    $phpstan_path = $this->findBinary('phpstan');

    // Don't show simple warning if PHPStan is not installed.
    // The detailed results page will show comprehensive installation
    // instructions instead.
    if (!$phpstan_path) {
      return $warnings;
    }

    // Only check for extensions if PHPStan is installed.
    $extensions = $this->detectInstalledExtensions();
    $missing = $extensions['missing'] ?? [];

    // Warn about missing recommended packages.
    if (!empty($missing)) {
      $missing_list = implode(', ', array_keys($missing));
      $warnings[] = (string) $this->t('Missing recommended packages: @packages. See the PHPStan audit results for installation instructions.', [
        '@packages' => $missing_list,
      ]);
    }

    return $warnings;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $result = $this->executeAnalysis();

    // The project-config section never depends on the phpstan binary, so it
    // is attached to every result variant (normal, not-installed, no-code).
    $result['_files']['project_config'] = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
      'data' => $this->detectProjectConfig(),
    ];

    return $result;
  }

  /**
   * Runs the PHPStan binary and assembles the execution results.
   *
   * @return array<string, mixed>
   *   The analysis result, without the project_config section.
   */
  private function executeAnalysis(): array {
    $phpstan_path = $this->findBinary('phpstan');

    if (!$phpstan_path) {
      return $this->createNotInstalledResult();
    }

    // Get configuration.
    $audit_config = $this->configFactory->get('audit.settings');
    $phpstan_config = $this->configFactory->get('audit_phpstan.settings');

    // Get paths from global audit configuration.
    $paths_to_analyze = $this->getScanDirectories($audit_config);
    $exclude_patterns = $this->getExcludePatterns();

    if (empty($paths_to_analyze)) {
      return $this->createNoCodeResult();
    }

    // Build full configuration array from form settings.
    $config = $this->buildPhpstanConfig($phpstan_config, $paths_to_analyze, $exclude_patterns);

    // Modules and themes that ship their own phpstan.neon are analyzed with
    // it (their level, excludes, ignores and baseline), the rest of the code
    // with the generated configuration.
    $extension_configs = ($phpstan_config->get('respect_project_config') ?? TRUE)
      ? $this->findExtensionConfigs($paths_to_analyze, $exclude_patterns)
      : [];
    $config['exclude_dirs'] = array_keys($extension_configs);

    // Run PHPStan analysis. A run that produced no report must not be read
    // as a run that found no errors.
    try {
      $analysis_result = $this->runPhpstan($phpstan_path, $config);
      foreach ($extension_configs as $directory => $neon_file) {
        $extension_result = $this->runPhpstan($phpstan_path, $config, $directory, $neon_file);
        foreach ($extension_result['errors_by_file'] as $file => $errors) {
          $analysis_result['errors_by_file'][$file] = array_merge($analysis_result['errors_by_file'][$file] ?? [], $errors);
        }
        $analysis_result['total_errors'] += $extension_result['total_errors'];
      }
    }
    catch (\RuntimeException $e) {
      $this->loggerFactory->get('audit_phpstan')->error('PHPStan analysis failed: @msg', ['@msg' => $e->getMessage()]);
      return $this->createAnalysisFailedResult($e->getMessage());
    }

    // Build all result items.
    $all_results = $this->buildResultItems($analysis_result);

    // Build categorized result files.
    $categorized_files = $this->buildCategorizedFiles($all_results);

    // Build statistics with categorized counts.
    $stats = $this->buildStats($analysis_result, $paths_to_analyze, $config['level'], $config['max_errors_display']);
    $this->enrichStatsWithCategoryCounts($stats, $categorized_files);

    // Calculate scores using categorized data.
    $scores = $this->calculateScores($stats);

    return $this->assembleAnalyzeResult($categorized_files, $all_results, $scores, $stats);
  }

  /**
   * Builds categorized result files for each issue type.
   *
   * @param array<int, array<string, mixed>> $all_results
   *   All result items from analysis.
   *
   * @return array<string, array<string, mixed>>
   *   Associative array with type_errors and undefined_errors file
   *   structures.
   */
  private function buildCategorizedFiles(array $all_results): array {
    $type_errors = [];
    $type_error_count = 0;
    $undefined = [];
    $undefined_count = 0;

    // Single pass: categorize each result item once instead of iterating
    // the full array three separate times.
    foreach ($all_results as $item) {
      // Only PHPStan errors are categorized, not the "no errors" item.
      if (($item['code'] ?? '') !== 'PHPSTAN_ERROR') {
        continue;
      }
      if ($this->isUndefinedError($item)) {
        $item['details']['category'] = 'best_practice';
        $undefined[] = $item;
        $undefined_count++;
      }
      else {
        // Type errors and every other error PHPStan reports (always-true
        // conditions, invalid comparisons, unsafe new static()...), so no
        // error is dropped.
        $item['details']['category'] = 'best_practice';
        $type_errors[] = $item;
        $type_error_count++;
      }
    }

    return [
      'type_errors' => $this->createResult($type_errors, $type_error_count, 0, 0),
      'undefined_errors' => $this->createResult($undefined, $undefined_count, 0, 0),
    ];
  }

  /**
   * Enriches stats array with categorized error counts.
   *
   * @param array<string, mixed> &$stats
   *   The stats array to enrich (modified by reference).
   * @param array<string, array<string, mixed>> $categorized_files
   *   The categorized file structures.
   */
  private function enrichStatsWithCategoryCounts(array &$stats, array $categorized_files): void {
    $stats['type_errors_count'] = $categorized_files['type_errors']['summary']['errors'] ?? 0;
    $stats['undefined_count'] = $categorized_files['undefined_errors']['summary']['errors'] ?? 0;
  }

  /**
   * Assembles the final analyze() return structure.
   *
   * Note: all_errors is placed outside _files to avoid double-counting
   * in AuditRunner::normalizeResults(), which iterates all _files entries
   * to calculate the global summary. The categorized sections
   * (type_errors, undefined_errors) already contain
   * all the results split by category.
   *
   * @param array<string, array<string, mixed>> $categorized_files
   *   The categorized file structures.
   * @param array<int, array<string, mixed>> $all_results
   *   All result items.
   * @param array<string, mixed> $scores
   *   Calculated scores.
   * @param array<string, mixed> $stats
   *   Statistics array.
   *
   * @return array<string, mixed>
   *   The structured analysis result.
   */
  private function assembleAnalyzeResult(array $categorized_files, array $all_results, array $scores, array $stats): array {
    return [
      '_files' => [
        'type_errors' => $categorized_files['type_errors'],
        'undefined_errors' => $categorized_files['undefined_errors'],
        'environment' => [
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
          'results' => [],
          'data' => $this->buildEnvironmentData($stats),
        ],
      ],
      'results' => $all_results,
      'score' => $scores,
      'stats' => $stats,
    ];
  }

  /**
   * Builds the environment data array from stats.
   *
   * @param array<string, mixed> $stats
   *   The statistics array.
   *
   * @return array<string, mixed>
   *   Environment data for the informational section.
   */
  private function buildEnvironmentData(array $stats): array {
    $environment = $stats['environment'] ?? [];
    return [
      'extensions' => $environment['extensions'] ?? [],
      'config' => $stats['config'] ?? [],
      'paths_analyzed' => $stats['paths_analyzed'] ?? [],
      'files_analyzed' => $stats['files_analyzed'] ?? 0,
    ];
  }

  /**
   * Checks if a result item represents an undefined error.
   *
   * @param array<string, mixed> $item
   *   The result item to check.
   *
   * @return bool
   *   TRUE if the item is an undefined error.
   */
  private function isUndefinedError(array $item): bool {
    $message = strtolower($item['details']['message'] ?? $item['message'] ?? '');
    $identifier = strtolower($item['details']['identifier'] ?? '');

    $undefined_patterns = ['undefined', 'unknown', 'does not exist', 'not found'];
    foreach ($undefined_patterns as $pattern) {
      if (str_contains($message, $pattern) || str_contains($identifier, $pattern)) {
        return TRUE;
      }
    }

    return str_contains($identifier, 'class.notFound');
  }

  /**
   * Builds PHPStan configuration from module settings.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $phpstan_config
   *   The PHPStan module configuration.
   * @param array<int, string> $paths
   *   Paths to analyze.
   * @param array<int, string> $exclude_patterns
   *   Global exclude patterns from audit.settings.
   *
   * @return array<string, mixed>
   *   Configuration array for PHPStan.
   */
  protected function buildPhpstanConfig($phpstan_config, array $paths, array $exclude_patterns = []): array {
    // Inverted logic: skip_* = TRUE means feature is DISABLED.
    // By default all skip_* are FALSE, so features are ENABLED.
    $skip_phpdoc_types = $phpstan_config->get('skip_phpdoc_types') ?? FALSE;
    $skip_entity_mapping = $phpstan_config->get('skip_entity_mapping') ?? FALSE;

    $config = [
      'level' => $phpstan_config->get('level') ?? self::DEFAULT_LEVEL,
      'memory_limit' => $phpstan_config->get('memory_limit') ?? '512M',
      'max_errors_display' => $phpstan_config->get('max_errors_display') ?? self::DEFAULT_MAX_ERRORS,
      'paths' => $paths,
      // Features enabled by default, disabled if skip_* is TRUE.
      'treat_phpdoc_types_as_certain' => !$skip_phpdoc_types,
      'report_unmatched_ignored_errors' => $phpstan_config->get('report_unmatched_ignored_errors') ?? FALSE,
      'ignore_errors' => [],
      'excluded_paths' => [],
      'exclude_patterns' => $exclude_patterns,
      'entity_mapping' => [],
    ];

    $config['ignore_errors'] = $this->parseIgnoreErrors($phpstan_config);
    $this->addOptionalModuleIgnorePatterns($config['ignore_errors']);

    // Excluded paths are now handled exclusively by global exclude_patterns.
    // The PHPStan-specific excluded_paths config has been removed to avoid
    // duplication with the main audit settings.
    // Build entity mapping only if not skipped.
    if (!$skip_entity_mapping) {
      $config['entity_mapping'] = $this->buildEntityMapping($phpstan_config);
    }

    return $config;
  }

  /**
   * Parses ignore error patterns from configuration.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $phpstan_config
   *   The PHPStan module configuration.
   *
   * @return array<int, string>
   *   Array of ignore error patterns.
   */
  private function parseIgnoreErrors($phpstan_config): array {
    $ignore_errors_raw = $phpstan_config->get('ignore_errors') ?? '';
    if (empty($ignore_errors_raw)) {
      return [];
    }
    return array_filter(array_map('trim', explode("\n", $ignore_errors_raw)));
  }

  /**
   * Adds ignore patterns for optional modules that are not installed.
   *
   * This prevents class.notFound errors for modules like search_api.
   *
   * @param array<int, string> &$ignore_errors
   *   The ignore errors array (passed by reference).
   */
  private function addOptionalModuleIgnorePatterns(array &$ignore_errors): void {
    $optional_module_patterns = [
      'search_api' => '#Drupal\\\\search_api\\\\#',
    ];
    foreach ($optional_module_patterns as $module => $pattern) {
      if (!$this->moduleHandler->moduleExists($module)) {
        $ignore_errors[] = $pattern;
      }
    }

    // Code that supports several core versions uses classes of newer ones:
    // attributes are never instantiated on older cores, and the other classes
    // are only used after a version check.
    $newer_classes = [
      'Drupal\Core\Hook\Attribute\Hook' => '#^Attribute class Drupal\\\\Core\\\\Hook\\\\Attribute\\\\\\w+ does not exist\\.$#',
      'Drupal\Core\Extension\Requirement\RequirementSeverity' => '#Drupal\\\\Core\\\\Extension\\\\Requirement\\\\RequirementSeverity#',
      'PHPUnit\Framework\Attributes\Group' => '#^Attribute class PHPUnit\\\\Framework\\\\Attributes\\\\\\w+ does not exist\\.$#',
    ];
    foreach ($newer_classes as $class => $pattern) {
      if (!class_exists($class)) {
        $ignore_errors[] = $pattern;
      }
    }
  }

  /**
   * Builds the entity mapping from auto-detection and custom config.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $phpstan_config
   *   The PHPStan module configuration.
   *
   * @return array<string, string>
   *   Entity type to class mapping.
   */
  private function buildEntityMapping($phpstan_config): array {
    // Auto-detect entity types from installed modules.
    $entity_type_info = $this->detectAvailableEntityTypes();
    $mapping = $entity_type_info['mappings'];

    // Parse custom entity mappings
    // (for custom entity types not auto-detected).
    $custom_mappings_raw = $phpstan_config->get('custom_entity_mapping') ?? '';
    if (empty($custom_mappings_raw)) {
      return $mapping;
    }

    $lines = array_filter(array_map('trim', explode("\n", $custom_mappings_raw)));
    foreach ($lines as $line) {
      if (!str_contains($line, ':')) {
        continue;
      }
      [$type, $class] = array_map('trim', explode(':', $line, 2));
      if (!empty($type) && !empty($class)) {
        $mapping[$type] = $class;
      }
    }

    return $mapping;
  }

  /**
   * Creates result when PHPStan is not installed.
   *
   * @return array<string, mixed>
   *   Result array.
   */
  protected function createNotInstalledResult(): array {
    $results = [];
    $results[] = $this->createResultItem(
      'error',
      'PHPSTAN_NOT_INSTALLED',
      (string) $this->t('PHPStan is not installed'),
      ['installation_instructions' => $this->getInstallationInstructions()]
    );

    return [
      '_files' => [
        'errors' => $this->createResult($results, 1, 0, 0),
        'environment' => [
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
          'results' => [],
          'data' => [
            'extensions' => ['installed' => [], 'missing' => self::REQUIRED_PACKAGES],
            'installation_instructions' => $this->getInstallationInstructions(),
          ],
        ],
      ],
      'score' => $this->createEmptyScores((string) $this->t('PHPStan not installed')),
      'stats' => [
        'available' => FALSE,
        'installation_instructions' => $this->getInstallationInstructions(),
      ],
    ];
  }

  /**
   * Creates result when PHPStan ran but did not produce a report.
   *
   * @param string $reason
   *   Why the analysis failed.
   *
   * @return array<string, mixed>
   *   Result array.
   */
  protected function createAnalysisFailedResult(string $reason): array {
    // Messages are plain text, escaped when rendered.
    $message = strtr((string) $this->t('The PHPStan analysis failed, so no errors could be counted: @reason'), ['@reason' => $reason]);

    return [
      '_files' => [
        'errors' => $this->createResult([$this->createResultItem('error', 'PHPSTAN_ANALYSIS_FAILED', $message, [])], 1, 0, 0),
        'environment' => [
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
          'results' => [],
          'data' => [],
        ],
      ],
      'score' => $this->createEmptyScores((string) $this->t('PHPStan analysis failed')),
      'stats' => [
        'available' => TRUE,
        'analysis_failed' => $reason,
      ],
    ];
  }

  /**
   * Creates result when no code is found.
   *
   * @return array<string, mixed>
   *   Result array.
   */
  protected function createNoCodeResult(): array {
    $results = [];
    $results[] = $this->createResultItem(
      'info',
      'NO_CUSTOM_CODE',
      (string) $this->t('No custom modules or themes found to analyze'),
      []
    );

    return [
      '_files' => [
        'errors' => $this->createResult($results, 0, 0, 0),
        'environment' => [
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
          'results' => [],
          'data' => [],
        ],
      ],
      'score' => $this->createPerfectScores(),
      'stats' => ['available' => TRUE, 'no_code' => TRUE],
    ];
  }

  /**
   * Detects the project-level PHPStan configuration and baseline.
   *
   * Reads the phpstan.neon committed to the repository (which this analyzer
   * does not use for execution) to report whether static analysis is
   * configured as a project quality gate, at which level, and how much debt
   * the baseline accumulates.
   *
   * @return array<string, mixed>
   *   Detection data with keys: config_file, level, baseline_file,
   *   baseline_entries. File paths are relative to the project root and NULL
   *   when not found.
   */
  protected function detectProjectConfig(): array {
    $data = [
      'config_file' => NULL,
      'level' => NULL,
      'baseline_file' => NULL,
      'baseline_entries' => 0,
    ];

    $config_path = $this->findProjectFile(self::PROJECT_CONFIG_CANDIDATES);
    if ($config_path !== NULL) {
      $data['config_file'] = $this->stripProjectRoot($config_path);
      $data['level'] = $this->parsePhpstanLevel($this->readProjectFile($config_path));
    }

    $baseline_path = $this->findProjectFile(self::PROJECT_BASELINE_CANDIDATES);
    if ($baseline_path !== NULL) {
      $data['baseline_file'] = $this->stripProjectRoot($baseline_path);
      $data['baseline_entries'] = $this->countBaselineEntries($this->readProjectFile($baseline_path));
    }

    return $data;
  }

  /**
   * Extracts the configured PHPStan level from a phpstan.neon body.
   *
   * @param string $neon
   *   The raw file contents.
   *
   * @return int|null
   *   The level, or NULL if not declared (PHPStan then defaults to 0).
   */
  protected function parsePhpstanLevel(string $neon): ?int {
    if (preg_match('/^\s*level:\s*(\d+)/m', $neon, $m) === 1) {
      return (int) $m[1];
    }
    return NULL;
  }

  /**
   * Counts the ignored-error entries in a phpstan-baseline.neon body.
   *
   * Baselines sum the per-message "count: N" lines; each represents one
   * silenced error, so the total is a technical-debt indicator.
   *
   * @param string $neon
   *   The raw file contents.
   *
   * @return int
   *   The total number of suppressed errors.
   */
  protected function countBaselineEntries(string $neon): int {
    if (preg_match_all('/^\s*count:\s*(\d+)/m', $neon, $m) > 0) {
      return array_sum(array_map('intval', $m[1]));
    }
    // Fallback for baselines without explicit counts: one per message entry.
    return (int) preg_match_all('/^\s*-\s*message:/m', $neon);
  }

  /**
   * Runs PHPStan analysis.
   *
   * @param string $phpstan_path
   *   Path to PHPStan binary.
   * @param array<string, mixed> $config
   *   Configuration array from buildPhpstanConfig().
   * @param string|null $directory
   *   The extension directory to analyze with its own configuration, or NULL
   *   for the generated configuration.
   * @param string|null $extension_neon
   *   The extension configuration file, with $directory.
   *
   * @return array<string, mixed>
   *   Analysis result with errors grouped by file.
   *
   * @throws \RuntimeException
   *   When the configuration cannot be written, or PHPStan times out or does
   *   not produce a JSON report (a configuration error, out of memory...).
   */
  protected function runPhpstan(string $phpstan_path, array $config, ?string $directory = NULL, ?string $extension_neon = NULL): array {
    $errors_by_file = [];
    $total_errors = 0;

    $neon_path = $this->writePhpstanConfigFile($config, $directory, $extension_neon);

    $command = [
      $phpstan_path,
      'analyse',
      '--configuration=' . $neon_path,
      '--error-format=json',
      '--no-progress',
      '--memory-limit=' . $config['memory_limit'],
    ];
    if ($directory !== NULL) {
      $command[] = $directory;
    }

    $output = $this->runPhpstanProcess($command);

    $this->parsePhpstanOutput($output, $errors_by_file, $total_errors);

    // Do NOT delete the NEON file: keeping it allows PHPStan to match
    // its result cache on subsequent runs. Stale files are harmless
    // (a few KB each) and naturally cleaned up on temporary file purges.
    return [
      'errors_by_file' => $errors_by_file,
      'total_errors' => $total_errors,
    ];
  }

  /**
   * Writes the NEON configuration for a PHPStan run and returns its path.
   *
   * @param array<string, mixed> $config
   *   Configuration array from buildPhpstanConfig().
   * @param string|null $directory
   *   The extension directory analyzed with its own configuration, or NULL.
   * @param string|null $extension_neon
   *   The extension configuration file, with $directory.
   *
   * @return string
   *   The absolute path of the NEON file.
   *
   * @throws \RuntimeException
   *   When the configuration file cannot be written.
   */
  private function writePhpstanConfigFile(array $config, ?string $directory, ?string $extension_neon): string {
    // Generate NEON configuration content.
    $neon_content = $extension_neon !== NULL && $directory !== NULL
      ? $this->generateExtensionNeonConfig($config, $directory, $extension_neon)
      : $this->generateNeonConfig($config);

    // Use a stable NEON file path based on content hash so PHPStan can
    // reuse its result cache across runs. A unique filename per config
    // (via uniqid()) was causing full re-analysis on every page load
    // (~30-70s) instead of a cached run (~1s).
    $neon_hash = substr(md5($neon_content), 0, 12);
    $neon_path = $this->getToolTempDirectory('phpstan') . '/config_' . $neon_hash . '.neon';

    // Only write the file if content changed (avoid touching mtime).
    if (!file_exists($neon_path) || file_get_contents($neon_path) !== $neon_content) {
      // audit-ignore-next-line: FILE_PUT_CONTENTS_VARIABLE -- hashed name.
      if (file_put_contents($neon_path, $neon_content) === FALSE) {
        throw new \RuntimeException(sprintf('Could not write the PHPStan configuration file %s.', $neon_path));
      }
    }

    return $neon_path;
  }

  /**
   * Runs the PHPStan process and returns its JSON report.
   *
   * @param list<string> $command
   *   The command line.
   *
   * @return string
   *   The JSON report printed by PHPStan.
   *
   * @throws \RuntimeException
   *   When PHPStan times out or does not produce a report.
   */
  private function runPhpstanProcess(array $command): string {
    $process = new Process($command);
    $global_timeout = (int) ($this->configFactory->get('audit.settings')->get('execution_timeout') ?? 60);
    $process->setTimeout($global_timeout);
    try {
      $process->run();
    }
    catch (ProcessTimedOutException) {
      throw new \RuntimeException(sprintf('PHPStan did not finish within %d seconds. Increase the execution timeout in the audit settings.', $global_timeout));
    }

    // PHPStan exits with code 1 when it finds errors, so the exit code alone
    // does not tell a failure apart; a missing JSON report does.
    $output = $process->getOutput();
    $report = json_decode($output, TRUE);
    if (!is_array($report) || !isset($report['totals'], $report['files'])) {
      $error_output = trim($process->getErrorOutput() ?: $output);
      throw new \RuntimeException(sprintf('PHPStan exited with code %d without producing a report: %s', (int) $process->getExitCode(), mb_substr($error_output, 0, 500)));
    }

    return $output;
  }

  /**
   * Generates NEON configuration content from config array.
   *
   * @param array<string, mixed> $config
   *   Configuration array.
   *
   * @return string
   *   NEON configuration content.
   */
  protected function generateNeonConfig(array $config): string {
    // Set a stable tmpDir so PHPStan reuses its result cache across runs.
    // Without this, different NEON file paths cause cache misses.
    $neon = "parameters:\n";
    $neon .= "    tmpDir: " . $this->neonString($this->getToolTempDirectory('phpstan') . '/cache') . "\n";
    $neon .= "    level: " . $config['level'] . "\n";

    // Paths to analyze.
    $neon .= $this->generateNeonListSection('paths', $config['paths']);

    // Build and write exclude paths.
    $exclude_items = $this->buildExcludeItems($config);
    if (!empty($exclude_items)) {
      $neon .= $this->generateNeonListSection('excludePaths', $exclude_items);
    }

    // PHPDoc settings: PHPStan's default is TRUE, so FALSE must be written.
    $neon .= "    treatPhpDocTypesAsCertain: " . ($config['treat_phpdoc_types_as_certain'] ? 'true' : 'false') . "\n";

    // Report unmatched ignored errors.
    $neon .= "    reportUnmatchedIgnoredErrors: " . ($config['report_unmatched_ignored_errors'] ? 'true' : 'false') . "\n";

    // Ignore errors.
    if (!empty($config['ignore_errors'])) {
      $neon .= "    ignoreErrors:\n";
      foreach ($config['ignore_errors'] as $pattern) {
        $neon .= "        - " . $this->neonString($pattern) . "\n";
      }
    }

    // Drupal extension configuration.
    $neon .= $this->generateNeonEntityMapping($config);

    return $neon;
  }

  /**
   * Finds the modules and themes that ship their own PHPStan configuration.
   *
   * @param array<int, string> $paths
   *   The scan directories.
   * @param array<int, string> $exclude_patterns
   *   Global exclude patterns from audit.settings.
   *
   * @return array<string, string>
   *   The configuration file (phpstan.neon or phpstan.neon.dist), keyed by
   *   the extension directory.
   */
  protected function findExtensionConfigs(array $paths, array $exclude_patterns): array {
    $configs = [];
    foreach ($paths as $path) {
      foreach (glob(rtrim($path, '/') . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
        if ($this->isExcludedPath($directory . '/', basename($directory), $exclude_patterns)) {
          continue;
        }
        foreach (self::PROJECT_CONFIG_CANDIDATES as $name) {
          if (is_file($directory . '/' . $name)) {
            $configs[$directory] = $directory . '/' . $name;
            break;
          }
        }
      }
    }
    return $configs;
  }

  /**
   * Generates the configuration that runs an extension's own phpstan.neon.
   *
   * The extension configuration decides the level, excludes, ignores and
   * baseline. The wrapper only adds its own result cache, the global
   * exclude patterns and the ignores for classes the installed core or
   * PHPUnit does not have.
   *
   * @param array<string, mixed> $config
   *   Configuration array.
   * @param string $directory
   *   The extension directory.
   * @param string $extension_neon
   *   The extension configuration file.
   *
   * @return string
   *   NEON configuration content.
   */
  protected function generateExtensionNeonConfig(array $config, string $directory, string $extension_neon): string {
    $extension_content = $this->readProjectFile($extension_neon);
    $neon = "includes:\n    - " . $this->neonString($extension_neon) . "\n";
    $neon .= "parameters:\n";
    // PHPStan keeps one result cache per tmpDir: a shared one would be
    // replaced by every run and the code fully analyzed again each time.
    $neon .= "    tmpDir: " . $this->neonString($this->getToolTempDirectory('phpstan') . '/cache/extensions/' . substr(md5($directory), 0, 12)) . "\n";
    $neon .= "    reportUnmatchedIgnoredErrors: false\n";
    if ($this->parsePhpstanLevel($extension_content) === NULL) {
      $neon .= "    level: " . $config['level'] . "\n";
    }
    // Lists are merged with the included file; a structured excludePaths
    // (analyse/analyseAndScan) cannot be merged with a list.
    if (!preg_match('/^\s*excludePaths:\s*\n\s+(analyse|analyseAndScan):/m', $extension_content)) {
      $exclude_items = $this->buildExcludeItems([
        'paths' => [$directory],
        'exclude_patterns' => $config['exclude_patterns'] ?? [],
      ]);
      if ($exclude_items !== []) {
        $neon .= $this->generateNeonListSection('excludePaths', $exclude_items);
      }
    }
    if (!empty($config['ignore_errors'])) {
      $neon .= "    ignoreErrors:\n";
      foreach ($config['ignore_errors'] as $pattern) {
        $neon .= "        - " . $this->neonString($pattern) . "\n";
      }
    }
    return $neon;
  }

  /**
   * Generates NEON entity mapping section.
   *
   * Note: phpstan-drupal 2.x expects entityMapping with 'class' subkey.
   * drupal_root is auto-discovered since phpstan-drupal 2.x,
   * so we don't set it.
   *
   * @param array<string, mixed> $config
   *   Configuration array with optional 'entity_mapping' key.
   *
   * @return string
   *   NEON formatted entity mapping section, or empty string.
   */
  private function generateNeonEntityMapping(array $config): string {
    if (empty($config['entity_mapping'])) {
      return '';
    }

    $neon = "    drupal:\n";
    $neon .= "        entityMapping:\n";
    foreach ($config['entity_mapping'] as $type => $class) {
      $neon .= "            " . $this->neonString((string) $type) . ":\n";
      $neon .= "                class: " . $this->neonString((string) $class) . "\n";
    }

    return $neon;
  }

  /**
   * Parses PHPStan JSON output.
   *
   * @param string $output
   *   JSON output from PHPStan.
   * @param array<string, array<int, array<string, mixed>>> &$errors_by_file
   *   Errors grouped by file (passed by reference).
   * @param int &$total_errors
   *   Total error count (passed by reference).
   */
  protected function parsePhpstanOutput(string $output, array &$errors_by_file, int &$total_errors): void {
    $phpstan_results = json_decode($output, TRUE);

    if (!$phpstan_results || !isset($phpstan_results['files'])) {
      return;
    }

    foreach ($phpstan_results['files'] as $file => $file_data) {
      $relative_file = str_replace(DRUPAL_ROOT . '/', '', (string) $file);

      foreach ($file_data['messages'] as $message) {
        // The Deprecations audit reports these; PHPStan still emits them.
        if ($this->isDeprecationMessage(strtolower((string) ($message['message'] ?? '')), strtolower((string) ($message['identifier'] ?? '')))) {
          continue;
        }
        $errors_by_file[$relative_file][] = $this->normalizePhpstanMessage($message);
        $total_errors++;
      }
    }
  }

  /**
   * Normalizes a PHPStan message into a standard error structure.
   *
   * @param array<string, mixed> $message
   *   The raw PHPStan message data.
   *
   * @return array<string, mixed>
   *   Normalized error array with line, message, identifier, and tip.
   */
  private function normalizePhpstanMessage(array $message): array {
    return [
      'line' => $message['line'] ?? 0,
      'message' => $message['message'] ?? '',
      'identifier' => $message['identifier'] ?? NULL,
      'tip' => $message['tip'] ?? NULL,
    ];
  }

  /**
   * Builds statistics array.
   *
   * @param array<string, mixed> $analysis_result
   *   Analysis result.
   * @param array<int, string> $paths_analyzed
   *   Paths that were analyzed.
   * @param int $level
   *   Analysis level used.
   * @param int $max_display
   *   Max errors to display.
   *
   * @return array<string, mixed>
   *   Statistics array.
   */
  protected function buildStats(array $analysis_result, array $paths_analyzed, int $level, int $max_display): array {
    $files_analyzed = $this->countFilesInPaths($paths_analyzed);

    // Detect environment info.
    $extensions = $this->detectInstalledExtensions();
    $drupal_check = $this->detectDrupalCheck();

    return [
      'available' => TRUE,
      'total_errors' => $analysis_result['total_errors'],
      'files_with_errors' => count($analysis_result['errors_by_file']),
      'files_analyzed' => $files_analyzed,
      'paths_analyzed' => $paths_analyzed,
      'errors_by_file' => $analysis_result['errors_by_file'],
      'config' => [
        'level' => $level,
        'level_description' => self::LEVEL_DESCRIPTIONS[$level] ?? '',
        'max_errors_display' => $max_display,
      ],
      'environment' => [
        'extensions' => $extensions,
        'drupal_check' => $drupal_check,
      ],
    ];
  }

  /**
   * Builds result items from analysis.
   *
   * @param array<string, mixed> $analysis_result
   *   Analysis result.
   *
   * @return array<int, array<string, mixed>>
   *   Array of result items.
   */
  protected function buildResultItems(array $analysis_result): array {
    $results = [];

    if (empty($analysis_result['errors_by_file'])) {
      $results[] = $this->createResultItem(
        'info',
        'PHPSTAN_NO_ERRORS',
        (string) $this->t('PHPStan analysis completed with no errors'),
        []
      );
      return $results;
    }

    foreach ($analysis_result['errors_by_file'] as $file => $errors) {
      foreach ($errors as $error) {
        $results[] = $this->createResultItem(
          'error',
          'PHPSTAN_ERROR',
          $this->truncateMessage($error['message'], 200),
          [
            'file' => $file,
            'line' => $error['line'],
            'message' => $error['message'],
            'identifier' => $error['identifier'],
            'tip' => $error['tip'],
            'code_context' => $this->extractCodeContext($file, $error['line']),
          ]
        );
      }
    }

    return $results;
  }

  /**
   * Extracts code context around a line.
   *
   * @param string $file
   *   Relative file path.
   * @param int $line
   *   Line number.
   * @param int $context_lines
   *   Number of lines before/after.
   *
   * @return array<string, mixed>
   *   Code context with lines and highlight info.
   */
  protected function extractCodeContext(string $file, int $line, int $context_lines = 2): array {
    $full_path = DRUPAL_ROOT . '/' . $file;

    if (!file_exists($full_path) || !is_readable($full_path)) {
      return [];
    }

    try {
      // Cache file contents to avoid re-reading the same file for every
      // error. Multiple errors in the same file reuse the cached lines.
      static $file_cache = [];
      if (!isset($file_cache[$full_path])) {
        $contents = file($full_path);
        if ($contents === FALSE) {
          return [];
        }
        $file_cache[$full_path] = $contents;
      }
      $file_contents = $file_cache[$full_path];

      $start_line = max(1, $line - $context_lines);
      $end_line = min(count($file_contents), $line + $context_lines);

      $lines = [];
      for ($i = $start_line; $i <= $end_line; $i++) {
        $lines[] = [
          'number' => $i,
          'content' => rtrim($file_contents[$i - 1] ?? ''),
          'is_highlight' => ($i === $line),
        ];
      }

      return [
        'lines' => $lines,
        'highlight_line' => $line,
      ];
    }
    catch (\Exception $e) {
      return [];
    }
  }

  /**
   * Truncates a message to a maximum length.
   *
   * @param string $message
   *   The message to truncate.
   * @param int $length
   *   Maximum length.
   *
   * @return string
   *   Truncated message.
   */
  protected function truncateMessage(string $message, int $length = 200): string {
    if (strlen($message) <= $length) {
      return $message;
    }
    return substr($message, 0, $length - 3) . '...';
  }

  /**
   * Gets fix suggestion for type errors.
   *
   * @param string $message
   *   The error message.
   * @param string $identifier
   *   The PHPStan rule identifier.
   *
   * @return string
   *   HTML fix suggestion.
   */
  protected function getTypeErrorFix(string $message, string $identifier): string {
    $message_lower = strtolower($message);

    if (str_contains($message_lower, 'expects') && str_contains($message_lower, 'given')) {
      return (string) $this->t('Check the argument type being passed. The function/method expects a different type than what is being provided. Add type casting or fix the value source.');
    }

    if (str_contains($message_lower, 'return type')) {
      return (string) $this->t('The method return type declaration does not match what is actually being returned. Either fix the return statement or update the return type hint.');
    }

    if (str_contains($message_lower, 'cannot be null')) {
      return (string) $this->t('A nullable value is being used where a non-null value is expected. Add a null check before using the value, or ensure the source never returns null.');
    }

    if (str_contains($message_lower, 'iterable')) {
      return (string) $this->t('The value is expected to be iterable (array/Traversable) but may not be. Ensure the value is an array or implement proper type checking.');
    }

    if (str_contains($identifier, 'missingType')) {
      return (string) $this->t('Add proper type hints to the function/method parameters and return types. This helps catch errors early and improves code documentation.');
    }

    return (string) $this->t('Review the types being used and ensure they match the expected signatures. Consider adding PHPDoc annotations or type hints for better type inference.');
  }

  /**
   * Gets tags for type errors based on message content.
   *
   * @param string $message
   *   The error message.
   * @param string $identifier
   *   The PHPStan rule identifier.
   *
   * @return array<int, string>
   *   Array of tags.
   */
  protected function getTypeErrorTags(string $message, string $identifier): array {
    $tags = ['phpstan', 'type-error'];
    $message_lower = strtolower($message);

    if (str_contains($message_lower, 'return')) {
      $tags[] = 'return-type';
    }
    if (str_contains($message_lower, 'argument') || str_contains($message_lower, 'parameter')) {
      $tags[] = 'argument';
    }
    if (str_contains($message_lower, 'null')) {
      $tags[] = 'nullable';
    }
    if (str_contains($identifier, 'missingType')) {
      $tags[] = 'missing-type';
    }

    return $tags;
  }

  /**
   * Gets fix suggestion for undefined reference errors.
   *
   * @param string $message
   *   The error message.
   * @param string $identifier
   *   The PHPStan rule identifier.
   *
   * @return string
   *   HTML fix suggestion.
   */
  protected function getUndefinedFix(string $message, string $identifier): string {
    $message_lower = strtolower($message);

    if (str_contains($message_lower, 'undefined method')) {
      return (string) $this->t('The method does not exist on this class. Check for typos in the method name, ensure the correct class is being used, or add the missing method.');
    }

    if (str_contains($message_lower, 'undefined variable')) {
      return (string) $this->t('This variable is used before being defined. Initialize the variable before using it, or check for typos in the variable name.');
    }

    if (str_contains($message_lower, 'undefined property')) {
      return (string) $this->t('This property does not exist on the class. Define the property, check for typos, or verify you are using the correct class.');
    }

    if (str_contains($message_lower, 'class') && str_contains($message_lower, 'not found')) {
      return (string) $this->t('The class could not be found. Check for typos, ensure the correct namespace, or verify the class file exists and is autoloaded.');
    }

    if (str_contains($message_lower, 'function') && str_contains($message_lower, 'not found')) {
      return (string) $this->t('The function does not exist. Check for typos in the function name or ensure the module/library providing it is enabled.');
    }

    if (str_contains($message_lower, 'constant')) {
      return (string) $this->t('This constant is not defined. Check for typos or ensure the module defining it is enabled.');
    }

    return (string) $this->t('The referenced code element does not exist. Check for typos, verify the namespace, and ensure all dependencies are properly installed.');
  }

  /**
   * Gets a generic/grouped label for type errors.
   *
   * @param string $message
   *   The error message.
   * @param string $identifier
   *   The PHPStan rule identifier.
   *
   * @return string
   *   Generic label for grouping in facets.
   */
  protected function getTypeErrorLabel(string $message, string $identifier): string {
    $message_lower = strtolower($message);
    $identifier_lower = strtolower($identifier);

    if ($this->isArgumentTypeMismatch($message_lower, $identifier_lower)) {
      return (string) $this->t('Argument type mismatch');
    }
    if ($this->isReturnTypeMismatch($message_lower, $identifier_lower)) {
      return (string) $this->t('Return type mismatch');
    }
    if ($this->isNullableTypeIssue($message_lower)) {
      return (string) $this->t('Nullable type issue');
    }
    if (str_contains($identifier_lower, 'missingtype')) {
      return (string) $this->t('Missing type hint');
    }
    if (str_contains($message_lower, 'property') && str_contains($message_lower, 'type')) {
      return (string) $this->t('Property type mismatch');
    }
    if (str_contains($message_lower, 'array') || str_contains($message_lower, 'iterable')) {
      return (string) $this->t('Array/iterable type issue');
    }

    return (string) $this->t('Type error');
  }

  /**
   * Checks if a message/identifier indicates an argument type mismatch.
   *
   * @param string $message_lower
   *   Lowercase message text.
   * @param string $identifier_lower
   *   Lowercase identifier text.
   *
   * @return bool
   *   TRUE if the error is an argument type mismatch.
   */
  private function isArgumentTypeMismatch(string $message_lower, string $identifier_lower): bool {
    return (str_contains($message_lower, 'expects') && str_contains($message_lower, 'given'))
      || str_contains($identifier_lower, 'argument');
  }

  /**
   * Checks if a message/identifier indicates a return type mismatch.
   *
   * @param string $message_lower
   *   Lowercase message text.
   * @param string $identifier_lower
   *   Lowercase identifier text.
   *
   * @return bool
   *   TRUE if the error is a return type mismatch.
   */
  private function isReturnTypeMismatch(string $message_lower, string $identifier_lower): bool {
    return str_contains($message_lower, 'return type')
      || str_contains($message_lower, 'should return')
      || str_contains($identifier_lower, 'return');
  }

  /**
   * Checks if a message indicates a nullable type issue.
   *
   * @param string $message_lower
   *   Lowercase message text.
   *
   * @return bool
   *   TRUE if the error is a nullable type issue.
   */
  private function isNullableTypeIssue(string $message_lower): bool {
    return str_contains($message_lower, 'cannot be null')
      || str_contains($message_lower, 'null given')
      || str_contains($message_lower, 'might be null');
  }

  /**
   * Gets a generic/grouped label for undefined reference errors.
   *
   * @param string $message
   *   The error message.
   *
   * @return string
   *   Generic label for grouping in facets.
   */
  protected function getUndefinedLabel(string $message): string {
    $message_lower = strtolower($message);

    $label = $this->matchUndefinedPattern($message_lower);
    if ($label !== NULL) {
      return $label;
    }

    $label = $this->matchNotFoundPattern($message_lower);
    if ($label !== NULL) {
      return $label;
    }

    if (str_contains($message_lower, 'unknown')) {
      return (string) $this->t('Unknown reference');
    }

    return (string) $this->t('Undefined reference');
  }

  /**
   * Matches undefined method/variable/property patterns.
   *
   * @param string $message_lower
   *   The lowercase error message.
   *
   * @return string|null
   *   The label if matched, NULL otherwise.
   */
  private function matchUndefinedPattern(string $message_lower): ?string {
    $patterns = [
      [['undefined method', 'call to undefined method'], (string) $this->t('Undefined method')],
      [['undefined variable', 'variable $'], (string) $this->t('Undefined variable')],
      [['undefined property', 'access to an undefined property'], (string) $this->t('Undefined property')],
    ];

    foreach ($patterns as [$search_terms, $label]) {
      foreach ($search_terms as $pattern) {
        if (str_contains($message_lower, $pattern)) {
          return $label;
        }
      }
    }

    return NULL;
  }

  /**
   * Matches "X not found" patterns.
   *
   * @param string $message_lower
   *   The lowercase error message.
   *
   * @return string|null
   *   The label if matched, NULL otherwise.
   */
  private function matchNotFoundPattern(string $message_lower): ?string {
    if (!str_contains($message_lower, 'not found')) {
      return NULL;
    }

    $type_labels = [
      'class' => (string) $this->t('Class not found'),
      'function' => (string) $this->t('Function not found'),
      'constant' => (string) $this->t('Constant not found'),
    ];

    foreach ($type_labels as $keyword => $label) {
      if (str_contains($message_lower, $keyword)) {
        return $label;
      }
    }

    return NULL;
  }

  /**
   * Counts files in paths.
   *
   * @param array<int, string> $paths
   *   Paths to count.
   *
   * @return int
   *   File count.
   */
  protected function countFilesInPaths(array $paths): int {
    $count = 0;
    $extensions = ['php', 'module', 'inc', 'install', 'theme', 'profile'];

    foreach ($paths as $path) {
      if (!is_dir($path)) {
        continue;
      }

      try {
        $iterator = new \RecursiveIteratorIterator(
          new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
          if ($file->isFile() && in_array($file->getExtension(), $extensions, TRUE)) {
            $count++;
          }
        }
      }
      catch (\Exception $e) {
        // Skip unreadable directories.
        continue;
      }
    }

    return $count;
  }

  /**
   * Detects available entity types and returns their PHPStan mappings.
   *
   * This method automatically detects which content entity types are available
   * in the current Drupal installation and returns their class mappings for
   * PHPStan configuration.
   *
   * @return array<string, array<string, mixed>>
   *   Array with 'mappings' (entity_type => class) and 'details' (full info).
   */
  protected function detectAvailableEntityTypes(): array {
    $mappings = [];
    $details = [];

    foreach ($this->getKnownEntityTypes() as $entity_type_id => $info) {
      $is_installed = $this->moduleHandler->moduleExists($info['module']);

      $details[$entity_type_id] = [
        'label' => $info['label'],
        'description' => $info['description'],
        'module' => $info['module'],
        'class' => $info['class'],
        'installed' => $is_installed,
      ];

      // Verify the entity type actually exists in the system and use the
      // actual class from its definition.
      $actual_class = $is_installed ? $this->findEntityTypeClass($entity_type_id) : NULL;
      if ($actual_class !== NULL) {
        $mappings[$entity_type_id] = $actual_class;
        $details[$entity_type_id]['class'] = $actual_class;
      }
      $details[$entity_type_id]['active'] = $actual_class !== NULL;
    }

    return [
      'mappings' => $mappings,
      'details' => $details,
    ];
  }

  /**
   * Finds the class of an installed entity type from its definition.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   *
   * @return string|null
   *   The class, or NULL when the entity type is not defined.
   */
  private function findEntityTypeClass(string $entity_type_id): ?string {
    try {
      $definition = $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
      return $definition ? $definition->getClass() : NULL;
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * Gets the known entity types with their expected classes and providers.
   *
   * @return array<string, array<string, string>>
   *   Class, provider module, label and description, keyed by entity type ID.
   */
  private function getKnownEntityTypes(): array {
    return [
      'node' => [
        'class' => 'Drupal\\node\\Entity\\Node',
        'module' => 'node',
        'label' => 'Node (Content)',
        'description' => 'Standard content entities like articles, pages, etc.',
      ],
      'user' => [
        'class' => 'Drupal\\user\\Entity\\User',
        'module' => 'user',
        'label' => 'User',
        'description' => 'User accounts and profiles.',
      ],
      'taxonomy_term' => [
        'class' => 'Drupal\\taxonomy\\Entity\\Term',
        'module' => 'taxonomy',
        'label' => 'Taxonomy Term',
        'description' => 'Vocabulary terms for categorization.',
      ],
      'file' => [
        'class' => 'Drupal\\file\\Entity\\File',
        'module' => 'file',
        'label' => 'File',
        'description' => 'Uploaded files and documents.',
      ],
      'media' => [
        'class' => 'Drupal\\media\\Entity\\Media',
        'module' => 'media',
        'label' => 'Media',
        'description' => 'Media entities (images, videos, documents).',
      ],
      'block_content' => [
        'class' => 'Drupal\\block_content\\Entity\\BlockContent',
        'module' => 'block_content',
        'label' => 'Block Content',
        'description' => 'Custom block content entities.',
      ],
      'menu_link_content' => [
        'class' => 'Drupal\\menu_link_content\\Entity\\MenuLinkContent',
        'module' => 'menu_link_content',
        'label' => 'Menu Link',
        'description' => 'Custom menu link entities.',
      ],
      'comment' => [
        'class' => 'Drupal\\comment\\Entity\\Comment',
        'module' => 'comment',
        'label' => 'Comment',
        'description' => 'Comment entities.',
      ],
      'paragraph' => [
        'class' => 'Drupal\\paragraphs\\Entity\\Paragraph',
        'module' => 'paragraphs',
        'label' => 'Paragraph',
        'description' => 'Paragraphs module entities for structured content.',
      ],
      'webform_submission' => [
        'class' => 'Drupal\\webform\\Entity\\WebformSubmission',
        'module' => 'webform',
        'label' => 'Webform Submission',
        'description' => 'Webform submission entities.',
      ],
      'commerce_product' => [
        'class' => 'Drupal\\commerce_product\\Entity\\Product',
        'module' => 'commerce_product',
        'label' => 'Commerce Product',
        'description' => 'Commerce product entities.',
      ],
      'commerce_order' => [
        'class' => 'Drupal\\commerce_order\\Entity\\Order',
        'module' => 'commerce_order',
        'label' => 'Commerce Order',
        'description' => 'Commerce order entities.',
      ],
    ];
  }

  /**
   * Creates empty scores.
   *
   * @param string $reason
   *   Reason for empty scores.
   *
   * @return array<string, mixed>
   *   Score data.
   */
  protected function createEmptyScores(string $reason = ''): array {
    $description = $reason ?: (string) $this->t('PHPStan not available');

    return [
      'overall' => 0,
      'factors' => [
        'type_errors' => [
          'score' => 0,
          'weight' => self::SCORE_WEIGHTS['type_errors'],
          'label' => (string) $this->t('Type Errors'),
          'description' => $description,
        ],
        'undefined_issues' => [
          'score' => 0,
          'weight' => self::SCORE_WEIGHTS['undefined_issues'],
          'label' => (string) $this->t('Undefined References'),
          'description' => $description,
        ],
      ],
    ];
  }

  /**
   * Creates perfect scores.
   *
   * @return array<string, mixed>
   *   Score data.
   */
  protected function createPerfectScores(): array {
    return [
      'overall' => 100,
      'factors' => [
        'type_errors' => [
          'score' => 100,
          'weight' => self::SCORE_WEIGHTS['type_errors'],
          'label' => (string) $this->t('Type Errors'),
          'description' => (string) $this->t('No custom code to analyze'),
        ],
        'undefined_issues' => [
          'score' => 100,
          'weight' => self::SCORE_WEIGHTS['undefined_issues'],
          'label' => (string) $this->t('Undefined References'),
          'description' => (string) $this->t('No custom code to analyze'),
        ],
      ],
    ];
  }

  /**
   * Calculates scores for all factors using volume-aware penalty scoring.
   *
   * Formula: score = 100 - (issue_percentage * PENALTY_MULTIPLIER)
   *
   * This considers the volume of files analyzed and applies a multiplier
   * to make issues more impactful than simple percentages.
   *
   * @param array<string, mixed> $stats
   *   Statistics array.
   *
   * @return array<string, mixed>
   *   Score data with overall and factors.
   */
  protected function calculateScores(array $stats): array {
    $files_analyzed = $stats['files_analyzed'] ?? 1;

    $factors = [
      'type_errors' => $this->calculateTypeErrorsFactor($stats['type_errors_count'] ?? 0, $files_analyzed),
      'undefined_issues' => $this->calculateUndefinedFactor($stats['undefined_count'] ?? 0, $files_analyzed),
    ];

    // Calculate weighted overall score.
    $total_weight = array_sum(self::SCORE_WEIGHTS);
    $weighted_sum = 0;
    foreach ($factors as $factor) {
      $weighted_sum += $factor['score'] * $factor['weight'];
    }

    return [
      'overall' => (int) round($weighted_sum / $total_weight),
      'factors' => $factors,
    ];
  }

  /**
   * Calculates a volume-aware penalty score.
   *
   * Formula: score = 100 - (issue_percentage * PENALTY_MULTIPLIER)
   *
   * @param int $issue_count
   *   Number of issues found.
   * @param int $files_analyzed
   *   Number of files analyzed.
   *
   * @return int
   *   Score from 0 to 100.
   */
  private function calculatePenaltyScore(int $issue_count, int $files_analyzed): int {
    $percentage = $files_analyzed > 0
      ? ($issue_count / $files_analyzed) * 100
      : 0;
    return (int) max(0, round(100 - ($percentage * self::PENALTY_MULTIPLIER)));
  }

  /**
   * Calculates the type errors scoring factor.
   *
   * @param int $count
   *   Number of type errors.
   * @param int $files_analyzed
   *   Number of files analyzed.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateTypeErrorsFactor(int $count, int $files_analyzed): array {
    return [
      'score' => $this->calculatePenaltyScore($count, $files_analyzed),
      'weight' => self::SCORE_WEIGHTS['type_errors'],
      'label' => (string) $this->t('Type Errors'),
      'description' => $count === 0
        ? $this->plainText($this->t('No type errors in @files files', ['@files' => $files_analyzed]))
        : $this->plainText($this->t('@count type errors found — incorrect code behavior risks', ['@count' => $count])),
      'badges' => [
        [
          'value' => (string) $count . ' ' . $this->t('errors'),
          'type' => $count === 0 ? 'success' : 'error',
          'label' => (string) $this->t('Type mismatches'),
        ],
      ],
    ];
  }

  /**
   * Calculates the undefined references scoring factor.
   *
   * @param int $count
   *   Number of undefined reference errors.
   * @param int $files_analyzed
   *   Number of files analyzed.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateUndefinedFactor(int $count, int $files_analyzed): array {
    return [
      'score' => $this->calculatePenaltyScore($count, $files_analyzed),
      'weight' => self::SCORE_WEIGHTS['undefined_issues'],
      'label' => (string) $this->t('Undefined References'),
      'description' => $count === 0
        ? (string) $this->t('All references are properly defined')
        : $this->plainText($this->t('@count undefined references — potential runtime errors', ['@count' => $count])),
      'badges' => [
        [
          'value' => (string) $count . ' ' . $this->t('errors'),
          'type' => $count === 0 ? 'success' : 'error',
          'label' => (string) $this->t('Missing definitions'),
        ],
      ],
    ];
  }

  /**
   * Finds a binary in common locations.
   *
   * @param string $name
   *   The binary name.
   *
   * @return string|null
   *   The path to the binary, or NULL if not found.
   */
  protected function findBinary(string $name): ?string {
    return $this->findVendorBinary($name);
  }

  /**
   * Checks if PHPStan Drupal extension is installed.
   *
   * @return bool
   *   TRUE if installed.
   */
  protected function findDrupalExtension(): bool {
    $paths = [
      DRUPAL_ROOT . '/../vendor/mglaman/phpstan-drupal',
      DRUPAL_ROOT . '/vendor/mglaman/phpstan-drupal',
    ];

    foreach ($paths as $path) {
      if (is_dir($path)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Detects all installed PHPStan extensions and packages.
   *
   * @return array<string, array<string, string>>
   *   Array with 'installed' and 'missing' package information.
   */
  protected function detectInstalledExtensions(): array {
    $installed = [];
    $missing = [];

    $package_paths = [
      'phpstan/phpstan' => 'phpstan/phpstan',
      'phpstan/extension-installer' => 'phpstan/extension-installer',
      'mglaman/phpstan-drupal' => 'mglaman/phpstan-drupal',
    ];

    foreach ($package_paths as $package => $path) {
      $vendor_paths = [
        DRUPAL_ROOT . '/../vendor/' . $path,
        DRUPAL_ROOT . '/vendor/' . $path,
      ];

      $found = FALSE;
      foreach ($vendor_paths as $vendor_path) {
        if (is_dir($vendor_path)) {
          $found = TRUE;
          break;
        }
      }

      if ($found) {
        $installed[$package] = self::REQUIRED_PACKAGES[$package];
      }
      else {
        $missing[$package] = self::REQUIRED_PACKAGES[$package];
      }
    }

    return [
      'installed' => $installed,
      'missing' => $missing,
    ];
  }

  /**
   * Checks if drupal-check is installed as an alternative tool.
   *
   * @return array<string, mixed>|null
   *   Tool info if installed, NULL otherwise.
   */
  protected function detectDrupalCheck(): ?array {
    $paths = [
      DRUPAL_ROOT . '/../vendor/bin/drupal-check',
      DRUPAL_ROOT . '/vendor/bin/drupal-check',
    ];

    foreach ($paths as $path) {
      if (file_exists($path)) {
        return [
          'path' => $path,
          'installed' => TRUE,
        ];
      }
    }

    return NULL;
  }

  /**
   * Gets installation instructions.
   *
   * @return array<string, string>
   *   Installation instructions.
   */
  protected function getInstallationInstructions(): array {
    return [
      'full_install' => 'composer require --dev phpstan/phpstan phpstan/extension-installer mglaman/phpstan-drupal',
      'phpstan' => 'composer require --dev phpstan/phpstan',
      'extension_installer' => 'composer require --dev phpstan/extension-installer',
      'drupal_extension' => 'composer require --dev mglaman/phpstan-drupal',
      'drupal_check' => 'composer require --dev mglaman/drupal-check',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      // Scoring section 1: Type errors (most critical).
      'type_errors' => [
        'label' => $this->t('Type Errors'),
        'description' => $this->t('Type mismatches, wrong argument types, and return type issues that indicate incorrect code behavior, and the other errors PHPStan reports (such as conditions that are always true).'),
        'file_key' => 'type_errors',
        'affects_score' => TRUE,
        'score_factor_key' => 'type_errors',
        'weight' => self::SCORE_WEIGHTS['type_errors'],
      ],
      // Scoring section 2: Undefined issues.
      'undefined_issues' => [
        'label' => $this->t('Undefined References'),
        'description' => $this->t('Undefined methods, properties, variables, and classes that may cause runtime errors.'),
        'file_key' => 'undefined_errors',
        'affects_score' => TRUE,
        'score_factor_key' => 'undefined_issues',
        'weight' => self::SCORE_WEIGHTS['undefined_issues'],
      ],
      // Informational section: Environment status (table).
      'environment_status' => [
        'label' => $this->t('PHPStan Environment'),
        'description' => $this->t('Installed packages, configuration, and analysis summary.'),
        'file_key' => 'environment',
        'affects_score' => FALSE,
      ],
      // Informational section: Project-level configuration (table).
      'project_config' => [
        'label' => $this->t('Project Configuration'),
        'description' => $this->t('PHPStan configuration committed to the repository: config file, declared level, and baseline debt.'),
        'file_key' => 'project_config',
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
      // Scoring sections (faceted lists).
      'type_errors' => $this->getTypeErrorsContent($files),
      'undefined_issues' => $this->getUndefinedIssuesContent($files),
      // Informational sections (tables).
      'environment_status' => $this->buildEnvironmentStatusContent($data),
      'project_config' => $this->buildProjectConfigContent($data),
      default => [],
    };
  }

  /**
   * Builds the project configuration content (table).
   *
   * @param array<string, mixed> $data
   *   Full analysis data including _files.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function buildProjectConfigContent(array $data): array {
    $config = $data['_files']['project_config']['data'] ?? [];
    $config_file = $config['config_file'] ?? NULL;

    $headers = [
      $this->ui->header((string) $this->t('Setting'), 'left', '40%'),
      $this->ui->header((string) $this->t('Value'), 'left'),
    ];

    $rows = [];
    $rows[] = $this->ui->row([
      $this->ui->cell((string) $this->t('Configuration file')),
      $this->ui->cell($config_file ?? (string) $this->t('Not found (phpstan.neon / phpstan.neon.dist)')),
    ], $config_file === NULL ? 'error' : NULL);

    if ($config_file !== NULL) {
      $rows[] = $this->buildDeclaredLevelRow($config['level'] ?? NULL);
      $rows[] = $this->buildBaselineRow($config['baseline_file'] ?? NULL, (int) ($config['baseline_entries'] ?? 0));
    }

    return ['table' => $this->ui->table($headers, $rows)] + $this->buildProjectConfigMessages($config, $config_file);
  }

  /**
   * Builds the "Declared level" row of the project configuration table.
   *
   * @param int|null $level
   *   The level declared in the project phpstan.neon, or NULL.
   *
   * @return array<string, mixed>
   *   The table row.
   */
  private function buildDeclaredLevelRow(?int $level): array {
    return $this->ui->row([
      $this->ui->cell((string) $this->t('Declared level')),
      $this->ui->cell($level === NULL
        ? (string) $this->t('Not declared (PHPStan defaults to level 0)')
        : (string) $level),
    ], ($level === NULL || $level === 0) ? 'warning' : NULL);
  }

  /**
   * Builds the "Baseline" row of the project configuration table.
   *
   * @param string|null $baseline_file
   *   The baseline file, or NULL when there is none.
   * @param int $entries
   *   The number of silenced errors in the baseline.
   *
   * @return array<string, mixed>
   *   The table row.
   */
  private function buildBaselineRow(?string $baseline_file, int $entries): array {
    return $this->ui->row([
      $this->ui->cell((string) $this->t('Baseline')),
      $this->ui->cell($baseline_file === NULL
        ? (string) $this->t('No baseline file')
        : (string) $this->t('@file (@count silenced errors)', [
          '@file' => $baseline_file,
          '@count' => $entries,
        ])),
    ], ($baseline_file !== NULL && $entries > self::BASELINE_WARNING_THRESHOLD) ? 'warning' : NULL);
  }

  /**
   * Builds the messages shown below the project configuration table.
   *
   * @param array<string, mixed> $config
   *   The project configuration detection data.
   * @param string|null $config_file
   *   The project configuration file, or NULL when none was found.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  private function buildProjectConfigMessages(array $config, ?string $config_file): array {
    $content = [];
    if ($config_file === NULL) {
      $content['missing_message'] = $this->ui->message(
        (string) $this->t('No PHPStan configuration was found in the project. Without a committed phpstan.neon, static analysis cannot run consistently in CI or local environments.'),
        'warning'
      );
    }
    elseif (($config['baseline_entries'] ?? 0) > self::BASELINE_WARNING_THRESHOLD) {
      $content['baseline_message'] = $this->ui->message(
        (string) $this->t('The PHPStan baseline silences @count errors. A growing baseline hides regressions — track and reduce it over time.', [
          '@count' => $config['baseline_entries'],
        ]),
        'warning'
      );
    }

    $content['note'] = $this->ui->message(
      (string) $this->t('This audit does not use the project configuration file shown here: it runs PHPStan with the level configured in the audit settings, and modules and themes that ship their own phpstan.neon are analyzed with it when "Use the PHPStan configuration of each module and theme" is enabled.'),
      'info'
    );

    return $content;
  }

  /**
   * Gets the type errors content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The _files array from analysis.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function getTypeErrorsContent(array $files): array {
    $results = $files['type_errors']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No type errors found. Your code has proper type handling.'),
          'success'
        ),
      ];
    }

    $issues = array_map(
      fn(array $item) => $this->buildTypeErrorIssue($item),
      $results
    );

    return ['list' => $this->ui->issueList($issues)];
  }

  /**
   * Builds a single type error issue item.
   *
   * @param array<string, mixed> $item
   *   The result item from the analysis.
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildTypeErrorIssue(array $item): array {
    $details = $item['details'] ?? [];
    $message = $details['message'] ?? $item['message'] ?? '';
    $identifier = $details['identifier'] ?? '';
    $file = $details['file'] ?? '';
    $description = $this->buildPhpstanIssueDescription(
      (string) $this->t('Error:'),
      $message,
      $this->getTypeErrorFix($message, $identifier),
      $details,
    );

    $issue_options = [
      'severity' => 'error',
      'code' => 'TYPE_ERROR',
      'file' => $file,
      'line' => ($details['line'] ?? 0) ?: NULL,
      'label' => $this->getTypeErrorLabel($message, $identifier),
      'description' => ['#markup' => $description],
      'code_snippet' => $this->ui->buildIssueCodeSnippet($details, 'error'),
      'tags' => $this->getTypeErrorTags($message, $identifier),
    ];

    $module_data = $this->buildModuleCustomData($file);
    if ($module_data !== []) {
      $issue_options['custom_data'] = $module_data;
    }

    return $this->ui->issue($issue_options);
  }

  /**
   * Gets the undefined issues content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The _files array from analysis.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function getUndefinedIssuesContent(array $files): array {
    $results = $files['undefined_errors']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No undefined references found. All methods, properties, and classes are properly defined.'),
          'success'
        ),
      ];
    }

    $issues = array_map(
      fn(array $item) => $this->buildUndefinedIssue($item),
      $results
    );

    return ['list' => $this->ui->issueList($issues)];
  }

  /**
   * Builds a single undefined reference issue item.
   *
   * @param array<string, mixed> $item
   *   The result item from the analysis.
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildUndefinedIssue(array $item): array {
    $details = $item['details'] ?? [];
    $message = $details['message'] ?? $item['message'] ?? '';
    $identifier = $details['identifier'] ?? '';
    $file = $details['file'] ?? '';
    $description = $this->buildPhpstanIssueDescription(
      (string) $this->t('Error:'),
      $message,
      $this->getUndefinedFix($message, $identifier),
      $details,
    );

    $issue_options = [
      'severity' => 'error',
      'code' => 'UNDEFINED',
      'file' => $file,
      'line' => ($details['line'] ?? 0) ?: NULL,
      'label' => $this->getUndefinedLabel($message),
      'description' => ['#markup' => $description],
      'code_snippet' => $this->ui->buildIssueCodeSnippet($details, 'error'),
      'tags' => ['phpstan', 'undefined'],
    ];

    $module_data = $this->buildModuleCustomData($file);
    if ($module_data !== []) {
      $issue_options['custom_data'] = $module_data;
    }

    return $this->ui->issue($issue_options);
  }

  /**
   * Builds a standard PHPStan issue description.
   *
   * @param string $header_label
   *   The header label (e.g., "Error:").
   * @param string $message
   *   The error/warning message.
   * @param string $fix_text
   *   The fix suggestion text.
   * @param array<string, mixed> $details
   *   The issue details containing tip and identifier.
   *
   * @return string
   *   The HTML description string.
   */
  private function buildPhpstanIssueDescription(string $header_label, string $message, string $fix_text, array $details): string {
    $tip = $details['tip'] ?? '';
    $identifier = $details['identifier'] ?? '';

    $description = '<p><strong>' . $header_label . '</strong> ' . htmlspecialchars($message) . '</p>';
    $description .= '<p><strong>' . $this->t('How to fix:') . '</strong> ' . $fix_text . '</p>';

    if (!empty($tip)) {
      $description .= '<p class="audit-tip"><strong>' . $this->t('Tip:') . '</strong> ' . htmlspecialchars($tip) . '</p>';
    }
    if (!empty($identifier)) {
      $description .= '<p class="audit-rule"><strong>' . $this->t('Rule:') . '</strong> <code>' . htmlspecialchars($identifier) . '</code></p>';
    }

    return $description;
  }

  /**
   * Builds content for the static analysis errors check.
   *
   * @param array<string, mixed> $data
   *   Full analysis data including _files and stats.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function buildStaticAnalysisErrorsContent(array $data): array {
    $files = $data['_files'] ?? [];
    $stats = $data['stats'] ?? [];
    $results = $files['errors']['results'] ?? [];

    // If there are results, show as faceted list.
    if (!empty($results)) {
      return $this->ui->buildIssueListFromResults(
        $results,
        (string) $this->t('No PHPStan errors found.'),
        function (array $item, $ui): array {
          return $this->buildStaticAnalysisIssueItem($item, $ui);
        }
      );
    }

    // No issues - show success message.
    $files_analyzed = $stats['files_analyzed'] ?? 0;
    return [
      'message' => $this->ui->message(
        (string) $this->t('No PHPStan errors found in @count files. Your code passes static analysis.', [
          '@count' => $files_analyzed,
        ]),
        'success'
      ),
    ];
  }

  /**
   * Builds a single issue item for the static analysis errors list.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The formatted issue item for buildIssueListFromResults callback.
   */
  private function buildStaticAnalysisIssueItem(array $item, AuditComponentBuilder $ui): array {
    $fields = $this->extractIssueFields($item);

    return [
      // @phpstan-ignore method.notFound
      'severity' => $ui->normalizeSeverity($item['severity'] ?? 'error'),
      'code' => $item['code'] ?? 'PHPSTAN_ERROR',
      'file' => $fields['file_location'],
      'label' => $this->truncateMessage($fields['message'], 120),
      'description' => $this->buildStaticAnalysisDescription($fields['tip'], $fields['identifier']),
      'tags' => $this->getStaticAnalysisTags($fields['message']),
    ];
  }

  /**
   * Extracts and normalizes fields from a result item for issue display.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return array<string, string>
   *   Normalized fields: file_location, message, identifier, tip.
   */
  private function extractIssueFields(array $item): array {
    $details = $item['details'] ?? [];
    $file = $details['file'] ?? '';
    $line = $details['line'] ?? 0;
    $message = $details['message'] ?? $item['message'] ?? '';

    return [
      'file_location' => $file . ($line ? ':' . $line : ''),
      'message' => $message,
      'identifier' => $details['identifier'] ?? '',
      'tip' => $details['tip'] ?? '',
    ];
  }

  /**
   * Gets tags for a static analysis error based on message content.
   *
   * @param string $message
   *   The error message.
   *
   * @return array<int, string>
   *   Array of tags.
   */
  private function getStaticAnalysisTags(string $message): array {
    $tags = ['phpstan'];
    $message_lower = strtolower($message);

    if (str_contains($message_lower, 'undefined')) {
      $tags[] = 'undefined';
    }
    if (str_contains($message_lower, 'type')) {
      $tags[] = 'type-error';
    }

    return $tags;
  }

  /**
   * Builds description markup for a static analysis issue.
   *
   * @param string $tip
   *   The PHPStan tip, if available.
   * @param string $identifier
   *   The PHPStan rule identifier, if available.
   *
   * @return array<string, string>|null
   *   Render array with markup, or NULL if no description.
   */
  private function buildStaticAnalysisDescription(string $tip, string $identifier): ?array {
    $description_parts = [];
    if (!empty($tip)) {
      $description_parts[] = '<p class="audit-tip"><strong>Tip:</strong> ' . htmlspecialchars($tip) . '</p>';
    }
    if (!empty($identifier)) {
      $description_parts[] = '<p class="audit-rule"><strong>Rule:</strong> <code>' . htmlspecialchars($identifier) . '</code></p>';
    }

    return !empty($description_parts)
      ? ['#markup' => implode('', $description_parts)]
      : NULL;
  }

  /**
   * Builds content for the environment status check.
   *
   * @param array<string, mixed> $data
   *   Full analysis data including _files and stats.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function buildEnvironmentStatusContent(array $data): array {
    $resolved = $this->resolveEnvironmentStatusData($data);

    $sections = [
      'config' => $this->buildEnvironmentConfigTable($resolved['config'], $resolved['files_analyzed'], $resolved['paths_analyzed']),
      'packages' => $this->buildEnvironmentPackagesSection($resolved['extensions']),
      'missing_warning' => $this->buildEnvironmentMissingWarning($resolved['extensions']),
    ];

    return array_filter($sections);
  }

  /**
   * Resolves environment data from analysis output, with fallbacks.
   *
   * Data can come from either the environment file data or from stats,
   * depending on how the analyzer was invoked. This method normalizes
   * the source.
   *
   * @param array<string, mixed> $data
   *   Full analysis data including _files and stats.
   *
   * @return array<string, mixed>
   *   Resolved environment data with keys: extensions, config,
   *   paths_analyzed, files_analyzed.
   */
  private function resolveEnvironmentStatusData(array $data): array {
    $environment_data = $this->extractEnvironmentFileData($data);
    $stats = $data['stats'] ?? [];

    return $this->mergeEnvironmentWithFallback($environment_data, $stats);
  }

  /**
   * Extracts the environment file data from analysis output.
   *
   * @param array<string, mixed> $data
   *   Full analysis data including _files.
   *
   * @return array<string, mixed>
   *   The environment data from the _files section.
   */
  private function extractEnvironmentFileData(array $data): array {
    $files = $data['_files'] ?? [];
    return $files['environment']['data'] ?? [];
  }

  /**
   * Merges environment data with stats fallback values.
   *
   * @param array<string, mixed> $environment_data
   *   Primary environment data from file section.
   * @param array<string, mixed> $stats
   *   Stats array used as fallback source.
   *
   * @return array<string, mixed>
   *   Merged environment data with keys: extensions, config,
   *   paths_analyzed, files_analyzed.
   */
  private function mergeEnvironmentWithFallback(array $environment_data, array $stats): array {
    $stat_env = $stats['environment'] ?? [];

    return [
      'extensions' => $this->resolveWithFallback(
        $environment_data, $stat_env, 'extensions',
        ['installed' => [], 'missing' => []]
      ),
      'config' => $this->resolveWithFallback($environment_data, $stats, 'config', []),
      'paths_analyzed' => $this->resolveWithFallback($environment_data, $stats, 'paths_analyzed', []),
      'files_analyzed' => $this->resolveWithFallback($environment_data, $stats, 'files_analyzed', 0),
    ];
  }

  /**
   * Resolves a value from primary source, fallback source, or default.
   *
   * @param array<string, mixed> $primary
   *   Primary data source.
   * @param array<string, mixed> $fallback
   *   Fallback data source.
   * @param string $key
   *   The key to look up in both sources.
   * @param mixed $default
   *   Default value if neither source has the key.
   *
   * @return mixed
   *   The resolved value.
   */
  private function resolveWithFallback(array $primary, array $fallback, string $key, mixed $default): mixed {
    return $primary[$key] ?? $fallback[$key] ?? $default;
  }

  /**
   * Builds the configuration info table for the environment section.
   *
   * @param array<string, mixed> $config
   *   The PHPStan configuration array.
   * @param int $files_analyzed
   *   Number of files analyzed.
   * @param array<int, string> $paths_analyzed
   *   Paths that were analyzed.
   *
   * @return array<string, mixed>
   *   Render array for the config table, or empty array.
   */
  private function buildEnvironmentConfigTable(array $config, int $files_analyzed, array $paths_analyzed): array {
    $config_headers = [
      $this->ui->header((string) $this->t('Setting'), 'left', '40%'),
      $this->ui->header((string) $this->t('Value'), 'left'),
    ];

    $config_rows = [];
    if (!empty($config['level'])) {
      $config_rows[] = $this->ui->row([
        $this->ui->cell((string) $this->t('Analysis Level')),
        $this->ui->cell('Level ' . $config['level']),
      ]);
    }
    $config_rows[] = $this->ui->row([
      $this->ui->cell((string) $this->t('Files Analyzed')),
      $this->ui->cell((string) $files_analyzed),
    ]);
    if (!empty($paths_analyzed)) {
      $paths_display = array_map(function ($path) {
        return str_replace(DRUPAL_ROOT . '/', '', $path);
      }, $paths_analyzed);
      $config_rows[] = $this->ui->row([
        $this->ui->cell((string) $this->t('Paths')),
        $this->ui->cell(implode(', ', $paths_display)),
      ]);
    }
    $config_rows[] = $this->ui->row([
      $this->ui->cell((string) $this->t('Deprecations')),
      $this->ui->cell((string) $this->t('Deprecated code is reported by the Deprecations audit (module audit_deprecations).')),
    ]);

    return $this->ui->table($config_headers, $config_rows);
  }

  /**
   * Builds the packages table section for the environment display.
   *
   * @param array<string, array<string, string>> $extensions
   *   Extensions info with 'installed' and 'missing' keys.
   *
   * @return array<string, mixed>
   *   Render array for the packages section, or empty array.
   */
  private function buildEnvironmentPackagesSection(array $extensions): array {
    $pkg_headers = [
      $this->ui->header((string) $this->t('Package'), 'left', '50%'),
      $this->ui->header((string) $this->t('Status'), 'center'),
      $this->ui->header((string) $this->t('Description'), 'left'),
    ];

    $pkg_rows = [];
    foreach ($extensions['installed'] ?? [] as $package => $description) {
      $pkg_rows[] = $this->ui->row([
        $this->ui->cell('<code>' . $package . '</code>'),
        $this->ui->cell($this->ui->badge((string) $this->t('Installed'), 'success')),
        $this->ui->cell($description),
      ]);
    }
    foreach ($extensions['missing'] ?? [] as $package => $description) {
      $pkg_rows[] = $this->ui->row([
        $this->ui->cell('<code>' . $package . '</code>'),
        $this->ui->cell($this->ui->badge((string) $this->t('Missing'), 'warning')),
        $this->ui->cell($description),
      ], 'warning');
    }

    if (empty($pkg_rows)) {
      return [];
    }

    return [
      'packages_title' => [
        '#type' => 'html_tag',
        '#tag' => 'h4',
        '#value' => (string) $this->t('PHPStan Extensions'),
        '#attributes' => ['class' => ['audit-section-title']],
      ],
      'packages' => $this->ui->table($pkg_headers, $pkg_rows),
    ];
  }

  /**
   * Builds the missing packages warning for the environment display.
   *
   * @param array<string, array<string, string>> $extensions
   *   Extensions info with 'installed' and 'missing' keys.
   *
   * @return array<string, mixed>
   *   Render array for the missing warning, or empty array.
   */
  private function buildEnvironmentMissingWarning(array $extensions): array {
    if (empty($extensions['missing'])) {
      return [];
    }

    $missing_packages = array_keys($extensions['missing']);
    $install_command = 'composer require --dev ' . implode(' ', $missing_packages);

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-fix-section']],
      'message' => $this->ui->message(
        (string) $this->t('Install missing packages for better analysis:'),
        'info'
      ),
      'command' => [
        '#type' => 'html_tag',
        '#tag' => 'pre',
        '#value' => $install_command,
        '#attributes' => ['class' => ['audit-code-block']],
      ],
    ];
  }

  /**
   * Gets the PHPStan analysis content (without section wrapper).
   *
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function getPhpstanAnalysisContent(array $data): array {
    $stats = $data['stats'] ?? [];

    // Not installed - show installation instructions.
    if (!($stats['available'] ?? FALSE)) {
      return ['installation' => $this->getInstallationContent($stats)];
    }

    // No code to analyze.
    if (!empty($stats['no_code'])) {
      return [
        'no_code' => $this->ui->message(
          (string) $this->t('No custom code found to analyze. Check the "Directories to scan" setting in the main Audit configuration.'),
          'info'
        ),
      ];
    }

    return $this->buildAnalysisContentSections($data, $stats);
  }

  /**
   * Builds the main analysis content sections after availability checks.
   *
   * @param array<string, mixed> $data
   *   The full analysis data.
   * @param array<string, mixed> $stats
   *   The statistics array.
   *
   * @return array<string, mixed>
   *   Render array with all analysis content sections.
   */
  private function buildAnalysisContentSections(array $data, array $stats): array {
    $content = [];

    // Environment section (packages, config file).
    $content['environment'] = $this->getEnvironmentContent($stats);

    // Statistics section.
    $content['stats'] = $this->getStatsContent($stats);

    // Error and fix sections.
    $this->appendErrorAndFixSections($content, $data, $stats);

    return $content;
  }

  /**
   * Appends error details and how-to-fix sections to content.
   *
   * @param array<string, mixed> &$content
   *   The content array to append to (modified by reference).
   * @param array<string, mixed> $data
   *   The full analysis data.
   * @param array<string, mixed> $stats
   *   The statistics array.
   */
  private function appendErrorAndFixSections(array &$content, array $data, array $stats): void {
    $error_items = array_filter(
      $data['results'] ?? [],
      fn($item) => $item['code'] === 'PHPSTAN_ERROR'
    );

    if (!empty($error_items)) {
      $max_display = $stats['config']['max_errors_display'] ?? self::DEFAULT_MAX_ERRORS;
      $content['errors'] = $this->getErrorDetailsContent($error_items, $max_display);
    }

    if ($stats['total_errors'] > 0) {
      $content['how_to_fix'] = $this->getHowToFixContent($stats);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function buildDetailedResults(array $data): array {
    $stats = $data['stats'] ?? [];

    if (!empty($stats['analysis_failed'])) {
      return [
        'analysis_failed' => $this->ui->message(
          (string) $this->t('The PHPStan analysis failed, so no errors could be counted and the score is 0: @reason', ['@reason' => $stats['analysis_failed']]),
          'error'
        ),
      ];
    }

    // Not installed - show installation instructions.
    if (!($stats['available'] ?? FALSE)) {
      return [
        'installation' => $this->buildInstallationSection($stats),
      ];
    }

    // No code to analyze.
    if (!empty($stats['no_code'])) {
      return [
        'no_code' => $this->ui->message(
          (string) $this->t('No custom code found to analyze. Check the "Directories to scan" setting in the main Audit configuration.'),
          'info'
        ),
      ];
    }

    // Use parent implementation for standard sections with score circles.
    return parent::buildDetailedResults($data);
  }

  /**
   * Gets the installation instructions content.
   *
   * @param array<string, mixed> $stats
   *   Statistics data.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function getInstallationContent(array $stats): array {
    $instructions = $this->getInstallationInstructions();

    $content = [];

    $content['warning'] = $this->ui->message(
      (string) $this->t('PHPStan is not installed. Follow the steps below to install it.'),
      'error'
    );

    // Single command to install everything.
    $content['step1'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-fix-section']],
      'title' => ['#markup' => '<h4>' . $this->t('1. Install All Recommended Packages') . '</h4>'],
      'description' => ['#markup' => '<p>' . $this->t('Install PHPStan with all recommended Drupal extensions in one command:') . '</p>'],
      'command' => [
        '#type' => 'html_tag',
        '#tag' => 'pre',
        '#value' => $instructions['full_install'],
        '#attributes' => ['class' => ['audit-code-block']],
      ],
    ];

    // Explain what each package does.
    $package_items = [];
    foreach (self::REQUIRED_PACKAGES as $package => $description) {
      $package_items[] = [
        '#markup' => '<code>' . $package . '</code> - ' . $description,
      ];
    }

    $content['packages'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-fix-section']],
      'title' => ['#markup' => '<h4>' . $this->t('Package Details') . '</h4>'],
      'list' => [
        '#theme' => 'item_list',
        '#items' => $package_items,
      ],
    ];

    // Reload page.
    $content['step2'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-fix-section']],
      'title' => ['#markup' => '<h4>' . $this->t('2. Reload This Page') . '</h4>'],
      'description' => [
        '#markup' => '<p>' . $this->t('After installation, reload this page to run the analysis. All configuration options (analysis level, entity mappings, ignored errors, etc.) can be configured from the <a href=":settings_url">Audit settings page</a>.', [
          ':settings_url' => Url::fromRoute('audit.settings')->toString(),
        ]) . '</p>',
      ],
    ];

    return $content;
  }

  /**
   * Builds the installation instructions section.
   *
   * @param array<string, mixed> $stats
   *   Statistics data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildInstallationSection(array $stats): array {
    return $this->ui->section(
      (string) $this->t('Installation Required'),
      $this->getInstallationContent($stats),
      ['open' => TRUE, 'severity' => 'error']
    );
  }

  /**
   * Gets the environment content showing installed packages and config.
   *
   * @param array<string, mixed> $stats
   *   Statistics data.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function getEnvironmentContent(array $stats): array {
    $environment = $stats['environment'] ?? [];
    $extensions = $environment['extensions'] ?? ['installed' => [], 'missing' => []];

    $content = [];
    $content['packages'] = $this->buildExtensionsTable($extensions);

    $missing_warning = $this->buildMissingPackageWarning($extensions);
    if (!empty($missing_warning)) {
      $content['missing_warning'] = $missing_warning;
    }

    return $content;
  }

  /**
   * Builds the extensions packages table with installed/missing status.
   *
   * @param array<string, array<string, string>> $extensions
   *   Extensions info with 'installed' and 'missing' keys.
   *
   * @return array<string, mixed>
   *   Render array for the packages table.
   */
  private function buildExtensionsTable(array $extensions): array {
    $headers = [
      $this->ui->header((string) $this->t('Package'), 'left', '50%'),
      $this->ui->header((string) $this->t('Status'), 'left'),
      $this->ui->header((string) $this->t('Description'), 'left'),
    ];

    $rows = [];

    foreach ($extensions['installed'] as $package => $description) {
      $rows[] = $this->ui->row([
        '<code>' . $package . '</code>',
        $this->ui->badge((string) $this->t('Installed'), 'success'),
        $description,
      ]);
    }

    foreach ($extensions['missing'] as $package => $description) {
      $rows[] = $this->ui->row([
        '<code>' . $package . '</code>',
        $this->ui->badge((string) $this->t('Missing'), 'warning'),
        $description,
      ], 'warning');
    }

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds the missing package warning with install command.
   *
   * @param array<string, array<string, string>> $extensions
   *   Extensions info with 'installed' and 'missing' keys.
   *
   * @return array<string, mixed>
   *   Render array for the warning, or empty array if no missing packages.
   */
  private function buildMissingPackageWarning(array $extensions): array {
    if (empty($extensions['missing'])) {
      return [];
    }

    $missing_packages = array_keys($extensions['missing']);
    $install_command = 'composer require --dev ' . implode(' ', $missing_packages);

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-fix-section', 'audit-margin-top']],
      'message' => $this->ui->message(
        (string) $this->t('Some recommended packages are missing. Install them for better Drupal analysis:'),
        'warning'
      ),
      'command' => [
        '#type' => 'html_tag',
        '#tag' => 'pre',
        '#value' => $install_command,
        '#attributes' => ['class' => ['audit-code-block']],
      ],
    ];
  }

  /**
   * Builds the environment section showing installed packages and config.
   *
   * @param array<string, mixed> $stats
   *   Statistics data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildEnvironmentSection(array $stats): array {
    return $this->ui->section(
      (string) $this->t('PHPStan Environment'),
      $this->getEnvironmentContent($stats),
      ['open' => FALSE]
    );
  }

  /**
   * Gets the statistics content.
   *
   * @param array<string, mixed> $stats
   *   Statistics data.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function getStatsContent(array $stats): array {
    $headers = [
      $this->ui->header((string) $this->t('Metric'), 'left', '50%'),
      $this->ui->header((string) $this->t('Value'), 'left'),
    ];

    $rows = [];

    // Total errors.
    $rows[] = $this->ui->row([
      $this->ui->itemName((string) $this->t('Total Errors')),
      $this->ui->cell(
        $this->ui->number($stats['total_errors'], ['error' => 1]) . ' ' .
        $this->ui->badge(
          $stats['total_errors'] === 0 ? (string) $this->t('OK') : (string) $this->t('Issues'),
          $stats['total_errors'] === 0 ? 'success' : 'error'
        )
      ),
    ], $stats['total_errors'] > 0 ? 'error' : NULL);

    // Files with errors.
    $rows[] = $this->ui->row([
      $this->ui->itemName((string) $this->t('Files with Errors')),
      (string) $stats['files_with_errors'] . ' / ' . $stats['files_analyzed'],
    ], $stats['files_with_errors'] > 0 ? 'warning' : NULL);

    // Analysis level.
    $rows[] = [
      $this->ui->itemName((string) $this->t('Analysis Level')),
      (string) $this->t('Level @level', ['@level' => $stats['config']['level'] ?? self::DEFAULT_LEVEL]),
    ];

    // Paths analyzed.
    $paths_display = array_map(function ($path) {
      return str_replace(DRUPAL_ROOT . '/', '', $path);
    }, $stats['paths_analyzed'] ?? []);

    $rows[] = [
      $this->ui->itemName((string) $this->t('Paths Analyzed')),
      implode(', ', $paths_display),
    ];

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds the statistics section.
   *
   * @param array<string, mixed> $stats
   *   Statistics data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildStatsSection(array $stats): array {
    return $this->ui->section(
      (string) $this->t('Analysis Results'),
      $this->getStatsContent($stats),
      ['open' => TRUE]
    );
  }

  /**
   * Gets the error details content.
   *
   * @param array<int, array<string, mixed>> $error_items
   *   Array of error items.
   * @param int $max_display
   *   Maximum errors to display.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function getErrorDetailsContent(array $error_items, int $max_display = 500): array {
    $content = [];
    $display_limit = $max_display > 0 ? $max_display : count($error_items);
    $displayed_items = array_slice($error_items, 0, $display_limit);

    // Group by file.
    $by_file = [];
    foreach ($displayed_items as $item) {
      $file = $item['details']['file'] ?? 'unknown';
      if (!isset($by_file[$file])) {
        $by_file[$file] = [];
      }
      $by_file[$file][] = $item;
    }

    // Sort files alphabetically.
    ksort($by_file, SORT_STRING);

    foreach ($by_file as $file => $file_errors) {
      $file_content = [];

      foreach ($file_errors as $index => $item) {
        $details = $item['details'];
        $error_id = 'error-' . md5($file . '-' . $index);

        $file_content[$error_id] = $this->buildSingleError($details);
      }

      // Build badges for file title.
      $error_count = count($file_errors);
      $file_badge = $this->ui->badge((string) $error_count . ' E', 'error');

      $file_title = '<code class="audit-file-path-title">' . htmlspecialchars($file, ENT_QUOTES, 'UTF-8') . '</code> ' . $file_badge;

      $content['file_' . md5($file)] = $this->ui->section(
        $file_title,
        $file_content,
        [
          'open' => FALSE,
          'severity' => 'error',
        ]
      );
    }

    if (count($error_items) > $display_limit) {
      $content['limit_note'] = $this->ui->message(
        (string) $this->t('Showing @limit of @total errors. Adjust "Maximum errors to display" in settings to see more.', [
          '@limit' => $display_limit,
          '@total' => count($error_items),
        ]),
        'info'
      );
    }

    return $content;
  }

  /**
   * Builds the error details section.
   *
   * @param array<int, array<string, mixed>> $error_items
   *   Array of error items.
   * @param int $max_display
   *   Maximum errors to display.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildErrorDetailsSection(array $error_items, int $max_display = 500): array {
    return $this->ui->section(
      (string) $this->t('Error Details'),
      $this->getErrorDetailsContent($error_items, $max_display),
      ['open' => TRUE]
    );
  }

  /**
   * Builds a single error display.
   *
   * @param array<string, mixed> $details
   *   Error details.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildSingleError(array $details): array {
    $build = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['audit-violation', 'audit-violation--error'],
      ],
    ];

    // Location bar.
    $location_html = '<div class="audit-violation-location-bar">';
    $location_html .= '<span class="audit-location-item audit-location-line">';
    $location_html .= '<strong>' . $this->t('Line') . '</strong> ' . (int) $details['line'];
    $location_html .= '</span>';
    $location_html .= '<span class="audit-violation-badges">';
    $location_html .= $this->ui->badge((string) $this->t('ERROR'), 'error');
    $location_html .= '</span>';
    $location_html .= '</div>';

    $build['location'] = ['#markup' => $location_html];

    // Message.
    $build['message'] = [
      '#markup' => '<div class="audit-violation-message">' .
      htmlspecialchars($details['message'], ENT_QUOTES, 'UTF-8') .
      '</div>',
    ];

    // Tip if available.
    if (!empty($details['tip'])) {
      $build['tip'] = [
        '#markup' => '<div class="audit-sniff-footer">' .
        '<span class="audit-sniff-label">' . $this->t('Tip:') . '</span> ' .
        '<span class="audit-sniff-description">' . htmlspecialchars($details['tip'], ENT_QUOTES, 'UTF-8') . '</span>' .
        '</div>',
      ];
    }

    // Identifier if available.
    if (!empty($details['identifier'])) {
      $build['identifier'] = [
        '#markup' => '<div class="audit-sniff-footer">' .
        '<span class="audit-sniff-label">' . $this->t('Rule:') . '</span> ' .
        '<code class="audit-sniff-code">' . htmlspecialchars($details['identifier'], ENT_QUOTES, 'UTF-8') . '</code>' .
        '</div>',
      ];
    }

    // Code context.
    if (!empty($details['code_context']['lines'])) {
      $build['code'] = $this->ui->code(
        $details['code_context']['lines'],
        [
          'highlight_line' => $details['code_context']['highlight_line'],
          'severity' => 'error',
          'language' => 'php',
        ]
      );
    }

    return $build;
  }

  /**
   * Gets the how to fix content.
   *
   * @param array<string, mixed> $stats
   *   Statistics data.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function getHowToFixContent(array $stats): array {
    $content = [];
    $level = $stats['config']['level'] ?? self::DEFAULT_LEVEL;
    $total_errors = $stats['total_errors'];

    // Understanding errors.
    $content['understand'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-fix-section']],
      'title' => ['#markup' => '<h4>' . $this->t('1. Understand the Errors') . '</h4>'],
      'description' => $this->ui->explanation([
        'text' => $this->t('PHPStan detects potential bugs through static analysis. Common issues include:'),
        ['details' => $this->getCommonErrorKinds()],
      ]),
    ];

    // Fix the issues.
    $content['fix'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-fix-section']],
      'title' => ['#markup' => '<h4>' . $this->t('2. Fix the Issues') . '</h4>'],
      'description' => [
        '#markup' => '<p>' . $this->t('The detected issues must be fixed manually in your code.') . '</p>',
      ],
    ];

    // Level progression.
    if ($level < 9 && $total_errors < 50) {
      $content['level_up'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['audit-fix-section']],
        'title' => ['#markup' => '<h4>' . $this->t('3. Increase Strictness Level') . '</h4>'],
        'description' => [
          '#markup' => '<p>' . $this->t("Once you've fixed most errors at level @current, consider increasing to level @next for stricter analysis:", [
            '@current' => $level,
            '@next' => $level + 1,
          ]) . '</p>',
        ],
        'list' => [
          '#theme' => 'item_list',
          '#items' => [$this->buildNextLevelItem($level)],
        ],
      ];
    }

    // Verify fixes.
    $content['verify'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-fix-section']],
      'title' => ['#markup' => '<h4>' . $this->t('@num. Verify Fixes', ['@num' => ($level < 9 && $total_errors < 50) ? '4' : '3']) . '</h4>'],
      'description' => ['#markup' => '<p>' . $this->t('After fixing issues, reload this page to run the analysis again and verify the issues have been resolved.') . '</p>'],
    ];

    // Resources.
    $content['resources'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-fix-section']],
      'title' => ['#markup' => '<h4>' . $this->t('Resources') . '</h4>'],
      'list' => [
        '#theme' => 'item_list',
        '#items' => [
          $this->t('<a href=":url" target="_blank">PHPStan Documentation</a>', [':url' => 'https://phpstan.org/user-guide/getting-started']),
          $this->t('<a href=":url" target="_blank">PHPStan Rule Levels Explained</a>', [':url' => 'https://phpstan.org/user-guide/rule-levels']),
          $this->t('<a href=":url" target="_blank">PHPStan Drupal Extension</a>', [':url' => 'https://github.com/mglaman/phpstan-drupal']),
        ],
      ],
    ];

    return $content;
  }

  /**
   * Builds the list item describing the next PHPStan rule level.
   *
   * @param int $level
   *   The current rule level.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The translated description of the next level.
   */
  private function buildNextLevelItem(int $level): TranslatableMarkup {
    return $this->t('Level @level: @desc', [
      '@level' => $level + 1,
      '@desc' => self::LEVEL_DESCRIPTIONS[$level + 1] ?? '',
    ]);
  }

  /**
   * Gets the explanation part listing the common kinds of PHPStan errors.
   *
   * @return array<int, array<string, mixed>>
   *   The 'details' rows of the explanation part.
   */
  private function getCommonErrorKinds(): array {
    return [
      [
        'label' => $this->t('Type mismatches:'),
        'value' => $this->t('Passing wrong types to functions or returning unexpected types.'),
      ],
      [
        'label' => $this->t('Undefined methods/properties:'),
        'value' => $this->t('Calling methods or accessing properties that may not exist.'),
      ],
      [
        'label' => $this->t('Dead code:'),
        'value' => $this->t('Unreachable code or unused variables.'),
      ],
      [
        'label' => $this->t('Null pointer issues:'),
        'value' => $this->t('Accessing properties or methods on potentially null values.'),
      ],
    ];
  }

  /**
   * Builds the how to fix section.
   *
   * @param array<string, mixed> $stats
   *   Statistics data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildHowToFixSection(array $stats): array {
    return $this->ui->section(
      (string) $this->t('How to Fix These Issues'),
      $this->getHowToFixContent($stats),
      ['open' => TRUE, 'severity' => 'notice']
    );
  }

}
