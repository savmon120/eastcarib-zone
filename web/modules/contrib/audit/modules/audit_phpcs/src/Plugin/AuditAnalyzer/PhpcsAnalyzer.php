<?php

declare(strict_types=1);

namespace Drupal\audit_phpcs\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit\StaticAnalysis\ProjectFileLocatorTrait;
use Drupal\audit\StaticAnalysis\ScanDirectoriesTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\Core\Site\Settings;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs PHP CodeSniffer analysis against Drupal coding standards.
 *
 * This analyzer uses drupal/coder which provides two complementary standards:
 * - Drupal (~115 sniffs): Format, syntax, documentation, naming conventions
 * - DrupalPractice (~37 sniffs): Architectural patterns, proper API usage.
 *
 * Both standards are always applied together as recommended by Drupal.org
 * for contributed modules and custom code.
 */
#[AuditAnalyzer(
  id: 'phpcs',
  label: new TranslatableMarkup('PHP CodeSniffer'),
  description: new TranslatableMarkup('Checks code against Drupal coding standards using drupal/coder (Drupal + DrupalPractice standards).'),
  menu_title: new TranslatableMarkup('PHP CodeSniffer'),
  output_directory: 'phpcs',
  weight: 2,
)]
class PhpcsAnalyzer extends AuditAnalyzerBase {

  use ProjectFileLocatorTrait;
  use ScanDirectoriesTrait;

  /**
   * Installed standards already read in this run, keyed by phpcs path.
   *
   * @var array<string, list<string>>
   */
  protected array $installedStandards = [];

