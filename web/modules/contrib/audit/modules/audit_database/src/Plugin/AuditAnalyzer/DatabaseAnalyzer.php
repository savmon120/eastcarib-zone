<?php

declare(strict_types=1);

namespace Drupal\audit_database\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes database tables for size, primary keys, and potential issues.
 */
#[AuditAnalyzer(
  id: 'database',
  label: new TranslatableMarkup('Database Audit'),
  description: new TranslatableMarkup('Analyzes database size, table sizes, primary keys, and cache bin configuration.'),
  menu_title: new TranslatableMarkup('Database'),
  output_directory: 'database',
  weight: 3,
)]
class DatabaseAnalyzer extends AuditAnalyzerBase {

  protected const DEFAULT_TABLE_THRESHOLD = 100;
  protected const DEFAULT_DATABASE_THRESHOLD = 1000;

  /**
   * Score weights for different factors.
   *
   * Primary keys and cache backend have the highest weight as they are
   * critical for performance and data integrity.
   * Fragmentation affects disk usage and query performance.
   * Database and table sizes are important but more configurable.
   * Logging affects write performance.
   * Cache configuration is important when external cache is available.
   * Deleted field tables indicate incomplete cleanup and waste space.
   */
  protected const SCORE_WEIGHTS = [
    'database_size' => 10,
    'table_sizes' => 10,
    'primary_keys' => 16,
    'cache_backend' => 16,
    'cache_config' => 12,
    'logging' => 10,
    'fragmentation' => 13,
    'deleted_tables' => 13,
  ];

  /**
   * Checks and score factors that need the table statistics.
   */
  protected const TABLE_CHECKS = [
    'database_size',
    'table_sizes',
    'primary_keys',
    'fragmentation',
    'deleted_tables',
    'table_inventory',
  ];

  /**
   * Cache bins that MUST remain in MySQL database.
   *
   * Cache_form stores form state tokens and CSRF data. Moving it to Redis
   * causes "form expired" errors and breaks multi-step wizards.
   */
  protected const CACHE_BINS_DATABASE_ONLY = [
    'cache_form',
  ];

  /**
   * Cache bins that should use ChainedFastBackend (APCu + persistent).
   *
   * These bins have high-read, low-write patterns and are accessed on every
   * request. Direct Redis access adds unnecessary network latency.
   */
  protected const CACHE_BINS_CHAINEDFAST = [
    'cache_bootstrap',
    'cache_discovery',
    'cache_config',
  ];

  /**
   * Cache bins that benefit from Redis/Memcache.
   *
   * High volume bins where external cache provides clear performance benefits.
   */
  protected const CACHE_BINS_EXTERNAL_RECOMMENDED = [
    'cache_render',
    'cache_page',
    'cache_entity',
    'cache_dynamic_page_cache',
    'cache_menu',
    'cache_toolbar',
    'cache_data',
    'cache_default',
  ];

