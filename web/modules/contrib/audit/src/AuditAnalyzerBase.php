<?php

declare(strict_types=1);

namespace Drupal\audit;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\StaticAnalysis\RuleOverrides;
use Drupal\audit\StaticAnalysis\SuppressionMap;
use Drupal\Component\Plugin\PluginBase;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Base class for audit_analyzer plugins.
 */
abstract class AuditAnalyzerBase extends PluginBase implements AuditAnalyzerInterface, ContainerFactoryPluginInterface {

  use StringTranslationTrait;

  /**
   * The component builder service.
   */
  protected AuditComponentBuilder $ui;

  /**
   * The config factory service.
   *
   * Declared here because most analyzers need it; subclasses assign it in
   * their create() implementation. Only access it from analyzers that
   * inject it.
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * The module handler service.
   *
   * See $configFactory for the injection convention.
   */
  protected ModuleHandlerInterface $moduleHandler;

  /**
   * The entity type manager service.
   *
   * See $configFactory for the injection convention.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The database connection.
   *
   * See $configFactory for the injection convention.
   */
  protected Connection $database;

  /**
   * The static rule overrides, parsed on first use.
   *
   * @see ::getRuleOverrides()
   */
  protected ?RuleOverrides $ruleOverrides = NULL;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    // @phpstan-ignore new.static
    $instance = new static($configuration, $plugin_id, $plugin_definition);
    $instance->ui = $container->get('audit.component_builder');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    /** @var array<string, mixed> $definition */
    $definition = $this->pluginDefinition;
    return (string) $definition['label'];
  }

  /**
   * {@inheritdoc}
   */
  public function description(): string {
    /** @var array<string, mixed> $definition */
    $definition = $this->pluginDefinition;
    return (string) ($definition['description'] ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputDirectory(): string {
    /** @var array<string, mixed> $definition */
    $definition = $this->pluginDefinition;
    return $definition['output_directory'] ?? $this->getPluginId();
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $config
   *   The current configuration values.
   */
  public function buildConfigurationForm(array $config): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function checkRequirements(): array {
    return [];
  }

  /**
   * Creates a standardized result array.
   *
   * @param array<int, array<string, mixed>> $results
   *   Array of result items.
   * @param int $errors
   *   Number of errors.
   * @param int $warnings
   *   Number of warnings.
   * @param int $notices
   *   Number of notices.
   *
   * @return array<string, mixed>
   *   Standardized result array with metadata, summary, and results.
   */
  protected function createResult(array $results, int $errors = 0, int $warnings = 0, int $notices = 0): array {
    return [
      'metadata' => [
        'analyzer' => $this->getPluginId(),
        'timestamp' => (new \DateTime())->format(\DateTime::ATOM),
      ],
      'summary' => [
        'errors' => $errors,
        'warnings' => $warnings,
        'notices' => $notices,
      ],
      'results' => $results,
    ];
  }

  /**
   * Creates a result item.
   *
   * @param string $severity
   *   The severity: 'error', 'warning', 'notice', or 'info'.
   * @param string $code
   *   The error code.
   * @param string|\Drupal\Component\Render\MarkupInterface $message
   *   The message: plain text, or a translated string, which is converted to
   *   plain text. Pass $this->t(...) without casting it to a string.
   * @param array<string, mixed> $details
   *   Additional details.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  protected function createResultItem(string $severity, string $code, string|MarkupInterface $message, array $details = []): array {
    return [
      'severity' => $severity,
      'code' => $code,
      'message' => $this->plainText($message),
      'details' => $details,
    ];
  }

  /**
   * Converts a translated string to plain text.
   *
   * Result messages, score factor labels and descriptions are plain text:
   * they are stored, printed by Drush as JSON, sent to DruScan and escaped
   * when rendered. A translated string has its placeholders already escaped
   * for HTML, so casting it to a string and escaping it again would show
   * "&amp;" or "&quot;" instead of the characters.
   *
   * @param string|\Drupal\Component\Render\MarkupInterface $text
   *   Plain text, returned as it is, or translated markup.
   *
   * @return string
   *   The plain text.
   */
  protected function plainText(string|MarkupInterface $text): string {
    return $text instanceof MarkupInterface ? Html::decodeEntities((string) $text) : $text;
  }

  /**
   * Gets the static rule overrides from audit.settings:rule_overrides.
   *
   * @return \Drupal\audit\StaticAnalysis\RuleOverrides
   *   The overrides, parsed once per analyzer instance.
   */
  protected function getRuleOverrides(): RuleOverrides {
    $this->ruleOverrides ??= RuleOverrides::fromString(
      (string) ($this->configFactory->get('audit.settings')->get('rule_overrides') ?? ''),
    );
    return $this->ruleOverrides;
  }

  /**
   * Checks whether a module is listed in audit.settings:allowed_modules.
   *
   * @param string $module
   *   The module machine name.
   *
   * @return bool
   *   TRUE if the site keeps the module enabled on purpose.
   */
  protected function isModuleAllowed(string $module): bool {
    return in_array($module, $this->configuredModuleList('allowed_modules'), TRUE);
  }

  /**
   * Checks whether a module is listed in audit.settings:not_needed_modules.
   *
   * @param string $module
   *   The module machine name.
   *
   * @return bool
   *   TRUE if the site declared it does not use the module on purpose.
   */
  protected function isModuleNotNeeded(string $module): bool {
    return in_array($module, $this->configuredModuleList('not_needed_modules'), TRUE);
  }

  /**
   * Acknowledges a missing module finding for a module the site does not use.
   *
   * @param array<string, mixed> $item
   *   A result item built by createResultItem().
   *
   * @return array<string, mixed>
   *   The acknowledged item: severity 'info', not counted in any score.
   */
  protected function acknowledgeNotNeededModule(array $item): array {
    return $this->acknowledgeResultItem($item, (string) $this->t('declared as not needed in the audit settings'));
  }

  /**
   * Reads a whitespace-separated module list from audit.settings.
   *
   * @param string $key
   *   The configuration key.
   *
   * @return array<int, string>
   *   The module machine names.
   */
  private function configuredModuleList(string $key): array {
    $config = $this->configFactory->get('audit.settings');
    $raw = $config instanceof ImmutableConfig ? (string) ($config->get($key) ?? '') : '';
    return preg_split('/\s+/', trim($raw)) ?: [];
  }

  /**
   * Marks a result item as acknowledged by an inline audit-ignore marker.
   *
   * Acknowledged findings stay in the report with their reason but become
   * informational, so, like every 'info' item, they do not count towards the
   * summary or the score.
   *
   * @param array<string, mixed> $item
   *   A result item built by createResultItem().
   * @param string $reason
   *   The reason given in the marker, or an empty string.
   *
   * @return array<string, mixed>
   *   The acknowledged result item.
   *
   * @see \Drupal\audit\StaticAnalysis\SuppressionMap
   */
  protected function acknowledgeResultItem(array $item, string $reason): array {
    $item['severity'] = 'info';
    // Messages are plain text, escaped when rendered: the values are put in
    // the translated template as they are, so quotes are not turned into
    // HTML entities.
    $template = $reason === ''
      ? (string) $this->t('@message (acknowledged)')
      : (string) $this->t('@message (acknowledged: @reason)');
    $item['message'] = strtr($template, [
      '@message' => (string) $item['message'],
      '@reason' => $reason,
    ]);
    $item['details']['acknowledged'] = TRUE;
    $item['details']['acknowledged_reason'] = $reason;
    return $item;
  }

  /**
   * Adds where a configuration value comes from to a site-level finding.
   *
   * Overrides ($config in settings.php, or a config override service) change
   * the active value without changing the stored configuration, so the same
   * exported configuration can produce different findings on each
   * environment. When the value is overridden, the message says so and the
   * details include the stored value.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The configuration object the value was read from.
   * @param string $key
   *   The configuration key.
   * @param string $message
   *   The finding message.
   * @param array<string, mixed> $details
   *   The finding details.
   *
   * @return array{string, array<string, mixed>}
   *   The message and the details, for createResultItem().
   */
  protected function addConfigValueSource(ImmutableConfig $config, string $key, string $message, array $details): array {
    if (!$config->hasOverrides($key)) {
      $details['value_source'] = 'configuration';
      return [$message, $details];
    }
    $stored = $config->getOriginal($key, FALSE);
    $details['value_source'] = 'override';
    $details['stored_value'] = $stored;
    $message .= ' ' . $this->plainText($this->t('This value is overridden outside the stored configuration (for example in settings.php); the stored @config:@key value is @stored.', [
      '@config' => $config->getName(),
      '@key' => $key,
      '@stored' => match (TRUE) {
        is_bool($stored) => $stored ? 'TRUE' : 'FALSE',
        is_scalar($stored) => (string) $stored,
        default => json_encode($stored) ?: '',
      },
    ]));
    return [$message, $details];
  }

  /**
   * Accepts a finding caused by a value overridden only in this environment.
   *
   * Development environments override some values on purpose (DDEV's
   * settings.ddev.php sets error_level to verbose). When
   * audit.settings:accept_environment_overrides is set, typically in that
   * environment's settings.php, such a finding is acknowledged as long as the
   * stored configuration, which is what gets deployed, is production-safe.
   *
   * @param array<string, mixed> $item
   *   The result item built for the effective value.
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The configuration object the value was read from.
   * @param string $key
   *   The configuration key.
   * @param callable(mixed): bool $is_safe
   *   Tells whether a value passes the check.
   *
   * @return array<string, mixed>|null
   *   The acknowledged item, or NULL when the finding stands: the setting is
   *   off, the value is not overridden, or the stored value fails too.
   */
  protected function acceptEnvironmentOverride(array $item, ImmutableConfig $config, string $key, callable $is_safe): ?array {
    if (!$this->configFactory->get('audit.settings')->get('accept_environment_overrides') || !$config->hasOverrides($key)) {
      return NULL;
    }
    $stored = $config->getOriginal($key, FALSE);
    if (!$is_safe($stored)) {
      return NULL;
    }
    return $this->acknowledgeResultItem($item, (string) $this->t('overridden in this environment; the stored configuration is production-safe'));
  }

  /**
   * The exclude patterns used when audit.settings has none.
   *
   * Must stay equal to config/install/audit.settings.yml:exclude_patterns
   * (pinned by testDefaultExcludePatternsMatchInstallConfig in the unit test).
   */
  public const DEFAULT_EXCLUDE_PATTERNS = "*Test.php\n*TestBase.php\ntests/\nnode_modules/\n*.js\n*.css";

  /**
   * Gets the exclude patterns from audit.settings.
   *
   * One pattern per line; blank lines are dropped. See ::isExcludedPath()
   * for the pattern forms and how they match.
   *
   * @param bool $exclude_self
   *   TRUE to append the audit module path. Only the regex rule scanners
   *   (security, performance, cache) pass TRUE: their rule definitions match
   *   themselves. The tool-based audits (phpcs, phpstan, twig, complexity,
   *   duplication) must stay able to audit the audit module.
   *
   * @return list<string>
   *   The patterns, with the audit module path last when requested.
   */
  protected function getExcludePatterns(bool $exclude_self = FALSE): array {
    $raw = $this->configFactory->get('audit.settings')->get('exclude_patterns') ?? self::DEFAULT_EXCLUDE_PATTERNS;
    $patterns = array_values($this->splitLines((string) $raw));
    if ($exclude_self) {
      return [...$patterns, $this->moduleHandler->getModule('audit')->getPath()];
    }
    return $patterns;
  }

  /**
   * Finds the files to scan in the audit.settings scan directories.
   *
   * Skips the paths matching audit.settings:exclude_patterns (see
   * ::isExcludedPath() for the pattern forms) and the audit module itself,
   * whose rule definitions would match its own rules.
   *
   * @param string $project_root
   *   The project root the scan directories are relative to.
   * @param array<int, string> $extensions
   *   File extensions to include, without the dot.
   *
   * @return array<string, string>
   *   Paths relative to the project root, keyed by absolute path.
   */
  protected function findScanFiles(string $project_root, array $extensions): array {
    $config = $this->configFactory->get('audit.settings');
    $directories = $this->filterScanDirectories($this->splitLines((string) ($config->get('scan_directories') ?? "web/modules/custom\nweb/themes/custom")));
    $excludes = $this->getExcludePatterns(TRUE);

    $files = [];
    foreach ($directories as $directory) {
      $full_path = $project_root . '/' . ltrim($directory, '/');
      if (!is_dir($full_path)) {
        continue;
      }
      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($full_path, \RecursiveDirectoryIterator::SKIP_DOTS)
      );
      foreach ($iterator as $file) {
        /** @var \SplFileInfo $file */
        if (!$file->isFile() || !in_array($file->getExtension(), $extensions, TRUE)) {
          continue;
        }
        $path = $file->getPathname();
        if (!$this->isExcludedPath($path, $file->getFilename(), $excludes)) {
          $files[$path] = substr($path, strlen($project_root) + 1);
        }
      }
    }
    return $files;
  }

  /**
   * Checks a file against exclude patterns.
   *
   * Three pattern forms, decided by where the slashes are:
   * - No slash (*Test.php, Foo?.php, tests): a file name glob, where * is any
   *   run of characters and ? one character; a name without wildcards also
   *   matches a directory of that name anywhere in the path.
   * - Only a trailing slash (tests/, node_modules/): a directory segment
   *   anywhere in the path.
   * - A slash inside (vendor/*, * /tests/*, src/Legacy/*.php,
   *   modules/custom/audit): a path glob matched against the whole path,
   *   starting at a directory boundary and ending at a directory boundary or
   *   the end of the path; * may span directories, ? is one character other
   *   than a slash. A directory path with a trailing slash (as passed when
   *   pruning directories) matches the same way.
   *
   * @param string $path
   *   The absolute file path, or a directory path ending with a slash.
   * @param string $filename
   *   The file name.
   * @param array<int, string> $excludes
   *   The patterns, one per entry; empty entries are ignored.
   *
   * @return bool
   *   TRUE if any pattern matches.
   */
  protected function isExcludedPath(string $path, string $filename, array $excludes): bool {
    foreach ($excludes as $exclude) {
      if ($exclude === '') {
        continue;
      }
      if (str_contains(rtrim($exclude, '/'), '/')) {
        $glob = str_replace(['\\*', '\\?'], ['.*', '[^\/]'], preg_quote(trim($exclude, '/'), '/'));
        if (preg_match('/(^|\/)' . $glob . '(\/|$)/', $path)) {
          return TRUE;
        }
        continue;
      }
      $glob = '/^' . str_replace(['\\*', '\\?'], ['.*', '.'], preg_quote($exclude, '/')) . '$/';
      if (preg_match($glob, $filename) || str_contains($path, '/' . trim($exclude, '/') . '/')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Applies rule overrides and audit-ignore markers to one file's findings.
   *
   * @param array<int, array<string, mixed>> $items
   *   Result items found in one file, with 'file' (relative to the project
   *   root) and 'line' in their details.
   * @param string $content
   *   The raw file content, where the markers are read from.
   *
   * @return array<int, array<string, mixed>>
   *   The items without the disabled ones, with overridden severities, and
   *   acknowledged when a marker covers them.
   *
   * @see \Drupal\audit\StaticAnalysis\RuleOverrides
   * @see \Drupal\audit\StaticAnalysis\SuppressionMap
   */
  protected function applyFindingOverrides(array $items, string $content): array {
    $suppressions = NULL;
    $kept = [];
    foreach ($items as $item) {
      $code = (string) ($item['code'] ?? '');
      $severity = $this->getRuleOverrides()->apply($code, (string) ($item['details']['file'] ?? ''), (string) ($item['severity'] ?? ''));
      if ($severity === NULL) {
        continue;
      }
      $item['severity'] = $severity;
      $suppressions ??= SuppressionMap::fromContent($content);
      $reason = $suppressions->reasonFor((int) ($item['details']['line'] ?? 0), $code);
      $kept[] = $reason !== NULL ? $this->acknowledgeResultItem($item, $reason) : $item;
    }
    return $kept;
  }

  /**
   * Checks that a configured scan directory stays inside the project.
   *
   * The analyzers read files from these directories and show lines of them
   * in the reports, so a path that climbs with ".." or an absolute path
   * outside the project would expose any file on the server. Absolute paths
   * inside the project are still accepted.
   *
   * @param string $directory
   *   One line of the scan_directories setting.
   *
   * @return bool
   *   TRUE if the directory may be scanned.
   */
  public static function isScanDirectoryAllowed(string $directory): bool {
    $directory = trim($directory);
    if ($directory === '' || str_contains($directory, "\0")) {
      return FALSE;
    }
    if (in_array('..', preg_split('#[/\\\\]+#', $directory) ?: [], TRUE)) {
      return FALSE;
    }
    // A leading slash is read relative to the docroot or the project root
    // first; only a directory found nowhere else is taken as absolute.
    $project_root = dirname(DRUPAL_ROOT);
    if (str_starts_with($directory, '/') && !is_dir(DRUPAL_ROOT . $directory) && !is_dir($project_root . $directory) && is_dir($directory)) {
      $real_directory = realpath($directory);
      $real_root = realpath($project_root);
      return $real_directory !== FALSE && $real_root !== FALSE
        && str_starts_with($real_directory . '/', rtrim($real_root, '/') . '/');
    }
    return TRUE;
  }

  /**
   * Keeps only the scan directories that stay inside the project.
   *
   * @param array<int|string, string> $directories
   *   The configured directories, one per item.
   *
   * @return array<int, string>
   *   The allowed directories.
   *
   * @see self::isScanDirectoryAllowed()
   */
  protected function filterScanDirectories(array $directories): array {
    return array_values(array_filter($directories, [static::class, 'isScanDirectoryAllowed']));
  }

  /**
   * Finds an executable installed by Composer.
   *
   * Looks in Composer's `config.bin-dir`, read from the project's
   * composer.json (default `vendor/bin`, but scaffolds such as
   * drupal-composer set it to `bin/`), then in the usual `vendor/bin/` and
   * `bin/` locations next to or above the docroot.
   *
   * @param string $name
   *   The binary name.
   *
   * @return string|null
   *   The path to an executable file, or NULL if none was found.
   */
  protected function findVendorBinary(string $name): ?string {
    $candidates = [];
    $composer_bin_dir = $this->detectComposerBinDir();
    if ($composer_bin_dir !== NULL) {
      $candidates[] = $composer_bin_dir . '/' . $name;
    }
    $candidates[] = DRUPAL_ROOT . '/../vendor/bin/' . $name;
    $candidates[] = DRUPAL_ROOT . '/vendor/bin/' . $name;
    $candidates[] = DRUPAL_ROOT . '/../bin/' . $name;

    foreach ($candidates as $path) {
      if (is_file($path) && is_executable($path)) {
        return $path;
      }
    }

    return NULL;
  }

  /**
   * Detects Composer's bin directory from the project's composer.json.
   *
   * Reads the `config.bin-dir` key (default `vendor/bin`) from the
   * composer.json located next to or one level above DRUPAL_ROOT, resolved
   * relative to that file, as Composer does.
   *
   * @return string|null
   *   Absolute path to the bin directory if it exists, NULL otherwise.
   */
  private function detectComposerBinDir(): ?string {
    foreach ([dirname(DRUPAL_ROOT) . '/composer.json', DRUPAL_ROOT . '/composer.json'] as $composer_json) {
      if (!is_file($composer_json) || !is_readable($composer_json)) {
        continue;
      }
      $data = json_decode((string) file_get_contents($composer_json), TRUE);
      if (!is_array($data)) {
        continue;
      }
      $bin_dir = $data['config']['bin-dir'] ?? 'vendor/bin';
      $resolved = dirname($composer_json) . '/' . ltrim((string) $bin_dir, '/');
      if (is_dir($resolved)) {
        return $resolved;
      }
    }
    return NULL;
  }

  /**
   * Returns a working directory for an external tool, private to this user.
   *
   * Tools such as PHPStan load PHP code from their cache directory. In the
   * shared system temporary directory, a predictable directory created
   * first by another local user, or replaced with a symbolic link, would let
   * that user run code as the web server, so every level is created with
   * mode 0700 and checked before use.
   *
   * @param string $tool
   *   The tool name, used as the subdirectory.
   *
   * @return string
   *   The absolute path of the directory.
   *
   * @throws \RuntimeException
   *   When the directory cannot be created or is not private to this user.
   */
  protected function getToolTempDirectory(string $tool): string {
    // The same temporary directory core uses; one directory per project, so
    // several sites on a server do not share caches.
    $base = (string) (Settings::get('file_temp_path') ?: sys_get_temp_dir());
    $project = $base . '/drupal_audit_' . substr(hash('sha256', DRUPAL_ROOT), 0, 12);

    foreach ([$project, $project . '/' . $tool] as $directory) {
      if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        throw new \RuntimeException(sprintf('Could not create the temporary directory %s.', $directory));
      }
      clearstatcache(TRUE, $directory);
      $foreign_owner = function_exists('posix_geteuid') && fileowner($directory) !== posix_geteuid();
      if (is_link($directory) || $foreign_owner || (fileperms($directory) & 0077) !== 0) {
        throw new \RuntimeException(sprintf('The temporary directory %s must be a directory owned by the web server user and not accessible to other users (mode 0700). Remove it so that it is created again.', $directory));
      }
    }

    return $project . '/' . $tool;
  }

  /**
   * Splits a multiline setting into trimmed, non-empty lines.
   *
   * @return array<int, string>
   *   The lines.
   */
  protected function splitLines(string $value): array {
    return array_values(array_filter(array_map('trim', preg_split('/\R/', $value) ?: [])));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $data
   *   The analysis data loaded from the JSON file.
   */
  public function buildDetailedResults(array $data): array {
    $checks = $this->getAuditChecks();

    // If no checks defined, return empty (analyzer doesn't use this pattern).
    if (empty($checks)) {
      return [];
    }

    $files = $data['_files'] ?? [];
    $score_factors = $data['score']['factors'] ?? [];
    $sections_data = [];

    foreach ($checks as $check_id => $check) {
      $sections_data[] = $this->buildSectionData($check_id, $check, $files, $score_factors, $data);
    }

    // Sort sections: affects_score first, then by errors > warnings > notices.
    usort($sections_data, [$this, 'compareSections']);

    // Build the sections.
    $build = [];
    foreach ($sections_data as $section_data) {
      $build[$section_data['check_id']] = $this->buildCheckSection($section_data);
    }

    return $build;
  }

  /**
   * Builds data for a single check section.
   *
   * @param string $check_id
   *   The check identifier.
   * @param array<string, mixed> $check
   *   The check definition.
   * @param array<string, mixed> $files
   *   The files data from analysis results.
   * @param array<string, mixed> $score_factors
   *   The score factors from analysis results.
   * @param array<string, mixed> $data
   *   The full analysis data.
   *
   * @return array<string, mixed>
   *   Section data with check_id, check, counters, score_data, and content.
   */
  private function buildSectionData(string $check_id, array $check, array $files, array $score_factors, array $data): array {
    $file_key = $check['file_key'] ?? $check_id;
    $file_data = $files[$file_key] ?? [];
    $counters = $this->ui->calculateCounters($file_data);

    $this->mergeExtraFileCounters($counters, $check, $files);

    $score_data = $this->resolveScoreData($check_id, $check, $score_factors);

    return [
      'check_id' => $check_id,
      'check' => $check,
      'counters' => $counters,
      'score_data' => $score_data,
      'content' => $this->buildCheckContent($check_id, $data),
    ];
  }

  /**
   * Merges counters from extra file keys into the main counters.
   *
   * @param array<string, int> $counters
   *   The counters array to merge into (modified by reference).
   * @param array<string, mixed> $check
   *   The check definition.
   * @param array<string, mixed> $files
   *   The files data from analysis results.
   */
  private function mergeExtraFileCounters(array &$counters, array $check, array $files): void {
    if (empty($check['extra_file_keys'])) {
      return;
    }
    foreach ($check['extra_file_keys'] as $extra_key) {
      $extra_counters = $this->ui->calculateCounters($files[$extra_key] ?? []);
      $counters['errors'] += $extra_counters['errors'];
      $counters['warnings'] += $extra_counters['warnings'];
      $counters['notices'] += $extra_counters['notices'];
      $counters['info'] += $extra_counters['info'];
      $counters['total'] += $extra_counters['total'];
    }
  }

  /**
   * Resolves score data for a check if it affects the score.
   *
   * @param string $check_id
   *   The check identifier.
   * @param array<string, mixed> $check
   *   The check definition.
   * @param array<string, mixed> $score_factors
   *   The score factors from analysis results.
   *
   * @return array<string, mixed>|null
   *   The score data array or NULL if this check doesn't affect the score.
   */
  private function resolveScoreData(string $check_id, array $check, array $score_factors): ?array {
    if (!($check['affects_score'] ?? FALSE)) {
      return NULL;
    }
    $score_factor_key = $check['score_factor_key'] ?? $check_id;
    return $score_factor_key ? ($score_factors[$score_factor_key] ?? NULL) : NULL;
  }

  /**
   * Compares two sections for sorting.
   *
   * Sections that affect score come first, then sorted by severity
   * (errors > warnings > notices > total).
   *
   * @param array<string, mixed> $a
   *   First section data.
   * @param array<string, mixed> $b
   *   Second section data.
   *
   * @return int
   *   Comparison result for usort.
   */
  private function compareSections(array $a, array $b): int {
    $a_affects_score = $a['check']['affects_score'] ?? FALSE;
    $b_affects_score = $b['check']['affects_score'] ?? FALSE;
    if ($a_affects_score !== $b_affects_score) {
      return $b_affects_score <=> $a_affects_score;
    }
    return $this->compareCounters($a['counters'], $b['counters']);
  }

  /**
   * Compares two counter arrays by severity order.
   *
   * @param array<string, int> $a
   *   First counters array.
   * @param array<string, int> $b
   *   Second counters array.
   *
   * @return int
   *   Comparison result for usort.
   */
  private function compareCounters(array $a, array $b): int {
    foreach (['errors', 'warnings', 'notices', 'total'] as $key) {
      if ($a[$key] !== $b[$key]) {
        return $b[$key] - $a[$key];
      }
    }
    return 0;
  }

  /**
   * Builds a check section with score, counters, and content.
   *
   * @param array<string, mixed> $section_data
   *   Section data with check, counters, score_data, and content.
   *
   * @return array<string, mixed>
   *   Render array for the section.
   */
  protected function buildCheckSection(array $section_data): array {
    $check = $section_data['check'];
    $counters = $section_data['counters'];

    return $this->ui->section(
      (string) ($check['label'] ?? ''),
      $section_data['content'],
      [
        'severity' => $this->determineSeverityFromCounters($counters),
        'description' => (string) ($check['description'] ?? ''),
        'open' => FALSE,
        'score' => $this->buildScoreElement($check, $section_data['score_data']),
        'counters' => ['#markup' => $this->ui->counterBadges($counters)],
        'file_types' => $this->buildFileTypesRender($check),
      ]
    );
  }

  /**
   * Determines the severity level based on issue counters.
   *
   * @param array<string, int> $counters
   *   The counters array with errors, warnings, and notices.
   *
   * @return string
   *   The severity level: 'error', 'warning', 'notice', or 'success'.
   */
  private function determineSeverityFromCounters(array $counters): string {
    if ($counters['errors'] > 0) {
      return 'error';
    }
    if ($counters['warnings'] > 0) {
      return 'warning';
    }
    if ($counters['notices'] > 0) {
      return 'notice';
    }
    return 'success';
  }

  /**
   * Builds the score circle element if the check affects the score.
   *
   * @param array<string, mixed> $check
   *   The check definition.
   * @param array<string, mixed>|null $score_data
   *   The score data or NULL.
   *
   * @return array<string, mixed>|null
   *   The score render array or NULL.
   */
  private function buildScoreElement(array $check, ?array $score_data): ?array {
    if (!($check['affects_score'] ?? FALSE) || $score_data === NULL) {
      return NULL;
    }
    return $this->ui->score($score_data['score'] ?? 0, '', 'small');
  }

  /**
   * Builds the file types badges render array.
   *
   * @param array<string, mixed> $check
   *   The check definition.
   *
   * @return array<string, mixed>|null
   *   The file types render array or NULL if no file types.
   */
  private function buildFileTypesRender(array $check): ?array {
    if (empty($check['file_types'])) {
      return NULL;
    }
    $file_types_html = '';
    foreach ($check['file_types'] as $type) {
      $file_types_html .= '<span class="audit-file-type audit-file-type--' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '</span> ';
    }
    return ['#markup' => $file_types_html];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    // Default implementation returns empty array.
    // Subclasses should override this to provide check-specific content.
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    // Default implementation: return value as-is.
    return $value;
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    // Default implementation returns empty array.
    // Subclasses should override this to declare their checks.
    return [];
  }

  /**
   * Extracts the module or theme machine name from a file path.
   *
   * Returns only the machine name (e.g., "audit", "paragraphs") without
   * any type suffix. Use extractModuleTypeFromPath() to get the type.
   *
   * @param string $file_path
   *   The file path (relative or absolute).
   *
   * @return string
   *   The module/theme machine name, or empty string if not detected.
   */
  protected function extractModuleOrThemeFromPath(string $file_path): string {
    $path = str_replace('\\', '/', $file_path);

    // Match modules/custom/<name>, modules/contrib/<name>,
    // themes/custom/<name>, themes/contrib/<name>.
    if (preg_match('#(?:modules|themes)/(?:custom|contrib)/([^/]+)#', $path, $matches)) {
      return $matches[1];
    }

    // Match modules/<name> or themes/<name> (without custom/contrib).
    if (preg_match('#(?:modules|themes)/([^/]+)#', $path, $matches)) {
      $excluded = ['custom', 'contrib'];
      if (!in_array($matches[1], $excluded, TRUE)) {
        return $matches[1];
      }
    }

    return '';
  }

  /**
   * Extracts the module/theme type (custom or contrib) from a file path.
   *
   * @param string $file_path
   *   The file path (relative or absolute).
   *
   * @return string
   *   The type: "custom", "contrib", or empty string if not detected.
   */
  protected function extractModuleTypeFromPath(string $file_path): string {
    $path = str_replace('\\', '/', $file_path);

    if (preg_match('#(?:modules|themes)/(custom|contrib)/[^/]+#', $path, $matches)) {
      return $matches[1];
    }

    return '';
  }

  /**
   * Builds module/theme custom_data array from a file path.
   *
   * Returns an array with 'module' (machine name) and optionally
   * 'module_type' (custom/contrib) for use in issue custom_data.
   *
   * @param string $file_path
   *   The file path to extract module info from.
   *
   * @return array<string, string>
   *   Array with 'module' and optionally 'module_type' keys, or empty array.
   */
  protected function buildModuleCustomData(string $file_path): array {
    $module_name = $this->extractModuleOrThemeFromPath($file_path);
    if ($module_name === '') {
      return [];
    }

    $data = ['module' => $module_name];
    $module_type = $this->extractModuleTypeFromPath($file_path);
    if ($module_type !== '') {
      $data['module_type'] = $module_type;
    }

    return $data;
  }

}