  /**
   * Score weights for different factors.
   *
   * Using a single factor for coding standards compliance.
   * Errors and warnings are combined in a single section with faceted filters.
   */
  protected const SCORE_WEIGHTS = [
    'coding_standards' => 100,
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
   * Default file extensions to analyze (Drupal-specific).
   */
  protected const DEFAULT_EXTENSIONS = 'php,module,inc,install,test,profile,theme,info,txt,yml';

  /**
   * Default minimum severity level (1-10, 5 is balanced).
   */
  protected const DEFAULT_MIN_SEVERITY = 5;

  /**
   * Default maximum violations to display.
   */
  protected const DEFAULT_MAX_VIOLATIONS = 2000;

  /**
   * Default parallel processes.
   */
  protected const DEFAULT_PARALLEL = 4;

  /**
   * Default report width.
   */
  protected const DEFAULT_REPORT_WIDTH = 120;

  /**
   * Common sniffs that can be excluded for legacy code.
   */
  protected const EXCLUDABLE_SNIFFS = [
    'Drupal.Commenting.DocComment' => 'DocBlock comment format validation',
    'Drupal.Commenting.FunctionComment' => 'Function/method comment requirements',
    'Drupal.Commenting.FileComment' => 'File-level comment requirements',
    'Drupal.Files.LineLength' => 'Line length limit (80 characters)',
    'DrupalPractice.CodeAnalysis.VariableAnalysis' => 'Unused variable detection',
    'DrupalPractice.Objects.GlobalDrupal' => 'Global \Drupal:: usage warnings',
  ];

  /**
   * Candidate filenames for the project-level PHPCS configuration.
   */
  protected const PROJECT_CONFIG_CANDIDATES = ['phpcs.xml', 'phpcs.xml.dist'];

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
    $app_root = $container->getParameter('app.root');
    $instance->appRoot = is_string($app_root) ? $app_root : '';
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function checkRequirements(): array {
    $warnings = [];

    // Check for PHPCS binary.
    $phpcs_path = $this->findBinary('phpcs');
    if (!$phpcs_path) {
      $warnings[] = (string) $this->t('PHP CodeSniffer (phpcs) is not installed.');
      return $warnings;
    }

    // Check for PHPCBF binary (auto-fixer).
    $warnings = $this->checkPhpcbfAvailability($warnings);

    // Check for Drupal standards.
    $warnings = $this->checkDrupalStandards($phpcs_path, $warnings);

    return $warnings;
  }

  /**
   * Checks for PHPCBF binary availability.
   *
   * @param list<string> $warnings
   *   Current warnings array.
   *
   * @return list<string>
   *   Updated warnings array.
   */
  private function checkPhpcbfAvailability(array $warnings): array {
    $phpcbf_path = $this->findBinary('phpcbf');
    if (!$phpcbf_path) {
      $warnings[] = (string) $this->t('PHP Code Beautifier (phpcbf) is not installed. Auto-fix functionality will not be available.');
    }
    return $warnings;
  }

  /**
   * Checks Drupal standards availability and registration.
   *
   * @param string $phpcs_path
   *   Path to PHPCS binary.
   * @param list<string> $warnings
   *   Current warnings array.
   *
   * @return list<string>
   *   Updated warnings array.
   */
  private function checkDrupalStandards(string $phpcs_path, array $warnings): array {
    $standards = $this->getInstalledStandards($phpcs_path);
    $drupal_registered = in_array('Drupal', $standards, TRUE);
    $drupal_practice_registered = in_array('DrupalPractice', $standards, TRUE);

    if ($drupal_registered && $drupal_practice_registered) {
      return $warnings;
    }

    return $this->handleMissingStandards(
      $phpcs_path,
      $warnings,
      $drupal_registered,
      $drupal_practice_registered
    );
  }

  /**
   * Handles missing or unregistered Drupal standards.
   *
   * @param string $phpcs_path
   *   Path to PHPCS binary.
   * @param list<string> $warnings
   *   Current warnings array.
   * @param bool $drupal_registered
   *   Whether Drupal standard is registered.
   * @param bool $drupal_practice_registered
   *   Whether DrupalPractice standard is registered.
   *
   * @return list<string>
   *   Updated warnings array.
   */
  private function handleMissingStandards(
    string $phpcs_path,
    array $warnings,
    bool $drupal_registered,
    bool $drupal_practice_registered,
  ): array {
    $coder_path = $this->findCoderStandardsPath();

    if (!$coder_path) {
      $warnings[] = (string) $this->t('Drupal coding standards are not installed. Run: <code>composer require --dev drupal/coder dealerdirect/phpcodesniffer-composer-installer</code>');
      return $warnings;
    }

    $compatibility = $this->checkCoderCompatibility($coder_path);

    if (!$compatibility['compatible']) {
      $warnings[] = (string) $this->t('<strong>Incompatible drupal/coder version!</strong> Your drupal/coder (@coder_version) is incompatible with PHP_CodeSniffer @phpcs_version. Run: <code>composer require --dev drupal/coder:^8.3.0 dealerdirect/phpcodesniffer-composer-installer</code>', [
        '@coder_version' => $compatibility['coder_version'] ?? 'unknown',
        '@phpcs_version' => $compatibility['phpcs_version'] ?? 'unknown',
      ]);
      return $warnings;
    }

    // Standards exist but not registered.
    $missing = $this->getMissingStandardsList($drupal_registered, $drupal_practice_registered);
    $warnings[] = (string) $this->t('The @standards standard(s) exist but are not registered with PHPCS. Run: <code>composer require --dev dealerdirect/phpcodesniffer-composer-installer</code> to auto-register, or manually: <code>./vendor/bin/phpcs --config-set installed_paths @path</code>', [
      '@standards' => implode(' and ', $missing),
      '@path' => $coder_path,
    ]);

    return $warnings;
  }

  /**
   * Gets list of missing standards names.
   *
   * @param bool $drupal_registered
   *   Whether Drupal is registered.
   * @param bool $drupal_practice_registered
   *   Whether DrupalPractice is registered.
   *
   * @return list<string>
   *   Array of missing standard names.
   */
  private function getMissingStandardsList(
    bool $drupal_registered,
    bool $drupal_practice_registered,
  ): array {
    $missing = [];
    if (!$drupal_registered) {
      $missing[] = 'Drupal';
    }
    if (!$drupal_practice_registered) {
      $missing[] = 'DrupalPractice';
    }
    return $missing;
  }

  /**
   * Checks if the installed drupal/coder is compatible with current PHPCS.
   *
   * @param string $coder_path
   *   Path to coder_sniffer directory.
   *
   * @return array<string, bool|string|null>
   *   Array with 'compatible' boolean and version info.
   */
  protected function checkCoderCompatibility(string $coder_path): array {
    $result = [
      'compatible' => TRUE,
      'coder_version' => NULL,
      'phpcs_version' => NULL,
    ];

    // Get PHPCS version.
    $phpcs_path = $this->findBinary('phpcs');
    if ($phpcs_path) {
      try {
        $process = new Process([$phpcs_path, '--version']);
        $process->setTimeout(10);
        $process->run();
        $output = $process->getOutput();
        if (preg_match('/version\s+([0-9.]+)/i', $output, $matches)) {
          $result['phpcs_version'] = $matches[1];
        }
      }
      catch (\Exception $e) {
        // Ignore errors.
      }
    }

    // Try to detect coder version from composer.json or file dates.
    $coder_base = dirname($coder_path);
    $composer_file = $coder_base . '/composer.json';
    if (file_exists($composer_file)) {
      $file_contents = file_get_contents($composer_file);
      $composer_data = $file_contents !== FALSE ? json_decode($file_contents, TRUE) : NULL;
      if (!empty($composer_data['version'])) {
        $result['coder_version'] = $composer_data['version'];
      }
    }

    // Check for known incompatibility: old coder uses class names like
    // Generic_Sniffs_Files_LineLengthSniff (PHPCS 2.x) vs namespaced
    // PHP_CodeSniffer\Standards\Generic\Sniffs\Files\LineLengthSniff
    // (PHPCS 3.x+).
    $test_file = $coder_path . '/Drupal/Sniffs/Files/LineLengthSniff.php';
    if (file_exists($test_file)) {
      $content = file_get_contents($test_file);
      // Old versions extend "Generic_Sniffs_..." (PHPCS 2.x style).
      if ($content !== FALSE && strpos($content, 'extends Generic_Sniffs_') !== FALSE) {
        $result['compatible'] = FALSE;
        if (empty($result['coder_version'])) {
          $result['coder_version'] = '8.2.x or older (PHPCS 2.x compatible only)';
        }
      }
    }

    return $result;
  }

  /**
   * Finds the path to Drupal coder standards if they exist on disk.
   *
   * @return string|null
   *   Path to coder_sniffer directory, or NULL if not found.
   */
  protected function findCoderStandardsPath(): ?string {
    $possible_paths = [
      dirname(DRUPAL_ROOT) . '/vendor/drupal/coder/coder_sniffer',
      DRUPAL_ROOT . '/vendor/drupal/coder/coder_sniffer',
      DRUPAL_ROOT . '/../vendor/drupal/coder/coder_sniffer',
    ];

    foreach ($possible_paths as $path) {
      // Check if Drupal standard exists in this path.
      if (is_dir($path . '/Drupal') && is_dir($path . '/DrupalPractice')) {
        return $path;
      }
    }

    return NULL;
  }

  /**
   * Gets list of installed PHPCS standards.
   *
   * The result is kept for the rest of the run: the requirements check and
   * the analysis both need it, and every call starts a phpcs process.
   *
   * @param string $phpcs_path
   *   Path to PHPCS binary.
   *
   * @return list<string>
   *   Array of installed standard names.
   */
  protected function getInstalledStandards(string $phpcs_path): array {
    return $this->installedStandards[$phpcs_path] ??= $this->readInstalledStandards($phpcs_path);
  }

  /**
   * Runs "phpcs -i" and parses the installed standards.
   *
   * @param string $phpcs_path
   *   Path to PHPCS binary.
   *
   * @return list<string>
   *   Array of installed standard names.
   */
  private function readInstalledStandards(string $phpcs_path): array {
    try {
      $process = new Process([$phpcs_path, '-i']);
      $process->setTimeout(30);
      $process->run();

      $output = $process->getOutput();
      // Parse: "The installed coding standards are
      // Drupal, DrupalPractice, ...".
      if (preg_match('/installed coding standards are (.+)$/i', $output, $matches)) {
        return array_map('trim', explode(',', $matches[1]));
      }
    }
    catch (\Exception $e) {
      // Silently fail, standards check is informational.
    }

    return [];
  }

  /**
   * Gets detailed installation instructions.
   *
   * @return array<string, mixed>
   *   Array with installation steps.
   */
  protected function getInstallationInstructions(): array {
    return [
      'title' => (string) $this->t('How to install PHP CodeSniffer for Drupal'),
      'steps' => [
        [
          'command' => 'composer require --dev drupal/coder',
          'description' => (string) $this->t('Install drupal/coder package. This includes PHPCS, Drupal and DrupalPractice standards, and all required dependencies.'),
        ],
        [
          'command' => './vendor/bin/phpcs -i',
          'description' => (string) $this->t('Verify installation. You should see "Drupal" and "DrupalPractice" in the list of installed standards.'),
        ],
      ],
      'notes' => [
        (string) $this->t('The dealerdirect/phpcodesniffer-composer-installer package (included as dependency) automatically registers the standards paths.'),
        (string) $this->t('For Drupal 11 with PHP 8.3+, drupal/coder 9.x (currently alpha) will be required when stable.'),
        (string) $this->t('Consider also installing mglaman/phpstan-drupal for complementary static analysis.'),
      ],
      'documentation' => 'https://www.drupal.org/docs/develop/development-tools/php-codesniffer',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    return array_merge(
      $this->buildBasicConfigFields($config),
      $this->buildPerformanceFieldset($config),
      $this->buildDisplayFieldset($config),
      $this->buildBinaryLocationFieldset($config)
    );
  }

  /**
   * Builds the binary location fieldset.
   *
   * @param array<string, mixed> $config
   *   Current configuration values.
   *
   * @return array<string, mixed>
   *   Binary location fieldset form element.
   */
  private function buildBinaryLocationFieldset(array $config): array {
    $overrides = [];
    foreach (['phpcs', 'phpcbf'] as $name) {
      $path = trim((string) Settings::get('audit_' . $name . '_binary_path', ''));
      if ($path !== '') {
        $overrides[] = $name . ': ' . $path;
      }
    }

    return [
      'binary_location' => [
        '#type' => 'details',
        '#title' => $this->t('Binary location'),
        '#open' => FALSE,
        'binary_location_info' => [
          '#type' => 'item',
          '#markup' => $this->t("The analyzer auto-detects <code>phpcs</code> and <code>phpcbf</code> from <code>composer.json</code> (<code>config.bin-dir</code>) and the usual <code>vendor/bin/</code> and <code>bin/</code> locations. To use other executables, such as wrapper scripts, set their absolute paths in <code>settings.php</code> with <code>\$settings['audit_phpcs_binary_path']</code> and <code>\$settings['audit_phpcbf_binary_path']</code>. They cannot be set from this form, so that a configuration change cannot make the server run another program."),
        ],
        'binary_location_current' => [
          '#type' => 'item',
          '#title' => $this->t('Paths set in settings.php'),
          '#plain_text' => $overrides === [] ? $this->t('None') : implode(', ', $overrides),
        ],
      ],
    ];
  }

  /**
   * Builds basic configuration fields (extensions, severity, etc.).
   *
   * @param array<string, mixed> $config
   *   Current configuration values.
   *
   * @return array<string, mixed>
   *   Form elements array.
   */
  private function buildBasicConfigFields(array $config): array {
    return [
      'extensions' => [
        '#type' => 'textfield',
        '#title' => $this->t('File extensions to analyze'),
        '#description' => $this->ui->explanation([
          'text' => $this->t('Comma-separated list of file extensions.'),
          'recommended' => self::DEFAULT_EXTENSIONS,
          ['text' => $this->t('Includes all Drupal-specific extensions: PHP files, module files, install files, theme files, and info.yml. Markdown (.md) files are excluded to avoid false positives from code snippets in fenced blocks.')],
        ]),
        '#default_value' => $config['extensions'] ?? self::DEFAULT_EXTENSIONS,
        '#required' => TRUE,
      ],
      'min_severity' => [
        '#type' => 'select',
        '#title' => $this->t('Minimum severity level'),
        '#description' => $this->ui->explanation([
          'text' => $this->t('Only report issues with this severity or higher. Lower values show more issues.'),
          'recommended' => $this->t('5 for balanced analysis. Use 1 for strict (all issues), 8+ for critical only.'),
        ]),
        '#options' => $this->getSeverityOptions(),
        '#default_value' => $config['min_severity'] ?? self::DEFAULT_MIN_SEVERITY,
      ],
      'ignore_warnings' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore warnings (only show errors)'),
        '#description' => $this->ui->explanation([
          'text' => $this->t('When enabled, only coding standards errors will be reported. Warnings will be ignored.'),
          'recommended' => $this->t('Keep unchecked to see all issues. Enable only to focus on critical errors first in legacy codebases.'),
        ]),
        '#default_value' => $config['ignore_warnings'] ?? FALSE,
      ],
      'excluded_sniffs' => $this->buildExcludedSniffsField($config),
    ];
  }

  /**
   * Gets severity level options as a lookup map.
   *
   * @return array<int, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Severity options array.
   */
  private function getSeverityOptions(): array {
    return [
      1 => $this->t('1 - All issues (strictest)'),
      2 => $this->t('2 - Almost all'),
      3 => $this->t('3 - Minor issues and above'),
      4 => $this->t('4 - Moderate issues and above'),
      5 => $this->t('5 - Balanced (recommended)'),
      6 => $this->t('6 - Notable issues and above'),
      7 => $this->t('7 - Important issues only'),
      8 => $this->t('8 - Serious issues only'),
      9 => $this->t('9 - Critical issues only'),
      10 => $this->t('10 - Most critical only'),
    ];
  }

  /**
   * Builds the excluded sniffs checkboxes field.
   *
   * @param array<string, mixed> $config
   *   Current configuration values.
   *
   * @return array<string, mixed>
   *   Form element for excluded sniffs.
   */
  private function buildExcludedSniffsField(array $config): array {
    $sniff_options = $this->buildSniffOptions();
    $default_indices = $this->resolveStoredSniffIndices($config['excluded_sniffs'] ?? []);

    return [
      '#type' => 'checkboxes',
      '#title' => $this->t('Exclude specific rules'),
      '#description' => $this->ui->explanation([
        'text' => $this->t('Select rules to exclude from analysis. Useful for legacy code or specific project requirements.'),
        'recommended' => $this->t('Keep all enabled for new projects. For legacy migrations, temporarily exclude commenting rules.'),
      ]),
      '#options' => $sniff_options,
      '#default_value' => $default_indices,
    ];
  }

  /**
   * Builds sniff options from EXCLUDABLE_SNIFFS constant.
   *
   * @return array<int, string>
   *   Array of sniff options with numeric indices.
   */
  private function buildSniffOptions(): array {
    $sniff_list = array_keys(self::EXCLUDABLE_SNIFFS);
    return array_map(
      fn($sniff) => $sniff . ' - ' . self::EXCLUDABLE_SNIFFS[$sniff],
      array_combine(range(0, count($sniff_list) - 1), $sniff_list)
    );
  }

  /**
   * Resolves stored sniff names to numeric indices.
   *
   * @param list<string> $stored_sniffs
   *   Array of stored sniff names.
   *
   * @return array<int, int>
   *   Array of indices for default values.
   */
  private function resolveStoredSniffIndices(array $stored_sniffs): array {
    if (empty($stored_sniffs)) {
      return [];
    }

    $sniff_list = array_keys(self::EXCLUDABLE_SNIFFS);
    $default_indices = [];

    foreach ($stored_sniffs as $sniff) {
      $index = array_search($sniff, $sniff_list, TRUE);
      if ($index !== FALSE) {
        $default_indices[$index] = $index;
      }
    }

    return $default_indices;
  }

  /**
   * Builds performance settings fieldset.
   *
   * @param array<string, mixed> $config
   *   Current configuration values.
   *
   * @return array<string, mixed>
   *   Performance fieldset form element.
   */
  private function buildPerformanceFieldset(array $config): array {
    return [
      'performance' => [
        '#type' => 'details',
        '#title' => $this->t('Performance settings'),
        '#open' => FALSE,
        'parallel' => [
          '#type' => 'number',
          '#title' => $this->t('Parallel processes'),
          '#description' => $this->ui->explanation([
            'text' => $this->t('Number of parallel processes for analysis.'),
            'recommended' => $this->t('4-10 depending on server CPU cores. Higher values speed up analysis on large codebases.'),
          ]),
          '#default_value' => $config['parallel'] ?? self::DEFAULT_PARALLEL,
          '#min' => 1,
          '#max' => 20,
        ],
        'timeout_info' => [
          '#type' => 'item',
          '#markup' => $this->t('Execution timeout is configured globally in the <a href=":url">main audit settings</a>.', [
            ':url' => Url::fromRoute('audit.settings')->toString(),
          ]),
        ],
        'use_cache' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Enable caching'),
          '#description' => $this->t('Cache analysis results between runs. Significantly speeds up repeated analysis when only few files change.'),
          '#default_value' => $config['use_cache'] ?? TRUE,
        ],
      ],
    ];
  }

