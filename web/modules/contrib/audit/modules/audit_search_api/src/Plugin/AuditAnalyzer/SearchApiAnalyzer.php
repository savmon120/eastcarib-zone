<?php

declare(strict_types=1);

namespace Drupal\audit_search_api\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes Search API indexes and servers configuration.
 */
#[AuditAnalyzer(
  id: 'search_api',
  label: new TranslatableMarkup('Search API Audit'),
  description: new TranslatableMarkup('Audits Search API indexes and servers, showing their status and configuration.'),
  menu_title: new TranslatableMarkup('Search API'),
  output_directory: 'search_api',
  weight: 3,
)]
class SearchApiAnalyzer extends AuditAnalyzerBase {

  /**
   * Points deducted per error.
   */
  protected const POINTS_PER_ERROR = 25;

  /**
   * Points deducted per warning.
   */
  protected const POINTS_PER_WARNING = 10;

  /**
   * Seconds a server availability probe result is reused.
   *
   * The probe can open a network connection to the backend (for example
   * Solr), and the analyzer runs on every detail page view and in cron.
   */
  protected const AVAILABILITY_CACHE_TTL = 300;

  /**
   * The cache backend storing server availability probe results.
   */
  protected CacheBackendInterface $cache;

  /**
   * The time service.
   */
  protected TimeInterface $time;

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
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->cache = $container->get('cache.default');
    $instance->time = $container->get('datetime.time');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $servers_analysis = $this->analyzeServers();
    $indexes_analysis = $this->analyzeIndexes();

    $total_errors = ($indexes_analysis['summary']['errors'] ?? 0) + ($servers_analysis['summary']['errors'] ?? 0);
    $total_warnings = ($indexes_analysis['summary']['warnings'] ?? 0) + ($servers_analysis['summary']['warnings'] ?? 0);

    $scores = $this->calculateScores($total_errors, $total_warnings);

