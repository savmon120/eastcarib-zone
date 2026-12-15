<?php

declare(strict_types=1);

namespace Drupal\audit_deprecations\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit\StaticAnalysis\PhpstanSupportTrait;
use Drupal\audit_deprecations\AssetMessageNormalizer;
use Drupal\audit_deprecations\DeprecationMessageParser;
use Drupal\audit_deprecations\RectorReportParser;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Reports deprecated code and which findings Rector can fix.
 *
 * - PHPStan with the deprecation rules finds deprecated Drupal, library and
 *   PHP APIs. This is the only place of the Audit module that reports them.
 * - Rector (optional) runs as a dry run, and marks the findings that it can
 *   fix, with the command that applies the fix.
 * - Upgrade Status (optional) adds the deprecations of templates, libraries,
 *   routes, CSS and config.
 *
 * The audit never modifies code. Optional tools that are missing are reported
 * in the "coverage" section and in the "stats" of the result, never as an
 * unmet requirement, which would disable the whole audit.
 */
#[AuditAnalyzer(
  id: 'deprecations',
  label: new TranslatableMarkup('Deprecations'),
  description: new TranslatableMarkup('Reports deprecated Drupal, PHP and library code in custom modules and themes, and which findings Rector can fix.'),
  menu_title: new TranslatableMarkup('Deprecations'),
  output_directory: 'deprecations',
  weight: 2,
)]
class DeprecationsAnalyzer extends AuditAnalyzerBase {

  use PhpstanSupportTrait;

  /**
   * Score weights for the factors.
   */
  protected const SCORE_WEIGHTS = [
    'drupal_deprecations' => 65,
    'php_deprecations' => 35,
  ];

  /**
   * Penalty multiplier applied to the percentage of affected files' issues.
   */
  protected const PENALTY_MULTIPLIER = 2.5;

  /**
   * Lines between a PHPStan finding and a Rector change that still match.
   *
   * PHPStan reports a multi-line statement on its first line, while Rector may
   * change a later line.
   */
  protected const RECTOR_LINE_TOLERANCE = 3;

  /**
   * Maximum lines of a diff shown in the Rector section.
   */
  protected const MAX_DIFF_LINES = 200;

  /**
   * Maximum characters of a message in a result item.
   */
  protected const MESSAGE_LENGTH = 200;

  /**
   * Default timeout of the tools, in seconds.
   */
  protected const DEFAULT_TIMEOUT = 60;

  /**
   * File extensions that are analyzed.
   */
  protected const SCAN_EXTENSIONS = ['php', 'module', 'inc', 'install', 'theme', 'profile', 'engine'];

  /**
   * Composer packages PHPStan needs to find deprecations in Drupal code.
   */
  protected const REQUIRED_PACKAGES = [
    'phpstan/extension-installer',
    'mglaman/phpstan-drupal',
    'phpstan/phpstan-deprecation-rules',
  ];

  /**
   * Services of Upgrade Status that analyze one extension.
   */
  protected const UPGRADE_STATUS_SERVICES = [
    'upgrade_status.twig_deprecation_analyzer',
    'upgrade_status.library_deprecation_analyzer',
    'upgrade_status.route_deprecation_analyzer',
    'upgrade_status.css_deprecation_analyzer',
    'upgrade_status.config_schema_deprecation_analyzer',
  ];

  /**
   * The command that installs the required packages.
   */
  protected const INSTALL_COMMAND = 'composer require --dev phpstan/phpstan phpstan/extension-installer mglaman/phpstan-drupal phpstan/phpstan-deprecation-rules';

  /**
   * The module extension list.
   */
  protected ModuleExtensionList $moduleExtensionList;

  /**
   * The theme extension list.
   */
  protected ThemeExtensionList $themeExtensionList;

  /**
   * The logger channel.
   */
  protected LoggerInterface $logger;

  /**
   * The service container, used only to fetch the Upgrade Status services.
   */
  protected ContainerInterface $container;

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
    $instance->moduleHandler = $container->get('module_handler');
    $instance->logger = $container->get('logger.factory')->get('audit');
    $instance->moduleExtensionList = $container->get('extension.list.module');
    $instance->themeExtensionList = $container->get('extension.list.theme');
    $instance->container = $container;
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $config
   *   The current configuration values.
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'php_version' => [
        '#type' => 'textfield',
        '#title' => $this->t('Target PHP version'),
        '#description' => $this->t('The PHP version whose deprecations are reported, as major.minor (for example 8.4). Leave empty to use the PHP version of this server.'),
        '#default_value' => $config['php_version'] ?? '',
        '#size' => 5,
        '#maxlength' => 3,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    if ($key === 'php_version') {
      $value = trim((string) $value);
      return preg_match('/^\d\.\d$/', $value) === 1 ? $value : '';
    }
    return $value;
  }