  /**
   * Builds display settings fieldset.
   *
   * @param array<string, mixed> $config
   *   Current configuration values.
   *
   * @return array<string, mixed>
   *   Display fieldset form element.
   */
  private function buildDisplayFieldset(array $config): array {
    return [
      'display' => [
        '#type' => 'details',
        '#title' => $this->t('Display settings'),
        '#open' => FALSE,
        'max_violations_display' => [
          '#type' => 'number',
          '#title' => $this->t('Maximum violations to display'),
          '#description' => $this->ui->explanation([
            'text' => $this->t('Limits violations shown in results.'),
            'recommended' => $this->t('2000. Set to 0 for unlimited (may slow down the interface with many violations).'),
          ]),
          '#default_value' => $config['max_violations_display'] ?? self::DEFAULT_MAX_VIOLATIONS,
          '#min' => 0,
          '#max' => 10000,
        ],
        'report_width' => [
          '#type' => 'number',
          '#title' => $this->t('Report width (characters)'),
          '#description' => $this->ui->explanation([
            'text' => $this->t('Maximum width for code snippets and messages.'),
            'recommended' => $this->t('120 characters.'),
          ]),
          '#default_value' => $config['report_width'] ?? self::DEFAULT_REPORT_WIDTH,
          '#min' => 80,
          '#max' => 200,
        ],
        'show_sniff_codes' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Show sniff codes in results'),
          '#description' => $this->t('Display the sniff identifier (e.g., Drupal.Commenting.DocComment) with each violation. Useful for understanding which rule was violated and for exclusion configuration.'),
          '#default_value' => $config['show_sniff_codes'] ?? TRUE,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    // Skip informational elements that should not be persisted to config.
    if ($key === 'timeout_info') {
      return NULL;
    }

    // Convert numeric indices back to sniff names for excluded_sniffs.
    if ($key === 'excluded_sniffs' && is_array($value)) {
      $sniff_list = array_keys(self::EXCLUDABLE_SNIFFS);
      $sniff_names = [];
      foreach ($value as $index => $checked) {
        // Checkboxes return 0 for unchecked, index for checked.
        if ($checked !== 0 && isset($sniff_list[$index])) {
          $sniff_names[] = $sniff_list[$index];
        }
      }
      return $sniff_names;
    }

    return $value;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $result = $this->executeAnalysis();

    // The project-config section never depends on the phpcs binary, so it
    // is attached to every result variant (normal, not-installed, no-code).
    $result['_files']['project_config'] = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
      'data' => $this->detectProjectConfig(),
    ];

    return $result;
  }

  /**
   * Runs the PHPCS binary and assembles the execution results.
   *
   * @return array<string, mixed>
   *   The analysis result, without the project_config section.
   */
  private function executeAnalysis(): array {
    // Check for critical requirements (PHPCS not installed).
    $phpcs_path = $this->findBinary('phpcs');
    if (!$phpcs_path) {
      return $this->createNotInstalledResult($this->checkRequirements());
    }

    // Validate Drupal standards availability.
    $standards_result = $this->validateDrupalStandards($phpcs_path);
    if ($standards_result instanceof \ArrayObject) {
      return (array) $standards_result;
    }

    // Load analysis configuration.
    $analysis_config = $this->loadAnalysisConfig();

    if (empty($analysis_config['paths_to_analyze'])) {
      return $this->createNoCodeResult();
    }

    // Execute PHPCS analysis across all paths. A run that produced no
    // report must not be read as a run that found no violations.
    try {
      $scan_results = $this->executeScan(
        $phpcs_path,
        $analysis_config,
        $standards_result
      );
    }
    catch (\RuntimeException $e) {
      return $this->createAnalysisFailedResult($e->getMessage());
    }

    // Build final output.
    return $this->buildAnalyzeOutput($scan_results, $analysis_config);
  }

  /**
   * Validates Drupal coding standards availability.
   *
   * @param string $phpcs_path
   *   Path to the PHPCS binary.
   *
   * @return string|null|\ArrayObject<string, mixed>
   *   The coder path (string) if standards are not registered but available on
   *   disk, NULL if standards are registered, or an ArrayObject wrapping the
   *   error result array if standards are not available.
   */
  private function validateDrupalStandards(string $phpcs_path): string|null|\ArrayObject {
    $standards = $this->getInstalledStandards($phpcs_path);
    $standards_registered = in_array('Drupal', $standards, TRUE) && in_array('DrupalPractice', $standards, TRUE);

    if ($standards_registered) {
      return NULL;
    }

    $coder_path = $this->findCoderStandardsPath();
    if (!$coder_path) {
      return new \ArrayObject($this->createStandardsNotInstalledResult($standards, $this->checkRequirements()));
    }

    $compatibility = $this->checkCoderCompatibility($coder_path);
    if (!$compatibility['compatible']) {
      return new \ArrayObject($this->createIncompatibleCoderResult($compatibility, $this->checkRequirements()));
    }

    return $coder_path;
  }

  /**
   * Loads all analysis configuration values.
   *
   * @return array<string, mixed>
   *   Configuration array with all analysis settings.
   */
  private function loadAnalysisConfig(): array {
    $config = $this->configFactory->get('audit_phpcs.settings');
    $audit_config = $this->configFactory->get('audit.settings');

    return $this->loadPhpcsSettings($config)
      + $this->loadExecutionSettings($config, $audit_config);
  }

  /**
   * Loads PHPCS-specific analysis settings.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The PHPCS settings configuration.
   *
   * @return array<string, mixed>
   *   PHPCS-specific configuration values.
   */
  private function loadPhpcsSettings($config): array {
    return [
      'extensions' => $config->get('extensions') ?? self::DEFAULT_EXTENSIONS,
      'min_severity' => (int) ($config->get('min_severity') ?? self::DEFAULT_MIN_SEVERITY),
      'ignore_warnings' => (bool) $config->get('ignore_warnings'),
      'max_violations' => (int) ($config->get('max_violations_display') ?? self::DEFAULT_MAX_VIOLATIONS),
      'show_sniff_codes' => (bool) ($config->get('show_sniff_codes') ?? TRUE),
      'excluded_sniffs' => array_filter($config->get('excluded_sniffs') ?? []),
    ];
  }

  /**
   * Loads execution and path settings for PHPCS analysis.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The PHPCS settings configuration.
   * @param \Drupal\Core\Config\ImmutableConfig $audit_config
   *   The audit settings configuration.
   *
   * @return array<string, mixed>
   *   Execution configuration values.
   */
  private function loadExecutionSettings($config, $audit_config): array {
    return [
      'timeout' => (int) ($audit_config->get('execution_timeout') ?? 60),
      'parallel' => (int) ($config->get('parallel') ?? self::DEFAULT_PARALLEL),
      'use_cache' => (bool) ($config->get('use_cache') ?? TRUE),
      'report_width' => (int) ($config->get('report_width') ?? self::DEFAULT_REPORT_WIDTH),
      'paths_to_analyze' => $this->getScanDirectories($audit_config),
      'exclude_patterns' => $this->getExcludePatterns(),
    ];
  }

  /**
   * Executes PHPCS scan across all configured paths.
   *
   * @param string $phpcs_path
   *   Path to the PHPCS binary.
   * @param array<string, mixed> $analysis_config
   *   The analysis configuration.
   * @param string|null|\ArrayObject<string, mixed> $coder_path
   *   Path to the Coder standards, or NULL if registered.
   *
   * @return array<string, mixed>
   *   Scan results with results, counts, and violation data.
   */
  private function executeScan(string $phpcs_path, array $analysis_config, string|null|\ArrayObject $coder_path): array {
    $results = [];
    $total_errors = 0;
    $total_warnings = 0;
    $total_fixable = 0;
    /** @var array<string, array<string, int>> $files_with_violations */
    $files_with_violations = [];
    /** @var array<string, int> $violations_by_sniff */
    $violations_by_sniff = [];

    $effective_coder_path = ($coder_path instanceof \ArrayObject) ? NULL : $coder_path;

    // Build a single PHPCS command with all paths instead of running
    // a separate process per directory. PHPCS natively accepts multiple
    // path arguments, reducing process overhead.
    $command = $this->buildMultiPathCommand(
      $phpcs_path,
      $analysis_config['paths_to_analyze'],
      $analysis_config['extensions'],
      $analysis_config['min_severity'],
      $analysis_config['ignore_warnings'],
      $analysis_config['exclude_patterns'],
      $analysis_config['parallel'],
      $analysis_config['use_cache'],
      $analysis_config['report_width'],
      $analysis_config['show_sniff_codes'],
      $analysis_config['excluded_sniffs'],
      $effective_coder_path
    );

    $output_json = $this->runPhpcsProcess($command, $analysis_config['timeout']);
    $this->processPhpcsOutput(
      $output_json,
      $results,
      $total_errors,
      $total_warnings,
      $total_fixable,
      $files_with_violations,
      $violations_by_sniff,
      $analysis_config['ignore_warnings'],
      $analysis_config['show_sniff_codes']
    );

    arsort($violations_by_sniff);

    return [
      'results' => $results,
      'total_errors' => $total_errors,
      'total_warnings' => $total_warnings,
      'total_fixable' => $total_fixable,
      'files_with_violations' => $files_with_violations,
      'violations_by_sniff' => $violations_by_sniff,
    ];
  }

  /**
   * Builds a PHPCS command with multiple paths.
   *
   * PHPCS accepts multiple path arguments in a single invocation.
   * This avoids the overhead of spawning separate processes per directory.
   *
   * @param string $phpcs_path
   *   Path to PHPCS binary.
   * @param array<int, string> $paths
   *   Array of paths to analyze.
   * @param string $extensions
   *   File extensions to analyze.
   * @param int $min_severity
   *   Minimum severity level.
   * @param bool $ignore_warnings
   *   Whether to ignore warnings.
   * @param array<int, string> $exclude_patterns
   *   Patterns to exclude.
   * @param int $parallel
   *   Number of parallel processes.
   * @param bool $use_cache
   *   Whether to use caching.
   * @param int $report_width
   *   Report width.
   * @param bool $show_sniff_codes
   *   Whether to show sniff codes.
   * @param array<int, string> $excluded_sniffs
   *   Sniffs to exclude.
   * @param string|null $coder_path
   *   Path to coder standards, or NULL.
   *
   * @return array<int, string>
   *   The command array.
   */
  protected function buildMultiPathCommand(
    string $phpcs_path,
    array $paths,
    string $extensions,
    int $min_severity,
    bool $ignore_warnings,
    array $exclude_patterns,
    int $parallel,
    bool $use_cache,
    int $report_width,
    bool $show_sniff_codes,
    array $excluded_sniffs,
    ?string $coder_path = NULL,
  ): array {
    $command = [
      $phpcs_path,
      $this->buildStandardArg($coder_path),
      '--report=json',
      '--extensions=' . $extensions,
      '--report-width=' . $report_width,
    ];

    $command = array_merge(
      $command,
      $this->buildOptionalFlags(
        $parallel,
        $use_cache,
        $min_severity,
        $ignore_warnings,
        $show_sniff_codes,
        $exclude_patterns,
        $excluded_sniffs,
      )
    );

    // Append all paths as separate arguments.
    foreach ($paths as $path) {
      $command[] = $path;
    }

    return $command;
  }

  /**
   * Runs a PHPCS process and returns its JSON output.
   *
   * @param array<int, string> $command
   *   The command to execute.
   * @param int $timeout
   *   The process timeout in seconds.
   *
   * @return string
   *   The JSON report from PHPCS.
   *
   * @throws \RuntimeException
   *   When PHPCS times out or does not produce a JSON report, for instance
   *   when it runs out of memory or cannot load a standard.
   */
  protected function runPhpcsProcess(array $command, int $timeout): string {
    $process = new Process($command);
    $process->setTimeout($timeout);
    try {
      $process->run();
    }
    catch (ProcessTimedOutException) {
      throw new \RuntimeException(sprintf('PHPCS did not finish within %d seconds. Increase the execution timeout in the audit settings.', $timeout));
    }

    // The exit code is not used to detect failures: PHPCS returns non-zero
    // codes when it finds violations, and their meaning changed in 4.x.
    $output_json = $process->getOutput();
    $report = json_decode($output_json, TRUE);
    if (!is_array($report) || !isset($report['totals'], $report['files'])) {
      $error_output = trim($process->getErrorOutput() ?: $output_json);
      throw new \RuntimeException(sprintf('PHPCS exited with code %d without producing a report: %s', (int) $process->getExitCode(), mb_substr($error_output, 0, 500)));
    }

    return $output_json;
  }

  /**
   * Builds the final analyze() output from scan results.
   *
   * @param array<string, mixed> $scan_results
   *   The scan results from executeScan().
   * @param array<string, mixed> $analysis_config
   *   The analysis configuration.
   *
   * @return array<string, mixed>
   *   The structured analysis output.
   */
  private function buildAnalyzeOutput(array $scan_results, array $analysis_config): array {
    /** @var array<int, array<string, mixed>> $results */
    $results = (array) ($scan_results['results'] ?? []);
    $total_errors = $scan_results['total_errors'];
    $total_warnings = $scan_results['total_warnings'];
    $total_fixable = $scan_results['total_fixable'];
    $files_with_violations = $scan_results['files_with_violations'];
    $violations_by_sniff = $scan_results['violations_by_sniff'];
    $paths_to_analyze = $analysis_config['paths_to_analyze'];

    if (empty($results)) {
      $results[] = $this->createResultItem(
        'info',
        'PHPCS_NO_VIOLATIONS',
        (string) $this->t('Excellent! No coding standards violations found.'),
        ['paths_analyzed' => $paths_to_analyze]
      );
    }

    $violations_file = $this->createResult(
      $results,
      $total_errors,
      $total_warnings,
      ($total_errors === 0 && $total_warnings === 0) ? 1 : 0
    );

    $stats = [
      'available' => TRUE,
      'total_errors' => $total_errors,
      'total_warnings' => $total_warnings,
      'total_fixable' => $total_fixable,
      'total_violations' => $total_errors + $total_warnings,
      'files_analyzed' => $this->countFilesInPaths($paths_to_analyze, $analysis_config['extensions'], $analysis_config['exclude_patterns']),
      'files_with_violations' => count($files_with_violations),
      'paths_analyzed' => count($paths_to_analyze),
      'paths_list' => $paths_to_analyze,
      'violations_by_file' => $files_with_violations,
      'violations_by_sniff' => array_slice($violations_by_sniff, 0, 20, TRUE),
      'config' => [
        'extensions' => $analysis_config['extensions'],
        'min_severity' => $analysis_config['min_severity'],
        'ignore_warnings' => $analysis_config['ignore_warnings'],
        'excluded_sniffs' => $analysis_config['excluded_sniffs'],
        'parallel' => $analysis_config['parallel'],
        'use_cache' => $analysis_config['use_cache'],
        'max_violations_display' => $analysis_config['max_violations'],
        'show_sniff_codes' => $analysis_config['show_sniff_codes'],
      ],
      'standards' => ['Drupal', 'DrupalPractice'],
      'phpcbf_available' => $this->findBinary('phpcbf') !== NULL,
      'errors_count' => $total_errors,
      'warnings_count' => $total_warnings,
    ];

    $summary_file = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
      'data' => [
        'files_analyzed' => $stats['files_analyzed'],
        'files_with_violations' => count($files_with_violations),
        'paths_list' => $paths_to_analyze,
        'violations_by_sniff' => $stats['violations_by_sniff'],
        'config' => $stats['config'],
        'total_errors' => $total_errors,
        'total_warnings' => $total_warnings,
        'total_fixable' => $total_fixable,
        'phpcbf_available' => $stats['phpcbf_available'],
      ],
    ];

    return [
      '_files' => [
        'violations' => $violations_file,
        'summary' => $summary_file,
      ],
      'score' => $this->calculateScores($stats),
      'stats' => $stats,
    ];
  }

