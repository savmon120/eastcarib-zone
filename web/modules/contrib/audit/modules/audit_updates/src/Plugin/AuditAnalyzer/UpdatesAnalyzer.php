<?php

declare(strict_types=1);

namespace Drupal\audit_updates\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Component\Utility\DeprecationHelper;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Extension\ExtensionList;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\update\UpdateManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes pending module and theme updates.
 */
#[AuditAnalyzer(
  id: 'updates',
  label: new TranslatableMarkup('Updates Audit'),
  description: new TranslatableMarkup('Analyzes pending security and regular updates for modules and themes.'),
  menu_title: new TranslatableMarkup('Updates'),
  output_directory: 'updates',
  weight: 5,
)]
class UpdatesAnalyzer extends AuditAnalyzerBase {

  /**
   * Project data calculated by getProjectData() for this instance.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $projectData = NULL;

  /**
   * Score weights for different factors.
   *
   * Security updates are weighted much higher than regular updates.
   * Update health affects the overall reliability of update checks.
   */
  protected const SCORE_WEIGHTS = [
    'security_updates' => 60,
    'pending_updates' => 25,
    'update_health' => 15,
  ];

  /**
   * The module extension list service.
   *
   * @var \Drupal\Core\Extension\ModuleExtensionList
   */
  protected ModuleExtensionList $moduleExtensionList;

  /**
   * The theme extension list service.
   *
   * @var \Drupal\Core\Extension\ThemeExtensionList
   */
  protected ThemeExtensionList $themeExtensionList;

  /**
   * The key value factory service.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueFactoryInterface
   */
  protected KeyValueFactoryInterface $keyValueFactory;