  /**
   * {@inheritdoc}
   *
   * Only PHPStan is required. A missing PHPStan is reported by analyze(), and
   * Rector and Upgrade Status are optional: any warning returned here stops
   * the whole audit from running.
   */
  public function checkRequirements(): array {
    if ($this->findVendorBinary('phpstan') === NULL) {
      return [];
    }
    $missing = $this->findMissingPackages();
    if ($missing === []) {
      return [];
    }
    return [
      (string) $this->t('Missing packages required to find deprecated code: @packages. Install them with: @command', [
        '@packages' => implode(', ', $missing),
        '@command' => self::INSTALL_COMMAND,
      ]),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $php_version_id = $this->phpVersionId((string) ($this->configFactory->get('audit_deprecations.settings')->get('php_version') ?? ''));

    $phpstan = $this->findVendorBinary('phpstan');
    if ($phpstan === NULL) {
      return $this->createFailureResult(
        'DEPRECATIONS_TOOL_MISSING',
        $this->t('PHPStan is not installed, so deprecated code cannot be detected.'),
        'not_installed',
        (string) $this->t('PHPStan is not installed.'),
        $php_version_id,
      );
    }
    $missing = $this->findMissingPackages();
    if ($missing !== []) {
      return $this->createFailureResult(
        'DEPRECATIONS_TOOL_MISSING',
        $this->t('Packages required to detect deprecated code are missing: @packages.', ['@packages' => implode(', ', $missing)]),
        'missing_packages',
        implode(', ', $missing),
        $php_version_id,
      );
    }

    $directories = $this->getScanDirectories($this->configFactory->get('audit.settings'));
    $excludes = $this->getExcludePatterns();
    $files_analyzed = $directories === [] ? 0 : $this->countScanFiles($directories, $excludes);
    if ($files_analyzed === 0) {
      return $this->createNoCodeResult($php_version_id);
    }

    try {
      $tool_directory = $this->getToolTempDirectory('deprecations');
      $report = $this->runPhpstan($phpstan, $directories, $excludes, $tool_directory, $php_version_id);
    }
    catch (\RuntimeException $e) {
      $this->logger->warning('The deprecations analysis failed: @reason', ['@reason' => $e->getMessage()]);
      return $this->createFailureResult(
        'DEPRECATIONS_ANALYSIS_FAILED',
        $this->t('The deprecation analysis failed, so no deprecated code could be counted: @reason', ['@reason' => $e->getMessage()]),
        'failed',
        $e->getMessage(),
        $php_version_id,
      );
    }

    $core_major = (int) explode('.', \Drupal::VERSION)[0];
    $items = $this->buildPhpstanItems($report, DRUPAL_ROOT, $core_major);
    $rector = $this->runRector($directories, $excludes, $tool_directory);
    $items = $this->mergeFindings($items, $rector['files']);
    $items = $this->acknowledgeFindings($items, DRUPAL_ROOT);
    $assets = $this->collectAssetFindings($directories, $excludes);

    $stats = [
      'available' => TRUE,
      'files_analyzed' => $files_analyzed,
      'php_version_id' => $php_version_id,
      'core_version' => \Drupal::VERSION,
      'phpstan' => ['status' => 'ok', 'reason' => ''],
      'rector' => [
        'status' => $rector['status'],
        'reason' => $rector['reason'],
        'changed_files' => count($rector['files']),
      ],
      'upgrade_status' => $assets['stats'],
    ];

    return $this->buildResult($items, $rector['files'], $assets['items'], $stats);
  }

  /**
   * Converts the target PHP version setting to a PHPStan version id.
   *
   * @param string $setting
   *   The setting, "major.minor", or an empty or invalid value.
   *
   * @return int
   *   The version id, for example 80400. The version of the running PHP when
   *   the setting is empty or invalid. Only an integer reaches the PHPStan
   *   configuration.
   */
  protected function phpVersionId(string $setting): int {
    if (preg_match('/^(\d)\.(\d)$/', trim($setting), $match)) {
      return (int) $match[1] * 10000 + (int) $match[2] * 100;
    }
    return PHP_MAJOR_VERSION * 10000 + PHP_MINOR_VERSION * 100;
  }

  /**
   * Gets the directories where Composer packages are installed.
   *
   * @return array<int, string>
   *   The vendor directories.
   */
  protected function getVendorDirectories(): array {
    return [DRUPAL_ROOT . '/../vendor', DRUPAL_ROOT . '/vendor'];
  }

  /**
   * Checks whether a Composer package is installed.
   *
   * @param string $package
   *   The package name, "vendor/name".
   *
   * @return bool
   *   TRUE if the package directory exists.
   */
  protected function isPackageInstalled(string $package): bool {
    foreach ($this->getVendorDirectories() as $directory) {
      if (is_dir($directory . '/' . $package)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Finds the required packages that are not installed.
   *
   * @return array<int, string>
   *   The package names.
   */
  protected function findMissingPackages(): array {
    return array_values(array_filter(self::REQUIRED_PACKAGES, fn(string $package): bool => !$this->isPackageInstalled($package)));
  }

  /**
   * Gets the timeout of the external tools.
   *
   * @return int
   *   Seconds.
   */
  protected function getTimeout(): int {
    return (int) ($this->configFactory->get('audit.settings')->get('execution_timeout') ?? self::DEFAULT_TIMEOUT);
  }

  /**
   * Counts the files that are analyzed.
   *
   * @param array<int, string> $directories
   *   The scan directories.
   * @param array<int, string> $excludes
   *   The exclude patterns.
   *
   * @return int
   *   The number of files with an analyzed extension that are not excluded.
   */
  protected function countScanFiles(array $directories, array $excludes): int {
    $count = 0;
    foreach ($directories as $directory) {
      $filter = new \RecursiveCallbackFilterIterator(
        new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        function (\SplFileInfo $current) use ($excludes): bool {
          if ($current->isDir()) {
            return !$this->isExcludedPath($current->getPathname() . '/', $current->getFilename(), $excludes);
          }
          return in_array($current->getExtension(), self::SCAN_EXTENSIONS, TRUE)
            && !$this->isExcludedPath($current->getPathname(), $current->getFilename(), $excludes);
        }
      );
      foreach (new \RecursiveIteratorIterator($filter) as $file) {
        if ($file->isFile()) {
          $count++;
        }
      }
    }
    return $count;
  }

  /**
   * Builds the PHPStan configuration.
   *
   * The configuration has no includes (PHPStan aborts when an extension is
   * included twice) and no level: only the deprecation rules matter.
   *
   * @param array<int, string> $directories
   *   The scan directories.
   * @param array<int, string> $excludes
   *   The exclude patterns.
   * @param string $cache_directory
   *   The PHPStan result cache directory.
   * @param int $php_version_id
   *   The target PHP version id.
   *
   * @return string
   *   The NEON content.
   */
  protected function buildNeonConfig(array $directories, array $excludes, string $cache_directory, int $php_version_id): string {
    $neon = "parameters:\n";
    $neon .= '    tmpDir: ' . $this->neonString($cache_directory) . "\n";
    $neon .= $this->generateNeonListSection('paths', $directories);
    $exclude_items = $this->buildExcludeItems(['paths' => $directories, 'exclude_patterns' => $excludes]);
    if ($exclude_items !== []) {
      $neon .= $this->generateNeonListSection('excludePaths', $exclude_items);
    }
    $neon .= "    customRulesetUsed: true\n";
    $neon .= "    reportUnmatchedIgnoredErrors: false\n";
    $neon .= '    phpVersion: ' . $php_version_id . "\n";
    return $neon;
  }

  /**
   * Runs PHPStan and returns its decoded report.
   *
   * @param string $binary
   *   The PHPStan binary.
   * @param array<int, string> $directories
   *   The scan directories.
   * @param array<int, string> $excludes
   *   The exclude patterns.
   * @param string $tool_directory
   *   The private temporary directory of this analyzer.
   * @param int $php_version_id
   *   The target PHP version id.
   *
   * @return array<string, mixed>
   *   The PHPStan report.
   *
   * @throws \RuntimeException
   *   When PHPStan times out or does not produce a report.
   */
  protected function runPhpstan(string $binary, array $directories, array $excludes, string $tool_directory, int $php_version_id): array {
    $neon = $this->buildNeonConfig($directories, $excludes, $tool_directory . '/cache', $php_version_id);
    // The name is a content hash, and the file is written only when the
    // content changes, so PHPStan reuses its result cache.
    $neon_path = $tool_directory . '/config_' . substr(md5($neon), 0, 12) . '.neon';
    if (!file_exists($neon_path) || file_get_contents($neon_path) !== $neon) {
      if (file_put_contents($neon_path, $neon) === FALSE) {
        throw new \RuntimeException(sprintf('Could not write the PHPStan configuration file %s.', $neon_path));
      }
    }

    $process = new Process([
      $binary,
      'analyse',
      '--configuration=' . $neon_path,
      '--error-format=json',
      '--no-progress',
      '--memory-limit=512M',
    ], DRUPAL_ROOT);
    $timeout = $this->getTimeout();
    $process->setTimeout($timeout);
    try {
      $process->run();
    }
    catch (ProcessTimedOutException) {
      throw new \RuntimeException(sprintf('PHPStan did not finish within %d seconds. Increase the execution timeout in the audit settings.', $timeout));
    }

    return $this->parsePhpstanReport($process->getOutput(), $process->getErrorOutput(), (int) $process->getExitCode());
  }

  /**
   * Decodes the JSON output of PHPStan and checks that it is a usable report.
   *
   * @param string $output
   *   The standard output of PHPStan.
   * @param string $error_output
   *   The error output of PHPStan.
   * @param int $exit_code
   *   The exit code of PHPStan.
   *
   * @return array<string, mixed>
   *   The PHPStan report.
   *
   * @throws \RuntimeException
   *   When there is no report, or the report has report-level errors.
   */
  protected function parsePhpstanReport(string $output, string $error_output, int $exit_code): array {
    // PHPStan exits with code 1 when it finds errors, so a missing report is
    // what tells a failure apart, never "no output".
    $report = json_decode($output, TRUE);
    if (!is_array($report) || !isset($report['totals'], $report['files'])) {
      $detail = trim($error_output ?: $output);
      throw new \RuntimeException(sprintf('PHPStan exited with code %d without producing a report: %s', $exit_code, mb_substr($detail, 0, 500)));
    }
    // Errors that belong to no file (an internal error, a path that does not
    // exist) mean the analysis is incomplete: never report it as clean.
    $errors = $report['errors'] ?? [];
    if (is_array($errors) && $errors !== []) {
      $first = reset($errors);
      throw new \RuntimeException(sprintf('PHPStan reported an error: %s', mb_substr(is_string($first) ? $first : (string) json_encode($first), 0, 500)));
    }
    return $report;
  }

  /**
   * Builds the findings from a PHPStan report.
   *
   * Only the deprecation messages are kept, using the same predicate that
   * the PHPStan audit uses to drop them.
   *
   * @param array<string, mixed> $report
   *   The decoded PHPStan JSON report.
   * @param string $root
   *   The Drupal root the file paths are made relative to.
   * @param int $core_major
   *   The major version of the installed core.
   *
   * @return array<int, array<string, mixed>>
   *   The result items.
   */
  protected function buildPhpstanItems(array $report, string $root, int $core_major): array {
    $parser = new DeprecationMessageParser();
    $items = [];
    foreach ($report['files'] ?? [] as $path => $file_data) {
      $file = $this->relativePath((string) $path, $root);
      foreach ($file_data['messages'] ?? [] as $message) {
        $text = (string) ($message['message'] ?? '');
        $identifier = isset($message['identifier']) ? (string) $message['identifier'] : NULL;
        if (!$this->isDeprecationMessage(strtolower($text), strtolower((string) $identifier))) {
          continue;
        }
        $parsed = $parser->parse($text, $core_major);
        $items[] = $this->createFinding($parsed['severity'], $parsed['code'], $text, [
          'file' => $file,
          'line' => (int) ($message['line'] ?? 0),
          'source' => 'phpstan',
          'identifier' => $identifier,
          'project' => $parsed['project'],
          'deprecated_in' => $parsed['deprecated_in'],
          'removed_in' => $parsed['removed_in'],
          'replacement' => $parsed['replacement'],
        ]);
      }
    }
    return $items;
  }

  /**
   * Creates a finding with the uniform details of this analyzer.
   *
   * @param string $severity
   *   The severity.
   * @param string $code
   *   The result code.
   * @param string|\Drupal\Component\Render\MarkupInterface $message
   *   The message: the tool output, or a translated string.
   * @param array<string, mixed> $details
   *   The details that differ from the defaults.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  protected function createFinding(string $severity, string $code, string|MarkupInterface $message, array $details): array {
    $full_message = $this->plainText($message);
    $short = Unicode::truncate(trim((string) preg_replace('/\s+/', ' ', $full_message)), self::MESSAGE_LENGTH, FALSE, TRUE);
    $details = $details + [
      'file' => '',
      'line' => 0,
      'source' => 'phpstan',
      'identifier' => NULL,
      'project' => NULL,
      'deprecated_in' => NULL,
      'removed_in' => NULL,
      'replacement' => NULL,
      'auto_fixable' => FALSE,
      'rector_rules' => [],
      'fix_command' => NULL,
      'category' => 'compatibility',
    ];
    $details['message'] = $full_message;
    $details += $this->buildModuleCustomData((string) $details['file']);

    return $this->createResultItem($severity, $code, $short, $details);
  }

  /**
   * Makes a path relative to a root when it is inside it.
   *
   * @param string $path
   *   The absolute path.
   * @param string $root
   *   The root, without a trailing slash.
   *
   * @return string
   *   The relative path, or the path itself when it is outside the root.
   */
  protected function relativePath(string $path, string $root): string {
    return str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
  }

  /**
   * Checks whether a path is inside one of the directories.
   *
   * @param string $path
   *   The absolute path.
   * @param array<int, string> $directories
   *   The absolute directories.
   *
   * @return bool
   *   TRUE if the path is below a directory.
   */
  protected function isUnderDirectories(string $path, array $directories): bool {
    foreach ($directories as $directory) {
      if (str_starts_with($path, rtrim($directory, '/') . '/')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Finds the Composer project root of a Composer binary.
   *
   * Rector must run from this directory: it reads
   * vendor/composer/installed.json relative to the working directory.
   *
   * @param string $binary
   *   The path of the binary.
   *
   * @return string|null
   *   The first ancestor of the binary directory that has
   *   vendor/composer/installed.json, or NULL.
   */
  protected function findComposerRoot(string $binary): ?string {
    $directory = realpath(dirname($binary));
    while ($directory !== FALSE && $directory !== '') {
      if (is_file($directory . '/vendor/composer/installed.json')) {
        return $directory;
      }
      $parent = dirname($directory);
      if ($parent === $directory) {
        break;
      }
      $directory = $parent;
    }
    return NULL;
  }

  /**
   * Converts the exclude patterns to the skip patterns of Rector.
   *
   * @param array<int, string> $excludes
   *   The exclude patterns of the audit settings.
   *
   * @return array<int, string>
   *   Patterns for fnmatch() on absolute paths.
   */
  protected function buildRectorSkipPatterns(array $excludes): array {
    $patterns = [];
    foreach ($excludes as $exclude) {
      $bare = trim(trim($exclude), '/');
      if ($bare === '') {
        continue;
      }
      if (str_ends_with(trim($exclude), '/')) {
        $patterns[] = '*/' . $bare . '/*';
      }
      else {
        $patterns[] = '*/' . $bare;
        $patterns[] = '*/' . $bare . '/*';
      }
    }
    return array_values(array_unique($patterns));
  }

  /**
   * Builds the command that applies the Rector changes to one file.
   *
   * The command changes into the Composer project root first: Rector fails
   * from any other working directory.
   *
   * @param string $project_root
   *   The Composer project root.
   * @param string $binary
   *   The Rector binary.
   * @param string $file
   *   The absolute path of the file.
   * @param string $module_path
   *   The absolute path of this module.
   *
   * @return string
   *   The shell command.
   */
  protected function buildFixCommand(string $project_root, string $binary, string $file, string $module_path): string {
    return 'cd ' . escapeshellarg($project_root)
      . ' && ' . escapeshellarg($binary)
      . ' process ' . escapeshellarg($file)
      . ' --config=' . escapeshellarg($module_path . '/rector.php');
  }

  /**
   * Runs Rector as a dry run.
   *
   * A Rector failure never fails the audit.
   *
   * @param array<int, string> $directories
   *   The scan directories.
   * @param array<int, string> $excludes
   *   The exclude patterns.
   * @param string $tool_directory
   *   The private temporary directory of this analyzer.
   *
   * @return array{status: string, reason: string, files: array<int, array<string, mixed>>}
   *   The status, the reason, and the files with proposed changes, each with
   *   its path relative to the Drupal root, the rules, the diff, the change
   *   blocks and the fix command.
   */
  protected function runRector(array $directories, array $excludes, string $tool_directory): array {
    $result = ['status' => 'not_installed', 'reason' => '', 'files' => []];

    $binary = $this->findVendorBinary('rector');
    if ($binary === NULL || !$this->isPackageInstalled('palantirnet/drupal-rector')) {
      $result['reason'] = (string) $this->t('Rector or palantirnet/drupal-rector is not installed.');
      return $result;
    }
    $project_root = $this->findComposerRoot($binary);
    if ($project_root === NULL) {
      $result['status'] = 'failed';
      $result['reason'] = (string) $this->t('The Composer project root of Rector was not found.');
      return $result;
    }

    $module_path = DRUPAL_ROOT . '/' . $this->moduleHandler->getModule('audit_deprecations')->getPath();
    $process = new Process(
      [
        $binary,
        'process',
        ...$directories,
        '--config=' . $module_path . '/rector.php',
        '--dry-run',
        '--output-format=json',
      ],
      $project_root,
      [
        'AUDIT_DEPRECATIONS_RECTOR_CACHE' => $tool_directory . '/rector',
        'AUDIT_DEPRECATIONS_RECTOR_SKIP' => json_encode($this->buildRectorSkipPatterns($excludes), JSON_THROW_ON_ERROR),
      ],
    );
    $process->setTimeout($this->getTimeout());
    try {
      // Exit codes 0 and 2 are both a success: the report decides.
      $process->run();
    }
    catch (ProcessTimedOutException) {
      $result['status'] = 'timeout';
      $result['reason'] = (string) $this->formatPlural($this->getTimeout(), 'Rector did not finish within 1 second.', 'Rector did not finish within @count seconds.');
      $this->logger->warning('Rector timed out in the deprecations analysis.');
      return $result;
    }
    catch (\Throwable $e) {
      $result['status'] = 'failed';
      $result['reason'] = mb_substr($e->getMessage(), 0, 500);
      $this->logger->warning('Rector could not run in the deprecations analysis: @reason', ['@reason' => $result['reason']]);
      return $result;
    }

    $report = (new RectorReportParser())->parse($process->getOutput());
    if ($report === NULL) {
      $result['status'] = 'failed';
      $result['reason'] = mb_substr(trim($process->getErrorOutput() ?: $process->getOutput()), 0, 500);
      return $result;
    }
    if ($report['errors'] > 0) {
      $result['status'] = 'failed';
      $result['reason'] = mb_substr($report['error_messages'][0] ?? (string) $this->formatPlural($report['errors'], 'Rector reported 1 error.', 'Rector reported @count errors.'), 0, 500);
      return $result;
    }

    $result['status'] = 'ok';
    foreach ($report['files'] as $rector_file) {
      $absolute = str_starts_with($rector_file['file'], '/') ? $rector_file['file'] : $project_root . '/' . $rector_file['file'];
      // Tool-based audits must be able to audit the audit module, so the
      // exclude patterns are used without the audit module path.
      if (!$this->isUnderDirectories($absolute, $directories) || $this->isExcludedPath($absolute, basename($absolute), $excludes)) {
        continue;
      }
      $result['files'][] = [
        'file' => $this->relativePath($absolute, DRUPAL_ROOT),
        'rules' => $rector_file['rules'],
        'diff' => $rector_file['diff'],
        'blocks' => $rector_file['blocks'],
        'fix_command' => $this->buildFixCommand($project_root, $binary, $absolute, $module_path),
      ];
    }
    return $result;
  }

  /**
   * Marks the findings that Rector can fix and adds the Rector-only ones.
   *
   * PHP-internal deprecations are never matched: the Drupal rule sets cannot
   * fix them. Known limitation: when PHPStan reports a line after the end of
   * a block, the same deprecation appears twice until the fix is applied.
   *
   * @param array<int, array<string, mixed>> $items
   *   The PHPStan findings.
   * @param array<int, array<string, mixed>> $rector_files
   *   The files Rector changes: file, rules, blocks and fix_command.
   *
   * @return array<int, array<string, mixed>>
   *   The findings, followed by one finding for every change block that no
   *   PHPStan finding matched.
   */
  protected function mergeFindings(array $items, array $rector_files): array {
    $by_file = [];
    $block_texts = [];
    foreach ($rector_files as $rector_file) {
      $file = (string) $rector_file['file'];
      $by_file[$file] = $rector_file;
      $block_texts[$file] = $this->getRemovedTextByBlock($rector_file['blocks'], (string) ($rector_file['diff'] ?? ''));
    }

    $matched = [];
    foreach ($items as $index => $item) {
      if (($item['code'] ?? '') === 'PHP_DEPRECATION') {
        continue;
      }
      $file = (string) ($item['details']['file'] ?? '');
      if (!isset($by_file[$file])) {
        continue;
      }
      $block = $this->findMatchingBlock(
        $by_file[$file]['blocks'],
        (int) ($item['details']['line'] ?? 0),
        $this->getSymbolName($item),
        $block_texts[$file]
      );
      if ($block === NULL) {
        continue;
      }
      $matched[$file][$block] = TRUE;
      $items[$index]['details']['auto_fixable'] = TRUE;
      $items[$index]['details']['rector_rules'] = $by_file[$file]['rules'];
      $items[$index]['details']['fix_command'] = $by_file[$file]['fix_command'] ?? NULL;
    }

    foreach ($by_file as $file => $rector_file) {
      foreach ($rector_file['blocks'] as $index => $block) {
        if (!isset($matched[$file][$index])) {
          $items[] = $this->createRectorOnlyItem((string) $file, $block[0], $rector_file);
        }
      }
    }
    return $items;
  }

  /**
   * Applies rule overrides and audit-ignore markers to the findings.
   *
   * Uses the mechanism of the other code analyzers, so a deliberate
   * backward-compatibility branch can be acknowledged with
   * "audit-ignore: DRUPAL_DEPRECATION -- reason" in the source file.
   *
   * @param array<int, array<string, mixed>> $items
   *   The PHPStan and Rector findings.
   * @param string $root
   *   The Drupal root the 'file' details are relative to.
   *
   * @return array<int, array<string, mixed>>
   *   The findings, acknowledged or with an overridden severity where a rule
   *   override or marker applies, without the disabled ones.
   */
  protected function acknowledgeFindings(array $items, string $root): array {
    $by_file = [];
    foreach ($items as $item) {
      $by_file[(string) ($item['details']['file'] ?? '')][] = $item;
    }

    $kept = [];
    foreach ($by_file as $file => $file_items) {
      $path = $root . '/' . $file;
      $content = $file !== '' && is_file($path) && is_readable($path) ? (string) file_get_contents($path) : '';
      array_push($kept, ...$this->applyFindingOverrides($file_items, $content));
    }
    return $kept;
  }

  /**
   * Finds the change block that matches a line.
   *
   * @param array<int, array{0: int, 1: int}> $blocks
   *   The change blocks of a file.
   * @param int $line
   *   The line reported by PHPStan.
   * @param string|null $symbol_name
   *   The short name of the deprecated symbol, or NULL when unknown.
   * @param array<int, string> $block_texts
   *   The lines that Rector removes in each block, by block index.
   *
   * @return int|null
   *   The index of the block that contains the line, or else of the nearest
   *   block that starts within the tolerance after it, or NULL. A block
   *   within the tolerance only matches when its own removed lines contain
   *   the symbol as a whole word: a deprecated call that Rector cannot fix, a
   *   few lines above a change that is unrelated, is not marked as fixable.
   */
  protected function findMatchingBlock(array $blocks, int $line, ?string $symbol_name, array $block_texts): ?int {
    $pattern = $symbol_name !== NULL && $symbol_name !== '' ? '/\b' . preg_quote($symbol_name, '/') . '\b/' : NULL;
    $nearest = NULL;
    $nearest_distance = PHP_INT_MAX;
    foreach ($blocks as $index => [$start, $end]) {
      if ($line >= $start && $line <= $end) {
        return $index;
      }
      $distance = $start - $line;
      if ($pattern !== NULL && $distance > 0 && $distance <= self::RECTOR_LINE_TOLERANCE && $distance < $nearest_distance && preg_match($pattern, $block_texts[$index] ?? '') === 1) {
        $nearest = $index;
        $nearest_distance = $distance;
      }
    }
    return $nearest;
  }

  /**
   * Gets the short name of the symbol a finding is about.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return string|null
   *   The function, class or member name without namespace and "$", or NULL.
   */
  protected function getSymbolName(array $item): ?string {
    $message = (string) ($item['details']['message'] ?? $item['message'] ?? '');
    $symbol = (new DeprecationMessageParser())->parse($message, 0)['symbol'];
    if ($symbol === NULL) {
      return NULL;
    }
    $parts = preg_split('/::|\\\\/', $symbol) ?: [];
    return ltrim((string) end($parts), '$');
  }

  /**
   * Gets the lines that a unified diff removes in each change block.
   *
   * The original line numbers are counted as in
   * RectorReportParser::changeBlocks(), so a block [start, end] owns the
   * removed lines numbered from start to end.
   *
   * @param array<int, array{0: int, 1: int}> $blocks
   *   The change blocks of the file.
   * @param string $diff
   *   The unified diff of the file.
   *
   * @return array<int, string>
   *   The removed lines of each block, without the "-" marker, by block index.
   */
  protected function getRemovedTextByBlock(array $blocks, string $diff): array {
    $removed = [];
    $old = 0;
    foreach (explode("\n", $diff) as $line) {
      if (preg_match('/^@@ -(\d+)/', $line, $hunk)) {
        $old = (int) $hunk[1];
        continue;
      }
      if ($old === 0) {
        continue;
      }
      $marker = $line[0] ?? ' ';
      if ($marker === '-') {
        $removed[$old++] = substr($line, 1);
      }
      elseif ($marker !== '+' && $marker !== '\\') {
        $old++;
      }
    }

    $texts = [];
    foreach ($blocks as $index => [$start, $end]) {
      $lines = [];
      for ($number = $start; $number <= $end; $number++) {
        if (isset($removed[$number])) {
          $lines[] = $removed[$number];
        }
      }
      $texts[$index] = implode("\n", $lines);
    }
    return $texts;
  }

  /**
   * Gets the short class names of Rector rules.
   *
   * @param array<int, string> $rules
   *   The fully qualified rule class names.
   *
   * @return array<int, string>
   *   The text after the last backslash of each rule.
   */
  protected function getShortRuleNames(array $rules): array {
    return array_map(static fn(string $rule): string => (string) substr((string) strrchr('\\' . $rule, '\\'), 1), array_values($rules));
  }

  /**
   * Creates the finding for a Rector change that PHPStan did not report.
   *
   * @param string $file
   *   The file, relative to the Drupal root.
   * @param int $line
   *   The first line of the change.
   * @param array<string, mixed> $rector_file
   *   The Rector file entry.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  protected function createRectorOnlyItem(string $file, int $line, array $rector_file): array {
    return $this->createFinding(
      'warning',
      'DRUPAL_DEPRECATION',
      $this->t('Rector proposes a change at this line. Rules applied to the file: @rules', ['@rules' => implode(', ', $this->getShortRuleNames($rector_file['rules']))]),
      [
        'file' => $file,
        'line' => $line,
        'source' => 'rector',
        'auto_fixable' => TRUE,
        'rector_rules' => $rector_file['rules'],
        'fix_command' => $rector_file['fix_command'] ?? NULL,
      ],
    );
  }

  /**
   * Collects the deprecations of the asset analyzers of Upgrade Status.
   *
   * @param array<int, string> $directories
   *   The scan directories.
   * @param array<int, string> $excludes
   *   The exclude patterns.
   *
   * @return array{stats: array{status: string, reason: string, extensions: int}, items: array<int, array<string, mixed>>}
   *   The stats of the collection and the result items.
   */
  protected function collectAssetFindings(array $directories, array $excludes): array {
    $stats = [
      'status' => 'not_enabled',
      'reason' => (string) $this->t('The Upgrade Status module is not enabled.'),
      'extensions' => 0,
    ];
    if (!$this->moduleHandler->moduleExists('upgrade_status')) {
      return ['stats' => $stats, 'items' => []];
    }

    $service_ids = array_values(array_filter(self::UPGRADE_STATUS_SERVICES, fn(string $id): bool => $this->container->has($id)));
    if ($service_ids === []) {
      $stats['status'] = 'failed';
      $stats['reason'] = (string) $this->t('The analyzer services of Upgrade Status were not found.');
      return ['stats' => $stats, 'items' => []];
    }

    $extensions = $this->findScannedExtensions($directories, $excludes);
    $stats['status'] = 'ok';
    $stats['reason'] = '';
    $stats['extensions'] = count($extensions);

    $parser = new DeprecationMessageParser();
    $normalizer = new AssetMessageNormalizer();
    $core_major = (int) explode('.', \Drupal::VERSION)[0];
    $items = [];
    $seen = [];
    foreach ($extensions as $extension) {
      foreach ($service_ids as $id) {
        // Some analyzers install an error handler and restore it outside a
        // finally block: restore the handler if one is left behind.
        $before = set_error_handler(NULL);
        restore_error_handler();
        try {
          $messages = $this->container->get($id)->analyze($extension);
        }
        catch (\Throwable $e) {
          $messages = [];
          $stats['status'] = 'failed';
          $stats['reason'] = mb_substr($id . ': ' . $e->getMessage(), 0, 500);
        }
        finally {
          $after = set_error_handler(NULL);
          restore_error_handler();
          if ($after !== $before) {
            restore_error_handler();
          }
        }

        foreach ($messages as $message) {
          $text = $message->getMessage();
          $normalized = $normalizer->normalize($text, $message->getFile(), $message->getLine(), $message->getAnalyzer(), DRUPAL_ROOT, $extension->getPath());
          $key = implode("\0", [$normalized['file'], $normalized['line'], $normalized['identifier'], $text]);
          if (isset($seen[$key])) {
            continue;
          }
          $seen[$key] = TRUE;
          $parsed = $parser->parse($text, $core_major);
          $items[] = $this->createFinding($normalized['severity'], $normalized['code'], $text, [
            'file' => $normalized['file'],
            'line' => $normalized['line'],
            'source' => 'upgrade_status',
            'identifier' => $normalized['identifier'],
            'project' => $parsed['project'],
            'deprecated_in' => $parsed['deprecated_in'],
            'removed_in' => $parsed['removed_in'],
            'replacement' => $parsed['replacement'],
          ]);
        }
      }
    }
    return ['stats' => $stats, 'items' => $items];
  }

  /**
   * Finds the installed modules and themes inside the scan directories.
   *
   * @param array<int, string> $directories
   *   The scan directories.
   * @param array<int, string> $excludes
   *   The exclude patterns.
   *
   * @return array<int, \Drupal\Core\Extension\Extension>
   *   The extensions.
   */
  protected function findScannedExtensions(array $directories, array $excludes): array {
    $extensions = [];
    foreach ([$this->moduleExtensionList, $this->themeExtensionList] as $list) {
      foreach (array_keys($list->getAllInstalledInfo()) as $name) {
        try {
          $extension = $list->get((string) $name);
        }
        catch (\Exception) {
          continue;
        }
        $path = DRUPAL_ROOT . '/' . $extension->getPath();
        if ($this->isUnderDirectories($path . '/', $directories) && !$this->isExcludedPath($path . '/', basename($path), $excludes)) {
          $extensions[] = $extension;
        }
      }
    }
    return $extensions;
  }

  /**
   * Calculates the score of one factor.
   *
   * @param int $count
   *   The number of errors and warnings.
   * @param int $files
   *   The number of analyzed files.
   *
   * @return int
   *   The score, from 0 to 100.
   */
  protected function calculateFactorScore(int $count, int $files): int {
    if ($files <= 0) {
      return 100;
    }
    return (int) max(0, round(100 - ($count / $files * 100) * self::PENALTY_MULTIPLIER));
  }

  /**
   * Calculates the overall score from the two factor scores.
   *
   * @param int $drupal
   *   The score of the Drupal deprecations factor.
   * @param int $php
   *   The score of the PHP deprecations factor.
   *
   * @return int
   *   The weighted score.
   */
  protected function calculateOverallScore(int $drupal, int $php): int {
    return (int) round(($drupal * self::SCORE_WEIGHTS['drupal_deprecations'] + $php * self::SCORE_WEIGHTS['php_deprecations']) / 100);
  }

  /**
   * Builds the score structure.
   *
   * @param int $drupal
   *   The score of the Drupal deprecations factor.
   * @param int $php
   *   The score of the PHP deprecations factor.
   * @param string $drupal_description
   *   The description of the Drupal deprecations factor.
   * @param string $php_description
   *   The description of the PHP deprecations factor.
   *
   * @return array<string, mixed>
   *   The score data with overall and factors.
   */
  protected function buildScores(int $drupal, int $php, string $drupal_description, string $php_description): array {
    return [
      'overall' => $this->calculateOverallScore($drupal, $php),
      'factors' => [
        'drupal_deprecations' => [
          'score' => $drupal,
          'weight' => self::SCORE_WEIGHTS['drupal_deprecations'],
          'label' => (string) $this->t('Drupal and library deprecations'),
          'description' => $drupal_description,
        ],
        'php_deprecations' => [
          'score' => $php,
          'weight' => self::SCORE_WEIGHTS['php_deprecations'],
          'label' => (string) $this->t('PHP deprecations'),
          'description' => $php_description,
        ],
      ],
    ];
  }

  /**
   * Counts the items that affect the score and the summary.
   *
   * @param array<int, array<string, mixed>> $items
   *   The result items.
   *
   * @return array{0: int, 1: int}
   *   The number of errors and of warnings. Items of any other severity, such
   *   as 'info', are not counted.
   */
  protected function countSeverities(array $items): array {
    $errors = 0;
    $warnings = 0;
    foreach ($items as $item) {
      if (($item['severity'] ?? '') === 'error') {
        $errors++;
      }
      elseif (($item['severity'] ?? '') === 'warning') {
        $warnings++;
      }
    }
    return [$errors, $warnings];
  }

  /**
   * Creates a section that carries data and no result items.
   *
   * @param array<string, mixed> $data
   *   The section data.
   * @param int $notices
   *   A neutral count for the section header (the notices of the summary). The
   *   section has no result items, so the totals and the score do not change.
   *
   * @return array<string, mixed>
   *   The section.
   */
  protected function createDataSection(array $data, int $notices = 0): array {
    return $this->createResult([], 0, 0, $notices) + ['data' => $data];
  }

  /**
   * Compares two findings by file, then by line.
   *
   * @param array<string, mixed> $a
   *   The first result item.
   * @param array<string, mixed> $b
   *   The second result item.
   *
   * @return int
   *   The comparison result for usort().
   */
  protected function compareFindings(array $a, array $b): int {
    return [$a['details']['file'] ?? '', $a['details']['line'] ?? 0]
      <=> [$b['details']['file'] ?? '', $b['details']['line'] ?? 0];
  }

  /**
   * Builds the result of a normal run.
   *
   * @param array<int, array<string, mixed>> $items
   *   The PHPStan and Rector findings.
   * @param array<int, array<string, mixed>> $rector_files
   *   The files Rector changes.
   * @param array<int, array<string, mixed>> $asset_items
   *   The Upgrade Status findings.
   * @param array<string, mixed> $stats
   *   The stats.
   *
   * @return array<string, mixed>
   *   The analysis result.
   */
  protected function buildResult(array $items, array $rector_files, array $asset_items, array $stats): array {
    usort($items, [$this, 'compareFindings']);
    usort($asset_items, [$this, 'compareFindings']);

    $drupal = array_values(array_filter($items, static fn(array $item): bool => $item['code'] !== 'PHP_DEPRECATION'));
    $php = array_values(array_filter($items, static fn(array $item): bool => $item['code'] === 'PHP_DEPRECATION'));
    [$drupal_errors, $drupal_warnings] = $this->countSeverities($drupal);
    [$php_errors, $php_warnings] = $this->countSeverities($php);
    [$asset_errors, $asset_warnings] = $this->countSeverities($asset_items);

    $drupal_count = $drupal_errors + $drupal_warnings;
    $php_count = $php_errors + $php_warnings;
    $files = max(1, (int) $stats['files_analyzed']);

    $fixes = array_map(static fn(array $file): array => [
      'file' => $file['file'],
      'rules' => $file['rules'],
      'diff' => $file['diff'],
      'fix_command' => $file['fix_command'] ?? NULL,
    ], $rector_files);

    return [
      '_files' => [
        'drupal_deprecations' => $this->createResult($drupal, $drupal_errors, $drupal_warnings, 0),
        'php_deprecations' => $this->createResult($php, $php_errors, $php_warnings, 0),
        'asset_deprecations' => $this->createResult($asset_items, $asset_errors, $asset_warnings, 0),
        'rector_fixes' => $this->createDataSection(['files' => $fixes], count($fixes)),
        'coverage' => $this->createDataSection($stats),
      ],
      'score' => $this->buildScores(
        $this->calculateFactorScore($drupal_count, $files),
        $this->calculateFactorScore($php_count, $files),
        (string) $this->formatPlural($drupal_count, '1 deprecated usage', '@count deprecated usages'),
        (string) $this->formatPlural($php_count, '1 deprecated usage', '@count deprecated usages'),
      ),
      'stats' => $stats,
    ];
  }

  /**
   * Creates the stats of a run that did not analyze code.
   *
   * @param bool $available
   *   Whether the analysis can run.
   * @param int $php_version_id
   *   The target PHP version id.
   * @param string $phpstan_status
   *   The status of PHPStan.
   * @param string $reason
   *   The reason of the status.
   *
   * @return array<string, mixed>
   *   The stats.
   */
  protected function createStats(bool $available, int $php_version_id, string $phpstan_status, string $reason): array {
    $skipped = (string) $this->t('Not run.');
    return [
      'available' => $available,
      'files_analyzed' => 0,
      'php_version_id' => $php_version_id,
      'core_version' => \Drupal::VERSION,
      'phpstan' => ['status' => $phpstan_status, 'reason' => $reason],
      'rector' => ['status' => 'not_installed', 'reason' => $skipped, 'changed_files' => 0],
      'upgrade_status' => ['status' => 'not_enabled', 'reason' => $skipped, 'extensions' => 0],
    ];
  }

  /**
   * Creates the result when the analysis cannot run.
   *
   * @param string $code
   *   The result code.
   * @param string|\Drupal\Component\Render\MarkupInterface $message
   *   The message.
   * @param string $phpstan_status
   *   The PHPStan status for the stats.
   * @param string $reason
   *   The reason for the stats and the score descriptions.
   * @param int $php_version_id
   *   The target PHP version id.
   *
   * @return array<string, mixed>
   *   The analysis result, with all the sections.
   */
  protected function createFailureResult(string $code, string|MarkupInterface $message, string $phpstan_status, string $reason, int $php_version_id): array {
    $stats = $this->createStats(FALSE, $php_version_id, $phpstan_status, $reason);
    $details = [];
    if ($code === 'DEPRECATIONS_TOOL_MISSING') {
      $details['install_command'] = self::INSTALL_COMMAND;
    }

    return [
      '_files' => [
        'drupal_deprecations' => $this->createResult([$this->createFinding('error', $code, $message, $details)], 1, 0, 0),
        'php_deprecations' => $this->createResult([], 0, 0, 0),
        'asset_deprecations' => $this->createResult([], 0, 0, 0),
        'rector_fixes' => $this->createDataSection(['files' => []]),
        'coverage' => $this->createDataSection($stats),
      ],
      'score' => $this->buildScores(0, 0, $reason, $reason),
      'stats' => $stats,
    ];
  }

  /**
   * Creates the result when there is no code to analyze.
   *
   * @param int $php_version_id
   *   The target PHP version id.
   *
   * @return array<string, mixed>
   *   The analysis result, with all the sections.
   */
  protected function createNoCodeResult(int $php_version_id): array {
    $stats = $this->createStats(TRUE, $php_version_id, 'ok', '');
    $description = (string) $this->t('No custom code to analyze');

    return [
      '_files' => [
        'drupal_deprecations' => $this->createResult([], 0, 0, 0),
        'php_deprecations' => $this->createResult([], 0, 0, 0),
        'asset_deprecations' => $this->createResult([], 0, 0, 0),
        'rector_fixes' => $this->createDataSection(['files' => []]),
        'coverage' => $this->createDataSection($stats),
      ],
      'score' => $this->buildScores(100, 100, $description, $description),
      'stats' => $stats,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'drupal_deprecations' => [
        'label' => $this->t('Drupal and library deprecations'),
        'description' => $this->t('Deprecated Drupal core, contrib and library APIs, with the fix Rector proposes when there is one.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['drupal_deprecations'],
        'file_key' => 'drupal_deprecations',
        'score_factor_key' => 'drupal_deprecations',
      ],
      'php_deprecations' => [
        'label' => $this->t('PHP deprecations'),
        'description' => $this->t('Deprecated PHP functions, classes and methods for the target PHP version.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['php_deprecations'],
        'file_key' => 'php_deprecations',
        'score_factor_key' => 'php_deprecations',
      ],
      'asset_deprecations' => [
        'label' => $this->t('Template, library, route and config deprecations (informational)'),
        'description' => $this->t('Deprecations in Twig templates, libraries, routing, CSS and views config, found by the Upgrade Status module. They do not affect the score.'),
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'asset_deprecations',
        'score_factor_key' => NULL,
      ],
      'rector_fixes' => [
        'label' => $this->t('Rector fixes (informational)'),
        'description' => $this->t('The changes Rector proposes, by file. The fix command applies every change of that file.'),
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'rector_fixes',
        'score_factor_key' => NULL,
      ],
      'coverage' => [
        'label' => $this->t('Tool coverage (informational)'),
        'description' => $this->t('Which tools ran, and which optional tools are missing.'),
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'coverage',
        'score_factor_key' => NULL,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];

    return match ($check_id) {
      'drupal_deprecations' => $this->buildDeprecationList($files['drupal_deprecations']['results'] ?? [], (string) $this->t('No deprecated Drupal or library code found.')),
      'php_deprecations' => $this->buildDeprecationList($files['php_deprecations']['results'] ?? [], (string) $this->t('No deprecated PHP code found.')),
      'asset_deprecations' => $this->buildAssetContent($files['asset_deprecations']['results'] ?? []),
      'rector_fixes' => $this->buildRectorFixesContent($files['rector_fixes']['data']['files'] ?? []),
      'coverage' => $this->buildCoverageContent($files['coverage']['data'] ?? []),
      default => [],
    };
  }

  /**
   * Builds the faceted list of deprecation findings.
   *
   * @param array<int, array<string, mixed>> $results
   *   The result items.
   * @param string $success_message
   *   The message shown when there are no items.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildDeprecationList(array $results, string $success_message): array {
    return $this->ui->buildIssueListFromResults(
      $results,
      $success_message,
      function (array $item, $ui): array {
        $details = $item['details'] ?? [];
        $severity = $ui->normalizeSeverity((string) ($item['severity'] ?? 'warning'));
        $kind = match ($item['code'] ?? '') {
          'PHP_DEPRECATION' => 'php',
          'LIBRARY_DEPRECATION' => 'library',
          'DRUPAL_DEPRECATION' => 'drupal',
          default => 'tooling',
        };
        $tags = ['maintenance', $kind];
        $options = [
          'severity' => $severity,
          'code' => (string) ($item['code'] ?? ''),
          'file' => (string) ($details['file'] ?? ''),
          'line' => ($details['line'] ?? 0) ?: NULL,
          'label' => (string) ($item['message'] ?? ''),
          'description' => $this->buildDescription($item),
          'code_snippet' => $ui->buildIssueCodeSnippet($details, (string) ($item['severity'] ?? 'warning')),
          'tags' => $tags,
          'fixable' => !empty($details['auto_fixable']),
        ];
        $module_data = array_intersect_key($details, ['module' => TRUE, 'module_type' => TRUE]);
        if ($module_data !== []) {
          $options['custom_data'] = $module_data;
        }
        return $options;
      }
    );
  }

  /**
   * Builds the description of a finding.
   *
   * Tool output is only placed in '#plain_text' elements.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildDescription(array $item): array {
    $details = $item['details'] ?? [];
    $build = [
      'message' => $this->buildDescriptionLine($this->t('Message:'), (string) ($details['message'] ?? $item['message'] ?? '')),
    ];
    if (!empty($details['replacement'])) {
      $build['replacement'] = $this->buildDescriptionLine($this->t('Replacement:'), (string) $details['replacement']);
    }
    if (!empty($details['removed_in'])) {
      $build['removed_in'] = $this->buildDescriptionLine($this->t('Removed in:'), trim(($details['project'] ?? '') . ' ' . $details['removed_in']));
    }
    if (!empty($details['identifier'])) {
      $build['identifier'] = $this->buildDescriptionLine($this->t('Rule:'), (string) $details['identifier'], TRUE);
    }
    if (!empty($details['rector_rules'])) {
      $build['rules'] = $this->buildDescriptionLine($this->t('Rector rules applied to the file:'), implode(', ', $details['rector_rules']));
    }
    if (!empty($details['fix_command'])) {
      $build['fix'] = $this->buildDescriptionLine($this->t('Fix command (applies every Rector change in this file):'), (string) $details['fix_command'], TRUE);
    }
    if (!empty($details['install_command'])) {
      $build['install'] = $this->buildDescriptionLine($this->t('Install with:'), (string) $details['install_command'], TRUE);
    }
    return $build;
  }

  /**
   * Builds one paragraph: a translated label and a plain text value.
   *
   * @param string|\Drupal\Component\Render\MarkupInterface $label
   *   The translated label.
   * @param string $value
   *   The value, plain text.
   * @param bool $code
   *   TRUE to show the value as code.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildDescriptionLine(string|MarkupInterface $label, string $value, bool $code = FALSE): array {
    $value_element = ['#plain_text' => $value];
    if ($code) {
      $value_element += ['#prefix' => '<code>', '#suffix' => '</code>'];
    }
    return [
      '#prefix' => '<p>',
      '#suffix' => '</p>',
      'label' => ['#prefix' => '<strong>', '#markup' => $label, '#suffix' => '</strong> '],
      'value' => $value_element,
    ];
  }

  /**
   * Builds the table of asset deprecations.
   *
   * @param array<int, array<string, mixed>> $results
   *   The result items.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildAssetContent(array $results): array {
    $headers = [
      $this->ui->header((string) $this->t('File')),
      $this->ui->header((string) $this->t('Line'), 'right'),
      $this->ui->header((string) $this->t('Analyzer')),
      $this->ui->header((string) $this->t('Message')),
    ];
    $rows = [];
    foreach ($results as $item) {
      $details = $item['details'] ?? [];
      $rows[] = $this->ui->row([
        $this->ui->cell(Html::escape((string) ($details['file'] ?? ''))),
        $this->ui->cell(Html::escape((string) ($details['line'] ?? 0)), ['align' => 'right']),
        $this->ui->cell(Html::escape((string) ($details['identifier'] ?? ''))),
        $this->ui->cell(Html::escape((string) ($details['message'] ?? $item['message'] ?? ''))),
      ]);
    }
    return $this->ui->table($headers, $rows, ['empty' => (string) $this->t('No template, library, route or config deprecations found, or the Upgrade Status module is not enabled.')]);
  }

  /**
   * Builds the table of the changes Rector proposes.
   *
   * @param array<int, array<string, mixed>> $files
   *   The files: file, rules, diff and fix_command.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildRectorFixesContent(array $files): array {
    $headers = [
      $this->ui->header((string) $this->t('File, rules and fix command')),
      $this->ui->header((string) $this->t('Diff')),
    ];
    $rows = [];
    foreach ($files as $file) {
      $summary = '<div><strong>' . Html::escape((string) ($file['file'] ?? '')) . '</strong></div>'
        . '<div>' . Html::escape(implode(', ', $this->getShortRuleNames((array) ($file['rules'] ?? [])))) . '</div>'
        . '<div><code>' . Html::escape((string) ($file['fix_command'] ?? '')) . '</code></div>';
      $rows[] = $this->ui->row([
        $this->ui->cell($summary, ['wrap' => TRUE]),
        // The cell() helper takes strings only; the diff is a render array
        // whose lines the code template escapes.
        [
          '#content' => $this->ui->code($this->buildDiffLines((string) ($file['diff'] ?? '')), ['severity' => 'notice']),
          '#wrap' => TRUE,
        ],
      ]);
    }
    return $this->ui->table($headers, $rows, ['empty' => (string) $this->t('Rector proposes no changes, or Rector is not installed.')]);
  }

  /**
   * Converts a diff to the lines of a code block, cut to a maximum.
   *
   * @param string $diff
   *   The unified diff.
   *
   * @return array<int, array<string, mixed>>
   *   The lines. When the diff is longer than the maximum, a last line with
   *   an ellipsis follows the first lines.
   */
  protected function buildDiffLines(string $diff): array {
    $all = explode("\n", rtrim($diff, "\n"));
    $lines = [];
    foreach (array_slice($all, 0, self::MAX_DIFF_LINES) as $index => $content) {
      $changed = (str_starts_with($content, '+') && !str_starts_with($content, '+++'))
        || (str_starts_with($content, '-') && !str_starts_with($content, '---'));
      $lines[] = ['number' => $index + 1, 'content' => $content, 'is_highlight' => $changed];
    }
    if (count($all) > self::MAX_DIFF_LINES) {
      $lines[] = ['number' => self::MAX_DIFF_LINES + 1, 'content' => '…', 'is_highlight' => FALSE];
    }
    return $lines;
  }

  /**
   * Builds the table of tool coverage.
   *
   * @param array<string, mixed> $stats
   *   The stats.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildCoverageContent(array $stats): array {
    $headers = [
      $this->ui->header((string) $this->t('Tool')),
      $this->ui->header((string) $this->t('Status')),
      $this->ui->header((string) $this->t('Details')),
    ];
    $rows = [];
    $tools = [
      'phpstan' => (string) $this->t('PHPStan'),
      'rector' => (string) $this->t('Rector (optional)'),
      'upgrade_status' => (string) $this->t('Upgrade Status (optional)'),
    ];
    foreach ($tools as $key => $label) {
      $tool = $stats[$key] ?? [];
      $rows[] = $this->ui->row([
        $this->ui->cell(Html::escape($label)),
        $this->ui->cell(Html::escape($this->getStatusLabel((string) ($tool['status'] ?? '')))),
        $this->ui->cell(Html::escape((string) ($tool['reason'] ?? ''))),
      ]);
    }
    $version_id = (int) ($stats['php_version_id'] ?? 0);
    $rows[] = $this->ui->row([
      $this->ui->cell(Html::escape((string) $this->t('Files analyzed'))),
      $this->ui->cell(Html::escape((string) ($stats['files_analyzed'] ?? 0))),
      $this->ui->cell(''),
    ]);
    $rows[] = $this->ui->row([
      $this->ui->cell(Html::escape((string) $this->t('Target PHP version'))),
      $this->ui->cell(Html::escape(sprintf('%d.%d', intdiv($version_id, 10000), intdiv($version_id % 10000, 100)))),
      $this->ui->cell(''),
    ]);
    $rows[] = $this->ui->row([
      $this->ui->cell(Html::escape((string) $this->t('Drupal core version'))),
      $this->ui->cell(Html::escape((string) ($stats['core_version'] ?? ''))),
      $this->ui->cell(''),
    ]);
    return $this->ui->table($headers, $rows);
  }

  /**
   * Gets the label of a tool status.
   *
   * @param string $status
   *   The status code.
   *
   * @return string
   *   The translated label.
   */
  protected function getStatusLabel(string $status): string {
    return match ($status) {
      'ok' => (string) $this->t('Available'),
      'not_installed' => (string) $this->t('Not installed'),
      'not_enabled' => (string) $this->t('Not enabled'),
      'missing_packages' => (string) $this->t('Missing packages'),
      'failed' => (string) $this->t('Failed'),
      'timeout' => (string) $this->t('Timed out'),
      default => $status,
    };
  }

}
