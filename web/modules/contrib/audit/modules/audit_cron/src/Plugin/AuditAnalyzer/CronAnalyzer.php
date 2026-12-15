<?php

declare(strict_types=1);

namespace Drupal\audit_cron\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes cron tasks, queue workers, and cron execution status.
 */
#[AuditAnalyzer(
  id: 'cron',
  label: new TranslatableMarkup('Cron Analyzer'),
  description: new TranslatableMarkup('Analyzes hook_cron implementations, queue workers, and cron execution status.'),
  menu_title: new TranslatableMarkup('Cron'),
  output_directory: 'cron',
  weight: 2,
)]
class CronAnalyzer extends AuditAnalyzerBase {

  /**
   * Score weights for different factors.
   */
  protected const SCORE_WEIGHTS = [
    'cron_execution' => 50,
    'queue_health' => 50,
  ];

  /**
   * Default warning threshold for queue items.
   */
  protected const DEFAULT_QUEUE_WARNING_THRESHOLD = 100;

  /**
   * Default warning threshold for cron last run (in hours).
   */
  protected const DEFAULT_CRON_STALE_HOURS = 24;

  /**
   * The state service.
   */
  protected StateInterface $state;

  /**
   * The queue worker manager.
   */
  protected QueueWorkerManagerInterface $queueWorkerManager;

  /**
   * The queue factory.
   */
  protected QueueFactory $queueFactory;

  /**
   * The time service.
   */
  protected TimeInterface $time;