  /**
   * The logger service.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * The installed entity and field definitions the database tables follow.
   *
   * @var \Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface|null
   */
  protected ?EntityLastInstalledSchemaRepositoryInterface $lastInstalledSchemaRepository = NULL;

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
    $instance->database = $container->get('database');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->configFactory = $container->get('config.factory');
    $instance->logger = $container->get('logger.factory')->get('audit_database');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->lastInstalledSchemaRepository = $container->get('entity.last_installed_schema.repository');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'table_size_threshold' => [
        '#type' => 'number',
        '#title' => $this->t('Table size threshold (MB)'),
        '#description' => $this->t('Tables exceeding this size will be flagged as warnings. Recommended: 50-100 MB (small sites), 100-500 MB (medium), 500-2000 MB (large).'),
        '#default_value' => $config['table_size_threshold'] ?? self::DEFAULT_TABLE_THRESHOLD,
        '#min' => 10,
        '#max' => 10000,
        '#required' => TRUE,
      ],
      'database_size_threshold' => [
        '#type' => 'number',
        '#title' => $this->t('Total database size threshold (MB)'),
        '#description' => $this->t('Total database size exceeding this value will be flagged. Recommended: 500-1000 MB (small), 1000-5000 MB (medium), 5000-50000 MB (large).'),
        '#default_value' => $config['database_size_threshold'] ?? self::DEFAULT_DATABASE_THRESHOLD,
        '#min' => 100,
        '#max' => 100000,
        '#required' => TRUE,
      ],
      'ignore_cache_backend_warnings' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore cache backend warnings (no Redis/Memcache)'),
        '#description' => $this->t('When enabled, the audit will not penalize the score for missing external cache backends (Redis or Memcache). Use this for sites where database-only caching is intentional and acceptable. The Cache Audit has its own setting for its Redis/Memcache warnings.'),
        '#default_value' => $config['ignore_cache_backend_warnings'] ?? FALSE,
      ],
      'ignore_dblog_warnings' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore database logging (dblog) warnings'),
        '#description' => $this->t('When enabled, the audit will not penalize the score for using database logging without syslog. Use this for sites where database logging is intentionally kept active.'),
        '#default_value' => $config['ignore_dblog_warnings'] ?? FALSE,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    if (in_array($key, ['ignore_cache_backend_warnings', 'ignore_dblog_warnings'], TRUE)) {
      return (bool) $value;
    }
    return $value;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $config = $this->configFactory->get('audit_database.settings');
    $tableThreshold = $config->get('table_size_threshold') ?? self::DEFAULT_TABLE_THRESHOLD;
    $databaseThreshold = $config->get('database_size_threshold') ?? self::DEFAULT_DATABASE_THRESHOLD;
    $ignoreCacheBackend = (bool) ($config->get('ignore_cache_backend_warnings') ?? FALSE);
    $ignoreDblog = (bool) ($config->get('ignore_dblog_warnings') ?? FALSE);

    // Gather all data once for efficiency.
    $cacheStatus = $this->getCacheStatus();
    $loggingStatus = $this->getLoggingStatus();
    $tables = $this->getTableInfo();
    $tableInfoAvailable = $tables !== NULL;
    $tables ??= [];
    $tableData = $this->buildTableData($tables, $tableThreshold, $cacheStatus, $ignoreCacheBackend, $ignoreDblog);
    $cacheAnalysis = $this->analyzeCacheBins($tableData, $cacheStatus);
    $metrics = $this->calculateMetrics($tableData, $databaseThreshold, $cacheAnalysis, $loggingStatus, $ignoreCacheBackend, $ignoreDblog);

    // Build separate files for each section.
    $files = $this->buildSectionFiles($tableData, $metrics, $tableThreshold, $databaseThreshold, $cacheStatus, $cacheAnalysis, $loggingStatus, $ignoreCacheBackend, $ignoreDblog);

    // Calculate scores using collected data.
    $scores = $this->calculateScores($metrics, $databaseThreshold, $cacheStatus, $cacheAnalysis, $loggingStatus, $ignoreCacheBackend, $ignoreDblog);

    // Without table statistics those checks would see an empty database and
    // pass; they are left out of the score instead.
    if (!$tableInfoAvailable) {
      foreach (array_intersect_key($scores['factors'], array_flip(self::TABLE_CHECKS)) as $key => $factor) {
        $scores['factors'][$key]['weight'] = 0;
        $scores['factors'][$key]['description'] = (string) $this->t('Not available on this database');
      }
    }

    return [
      '_files' => $files,
      'score' => $scores,
      'table_info_available' => $tableInfoAvailable,
      // Keep config at root level for reference.
      'config' => [
        'table_size_threshold' => $tableThreshold,
        'database_size_threshold' => $databaseThreshold,
        'has_redis' => $cacheStatus['has_redis'],
        'has_memcache' => $cacheStatus['has_memcache'],
        'has_syslog' => $loggingStatus['has_syslog'],
        'ignore_cache_backend_warnings' => $ignoreCacheBackend,
        'ignore_dblog_warnings' => $ignoreDblog,
      ],
    ];
  }

  /**
   * Builds separate files for each section.
   *
   * @param array<int, array<string, mixed>> $tableData
   *   Processed table data.
   * @param array<string, mixed> $metrics
   *   Calculated metrics.
   * @param int $tableThreshold
   *   Table size threshold in MB.
   * @param int $databaseThreshold
   *   Database size threshold in MB.
   * @param array<string, mixed> $cacheStatus
   *   Cache system status.
   * @param array<string, mixed> $cacheAnalysis
   *   Cache bin analysis.
   * @param array<string, mixed> $loggingStatus
   *   Logging system status.
   * @param bool $ignoreCacheBackend
   *   Whether to ignore cache backend warnings.
   * @param bool $ignoreDblog
   *   Whether to ignore dblog warnings.
   *
   * @return array<string, mixed>
   *   Array of file data keyed by file name.
   */
  protected function buildSectionFiles(
    array $tableData,
    array $metrics,
    int $tableThreshold,
    int $databaseThreshold,
    array $cacheStatus,
    array $cacheAnalysis,
    array $loggingStatus,
    bool $ignoreCacheBackend = FALSE,
    bool $ignoreDblog = FALSE,
  ): array {
    $files = [];

    // Database size section.
    $files['database_size'] = $this->buildDatabaseSizeFile($metrics, $databaseThreshold);

    // Table sizes section (only tables with issues).
    $files['table_sizes'] = $this->buildTableSizesFile($tableData, $tableThreshold);

    // Primary keys section (only tables without PK).
    $files['primary_keys'] = $this->buildPrimaryKeysFile($tableData);

    // Cache backend section.
    $files['cache_backend'] = $this->buildCacheBackendFile($cacheStatus, $cacheAnalysis, $metrics, $ignoreCacheBackend);

    // Cache configuration section.
    $files['cache_config'] = $this->buildCacheConfigFile($tableData, $cacheStatus, $cacheAnalysis, $ignoreCacheBackend);

    // Logging section.
    $files['logging'] = $this->buildLoggingFile($loggingStatus, $tableData, $ignoreDblog);

    // Fragmentation section (only fragmented tables).
    $files['fragmentation'] = $this->buildFragmentationFile($tableData);

    // Deleted field tables section.
    $files['deleted_tables'] = $this->buildDeletedTablesFile($tableData);

    // Table inventory section (informational - all tables).
    $files['table_inventory'] = $this->buildTableInventoryFile($tableData, $tableThreshold, $databaseThreshold);

    return $files;
  }

  /**
   * Builds the database size file.
   *
   * @param array<string, mixed> $metrics
   *   Calculated metrics.
   * @param int $databaseThreshold
   *   Database size threshold in MB.
   *
   * @return array<string, mixed>
   *   The database size file data.
   */
  protected function buildDatabaseSizeFile(array $metrics, int $databaseThreshold): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $percentage = $databaseThreshold > 0 ? ($metrics['total_mb'] / $databaseThreshold) * 100 : 0;

    if ($percentage >= 90) {
      $results[] = $this->createResultItem(
        'error',
        'DATABASE_SIZE_CRITICAL',
        $this->t('Database size (@size MB) exceeds 90% of the configured threshold (@threshold MB).', [
          '@size' => $metrics['total_mb'],
          '@threshold' => $databaseThreshold,
        ]),
        [
          'size_mb' => $metrics['total_mb'],
          'threshold_mb' => $databaseThreshold,
          'percentage' => round($percentage, 1),
        ]
      );
      $errors++;
    }
    elseif ($percentage >= 50) {
      $results[] = $this->createResultItem(
        'warning',
        'DATABASE_SIZE_WARNING',
        $this->t('Database size (@size MB) exceeds 50% of the configured threshold (@threshold MB).', [
          '@size' => $metrics['total_mb'],
          '@threshold' => $databaseThreshold,
        ]),
        [
          'size_mb' => $metrics['total_mb'],
          'threshold_mb' => $databaseThreshold,
          'percentage' => round($percentage, 1),
        ]
      );
      $warnings++;
    }

    $output = $this->createResult($results, $errors, $warnings, 0);
    $output['metrics'] = [
      'total_size_bytes' => $metrics['total_size'],
      'total_size_mb' => $metrics['total_mb'],
      'threshold_mb' => $databaseThreshold,
      'percentage' => round($percentage, 1),
      'total_tables' => $metrics['total_tables'],
    ];

    return $output;
  }

  /**
   * Builds the table sizes file.
   *
   * @param array<int, array<string, mixed>> $tableData
   *   Processed table data.
   * @param int $tableThreshold
   *   Table size threshold in MB.
   *
   * @return array<string, mixed>
   *   The table sizes file data.
   */
  protected function buildTableSizesFile(array $tableData, int $tableThreshold): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $oversizedTables = [];

    foreach ($tableData as $table) {
      if ($table['percentage_of_threshold'] >= 100) {
        $results[] = $this->createResultItem(
          'error',
          'TABLE_SIZE_CRITICAL',
          $this->t('Table "@table" (@size) exceeds the size threshold.', [
            '@table' => $table['name'],
            '@size' => $table['size_display'],
          ]),
          [
            'table' => $table['name'],
            'size_mb' => $table['size_mb'],
            'rows' => $table['rows'],
            'percentage' => $table['percentage_of_threshold'],
          ]
        );
        $errors++;
        $oversizedTables[] = $table;
      }
      elseif ($table['percentage_of_threshold'] >= 80) {
        $results[] = $this->createResultItem(
          'warning',
          'TABLE_SIZE_WARNING',
          $this->t('Table "@table" (@size) exceeds 80% of the size threshold.', [
            '@table' => $table['name'],
            '@size' => $table['size_display'],
          ]),
          [
            'table' => $table['name'],
            'size_mb' => $table['size_mb'],
            'rows' => $table['rows'],
            'percentage' => $table['percentage_of_threshold'],
          ]
        );
        $warnings++;
        $oversizedTables[] = $table;
      }
    }

    $output = $this->createResult($results, $errors, $warnings, 0);
    $output['tables'] = $oversizedTables;
    $output['threshold_mb'] = $tableThreshold;

    return $output;
  }

  /**
   * Builds the primary keys file.
   *
   * @param array<int, array<string, mixed>> $tableData
   *   Processed table data.
   *
   * @return array<string, mixed>
   *   The primary keys file data.
   */
  protected function buildPrimaryKeysFile(array $tableData): array {
    $results = [];
    $tablesWithoutPk = [];

    foreach ($tableData as $table) {
      if (!$table['has_primary_key']) {
        $results[] = $this->createResultItem(
          'error',
          'MISSING_PRIMARY_KEY',
          $this->t('Table "@table" does not have a primary key.', [
            '@table' => $table['name'],
          ]),
          [
            'table' => $table['name'],
            'rows' => $table['rows'],
            'size_display' => $table['size_display'],
            'fix' => [
              'text' => (string) $this->t('Add a primary key to improve query performance and data integrity.'),
              'example' => 'ALTER TABLE ' . $this->database->getPrefix() . $table['name'] . ' ADD PRIMARY KEY (id);',
            ],
          ]
        );
        $tablesWithoutPk[] = $table;
      }
    }

    $output = $this->createResult($results, count($results), 0, 0);
    $output['tables'] = $tablesWithoutPk;

    return $output;
  }

  /**
   * Builds the cache backend file.
   *
   * @param array<string, mixed> $cacheStatus
   *   Cache system status.
   * @param array<string, mixed> $cacheAnalysis
   *   Cache bin analysis.
   * @param array<string, mixed> $metrics
   *   Calculated metrics.
   * @param bool $ignoreCacheBackend
   *   Whether to ignore cache backend warnings.
   *
   * @return array<string, mixed>
   *   The cache backend file data.
   */
  protected function buildCacheBackendFile(array $cacheStatus, array $cacheAnalysis, array $metrics, bool $ignoreCacheBackend = FALSE): array {
    $results = [];
    $errors = 0;
    $warnings = 0;

    if (!$cacheStatus['has_external_cache'] && !$ignoreCacheBackend) {
      if ($cacheAnalysis['external_recommended_bins_in_db'] > 0) {
        $cacheSizeMb = round($metrics['total_cache_size'] / 1024 / 1024, 2);
        $results[] = $this->createResultItem(
          'warning',
          'NO_EXTERNAL_CACHE',
          $this->t('No Redis/Memcache detected. @count high-volume cache bins (@size MB) are in MySQL, causing performance bottlenecks.', [
            '@count' => $cacheAnalysis['external_recommended_bins_in_db'],
            '@size' => $cacheSizeMb,
          ]),
          [
            'recommendation' => (string) $this->t('Install and configure redis or memcache module for better cache performance.'),
            'bins_count' => $cacheAnalysis['external_recommended_bins_in_db'],
            'cache_size_mb' => $cacheSizeMb,
            'fix' => [
              'problem' => (string) $this->t('All cache data is stored in MySQL, which adds database load and increases query times.'),
              'solution' => (string) $this->t('Install Redis or Memcache:'),
              [
                'items' => [
                  (string) $this->t('Install Redis server: <code>apt install redis-server</code>'),
                  (string) $this->t('Install Drupal module: <code>composer require drupal/redis</code>'),
                  (string) $this->t('Enable module: <code>drush en redis</code>'),
                  (string) $this->t('Configure in settings.php'),
                ],
              ],
            ],
          ]
        );
        $warnings++;
      }
    }

    $output = $this->createResult($results, $errors, $warnings, 0);
    $output['status'] = [
      'has_redis' => $cacheStatus['has_redis'],
      'has_memcache' => $cacheStatus['has_memcache'],
      'has_external_cache' => $cacheStatus['has_external_cache'],
      'total_cache_tables' => $cacheAnalysis['total_cache_tables'],
      'total_cache_size_mb' => round($cacheAnalysis['total_cache_size'] / 1024 / 1024, 2),
      'ignored' => $ignoreCacheBackend,
    ];

    return $output;
  }

  /**
   * Builds the cache configuration file.
   *
   * @param array<int, array<string, mixed>> $tableData
   *   Processed table data.
   * @param array<string, mixed> $cacheStatus
   *   Cache system status.
   * @param array<string, mixed> $cacheAnalysis
   *   Cache bin analysis.
   * @param bool $ignoreCacheBackend
   *   Whether to ignore cache backend warnings.
   *
   * @return array<string, mixed>
   *   The cache configuration file data.
   */
  protected function buildCacheConfigFile(array $tableData, array $cacheStatus, array $cacheAnalysis, bool $ignoreCacheBackend = FALSE): array {
    $results = [];
    $warnings = 0;
    $notices = 0;

    // When cache backend warnings are ignored, skip all cache config warnings.
    if (!$ignoreCacheBackend) {
      $this->collectCacheConfigWarnings($results, $warnings, $notices, $cacheStatus, $cacheAnalysis);
    }

    $cacheTables = $this->buildCacheTablesList($tableData, $cacheAnalysis, $ignoreCacheBackend);

    $output = $this->createResult($results, 0, $warnings, $notices);
    $output['cache_tables'] = $cacheTables;
    $output['analysis'] = $cacheAnalysis;
    $output['ignored'] = $ignoreCacheBackend;

    return $output;
  }

  /**
   * Collects cache configuration warnings for misconfigured bins.
   *
   * @param array<int, array<string, mixed>> &$results
   *   The results array to append to.
   * @param int &$warnings
   *   The warnings counter.
   * @param int &$notices
   *   The notices counter.
   * @param array<string, mixed> $cacheStatus
   *   The cache status array.
   * @param array<string, mixed> $cacheAnalysis
   *   The cache analysis array.
   */
  private function collectCacheConfigWarnings(array &$results, int &$warnings, int &$notices, array $cacheStatus, array $cacheAnalysis): void {
    // Check for misconfigured bins when external cache is available.
    if ($cacheStatus['has_external_cache'] && !empty($cacheAnalysis['bins_misconfigured'])) {
      $results[] = $this->createResultItem(
        'warning',
        'CACHE_BINS_MISCONFIGURED',
        $this->t('Redis/Memcache is installed but @count cache bins still have data in MySQL.', [
          '@count' => count($cacheAnalysis['bins_misconfigured']),
        ]),
        [
          'bins' => $cacheAnalysis['bins_misconfigured'],
          'fix' => [
            'problem' => (string) $this->t('Cache bins are not properly routed to the external cache backend.'),
            'solution' => (string) $this->t('Configure cache bins in settings.php:'),
            ['code' => "\$settings['cache']['default'] = 'cache.backend.redis';"],
          ],
        ]
      );
      $warnings++;
    }

    // Check ChainedFast recommendation.
    if ($cacheAnalysis['chainedfast_bins_in_db'] > 0 && $cacheStatus['has_external_cache']) {
      $results[] = $this->createResultItem(
        'notice',
        'CHAINEDFAST_RECOMMENDATION',
        (string) $this->t('cache_bootstrap, cache_discovery, and cache_config should use ChainedFastBackend (APCu + Redis) for optimal performance.'),
        [
          'reason' => (string) $this->t('These bins are accessed on every request. APCu provides microsecond access vs milliseconds for Redis.'),
          'fix' => [
            'recommendation' => (string) $this->t('Use ChainedFastBackend for high-frequency bins:'),
            ['code' => "\$settings['cache']['bins']['bootstrap'] = 'cache.backend.chainedfast';\n\$settings['cache']['bins']['discovery'] = 'cache.backend.chainedfast';\n\$settings['cache']['bins']['config'] = 'cache.backend.chainedfast';"],
          ],
        ]
      );
      $notices++;
    }
  }

  /**
   * Builds cache tables list with their configuration status.
   *
   * @param array<int, array<string, mixed>> $tableData
   *   The enriched table data.
   * @param array<string, mixed> $cacheAnalysis
   *   The cache analysis array.
   * @param bool $ignoreCacheBackend
   *   Whether cache backend warnings are ignored.
   *
   * @return array<int, array<string, mixed>>
   *   The cache tables list.
   */
  private function buildCacheTablesList(array $tableData, array $cacheAnalysis, bool $ignoreCacheBackend): array {
    $cacheTables = [];

    foreach ($tableData as $table) {
      if (!$table['is_cache_table']) {
        continue;
      }

      $cacheTables[] = [
        'name' => $table['name'],
        'rows' => $table['rows'],
        'size_display' => $table['size_display'],
        'cache_bin_type' => $table['cache_bin_type'],
        'problem_reason' => $table['problem_reason'],
        'config_status' => $this->determineCacheBinStatus($table['name'], $cacheAnalysis, $ignoreCacheBackend),
      ];
    }

    return $cacheTables;
  }

  /**
   * Determines the configuration status of a cache bin.
   *
   * @param string $tableName
   *   The cache table name.
   * @param array<string, mixed> $cacheAnalysis
   *   The cache analysis array.
   * @param bool $ignoreCacheBackend
   *   Whether cache backend warnings are ignored.
   *
   * @return string
   *   The bin status: 'misconfigured', 'correct', or 'ok'.
   */
  private function determineCacheBinStatus(string $tableName, array $cacheAnalysis, bool $ignoreCacheBackend): string {
    if (!$ignoreCacheBackend && in_array($tableName, $cacheAnalysis['bins_misconfigured'], TRUE)) {
      return 'misconfigured';
    }
    if (in_array($tableName, $cacheAnalysis['bins_correctly_configured'], TRUE)) {
      return 'correct';
    }
    return 'ok';
  }

  /**
   * Builds the logging file.
   *
   * @param array<string, mixed> $loggingStatus
   *   Logging system status.
   * @param array<int, array<string, mixed>> $tableData
   *   Processed table data.
   * @param bool $ignoreDblog
   *   Whether to ignore dblog warnings.
   *
   * @return array<string, mixed>
   *   The logging file data.
   */
  protected function buildLoggingFile(array $loggingStatus, array $tableData, bool $ignoreDblog = FALSE): array {
    $results = [];
    $warnings = 0;
    $watchdogInfo = $this->findWatchdogTable($tableData);

    if ($loggingStatus['logs_to_database'] && !$ignoreDblog) {
      $results[] = $this->buildDblogWarningResult($watchdogInfo);
      $warnings++;
    }

    $output = $this->createResult($results, 0, $warnings, 0);
    $output['status'] = $this->buildLoggingStatus($loggingStatus, $watchdogInfo, $ignoreDblog);

    return $output;
  }

  /**
   * Finds the watchdog table in the table data.
   *
   * @param array<int, array<string, mixed>> $tableData
   *   The enriched table data.
   *
   * @return array<string, mixed>|null
   *   The watchdog table info, or NULL if not found.
   */
  private function findWatchdogTable(array $tableData): ?array {
    foreach ($tableData as $table) {
      if ($table['name'] === 'watchdog') {
        return $table;
      }
    }
    return NULL;
  }

  /**
   * Builds the dblog warning result item.
   *
   * @param array<string, mixed>|null $watchdogInfo
   *   The watchdog table info, or NULL if not found.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  private function buildDblogWarningResult(?array $watchdogInfo): array {
    $message = (string) $this->t('Database logging (dblog) is enabled without syslog.');
    if ($watchdogInfo) {
      $message .= ' ' . $this->plainText($this->t('Watchdog table has @rows rows (@size).', [
        '@rows' => number_format($watchdogInfo['rows']),
        '@size' => $watchdogInfo['size_display'],
      ]));
    }

    return $this->createResultItem(
      'warning',
      'DBLOG_WITHOUT_SYSLOG',
      $message,
      [
        'watchdog_rows' => $watchdogInfo['rows'] ?? 0,
        'watchdog_size' => $watchdogInfo['size_display'] ?? 'N/A',
        'fix' => [
          'problem' => (string) $this->t('Every log entry causes a database write operation, impacting performance especially on high-traffic sites.'),
          'solution' => [
            (string) $this->t('Enable syslog module: <code>drush en syslog</code>'),
            (string) $this->t('Configure syslog at /admin/config/development/logging'),
            (string) $this->t('Disable dblog: <code>drush pm-uninstall dblog</code>'),
          ],
          'note' => (string) $this->t('Use external log management tools (ELK, Graylog, etc.) for log viewing instead of the database-based UI.'),
        ],
      ]
    );
  }

  /**
   * Builds the logging status array.
   *
   * @param array<string, mixed> $loggingStatus
   *   The logging status.
   * @param array<string, mixed>|null $watchdogInfo
   *   The watchdog table info, or NULL if not found.
   * @param bool $ignoreDblog
   *   Whether dblog warnings are ignored.
   *
   * @return array<string, mixed>
   *   The status array.
   */
  private function buildLoggingStatus(array $loggingStatus, ?array $watchdogInfo, bool $ignoreDblog): array {
    return [
      'has_syslog' => $loggingStatus['has_syslog'],
      'has_dblog' => $loggingStatus['has_dblog'],
      'logs_to_database' => $loggingStatus['logs_to_database'],
      'watchdog_rows' => $watchdogInfo['rows'] ?? 0,
      'watchdog_size' => $watchdogInfo['size_display'] ?? 'N/A',
      'ignored' => $ignoreDblog,
    ];
  }

  /**
   * Builds the fragmentation file.
   *
   * @param array<int, array<string, mixed>> $tableData
   *   Processed table data.
   *
   * @return array<string, mixed>
   *   The fragmentation file data.
   */
  protected function buildFragmentationFile(array $tableData): array {
    $results = [];
    $fragmentedTables = [];

    foreach ($tableData as $table) {
      if (!empty($table['is_fragmented'])) {
        $results[] = $this->createResultItem(
          'warning',
          'TABLE_FRAGMENTED',
          $this->t('Table "@table" is @percent% fragmented (@free free space).', [
            '@table' => $table['name'],
            '@percent' => $table['fragmentation'],
            '@free' => $this->formatSize($table['data_free']),
          ]),
          [
            'table' => $table['name'],
            'fragmentation' => $table['fragmentation'],
            'data_free' => $table['data_free'],
            'size_display' => $table['size_display'],
            'fix' => (string) $this->t('Run: ALTER TABLE @table FORCE;', ['@table' => $this->database->getPrefix() . $table['name']]),
          ]
        );
        $fragmentedTables[] = $table;
      }
    }

    $output = $this->createResult($results, 0, count($results), 0);
    $output['tables'] = $fragmentedTables;
    $output['total_free_space'] = array_sum(array_column($fragmentedTables, 'data_free'));

    return $output;
  }

  /**
   * Builds the deleted field tables file.
   *
   * Detects tables with the 'field_deleted_' prefix which indicate fields
   * that were removed from Drupal but whose data tables remain in the
   * database. These should be reviewed and cleaned up.
   *
   * @param array<int, array<string, mixed>> $tableData
   *   Processed table data.
   *
   * @return array<string, mixed>
   *   The deleted tables file data.
   */
  protected function buildDeletedTablesFile(array $tableData): array {
    $results = [];
    $deletedTables = [];

    foreach ($tableData as $table) {
      if (!$table['is_deleted_field_table']) {
        continue;
      }

      $results[] = $this->createResultItem(
        'warning',
        'DELETED_FIELD_TABLE',
        $this->t('Table "@table" (@size, @rows rows) belongs to a deleted field and should be reviewed.', [
          '@table' => $table['name'],
          '@size' => $table['size_display'],
          '@rows' => number_format($table['rows']),
        ]),
        [
          'table' => $table['name'],
          'rows' => $table['rows'],
          'size_mb' => $table['size_mb'],
          'size_display' => $table['size_display'],
        ]
      );
      $deletedTables[] = $table;
    }

    foreach ($tableData as $table) {
      if (empty($table['is_orphaned_field_table'])) {
        continue;
      }

      $results[] = $this->createResultItem(
        'warning',
        'ORPHANED_FIELD_TABLE',
        $this->t('Table "@table" (@size, @rows rows) is a field table that no installed field uses and should be reviewed.', [
          '@table' => $table['name'],
          '@size' => $table['size_display'],
          '@rows' => number_format($table['rows']),
        ]),
        [
          'table' => $table['name'],
          'rows' => $table['rows'],
          'size_mb' => $table['size_mb'],
          'size_display' => $table['size_display'],
        ]
      );
      $deletedTables[] = $table;
    }

    $totalSize = array_sum(array_column($deletedTables, 'size_bytes'));
    $totalRows = array_sum(array_column($deletedTables, 'rows'));

    $output = $this->createResult($results, 0, count($results), 0);
    $output['tables'] = $deletedTables;
    $output['totals'] = [
      'count' => count($deletedTables),
      'total_size_bytes' => $totalSize,
      'total_size_display' => $this->formatSize($totalSize),
      'total_rows' => $totalRows,
    ];

    return $output;
  }

  /**
   * Builds the table inventory file (informational).
   *
   * @param array<int, array<string, mixed>> $tableData
   *   Processed table data.
   * @param int $tableThreshold
   *   Table size threshold in MB.
   * @param int $databaseThreshold
   *   Database size threshold in MB.
   *
   * @return array<string, mixed>
   *   The table inventory file data.
   */
  protected function buildTableInventoryFile(array $tableData, int $tableThreshold, int $databaseThreshold): array {
    // Calculate totals.
    $totalSize = 0;
    $totalRows = 0;
    foreach ($tableData as $table) {
      $totalSize += $table['size_bytes'];
      $totalRows += $table['rows'];
    }

    $output = $this->createResult([], 0, 0, 0);
    $output['tables'] = $tableData;
    $output['totals'] = [
      'total_tables' => count($tableData),
      'total_size_bytes' => $totalSize,
      'total_size_mb' => round($totalSize / 1024 / 1024, 2),
      'total_size_display' => $this->formatSize($totalSize),
      'total_rows' => $totalRows,
    ];
    $output['thresholds'] = [
      'table_size_mb' => $tableThreshold,
      'database_size_mb' => $databaseThreshold,
    ];

    return $output;
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'database_size' => [
        'label' => $this->t('Database Size'),
        'description' => $this->t('Total database size compared to the configured threshold.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['database_size'],
        'file_key' => 'database_size',
        'score_factor_key' => 'database_size',
      ],
      'table_sizes' => [
        'label' => $this->t('Table Sizes'),
        'description' => $this->t('Individual tables that exceed the configured size threshold.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['table_sizes'],
        'file_key' => 'table_sizes',
        'score_factor_key' => 'table_sizes',
      ],
      'primary_keys' => [
        'label' => $this->t('Primary Keys'),
        'description' => $this->t('Tables missing primary keys cause performance issues and data integrity problems.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['primary_keys'],
        'file_key' => 'primary_keys',
        'score_factor_key' => 'primary_keys',
      ],
      'cache_backend' => [
        'label' => $this->t('Cache Backend'),
        'description' => $this->t('Availability of external cache systems (Redis/Memcache) for better performance.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['cache_backend'],
        'file_key' => 'cache_backend',
        'score_factor_key' => 'cache_backend',
      ],
      'cache_config' => [
        'label' => $this->t('Cache Configuration'),
        'description' => $this->t('Cache bins correctly routed to appropriate backends per best practices.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['cache_config'],
        'file_key' => 'cache_config',
        'score_factor_key' => 'cache_config',
      ],
      'logging' => [
        'label' => $this->t('Logging Configuration'),
        'description' => $this->t('Using syslog instead of database logging reduces write operations.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['logging'],
        'file_key' => 'logging',
        'score_factor_key' => 'logging',
      ],
      'fragmentation' => [
        'label' => $this->t('Table Fragmentation'),
        'description' => $this->t('Tables with significant fragmentation that need optimization.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['fragmentation'],
        'file_key' => 'fragmentation',
        'score_factor_key' => 'fragmentation',
      ],
      'deleted_tables' => [
        'label' => $this->t('Deleted and Orphaned Field Tables'),
        'description' => $this->t('Tables from deleted fields (field_deleted_*), and field tables of entity types that no installed field uses any more, that remain in the database and should be reviewed before removal.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['deleted_tables'],
        'file_key' => 'deleted_tables',
        'score_factor_key' => 'deleted_tables',
      ],
      'table_inventory' => [
        'label' => $this->t('Table Inventory'),
        'description' => $this->t('Complete list of all database tables with their sizes and row counts. Informational only, does not affect the audit score.'),
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'table_inventory',
        'score_factor_key' => NULL,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];

    if (!($data['table_info_available'] ?? TRUE) && in_array($check_id, self::TABLE_CHECKS, TRUE)) {
      return $this->ui->message(
        (string) $this->t('Not available: table sizes, primary keys and fragmentation can only be read on MySQL and MariaDB, or the query failed (see the logs). This check is left out of the score.'),
        'info'
      );
    }

    return match ($check_id) {
      'database_size' => $this->buildDatabaseSizeContent($files, $data),
      'table_sizes' => $this->buildTableSizesContent($files),
      'primary_keys' => $this->buildPrimaryKeysContent($files),
      'cache_backend' => $this->buildCacheBackendContent($files),
      'cache_config' => $this->buildCacheConfigContent($files),
      'logging' => $this->buildLoggingContent($files),
      'fragmentation' => $this->buildFragmentationContent($files),
      'deleted_tables' => $this->buildDeletedTablesContent($files),
      'table_inventory' => $this->buildTableInventoryContent($files),
      default => [],
    };
  }

  /**
   * Builds the database size section content.
   *
   * @param array<string, mixed> $files
   *   File data keyed by section name.
   * @param array<string, mixed> $data
   *   Full analyzer data.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildDatabaseSizeContent(array $files, array $data): array {
    $sizeData = $files['database_size'] ?? [];
    $metrics = $sizeData['metrics'] ?? [];
    $config = $data['config'] ?? [];

    $totalMb = $metrics['total_size_mb'] ?? 0;
    $threshold = $metrics['threshold_mb'] ?? $config['database_size_threshold'] ?? 1000;
    $percentage = $metrics['percentage'] ?? 0;

    $successMessage = (string) $this->t('Database size (@size MB) is healthy and within the configured threshold of @threshold MB (@percent%).', [
      '@size' => $totalMb,
      '@threshold' => $threshold,
      '@percent' => round($percentage, 1),
    ]);

    return $this->ui->buildIssueListFromResults(
      $sizeData['results'] ?? [],
      $successMessage,
      fn(array $item, $ui): array => $this->formatDatabaseSizeItem($item, $ui),
    );
  }

  /**
   * Formats a single database size issue item.
   *
   * @param array<string, mixed> $item
   *   The result item data.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The formatted issue item.
   */
  private function formatDatabaseSizeItem(array $item, $ui): array {
    return [
      'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
      'code' => $item['code'] ?? 'DATABASE_SIZE',
      'label' => $item['message'] ?? '',
      'description' => $this->getDatabaseSizeFix(),
      'tags' => ['performance', 'storage'],
    ];
  }

  /**
   * Returns the fix instructions for database size issues.
   *
   * @return array<string, mixed>
   *   The explanation render array.
   */
  private function getDatabaseSizeFix(): array {
    return $this->ui->explanation([
      'problem' => $this->t('The database size is approaching or exceeding the configured threshold. Large databases can cause performance issues, slower backups, and increased hosting costs.'),
      'solutions' => [
        $this->t('Externalize cache tables to Redis or Memcache instead of MySQL.'),
        $this->t('Clean up old content revisions using node_revision_delete module.'),
        $this->t('Remove unpublished content, orphaned paragraphs, and unused media.'),
        $this->t('Enable syslog and reduce watchdog table retention.'),
        $this->t('Verify cron is processing queue tables correctly.'),
        $this->t('Consider increasing the threshold if this database size is expected for your project.'),
      ],
    ]);
  }

  /**
   * Builds the table sizes section content.
   *
   * @param array<string, mixed> $files
   *   File data keyed by section name.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildTableSizesContent(array $files): array {
    $sizeData = $files['table_sizes'] ?? [];
    $threshold = $sizeData['threshold_mb'] ?? 100;

    $successMessage = (string) $this->t('All tables are within the configured size threshold of @threshold MB.', [
      '@threshold' => $threshold,
    ]);

    return $this->ui->buildIssueListFromResults(
      $sizeData['results'] ?? [],
      $successMessage,
      fn(array $item, $ui): array => $this->formatTableSizeItem($item, $ui),
    );
  }

  /**
   * Formats a single table size issue item.
   *
   * @param array<string, mixed> $item
   *   The result item data.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The formatted issue item.
   */
  private function formatTableSizeItem(array $item, $ui): array {
    $details = $item['details'] ?? [];
    $description = $this->buildTableSizeDescription($details);

    return [
      'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
      'code' => $item['code'] ?? 'TABLE_SIZE',
      'file' => $details['table'] ?? '',
      'label' => $item['message'] ?? '',
      'description' => $description,
      'tags' => ['performance', 'storage'],
    ];
  }

  /**
   * Builds the description for a table size issue.
   *
   * @param array<string, mixed> $details
   *   The item details array.
   *
   * @return array<string, mixed>
   *   The explanation render array.
   */
  private function buildTableSizeDescription(array $details): array {
    $rows = $details['rows'] ?? 0;
    $sizeMb = $details['size_mb'] ?? 0;
    $percentage = $details['percentage'] ?? 0;

    return $this->ui->explanation([
      [
        'label' => $this->t('Details:'),
        'text' => $this->formatPlural((int) $rows, '1 row, @size MB (@percentage% of threshold)', '@rows rows, @size MB (@percentage% of threshold)', [
          '@rows' => number_format($rows),
          '@size' => $sizeMb,
          '@percentage' => $percentage,
        ]),
      ],
      'problem' => $this->t('Large tables can slow down queries, backups, and overall site performance.'),
      [
        'label' => $this->t('Possible causes and solutions:'),
        'details' => [
          [
            'label' => $this->t('Cache tables:'),
            'value' => $this->t('Externalize cache to Redis or Memcache instead of MySQL.'),
          ],
          [
            'label' => $this->t('Content tables:'),
            'value' => $this->t('Clean up old revisions (use node_revision_delete module), remove unpublished content that is no longer needed, and check for orphaned paragraphs or media.'),
          ],
          [
            'label' => $this->t('Log tables (watchdog):'),
            'value' => $this->t('Enable syslog module and optionally uninstall dblog, or reduce log retention settings.'),
          ],
          [
            'label' => $this->t('Queue tables:'),
            'value' => $this->t('Verify cron is running correctly and processing all queues. If queues are accumulating, there may be a cron issue or the site has more queue items than cron can process.'),
          ],
          [
            'label' => $this->t('Key/value tables:'),
            'value' => $this->t('May indicate contrib or custom modules storing excessive data. Investigate which modules and keys are using the most space and consider patching or replacing problematic modules.'),
          ],
        ],
      ],
    ]);
  }

  /**
   * Builds the primary keys section content.
   *
   * @param array<string, mixed> $files
   *   File data keyed by section name.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildPrimaryKeysContent(array $files): array {
    $pkData = $files['primary_keys'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $pkData['results'] ?? [],
      (string) $this->t('All tables have primary keys. This is optimal for query performance and data integrity.'),
      function (array $item, $ui): array {
        $details = $item['details'] ?? [];
        $tableName = $details['table'] ?? '';
        $rows = $details['rows'] ?? 0;
        $sizeDisplay = $details['size_display'] ?? '';

        $description = $this->ui->explanation([
          [
            'label' => $this->t('Details:'),
            'text' => $this->formatPlural((int) $rows, '1 row, @size', '@rows rows, @size', [
              '@rows' => number_format($rows),
              '@size' => $sizeDisplay,
            ]),
          ],
          'problem' => $this->t('Tables without primary keys have poor query performance and can cause data integrity issues.'),
          'solution' => $this->t('Add a primary key to the table.'),
          'example' => 'ALTER TABLE table_name ADD PRIMARY KEY (id);',
          'note' => $this->t('If this is a contrib or core table, report the issue to the module maintainer.'),
        ]);

        return [
          'severity' => 'error',
          'code' => $item['code'] ?? 'MISSING_PRIMARY_KEY',
          'file' => $tableName,
          'label' => $item['message'] ?? '',
          'description' => $description,
          'tags' => ['performance', 'integrity'],
        ];
      }
    );
  }

  /**
   * Builds the cache backend section content.
   *
   * @param array<string, mixed> $files
   *   File data keyed by section name.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildCacheBackendContent(array $files): array {
    $cacheData = $files['cache_backend'] ?? [];
    $status = $cacheData['status'] ?? [];
    $successMessage = $this->getCacheBackendSuccessMessage($status);

    return $this->ui->buildIssueListFromResults(
      $cacheData['results'] ?? [],
      $successMessage,
      fn(array $item, $ui): array => [
        'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
        'code' => $item['code'] ?? 'CACHE_BACKEND',
        'label' => $item['message'] ?? '',
        'description' => isset($item['details']['fix']) ? $this->buildFixExplanation($item['details']['fix']) : NULL,
        'tags' => ['performance', 'cache'],
      ]
    );
  }

  /**
   * Determines the success message for the cache backend section.
   *
   * @param array<string, mixed> $status
   *   Cache backend status data.
   *
   * @return string
   *   The success message to display when there are no issues.
   */
  private function getCacheBackendSuccessMessage(array $status): string {
    if (!empty($status['ignored'])) {
      return (string) $this->t('Cache backend warnings are ignored by configuration. No external cache (Redis/Memcache) is required for this site.');
    }

    if (!empty($status['has_external_cache'])) {
      return (string) $this->t('External cache backend (Redis or Memcache) is installed. @tables cache tables (@size MB) remain in database.', [
        '@tables' => $status['total_cache_tables'] ?? 0,
        '@size' => $status['total_cache_size_mb'] ?? 0,
      ]);
    }

    return (string) $this->t('No external cache issues detected.');
  }

  /**
   * Builds the cache configuration section content.
   *
   * @param array<string, mixed> $files
   *   File data keyed by section name.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildCacheConfigContent(array $files): array {
    $configData = $files['cache_config'] ?? [];
    $successMessage = $this->getCacheConfigSuccessMessage($configData);

    return $this->ui->buildIssueListFromResults(
      $configData['results'] ?? [],
      $successMessage,
      fn(array $item, $ui): array => [
        'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
        'code' => $item['code'] ?? 'CACHE_CONFIG',
        'label' => $item['message'] ?? '',
        'description' => isset($item['details']['fix']) ? $this->buildFixExplanation($item['details']['fix']) : NULL,
        'tags' => ['performance', 'cache', 'configuration'],
      ]
    );
  }

  /**
   * Determines the success message for the cache configuration section.
   *
   * @param array<string, mixed> $configData
   *   The cache configuration data.
   *
   * @return string
   *   The success message to display when there are no issues.
   */
  private function getCacheConfigSuccessMessage(array $configData): string {
    if (!empty($configData['ignored'])) {
      return (string) $this->t('Cache configuration warnings are ignored by configuration. All cache bins in database are accepted for this site.');
    }

    $cacheTables = $configData['cache_tables'] ?? [];
    $totalCacheTables = count($cacheTables);

    if ($totalCacheTables === 0) {
      return (string) $this->t('No cache tables found in database. Cache may be fully externalized.');
    }

    return (string) $this->t('All @count cache bins in database are correctly configured.', [
      '@count' => $totalCacheTables,
    ]);
  }

  /**
   * Builds the logging section content.
   *
   * @param array<string, mixed> $files
   *   File data keyed by section name.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildLoggingContent(array $files): array {
    $loggingData = $files['logging'] ?? [];
    $status = $loggingData['status'] ?? [];
    $successMessage = $this->getLoggingSuccessMessage($status);

    return $this->ui->buildIssueListFromResults(
      $loggingData['results'] ?? [],
      $successMessage,
      fn(array $item, $ui): array => [
        'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
        'code' => $item['code'] ?? 'LOGGING',
        'label' => $item['message'] ?? '',
        'description' => isset($item['details']['fix']) ? $this->buildFixExplanation($item['details']['fix']) : NULL,
        'tags' => ['performance', 'logging'],
      ]
    );
  }

  /**
   * Determines the success message for the logging section.
   *
   * @param array<string, mixed> $status
   *   Logging status data.
   *
   * @return string
   *   The success message to display when there are no issues.
   */
  private function getLoggingSuccessMessage(array $status): string {
    if (!empty($status['ignored'])) {
      return (string) $this->t('Database logging (dblog) warnings are ignored by configuration. Using dblog without syslog is accepted for this site.');
    }

    if (!empty($status['has_syslog'])) {
      return (string) $this->t('Syslog is enabled. Log entries are written to system logs instead of the database.');
    }

    if (empty($status['has_dblog'])) {
      return (string) $this->t('No database logging module is enabled.');
    }

    return (string) $this->t('Logging configuration is optimal.');
  }

  /**
   * Builds the fragmentation section content.
   *
   * @param array<string, mixed> $files
   *   File data keyed by section name.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildFragmentationContent(array $files): array {
    $fragData = $files['fragmentation'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $fragData['results'] ?? [],
      (string) $this->t('No tables with significant fragmentation detected. Tables are well optimized.'),
      function (array $item, $ui): array {
        return $this->buildFragmentationIssueItem($item, $ui);
      }
    );
  }

  /**
   * Builds a single fragmentation issue item for the issue list.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The formatted issue item.
   */
  private function buildFragmentationIssueItem(array $item, $ui): array {
    $details = $item['details'] ?? [];
    $dataFree = $details['data_free'] ?? 0;
    $description = $this->ui->explanation([
      [
        'label' => $this->t('Details:'),
        'text' => $this->t('@size, @fragmentation% fragmented, @reclaimable MB reclaimable', [
          '@size' => $details['size_display'] ?? '',
          '@fragmentation' => $details['fragmentation'] ?? 0,
          '@reclaimable' => number_format($dataFree / 1024 / 1024, 2),
        ]),
      ],
      'problem' => $this->t('Fragmented tables have significant unused space within their tablespace files, which wastes disk space and can degrade query performance. This typically happens after bulk deletes or frequent updates.'),
      'solution' => $this->t('Rebuild the table to reclaim space:'),
      ['code' => 'ALTER TABLE table_name FORCE;'],
      'text' => $this->t('This is equivalent to <code>OPTIMIZE TABLE</code> for InnoDB and uses online DDL, allowing concurrent reads and writes during the rebuild.'),
      'note' => $this->t('For very large tables (>1 GB), consider running during low-traffic periods or using <code>pt-online-schema-change</code> from Percona Toolkit for zero-downtime rebuilds.'),
    ]);

    return [
      'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
      'code' => $item['code'] ?? 'TABLE_FRAGMENTED',
      'file' => $details['table'] ?? '',
      'label' => $item['message'] ?? '',
      'description' => $description,
      'tags' => ['performance', 'storage', 'optimization'],
    ];
  }

  /**
   * Builds the deleted field tables section content.
   *
   * @param array<string, mixed> $files
   *   File data keyed by section name.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildDeletedTablesContent(array $files): array {
    $deletedData = $files['deleted_tables'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $deletedData['results'] ?? [],
      (string) $this->t('No deleted or orphaned field tables found. The database is clean of orphaned field data.'),
      function (array $item, $ui): array {
        return $this->buildDeletedTableIssueItem($item, $ui);
      }
    );
  }

  /**
   * Builds a single deleted field table issue item for the issue list.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The formatted issue item.
   */
  private function buildDeletedTableIssueItem(array $item, $ui): array {
    $details = $item['details'] ?? [];
    $rows = $details['rows'] ?? 0;
    $detailsSection = [
      'label' => $this->t('Details:'),
      'text' => $this->formatPlural((int) $rows, '1 row, @size (@size_mb MB)', '@rows rows, @size (@size_mb MB)', [
        '@rows' => number_format($rows),
        '@size' => $details['size_display'] ?? '',
        '@size_mb' => $details['size_mb'] ?? 0,
      ]),
    ];
    $fixParts = ($item['code'] ?? '') === 'ORPHANED_FIELD_TABLE' ? $this->getOrphanedTableFixParts() : $this->getDeletedTableFixParts();
    $description = $this->ui->explanation(array_merge([$detailsSection], $fixParts));

    return [
      'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
      'code' => $item['code'] ?? 'DELETED_FIELD_TABLE',
      'file' => $details['table'] ?? '',
      'label' => $item['message'] ?? '',
      'description' => $description,
      'tags' => ['maintenance', 'storage', 'cleanup'],
    ];
  }

  /**
   * Returns the explanation parts for deleted field table issues.
   *
   * @return array<int|string, mixed>
   *   The explanation parts.
   */
  private function getDeletedTableFixParts(): array {
    return [
      'problem' => $this->t('When a field is deleted in Drupal, the data tables are not immediately removed from the database. Instead, they are renamed with a <code>field_deleted_</code> prefix and scheduled for cleanup by cron. If cron fails to complete this cleanup, these tables remain indefinitely, wasting disk space and adding clutter.'),
      [
        'label' => $this->t('Important:'),
        'text' => $this->t('Do <strong>NOT</strong> delete these tables directly. First analyze their content to understand:'),
      ],
      [
        'items' => [
          $this->t('Which field and entity type the data belonged to.'),
          $this->t('Whether the data might still be needed for migration or recovery.'),
          $this->t('Why the automatic cron cleanup did not complete.'),
        ],
      ],
      [
        'label' => $this->t('Recommended steps:'),
        'items' => [
          $this->t('Run <code>drush cron</code> to trigger pending field cleanup.'),
          $this->t('Check <code>drush field:info</code> for fields in a "deleted" state.'),
          $this->t('If cron does not clean them up, inspect the <code>key_value</code> table for orphaned field storage definitions.'),
          $this->t('Back up the tables before removing them manually.'),
          $this->t('After confirming the data is not needed, drop the tables: <code>DROP TABLE table_name;</code>'),
        ],
      ],
    ];
  }

  /**
   * Returns the explanation parts for orphaned field table issues.
   *
   * @return array<int|string, mixed>
   *   The explanation parts.
   */
  private function getOrphanedTableFixParts(): array {
    return [
      'problem' => $this->t('Drupal stores multiple-value and configurable fields in dedicated tables named after the entity type and the field (for example <code>node__field_tags</code> and <code>node_revision__field_tags</code>, or <code>node__HASH</code> and <code>node_r__HASH</code> for long names). This table follows that naming, but no installed field uses it. It is usually left behind when a field or module was removed without the field system, for example by a failed update or a manual change, and it only wastes disk space.'),
      [
        'label' => $this->t('Important:'),
        'text' => $this->t('The audit only reports these tables, it never changes the database. Do <strong>NOT</strong> delete them before checking their content.'),
      ],
      [
        'label' => $this->t('Recommended steps:'),
        'items' => [
          $this->t('Run <code>drush updb</code> and <code>drush entity:updates</code> to make sure no field definition is pending installation.'),
          $this->t('Look at the table content (its <code>bundle</code> and value columns) to identify the field it belonged to.'),
          $this->t('Back up the table before removing it.'),
          $this->t('After confirming the data is not needed, drop the table: <code>DROP TABLE table_name;</code>'),
        ],
      ],
    ];
  }

  /**
   * Builds the explanation for a fix stored in the analysis results.
   *
   * Stored fixes are explanation parts holding plain strings (they are saved
   * and exported as JSON). Translated texts may hold inline markup, so they
   * are rendered as admin-filtered markup; code examples stay plain text.
   * Results stored before fixes were saved as parts hold an HTML string.
   *
   * @param array<int|string, mixed>|string $fix
   *   The stored fix.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function buildFixExplanation(array|string $fix): array {
    if (is_string($fix)) {
      return ['#markup' => $fix];
    }
    $markup = fn(mixed $text): mixed => is_string($text) ? $this->ui->adminMarkup($text) : $text;
    foreach ($fix as $key => $part) {
      if (is_int($key) && is_array($part)) {
        if (isset($part['text'])) {
          $fix[$key]['text'] = $markup($part['text']);
        }
        if (isset($part['items']) && is_array($part['items'])) {
          $fix[$key]['items'] = array_map($markup, $part['items']);
        }
      }
      elseif ($key !== 'example' && $key !== 'details') {
        $fix[$key] = is_array($part) ? array_map($markup, $part) : $markup($part);
      }
    }
    return $this->ui->explanation($fix);
  }

  /**
   * Builds the table inventory section content (informational).
   *
   * @param array<string, mixed> $files
   *   File data keyed by section name.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildTableInventoryContent(array $files): array {
    $inventoryData = $files['table_inventory'] ?? [];
    $tables = $inventoryData['tables'] ?? [];

    if (empty($tables)) {
      return ['#markup' => '<p>' . $this->t('No tables found in database.') . '</p>'];
    }

    $summaryText = $this->buildInventorySummaryText($inventoryData);
    $headers = $this->buildInventoryHeaders();
    $rows = array_map(fn(array $table): array => $this->buildTableInventoryRow($table), $tables);

    return $this->buildInventoryRenderArray($summaryText, $headers, $rows);
  }

  /**
   * Builds the summary text for the table inventory section.
   *
   * @param array<string, mixed> $inventoryData
   *   The inventory data array.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The summary text.
   */
  private function buildInventorySummaryText(array $inventoryData): TranslatableMarkup {
    $totals = $inventoryData['totals'] ?? [];
    $thresholds = $inventoryData['thresholds'] ?? [];

    return $this->t('Database contains @count tables totaling @size (@rows rows). Threshold: @threshold MB per table, @db_threshold MB total.', [
      '@count' => $totals['total_tables'] ?? 0,
      '@size' => $totals['total_size_display'] ?? 'N/A',
      '@rows' => number_format($totals['total_rows'] ?? 0),
      '@threshold' => $thresholds['table_size_mb'] ?? 100,
      '@db_threshold' => $thresholds['database_size_mb'] ?? 1000,
    ]);
  }

  /**
   * Builds the table headers for the inventory table.
   *
   * @return array<int, array<string, mixed>>
   *   The table headers array.
   */
  private function buildInventoryHeaders(): array {
    return [
      $this->ui->header((string) $this->t('Table Name')),
      $this->ui->header((string) $this->t('Rows'), 'right'),
      $this->ui->header((string) $this->t('PK'), 'center'),
      $this->ui->header((string) $this->t('Size'), 'right'),
      $this->ui->header((string) $this->t('% of Limit'), 'right'),
      $this->ui->header((string) $this->t('Frag.'), 'right'),
    ];
  }

  /**
   * Builds the render array for the inventory section.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $summaryText
   *   The summary text.
   * @param array<int, array<string, mixed>> $headers
   *   The table headers.
   * @param array<int, array<string, mixed>> $rows
   *   The table rows.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function buildInventoryRenderArray(TranslatableMarkup $summaryText, array $headers, array $rows): array {
    return [
      '#type' => 'container',
      'info' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['audit-info-text']],
        '#value' => '<em>' . $this->t('This section is informational only and does not affect the audit score.') . '</em>',
      ],
      'summary' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $summaryText,
      ],
      'table' => $this->ui->table($headers, $rows, [
        'empty' => (string) $this->t('No tables found.'),
      ]),
    ];
  }

  /**
   * Builds a single table row for the table inventory.
   *
   * @param array<string, mixed> $table
   *   The table data array.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildTableInventoryRow(array $table): array {
    $nameContent = $table['name'];
    if (!empty($table['is_problematic']) && !empty($table['problem_reason'])) {
      $nameContent = $this->ui->itemName($table['name'], $table['problem_reason']);
    }

    $percentage = $table['percentage_of_threshold'] ?? 0;
    $percentStatus = $this->determineThresholdStatus($percentage);

    $pkIcon = $table['has_primary_key'] ? $this->ui->icon('check') : $this->ui->icon('cross');

    $fragmentation = $table['fragmentation'] ?? 0;
    $fragStatus = !empty($table['is_fragmented']) ? 'warning' : 'success';
    $fragDisplay = $fragmentation > 0 ? $fragmentation . '%' : '-';

    $rowSeverity = $this->determineTableRowSeverity($table);

    return $this->ui->row([
      $this->ui->cell($nameContent),
      $this->ui->cell(number_format($table['rows']), ['align' => 'right']),
      $this->ui->cell($pkIcon, ['align' => 'center']),
      $this->ui->cell($table['size_display'], ['align' => 'right']),
      $this->ui->cell($percentage . '%', ['align' => 'right', 'status' => $percentStatus]),
      $this->ui->cell($fragDisplay, ['align' => 'right', 'status' => $fragStatus]),
    ], $rowSeverity);
  }

  /**
   * Determines the status based on percentage of threshold.
   *
   * @param int|float $percentage
   *   The percentage of the threshold.
   *
   * @return string
   *   The status string: 'error', 'warning', or 'success'.
   */
  private function determineThresholdStatus(int|float $percentage): string {
    if ($percentage >= 100) {
      return 'error';
    }
    if ($percentage >= 80) {
      return 'warning';
    }
    return 'success';
  }

  /**
   * Determines the severity level for a table row.
   *
   * @param array<string, mixed> $table
   *   The table data array.
   *
   * @return string|null
   *   The severity level or NULL for no issues.
   */
  private function determineTableRowSeverity(array $table): ?string {
    if (!empty($table['is_deleted_field_table'])) {
      return 'error';
    }
    $status = $table['status'] ?? '';
    if ($status === 'error' || $status === 'warning') {
      return $status;
    }
    return NULL;
  }

  /**
   * Gets cache system status.
   *
   * @return array<string, bool>
   *   Cache status with keys has_redis, has_memcache, has_external_cache.
   */
  protected function getCacheStatus(): array {
    $hasRedis = $this->moduleHandler->moduleExists('redis');
    $hasMemcache = $this->moduleHandler->moduleExists('memcache');

    return [
      'has_redis' => $hasRedis,
      'has_memcache' => $hasMemcache,
      'has_external_cache' => $hasRedis || $hasMemcache,
    ];
  }

  /**
   * Gets logging system status.
   *
   * @return array<string, bool>
   *   Logging status with keys has_syslog, has_dblog, logs_to_database.
   */
  protected function getLoggingStatus(): array {
    $hasSyslog = $this->moduleHandler->moduleExists('syslog');
    $hasDblog = $this->moduleHandler->moduleExists('dblog');

    return [
      'has_syslog' => $hasSyslog,
      'has_dblog' => $hasDblog,
      'logs_to_database' => $hasDblog && !$hasSyslog,
    ];
  }

  /**
   * Gets table information from database (single query).
   *
   * @return array<int, array<string, mixed>>|null
   *   List of table info arrays, or NULL when the database is not MySQL or
   *   MariaDB, the only ones whose information_schema this query reads, or
   *   the query fails.
   */
  protected function getTableInfo(): ?array {
    if ($this->database->databaseType() !== 'mysql') {
      return NULL;
    }

    try {
      return $this->queryTableInfo();
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to query table information: @message', [
        '@message' => $e->getMessage(),
      ]);
    }

    return NULL;
  }

  /**
   * Executes the table information query and processes results.
   *
   * Only the tables of this site are listed: a shared database can hold the
   * tables of other sites or applications, told apart by the table prefix.
   *
   * @return array<int, array<string, mixed>>
   *   The processed table information, with table names without the
   *   connection prefix.
   *
   * @throws \Exception
   *   When the database query fails.
   */
  private function queryTableInfo(): array {
    $tables = [];
    $dbName = $this->database->getConnectionOptions()['database'] ?? '';
    $prefix = $this->database->getPrefix();

    $query = "SELECT
      t.table_name AS `name`,
      COALESCE(t.engine, 'UNKNOWN') AS `engine`,
      COALESCE(t.data_length, 0) + COALESCE(t.index_length, 0) AS `size`,
      COALESCE(t.data_length, 0) AS `data_length`,
      COALESCE(t.table_rows, 0) AS `row_count`,
      COALESCE(t.data_free, 0) AS `data_free`,
      CASE WHEN pk.constraint_name IS NOT NULL THEN 1 ELSE 0 END AS `has_primary_key`
      FROM information_schema.tables t
      LEFT JOIN information_schema.table_constraints pk
        ON t.table_schema = pk.table_schema
        AND t.table_name = pk.table_name
        AND pk.constraint_type = 'PRIMARY KEY'
      WHERE t.table_schema = :database
        AND t.table_name LIKE :prefix
        AND t.table_type = 'BASE TABLE'
      ORDER BY `size` DESC";

    $result = $this->database->query($query, [
      ':database' => $dbName,
      ':prefix' => $this->database->escapeLike($prefix) . '%',
    ]);

    if (!is_iterable($result)) {
      return [];
    }

    foreach ($result as $row) {
      $row->name = substr((string) $row->name, strlen($prefix));
      $tables[] = $this->buildTableInfoRow($row);
    }

    return $tables;
  }

  /**
   * Builds a single table info array from a database row.
   *
   * @param object{name: string, engine: string, size: int, data_length: int, row_count: int, data_free: int, has_primary_key: int} $row
   *   The database result row.
   *
   * @return array<string, mixed>
   *   The table info array.
   */
  private function buildTableInfoRow(object $row): array {
    $size = (int) ($row->size ?? 0);
    $dataFree = (int) ($row->data_free ?? 0);
    $dataLength = (int) ($row->data_length ?? 0);
    $engine = (string) ($row->engine ?? 'UNKNOWN');

    return [
      'name' => $row->name,
      'engine' => $engine,
      'size' => $size,
      'rows' => (int) ($row->row_count ?? 0),
      'has_primary_key' => (bool) $row->has_primary_key,
      'data_free' => $dataFree,
      'fragmentation' => $this->calculateTableFragmentation($engine, $size, $dataFree, $dataLength),
    ];
  }

  /**
   * Calculates meaningful fragmentation for a table.
   *
   * For InnoDB tables, the data_free value from information_schema represents
   * pre-allocated space within the tablespace file (.ibd), NOT actual
   * fragmentation. InnoDB pre-allocates space in extents (typically 1-4 MB)
   * for write optimization, which is normal and desirable behavior.
   *
   * This method applies engine-aware logic:
   * - InnoDB: Requires both significant absolute free space (>10 MB) AND the
   *   table must have meaningful data (>10 MB) to avoid false positives on
   *   small tables with normal extent pre-allocation.
   * - MyISAM: Uses data_free directly as it accurately represents deleted
   *   row space.
   * - Other engines: Falls back to a conservative calculation.
   *
   * @param string $engine
   *   The storage engine (InnoDB, MyISAM, etc.).
   * @param int $size
   *   Total data + index size in bytes.
   * @param int $dataFree
   *   Free space within the tablespace in bytes.
   * @param int $dataLength
   *   Data length in bytes (without indexes).
   *
   * @return float
   *   Fragmentation percentage (0-100), or 0.0 if not applicable.
   */
  protected function calculateTableFragmentation(
    string $engine,
    int $size,
    int $dataFree,
    int $dataLength,
  ): float {
    if ($dataFree <= 0) {
      return 0.0;
    }

    $totalAllocated = $size + $dataFree;
    if ($totalAllocated <= 0) {
      return 0.0;
    }

    $engineUpper = strtoupper($engine);

    if ($engineUpper === 'INNODB') {
      // InnoDB pre-allocates extents (1-4 MB) for write performance.
      // Only flag as fragmented when:
      // 1. The table has meaningful data (>10 MB) to avoid flagging small
      //    tables that naturally have pre-allocated extents.
      // 2. The free space is significant in absolute terms (>10 MB) to
      //    ensure the reclaimable space is worth the optimization effort.
      // 3. The free space ratio exceeds 30% of total allocated space,
      //    which is well above normal InnoDB extent pre-allocation.
      $minDataSize = 10 * 1024 * 1024;
      $minFreeSpace = 10 * 1024 * 1024;
      $minFreeRatio = 0.30;

      if ($size < $minDataSize || $dataFree < $minFreeSpace) {
        return 0.0;
      }

      $freeRatio = $dataFree / $totalAllocated;
      if ($freeRatio < $minFreeRatio) {
        return 0.0;
      }

      return round($freeRatio * 100, 1);
    }

    if ($engineUpper === 'MYISAM') {
      // MyISAM data_free accurately represents deleted row space.
      // Use a lower threshold since this is real fragmentation.
      if ($dataLength <= 0) {
        return 0.0;
      }
      $fragmentation = ($dataFree / $totalAllocated) * 100;
      return round($fragmentation, 1);
    }

    // For other engines, use a conservative calculation.
    $fragmentation = ($dataFree / $totalAllocated) * 100;
    return round($fragmentation, 1);
  }

  /**
   * Builds enriched table data from raw table info.
   *
   * @param array<int, array<string, mixed>> $tables
   *   Raw table info from the database.
   * @param int $tableThreshold
   *   Table size threshold in MB.
   * @param array<string, mixed> $cacheStatus
   *   Cache system status.
   * @param bool $ignoreCacheBackend
   *   Whether to ignore cache backend warnings.
   * @param bool $ignoreDblog
   *   Whether to ignore dblog warnings.
   *
   * @return array<int, array<string, mixed>>
   *   Enriched table data.
   */
  protected function buildTableData(array $tables, int $tableThreshold, array $cacheStatus, bool $ignoreCacheBackend = FALSE, bool $ignoreDblog = FALSE): array {
    $tableData = [];

    $orphanedFieldTables = $this->findOrphanedFieldTables(array_column($tables, 'name'));
    foreach ($tables as $table) {
      $data = $this->buildSingleTableData($table, $tableThreshold, $cacheStatus, $ignoreCacheBackend, $ignoreDblog);
      $data['is_orphaned_field_table'] = isset($orphanedFieldTables[$table['name']]);
      $tableData[] = $data;
    }

    return $tableData;
  }

  /**
   * Builds enriched data for a single table.
   *
   * @param array<string, mixed> $table
   *   The raw table info.
   * @param int $tableThreshold
   *   The table size threshold in MB.
   * @param array<string, mixed> $cacheStatus
   *   The cache status array.
   * @param bool $ignoreCacheBackend
   *   Whether cache backend warnings are ignored.
   * @param bool $ignoreDblog
   *   Whether dblog warnings are ignored.
   *
   * @return array<string, mixed>
   *   The enriched table data.
   */
  private function buildSingleTableData(array $table, int $tableThreshold, array $cacheStatus, bool $ignoreCacheBackend, bool $ignoreDblog): array {
    $sizeMb = $table['size'] / 1024 / 1024;
    $isCacheTable = str_starts_with($table['name'], 'cache_');
    $isDeletedFieldTable = $this->isDeletedFieldTable($table['name']);
    $percentageOfThreshold = $tableThreshold > 0 ? ($sizeMb / $tableThreshold) * 100 : 0;
    $fragmentation = $table['fragmentation'] ?? 0;
    $isFragmented = $fragmentation > 0;

    $problemInfo = $this->resolveTableProblemInfo($table['name'], $isCacheTable, $isDeletedFieldTable, $isFragmented, $fragmentation, $cacheStatus, $ignoreCacheBackend, $ignoreDblog);

    $status = $this->determineTableStatus(
      $table['has_primary_key'],
      $percentageOfThreshold,
      $problemInfo['severity'] ?? 'ok',
      $isFragmented
    );

    return [
      'name' => $table['name'],
      'engine' => $table['engine'] ?? 'UNKNOWN',
      'rows' => $table['rows'],
      'has_primary_key' => $table['has_primary_key'],
      'size_bytes' => $table['size'],
      'size_mb' => round($sizeMb, 2),
      'size_display' => $this->formatSize($table['size']),
      'percentage_of_threshold' => round($percentageOfThreshold, 1),
      'status' => $status,
      'is_problematic' => $problemInfo['is_problematic'],
      'is_cache_table' => $isCacheTable,
      'is_deleted_field_table' => $isDeletedFieldTable,
      'cache_bin_type' => $problemInfo['cache_bin_type'] ?? NULL,
      'problem_reason' => $problemInfo['reason'],
      'data_free' => $table['data_free'] ?? 0,
      'fragmentation' => $fragmentation,
      'is_fragmented' => $isFragmented,
    ];
  }

  /**
   * Resolves the problem info for a table, including overrides.
   *
   * Applies overrides for deleted field tables and fragmented tables
   * on top of the base problem info.
   *
   * @param string $tableName
   *   The table name.
   * @param bool $isCacheTable
   *   Whether this is a cache table.
   * @param bool $isDeletedFieldTable
   *   Whether this is a deleted field table.
   * @param bool $isFragmented
   *   Whether this table is fragmented.
   * @param float $fragmentation
   *   The fragmentation percentage.
   * @param array<string, mixed> $cacheStatus
   *   The cache status array.
   * @param bool $ignoreCacheBackend
   *   Whether cache backend warnings are ignored.
   * @param bool $ignoreDblog
   *   Whether dblog warnings are ignored.
   *
   * @return array<string, mixed>
   *   The resolved problem info.
   */
  private function resolveTableProblemInfo(string $tableName, bool $isCacheTable, bool $isDeletedFieldTable, bool $isFragmented, float $fragmentation, array $cacheStatus, bool $ignoreCacheBackend, bool $ignoreDblog): array {
    if ($isDeletedFieldTable) {
      return [
        'is_problematic' => TRUE,
        'reason' => (string) $this->t('Deleted field table - review content and remove if no longer needed'),
        'severity' => 'warning',
      ];
    }

    $problemInfo = $this->getTableProblemInfo($tableName, $isCacheTable, $cacheStatus, $ignoreCacheBackend, $ignoreDblog);

    if ($isFragmented && !$problemInfo['is_problematic']) {
      $problemInfo['is_problematic'] = TRUE;
      $problemInfo['reason'] = $this->plainText($this->t('Table is @percent% fragmented - run ALTER TABLE ... FORCE', [
        '@percent' => $fragmentation,
      ]));
      $problemInfo['severity'] = 'warning';
    }

    return $problemInfo;
  }

  /**
   * Checks if a table name indicates a deleted Drupal field.
   *
   * When fields are deleted in Drupal, their data and revision tables are
   * renamed with a 'field_deleted_data_' or 'field_deleted_revision_' prefix.
   * These tables should eventually be cleaned up by cron.
   *
   * @param string $tableName
   *   The database table name.
   *
   * @return bool
   *   TRUE if this is a deleted field table.
   */
  protected function isDeletedFieldTable(string $tableName): bool {
    return str_starts_with($tableName, 'field_deleted_');
  }

  /**
   * Finds the field tables that no installed field storage uses.
   *
   * SQL content entity types store multiple-value and configurable fields in
   * dedicated tables: {entity_type}__{field} and
   * {entity_type}_revision__{field}, or {entity_type}__{hash} and
   * {entity_type}_r__{hash} for long names. A table named like that which
   * belongs to no installed field storage was left behind.
   *
   * @param array<int, string> $tableNames
   *   The table names of this site, without the connection prefix.
   *
   * @return array<string, true>
   *   The orphaned table names as keys.
   */
  protected function findOrphanedFieldTables(array $tableNames): array {
    $fieldTables = $this->getFieldTableNames();
    if ($fieldTables['entity_types'] === []) {
      return [];
    }

    $pattern = '/^(' . implode('|', array_map(fn(string $id): string => preg_quote($id, '/'), $fieldTables['entity_types'])) . ')(__|_revision__|_r__)./';
    $orphaned = [];
    foreach ($tableNames as $tableName) {
      if (preg_match($pattern, $tableName) && !isset($fieldTables['tables'][$tableName])) {
        $orphaned[$tableName] = TRUE;
      }
    }
    return $orphaned;
  }

  /**
   * Lists the dedicated field tables of the installed SQL entity types.
   *
   * The tables follow the last installed definitions, not the ones in code,
   * which may differ until pending entity updates are applied.
   *
   * @return array{entity_types: list<string>, tables: array<string, true>}
   *   The checked entity type IDs, and the table names they use (without the
   *   connection prefix) as keys.
   */
  protected function getFieldTableNames(): array {
    $entityTypes = [];
    $tables = [];
    if (!isset($this->entityTypeManager, $this->lastInstalledSchemaRepository)) {
      return ['entity_types' => $entityTypes, 'tables' => $tables];
    }

    foreach ($this->entityTypeManager->getDefinitions() as $entityTypeId => $entityType) {
      if (!$entityType instanceof ContentEntityTypeInterface) {
        continue;
      }
      try {
        $storage = $this->entityTypeManager->getStorage($entityTypeId);
        if (!$storage instanceof SqlEntityStorageInterface) {
          continue;
        }
        $definitions = $this->lastInstalledSchemaRepository->getLastInstalledFieldStorageDefinitions($entityTypeId);
        $tableMapping = $storage->getTableMapping($definitions);
        if (!$tableMapping instanceof DefaultTableMapping) {
          continue;
        }
        foreach ($definitions as $definition) {
          if (!$tableMapping->requiresDedicatedTableStorage($definition)) {
            continue;
          }
          $tables[$tableMapping->getDedicatedDataTableName($definition)] = TRUE;
          $tables[$tableMapping->getDedicatedRevisionTableName($definition)] = TRUE;
        }
      }
      catch (\Throwable) {
        // An entity type whose tables cannot be listed is not checked.
        continue;
      }
      $entityTypes[] = $entityTypeId;
    }

    return ['entity_types' => $entityTypes, 'tables' => $tables];
  }

  /**
   * Gets problem information for a table.
   *
   * @param string $tableName
   *   The table name.
   * @param bool $isCacheTable
   *   Whether this is a cache table.
   * @param array<string, mixed> $cacheStatus
   *   Cache system status.
   * @param bool $ignoreCacheBackend
   *   Whether to ignore cache backend warnings.
   * @param bool $ignoreDblog
   *   Whether to ignore dblog warnings.
   *
   * @return array<string, mixed>
   *   Problem info with keys is_problematic, reason, severity.
   */
  protected function getTableProblemInfo(string $tableName, bool $isCacheTable, array $cacheStatus, bool $ignoreCacheBackend = FALSE, bool $ignoreDblog = FALSE): array {
    if ($isCacheTable) {
      return $this->getCacheBinProblemInfo($tableName, $cacheStatus, $ignoreCacheBackend);
    }

    if ($tableName === 'watchdog') {
      return $this->getWatchdogProblemInfo($ignoreDblog);
    }

    return ['is_problematic' => FALSE, 'reason' => '', 'severity' => 'ok'];
  }

  /**
   * Gets problem information for the watchdog table.
   *
   * @param bool $ignoreDblog
   *   Whether to ignore dblog warnings.
   *
   * @return array<string, mixed>
   *   Problem info with keys is_problematic, reason, severity.
   */
  protected function getWatchdogProblemInfo(bool $ignoreDblog = FALSE): array {
    if ($ignoreDblog) {
      return [
        'is_problematic' => FALSE,
        'reason' => (string) $this->t('Database logging warnings ignored by configuration'),
        'severity' => 'ok',
      ];
    }

    $hasSyslog = $this->moduleHandler->moduleExists('syslog');

    if ($hasSyslog) {
      return [
        'is_problematic' => FALSE,
        'reason' => (string) $this->t('Syslog module is enabled'),
        'severity' => 'ok',
      ];
    }

    return [
      'is_problematic' => TRUE,
      'reason' => (string) $this->t('Constant write operations - consider enabling syslog module'),
      'severity' => 'warning',
    ];
  }

  /**
   * Gets problem information for a cache bin.
   *
   * @param string $tableName
   *   The cache table name.
   * @param array<string, mixed> $cacheStatus
   *   Cache system status.
   * @param bool $ignoreCacheBackend
   *   Whether to ignore cache backend warnings.
   *
   * @return array<string, mixed>
   *   Problem info with keys is_problematic, reason, cache_bin_type, severity.
   */
  protected function getCacheBinProblemInfo(string $tableName, array $cacheStatus, bool $ignoreCacheBackend = FALSE): array {
    if (in_array($tableName, self::CACHE_BINS_DATABASE_ONLY, TRUE)) {
      return [
        'is_problematic' => FALSE,
        'reason' => (string) $this->t('Correctly in database (form state, CSRF tokens)'),
        'cache_bin_type' => 'database_only',
        'severity' => 'ok',
      ];
    }

    $binType = $this->resolveCacheBinType($tableName);

    if ($ignoreCacheBackend) {
      return [
        'is_problematic' => FALSE,
        'reason' => (string) $this->t('Cache backend warnings ignored by configuration'),
        'cache_bin_type' => $binType,
        'severity' => 'ok',
      ];
    }

    return match ($binType) {
      'chainedfast' => $this->getChainedFastBinProblem($cacheStatus['has_external_cache']),
      'external_recommended' => $this->getExternalRecommendedBinProblem($cacheStatus['has_external_cache']),
      default => $this->getOtherBinProblem($cacheStatus['has_external_cache']),
    };
  }

  /**
   * Resolves the cache bin type for a table name.
   *
   * @param string $tableName
   *   The cache table name.
   *
   * @return string
   *   The bin type: 'chainedfast', 'external_recommended', or 'other'.
   */
  private function resolveCacheBinType(string $tableName): string {
    if (in_array($tableName, self::CACHE_BINS_CHAINEDFAST, TRUE)) {
      return 'chainedfast';
    }
    if (in_array($tableName, self::CACHE_BINS_EXTERNAL_RECOMMENDED, TRUE)) {
      return 'external_recommended';
    }
    return 'other';
  }

  /**
   * Gets problem info for a chained-fast cache bin.
   *
   * @param bool $hasExternalCache
   *   Whether an external cache backend is available.
   *
   * @return array<string, mixed>
   *   The problem info array.
   */
  private function getChainedFastBinProblem(bool $hasExternalCache): array {
    $reason = $hasExternalCache
      ? (string) $this->t('Should use ChainedFastBackend (APCu + Redis), not direct Redis')
      : (string) $this->t('High-read bin - consider ChainedFastBackend with APCu');

    return [
      'is_problematic' => TRUE,
      'reason' => $reason,
      'cache_bin_type' => 'chainedfast',
      'severity' => $hasExternalCache ? 'warning' : 'info',
    ];
  }

  /**
   * Gets problem info for an external-recommended cache bin.
   *
   * @param bool $hasExternalCache
   *   Whether an external cache backend is available.
   *
   * @return array<string, mixed>
   *   The problem info array.
   */
  private function getExternalRecommendedBinProblem(bool $hasExternalCache): array {
    $reason = $hasExternalCache
      ? (string) $this->t('Should be in Redis/Memcache, not database')
      : (string) $this->t('High-volume bin - Redis/Memcache recommended');

    return [
      'is_problematic' => TRUE,
      'reason' => $reason,
      'cache_bin_type' => 'external_recommended',
      'severity' => 'warning',
    ];
  }

  /**
   * Gets problem info for other cache bins.
   *
   * @param bool $hasExternalCache
   *   Whether an external cache backend is available.
   *
   * @return array<string, mixed>
   *   The problem info array.
   */
  private function getOtherBinProblem(bool $hasExternalCache): array {
    $reason = $hasExternalCache
      ? (string) $this->t('Cache table still in database with Redis enabled')
      : (string) $this->t('Cache in database - consider Redis/Memcache');

    return [
      'is_problematic' => TRUE,
      'reason' => $reason,
      'cache_bin_type' => 'other',
      'severity' => 'info',
    ];
  }

  /**
   * Analyzes cache bins from table data.
   *
   * @param array<int, array<string, mixed>> $tableData
   *   Processed table data.
   * @param array<string, mixed> $cacheStatus
   *   Cache system status.
   *
   * @return array<string, mixed>
   *   Cache bin analysis results.
   */
  protected function analyzeCacheBins(array $tableData, array $cacheStatus): array {
    $analysis = [
      'total_cache_tables' => 0,
      'total_cache_size' => 0,
      'bins_in_database' => [],
      'bins_correctly_configured' => [],
      'bins_misconfigured' => [],
      'chainedfast_bins_in_db' => 0,
      'external_recommended_bins_in_db' => 0,
    ];

    foreach ($tableData as $table) {
      if (!$table['is_cache_table']) {
        continue;
      }

      $analysis['total_cache_tables']++;
      $analysis['total_cache_size'] += $table['size_bytes'];
      $analysis['bins_in_database'][] = $table['name'];

      $this->categorizeCacheBin($analysis, $table, $cacheStatus['has_external_cache']);
    }

    return $analysis;
  }

  /**
   * Categorizes a single cache bin into the analysis buckets.
   *
   * @param array<string, mixed> &$analysis
   *   The analysis array to update (passed by reference).
   * @param array<string, mixed> $table
   *   The enriched table data.
   * @param bool $hasExternalCache
   *   Whether an external cache backend is available.
   */
  private function categorizeCacheBin(array &$analysis, array $table, bool $hasExternalCache): void {
    $binType = $table['cache_bin_type'] ?? 'other';

    if ($binType === 'database_only') {
      $analysis['bins_correctly_configured'][] = $table['name'];
      return;
    }

    if ($binType === 'chainedfast' && $table['rows'] > 0) {
      $analysis['chainedfast_bins_in_db']++;
      if ($hasExternalCache) {
        $analysis['bins_misconfigured'][] = $table['name'];
      }
      return;
    }

    if ($binType === 'external_recommended' && $table['rows'] > 0) {
      $analysis['external_recommended_bins_in_db']++;
      $analysis['bins_misconfigured'][] = $table['name'];
    }
  }

  /**
   * Determines table status based on various factors.
   */
  protected function determineTableStatus(
    bool $hasPrimaryKey,
    float $percentageOfThreshold,
    string $problemSeverity,
    bool $isFragmented = FALSE,
  ): string {
    if (!$hasPrimaryKey) {
      return 'error';
    }

    if ($percentageOfThreshold >= 100) {
      return 'error';
    }

    if ($percentageOfThreshold >= 80 || $problemSeverity === 'warning' || $isFragmented) {
      return 'warning';
    }

    return 'ok';
  }

  /**
   * Formats bytes to human-readable size.
   */
  protected function formatSize(int $bytes): string {
    $mb = $bytes / 1024 / 1024;
    if ($mb >= 1) {
      return round($mb, 2) . ' MB';
    }

    $kb = $bytes / 1024;
    if ($kb >= 1) {
      return round($kb, 2) . ' KB';
    }

    return $bytes . ' B';
  }

  /**
   * Calculates metrics from table data.
   *
   * @param array<int, array<string, mixed>> $tableData
   *   Processed table data.
   * @param int $databaseThreshold
   *   Database size threshold in MB.
   * @param array<string, mixed> $cacheAnalysis
   *   Cache bin analysis.
   * @param array<string, mixed> $loggingStatus
   *   Logging system status.
   * @param bool $ignoreCacheBackend
   *   Whether to ignore cache backend warnings.
   * @param bool $ignoreDblog
   *   Whether to ignore dblog warnings.
   *
   * @return array<string, mixed>
   *   Calculated metrics.
   */
  protected function calculateMetrics(array $tableData, int $databaseThreshold, array $cacheAnalysis, array $loggingStatus, bool $ignoreCacheBackend = FALSE, bool $ignoreDblog = FALSE): array {
    $metrics = [
      'total_size' => 0,
      'total_mb' => 0,
      'tables_without_pk' => 0,
      'cache_tables_with_data' => $cacheAnalysis['total_cache_tables'],
      'total_cache_size' => $cacheAnalysis['total_cache_size'],
      'oversized_tables' => 0,
      'tables_over_50' => 0,
      'tables_over_90' => 0,
      'fragmented_tables' => 0,
      'deleted_field_tables' => 0,
      'orphaned_field_tables' => 0,
      'total_tables' => count($tableData),
      'errors' => 0,
      'warnings' => 0,
      'misconfigured_cache_bins' => $ignoreCacheBackend ? 0 : count($cacheAnalysis['bins_misconfigured']),
    ];

    foreach ($tableData as $table) {
      $this->accumulateTableMetrics($metrics, $table);
    }

    $this->accumulateGlobalMetrics($metrics, $databaseThreshold, $loggingStatus, $ignoreCacheBackend, $ignoreDblog);

    return $metrics;
  }

  /**
   * Accumulates metrics for a single table.
   *
   * @param array<string, mixed> &$metrics
   *   Metrics array to update (passed by reference).
   * @param array<string, mixed> $table
   *   Single table data.
   */
  private function accumulateTableMetrics(array &$metrics, array $table): void {
    $metrics['total_size'] += $table['size_bytes'];

    if (!$table['has_primary_key']) {
      $metrics['tables_without_pk']++;
      $metrics['errors']++;
    }

    $this->accumulateThresholdMetrics($metrics, $table);

    if (!empty($table['is_fragmented'])) {
      $metrics['fragmented_tables']++;
      $metrics['warnings']++;
    }

    if (!empty($table['is_deleted_field_table'])) {
      $metrics['deleted_field_tables']++;
      $metrics['warnings']++;
    }

    if (!empty($table['is_orphaned_field_table'])) {
      $metrics['orphaned_field_tables']++;
      $metrics['warnings']++;
    }
  }

  /**
   * Accumulates threshold-related metrics for a single table.
   *
   * @param array<string, mixed> &$metrics
   *   Metrics array to update (passed by reference).
   * @param array<string, mixed> $table
   *   Single table data.
   */
  private function accumulateThresholdMetrics(array &$metrics, array $table): void {
    if ($table['percentage_of_threshold'] >= 100) {
      $metrics['tables_over_90']++;
      if ($table['has_primary_key']) {
        $metrics['oversized_tables']++;
        $metrics['errors']++;
      }
    }
    elseif ($table['percentage_of_threshold'] >= 80) {
      $metrics['tables_over_50']++;
      $metrics['warnings']++;
    }
  }

  /**
   * Accumulates global (non-per-table) metrics.
   *
   * @param array<string, mixed> &$metrics
   *   Metrics array to update (passed by reference).
   * @param int $databaseThreshold
   *   Database size threshold in MB.
   * @param array<string, mixed> $loggingStatus
   *   Logging system status.
   * @param bool $ignoreCacheBackend
   *   Whether to ignore cache backend warnings.
   * @param bool $ignoreDblog
   *   Whether to ignore dblog warnings.
   */
  private function accumulateGlobalMetrics(array &$metrics, int $databaseThreshold, array $loggingStatus, bool $ignoreCacheBackend, bool $ignoreDblog): void {
    if (!$ignoreCacheBackend) {
      $metrics['warnings'] += $metrics['misconfigured_cache_bins'];
    }

    if ($loggingStatus['logs_to_database'] && !$ignoreDblog) {
      $metrics['warnings']++;
    }

    $metrics['total_mb'] = round($metrics['total_size'] / 1024 / 1024, 2);
    $dbPercentage = $databaseThreshold > 0 ? ($metrics['total_mb'] / $databaseThreshold) * 100 : 0;

    if ($dbPercentage >= 90) {
      $metrics['errors']++;
    }
    elseif ($dbPercentage >= 50) {
      $metrics['warnings']++;
    }
  }

  /**
   * Calculates scores for all factors.
   *
   * @param array<string, mixed> $metrics
   *   Calculated metrics.
   * @param int $databaseThreshold
   *   Database size threshold in MB.
   * @param array<string, mixed> $cacheStatus
   *   Cache system status.
   * @param array<string, mixed> $cacheAnalysis
   *   Cache bin analysis.
   * @param array<string, mixed> $loggingStatus
   *   Logging system status.
   * @param bool $ignoreCacheBackend
   *   Whether to ignore cache backend warnings.
   * @param bool $ignoreDblog
   *   Whether to ignore dblog warnings.
   *
   * @return array<string, mixed>
   *   Score factors array.
   */
  protected function calculateScores(array $metrics, int $databaseThreshold, array $cacheStatus, array $cacheAnalysis, array $loggingStatus, bool $ignoreCacheBackend = FALSE, bool $ignoreDblog = FALSE): array {
    $fragmentedTables = $metrics['fragmented_tables'] ?? 0;
    $deletedFieldTables = ($metrics['deleted_field_tables'] ?? 0) + ($metrics['orphaned_field_tables'] ?? 0);

    $scores = [
      'database_size' => $this->calculateDatabaseSizeScore($metrics['total_mb'], $databaseThreshold),
      'table_sizes' => $this->calculateTableSizesScore($metrics['tables_over_90'], $metrics['tables_over_50']),
      'primary_keys' => $this->calculatePrimaryKeysScore($metrics['tables_without_pk']),
      'cache_backend' => $this->calculateCacheBackendScore($cacheStatus, $cacheAnalysis, $ignoreCacheBackend),
      'cache_config' => $this->calculateCacheConfigScore($cacheStatus, $cacheAnalysis, $ignoreCacheBackend),
      'logging' => $this->calculateLoggingScore($loggingStatus, $ignoreDblog),
      'fragmentation' => $this->calculateFragmentationScore($fragmentedTables),
      'deleted_tables' => $this->calculateDeletedTablesScore($deletedFieldTables),
    ];

    $fragDescription = $fragmentedTables === 0
      ? (string) $this->t('No fragmented tables detected')
      : $this->plainText($this->t('@count table(s) need OPTIMIZE TABLE', ['@count' => $fragmentedTables]));

    $deletedDescription = $deletedFieldTables === 0
      ? (string) $this->t('No deleted field tables found')
      : $this->plainText($this->t('@count deleted or orphaned field table(s) need review', ['@count' => $deletedFieldTables]));

    return [
      'factors' => [
        'database_size' => [
          'score' => $scores['database_size'],
          'weight' => self::SCORE_WEIGHTS['database_size'],
          'label' => (string) $this->t('Database Size'),
          'description' => (string) $this->t('Total database size vs configured threshold'),
        ],
        'table_sizes' => [
          'score' => $scores['table_sizes'],
          'weight' => self::SCORE_WEIGHTS['table_sizes'],
          'label' => (string) $this->t('Table Sizes'),
          'description' => (string) $this->t('Individual table sizes vs configured threshold'),
        ],
        'primary_keys' => [
          'score' => $scores['primary_keys'],
          'weight' => self::SCORE_WEIGHTS['primary_keys'],
          'label' => (string) $this->t('Primary Keys'),
          'description' => (string) $this->t('All tables should have primary keys'),
        ],
        'cache_backend' => [
          'score' => $scores['cache_backend'],
          'weight' => self::SCORE_WEIGHTS['cache_backend'],
          'label' => (string) $this->t('Cache Backend'),
          'description' => $ignoreCacheBackend
            ? (string) $this->t('Cache backend warnings ignored by configuration')
            : (string) $this->t('External cache (Redis/Memcache) availability'),
        ],
        'cache_config' => [
          'score' => $scores['cache_config'],
          'weight' => self::SCORE_WEIGHTS['cache_config'],
          'label' => (string) $this->t('Cache Configuration'),
          'description' => $ignoreCacheBackend
            ? (string) $this->t('Cache configuration warnings ignored by configuration')
            : (string) $this->t('Cache bins correctly configured per best practices'),
        ],
        'logging' => [
          'score' => $scores['logging'],
          'weight' => self::SCORE_WEIGHTS['logging'],
          'label' => (string) $this->t('Logging'),
          'description' => $ignoreDblog
            ? (string) $this->t('Database logging warnings ignored by configuration')
            : (string) $this->t('Using syslog instead of database logging'),
        ],
        'fragmentation' => [
          'score' => $scores['fragmentation'],
          'weight' => self::SCORE_WEIGHTS['fragmentation'],
          'label' => (string) $this->t('Table Fragmentation'),
          'description' => $fragDescription,
        ],
        'deleted_tables' => [
          'score' => $scores['deleted_tables'],
          'weight' => self::SCORE_WEIGHTS['deleted_tables'],
          'label' => (string) $this->t('Deleted Field Tables'),
          'description' => $deletedDescription,
        ],
      ],
    ];
  }

  /**
   * Calculates database size score.
   */
  protected function calculateDatabaseSizeScore(float $totalMb, int $threshold): int {
    $percentage = $threshold > 0 ? ($totalMb / $threshold) * 100 : 0;

    return match (TRUE) {
      $percentage >= 90 => 0,
      $percentage >= 80 => 25,
      $percentage >= 50 => 50,
      $percentage >= 25 => 75,
      default => 100,
    };
  }

  /**
   * Calculates table sizes score.
   */
  protected function calculateTableSizesScore(int $tablesOver90, int $tablesOver50): int {
    if ($tablesOver90 > 0) {
      return max(0, 100 - ($tablesOver90 * 25) - ($tablesOver50 * 10));
    }

    if ($tablesOver50 > 0) {
      return max(0, 100 - ($tablesOver50 * 15));
    }

    return 100;
  }

  /**
   * Calculates primary keys score.
   */
  protected function calculatePrimaryKeysScore(int $tablesWithoutPk): int {
    if ($tablesWithoutPk === 0) {
      return 100;
    }

    return max(0, 100 - ($tablesWithoutPk * 30));
  }

  /**
   * Calculates cache backend score.
   *
   * @param array<string, mixed> $cacheStatus
   *   Cache system status.
   * @param array<string, mixed> $cacheAnalysis
   *   Cache bin analysis.
   * @param bool $ignoreCacheBackend
   *   Whether to ignore cache backend warnings.
   *
   * @return int|float
   *   Score from 0 to 100.
   */
  protected function calculateCacheBackendScore(array $cacheStatus, array $cacheAnalysis, bool $ignoreCacheBackend = FALSE): int|float {
    if ($ignoreCacheBackend) {
      return 100;
    }

    if ($cacheStatus['has_external_cache']) {
      return 100;
    }

    if ($cacheAnalysis['total_cache_tables'] === 0) {
      return 75;
    }

    $externalRecommended = $cacheAnalysis['external_recommended_bins_in_db'];
    return max(0, 75 - ($externalRecommended * 10));
  }

  /**
   * Calculates cache configuration score.
   *
   * @param array<string, mixed> $cacheStatus
   *   Cache system status.
   * @param array<string, mixed> $cacheAnalysis
   *   Cache bin analysis.
   * @param bool $ignoreCacheBackend
   *   Whether to ignore cache backend warnings.
   *
   * @return int
   *   Score from 0 to 100.
   */
  protected function calculateCacheConfigScore(array $cacheStatus, array $cacheAnalysis, bool $ignoreCacheBackend = FALSE): int {
    if ($ignoreCacheBackend) {
      return 100;
    }

    if (!$cacheStatus['has_external_cache']) {
      return $cacheAnalysis['total_cache_tables'] === 0 ? 75 : 50;
    }

    $misconfigured = count($cacheAnalysis['bins_misconfigured']);
    if ($misconfigured === 0) {
      return 100;
    }

    return max(0, 100 - ($misconfigured * 15));
  }

  /**
   * Calculates logging score.
   *
   * @param array<string, mixed> $loggingStatus
   *   Logging system status.
   * @param bool $ignoreDblog
   *   Whether to ignore dblog warnings.
   *
   * @return int
   *   Score from 0 to 100.
   */
  protected function calculateLoggingScore(array $loggingStatus, bool $ignoreDblog = FALSE): int {
    if ($ignoreDblog) {
      return 100;
    }

    if ($loggingStatus['has_syslog']) {
      return 100;
    }

    if (!$loggingStatus['has_dblog']) {
      return 100;
    }

    return 50;
  }

  /**
   * Calculates fragmentation score.
   */
  protected function calculateFragmentationScore(int $fragmentedTables): int {
    if ($fragmentedTables === 0) {
      return 100;
    }

    return max(0, 100 - ($fragmentedTables * 15));
  }

  /**
   * Calculates deleted field tables score.
   *
   * Each deleted field table remaining in the database penalizes the score.
   * These tables indicate incomplete field cleanup and waste database space.
   *
   * @param int $deletedFieldTables
   *   Number of deleted field tables found.
   *
   * @return int
   *   Score from 0 to 100.
   */
  protected function calculateDeletedTablesScore(int $deletedFieldTables): int {
    if ($deletedFieldTables === 0) {
      return 100;
    }

    // Each deleted field table penalizes 20 points (5 tables = 0 score).
    return max(0, 100 - ($deletedFieldTables * 20));
  }

}