    return [
      '_files' => [
        'servers' => $servers_analysis,
        'indexes' => $indexes_analysis,
      ],
      'summary' => [
        'errors' => $total_errors,
        'warnings' => $total_warnings,
        'notices' => 0,
      ],
      'totals' => [
        'servers' => $servers_analysis['totals'] ?? [],
        'indexes' => $indexes_analysis['totals'] ?? [],
      ],
      'score' => $scores,
    ];
  }

  /**
   * Checks whether a server's backend is reachable, reusing a recent probe.
   *
   * The result is cached for a short time and tagged with the server's cache
   * tags, so editing the server discards it immediately.
   *
   * @param object $server
   *   The Search API server entity.
   *
   * @return bool
   *   TRUE if the backend reported itself available.
   */
  protected function isServerAvailable(object $server): bool {
    // @phpstan-ignore method.notFound
    $cid = 'audit_search_api:server_available:' . $server->id();
    $cached = $this->cache->get($cid);
    if ($cached !== FALSE) {
      return (bool) $cached->data;
    }

    try {
      // @phpstan-ignore method.notFound
      $is_available = (bool) $server->isAvailable();
    }
    catch (\Exception $e) {
      $is_available = FALSE;
    }

    $tags = $server instanceof CacheableDependencyInterface ? $server->getCacheTags() : [];
    $this->cache->set($cid, $is_available, $this->time->getRequestTime() + self::AVAILABILITY_CACHE_TTL, $tags);
    return $is_available;
  }

  /**
   * Calculates scores based on errors and warnings.
   *
   * @param int $errors
   *   Number of errors.
   * @param int $warnings
   *   Number of warnings.
   *
   * @return array<string, mixed>
   *   Score data.
   */
  protected function calculateScores(int $errors, int $warnings): array {
    $base_score = 100;

    // Deduct points for errors and warnings.
    $deductions = ($errors * self::POINTS_PER_ERROR) + ($warnings * self::POINTS_PER_WARNING);
    $overall_score = max(0, $base_score - $deductions);

    return [
      'overall' => $overall_score,
      'factors' => [
        'connectivity' => [
          'score' => $errors > 0 ? max(0, 100 - ($errors * self::POINTS_PER_ERROR)) : 100,
          'label' => (string) $this->t('Server Connectivity'),
          'errors' => $errors,
        ],
        'configuration' => [
          'score' => $warnings > 0 ? max(0, 100 - ($warnings * self::POINTS_PER_WARNING)) : 100,
          'label' => (string) $this->t('Configuration'),
          'warnings' => $warnings,
        ],
      ],
    ];
  }

  /**
   * Analyzes Search API servers.
   *
   * Only reports:
   * - Error: Server enabled but not available (cannot connect).
   * - Warning: Server disabled.
   * - No notice for enabled and available servers.
   *
   * @return array<string, mixed>
   *   Analysis results for servers.
   */
  protected function analyzeServers(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $totals = ['total' => 0, 'enabled' => 0, 'disabled' => 0, 'unavailable' => 0];

    try {
      /** @var \Drupal\search_api\ServerInterface[] $servers */
      // @phpstan-ignore-next-line
      $servers = $this->entityTypeManager->getStorage('search_api_server')->loadMultiple();

      foreach ($servers as $server) {
        $totals['total']++;
        // @phpstan-ignore class.notFound
        $is_enabled = $server->status();
        // @phpstan-ignore class.notFound
        $backend_id = $server->getBackendId();
        $backend_label = NULL;

        try {
          // @phpstan-ignore class.notFound
          $backend = $server->getBackend();
          $backend_label = $backend->label();
        }
        catch (\Exception $e) {
          $backend_label = $backend_id;
        }

        // Count indexes using this server.
        // @phpstan-ignore class.notFound
        $indexes_using = $this->getIndexesForServer((string) $server->id());

        $severity = 'info';
        $code = 'SERVER_OK';
        $message = '';
        $is_available = TRUE;

        if ($is_enabled) {
          $totals['enabled']++;

          $is_available = $this->isServerAvailable($server);

          if (!$is_available) {
            // Error: Cannot connect to server.
            $totals['unavailable']++;
            $severity = 'error';
            $code = 'SERVER_UNAVAILABLE';
            // @phpstan-ignore class.notFound
            $message = $this->t('Server "@name" is enabled but not available.', ['@name' => (string) $server->label()]);
            $errors++;
          }
          // Enabled and available: no issue to report.
        }
        else {
          // Warning: Server disabled.
          $totals['disabled']++;
          $severity = 'warning';
          $code = 'SERVER_DISABLED';
          // @phpstan-ignore class.notFound
          $message = $this->t('Server "@name" is disabled.', ['@name' => (string) $server->label()]);
          $warnings++;
        }

        $results[] = $this->createResultItem(
          $severity,
          $code,
          $message,
          [
            // @phpstan-ignore class.notFound
            'id' => $server->id(),
            // @phpstan-ignore class.notFound
            'label' => $server->label(),
            'enabled' => $is_enabled,
            'available' => $is_available,
            'backend_id' => $backend_id,
            'backend_label' => $backend_label,
            'indexes_count' => count($indexes_using),
            'indexes' => $indexes_using,
          ]
        );
      }
    }
    catch (\Exception $e) {
      $results[] = $this->createResultItem(
        'error',
        'SERVER_LOAD_ERROR',
        $this->t('Error loading Search API servers: @error', ['@error' => $e->getMessage()]),
        ['error' => $e->getMessage()]
      );
      $errors++;
    }

    $output = $this->createResult($results, $errors, $warnings, 0);
    $output['totals'] = $totals;

    return $output;
  }

  /**
   * Analyzes Search API indexes.
   *
   * Only reports:
   * - Error: Index enabled but has no server configured.
   * - Warning: Index disabled.
   * - No notice for enabled indexes with server.
   *
   * @return array<string, mixed>
   *   Analysis results for indexes.
   */
  protected function analyzeIndexes(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $totals = ['total' => 0, 'enabled' => 0, 'disabled' => 0, 'no_server' => 0];

    try {
      /** @var \Drupal\search_api\IndexInterface[] $indexes */
      // @phpstan-ignore-next-line
      $indexes = $this->entityTypeManager->getStorage('search_api_index')->loadMultiple();

      foreach ($indexes as $index) {
        $totals['total']++;
        $classification = $this->classifyIndex($index, $totals);
        $errors += $classification['errors'];
        $warnings += $classification['warnings'];
        $totals = $classification['totals'];
        $results[] = $classification['result'];
      }
    }
    catch (\Exception $e) {
      $results[] = $this->createResultItem(
        'error',
        'INDEX_LOAD_ERROR',
        $this->t('Error loading Search API indexes: @error', ['@error' => $e->getMessage()]),
        ['error' => $e->getMessage()]
      );
      $errors++;
    }

    $output = $this->createResult($results, $errors, $warnings, 0);
    $output['totals'] = $totals;

    return $output;
  }

  /**
   * Classifies an index and produces a result item with counters.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The Search API index to classify.
   * @param array<string, int> $totals
   *   Current totals array to update.
   *
   * @return array<string, mixed>
   *   Array with keys 'result', 'errors', 'warnings', 'totals'.
   */
  // @phpstan-ignore class.notFound
  private function classifyIndex(object $index, array $totals): array {
    // @phpstan-ignore class.notFound
    $is_enabled = $index->status();
    // @phpstan-ignore class.notFound
    $server_id = $index->getServerId();
    $server_name = $this->resolveServerName($server_id);
    $tracker_counts = $this->getTrackerCounts($index, $is_enabled);
    // @phpstan-ignore class.notFound
    $status = $this->classifyIndexSeverity($is_enabled, $server_id, (string) $index->label());

    foreach ($status['totals_increments'] as $key) {
      $totals[$key]++;
    }

    $result = $this->createResultItem(
      $status['severity'],
      $status['code'],
      $status['message'],
      [
        // @phpstan-ignore class.notFound
        'id' => $index->id(),
        // @phpstan-ignore class.notFound
        'label' => $index->label(),
        'enabled' => $is_enabled,
        'server_id' => $server_id,
        'server_name' => $server_name,
        // @phpstan-ignore class.notFound
        'datasources' => array_keys($index->getDatasources()),
        'indexed_items' => $tracker_counts['indexed'],
        'total_items' => $tracker_counts['total'],
        // @phpstan-ignore class.notFound
        'read_only' => $index->isReadOnly(),
      ]
    );

    return [
      'result' => $result,
      'errors' => $status['errors'],
      'warnings' => $status['warnings'],
      'totals' => $totals,
    ];
  }

  /**
   * Resolves the server name for a given server ID.
   *
   * @param string|null $server_id
   *   The server ID, or NULL if none configured.
   *
   * @return string|null
   *   The server label, or NULL if not found.
   */
  private function resolveServerName(?string $server_id): ?string {
    if (!$server_id) {
      return NULL;
    }

    try {
      // @phpstan-ignore class.notFound
      $server = $this->entityTypeManager
        ->getStorage('search_api_server')
        ->load($server_id);
      return $server ? (string) $server->label() : NULL;
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * Gets indexed and total item counts from an index tracker.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The Search API index.
   * @param bool $is_enabled
   *   Whether the index is enabled.
   *
   * @return array<string, int>
   *   Array with 'indexed' and 'total' keys.
   */
  // @phpstan-ignore class.notFound
  private function getTrackerCounts(object $index, bool $is_enabled): array {
    $counts = ['indexed' => 0, 'total' => 0];

    if (!$is_enabled) {
      return $counts;
    }

    try {
      // @phpstan-ignore class.notFound
      $tracker = $index->getTrackerInstance();
      $counts['indexed'] = $tracker->getIndexedItemsCount();
      $counts['total'] = $tracker->getTotalItemsCount();
    }
    catch (\Exception $e) {
      // Tracker may fail if server is unavailable or not configured.
    }

    return $counts;
  }

  /**
   * Classifies the severity of an index based on its status.
   *
   * @param bool $is_enabled
   *   Whether the index is enabled.
   * @param string|null $server_id
   *   The server ID, or NULL if none configured.
   * @param string|null $label
   *   The index label.
   *
   * @return array<string, mixed>
   *   Array with 'severity', 'code', 'message', 'errors', 'warnings',
   *   and 'totals_increments' (list of totals keys to increment).
   */
  private function classifyIndexSeverity(bool $is_enabled, ?string $server_id, ?string $label): array {
    if (!$is_enabled) {
      return [
        'severity' => 'warning',
        'code' => 'INDEX_DISABLED',
        'message' => $this->t('Index "@name" is disabled.', ['@name' => (string) $label]),
        'errors' => 0,
        'warnings' => 1,
        'totals_increments' => ['disabled'],
      ];
    }

    if (!$server_id) {
      return [
        'severity' => 'error',
        'code' => 'INDEX_NO_SERVER',
        'message' => $this->t('Index "@name" is enabled but has no server configured.', ['@name' => (string) $label]),
        'errors' => 1,
        'warnings' => 0,
        'totals_increments' => ['enabled', 'no_server'],
      ];
    }

    return [
      'severity' => 'info',
      'code' => 'INDEX_OK',
      'message' => '',
      'errors' => 0,
      'warnings' => 0,
      'totals_increments' => ['enabled'],
    ];
  }

  /**
   * Gets indexes using a specific server.
   *
   * @param string $server_id
   *   The server ID.
   *
   * @return list<array<string, mixed>>
   *   Array of index info.
   */
  protected function getIndexesForServer(string $server_id): array {
    $indexes_using = [];

    try {
      /** @var \Drupal\search_api\IndexInterface[] $indexes */
      // @phpstan-ignore-next-line
      $indexes = $this->entityTypeManager->getStorage('search_api_index')->loadMultiple();

      foreach ($indexes as $index) {
        // @phpstan-ignore class.notFound
        if ($index->getServerId() === $server_id) {
          $indexes_using[] = [
            // @phpstan-ignore class.notFound
            'id' => $index->id(),
            // @phpstan-ignore class.notFound
            'label' => $index->label(),
            // @phpstan-ignore class.notFound
            'enabled' => $index->status(),
          ];
        }
      }
    }
    catch (\Exception $e) {
      // Ignore index loading errors.
    }

    return $indexes_using;
  }

  /**
   * {@inheritdoc}
   */
  public function checkRequirements(): array {
    $warnings = [];

    if (!$this->moduleHandler->moduleExists('search_api')) {
      $warnings[] = (string) $this->t('Search API module is not installed.');
    }

    return $warnings;
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'servers' => [
        'label' => $this->t('Search API Servers'),
        'description' => $this->t('Checks Search API server connectivity and status.'),
        'file_key' => 'servers',
        'affects_score' => TRUE,
        'score_factor_key' => 'connectivity',
      ],
      'indexes' => [
        'label' => $this->t('Search API Indexes'),
        'description' => $this->t('Checks Search API index configuration and status.'),
        'file_key' => 'indexes',
        'affects_score' => TRUE,
        'score_factor_key' => 'configuration',
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];
    $totals = $data['totals'] ?? [];

    return match ($check_id) {
      'servers' => $this->getServersContent($files, $totals),
      'indexes' => $this->getIndexesContent($files, $totals),
      default => [],
    };
  }

  /**
   * Gets the servers content (without section wrapper).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   * @param array<string, mixed> $totals
   *   The totals data.
   *
   * @return array<string, mixed>
   *   Render array for the content.
   */
  protected function getServersContent(array $files, array $totals): array {
    $results = $files['servers']['results'] ?? [];
    $rows = [];

    foreach ($results as $item) {
      $rows[] = $this->buildServerRow($item);
    }

    $headers = [
      $this->ui->header('', 'center', '40px'),
      $this->ui->header((string) $this->t('Server')),
      $this->ui->header((string) $this->t('Backend')),
      $this->ui->header((string) $this->t('Indexes'), 'center'),
      $this->ui->header((string) $this->t('Status')),
    ];

    return $this->ui->table($headers, $rows, [
      'empty' => (string) $this->t('No Search API servers found.'),
    ]);
  }

  /**
   * Builds a single table row for a server result item.
   *
   * @param array<string, mixed> $item
   *   The server result item.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildServerRow(array $item): array {
    $details = $item['details'] ?? [];
    $is_enabled = !empty($details['enabled']);
    $is_available = $details['available'] ?? TRUE;

    $status = $this->determineServerStatus($is_enabled, $is_available);

    $indexes_count = $details['indexes_count'] ?? 0;
    $indexes_markup = $indexes_count > 0
      ? $this->ui->badge((string) $indexes_count, 'info')
      : $this->ui->badge('0', 'neutral');

    return $this->ui->row([
      $this->ui->cell($status['icon'], ['align' => 'center']),
      $this->ui->cell($this->ui->itemName((string) ($details['label'] ?? ''), (string) ($details['id'] ?? ''))),
      $this->ui->cell((string) ($details['backend_label'] ?? $details['backend_id'] ?? '-')),
      $this->ui->cell($indexes_markup, ['align' => 'center']),
      $this->ui->cell($status['text']),
    ], $status['severity']);
  }

  /**
   * Determines the status icon, text, and severity for a server.
   *
   * @param bool $is_enabled
   *   Whether the server is enabled.
   * @param bool $is_available
   *   Whether the server is available.
   *
   * @return array{icon: string, text: string, severity: string|null}
   *   Associative array with 'icon', 'text', and 'severity' keys.
   */
  private function determineServerStatus(bool $is_enabled, bool $is_available): array {
    if (!$is_enabled) {
      return [
        'icon' => $this->ui->icon('cross'),
        'text' => (string) $this->t('Disabled'),
        'severity' => 'warning',
      ];
    }
    if (!$is_available) {
      return [
        'icon' => $this->ui->icon('cross'),
        'text' => (string) $this->t('Unavailable'),
        'severity' => 'error',
      ];
    }
    return [
      'icon' => $this->ui->icon('check'),
      'text' => (string) $this->t('Available'),
      'severity' => NULL,
    ];
  }

  /**
   * Gets the indexes content (without section wrapper).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   * @param array<string, mixed> $totals
   *   The totals data.
   *
   * @return array<string, mixed>
   *   Render array for the content.
   */
  protected function getIndexesContent(array $files, array $totals): array {
    $results = $files['indexes']['results'] ?? [];
    $rows = [];

    foreach ($results as $item) {
      $rows[] = $this->buildIndexRow($item);
    }

    $headers = [
      $this->ui->header('', 'center', '40px'),
      $this->ui->header((string) $this->t('Index')),
      $this->ui->header((string) $this->t('Server')),
      $this->ui->header((string) $this->t('Datasources')),
      $this->ui->header((string) $this->t('Indexed')),
      $this->ui->header((string) $this->t('Status')),
    ];

    return $this->ui->table($headers, $rows, [
      'empty' => (string) $this->t('No Search API indexes found.'),
    ]);
  }

  /**
   * Builds a single table row for an index result item.
   *
   * @param array<string, mixed> $item
   *   The index result item.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildIndexRow(array $item): array {
    $details = $item['details'] ?? [];
    $is_enabled = !empty($details['enabled']);
    $has_server = !empty($details['server_id']);

    $status = $this->determineIndexStatus($is_enabled, $has_server);

    $server_markup = !empty($details['server_name'])
      ? $this->ui->itemName($details['server_name'], $details['server_id'])
      : $this->ui->badge((string) $this->t('None'), 'neutral');

    $indexing_markup = $this->buildIndexingMarkup($details, $is_enabled);

    $datasources = $details['datasources'] ?? [];
    $datasources_markup = $datasources ? implode(', ', $datasources) : '-';

    return $this->ui->row([
      $this->ui->cell((string) $status['icon'], ['align' => 'center']),
      $this->ui->cell($this->ui->itemName((string) ($details['label'] ?? ''), (string) ($details['id'] ?? ''))),
      $this->ui->cell($server_markup),
      $this->ui->cell($datasources_markup),
      $this->ui->cell($indexing_markup),
      $this->ui->cell((string) $status['text']),
    ], $status['severity']);
  }

  /**
   * Determines the status icon, text, and severity for an index.
   *
   * @param bool $is_enabled
   *   Whether the index is enabled.
   * @param bool $has_server
   *   Whether the index has a server assigned.
   *
   * @return array<string, string|null>
   *   Associative array with 'icon', 'text', and 'severity' keys.
   */
  private function determineIndexStatus(bool $is_enabled, bool $has_server): array {
    if (!$is_enabled) {
      return [
        'icon' => $this->ui->icon('cross'),
        'text' => (string) $this->t('Disabled'),
        'severity' => 'warning',
      ];
    }
    if (!$has_server) {
      return [
        'icon' => $this->ui->icon('cross'),
        'text' => (string) $this->t('No server'),
        'severity' => 'error',
      ];
    }
    return [
      'icon' => $this->ui->icon('check'),
      'text' => (string) $this->t('Active'),
      'severity' => NULL,
    ];
  }

  /**
   * Builds the indexing progress markup for an index.
   *
   * @param array<string, mixed> $details
   *   The index details.
   * @param bool $is_enabled
   *   Whether the index is enabled.
   *
   * @return string
   *   The indexing markup string.
   */
  private function buildIndexingMarkup(array $details, bool $is_enabled): string {
    $indexed = $details['indexed_items'] ?? 0;
    $total = $details['total_items'] ?? 0;
    if ($is_enabled && $total > 0) {
      $percentage = round(($indexed / $total) * 100, 1);
      return $indexed . ' / ' . $total . ' (' . $percentage . '%)';
    }
    return '-';
  }

}