  /**
   * The date formatter.
   */
  protected DateFormatterInterface $dateFormatter;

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
    $instance->state = $container->get('state');
    $instance->queueWorkerManager = $container->get('plugin.manager.queue_worker');
    $instance->queueFactory = $container->get('queue');
    $instance->configFactory = $container->get('config.factory');
    $instance->time = $container->get('datetime.time');
    $instance->dateFormatter = $container->get('date.formatter');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'cron_stale_hours' => [
        '#type' => 'number',
        '#title' => $this->t('Maximum hours without cron execution'),
        '#description' => $this->t('If cron has not run in this many hours, an error will be shown. Set to 0 to disable this check.'),
        '#default_value' => $config['cron_stale_hours'] ?? self::DEFAULT_CRON_STALE_HOURS,
        '#min' => 0,
        '#max' => 168,
      ],
      'queue_warning_threshold' => [
        '#type' => 'number',
        '#title' => $this->t('Queue items warning threshold'),
        '#description' => $this->t('If a queue has more than this many pending items, a warning will be shown. Set to 0 to disable this check.'),
        '#default_value' => $config['queue_warning_threshold'] ?? self::DEFAULT_QUEUE_WARNING_THRESHOLD,
        '#min' => 0,
        '#max' => 10000,
      ],
    ];
  }

  /**
   * Gets analyzer configuration.
   *
   * @return array<string, int>
   *   The configuration values.
   */
  protected function getAnalyzerConfig(): array {
    $config = $this->configFactory->get('audit_cron.settings');

    return [
      'cron_stale_hours' => (int) ($config->get('cron_stale_hours') ?? self::DEFAULT_CRON_STALE_HOURS),
      'queue_warning_threshold' => (int) ($config->get('queue_warning_threshold') ?? self::DEFAULT_QUEUE_WARNING_THRESHOLD),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $config = $this->getAnalyzerConfig();

    $hook_cron_results = $this->analyzeHookCron();
    $queue_workers_results = $this->analyzeQueueWorkers($config);
    $cron_status_results = $this->analyzeCronStatus($config);

    $scores = $this->calculateScores(
      $queue_workers_results,
      $cron_status_results,
      $config
    );

    return [
      '_files' => [
        'hook_cron' => $hook_cron_results,
        'queue_workers' => $queue_workers_results,
        'status' => $cron_status_results,
      ],
      'score' => $scores,
      'config' => $config,
    ];
  }

  /**
   * Analyzes hook_cron implementations.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeHookCron(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $implementations = [];
    $this->moduleHandler->invokeAllWith('cron', function (callable $hook, string $module) use (&$implementations) {
      $implementations[$module] = [
        'module' => $module,
        'hook' => $module . '_cron',
      ];
    });

    $stats = [
      'total' => 0,
      'core' => 0,
      'contrib' => 0,
      'custom' => 0,
    ];

    foreach ($implementations as $module => $info) {
      $module_info = $this->moduleHandler->getModule($module);
      // @phpstan-ignore identical.alwaysFalse
      if ($module_info === NULL) {
        continue;
      }
      $module_path = $module_info->getPath();
      $module_type = $this->categorizeModule($module);

      $stats['total']++;
      $stats[$module_type]++;

      $results[] = $this->createResultItem(
        'info',
        'HOOK_CRON',
        $this->t('Module @module implements hook_cron', ['@module' => $module]),
        [
          'module' => $module,
          'hook' => $info['hook'],
          'path' => $module_path,
          'type' => $module_type,
        ]
      );
    }

    if (empty($implementations)) {
      $results[] = $this->createResultItem(
        'info',
        'NO_HOOK_CRON',
        (string) $this->t('No modules implement hook_cron'),
        []
      );
    }

    $result = $this->createResult($results, $errors, $warnings, $notices);
    $result['stats'] = $stats;

    return $result;
  }

  /**
   * Analyzes queue workers.
   *
   * @param array<string, int> $config
   *   The analyzer configuration.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeQueueWorkers(array $config): array {
    $results = [];
    $warnings = 0;

    $queue_threshold = $config['queue_warning_threshold'];
    $definitions = $this->queueWorkerManager->getDefinitions();

    foreach ($definitions as $id => $definition) {
      $analyzed = $this->analyzeSingleQueueWorker(
        (string) $id,
        $definition,
        $queue_threshold
      );
      if ($analyzed['severity'] === 'warning') {
        $warnings++;
      }
      $results[] = $analyzed['item'];
    }

    if (empty($definitions)) {
      $results[] = $this->createResultItem(
        'info',
        'NO_QUEUE_WORKERS',
        (string) $this->t('No queue workers found'),
        []
      );
    }

    $result = $this->createResult(
      $results,
      0,
      $warnings,
      0
    );
    $result['stats'] = $this->buildQueueStats(
      $definitions,
      $warnings,
      $queue_threshold
    );

    return $result;
  }

  /**
   * Analyzes a single queue worker definition.
   *
   * @param string $id
   *   The queue worker plugin ID.
   * @param array<string, mixed> $definition
   *   The queue worker plugin definition.
   * @param int $queue_threshold
   *   The configured warning threshold for pending items.
   *
   * @return array{severity: string, item: array<string, mixed>}
   *   Array with 'severity' and 'item' keys.
   */
  private function analyzeSingleQueueWorker(
    string $id,
    array $definition,
    int $queue_threshold,
  ): array {
    $queue = $this->queueFactory->get($id);
    $items_count = $queue->numberOfItems();

    $cron_config = $definition['cron'] ?? [];
    $time_limit = $cron_config['time'] ?? 0;

    $has_warning = $queue_threshold > 0
      && $items_count > $queue_threshold;
    $severity = $has_warning ? 'warning' : 'info';
    $code = $has_warning ? 'QUEUE_BACKLOG' : 'QUEUE_WORKER';

    $message = $this->buildQueueMessage(
      $id,
      $items_count,
      $queue_threshold,
      $has_warning
    );

    $item = $this->createResultItem(
      $severity,
      $code,
      $message,
      [
        'id' => $id,
        'label' => (string) ($definition['title'] ?? $id),
        'provider' => $definition['provider'] ?? 'unknown',
        'items_count' => $items_count,
        'time_limit' => $time_limit,
        'has_cron_config' => !empty($cron_config),
        'module_type' => $this->categorizeModule(
          $definition['provider'] ?? ''
        ),
      ]
    );

    return ['severity' => $severity, 'item' => $item];
  }

  /**
   * Builds the message string for a queue worker result.
   *
   * @param string $id
   *   The queue worker plugin ID.
   * @param int $items_count
   *   The number of pending items in the queue.
   * @param int $queue_threshold
   *   The configured warning threshold.
   * @param bool $has_warning
   *   Whether the queue exceeds the threshold.
   *
   * @return string
   *   The translated message string.
   */
  private function buildQueueMessage(
    string $id,
    int $items_count,
    int $queue_threshold,
    bool $has_warning,
  ): string {
    if ($has_warning) {
      return $this->plainText($this->t(
        'Queue @id has @count pending items (threshold: @threshold)',
        [
          '@id' => $id,
          '@count' => $items_count,
          '@threshold' => $queue_threshold,
        ]
      ));
    }
    return $this->plainText($this->t(
      'Queue worker @id',
      ['@id' => $id]
    ));
  }

  /**
   * Builds the statistics array for queue workers.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   The queue worker plugin definitions.
   * @param int $warnings
   *   The number of queues with backlog warnings.
   * @param int $queue_threshold
   *   The configured warning threshold.
   *
   * @return array<string, int>
   *   The queue statistics array.
   */
  private function buildQueueStats(
    array $definitions,
    int $warnings,
    int $queue_threshold,
  ): array {
    return [
      'total' => count($definitions),
      'with_backlog' => $warnings,
      'total_items' => array_sum(array_map(
        fn($d) => $this->queueFactory->get($d)->numberOfItems(),
        array_keys($definitions)
      )),
      'threshold' => $queue_threshold,
    ];
  }

  /**
   * Analyzes cron execution status.
   *
   * @param array<string, int> $config
   *   The analyzer configuration.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeCronStatus(array $config): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $stale_hours = $config['cron_stale_hours'];

    $cron_last = $this->state->get('system.cron_last', 0);
    $cron_key = $this->state->get('system.cron_key', '');

    $now = $this->time->getRequestTime();
    $hours_since_cron = $cron_last > 0 ? round(($now - $cron_last) / 3600, 1) : NULL;

    $is_stale = $stale_hours > 0 && $hours_since_cron !== NULL && $hours_since_cron > $stale_hours;

    if ($cron_last === 0) {
      $errors++;
      $results[] = $this->createResultItem(
        'error',
        'CRON_NEVER_RUN',
        (string) $this->t('Cron has never been executed'),
        [
          'last_run' => NULL,
          'hours_ago' => NULL,
        ]
      );
    }
    elseif ($is_stale) {
      $errors++;
      $results[] = $this->createResultItem(
        'error',
        'CRON_STALE',
        $this->t('Cron has not run in @hours hours (threshold: @threshold hours)', [
          '@hours' => $hours_since_cron,
          '@threshold' => $stale_hours,
        ]),
        [
          'last_run' => $cron_last,
          'last_run_formatted' => $this->dateFormatter->format($cron_last, 'custom', 'Y-m-d H:i:s'),
          'hours_ago' => $hours_since_cron,
          'threshold_hours' => $stale_hours,
        ]
      );
    }
    else {
      $results[] = $this->createResultItem(
        'info',
        'CRON_STATUS',
        $this->t('Cron last ran @hours hours ago', ['@hours' => (string) $hours_since_cron]),
        [
          'last_run' => $cron_last,
          'last_run_formatted' => $this->dateFormatter->format($cron_last, 'custom', 'Y-m-d H:i:s'),
          'hours_ago' => $hours_since_cron,
        ]
      );
    }

    $has_cron_key = !empty($cron_key);
    $results[] = $this->createResultItem(
      'info',
      'CRON_KEY',
      $has_cron_key
        ? (string) $this->t('Cron key is configured')
        : (string) $this->t('Cron key is not configured'),
      [
        'has_cron_key' => $has_cron_key,
      ]
    );

    $result = $this->createResult($results, $errors, $warnings, $notices);
    $result['stats'] = [
      'last_run' => $cron_last,
      'last_run_formatted' => $cron_last > 0 ? $this->dateFormatter->format($cron_last, 'custom', 'Y-m-d H:i:s') : NULL,
      'hours_since' => $hours_since_cron,
      'is_stale' => $is_stale,
      'never_run' => $cron_last === 0,
      'has_cron_key' => $has_cron_key,
      'threshold_hours' => $stale_hours,
    ];

    return $result;
  }

  /**
   * Calculates scores for all factors.
   *
   * @param array<string, mixed> $queue_workers_results
   *   The queue workers analysis results.
   * @param array<string, mixed> $cron_status_results
   *   The cron status analysis results.
   * @param array<string, int> $config
   *   The analyzer configuration.
   *
   * @return array<string, mixed>
   *   The scores.
   */
  protected function calculateScores(array $queue_workers_results, array $cron_status_results, array $config): array {
    return [
      'factors' => [
        'cron_execution' => $this->calculateCronExecutionFactor($cron_status_results, $config),
        'queue_health' => $this->calculateQueueHealthFactor($queue_workers_results),
      ],
    ];
  }

  /**
   * Calculates the cron execution score factor.
   *
   * @param array<string, mixed> $cron_status_results
   *   Cron status check results.
   * @param array<string, int> $config
   *   The analyzer configuration.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateCronExecutionFactor(array $cron_status_results, array $config): array {
    $status_stats = $cron_status_results['stats'] ?? [];
    [$score, $description] = $this->getCronExecutionScoreAndDescription($status_stats, $config);

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['cron_execution'],
      'label' => (string) $this->t('Cron Execution'),
      'description' => $description,
    ];
  }

  /**
   * Gets the score and description for cron execution status.
   *
   * @param array<string, mixed> $status_stats
   *   The cron status statistics.
   * @param array<string, int> $config
   *   The analyzer configuration.
   *
   * @return array{int, string}
   *   A two-element array: [score, description].
   */
  private function getCronExecutionScoreAndDescription(array $status_stats, array $config): array {
    if (!empty($status_stats['never_run'])) {
      return [0, (string) $this->t('Cron has never been executed - critical issue')];
    }

    if (!empty($status_stats['is_stale'])) {
      return [
        30,
        $this->plainText($this->t('Cron has not run in over @hours hours - requires immediate attention', [
          '@hours' => $config['cron_stale_hours'],
        ])),
      ];
    }

    return [100, (string) $this->t('Cron is running regularly')];
  }

  /**
   * Calculates the queue health score factor.
   *
   * @param array<string, mixed> $queue_workers_results
   *   Queue workers check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateQueueHealthFactor(array $queue_workers_results): array {
    $queue_stats = $queue_workers_results['stats'] ?? [];
    $queues_with_backlog = $queue_stats['with_backlog'] ?? 0;
    $queue_score = max(0, 100 - ($queues_with_backlog * 15));

    $description = $queues_with_backlog > 0
      ? $this->plainText($this->t('@count queues have excessive pending items', ['@count' => $queues_with_backlog]))
      : (string) $this->t('All queues are within acceptable limits');

    return [
      'score' => $queue_score,
      'weight' => self::SCORE_WEIGHTS['queue_health'],
      'label' => (string) $this->t('Queue Health'),
      'description' => $description,
    ];
  }

  /**
   * Categorizes a module as core, contrib, or custom.
   *
   * @param string $module
   *   The module name.
   *
   * @return string
   *   The category: 'core', 'contrib', or 'custom'.
   */
  protected function categorizeModule(string $module): string {
    if (empty($module)) {
      return 'unknown';
    }

    $module_info = $this->moduleHandler->getModule($module);
    // @phpstan-ignore identical.alwaysFalse
    if ($module_info === NULL) {
      return 'unknown';
    }

    $path = $module_info->getPath();

    if (str_starts_with($path, 'core/')) {
      return 'core';
    }
    if (str_contains($path, '/contrib/') || str_starts_with($path, 'modules/contrib/')) {
      return 'contrib';
    }
    if (str_contains($path, '/custom/') || str_starts_with($path, 'modules/custom/')) {
      return 'custom';
    }

    return 'contrib';
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'status' => [
        'label' => $this->t('Cron Execution Status'),
        'description' => $this->t('Monitors cron execution frequency and status.'),
        'file_key' => 'status',
        'affects_score' => TRUE,
        'score_factor_key' => 'cron_execution',
      ],
      'queue_workers' => [
        'label' => $this->t('Queue Workers'),
        'description' => $this->t('Analyzes queue workers and their pending items.'),
        'file_key' => 'queue_workers',
        'affects_score' => TRUE,
        'score_factor_key' => 'queue_health',
      ],
      'hook_cron' => [
        'label' => $this->t('Hook Cron Implementations'),
        'description' => $this->t('Lists modules implementing hook_cron.'),
        'file_key' => 'hook_cron',
        'affects_score' => FALSE,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];
    $config = $data['config'] ?? [];

    return match ($check_id) {
      'status' => $this->buildCronStatusContent($files['status'] ?? [], $config),
      'queue_workers' => $this->buildQueueWorkersContent($files['queue_workers'] ?? [], $config),
      'hook_cron' => $this->buildHookCronContent($files['hook_cron'] ?? []),
      default => [],
    };
  }

  /**
   * Builds content for the cron status check.
   *
   * @param array<string, mixed> $status_data
   *   The cron status data.
   * @param array<string, int> $config
   *   The analyzer configuration.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildCronStatusContent(array $status_data, array $config): array {
    $stats = $status_data['stats'] ?? [];
    $stale_hours = $config['cron_stale_hours'] ?? self::DEFAULT_CRON_STALE_HOURS;

    return [
      'message' => $this->buildCronStatusMessage($stats, $stale_hours),
      'info_table' => $this->buildCronInfoTable($stats, $stale_hours),
    ];
  }

  /**
   * Builds the cron status message based on current state.
   *
   * @param array<string, mixed> $stats
   *   The cron status statistics.
   * @param int $stale_hours
   *   The stale threshold in hours.
   *
   * @return array<string, mixed>
   *   Render array for the status message.
   */
  private function buildCronStatusMessage(array $stats, int $stale_hours): array {
    $never_run = $stats['never_run'] ?? FALSE;
    $is_stale = $stats['is_stale'] ?? FALSE;

    if ($never_run) {
      return $this->ui->message(
        (string) $this->t('Critical: Cron has never been executed! Many Drupal features depend on cron running regularly. Please configure cron to run at least every hour.'),
        'error'
      );
    }

    if ($is_stale) {
      return $this->ui->message(
        (string) $this->t('Error: Cron has not run in @hours hours. Cron should run at least every @threshold hours. This is affecting site functionality. Last run: @date', [
          '@hours' => $stats['hours_since'] ?? 0,
          '@threshold' => $stale_hours,
          '@date' => $stats['last_run_formatted'] ?? 'Unknown',
        ]),
        'error'
      );
    }

    return $this->ui->message(
      (string) $this->t('Cron is running normally. Last run: @date (@hours hours ago)', [
        '@date' => $stats['last_run_formatted'] ?? 'Unknown',
        '@hours' => $stats['hours_since'] ?? 0,
      ]),
      'success'
    );
  }

  /**
   * Builds the cron info table with status properties.
   *
   * @param array<string, mixed> $stats
   *   The cron status statistics.
   * @param int $stale_hours
   *   The stale threshold in hours.
   *
   * @return array<string, mixed>
   *   Render array for the info table.
   */
  private function buildCronInfoTable(array $stats, int $stale_hours): array {
    $headers = [
      $this->ui->header((string) $this->t('Property'), 'left', '40%'),
      $this->ui->header((string) $this->t('Value'), 'left'),
    ];

    $hours_value = $stats['hours_since'] !== NULL
      ? $stats['hours_since'] . ' ' . (string) $this->t('hours')
      : '-';

    $cron_key_value = ($stats['has_cron_key'] ?? FALSE)
      ? $this->ui->icon('check') . ' ' . (string) $this->t('Yes')
      : $this->ui->icon('cross') . ' ' . (string) $this->t('No');

    $threshold_value = $stale_hours > 0
      ? $stale_hours . ' ' . (string) $this->t('hours')
      : (string) $this->t('Disabled');

    $rows = [
      [(string) $this->t('Last cron run'), $stats['last_run_formatted'] ?? (string) $this->t('Never')],
      [(string) $this->t('Hours since last run'), $hours_value],
      [(string) $this->t('Cron key configured'), $cron_key_value],
      [(string) $this->t('Stale threshold'), $threshold_value],
    ];

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds content for the hook_cron implementations check.
   *
   * @param array<string, mixed> $hook_cron_data
   *   The hook_cron data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildHookCronContent(array $hook_cron_data): array {
    $stats = $hook_cron_data['stats'] ?? [];
    $results = $hook_cron_data['results'] ?? [];

    $total = $stats['total'] ?? 0;

    if ($total === 0) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('No modules implement hook_cron.'),
        'info'
        ),
      ];
    }

    $content = [];

    $content['summary'] = $this->ui->message(
      (string) $this->t('Total: @total (Core: @core, Contrib: @contrib, Custom: @custom)', [
        '@total' => $total,
        '@core' => $stats['core'] ?? 0,
        '@contrib' => $stats['contrib'] ?? 0,
        '@custom' => $stats['custom'] ?? 0,
      ]),
      'info'
    );

    $by_type = $this->groupHookCronByType($results);
    $content = array_merge($content, $this->buildGroupedModuleTables($by_type));

    return $content;
  }

  /**
   * Groups hook_cron results by module type.
   *
   * @param array<int, array<string, mixed>> $results
   *   The hook_cron result items.
   *
   * @return array<string, list<array<string, mixed>>>
   *   Items grouped by type: core, contrib, custom.
   */
  private function groupHookCronByType(array $results): array {
    $by_type = ['core' => [], 'contrib' => [], 'custom' => []];

    foreach ($results as $item) {
      if (($item['code'] ?? '') !== 'HOOK_CRON') {
        continue;
      }
      $type = $item['details']['type'] ?? 'contrib';
      $by_type[$type][] = $item;
    }

    return $by_type;
  }

  /**
   * Builds module tables for each non-empty type group.
   *
   * @param array<string, list<array<string, mixed>>> $by_type
   *   Items grouped by type.
   *
   * @return array<string, mixed>
   *   Render arrays keyed by type.
   */
  private function buildGroupedModuleTables(array $by_type): array {
    $type_labels = [
      'custom' => (string) $this->t('Custom Modules'),
      'contrib' => (string) $this->t('Contributed Modules'),
      'core' => (string) $this->t('Core Modules'),
    ];

    $content = [];
    foreach ($type_labels as $type => $label) {
      if (!empty($by_type[$type])) {
        $content[$type] = $this->buildModuleTable($label, $by_type[$type]);
      }
    }

    return $content;
  }

  /**
   * Builds a table for a group of modules.
   *
   * @param string $title
   *   The section title.
   * @param array<int, array<string, mixed>> $items
   *   The result items.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildModuleTable(string $title, array $items): array {
    $headers = [
      $this->ui->header((string) $this->t('Module'), 'left', '25%'),
      $this->ui->header((string) $this->t('Hook'), 'left', '30%'),
      $this->ui->header((string) $this->t('Path'), 'left'),
    ];

    $rows = [];
    foreach ($items as $item) {
      $details = $item['details'] ?? [];
      $rows[] = [
        $this->ui->cell('<strong>' . htmlspecialchars($details['module'] ?? '', ENT_QUOTES, 'UTF-8') . '</strong>'),
        $this->ui->cell('<code>' . htmlspecialchars($details['hook'] ?? '', ENT_QUOTES, 'UTF-8') . '</code>'),
        $this->ui->cell('<small>' . htmlspecialchars($details['path'] ?? '', ENT_QUOTES, 'UTF-8') . '</small>'),
      ];
    }

    $table = $this->ui->table($headers, $rows);

    return $this->ui->section(
      $title,
      $table,
      ['count' => count($items), 'open' => TRUE]
    );
  }

  /**
   * Builds content for the queue workers check.
   *
   * @param array<string, mixed> $queue_data
   *   The queue workers data.
   * @param array<string, int> $config
   *   The analyzer configuration.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildQueueWorkersContent(array $queue_data, array $config): array {
    $stats = $queue_data['stats'] ?? [];
    $results = $queue_data['results'] ?? [];

    $total = $stats['total'] ?? 0;
    $queue_threshold = $config['queue_warning_threshold'] ?? self::DEFAULT_QUEUE_WARNING_THRESHOLD;

    if ($total === 0) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('No queue workers found.'),
        'info'
        ),
      ];
    }

    $content = [];
    $content['summary'] = $this->buildQueueSummaryMessage($stats, $queue_threshold);
    $content = $this->appendBacklogWarning($content, $stats, $queue_threshold);
    $content['table'] = $this->buildQueueWorkersTable($results, $queue_threshold);

    return $content;
  }

  /**
   * Builds the summary message for queue workers.
   *
   * @param array<string, mixed> $stats
   *   The queue statistics.
   * @param int $queue_threshold
   *   The queue warning threshold.
   *
   * @return array<string, mixed>
   *   Render array for the summary message.
   */
  private function buildQueueSummaryMessage(array $stats, int $queue_threshold): array {
    $total = $stats['total'] ?? 0;
    $total_items = $stats['total_items'] ?? 0;
    $threshold_display = $queue_threshold > 0
      ? $queue_threshold
      : (string) $this->t('Disabled');

    return $this->ui->message(
      (string) $this->t('Total queue workers: @total. Total pending items: @items. Warning threshold: @threshold items.', [
        '@total' => $total,
        '@items' => $total_items,
        '@threshold' => $threshold_display,
      ]),
      'info'
    );
  }

  /**
   * Appends a backlog warning message if queues have excessive items.
   *
   * @param array<string, mixed> $content
   *   The existing content array.
   * @param array<string, mixed> $stats
   *   The queue statistics.
   * @param int $queue_threshold
   *   The queue warning threshold.
   *
   * @return array<string, mixed>
   *   The content array with optional warning appended.
   */
  private function appendBacklogWarning(array $content, array $stats, int $queue_threshold): array {
    $with_backlog = $stats['with_backlog'] ?? 0;

    if ($with_backlog > 0) {
      $content['warning'] = $this->ui->message(
        (string) $this->t('@count queue(s) have more than @threshold pending items. This may indicate cron is not running frequently enough or jobs are failing.', [
          '@count' => $with_backlog,
          '@threshold' => $queue_threshold,
        ]),
        'warning'
      );
    }

    return $content;
  }

  /**
   * Builds the queue workers table.
   *
   * @param array<int, array<string, mixed>> $results
   *   The queue worker result items.
   * @param int $queue_threshold
   *   The queue warning threshold.
   *
   * @return array<string, mixed>
   *   Render array for the table.
   */
  private function buildQueueWorkersTable(array $results, int $queue_threshold): array {
    $headers = [
      $this->ui->header((string) $this->t('Queue ID'), 'left'),
      $this->ui->header((string) $this->t('Label'), 'left'),
      $this->ui->header((string) $this->t('Provider'), 'left'),
      $this->ui->header((string) $this->t('Pending Items'), 'right', '120px'),
      $this->ui->header((string) $this->t('Time Limit'), 'right', '100px'),
    ];

    $rows = [];
    foreach ($results as $item) {
      $rows[] = $this->buildQueueWorkerRow($item, $queue_threshold);
    }

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds a single queue worker table row.
   *
   * @param array<string, mixed> $item
   *   The queue worker result item.
   * @param int $queue_threshold
   *   The queue warning threshold.
   *
   * @return array<string, mixed>
   *   Render array for the table row.
   */
  private function buildQueueWorkerRow(array $item, int $queue_threshold): array {
    $details = $this->extractQueueWorkerDetails($item);
    $has_warning = $queue_threshold > 0 && $details['items_count'] > $queue_threshold;

    return $this->ui->row([
      $this->buildQueueIdCell($details['id']),
      $details['label'],
      $this->ui->badge($details['provider'], $this->getProviderBadgeVariant($details['module_type'])),
      $this->buildPendingItemsCell($details['items_count'], $has_warning, $queue_threshold),
      $this->ui->cell($this->formatTimeLimit($details['time_limit']), ['align' => 'right']),
    ], $has_warning ? 'warning' : NULL);
  }

  /**
   * Extracts normalized queue worker details from a result item.
   *
   * @param array<string, mixed> $item
   *   The queue worker result item.
   *
   * @return array{id: string, label: string, provider: string, module_type: string, items_count: int, time_limit: int}
   *   Normalized details with guaranteed string/int values.
   */
  private function extractQueueWorkerDetails(array $item): array {
    $details = $item['details'] ?? [];

    return [
      'id' => (string) ($details['id'] ?? ''),
      'label' => (string) ($details['label'] ?? ''),
      'provider' => (string) ($details['provider'] ?? ''),
      'module_type' => (string) ($details['module_type'] ?? ''),
      'items_count' => (int) ($details['items_count'] ?? 0),
      'time_limit' => (int) ($details['time_limit'] ?? 0),
    ];
  }

  /**
   * Builds the queue ID cell with code formatting.
   *
   * @param string $queue_id
   *   The queue worker ID.
   *
   * @return array<string, mixed>
   *   Render array for the cell.
   */
  private function buildQueueIdCell(string $queue_id): array {
    return $this->ui->cell('<code>' . htmlspecialchars($queue_id, ENT_QUOTES, 'UTF-8') . '</code>');
  }

  /**
   * Builds the pending items cell with optional warning styling.
   *
   * @param int $items_count
   *   The number of pending items.
   * @param bool $has_warning
   *   Whether the count exceeds the threshold.
   * @param int $queue_threshold
   *   The queue warning threshold.
   *
   * @return array<string, mixed>
   *   Render array for the cell.
   */
  private function buildPendingItemsCell(int $items_count, bool $has_warning, int $queue_threshold): array {
    $content = $has_warning
      ? $this->ui->number($items_count, ['warning' => $queue_threshold])
      : (string) $items_count;

    return $this->ui->cell($content, ['align' => 'right']);
  }

  /**
   * Formats a time limit value for display.
   *
   * @param int $time_limit
   *   The time limit in seconds.
   *
   * @return string
   *   Formatted time limit string.
   */
  private function formatTimeLimit(int $time_limit): string {
    return $time_limit > 0 ? $time_limit . 's' : '-';
  }

  /**
   * Gets the badge variant for a provider based on module type.
   *
   * @param string $module_type
   *   The module type (core, contrib, custom).
   *
   * @return string
   *   The badge variant.
   */
  protected function getProviderBadgeVariant(string $module_type): string {
    return match ($module_type) {
      'core' => 'info',
      'custom' => 'success',
      'contrib' => 'neutral',
      default => 'neutral',
    };
  }

}