  /**
   * The state service.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  protected StateInterface $state;

  /**
   * The logger channel factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected LoggerChannelFactoryInterface $loggerFactory;

  /**
   * The date formatter service.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * The update manager.
   *
   * @var \Drupal\update\UpdateManagerInterface
   */
  protected UpdateManagerInterface $updateManager;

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
    $instance->moduleHandler = $container->get('module_handler');
    $instance->configFactory = $container->get('config.factory');
    $instance->moduleExtensionList = $container->get('extension.list.module');
    $instance->themeExtensionList = $container->get('extension.list.theme');
    $instance->database = $container->get('database');
    $instance->keyValueFactory = $container->get('keyvalue');
    $instance->state = $container->get('state');
    $instance->loggerFactory = $container->get('logger.factory');
    $instance->dateFormatter = $container->get('date.formatter');
    $instance->updateManager = $container->get('update.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'ignore_regular_updates' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore regular updates in scoring'),
        '#description' => $this->t("Only penalize the score for security updates. Regular (non-security) updates will still be reported but won't affect the audit score. Useful for stable projects focused on security maintenance only."),
        '#default_value' => $config['ignore_regular_updates'] ?? FALSE,
      ],
    ];
  }

  /**
   * Checks if regular updates should be ignored in scoring.
   */
  protected function ignoreRegularUpdates(): bool {
    return (bool) $this->configFactory->get('audit_updates.settings')->get('ignore_regular_updates');
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $security_results = $this->analyzeSecurityUpdates();
    $regular_results = $this->analyzeRegularUpdates();
    $compatibility_results = $this->analyzeCompatibility();
    $update_health_results = $this->analyzeUpdateHealth();

    $scores = $this->calculateScores($security_results, $regular_results, $update_health_results);

    return [
      '_files' => [
        'security' => $security_results,
        'regular' => $regular_results,
        'compatibility' => $compatibility_results,
        'update_health' => $update_health_results,
      ],
      'score' => $scores,
    ];
  }

  /**
   * Analyzes security updates.
   *
   * @return array<string, mixed>
   *   The analysis results for security updates.
   */

  /**
   * Analyzes security updates.
   *
   * @return array<string, mixed>
   *   The analysis results for security updates.
   */
  protected function analyzeSecurityUpdates(): array {
    $project_data = $this->getProjectData();

    if ($project_data === NULL) {
      return $this->createUpdateCheckFailedResult();
    }

    $security_results = $this->collectSecurityUpdateResults($project_data);

    return $this->createSecurityResult($security_results['results'], $security_results['errors']);
  }

  /**
   * Creates a result for when update check fails.
   *
   * @return array<string, mixed>
   *   The failed check result structure.
   */
  private function createUpdateCheckFailedResult(): array {
    $results = [];
    $results[] = $this->createResultItem(
      'error',
      'UPDATE_CHECK_FAILED',
      (string) $this->t('Could not retrieve update information. Ensure cron is running and check internet connectivity.'),
      ['update_check_failed' => TRUE]
    );
    return $this->createResult($results, 1, 0, 0);
  }

  /**
   * Collects security update results from project data.
   *
   * @param array<string, mixed> $project_data
   *   The project data from the update module.
   *
   * @return array{results: list<array<string, mixed>>, errors: int}
   *   Array with 'results' and 'errors' keys.
   */
  private function collectSecurityUpdateResults(array $project_data): array {
    $results = [];
    $errors = 0;

    foreach ($project_data as $project_name => $project) {
      $status = $project['status'] ?? NULL;

      if ($status === UpdateManagerInterface::NOT_SECURE) {
        $results[] = $this->buildSecurityUpdateResultItem($project_name, $project);
        $errors++;
      }
    }

    return ['results' => $results, 'errors' => $errors];
  }

  /**
   * Builds a security update result item.
   *
   * @param string $project_name
   *   The project machine name.
   * @param array<string, mixed> $project
   *   The project data.
   *
   * @return array<string, mixed>
   *   The result item array.
   */
  private function buildSecurityUpdateResultItem(string $project_name, array $project): array {
    return $this->createResultItem(
      'error',
      'SECURITY_UPDATE',
      $this->t('Security update available for @name: @current → @recommended', [
        '@name' => $project_name,
        '@current' => $project['existing_version'] ?? 'unknown',
        '@recommended' => $project['recommended'] ?? 'unknown',
      ]),
      [
        'name' => $project_name,
        'label' => $project['title'] ?? $project_name,
        'current_version' => $project['existing_version'] ?? 'unknown',
        'recommended_version' => $project['recommended'] ?? 'unknown',
        'project_type' => $project['project_type'] ?? 'module',
        'link' => $project['link'] ?? NULL,
        'release_link' => $project['releases'][$project['recommended']]['release_link'] ?? NULL,
      ]
    );
  }

  /**
   * Creates the final security analysis result.
   *
   * @param list<array<string, mixed>> $results
   *   The collected result items.
   * @param int $errors
   *   The number of security errors found.
   *
   * @return array<string, mixed>
   *   The complete result structure.
   */
  private function createSecurityResult(array $results, int $errors): array {
    if ($errors === 0) {
      $results[] = $this->createResultItem(
        'info',
        'NO_SECURITY_UPDATES',
        (string) $this->t('No security updates pending.'),
        []
      );
    }

    return $this->createResult($results, $errors, 0, 0);
  }

  /**
   * Analyzes regular (non-security) updates.
   *
   * @return array<string, mixed>
   *   The analysis results for regular updates.
   */
  protected function analyzeRegularUpdates(): array {
    $project_data = $this->getProjectData();

    if ($project_data === NULL) {
      return $this->createResult([
        $this->createResultItem(
          'error',
          'UPDATE_CHECK_FAILED',
          (string) $this->t('Could not retrieve update information.'),
          ['update_check_failed' => TRUE]
        ),
      ], 1, 0, 0);
    }

    $ignore_regular = $this->ignoreRegularUpdates();
    $results = [];
    $warnings = 0;
    $notices = 0;

    foreach ($project_data as $project_name => $project) {
      if (($project['status'] ?? NULL) !== UpdateManagerInterface::NOT_CURRENT) {
        continue;
      }

      $results[] = $this->buildRegularUpdateItem($project_name, $project, $ignore_regular);
      $ignore_regular ? $notices++ : $warnings++;
    }

    if (empty($results)) {
      $results[] = $this->createResultItem(
        'info',
        'ALL_UP_TO_DATE',
        (string) $this->t('All modules and themes are up to date.'),
        []
      );
    }

    return $this->createResult($results, 0, $warnings, $notices);
  }

  /**
   * Builds a result item for a single regular update.
   *
   * @param string $project_name
   *   The project machine name.
   * @param array<string, mixed> $project
   *   The project data from the update module.
   * @param bool $ignore_regular
   *   Whether regular updates are ignored in scoring.
   *
   * @return array<string, mixed>
   *   A result item array.
   */
  private function buildRegularUpdateItem(string $project_name, array $project, bool $ignore_regular): array {
    $severity = $ignore_regular ? 'notice' : 'warning';
    $details = $this->buildUpdateItemDetails($project_name, $project);

    return $this->createResultItem(
      $severity,
      'UPDATE_AVAILABLE',
      $this->t('Update available for @name: @current → @recommended', [
        '@name' => $project_name,
        '@current' => $details['current_version'],
        '@recommended' => $details['recommended_version'],
      ]),
      $details
    );
  }

  /**
   * Builds the details array for an update result item.
   *
   * @param string $project_name
   *   The project machine name.
   * @param array<string, mixed> $project
   *   The project data from the update module.
   *
   * @return array<string, mixed>
   *   The details array with project update information.
   */
  private function buildUpdateItemDetails(string $project_name, array $project): array {
    $recommended = $project['recommended'] ?? 'unknown';

    return [
      'name' => $project_name,
      'label' => $project['title'] ?? $project_name,
      'current_version' => $project['existing_version'] ?? 'unknown',
      'recommended_version' => $recommended,
      'project_type' => $project['project_type'] ?? 'module',
      'link' => $project['link'] ?? NULL,
      'release_link' => $project['releases'][$recommended]['release_link'] ?? NULL,
    ];
  }

  /**
   * Gets project data from the update module.
   *
   * Public so the DruScan client can report the projects that are up to
   * date. The result is kept by this analyzer instance.
   *
   * @return array<string, mixed>|null
   *   The project data array, or NULL if unavailable.
   */
  public function getProjectData(): ?array {
    if ($this->projectData !== NULL) {
      return $this->projectData;
    }

    $available = $this->getAvailableReleases(TRUE);

    if (empty($available)) {
      return NULL;
    }

    $this->projectData = $this->calculateProjectData($available);

    return $this->projectData ?: NULL;
  }

  /**
   * Gets the available release data from the update module.
   *
   * Drupal 11.5 deprecates update_get_available() in favor of
   * UpdateManagerInterface::getAvailable(), which returns the same data.
   *
   * @param bool $refresh
   *   Whether to refresh the data when there is none.
   *
   * @return array<string, mixed>|null
   *   Available releases keyed by project name, or NULL if the procedural
   *   update API is not loaded.
   */
  protected function getAvailableReleases(bool $refresh): ?array {
    return DeprecationHelper::backwardsCompatibleCall(
      \Drupal::VERSION,
      '11.5.0',
      fn(): array => $this->updateManager->getAvailable($refresh),
      function () use ($refresh): ?array {
        $this->moduleHandler->loadInclude('update', 'module');
        return function_exists('update_get_available') ? update_get_available($refresh) : NULL;
      },
    );
  }

  /**
   * Calculates the update status of the installed projects.
   *
   * Drupal 11.5 deprecates update_calculate_project_data() in favor of
   * UpdateManagerInterface::calculateProjectData(), which returns the same
   * data.
   *
   * @param array<string, mixed> $available
   *   Available releases keyed by project name.
   *
   * @return array<string, mixed>
   *   Installed projects with their update status.
   */
  protected function calculateProjectData(array $available): array {
    return DeprecationHelper::backwardsCompatibleCall(
      \Drupal::VERSION,
      '11.5.0',
      fn(): array => $this->updateManager->calculateProjectData($available),
      function () use ($available): array {
        $this->moduleHandler->loadInclude('update', 'inc', 'update.compare');
        return function_exists('update_calculate_project_data') ? update_calculate_project_data($available) : [];
      },
    );
  }

  /**
   * Analyzes module and theme compatibility with the next Drupal major version.
   *
   * @return array<string, mixed>
   *   The analysis results for compatibility, separated by contrib and custom.
   */

  /**
   * Analyzes module and theme compatibility with the next Drupal major version.
   *
   * @return array<string, mixed>
   *   The analysis results for compatibility, separated by contrib and custom.
   */
  protected function analyzeCompatibility(): array {
    $next_version = $this->getCurrentDrupalMajorVersion() + 1;

    $contrib_incompatible = $this->collectIncompatibleContribExtensions($next_version);
    $custom_incompatible = $this->collectIncompatibleCustomExtensions($next_version);

    $results = $this->buildCompatibilityResults(
      $contrib_incompatible,
      $custom_incompatible,
      $next_version
    );

    $notices = count($contrib_incompatible) + count($custom_incompatible);

    return $this->createResult($results, 0, 0, $notices);
  }

  /**
   * Collects incompatible contributed extensions.
   *
   * @param int $next_version
   *   The next Drupal major version.
   *
   * @return list<array<string, mixed>>
   *   Array of incompatible contrib items.
   */
  private function collectIncompatibleContribExtensions(int $next_version): array {
    $contrib_modules = $this->getInstalledExtensions('module', 'contrib');
    $contrib_themes = $this->getInstalledExtensions('theme', 'contrib');

    $incompatible = [];
    $incompatible = array_merge(
      $incompatible,
      $this->filterIncompatibleExtensions($contrib_modules, $next_version, 'module', 'contrib')
    );
    $incompatible = array_merge(
      $incompatible,
      $this->filterIncompatibleExtensions($contrib_themes, $next_version, 'theme', 'contrib')
    );

    return $incompatible;
  }

  /**
   * Collects incompatible custom extensions.
   *
   * @param int $next_version
   *   The next Drupal major version.
   *
   * @return list<array<string, mixed>>
   *   Array of incompatible custom items.
   */
  private function collectIncompatibleCustomExtensions(int $next_version): array {
    $custom_modules = $this->getInstalledExtensions('module', 'custom');
    $custom_themes = $this->getInstalledExtensions('theme', 'custom');

    $incompatible = [];
    $incompatible = array_merge(
      $incompatible,
      $this->filterIncompatibleExtensions($custom_modules, $next_version, 'module', 'custom')
    );
    $incompatible = array_merge(
      $incompatible,
      $this->filterIncompatibleExtensions($custom_themes, $next_version, 'theme', 'custom')
    );

    return $incompatible;
  }

  /**
   * Filters extensions that are incompatible with the given version.
   *
   * @param array<string, array<string, mixed>> $extensions
   *   The extensions to check.
   * @param int $next_version
   *   The version to check compatibility against.
   * @param string $extension_type
   *   Either 'module' or 'theme'.
   * @param string $source
   *   Either 'contrib' or 'custom'.
   *
   * @return list<array<string, mixed>>
   *   Array of incompatible extension items.
   */
  private function filterIncompatibleExtensions(array $extensions, int $next_version, string $extension_type, string $source): array {
    $incompatible = [];

    foreach ($extensions as $name => $info) {
      if (!$this->checkExtensionCompatibility($info, $next_version)) {
        $incompatible[] = $this->createCompatibilityItem($name, $info, $next_version, $extension_type, $source);
      }
    }

    return $incompatible;
  }

  /**
   * Builds compatibility result items from incompatible extensions.
   *
   * @param list<array<string, mixed>> $contrib_incompatible
   *   Incompatible contrib extensions.
   * @param list<array<string, mixed>> $custom_incompatible
   *   Incompatible custom extensions.
   * @param int $next_version
   *   The next Drupal major version.
   *
   * @return list<array<string, mixed>>
   *   Array of result items.
   */
  private function buildCompatibilityResults(array $contrib_incompatible, array $custom_incompatible, int $next_version): array {
    $results = [];

    if (!empty($contrib_incompatible)) {
      $results[] = $this->createIncompatibleResultItem(
        'CONTRIB_INCOMPATIBLE',
        $this->plainText($this->t('@count contributed extension(s) not compatible with Drupal @version', [
          '@count' => count($contrib_incompatible),
          '@version' => $next_version,
        ])),
        $contrib_incompatible,
        $next_version,
        'contrib'
      );
    }

    if (!empty($custom_incompatible)) {
      $results[] = $this->createIncompatibleResultItem(
        'CUSTOM_INCOMPATIBLE',
        $this->plainText($this->t('@count custom extension(s) not compatible with Drupal @version', [
          '@count' => count($custom_incompatible),
          '@version' => $next_version,
        ])),
        $custom_incompatible,
        $next_version,
        'custom'
      );
    }

    if (empty($results)) {
      $results[] = $this->createResultItem(
        'info',
        'ALL_COMPATIBLE',
        $this->t('All installed modules and themes are compatible with Drupal @version.', [
          '@version' => $next_version,
        ]),
        ['next_drupal_version' => $next_version]
      );
    }

    return $results;
  }

  /**
   * Creates a result item for incompatible extensions.
   *
   * @param string $code
   *   The result code.
   * @param string $message
   *   The translated message string.
   * @param list<array<string, mixed>> $items
   *   The incompatible items.
   * @param int $next_version
   *   The next Drupal version.
   * @param string $source
   *   The source type ('contrib' or 'custom').
   *
   * @return array<string, mixed>
   *   The result item.
   */
  private function createIncompatibleResultItem(string $code, string $message, array $items, int $next_version, string $source): array {
    return $this->createResultItem(
      'notice',
      $code,
      $message,
      [
        'items' => $items,
        'next_drupal_version' => $next_version,
        'source' => $source,
      ]
    );
  }

  /**
   * Analyzes the health of the update system.
   *
   * Detects silent failures in Drupal's Update module caused by
   * desynchronization between the key-value store and the queue system.
   * This is a known issue documented in Drupal core issue #2920285.
   *
   * @return array<string, mixed>
   *   The analysis results for update system health.
   *
   * @see https://www.drupal.org/project/drupal/issues/2920285
   */
  protected function analyzeUpdateHealth(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;

    // Get orphaned tasks from key-value store.
    $orphaned_tasks = $this->detectOrphanedTasks();

    // Get projects without release data.
    $projects_without_data = $this->detectProjectsWithoutReleaseData();

    // Check last update check timestamp.
    $last_check = $this->state->get('update.last_check', 0);
    $last_check_age = time() - $last_check;
    $one_week = 7 * 24 * 60 * 60;

    // Report orphaned tasks (these cause silent failures).
    if (!empty($orphaned_tasks)) {
      $results[] = $this->createResultItem(
        'error',
        'ORPHANED_FETCH_TASKS',
        $this->t('@count project(s) have orphaned fetch tasks that prevent update checks from completing.', [
          '@count' => count($orphaned_tasks),
        ]),
        [
          'projects' => $orphaned_tasks,
          'issue_link' => 'https://www.drupal.org/project/drupal/issues/2920285',
          'fix_command' => "\\Drupal::keyValue('update_fetch_task')->deleteAll();",
        ]
      );
      $errors++;
    }

    // Report projects without release data.
    if (!empty($projects_without_data)) {
      $results[] = $this->createResultItem(
        'warning',
        'NO_RELEASE_DATA',
        $this->t('@count project(s) have no release data available.', [
          '@count' => count($projects_without_data),
        ]),
        [
          'projects' => $projects_without_data,
        ]
      );
      $warnings++;
    }

    // Check if update data is stale.
    if ($last_check === 0) {
      $results[] = $this->createResultItem(
        'warning',
        'NEVER_CHECKED',
        (string) $this->t('Update status has never been checked. Run cron or manually check for updates.'),
        []
      );
      $warnings++;
    }
    elseif ($last_check_age > $one_week) {
      $results[] = $this->createResultItem(
        'warning',
        'STALE_DATA',
        $this->t('Update data is @days days old. Consider running cron more frequently.', [
          '@days' => floor($last_check_age / 86400),
        ]),
        [
          'last_check' => $last_check,
          'last_check_formatted' => $this->dateFormatter->format($last_check, 'short'),
        ]
      );
      $warnings++;
    }

    // If no issues found, report healthy status.
    if ($errors === 0 && $warnings === 0) {
      $results[] = $this->createResultItem(
        'info',
        'UPDATE_SYSTEM_HEALTHY',
        (string) $this->t('Update system is functioning correctly.'),
        [
          'last_check' => $last_check,
          'last_check_formatted' => $last_check ? $this->dateFormatter->format($last_check, 'short') : NULL,
        ]
      );
    }

    return $this->createResult($results, $errors, $warnings, 0);
  }

  /**
   * Detects orphaned tasks in the update_fetch_task key-value store.
   *
   * These are tasks that exist in the key-value store but have no
   * corresponding entry in the queue, causing silent failures.
   *
   * @return list<array<string, mixed>>
   *   Array of project names with orphaned tasks.
   */
  protected function detectOrphanedTasks(): array {
    try {
      $fetch_tasks = $this->getFetchTasks();
      if (empty($fetch_tasks)) {
        return [];
      }

      $queue_count = $this->getUpdateQueueCount();
      if ($queue_count !== 0) {
        return [];
      }

      return $this->buildOrphanedTasksList($fetch_tasks);
    }
    catch (\Exception $e) {
      $this->loggerFactory->get('audit_updates')->warning('Failed to check update_fetch_task store: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Gets all entries from the update_fetch_task key-value store.
   *
   * @return array<string, mixed>
   *   All fetch task entries.
   */
  private function getFetchTasks(): array {
    $fetch_task_store = $this->keyValueFactory->get('update_fetch_task');
    return $fetch_task_store->getAll();
  }

  /**
   * Gets the count of items in the update_fetch_tasks queue.
   *
   * @return int
   *   The number of queue items, or 0 if unavailable.
   */
  private function getUpdateQueueCount(): int {
    try {
      if (!$this->database->schema()->tableExists('queue')) {
        return 0;
      }
      $queue_result = $this->database->select('queue', 'q')
        ->condition('name', 'update_fetch_tasks')
        ->countQuery()
        ->execute();
      return $queue_result !== NULL ? (int) $queue_result->fetchField() : 0;
    }
    catch (\Exception $e) {
      return 0;
    }
  }

  /**
   * Builds a list of orphaned tasks from fetch task data.
   *
   * @param array<string, mixed> $fetch_tasks
   *   The fetch tasks keyed by project name.
   *
   * @return list<array<string, mixed>>
   *   Array of orphaned task info arrays.
   */
  private function buildOrphanedTasksList(array $fetch_tasks): array {
    $orphaned = [];
    foreach ($fetch_tasks as $project => $task) {
      $orphaned[] = [
        'name' => $project,
        'stuck_since' => $task['last_fetch'] ?? NULL,
      ];
    }
    return $orphaned;
  }

  /**
   * Detects installed projects that have no release data available.
   *
   * @return list<array<string, mixed>>
   *   Array of project info without release data.
   */
  protected function detectProjectsWithoutReleaseData(): array {
    $available = $this->getAvailableReleases(FALSE);
    if ($available === NULL) {
      return [];
    }
    $contrib_projects = $this->collectContribProjects();

    return $this->findProjectsMissingReleaseData($contrib_projects, $available);
  }

  /**
   * Collects all installed contrib projects with their paths.
   *
   * @return array<string, array<string, mixed>>
   *   Array of contrib projects keyed by name, each with 'info' and 'path'.
   */
  private function collectContribProjects(): array {
    $installed_modules = $this->moduleExtensionList->getAllInstalledInfo();
    $installed_themes = $this->themeExtensionList->getAllInstalledInfo();
    $installed = array_merge($installed_modules, $installed_themes);

    $contrib_projects = [];

    foreach ($installed as $name => $info) {
      if (!empty($info['package']) && $info['package'] === 'Core') {
        continue;
      }

      $path = $this->getExtensionPath($name, $installed_modules, $installed_themes);
      if ($path === NULL || !$this->isContribPath($path)) {
        continue;
      }

      $contrib_projects[$name] = [
        'info' => $info,
        'path' => $path,
      ];
    }

    return $contrib_projects;
  }

  /**
   * Gets the filesystem path for an extension.
   *
   * @param string $name
   *   The extension machine name.
   * @param array<string, array<string, mixed>> $installed_modules
   *   All installed module info.
   * @param array<string, array<string, mixed>> $installed_themes
   *   All installed theme info.
   *
   * @return string|null
   *   The extension path, or NULL if not resolvable.
   */
  private function getExtensionPath(string $name, array $installed_modules, array $installed_themes): ?string {
    try {
      if (isset($installed_modules[$name])) {
        return $this->moduleExtensionList->getPath($name);
      }
      if (isset($installed_themes[$name])) {
        return $this->themeExtensionList->getPath($name);
      }
    }
    catch (\Exception $e) {
      // Extension path not resolvable.
    }
    return NULL;
  }

  /**
   * Checks if a path belongs to a contrib extension.
   *
   * @param string $path
   *   The extension filesystem path.
   *
   * @return bool
   *   TRUE if the path is for a contrib extension.
   */
  private function isContribPath(string $path): bool {
    return !str_starts_with($path, 'core/')
      && !str_contains($path, '/custom/')
      && str_contains($path, '/contrib/');
  }

  /**
   * Finds contrib projects that have no release data available.
   *
   * @param array<string, array<string, mixed>> $contrib_projects
   *   Array of contrib projects with 'info' and 'path' keys.
   * @param array<string, mixed> $available
   *   Available update data from the update module.
   *
   * @return list<array<string, mixed>>
   *   Array of project info without release data.
   */
  private function findProjectsMissingReleaseData(array $contrib_projects, array $available): array {
    $missing = [];

    foreach ($contrib_projects as $name => $project) {
      $info = $project['info'];
      $project_name = $info['project'] ?? $name;

      if (!isset($available[$project_name]) && !isset($available[$name])) {
        $missing[] = [
          'name' => $name,
          'label' => $info['name'] ?? $name,
          'version' => $info['version'] ?? 'unknown',
          'path' => $project['path'],
        ];
      }
    }

    return $missing;
  }

  /**
   * Creates a compatibility item for an incompatible extension.
   *
   * @param string $name
   *   The extension machine name.
   * @param array<string, mixed> $info
   *   The extension info array.
   * @param int $next_version
   *   The next Drupal major version.
   * @param string $extension_type
   *   Either 'module' or 'theme'.
   * @param string $source
   *   Either 'contrib' or 'custom'.
   *
   * @return array<string, mixed>
   *   The compatibility item.
   */
  protected function createCompatibilityItem(string $name, array $info, int $next_version, string $extension_type, string $source): array {
    $core_requirement = $info['core_version_requirement'] ?? $info['core'] ?? NULL;

    $item = [
      'name' => $name,
      'label' => $info['name'] ?? $name,
      'current_version' => $info['version'] ?? 'unknown',
      'core_version_requirement' => $core_requirement ?? (string) $this->t('Not specified'),
      'next_drupal_version' => $next_version,
      'extension_type' => $extension_type,
      'source' => $source,
    ];

    // Only add drupal.org link for contrib.
    if ($source === 'contrib') {
      $item['project_link'] = 'https://www.drupal.org/project/' . $name;
    }

    return $item;
  }

  /**
   * Checks if an extension is compatible with a Drupal version.
   *
   * @param array<string, mixed> $info
   *   The extension info array.
   * @param int $version
   *   The Drupal major version to check.
   *
   * @return bool
   *   TRUE if compatible, FALSE otherwise.
   */
  protected function checkExtensionCompatibility(array $info, int $version): bool {
    $core_requirement = $info['core_version_requirement'] ?? NULL;

    // If no core_version_requirement, check legacy 'core' key.
    if ($core_requirement === NULL && isset($info['core'])) {
      $core_requirement = $info['core'];
    }

    // If no version requirement found, assume not compatible.
    if ($core_requirement === NULL) {
      return FALSE;
    }

    return $this->isCompatibleWithVersion($core_requirement, $version);
  }

  /**
   * Gets the current Drupal major version.
   *
   * @return int
   *   The major version number (e.g., 10, 11).
   */
  protected function getCurrentDrupalMajorVersion(): int {
    return (int) explode('.', \Drupal::VERSION)[0];
  }

  /**
   * Gets installed extensions filtered by type and source.
   *
   * @param string $extension_type
   *   Either 'module' or 'theme'.
   * @param string $source
   *   Either 'contrib' or 'custom'.
   *
   * @return array<string, array<string, mixed>>
   *   Array of extension info arrays keyed by extension name.
   */
  protected function getInstalledExtensions(string $extension_type, string $source): array {
    [$installed, $extension_list] = $this->resolveExtensionList($extension_type);
    $path_pattern = $this->resolvePathPattern($extension_type, $source);

    return $this->filterExtensionsByPath($installed, $extension_list, $path_pattern);
  }

  /**
   * Resolves the extension list and installed info for a given type.
   *
   * @param string $extension_type
   *   Either 'module' or 'theme'.
   *
   * @return array{0: array<string, array<string, mixed>>, 1: \Drupal\Core\Extension\ExtensionList}
   *   A two-element array: [installed_info, extension_list_object].
   */
  private function resolveExtensionList(string $extension_type): array {
    if ($extension_type === 'module') {
      return [
        $this->moduleExtensionList->getAllInstalledInfo(),
        $this->moduleExtensionList,
      ];
    }
    return [
      $this->themeExtensionList->getAllInstalledInfo(),
      $this->themeExtensionList,
    ];
  }

  /**
   * Resolves the directory path pattern for filtering extensions.
   *
   * @param string $extension_type
   *   Either 'module' or 'theme'.
   * @param string $source
   *   Either 'contrib' or 'custom'.
   *
   * @return string
   *   The path pattern to match (e.g., 'modules/contrib/').
   */
  private function resolvePathPattern(string $extension_type, string $source): string {
    $type_dir = $extension_type === 'module' ? 'modules' : 'themes';
    $source_dir = $source === 'contrib' ? 'contrib' : 'custom';
    return $type_dir . '/' . $source_dir . '/';
  }

  /**
   * Filters installed extensions by path pattern.
   *
   * @param array<string, array<string, mixed>> $installed
   *   The installed extension info array.
   * @param \Drupal\Core\Extension\ExtensionList $extension_list
   *   The extension list service.
   * @param string $path_pattern
   *   The path pattern to match.
   *
   * @return array<string, array<string, mixed>>
   *   Filtered extension info arrays keyed by name.
   */
  private function filterExtensionsByPath(array $installed, ExtensionList $extension_list, string $path_pattern): array {
    $extensions = [];
    foreach ($installed as $name => $info) {
      if ($this->isMatchingExtension($info, $extension_list->getPath($name), $path_pattern)) {
        $extensions[$name] = $info;
      }
    }
    return $extensions;
  }

  /**
   * Checks if an extension matches the expected source path.
   *
   * @param array<string, mixed> $info
   *   The extension info array.
   * @param string $path
   *   The extension's filesystem path.
   * @param string $path_pattern
   *   The expected path pattern.
   *
   * @return bool
   *   TRUE if the extension matches the filter criteria.
   */
  private function isMatchingExtension(array $info, string $path, string $path_pattern): bool {
    if (!empty($info['package']) && $info['package'] === 'Core') {
      return FALSE;
    }
    if (str_starts_with($path, 'core/')) {
      return FALSE;
    }
    return str_contains($path, $path_pattern);
  }

  /**
   * Checks if a core_version_requirement is compatible with a version.
   *
   * @param string $requirement
   *   The core_version_requirement string (e.g., "^9 || ^10 || ^11").
   * @param int $version
   *   The version number to check (e.g., 11).
   *
   * @return bool
   *   TRUE if compatible, FALSE otherwise.
   */
  protected function isCompatibleWithVersion(string $requirement, int $version): bool {
    $requirement = strtolower(trim($requirement));
    $parts = preg_split('/\s*\|\|\s*/', $requirement) ?: [];

    foreach ($parts as $part) {
      if ($this->isPartCompatible(trim($part), $version)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Checks if a single version requirement part is compatible.
   *
   * Handles formats: ^10, >=9, ~10.0, 10.x, 8.x-2.x.
   *
   * @param string $part
   *   A single version requirement part.
   * @param int $version
   *   The version number to check.
   *
   * @return bool
   *   TRUE if this part matches the version.
   */
  private function isPartCompatible(string $part, int $version): bool {
    // Handle caret notation (^10, ^11).
    if (preg_match('/^\^(\d+)/', $part, $matches)) {
      return (int) $matches[1] === $version;
    }

    // Handle >= notation (>=10).
    if (preg_match('/^>=\s*(\d+)/', $part, $matches)) {
      return $version >= (int) $matches[1];
    }

    // Handle legacy 8.x-X.x or 9.x format (checked before tilde to avoid
    // false positives from the broader tilde pattern).
    if (preg_match('/^(\d+)\.x/', $part, $matches)) {
      return (int) $matches[1] === $version;
    }

    // Handle exact version or tilde notation (~10).
    if (preg_match('/^~?(\d+)/', $part, $matches)) {
      return (int) $matches[1] === $version;
    }

    return FALSE;
  }

  /**
   * Calculates scores for all factors.
   *
   * @param array<string, mixed> $security_results
   *   The security analysis results.
   * @param array<string, mixed> $regular_results
   *   The regular updates analysis results.
   * @param array<string, mixed> $update_health_results
   *   The update health analysis results.
   *
   * @return array<string, mixed>
   *   The calculated scores array.
   */
  protected function calculateScores(array $security_results, array $regular_results, array $update_health_results): array {
    $factors = [];
    $ignore_regular = $this->ignoreRegularUpdates();
    $update_check_failed = $this->hasUpdateCheckFailed($security_results);

    $factors['security_updates'] = $this->calculateSecurityScore($security_results, $update_check_failed, $ignore_regular);

    if (!$ignore_regular) {
      $factors['pending_updates'] = $this->calculateRegularUpdatesScore($regular_results, $update_check_failed);
    }

    $factors['update_health'] = $this->calculateHealthScore($update_health_results);

    return [
      'factors' => $factors,
    ];
  }

  /**
   * Checks if the update check has failed.
   *
   * @param array<string, mixed> $security_results
   *   The security results data.
   *
   * @return bool
   *   TRUE if the update check failed.
   */
  private function hasUpdateCheckFailed(array $security_results): bool {
    foreach ($security_results['results'] ?? [] as $item) {
      if (!empty($item['details']['update_check_failed'])) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Calculates the security updates score factor.
   *
   * @param array<string, mixed> $security_results
   *   The security results data.
   * @param bool $update_check_failed
   *   Whether the update check failed.
   * @param bool $ignore_regular
   *   Whether regular updates are ignored.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateSecurityScore(array $security_results, bool $update_check_failed, bool $ignore_regular): array {
    if ($update_check_failed) {
      $score = 0;
      $description = (string) $this->t('Cannot verify - update check failed');
    }
    else {
      $security_count = $security_results['summary']['errors'] ?? 0;
      $score = $security_count === 0 ? 100 : max(0, 100 - ($security_count * 25));
      $description = $security_count === 0
        ? (string) $this->t('No security updates pending')
        : $this->plainText($this->t('@count security update(s) pending', ['@count' => $security_count]));
    }

    $weight = $ignore_regular
      ? (self::SCORE_WEIGHTS['security_updates'] + self::SCORE_WEIGHTS['pending_updates'])
      : self::SCORE_WEIGHTS['security_updates'];

    return [
      'score' => $score,
      'weight' => $weight,
      'label' => (string) $this->t('Security Updates'),
      'description' => $description,
    ];
  }

  /**
   * Calculates the regular updates score factor.
   *
   * @param array<string, mixed> $regular_results
   *   The regular update results data.
   * @param bool $update_check_failed
   *   Whether the update check failed.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateRegularUpdatesScore(array $regular_results, bool $update_check_failed): array {
    if ($update_check_failed) {
      $score = 0;
      $description = (string) $this->t('Cannot verify - update check failed');
    }
    else {
      $update_count = $regular_results['summary']['warnings'] ?? 0;
      $score = $update_count === 0 ? 100 : max(50, 100 - ($update_count * 5));
      $description = $update_count === 0
        ? (string) $this->t('All modules and themes up to date')
        : $this->plainText($this->t('@count update(s) available', ['@count' => $update_count]));
    }

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['pending_updates'],
      'label' => (string) $this->t('Regular Updates'),
      'description' => $description,
    ];
  }

  /**
   * Calculates the update health score factor.
   *
   * @param array<string, mixed> $update_health_results
   *   The update health results data.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateHealthScore(array $update_health_results): array {
    $health_errors = $update_health_results['summary']['errors'] ?? 0;
    $health_warnings = $update_health_results['summary']['warnings'] ?? 0;

    if ($health_errors > 0) {
      $score = 0;
      $description = (string) $this->t('Silent failures detected - update checks are not completing');
    }
    elseif ($health_warnings > 0) {
      $score = max(50, 100 - ($health_warnings * 25));
      $description = $this->plainText($this->t('@count issue(s) detected', ['@count' => $health_warnings]));
    }
    else {
      $score = 100;
      $description = (string) $this->t('Update system is healthy');
    }

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['update_health'],
      'label' => (string) $this->t('Update System Health'),
      'description' => $description,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'update_health' => [
        'label' => $this->t('Update System Health'),
        'description' => $this->t('Detects silent failures in the Drupal Update module caused by desynchronization between queue and key-value stores. See <a href="https://www.drupal.org/project/drupal/issues/2920285" target="_blank">issue #2920285</a>.'),
        'file_key' => 'update_health',
        'affects_score' => TRUE,
        'score_factor_key' => 'update_health',
      ],
      'security' => [
        'label' => $this->t('Security Updates'),
        'description' => $this->t('Checks for pending security updates that need immediate attention.'),
        'file_key' => 'security',
        'affects_score' => TRUE,
        'score_factor_key' => 'security_updates',
      ],
      'regular' => [
        'label' => $this->t('Regular Updates'),
        'description' => $this->t('Checks for available regular (non-security) updates to modules and themes.'),
        'file_key' => 'regular',
        'affects_score' => TRUE,
        'score_factor_key' => 'pending_updates',
      ],
      'compatibility' => [
        'label' => $this->t('Next Version Compatibility'),
        'description' => $this->t('Lists contributed modules that are not yet compatible with the next major Drupal version.'),
        'file_key' => 'compatibility',
        'affects_score' => FALSE,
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
      'update_health' => $this->buildUpdateHealthContent($files),
      'security' => $this->buildSecurityContent($files),
      'regular' => $this->buildRegularContent($files),
      'compatibility' => $this->buildCompatibilityContent($files),
      default => [],
    };
  }

  /**
   * Builds the update health content.
   *
   * Displays information about silent failures in the Update module.
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildUpdateHealthContent(array $files): array {
    $update_health = $files['update_health'] ?? [];
    $results = $update_health['results'] ?? [];

    $content = [];

    foreach ($results as $item) {
      $code = $item['code'] ?? '';
      $details = $item['details'] ?? [];
      $this->buildHealthResultContent($content, $code, $details);
    }

    if (empty($content)) {
      return $this->ui->message(
        (string) $this->t('Unable to determine update system health.'),
        'info'
      );
    }

    return $content;
  }

  /**
   * Builds content for a single health result item.
   *
   * @param array<string, mixed> &$content
   *   The content array to add elements to (passed by reference).
   * @param string $code
   *   The result code.
   * @param array<string, mixed> $details
   *   The result details.
   */
  private function buildHealthResultContent(array &$content, string $code, array $details): void {
    match ($code) {
      'ORPHANED_FETCH_TASKS' => $this->buildOrphanedTasksContent($content, $details),
      'NO_RELEASE_DATA' => $this->buildNoReleaseDataContent($content, $details),
      'NEVER_CHECKED' => $content['never_checked'] = $this->ui->message(
        (string) $this->t('Update status has never been checked. Run cron or manually check for updates from the admin reports page.'),
        'warning'
      ),
      'STALE_DATA' => $content['stale_data'] = $this->ui->message(
        (string) $this->t('Update data is @days days old (last checked: @date). Consider running cron more frequently to ensure security updates are detected promptly.', [
          '@days' => floor((time() - ($details['last_check'] ?? 0)) / 86400),
          '@date' => $details['last_check_formatted'] ?? (string) $this->t('Unknown'),
        ]),
        'warning'
      ),
      'UPDATE_SYSTEM_HEALTHY' => $this->buildHealthyContent($content, $details),
      default => NULL,
    };
  }

  /**
   * Builds content for orphaned fetch tasks.
   *
   * @param array<string, mixed> &$content
   *   The content array to add elements to.
   * @param array<string, mixed> $details
   *   The result details.
   */
  private function buildOrphanedTasksContent(array &$content, array $details): void {
    $content['orphaned_error'] = $this->ui->message(
      (string) $this->t('Silent failures detected: @count project(s) have orphaned fetch tasks that prevent update checks from completing. This is a known Drupal core bug.', [
        '@count' => count($details['projects'] ?? []),
      ]),
      'error'
    );

    if (!empty($details['projects'])) {
      $headers = [
        $this->ui->header((string) $this->t('Project')),
      ];

      $rows = [];
      foreach ($details['projects'] as $project) {
        $rows[] = $this->ui->row([
          $this->ui->cell(Html::escape((string) ($project['name'] ?? $this->t('Unknown')))),
        ], 'error');
      }

      $content['orphaned_table'] = $this->ui->table($headers, $rows, [
        'empty' => (string) $this->t('No orphaned tasks found.'),
      ]);
    }

    $content['orphaned_fix'] = [
      '#type' => 'details',
      '#title' => $this->t('How to fix this issue'),
      '#open' => TRUE,
      'description' => [
        '#markup' => '<p>' . $this->t('Run this command via Drush to clear the orphaned tasks:') . '</p>' .
        '<pre><code>drush php:eval "\\Drupal::keyValue(\'update_fetch_task\')->deleteAll();"</code></pre>' .
        '<p>' . $this->t('After running this command, clear the cache and run cron to re-fetch update information.') . '</p>' .
        '<p>' . $this->t('For more information, see <a href="@link" target="_blank">Drupal issue #2920285</a>.', [
          '@link' => $details['issue_link'] ?? 'https://www.drupal.org/project/drupal/issues/2920285',
        ]) . '</p>',
      ],
    ];
  }

  /**
   * Builds content for projects without release data.
   *
   * @param array<string, mixed> &$content
   *   The content array to add elements to.
   * @param array<string, mixed> $details
   *   The result details.
   */
  private function buildNoReleaseDataContent(array &$content, array $details): void {
    $content['no_data_warning'] = $this->ui->message(
      (string) $this->t('@count project(s) have no release data available. These projects may not be reporting security updates correctly.', [
        '@count' => count($details['projects'] ?? []),
      ]),
      'warning'
    );

    if (!empty($details['projects'])) {
      $headers = [
        $this->ui->header((string) $this->t('Project')),
        $this->ui->header((string) $this->t('Version'), 'left', '120px'),
        $this->ui->header((string) $this->t('Path'), 'left', '250px'),
      ];

      $rows = [];
      foreach ($details['projects'] as $project) {
        $rows[] = $this->ui->row([
          $this->ui->cell($this->ui->itemName(
            $project['label'] ?? $project['name'],
            $project['name']
          )),
          $this->ui->cell(Html::escape((string) ($project['version'] ?? 'unknown')), ['nowrap' => TRUE]),
          $this->ui->cell(Html::escape((string) ($project['path'] ?? '')), ['nowrap' => TRUE]),
        ], 'warning');
      }

      $content['no_data_table'] = $this->ui->table($headers, $rows, [
        'empty' => (string) $this->t('No projects without data found.'),
      ]);
    }

    $content['no_data_help'] = [
      '#markup' => '<p class="audit-help">' . $this->t('This can happen when: (1) the project is installed via Composer without proper metadata, (2) the project is a dev version, or (3) network issues prevented fetching release data. Try running cron or clearing the update cache.') . '</p>',
    ];
  }

  /**
   * Builds content for healthy update system status.
   *
   * @param array<string, mixed> &$content
   *   The content array to add elements to.
   * @param array<string, mixed> $details
   *   The result details.
   */
  private function buildHealthyContent(array &$content, array $details): void {
    $last_check_info = '';
    if (!empty($details['last_check_formatted'])) {
      $last_check_info = ' ' . (string) $this->t('Last checked: @date.', [
        '@date' => $details['last_check_formatted'],
      ]);
    }
    $content['healthy'] = $this->ui->message(
      (string) $this->t('Update system is functioning correctly. No silent failures detected.') . $last_check_info,
      'success'
    );
  }

  /**
   * Builds the security updates content.
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildSecurityContent(array $files): array {
    $security = $files['security'] ?? [];
    $results = $security['results'] ?? [];

    $security_items = [];
    $has_error = FALSE;

    foreach ($results as $item) {
      if (!empty($item['details']['update_check_failed'])) {
        $has_error = TRUE;
      }
      elseif (($item['code'] ?? '') === 'SECURITY_UPDATE') {
        $security_items[] = $item;
      }
    }

    if ($has_error) {
      return $this->ui->message(
        (string) $this->t('Could not retrieve update information. Ensure cron is running and check your internet connectivity.'),
        'error'
      );
    }

    if (count($security_items) === 0) {
      return $this->ui->message(
        (string) $this->t('No security updates pending.'),
        'success'
      );
    }

    return $this->buildUpdatesTable($security_items, TRUE);
  }

  /**
   * Builds the regular updates content.
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildRegularContent(array $files): array {
    $regular = $files['regular'] ?? [];
    $results = $regular['results'] ?? [];
    $ignore_regular = $this->ignoreRegularUpdates();

    $update_items = [];
    foreach ($results as $item) {
      if (($item['code'] ?? '') === 'UPDATE_AVAILABLE') {
        $update_items[] = $item;
      }
    }

    $count = count($update_items);

    if ($count === 0) {
      return $this->ui->message(
        (string) $this->t('All modules and themes are up to date.'),
        'success'
      );
    }

    $content = [];

    if ($ignore_regular) {
      $content['info'] = $this->ui->message(
        (string) $this->t('Regular updates are configured to not affect the score. Only security updates are considered.'),
        'warning'
      );
    }

    $content['table'] = $this->buildUpdatesTable($update_items, FALSE, $ignore_regular);

    return $content;
  }

  /**
   * Builds the compatibility content with separate tables for contrib/custom.
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildCompatibilityContent(array $files): array {
    $compatibility = $files['compatibility'] ?? [];
    $results = $compatibility['results'] ?? [];

    $parsed = $this->parseCompatibilityResults($results);

    if (empty($parsed['contrib']) && empty($parsed['custom'])) {
      return $this->buildAllCompatibleMessage($parsed['next_version']);
    }

    $content = [];
    $this->buildContribCompatibilitySection($content, $parsed['contrib'], $parsed['next_version']);
    $this->buildCustomCompatibilitySection($content, $parsed['custom'], $parsed['next_version']);

    return $content;
  }

  /**
   * Parses compatibility results into structured data.
   *
   * @param list<array<string, mixed>> $results
   *   The raw compatibility results.
   *
   * @return array<string, mixed>
   *   Parsed data with 'contrib', 'custom', and 'next_version' keys.
   */
  private function parseCompatibilityResults(array $results): array {
    $parsed = [
      'contrib' => [],
      'custom' => [],
      'next_version' => NULL,
    ];

    $code_map = [
      'CONTRIB_INCOMPATIBLE' => 'contrib',
      'CUSTOM_INCOMPATIBLE' => 'custom',
    ];

    foreach ($results as $item) {
      $code = $item['code'] ?? '';
      $details = $item['details'] ?? [];

      if (isset($code_map[$code])) {
        $parsed[$code_map[$code]] = $details['items'] ?? [];
        $parsed['next_version'] = $details['next_drupal_version'] ?? $parsed['next_version'];
      }
      elseif ($code === 'ALL_COMPATIBLE') {
        $parsed['next_version'] = $details['next_drupal_version'] ?? $parsed['next_version'];
      }
    }

    return $parsed;
  }

  /**
   * Builds the "all compatible" success message.
   *
   * @param int|null $next_version
   *   The next Drupal major version, or NULL.
   *
   * @return array<string, mixed>
   *   Render array for the success message.
   */
  private function buildAllCompatibleMessage(?int $next_version): array {
    $message = $next_version
      ? (string) $this->t('All installed modules and themes are compatible with Drupal @version.', ['@version' => $next_version])
      : (string) $this->t('All installed modules and themes are compatible with the next Drupal version.');
    return $this->ui->message($message, 'success');
  }

  /**
   * Builds the contrib compatibility section.
   *
   * @param array<string, mixed> &$content
   *   The content array to add elements to.
   * @param list<array<string, mixed>> $contrib_items
   *   The incompatible contrib items.
   * @param int|null $next_version
   *   The next Drupal major version.
   */
  private function buildContribCompatibilitySection(array &$content, array $contrib_items, ?int $next_version): void {
    if (empty($contrib_items)) {
      return;
    }

    $content['contrib_title'] = [
      '#markup' => '<h4>' . $this->t('Contributed Modules and Themes') . '</h4>',
    ];
    $content['contrib_info'] = $this->ui->message(
      (string) $this->t('The following @count contributed extension(s) are not yet compatible with Drupal @version. Check drupal.org for updates or compatibility patches.', [
        '@count' => count($contrib_items),
        '@version' => (string) $next_version,
      ]),
      'info'
    );
    $content['contrib_table'] = $this->buildCompatibilityTable($contrib_items, (int) $next_version, TRUE);
  }

  /**
   * Builds the custom compatibility section.
   *
   * @param array<string, mixed> &$content
   *   The content array to add elements to.
   * @param list<array<string, mixed>> $custom_items
   *   The incompatible custom items.
   * @param int|null $next_version
   *   The next Drupal major version.
   */
  private function buildCustomCompatibilitySection(array &$content, array $custom_items, ?int $next_version): void {
    if (empty($custom_items)) {
      return;
    }

    $content['custom_title'] = [
      '#markup' => '<h4>' . $this->t('Custom Modules and Themes') . '</h4>',
    ];
    $content['custom_info'] = $this->ui->message(
      (string) $this->t('The following @count custom extension(s) need to be updated for Drupal @version compatibility.', [
        '@count' => count($custom_items),
        '@version' => (string) $next_version,
      ]),
      'info'
    );
    $content['custom_table'] = $this->buildCompatibilityTable($custom_items, (int) $next_version, FALSE);
  }

  /**
   * Builds the compatibility table.
   *
   * @param list<array<string, mixed>> $items
   *   Array of incompatible extension items.
   * @param int $next_version
   *   The next Drupal major version.
   * @param bool $show_link
   *   Whether to show drupal.org links (for contrib).
   *
   * @return array<string, mixed>
   *   Render array for the table.
   */

  /**
   * Builds the compatibility table.
   *
   * @param list<array<string, mixed>> $items
   *   Array of incompatible extension items.
   * @param int $next_version
   *   The next Drupal major version.
   * @param bool $show_link
   *   Whether to show drupal.org links (for contrib).
   *
   * @return array<string, mixed>
   *   Render array for the table.
   */
  protected function buildCompatibilityTable(array $items, int $next_version, bool $show_link = TRUE): array {
    $headers = $this->buildCompatibilityTableHeaders();
    $rows = $this->buildCompatibilityTableRows($items, $show_link);

    return $this->ui->table($headers, $rows, [
      'empty' => (string) $this->t('No incompatible extensions found.'),
    ]);
  }

  /**
   * Builds the headers for the compatibility table.
   *
   * @return list<array<string, mixed>>
   *   Array of header cells.
   */
  private function buildCompatibilityTableHeaders(): array {
    return [
      $this->ui->header((string) $this->t('Extension')),
      $this->ui->header((string) $this->t('Type'), 'left', '80px'),
      $this->ui->header((string) $this->t('Version'), 'left', '120px'),
      $this->ui->header((string) $this->t('Core Requirement'), 'left', '200px'),
    ];
  }

  /**
   * Builds table rows for compatibility items.
   *
   * @param list<array<string, mixed>> $items
   *   Array of incompatible extension items.
   * @param bool $show_link
   *   Whether to show drupal.org links.
   *
   * @return list<array<string, mixed>>
   *   Array of table rows.
   */
  private function buildCompatibilityTableRows(array $items, bool $show_link): array {
    $rows = [];

    foreach ($items as $item) {
      $rows[] = $this->buildCompatibilityTableRow($item, $show_link);
    }

    return $rows;
  }

  /**
   * Builds a single compatibility table row.
   *
   * @param array<string, mixed> $item
   *   The incompatible extension item.
   * @param bool $show_link
   *   Whether to show drupal.org links.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildCompatibilityTableRow(array $item, bool $show_link): array {
    $name_cell = $this->buildCompatibilityNameCell($item, $show_link);
    $type_badge = $this->buildCompatibilityTypeBadge($item);
    $current_version = (string) ($item['current_version'] ?? $this->t('Unknown'));
    $core_requirement = (string) ($item['core_version_requirement'] ?? $this->t('Not specified'));

    return $this->ui->row([
      $this->ui->cell($name_cell),
      $this->ui->cell($type_badge),
      $this->ui->cell(Html::escape($current_version), ['nowrap' => TRUE]),
      $this->ui->cell(Html::escape($core_requirement), ['nowrap' => TRUE]),
    ]);
  }

  /**
   * Builds the name cell for a compatibility item.
   *
   * @param array<string, mixed> $item
   *   The incompatible extension item.
   * @param bool $show_link
   *   Whether to show drupal.org links.
   *
   * @return string
   *   The name cell HTML.
   */
  private function buildCompatibilityNameCell(array $item, bool $show_link): string {
    $name = (string) ($item['label'] ?? $item['name'] ?? $this->t('Unknown'));
    $machine_name = (string) ($item['name'] ?? '');
    $item_name = $this->ui->itemName($name, $machine_name);
    $project_link = $item['project_link'] ?? NULL;

    if ($show_link && $project_link) {
      return '<a href="' . Html::escape(UrlHelper::stripDangerousProtocols((string) $project_link)) . '" target="_blank">' . $item_name . '</a>';
    }

    return $item_name;
  }

  /**
   * Builds the type badge for a compatibility item.
   *
   * @param array<string, mixed> $item
   *   The incompatible extension item.
   *
   * @return string
   *   The badge HTML string.
   */
  private function buildCompatibilityTypeBadge(array $item): string {
    $extension_type = $item['extension_type'] ?? 'module';
    $type_label = $extension_type === 'theme'
      ? (string) $this->t('Theme')
      : (string) $this->t('Module');

    return $this->ui->badge($type_label, 'neutral');
  }

  /**
   * Builds an updates table.
   *
   * @param list<array<string, mixed>> $items
   *   The update items to display.
   * @param bool $is_security
   *   Whether these are security updates.
   * @param bool $is_notice
   *   Whether these are notice-level updates.
   *
   * @return array<string, mixed>
   *   The render array for the table.
   */
  protected function buildUpdatesTable(array $items, bool $is_security, bool $is_notice = FALSE): array {
    $headers = [
      $this->ui->header((string) $this->t('Project')),
      $this->ui->header((string) $this->t('Type'), 'left', '100px'),
      $this->ui->header((string) $this->t('Current'), 'left', '120px'),
      $this->ui->header((string) $this->t('Recommended'), 'left', '150px'),
    ];

    $row_severity = $this->determineUpdateRowSeverity($is_security, $is_notice);
    $rows = [];

    foreach ($items as $item) {
      $rows[] = $this->buildUpdateTableRow($item, $row_severity);
    }

    return $this->ui->table($headers, $rows, [
      'empty' => (string) $this->t('No updates found.'),
    ]);
  }

  /**
   * Determines the row severity for update table rows.
   *
   * @param bool $is_security
   *   Whether these are security updates.
   * @param bool $is_notice
   *   Whether these are notice-level updates.
   *
   * @return string
   *   The severity string: 'error', 'notice', or 'warning'.
   */
  private function determineUpdateRowSeverity(bool $is_security, bool $is_notice): string {
    if ($is_security) {
      return 'error';
    }
    return $is_notice ? 'notice' : 'warning';
  }

  /**
   * Builds a single row for the updates table.
   *
   * @param array<string, mixed> $item
   *   The update item data.
   * @param string $row_severity
   *   The severity level for the row.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildUpdateTableRow(array $item, string $row_severity): array {
    $details = $item['details'] ?? [];

    $name_cell = $this->buildUpdateNameCell($details);
    $type_label = ($details['project_type'] ?? 'module') === 'theme'
      ? (string) $this->t('Theme')
      : (string) $this->t('Module');

    $current = $details['current_version'] ?? (string) $this->t('Unknown');
    $recommended = $this->buildRecommendedVersionCell($details);

    return $this->ui->row([
      $this->ui->cell($name_cell),
      $this->ui->cell($this->ui->badge($type_label, 'neutral')),
      $this->ui->cell(Html::escape((string) $current), ['nowrap' => TRUE]),
      $this->ui->cell($recommended, ['nowrap' => TRUE]),
    ], $row_severity);
  }

  /**
   * Builds the project name cell with optional link.
   *
   * @param array<string, mixed> $details
   *   The update item details.
   *
   * @return string
   *   The name cell HTML string.
   */
  private function buildUpdateNameCell(array $details): string {
    $name = (string) ($details['label'] ?? $details['name'] ?? $this->t('Unknown'));
    $machine_name = (string) ($details['name'] ?? '');
    $item_name = $this->ui->itemName($name, $machine_name);

    if (!empty($details['link'])) {
      return '<a href="' . Html::escape(UrlHelper::stripDangerousProtocols((string) $details['link'])) . '" target="_blank">' . $item_name . '</a>';
    }

    return $item_name;
  }

  /**
   * Builds the recommended version cell with optional link.
   *
   * @param array<string, mixed> $details
   *   The update item details.
   *
   * @return string
   *   The recommended version HTML string.
   */
  private function buildRecommendedVersionCell(array $details): string {
    $recommended = Html::escape((string) ($details['recommended_version'] ?? $this->t('Unknown')));

    if (!empty($details['release_link'])) {
      return '<a href="' . Html::escape(UrlHelper::stripDangerousProtocols((string) $details['release_link'])) . '" target="_blank">' . $recommended . '</a>';
    }

    return $recommended;
  }

  /**
   * {@inheritdoc}
   */
  public function checkRequirements(): array {
    $warnings = [];

    // Check if update module is enabled
    // (should always be true due to dependency).
    if (!$this->moduleHandler->moduleExists('update')) {
      $warnings[] = (string) $this->t('The Update module is required but not enabled.');
    }

    return $warnings;
  }

}