  /**
   * Creates result when PHPCS is not installed.
   *
   * @param array<int, string|\Drupal\Core\Render\Markup> $requirements
   *   Requirements warnings.
   *
   * @return array<string, mixed>
   *   Result array.
   */
  protected function createNotInstalledResult(array $requirements): array {
    $instructions = $this->getInstallationInstructions();

    $results = [];
    $results[] = $this->createResultItem(
      'error',
      'PHPCS_NOT_INSTALLED',
      (string) $this->t('PHP CodeSniffer is not installed'),
      [
        'requirements' => $requirements,
        'installation' => $instructions,
      ]
    );

    return [
      '_files' => [
        'violations' => $this->createResult($results, 1, 0, 0),
        'summary' => $this->buildSummaryFile([
          'installation_instructions' => $instructions,
          'requirements' => $requirements,
        ]),
      ],
      'score' => $this->createEmptyScores((string) $this->t('PHPCS not installed')),
      'stats' => [
        'available' => FALSE,
        'installation_instructions' => $instructions,
      ],
    ];
  }

  /**
   * Creates result when PHPCS ran but did not produce a report.
   *
   * @param string $reason
   *   Why the analysis failed.
   *
   * @return array<string, mixed>
   *   Result array.
   */
  protected function createAnalysisFailedResult(string $reason): array {
    // Messages are plain text, escaped when rendered.
    $message = strtr((string) $this->t('The PHPCS analysis failed, so no violations could be counted: @reason'), ['@reason' => $reason]);

    return [
      '_files' => [
        'violations' => $this->createResult([$this->createResultItem('error', 'PHPCS_ANALYSIS_FAILED', $message, [])], 1, 0, 0),
        'summary' => [
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
          'results' => [],
          'data' => [],
        ],
      ],
      'score' => $this->createEmptyScores((string) $this->t('PHPCS analysis failed')),
      'stats' => [
        'available' => TRUE,
        'analysis_failed' => $reason,
      ],
    ];
  }

  /**
   * Creates result when Drupal standards are not installed.
   *
   * @param list<string> $installed_standards
   *   List of currently installed standards.
   * @param array<int, string|\Drupal\Core\Render\Markup> $requirements
   *   Requirements warnings.
   *
   * @return array<string, mixed>
   *   Result array.
   */
  protected function createStandardsNotInstalledResult(array $installed_standards, array $requirements): array {
    $instructions = $this->getInstallationInstructions();

    $results = [];
    $results[] = $this->createResultItem(
      'error',
      'DRUPAL_STANDARDS_NOT_INSTALLED',
      (string) $this->t('Drupal coding standards are not properly installed'),
      [
        'requirements' => $requirements,
        'installed_standards' => $installed_standards,
        'required_standards' => ['Drupal', 'DrupalPractice'],
        'installation' => $instructions,
      ]
    );

    return [
      '_files' => [
        'violations' => $this->createResult($results, 1, 0, 0),
        'summary' => $this->buildSummaryFile([
          'installed_standards' => $installed_standards,
          'installation_instructions' => $instructions,
          'requirements' => $requirements,
        ]),
      ],
      'score' => $this->createEmptyScores((string) $this->t('Drupal standards not installed')),
      'stats' => [
        'available' => FALSE,
        'installed_standards' => $installed_standards,
        'installation_instructions' => $instructions,
      ],
    ];
  }

  /**
   * Creates result when drupal/coder is incompatible with PHPCS version.
   *
   * @param array<string, bool|string|null> $compatibility
   *   Compatibility check results.
   * @param array<int, string|\Drupal\Core\Render\Markup> $requirements
   *   Requirements warnings.
   *
   * @return array<string, mixed>
   *   Result array.
   */
  protected function createIncompatibleCoderResult(array $compatibility, array $requirements): array {
    $results = [];
    $results[] = $this->createResultItem(
      'error',
      'INCOMPATIBLE_CODER_VERSION',
      (string) $this->t('Incompatible drupal/coder version'),
      [
        'requirements' => $requirements,
        'coder_version' => $compatibility['coder_version'],
        'phpcs_version' => $compatibility['phpcs_version'],
        'solution' => $this->plainText($this->t('Update drupal/coder to a version compatible with PHP_CodeSniffer @phpcs. Run: composer require --dev drupal/coder:^8.3.0 dealerdirect/phpcodesniffer-composer-installer', [
          '@phpcs' => (string) $compatibility['phpcs_version'],
        ])),
      ]
    );

    return [
      '_files' => [
        'violations' => $this->createResult($results, 1, 0, 0),
        'summary' => $this->buildSummaryFile([
          'coder_version' => $compatibility['coder_version'],
          'phpcs_version' => $compatibility['phpcs_version'],
          'upgrade_command' => 'composer require --dev drupal/coder:^8.3.0 dealerdirect/phpcodesniffer-composer-installer',
        ]),
      ],
      'score' => $this->createEmptyScores((string) $this->t('Incompatible drupal/coder version')),
      'stats' => [
        'available' => FALSE,
        'incompatible_coder' => TRUE,
        'coder_version' => $compatibility['coder_version'],
        'phpcs_version' => $compatibility['phpcs_version'],
        'upgrade_command' => 'composer require --dev drupal/coder:^8.3.0 dealerdirect/phpcodesniffer-composer-installer',
      ],
    ];
  }

  /**
   * Builds the summary section for an analysis that did not run.
   *
   * @param array<string, mixed> $data
   *   The summary data.
   *
   * @return array<string, mixed>
   *   The section with empty counters and results.
   */
  private function buildSummaryFile(array $data): array {
    return [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
      'data' => $data,
    ];
  }

  /**
   * Creates result when no code is found to analyze.
   *
   * @return array<string, mixed>
   *   Result array.
   */
  protected function createNoCodeResult(): array {
    $results = [];
    $results[] = $this->createResultItem(
      'info',
      'NO_CUSTOM_CODE',
      (string) $this->t('No custom code found to analyze'),
      [
        'suggestion' => (string) $this->t('Check the "Directories to scan" setting in the main Audit configuration.'),
      ]
    );

    return [
      '_files' => [
        'violations' => $this->createResult($results, 0, 0, 0),
        'summary' => [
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
   * Detects the project-level PHPCS configuration and its rulesets.
   *
   * Reads the phpcs.xml committed to the repository (which this analyzer does
   * not use for execution, as it always enforces Drupal + DrupalPractice) to
   * report whether coding standards are configured as a project quality gate.
   *
   * @return array<string, mixed>
   *   Detection data with keys: config_file (relative path or NULL),
   *   has_drupal and has_drupal_practice (booleans).
   */
  protected function detectProjectConfig(): array {
    $data = [
      'config_file' => NULL,
      'has_drupal' => FALSE,
      'has_drupal_practice' => FALSE,
    ];

    $config_path = $this->findProjectFile(self::PROJECT_CONFIG_CANDIDATES);
    if ($config_path !== NULL) {
      $data['config_file'] = $this->stripProjectRoot($config_path);
      $data = array_merge($data, $this->parsePhpcsRulesets($this->readProjectFile($config_path)));
    }

    return $data;
  }

  /**
   * Detects which rulesets a phpcs.xml references.
   *
   * @param string $xml
   *   The raw file contents.
   *
   * @return array<string, bool>
   *   Flags 'has_drupal' and 'has_drupal_practice'.
   */
  protected function parsePhpcsRulesets(string $xml): array {
    $rules = [];
    if (preg_match_all('/<rule\s+ref="([^"]+)"/i', $xml, $m) > 0) {
      $rules = $m[1];
    }
    $has = static fn (string $needle): bool => array_filter(
      $rules,
      static fn (string $ref): bool => strcasecmp($ref, $needle) === 0,
    ) !== [];
    return [
      'has_drupal' => $has('Drupal'),
      'has_drupal_practice' => $has('DrupalPractice'),
    ];
  }

  /**
   * Counts files in paths matching extensions.
   *
   * Skips the files PHPCS skips for the same exclude patterns (passed to it
   * as --ignore), so the count matches the files actually analyzed.
   *
   * @param array<int, string> $paths
   *   Paths to count files in.
   * @param string $extensions
   *   Comma-separated extensions.
   * @param array<int, string> $exclude_patterns
   *   The patterns passed to PHPCS as --ignore.
   *
   * @return int
   *   Approximate file count.
   */
  protected function countFilesInPaths(array $paths, string $extensions, array $exclude_patterns = []): int {
    $count = 0;
    $ext_array = explode(',', $extensions);

    foreach ($paths as $path) {
      if (!is_dir($path)) {
        continue;
      }

      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS)
      );

      foreach ($iterator as $file) {
        if ($file->isFile() && !$this->isIgnoredByPhpcs($file->getPathname(), $exclude_patterns)) {
          $filename = $file->getFilename();
          // PHPCS never processes files whose name starts with a dot, such
          // as .gitlab-ci.yml (Filter::shouldProcessFile()).
          if (str_starts_with($filename, '.')) {
            continue;
          }
          // Handle compound extensions like info.yml.
          foreach ($ext_array as $check_ext) {
            if (str_ends_with($filename, '.' . $check_ext)) {
              $count++;
              break;
            }
          }
        }
      }
    }

    return $count;
  }

  /**
   * Checks a file path against --ignore patterns the way PHPCS does.
   *
   * Mirrors PHP_CodeSniffer\Filters\Filter::shouldIgnorePath() for absolute
   * patterns: "*" means any characters, and the pattern is matched anywhere
   * in the absolute path, case-insensitively.
   *
   * @param string $path
   *   The absolute file path.
   * @param array<int, string> $patterns
   *   The patterns passed to PHPCS as --ignore.
   *
   * @return bool
   *   TRUE if PHPCS would ignore the file.
   */
  protected function isIgnoredByPhpcs(string $path, array $patterns): bool {
    foreach ($patterns as $pattern) {
      if (preg_match('`' . strtr($pattern, ['\\,' => ',', '*' => '.*']) . '`i', $path) === 1) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Builds the --standard argument for PHPCS.
   *
   * @param string|null $coder_path
   *   Path to coder_sniffer directory, or NULL if registered.
   *
   * @return string
   *   The --standard argument value.
   */
  private function buildStandardArg(?string $coder_path): string {
    if ($coder_path !== NULL) {
      return '--standard=' . $coder_path . '/Drupal,' . $coder_path . '/DrupalPractice';
    }
    return '--standard=Drupal,DrupalPractice';
  }

  /**
   * Builds optional command-line flags for PHPCS.
   *
   * @param int $parallel
   *   Number of parallel processes.
   * @param bool $use_cache
   *   Whether to use caching.
   * @param int $min_severity
   *   Minimum severity level.
   * @param bool $ignore_warnings
   *   Whether to ignore warnings.
   * @param bool $show_sniff_codes
   *   Whether to include sniff codes.
   * @param array<int, string> $exclude_patterns
   *   Patterns to exclude.
   * @param array<int, string> $excluded_sniffs
   *   Sniffs to exclude.
   *
   * @return list<string>
   *   Array of optional command flags.
   */
  private function buildOptionalFlags(
    int $parallel,
    bool $use_cache,
    int $min_severity,
    bool $ignore_warnings,
    bool $show_sniff_codes,
    array $exclude_patterns,
    array $excluded_sniffs,
  ): array {
    $flags = [];

    if ($parallel > 1) {
      $flags[] = '--parallel=' . $parallel;
    }
    if ($use_cache) {
      $flags[] = '--cache=' . $this->getToolTempDirectory('phpcs') . '/cache';
    }
    if ($min_severity > 1) {
      $flags[] = '--severity=' . $min_severity;
    }
    if ($ignore_warnings) {
      $flags[] = '-n';
    }
    if ($show_sniff_codes) {
      $flags[] = '-s';
    }
    if (!empty($exclude_patterns)) {
      $flags[] = '--ignore=' . implode(',', $exclude_patterns);
    }
    if (!empty($excluded_sniffs)) {
      $flags[] = '--exclude=' . implode(',', $excluded_sniffs);
    }

    return $flags;
  }

  /**
   * Processes PHPCS JSON output.
   *
   * @param string $json_output
   *   The JSON output from PHPCS.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param int &$total_errors
   *   Total errors counter.
   * @param int &$total_warnings
   *   Total warnings counter.
   * @param int &$total_fixable
   *   Total fixable issues counter.
   * @param array<string, array<string, int>> &$files_with_violations
   *   Files with violations array.
   * @param array<string, int> &$violations_by_sniff
   *   Violations grouped by sniff.
   * @param bool $ignore_warnings
   *   Whether warnings are being ignored.
   * @param bool $show_sniff_codes
   *   Whether to include sniff codes.
   */
  protected function processPhpcsOutput(
    string $json_output,
    array &$results,
    int &$total_errors,
    int &$total_warnings,
    int &$total_fixable,
    array &$files_with_violations,
    array &$violations_by_sniff,
    bool $ignore_warnings,
    bool $show_sniff_codes,
  ): void {
    $phpcs_results = json_decode($json_output, TRUE);

    if (!$phpcs_results || !isset($phpcs_results['files'])) {
      return;
    }

    // Get totals from PHPCS summary if available.
    if (isset($phpcs_results['totals'])) {
      $total_fixable += (int) ($phpcs_results['totals']['fixable'] ?? 0);
    }

    foreach ($phpcs_results['files'] as $file => $file_data) {
      $relative_file = $this->resolveRelativePath($file);

      $this->processFileStats(
        $file_data,
        $relative_file,
        $total_errors,
        $total_warnings,
        $files_with_violations,
        $ignore_warnings,
      );

      $this->processFileMessages(
        $file_data,
        $file,
        $relative_file,
        $results,
        $violations_by_sniff,
        $ignore_warnings,
      );
    }
  }

  /**
   * Resolves an absolute file path to a relative path.
   *
   * Strips the DRUPAL_ROOT or its parent directory from the path.
   *
   * @param string $file
   *   The absolute file path.
   *
   * @return string
   *   The relative file path.
   */
  private function resolveRelativePath(string $file): string {
    $relative = str_replace(DRUPAL_ROOT . '/', '', $file);
    return str_replace(dirname(DRUPAL_ROOT) . '/', '', $relative);
  }

  /**
   * Processes file-level statistics from PHPCS output.
   *
   * Accumulates error and warning counts, and tracks files with violations.
   *
   * @param array<string, mixed> $file_data
   *   The PHPCS file data containing errors, warnings, and fixable counts.
   * @param string $relative_file
   *   The relative file path for reporting.
   * @param int &$total_errors
   *   Total errors counter (accumulated).
   * @param int &$total_warnings
   *   Total warnings counter (accumulated).
   * @param array<string, array<string, int>> &$files_with_violations
   *   Files with violations array (accumulated).
   * @param bool $ignore_warnings
   *   Whether warnings are being ignored.
   */
  private function processFileStats(
    array $file_data,
    string $relative_file,
    int &$total_errors,
    int &$total_warnings,
    array &$files_with_violations,
    bool $ignore_warnings,
  ): void {
    $file_errors = (int) ($file_data['errors'] ?? 0);
    $file_warnings = $ignore_warnings ? 0 : (int) ($file_data['warnings'] ?? 0);

    if ($file_errors > 0 || $file_warnings > 0) {
      $files_with_violations[$relative_file] = [
        'errors' => $file_errors,
        'warnings' => $file_warnings,
        'fixable' => (int) ($file_data['fixable'] ?? 0),
      ];
    }

    $total_errors += $file_errors;
    if (!$ignore_warnings) {
      $total_warnings += (int) ($file_data['warnings'] ?? 0);
    }
  }

  /**
   * Processes individual violation messages from a single file.
   *
   * Iterates over messages, tracks sniff counts, and creates result items.
   *
   * @param array<string, mixed> $file_data
   *   The PHPCS file data containing messages.
   * @param string $absolute_file
   *   The absolute file path (for code context extraction).
   * @param string $relative_file
   *   The relative file path for reporting.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param array<string, int> &$violations_by_sniff
   *   Violations grouped by sniff (accumulated).
   * @param bool $ignore_warnings
   *   Whether warnings are being ignored.
   */
  private function processFileMessages(
    array $file_data,
    string $absolute_file,
    string $relative_file,
    array &$results,
    array &$violations_by_sniff,
    bool $ignore_warnings,
  ): void {
    foreach ($file_data['messages'] ?? [] as $message) {
      $is_warning = ($message['type'] ?? 'ERROR') === 'WARNING';

      if ($is_warning && $ignore_warnings) {
        continue;
      }

      $sniff_code = (string) ($message['source'] ?? 'Unknown');
      $violations_by_sniff[$sniff_code] = ($violations_by_sniff[$sniff_code] ?? 0) + 1;

      $results[] = $this->buildViolationResult(
        $message,
        $absolute_file,
        $relative_file,
        $is_warning,
        $sniff_code,
      );
    }
  }

  /**
   * Builds a single violation result item from a PHPCS message.
   *
   * @param array<string, mixed> $message
   *   The PHPCS message data.
   * @param string $absolute_file
   *   The absolute file path (for code context extraction).
   * @param string $relative_file
   *   The relative file path for reporting.
   * @param bool $is_warning
   *   Whether this message is a warning (vs error).
   * @param string $sniff_code
   *   The sniff code identifier.
   *
   * @return array<string, mixed>
   *   A result item array.
   */
  private function buildViolationResult(
    array $message,
    string $absolute_file,
    string $relative_file,
    bool $is_warning,
    string $sniff_code,
  ): array {
    $severity = $is_warning ? 'warning' : 'error';
    $details = $this->extractViolationDetails(
      $message,
      $absolute_file,
      $relative_file,
      $sniff_code,
    );

    return $this->createResultItem(
      $severity,
      'PHPCS_VIOLATION',
      $this->t('@type: @message', [
        '@type' => $details['type'],
        '@message' => $this->truncateMessage($details['message'], 100),
      ]),
      $details
    );
  }

  /**
   * Extracts violation details from a PHPCS message.
   *
   * @param array<string, mixed> $message
   *   The PHPCS message data.
   * @param string $absolute_file
   *   The absolute file path.
   * @param string $relative_file
   *   The relative file path for reporting.
   * @param string $sniff_code
   *   The sniff code identifier.
   *
   * @return array<string, mixed>
   *   Details array with normalized message data.
   */
  private function extractViolationDetails(
    array $message,
    string $absolute_file,
    string $relative_file,
    string $sniff_code,
  ): array {
    $line_number = $message['line'] ?? 0;

    return [
      'file' => $relative_file,
      'file_absolute' => $absolute_file,
      'line' => $line_number,
      'column' => $message['column'] ?? 0,
      'type' => $message['type'] ?? 'ERROR',
      'message' => $message['message'] ?? '',
      'source' => $sniff_code,
      'severity' => $message['severity'] ?? 5,
      'fixable' => $message['fixable'] ?? FALSE,
      'code_context' => $this->extractCodeContext($absolute_file, $line_number),
    ];
  }

  /**
   * Extracts code context around a specific line.
   *
   * @param string $file_path
   *   Full path to the file.
   * @param int $line_number
   *   The line number (1-based).
   * @param int $context_lines
   *   Number of lines before and after to include.
   *
   * @return array<string, mixed>|null
   *   Array with 'lines' and 'highlight_line', or NULL if file unreadable.
   */
  protected function extractCodeContext(string $file_path, int $line_number, int $context_lines = 2): ?array {
    if (!file_exists($file_path) || !is_readable($file_path) || $line_number < 1) {
      return NULL;
    }

    try {
      // Cache file contents to avoid re-reading the same file for every
      // violation. Multiple violations in the same file reuse the cache.
      static $file_cache = [];
      if (!isset($file_cache[$file_path])) {
        $contents = file($file_path, FILE_IGNORE_NEW_LINES);
        if ($contents === FALSE) {
          return NULL;
        }
        $file_cache[$file_path] = $contents;
      }
      $file_lines = $file_cache[$file_path];
      $total_lines = count($file_lines);

      $start_line = max(1, $line_number - $context_lines);
      $end_line = min($total_lines, $line_number + $context_lines);

      $lines = [];
      for ($i = $start_line; $i <= $end_line; $i++) {
        $lines[] = [
          'number' => $i,
          'content' => $file_lines[$i - 1] ?? '',
          'is_highlight' => ($i === $line_number),
        ];
      }

      return [
        'lines' => $lines,
        'highlight_line' => $line_number,
        'start_line' => $start_line,
        'end_line' => $end_line,
      ];
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * Truncates a message for summary display.
   *
   * @param string $message
   *   The message to truncate.
   * @param int $length
   *   Maximum length.
   *
   * @return string
   *   Truncated message.
   */
  protected function truncateMessage(string $message, int $length): string {
    if (strlen($message) <= $length) {
      return $message;
    }
    return substr($message, 0, $length - 3) . '...';
  }

  /**
   * Gets a generic/grouped label for PHPCS violations based on sniff code.
   *
   * @param string $sniff
   *   The sniff code (e.g., "Drupal.Commenting.DocComment").
   * @param string $message
   *   The violation message.
   *
   * @return string
   *   Generic label for grouping in facets.
   */
  protected function getViolationLabel(string $sniff, string $message): string {
    $sniff_lower = strtolower($sniff);

    foreach ($this->getViolationLabelMap() as $pattern => $label) {
      if (str_contains($sniff_lower, $pattern)) {
        return $label;
      }
    }

    return (string) $this->t('Coding standard violation');
  }

  /**
   * Returns the ordered map of sniff patterns to violation labels.
   *
   * Order matters: more specific patterns must appear before generic ones
   * (e.g. 'commenting.doccomment' before 'commenting').
   *
   * @return array<string, string>
   *   Pattern-to-label map with sniff substring patterns as keys.
   */
  private function getViolationLabelMap(): array {
    return [
      // Commenting/Documentation (specific before generic).
      'commenting.doccomment' => (string) $this->t('DocBlock format issue'),
      'commenting.functioncomment' => (string) $this->t('Function comment issue'),
      'commenting.filecomment' => (string) $this->t('File comment issue'),
      'commenting' => (string) $this->t('Comment/documentation issue'),
      // Naming conventions.
      'namingconventions' => (string) $this->t('Naming convention violation'),
      // Formatting/whitespace.
      'linelength' => (string) $this->t('Line too long'),
      'whitespace' => (string) $this->t('Formatting/whitespace issue'),
      'formatting' => (string) $this->t('Formatting/whitespace issue'),
      // Array syntax.
      'array' => (string) $this->t('Array syntax issue'),
      // Control structures.
      'controlstructures' => (string) $this->t('Control structure issue'),
      // Functions.
      'functions' => (string) $this->t('Function declaration issue'),
      // Classes.
      'classes' => (string) $this->t('Class declaration issue'),
      // Files.
      'files' => (string) $this->t('File structure issue'),
      // DrupalPractice specific (specific before generic).
      'drupalpractice.objects.globaldrupal' => (string) $this->t('Global Drupal usage'),
      'drupalpractice.codeanalysis' => (string) $this->t('Code analysis issue'),
      'drupalpractice' => (string) $this->t('Drupal best practice issue'),
      // Strings.
      'strings' => (string) $this->t('String handling issue'),
      // Operators.
      'operators' => (string) $this->t('Operator usage issue'),
      // Scope.
      'scope' => (string) $this->t('Scope issue'),
      // Generic Drupal standard fallback.
      'drupal.' => (string) $this->t('Drupal coding standard violation'),
    ];
  }

  /**
   * Gets fix suggestion for PHPCS violations.
   *
   * @param string $sniff
   *   The sniff code.
   * @param string $message
   *   The violation message.
   * @param bool $fixable
   *   Whether the issue is auto-fixable.
   *
   * @return string
   *   HTML fix suggestion.
   */
  protected function getViolationFix(string $sniff, string $message, bool $fixable): string {
    $sniff_lower = strtolower($sniff);

    // Auto-fixable issues.
    if ($fixable) {
      $fix = (string) $this->t('This issue can be automatically fixed. Run: <code>./vendor/bin/phpcbf path/to/file.php</code>');
      return $fix;
    }

    // Commenting issues.
    if (str_contains($sniff_lower, 'commenting.doccomment')) {
      return (string) $this->t('Review and fix the DocBlock format. Ensure proper tags (@param, @return, @throws) and formatting according to Drupal standards.');
    }
    if (str_contains($sniff_lower, 'commenting.functioncomment')) {
      return (string) $this->t('Add or fix the function/method documentation. Include @param for each parameter and @return for the return value.');
    }
    if (str_contains($sniff_lower, 'commenting.filecomment')) {
      return (string) $this->t('Add a file-level DocBlock at the top of the file with @file tag describing the file purpose.');
    }

    // Naming conventions.
    if (str_contains($sniff_lower, 'namingconventions')) {
      return (string) $this->t('Rename the element to follow Drupal naming conventions: lowerCamelCase for variables/functions, UpperCamelCase for classes.');
    }

    // Line length.
    if (str_contains($sniff_lower, 'linelength')) {
      return (string) $this->t('Break the line to be under 80 characters. Consider extracting complex expressions into variables.');
    }

    // Global Drupal usage.
    if (str_contains($sniff_lower, 'globaldrupal')) {
      return (string) $this->t('Use dependency injection instead of \\Drupal::service(). Inject the service through the constructor or create() method.');
    }

    // Array syntax.
    if (str_contains($sniff_lower, 'array')) {
      return (string) $this->t('Use short array syntax [] instead of array(). Ensure proper indentation and trailing commas.');
    }

    // Generic fix suggestion.
    return (string) $this->t('Review the Drupal coding standards documentation at <a href=":url" target="_blank">drupal.org/docs/develop/standards</a>.', [
      ':url' => 'https://www.drupal.org/docs/develop/standards',
    ]);
  }

  /**
   * Gets dynamic tags for PHPCS violations based on sniff code.
   *
   * @param string $sniff
   *   The sniff code.
   * @param string $severity
   *   The severity (error or warning).
   * @param bool $fixable
   *   Whether the issue is auto-fixable.
   *
   * @return list<string>
   *   Array of tags.
   */
  protected function getViolationTags(string $sniff, string $severity, bool $fixable): array {
    $tags = ['phpcs', $severity];
    $sniff_lower = strtolower($sniff);

    $tags = array_merge($tags, $this->matchSniffTags($sniff_lower));

    if ($fixable) {
      $tags[] = 'auto-fixable';
    }

    return $tags;
  }

  /**
   * Matches sniff keywords to their corresponding tags.
   *
   * @param string $sniff_lower
   *   The lowercased sniff code.
   *
   * @return list<string>
   *   Array of matched tags.
   */
  private function matchSniffTags(string $sniff_lower): array {
    $keyword_tag_map = [
      'commenting' => 'documentation',
      'naming' => 'naming',
      'whitespace' => 'formatting',
      'formatting' => 'formatting',
      'linelength' => 'formatting',
      'drupalpractice' => 'best-practice',
      'array' => 'array',
      'controlstructures' => 'control-flow',
      'functions' => 'function',
      'classes' => 'class',
    ];

    $matched = [];
    foreach ($keyword_tag_map as $keyword => $tag) {
      if (str_contains($sniff_lower, $keyword)) {
        $matched[$tag] = $tag;
      }
    }

    return array_values($matched);
  }

  /**
   * Creates empty scores when PHPCS is not available.
   *
   * @param string $reason
   *   Reason for empty scores.
   *
   * @return array<string, mixed>
   *   Score data.
   */
  protected function createEmptyScores(string $reason = ''): array {
    $description = $reason ?: (string) $this->t('PHPCS not available');

    return [
      'overall' => 0,
      'factors' => [
        'coding_standards' => [
          'score' => 0,
          'weight' => self::SCORE_WEIGHTS['coding_standards'],
          'label' => (string) $this->t('Coding Standards'),
          'description' => $description,
        ],
      ],
    ];
  }

  /**
   * Creates perfect scores when no code is found.
   *
   * @return array<string, mixed>
   *   Score data.
   */
  protected function createPerfectScores(): array {
    return [
      'overall' => 100,
      'factors' => [
        'coding_standards' => [
          'score' => 100,
          'weight' => self::SCORE_WEIGHTS['coding_standards'],
          'label' => (string) $this->t('Coding Standards'),
          'description' => (string) $this->t('No custom code to analyze'),
        ],
      ],
    ];
  }

  /**
   * Calculates scores for all factors using volume-aware penalty scoring.
   *
   * Formula: score = 100 - (violation_percentage * PENALTY_MULTIPLIER)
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
    $errors_count = $stats['errors_count'] ?? $stats['total_errors'];
    $warnings_count = $stats['warnings_count'] ?? $stats['total_warnings'];
    $total_fixable = $stats['total_fixable'] ?? 0;
    $files_analyzed = $stats['files_analyzed'] ?? 1;

    $score = $this->computeCodingStandardsScore(
      $errors_count,
      $warnings_count,
      $files_analyzed
    );

    $description = $this->buildScoreDescription(
      $errors_count,
      $warnings_count,
      $files_analyzed
    );

    return [
      'overall' => $score,
      'factors' => [
        'coding_standards' => [
          'score' => $score,
          'weight' => self::SCORE_WEIGHTS['coding_standards'],
          'label' => (string) $this->t('Coding Standards'),
          'description' => $description,
          'badges' => $this->buildScoreBadges(
            $errors_count,
            $warnings_count,
            $total_fixable
          ),
        ],
      ],
    ];
  }

  /**
   * Computes the coding standards score based on violations.
   *
   * @param int $errors_count
   *   Number of errors.
   * @param int $warnings_count
   *   Number of warnings.
   * @param int $files_analyzed
   *   Number of files analyzed.
   *
   * @return int
   *   The computed score (0-100).
   */
  private function computeCodingStandardsScore(int $errors_count, int $warnings_count, int $files_analyzed): int {
    $weighted_violations = ($errors_count * 2) + $warnings_count;
    $violation_percentage = $files_analyzed > 0
      ? ($weighted_violations / $files_analyzed) * 100
      : 0;

    return (int) max(0, round(100 - ($violation_percentage * self::PENALTY_MULTIPLIER)));
  }

  /**
   * Builds the description text for the score.
   *
   * @param int $errors_count
   *   Number of errors.
   * @param int $warnings_count
   *   Number of warnings.
   * @param int $files_analyzed
   *   Number of files analyzed.
   *
   * @return string
   *   The description string.
   */
  private function buildScoreDescription(int $errors_count, int $warnings_count, int $files_analyzed): string {
    if (($errors_count + $warnings_count) === 0) {
      return $this->plainText($this->t('No violations in @files files — excellent code quality!', ['@files' => $files_analyzed]));
    }

    return $this->plainText($this->t('@errors errors and @warnings warnings found in @files files', [
      '@errors' => $errors_count,
      '@warnings' => $warnings_count,
      '@files' => $files_analyzed,
    ]));
  }

  /**
   * Builds badge data for the score factor.
   *
   * @param int $errors_count
   *   Number of errors.
   * @param int $warnings_count
   *   Number of warnings.
   * @param int $total_fixable
   *   Number of auto-fixable issues.
   *
   * @return list<array<string, string>>
   *   Array of badge definitions.
   */
  private function buildScoreBadges(int $errors_count, int $warnings_count, int $total_fixable): array {
    return [
      [
        'value' => (string) $errors_count . ' ' . $this->t('errors'),
        'type' => $errors_count === 0 ? 'success' : 'error',
        'label' => (string) $this->t('Critical violations'),
      ],
      [
        'value' => (string) $warnings_count . ' ' . $this->t('warnings'),
        'type' => $warnings_count === 0 ? 'success' : 'warning',
        'label' => (string) $this->t('Best practice issues'),
      ],
      [
        'value' => (string) $total_fixable . ' ' . $this->t('auto-fix'),
        'type' => $total_fixable > 0 ? 'info' : 'success',
        'label' => (string) $this->t('Auto-fixable with phpcbf'),
      ],
    ];
  }

  /**
   * Finds a binary in the configured or common locations.
   *
   * Resolution order:
   *   1. Absolute path set in settings.php as
   *      `$settings['audit_<name>_binary_path']`. It is read from settings
   *      only, never from configuration, so a configuration change cannot
   *      make the server run another program.
   *   2. Composer's `config.bin-dir` read from the project's composer.json
   *      (default `vendor/bin`, but scaffolds like drupal-composer override
   *      it to `bin/`).
   *   3. Hardcoded common locations under `vendor/bin/` and `bin/`.
   *
   * @param string $name
   *   The binary name.
   *
   * @return string|null
   *   The path to the binary, or NULL if not found.
   */
  protected function findBinary(string $name): ?string {
    $configured = trim((string) Settings::get('audit_' . $name . '_binary_path', ''));
    if ($configured !== '' && is_file($configured) && is_executable($configured)) {
      return $configured;
    }

    return $this->findVendorBinary($name);
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      // Scoring section: All coding standards violations.
      'coding_standards' => [
        'label' => $this->t('Coding Standards'),
        'description' => $this->t('Drupal and DrupalPractice coding standards violations. Use filters to separate errors from warnings.'),
        'file_key' => 'violations',
        'affects_score' => TRUE,
        'score_factor_key' => 'coding_standards',
        'weight' => self::SCORE_WEIGHTS['coding_standards'],
      ],
      // Informational section: Summary (table).
      'analysis_summary' => [
        'label' => $this->t('Analysis Summary'),
        'description' => $this->t('Summary of files analyzed, configuration, and most common violations.'),
        'file_key' => 'summary',
        'affects_score' => FALSE,
      ],
      // Informational section: Project-level configuration (table).
      'project_config' => [
        'label' => $this->t('Project Configuration'),
        'description' => $this->t('PHPCS configuration committed to the repository and the rulesets it references.'),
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
      // Scoring section: All violations (faceted list).
      'coding_standards' => $this->getCodingStandardsContent($files),
      // Informational sections (tables).
      'analysis_summary' => $this->buildAnalysisSummaryContent($data),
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
    $content = [];

    $headers = [
      $this->ui->header((string) $this->t('Setting'), 'left', '40%'),
      $this->ui->header((string) $this->t('Value'), 'left'),
    ];

    $rows = [];
    $rows[] = $this->ui->row([
      $this->ui->cell((string) $this->t('Configuration file')),
      $this->ui->cell($config_file ?? (string) $this->t('Not found (phpcs.xml / phpcs.xml.dist)')),
    ], $config_file === NULL ? 'error' : NULL);

    if ($config_file !== NULL) {
      $rows[] = $this->ui->row([
        $this->ui->cell((string) $this->t('Drupal ruleset')),
        $this->ui->cell(!empty($config['has_drupal']) ? (string) $this->t('Referenced') : (string) $this->t('Not referenced')),
      ], empty($config['has_drupal']) ? 'warning' : NULL);

      $rows[] = $this->ui->row([
        $this->ui->cell((string) $this->t('DrupalPractice ruleset')),
        $this->ui->cell(!empty($config['has_drupal_practice']) ? (string) $this->t('Referenced') : (string) $this->t('Not referenced')),
      ], empty($config['has_drupal_practice']) ? 'warning' : NULL);
    }

    $content['table'] = $this->ui->table($headers, $rows);

    if ($config_file === NULL) {
      $content['missing_message'] = $this->ui->message(
        (string) $this->t('No PHPCS configuration was found in the project. Without a committed phpcs.xml, coding standards cannot be enforced consistently in CI or local environments.'),
        'warning'
      );
    }

    $content['note'] = $this->ui->message(
      (string) $this->t('This audit always runs PHPCS with the Drupal and DrupalPractice standards, independently of the project configuration file shown here.'),
      'info'
    );

    return $content;
  }

  /**
   * Gets the unified coding standards content.
   *
   * Returns a faceted list with errors and warnings.
   *
   * @param array<string, mixed> $files
   *   The _files array from analysis.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function getCodingStandardsContent(array $files): array {
    $results = $files['violations']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No coding standards violations found. Your code fully complies with Drupal standards.'),
          'success'
        ),
      ];
    }

    $issues = [];
    foreach ($results as $item) {
      $issues[] = $this->buildCodingStandardIssue($item);
    }

    return ['list' => $this->ui->issueList($issues)];
  }

  /**
   * Builds a single coding standard issue for the legacy content display.
   *
   * @param array<string, mixed> $item
   *   The violation result item.
   *
   * @return array<string, mixed>
   *   Render array for a single issue.
   */
  private function buildCodingStandardIssue(array $item): array {
    $parsed = $this->parseViolationItem($item);
    $severity = ($parsed['type'] === 'ERROR') ? 'error' : 'warning';

    $issue_options = [
      'severity' => $severity,
      'code' => $this->buildViolationCode($parsed['type'], $parsed['fixable']),
      'file' => $parsed['file'],
      'line' => $parsed['line'] ?: NULL,
      'label' => $this->getViolationLabel($parsed['sniff'], $parsed['message']),
      'fixable' => $parsed['fixable'],
      'description' => ['#markup' => $this->buildViolationHtml($parsed['type'], $parsed['message'], $parsed['sniff'], $parsed['fixable'])],
      'code_snippet' => $this->ui->buildIssueCodeSnippet($parsed['details'], $severity),
      'tags' => $this->getViolationTags($parsed['sniff'], $severity, $parsed['fixable']),
    ];

    $module_data = $this->buildModuleCustomData($parsed['file']);
    if ($module_data !== []) {
      $issue_options['custom_data'] = $module_data;
    }

    return $this->ui->issue($issue_options);
  }

  /**
   * Parses a violation result item into normalized fields.
   *
   * @param array<string, mixed> $item
   *   The raw violation result item.
   *
   * @return array<string, mixed>
   *   Parsed fields: file, line, message, sniff, fixable, type, details.
   */
  private function parseViolationItem(array $item): array {
    $details = $item['details'] ?? [];

    return [
      'file' => $details['file'] ?? '',
      'line' => $details['line'] ?? 0,
      'message' => $details['message'] ?? $item['message'] ?? '',
      'sniff' => $details['source'] ?? '',
      'fixable' => $details['fixable'] ?? FALSE,
      'type' => $details['type'] ?? 'ERROR',
      'details' => $details,
    ];
  }

  /**
   * Builds the HTML description for a violation.
   *
   * @param string $type
   *   The PHPCS violation type (ERROR or WARNING).
   * @param string $message
   *   The violation message.
   * @param string $sniff
   *   The sniff/rule code.
   * @param bool $fixable
   *   Whether the violation is auto-fixable.
   *
   * @return string
   *   HTML description string.
   */
  private function buildViolationHtml(string $type, string $message, string $sniff, bool $fixable): string {
    $severity_label = ($type === 'ERROR') ? $this->t('Error') : $this->t('Warning');
    $description = '<p><strong>' . $severity_label . ':</strong> ' . htmlspecialchars($message) . '</p>';
    $description .= '<p><strong>' . $this->t('How to fix:') . '</strong> ' . $this->getViolationFix($sniff, $message, $fixable) . '</p>';

    if (!empty($sniff)) {
      $description .= '<p class="audit-rule"><strong>' . $this->t('Rule:') . '</strong> <code>' . htmlspecialchars($sniff) . '</code></p>';
    }

    return $description;
  }

  /**
   * Builds the violation code for filtering.
   *
   * @param string $type
   *   The PHPCS violation type (ERROR or WARNING).
   * @param bool $fixable
   *   Whether the violation is auto-fixable.
   *
   * @return string
   *   The violation code string.
   */
  private function buildViolationCode(string $type, bool $fixable): string {
    $code = 'PHPCS_' . $type;
    if ($fixable) {
      $code .= '_FIXABLE';
    }
    return $code;
  }

  /**
   * Builds content for the analysis summary check.
   *
   * @param array<string, mixed> $data
   *   Full analysis data including _files and stats.
   *
   * @return array<string, mixed>
   *   Render array content.
   */
  protected function buildAnalysisSummaryContent(array $data): array {
    $summary_metrics = $this->resolveSummaryMetrics($data);
    $content = [];

    $content['statistics'] = $this->buildSummaryStatisticsTable($summary_metrics);

    if (!empty($summary_metrics['violations_by_sniff'])) {
      $content['top_violations_title'] = [
        '#type' => 'html_tag',
        '#tag' => 'h4',
        '#value' => (string) $this->t('Most Common Violations'),
        '#attributes' => ['class' => ['audit-section-title']],
      ];
      $content['top_violations'] = $this->buildTopViolationsTable($summary_metrics['violations_by_sniff']);
    }

    $fix_instructions = $this->buildAutoFixInstructions($summary_metrics);
    if (!empty($fix_instructions)) {
      $content['fix_instructions'] = $fix_instructions;
    }

    return $content;
  }

  /**
   * Resolves summary metrics from analysis data.
   *
   * Merges data from the summary file and the stats array, preferring
   * summary data when available.
   *
   * @param array<string, mixed> $data
   *   Full analysis data including _files and stats.
   *
   * @return array<string, mixed>
   *   Resolved metrics with keys: files_analyzed, files_with_violations,
   *   total_errors, total_warnings, total_fixable, violations_by_sniff,
   *   paths_list, phpcbf_available.
   */
  private function resolveSummaryMetrics(array $data): array {
    $files = $data['_files'] ?? [];
    $stats = $data['stats'] ?? [];
    $summary_data = $files['summary']['data'] ?? [];

    $defaults = $this->getDefaultSummaryMetrics();
    $keys = array_keys($defaults);

    // Merge: defaults < stats < summary_data (highest priority).
    $result = $defaults;
    foreach ($keys as $key) {
      if (array_key_exists($key, $stats)) {
        $result[$key] = $stats[$key];
      }
      if (array_key_exists($key, $summary_data)) {
        $result[$key] = $summary_data[$key];
      }
    }

    return $result;
  }

  /**
   * Returns default values for summary metrics.
   *
   * @return array<string, mixed>
   *   Default metric values.
   */
  private function getDefaultSummaryMetrics(): array {
    return [
      'files_analyzed' => 0,
      'files_with_violations' => 0,
      'total_errors' => 0,
      'total_warnings' => 0,
      'total_fixable' => 0,
      'violations_by_sniff' => [],
      'paths_list' => [],
      'phpcbf_available' => FALSE,
    ];
  }

  /**
   * Builds the statistics table for the analysis summary.
   *
   * @param array<string, mixed> $metrics
   *   Resolved summary metrics.
   *
   * @return array<string, mixed>
   *   Render array for the statistics table.
   */
  private function buildSummaryStatisticsTable(array $metrics): array {
    $headers = [
      $this->ui->header((string) $this->t('Metric'), 'left', '50%'),
      $this->ui->header((string) $this->t('Value'), 'left'),
    ];

    $rows = [];
    $rows[] = $this->ui->row([
      $this->ui->cell((string) $this->t('Files Analyzed')),
      $this->ui->cell((string) $metrics['files_analyzed']),
    ]);
    $rows[] = $this->ui->row([
      $this->ui->cell((string) $this->t('Files with Violations')),
      $this->ui->cell((string) $metrics['files_with_violations']),
    ], $metrics['files_with_violations'] > 0 ? 'warning' : NULL);
    $rows[] = $this->ui->row([
      $this->ui->cell((string) $this->t('Errors')),
      $this->ui->cell((string) $metrics['total_errors']),
    ], $metrics['total_errors'] > 0 ? 'error' : NULL);
    $rows[] = $this->ui->row([
      $this->ui->cell((string) $this->t('Warnings')),
      $this->ui->cell((string) $metrics['total_warnings']),
    ], $metrics['total_warnings'] > 0 ? 'warning' : NULL);

    if ($metrics['total_fixable'] > 0) {
      $rows[] = $this->ui->row([
        $this->ui->cell((string) $this->t('Auto-fixable')),
        $this->ui->cell((string) $metrics['total_fixable']),
      ]);
    }

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds the top violations by sniff table.
   *
   * @param array<string, int> $violations_by_sniff
   *   Violations grouped by sniff code, sorted descending.
   *
   * @return array<string, mixed>
   *   Render array for the top violations table.
   */
  private function buildTopViolationsTable(array $violations_by_sniff): array {
    $headers = [
      $this->ui->header((string) $this->t('Rule'), 'left', '70%'),
      $this->ui->header((string) $this->t('Count'), 'right'),
    ];

    $rows = [];
    foreach (array_slice($violations_by_sniff, 0, 10, TRUE) as $sniff => $count) {
      $rows[] = $this->ui->row([
        $this->ui->cell('<code>' . htmlspecialchars($sniff) . '</code>'),
        $this->ui->cell((string) $count),
      ]);
    }

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds auto-fix instructions when phpcbf is available.
   *
   * @param array<string, mixed> $metrics
   *   Resolved summary metrics.
   *
   * @return array<string, mixed>
   *   Render array for auto-fix instructions, or empty array if not applicable.
   */
  private function buildAutoFixInstructions(array $metrics): array {
    if (!$metrics['phpcbf_available'] || $metrics['total_fixable'] <= 0) {
      return [];
    }

    $paths_str = !empty($metrics['paths_list']) ? implode(' ', $metrics['paths_list']) : 'web/modules/custom';

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-fix-section']],
      'message' => $this->ui->message(
        (string) $this->t('@count violations can be automatically fixed.', ['@count' => $metrics['total_fixable']]),
        'info'
      ),
      'command' => [
        '#type' => 'html_tag',
        '#tag' => 'pre',
        '#value' => './vendor/bin/phpcbf --standard=Drupal,DrupalPractice ' . $paths_str,
        '#attributes' => ['class' => ['audit-code-block']],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildDetailedResults(array $data): array {
    $stats = $data['stats'] ?? [];

    if (!empty($stats['analysis_failed'])) {
      return [
        'analysis_failed' => $this->ui->message(
          (string) $this->t('The PHPCS analysis failed, so no violations could be counted and the score is 0: @reason', ['@reason' => $stats['analysis_failed']]),
          'error'
        ),
      ];
    }

    // Not installed - show installation instructions.
    if (!($stats['available'] ?? FALSE)) {
      // Check if it's an incompatibility issue.
      if (!empty($stats['incompatible_coder'])) {
        return ['incompatible' => $this->buildIncompatibleCoderSection($stats)];
      }
      return ['installation' => $this->buildInstallationSection($stats)];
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
   * Builds the installation instructions content (without section wrapper).
   *
   * @param array<string, mixed> $stats
   *   Statistics data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildInstallationContent(array $stats): array {
    $instructions = $stats['installation_instructions'] ?? $this->getInstallationInstructions();

    $content = [];

    // Warning message.
    $content['warning'] = $this->ui->message(
      (string) $this->t('PHP CodeSniffer is not properly installed or configured.'),
      'error'
    );

    // Installation steps.
    $steps_content = [];
    foreach ($instructions['steps'] ?? [] as $index => $step) {
      $steps_content['step_' . $index] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['audit-install-step']],
        'number' => [
          '#markup' => '<strong>' . ($index + 1) . '. ' . ($step['description'] ?? '') . '</strong>',
        ],
        'command' => [
          '#type' => 'html_tag',
          '#tag' => 'pre',
          '#value' => $step['command'] ?? '',
          '#attributes' => ['class' => ['audit-code-block']],
        ],
      ];
    }

    $content['steps'] = $this->ui->section(
      (string) $this->t('Installation Steps'),
      $steps_content,
      ['open' => TRUE]
    );

    // Additional notes.
    if (!empty($instructions['notes'])) {
      $notes_list = [
        '#theme' => 'item_list',
        '#items' => $instructions['notes'],
      ];
      $content['notes'] = $this->ui->section(
        (string) $this->t('Additional Notes'),
        $notes_list,
        ['open' => FALSE]
      );
    }

    // Documentation link.
    if (!empty($instructions['documentation'])) {
      $content['docs'] = [
        '#markup' => '<p>' . $this->t('For more information, see the <a href=":url" target="_blank">official documentation</a>.', [
          ':url' => $instructions['documentation'],
        ]) . '</p>',
      ];
    }

    return $content;
  }

  /**
   * Builds content for incompatible drupal/coder version.
   *
   * Content is returned without section wrapper.
   *
   * @param array<string, mixed> $stats
   *   Statistics data with version info.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildIncompatibleCoderContent(array $stats): array {
    $content = [];

    // Error message.
    $content['error'] = $this->ui->message(
      (string) $this->t('<strong>Incompatible drupal/coder version detected!</strong>') . ' ' . (string) $this->t('Your installed <code>drupal/coder</code> (@coder_version) is not compatible with <code>PHP_CodeSniffer</code> @phpcs_version.', [
        '@coder_version' => $stats['coder_version'] ?? 'unknown',
        '@phpcs_version' => $stats['phpcs_version'] ?? 'unknown',
      ]),
      'error'
    );

    // Explanation.
    $content['explanation'] = [
      '#markup' => '<p>' . $this->t('This usually happens when an old version of drupal/coder (designed for PHP_CodeSniffer 2.x) is used with a newer PHP_CodeSniffer (3.x or 4.x). The class naming conventions changed between major versions.') . '</p>',
    ];

    // Solution.
    $solution_content = [];
    $solution_content['description'] = [
      '#markup' => '<p>' . $this->t('Run the following command to update to a compatible version:') . '</p>',
    ];
    $solution_content['command'] = [
      '#type' => 'html_tag',
      '#tag' => 'pre',
      '#value' => $stats['upgrade_command'] ?? 'composer require --dev drupal/coder:^8.3.0 dealerdirect/phpcodesniffer-composer-installer',
      '#attributes' => ['class' => ['audit-code-block']],
    ];
    $solution_content['note'] = $this->ui->message(
      (string) $this->t('The <code>dealerdirect/phpcodesniffer-composer-installer</code> package automatically registers the coding standards with PHPCS.'),
      'info'
    );

    $content['solution'] = $this->ui->section(
      (string) $this->t('How to Fix'),
      $solution_content,
      ['open' => TRUE]
    );

    // Version recommendations.
    $versions_content = $this->ui->explanation([
      [
        'details' => [
          [
            'label' => $this->t('Drupal 10 with PHP 8.1+:'),
            'value' => $this->t('Use <code>drupal/coder:^8.3.0</code>'),
          ],
          [
            'label' => $this->t('Drupal 11 with PHP 8.3+:'),
            'value' => $this->t('Use <code>drupal/coder:^8.3.0</code> (or ^9.x when stable)'),
          ],
          [
            'label' => $this->t('PHP_CodeSniffer 4.x:'),
            'value' => $this->t('Requires <code>drupal/coder:^8.3.0</code> or newer'),
          ],
        ],
      ],
    ]);
    $content['versions'] = $this->ui->section(
      (string) $this->t('Version Compatibility'),
      $versions_content,
      ['open' => FALSE]
    );

    return $content;
  }

  /**
   * Builds the installation section (with section wrapper).
   *
   * @param array<string, mixed> $stats
   *   Statistics data.
   *
   * @return array<string, mixed>
   *   Render array wrapped in a section.
   */
  protected function buildInstallationSection(array $stats): array {
    $content = $this->buildInstallationContent($stats);

    return $this->ui->section(
      (string) $this->t('PHP CodeSniffer Installation'),
      $content,
      ['open' => TRUE]
    );
  }

  /**
   * Builds the incompatible coder section (with section wrapper).
   *
   * @param array<string, mixed> $stats
   *   Statistics data with version info.
   *
   * @return array<string, mixed>
   *   Render array wrapped in a section.
   */
  protected function buildIncompatibleCoderSection(array $stats): array {
    $content = $this->buildIncompatibleCoderContent($stats);

    return $this->ui->section(
      (string) $this->t('Incompatible drupal/coder Version'),
      $content,
      ['open' => TRUE, 'status' => 'error']
    );
  }

}
