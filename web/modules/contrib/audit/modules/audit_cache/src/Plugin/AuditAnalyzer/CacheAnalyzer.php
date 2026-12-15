<?php

declare(strict_types=1);

namespace Drupal\audit_cache\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheFactoryInterface;
use Drupal\Core\Cache\CacheTagsChecksumInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes cache bins, configuration, backends, and efficiency.
 *
 * This analyzer inspects the Drupal cache system to identify:
 * - Which cache bins are active and their backends.
 * - Whether the default cache backend is optimal for production.
 * - Cache tag usage patterns in custom code.
 * - Page cache and dynamic page cache configuration.
 */
#[AuditAnalyzer(
  id: 'cache',
  label: new TranslatableMarkup('Cache Audit'),
  description: new TranslatableMarkup('Analyzes cache bins, backend configuration, page cache settings, and cache tag usage in custom code.'),
  menu_title: new TranslatableMarkup('Cache'),
  output_directory: 'cache',
  weight: 3,
)]
class CacheAnalyzer extends AuditAnalyzerBase {

  /**
   * Score weights for different factors.
   *
   * Backend configuration has highest weight because using database backend
   * in production is a critical performance issue. Bin configuration covers
   * whether bins have appropriate backends. Tag usage detects custom code
   * patterns that may cause over-invalidation.
   */
  protected const SCORE_WEIGHTS = [
    'backend_config' => 35,
    'bin_config' => 30,
    'tag_usage' => 35,
  ];

  /**
   * Cache bins that can remain on database backend without significant impact.
   *
   * These bins are accessed less frequently or store data that is
   * not performance-critical.
   */
  protected const LOW_TRAFFIC_BINS = [
    'cache_bootstrap' => 'Bootstrap data (loaded once per request)',
    'cache_config' => 'Configuration cache (loaded once per request)',
    'cache_menu' => 'Menu link cache',
  ];

  /**
   * Known fast cache backend classes (the bin instances, not the factories).
   *
   * The Redis backends are listed one by one so they are recognized even
   * when their base class cannot be autoloaded.
   *
   * @var array<string, string>
   */
  protected const FAST_BACKENDS = [
    'Drupal\redis\Cache\CacheBase' => 'Redis',
    'Drupal\redis\Cache\PhpRedis' => 'Redis',
    'Drupal\redis\Cache\Predis' => 'Redis',
    'Drupal\redis\Cache\Relay' => 'Redis',
    'Drupal\memcache\MemcacheBackend' => 'Memcache',
    'Drupal\Core\Cache\ApcuBackend' => 'APCu',
    'Drupal\Core\Cache\ChainedFastBackend' => 'ChainedFast',
  ];

  /**
   * Known database backend classes (the bin instances, not the factories).
   *
   * @var array<string, string>
   */
  protected const DATABASE_BACKENDS = [
    'Drupal\Core\Cache\DatabaseBackend' => 'Database',
  ];

  /**
   * Regex patterns to detect problematic cache tag usage in custom code.
   *
   * Patterns with 'cache_array' only count inside a '#cache' => [...] array,
   * so other 'tags' arrays (UI facets, form element tags) are not reported.
   *
   * The user-facing texts of each pattern are in getTagPatternTexts().
   *
   * @var array<string, array{cache_array?: bool, pattern: string, severity: string, code: string}>
   */
  protected const TAG_USAGE_PATTERNS = [
    'generic_node_list' => [
      'cache_array' => TRUE,
      'pattern' => '/[\'"]tags[\'"]\s*=>\s*\[(?:[^\]]*,)?\s*[\'"]node_list[\'"]\s*(?:,|\])/',
      'severity' => 'warning',
      'code' => 'GENERIC_NODE_LIST_TAG',
    ],
    'generic_taxonomy_list' => [
      'cache_array' => TRUE,
      'pattern' => '/[\'"]tags[\'"]\s*=>\s*\[(?:[^\]]*,)?\s*[\'"]taxonomy_term_list[\'"]\s*(?:,|\])/',
      'severity' => 'warning',
      'code' => 'GENERIC_TAXONOMY_LIST_TAG',
    ],
    'rendered_tag' => [
      'cache_array' => TRUE,
      'pattern' => '/[\'"]tags[\'"]\s*=>\s*\[(?:[^\]]*,)?\s*[\'"]rendered[\'"]\s*(?:,|\])/',
      'severity' => 'error',
      'code' => 'RENDERED_TAG_USED',
    ],
    'generic_config_tag' => [
      'cache_array' => TRUE,
      'pattern' => '/[\'"]tags[\'"]\s*=>\s*\[(?:[^\]]*,)?\s*[\'"]config[\'"]\s*(?:,|\])/',
      'severity' => 'warning',
      'code' => 'GENERIC_CONFIG_TAG',
    ],
    'max_age_zero' => [
      'pattern' => '/[\'"]#cache[\'"]\s*=>\s*\[\s*[\'"]max-age[\'"]\s*=>\s*0\s*[,\]]/',
      'severity' => 'error',
      'code' => 'CACHE_MAX_AGE_ZERO',
    ],
    'cache_kill_switch' => [
      'pattern' => '/page_cache_kill_switch[\'"]?\s*\).*?(?:->\s*trigger\s*\(|\$\w+\s*=.*?\$\w+->trigger\s*\()/s',
      'severity' => 'error',
      'code' => 'PAGE_CACHE_KILL_SWITCH',
    ],
    'cache_clear_all' => [
      'pattern' => '/\\\\Drupal::cache\(\)->deleteAll\(\)|cache_clear_all\s*\(/',
      'severity' => 'error',
      'code' => 'CACHE_CLEAR_ALL',
    ],
    'permanent_no_tags' => [
      'pattern' => '/[\'"]#cache[\'"]\s*=>\s*\[\s*[\'"]max-age[\'"]\s*=>\s*(?:Cache::PERMANENT|-1)\s*\]/',
      'severity' => 'warning',
      'code' => 'PERMANENT_CACHE_NO_TAGS',
    ],
  ];

  /**
   * The cache factory service.
   */
  protected CacheFactoryInterface $cacheFactory;

  /**
   * The registered cache bins, keyed by service ID (the cache_bins parameter).
   *
   * @var array<string, string>
   */
  protected array $cacheBins = [];

  /**
   * The state service.
   */
  protected StateInterface $state;

  /**
   * The application root path.
   */
  protected string $appRoot;

  /**
   * The cache tags checksum service.
   *
   * Used to detect which backend handles cache tag invalidations
   * (Database, Redis, or Memcache).
   */
  protected CacheTagsChecksumInterface $cacheTagsChecksum;

  /**
   * The date formatter.
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * The Redis client factory, when the Redis module is installed.
   */
  protected ?object $redisFactory = NULL;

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
    $instance->database = $container->get('database');
    $instance->cacheFactory = $container->get('cache_factory');
    $cache_bins = $container->hasParameter('cache_bins') ? $container->getParameter('cache_bins') : [];
    $instance->cacheBins = is_array($cache_bins) ? array_filter($cache_bins, 'is_string') : [];
    $instance->state = $container->get('state');
    $instance->cacheTagsChecksum = $container->get('cache_tags.invalidator.checksum');
    $instance->dateFormatter = $container->get('date.formatter');
    $instance->redisFactory = $container->has('redis.factory') ? $container->get('redis.factory') : NULL;
    $appRoot = $container->getParameter('app.root');
    $instance->appRoot = is_string($appRoot) ? $appRoot : '';
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $config
   *   The current configuration values.
   *
   * @return array<string, mixed>
   *   The form render array.
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'ignore_bin_analysis' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore cache bin analysis'),
        '#description' => $this->t('Skip analysis of cache bin inventory and backend assignments.'),
        '#default_value' => $config['ignore_bin_analysis'] ?? FALSE,
      ],
      'ignore_backend_analysis' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore cache backend analysis'),
        '#description' => $this->t('Skip the whole cache backend section: default backend, Redis/Memcache and page cache checks.'),
        '#default_value' => $config['ignore_backend_analysis'] ?? FALSE,
      ],
      'ignore_fast_backend_warnings' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Accept the database cache backend (no Redis/Memcache)'),
        '#description' => $this->t('For sites where database-only caching is intentional: the database backend and missing Redis/Memcache findings are listed as acknowledged information and do not affect the score. The page cache checks still run.'),
        '#default_value' => $config['ignore_fast_backend_warnings'] ?? FALSE,
      ],
      'ignore_tag_analysis' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore cache tag usage analysis'),
        '#description' => $this->t('Skip analysis of cache tag usage patterns in custom code.'),
        '#default_value' => $config['ignore_tag_analysis'] ?? FALSE,
      ],
      'ignore_tag_invalidation_analysis' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore cache tag invalidation analysis'),
        '#description' => $this->t('Skip snapshot-based analysis of cache tag invalidation frequency from the cachetags table. When enabled, a snapshot is saved every 12 hours to calculate deltas.'),
        '#default_value' => $config['ignore_tag_invalidation_analysis'] ?? FALSE,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   Analysis results with files and score data.
   */
  public function analyze(): array {
    $settings = $this->configFactory->get('audit_cache.settings');

    $files = [];

    // Analyze cache bins and their backends.
    if (!$settings->get('ignore_bin_analysis')) {
      $files['bin_config'] = $this->analyzeCacheBins();
    }

    // Analyze default cache backend.
    if (!$settings->get('ignore_backend_analysis')) {
      $files['backend_config'] = $this->analyzeCacheBackend();
    }

    // Analyze cache tag usage in custom code.
    if (!$settings->get('ignore_tag_analysis')) {
      $files['tag_usage'] = $this->analyzeCacheTagUsage();
    }

    // Analyze cache tag invalidation counts (read-only from cachetags table).
    if (!$settings->get('ignore_tag_invalidation_analysis')) {
      $files['tag_invalidations'] = $this->analyzeCacheTagInvalidations();
    }

    $scores = $this->calculateScores($files);

    return [
      '_files' => $files,
      'score' => $scores,
    ];
  }

  /**
   * Analyzes active cache bins and their backend configuration.
   *
   * @return array<string, mixed>
   *   Result array with bin inventory, backend info, and issues.
   */
  protected function analyzeCacheBins(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $bins = $this->discoverCacheBins();
    $bin_count = count($bins);
    $database_bin_count = 0;
    $fast_bin_count = 0;

    $high_traffic_bins = $this->getHighTrafficBins();
    foreach ($bins as $bin_name => $bin_info) {
      $backend_class = $bin_info['backend_class'];
      $is_database = $this->isDatabaseBackend($backend_class);
      $is_high_traffic = isset($high_traffic_bins[$bin_name]);

      if ($is_database) {
        $database_bin_count++;
      }
      else {
        $fast_bin_count++;
      }

      // Only flag high-traffic bins on database backend.
      if ($is_database && $is_high_traffic) {
        $results[] = $this->createResultItem(
          'warning',
          'BIN_ON_DATABASE',
          $this->t('High-traffic cache bin "@bin" uses database backend', [
            '@bin' => $bin_name,
          ]),
          [
            'bin' => $bin_name,
            'backend_class' => $backend_class,
            'backend_label' => $bin_info['backend_label'],
            'description' => $high_traffic_bins[$bin_name],
            'recommendation' => (string) $this->t('Configure a fast backend (Redis, Memcache) for this bin'),
          ]
        );
        $warnings++;
      }
    }

    // Summary of bin overview (informational).
    $results[] = $this->createResultItem(
      'info',
      'BIN_SUMMARY',
      $this->t('@total cache bins discovered: @fast on fast backend, @db on database backend.', [
        '@total' => $bin_count,
        '@fast' => $fast_bin_count,
        '@db' => $database_bin_count,
      ]),
      [
        'total_bins' => $bin_count,
        'fast_bins' => $fast_bin_count,
        'database_bins' => $database_bin_count,
        'bins' => $bins,
      ]
    );

    return $this->createResult($results, $errors, $warnings, $notices);
  }

  /**
   * Analyzes the default cache backend configuration.
   *
   * @return array<string, mixed>
   *   Result array with backend analysis.
   */
  protected function analyzeCacheBackend(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;

    foreach ([
      $this->collectBackendResults(),
      $this->collectPageCacheResults(),
      $this->collectPageCacheMaxAgeResults(),
    ] as $part) {
      array_push($results, ...$part['results']);
      $errors += $part['errors'];
      $warnings += $part['warnings'];
    }

    return $this->createResult($results, $errors, $warnings, 0);
  }

  /**
   * Analyzes the default backend and the fast backend modules.
   *
   * @return array{results: array<int, array<string, mixed>>, errors: int, warnings: int}
   *   The result items and the counts that affect the score.
   */
  private function collectBackendResults(): array {
    // Determine the default cache backend.
    $default_backend_class = $this->getDefaultBackendClass();
    $is_database = $this->isDatabaseBackend($default_backend_class);
    $backend_label = $this->getBackendLabel($default_backend_class);

    // Check if Redis or Memcache module is installed.
    $has_redis = $this->moduleHandler->moduleExists('redis');
    $has_memcache = $this->moduleHandler->moduleExists('memcache');

    $accept_database = (bool) ($this->configFactory->get('audit_cache.settings')->get('ignore_fast_backend_warnings') ?? FALSE);
    $part = ['results' => [], 'errors' => 0, 'warnings' => 0];
    foreach ([
      $this->analyzeDefaultBackend($is_database, $default_backend_class, $backend_label),
      $this->analyzeFastBackendModules($has_redis, $has_memcache),
    ] as $backend_result) {
      [$item, $counts_as_warning] = $this->resolveBackendResult($backend_result, $accept_database);
      $part['results'][] = $item;
      $part['warnings'] += $counts_as_warning ? 1 : 0;
    }
    return $part;
  }

  /**
   * Decides how a backend finding is reported.
   *
   * @param array<string, mixed> $backend_result
   *   Array with 'item' (result item) and 'is_warning' flag.
   * @param bool $accept_database
   *   Whether the database backend is accepted in the audit settings.
   *
   * @return array{0: array<string, mixed>, 1: bool}
   *   The item to report, and whether it counts as a warning.
   */
  private function resolveBackendResult(array $backend_result, bool $accept_database): array {
    $item = $backend_result['item'];
    if (!$backend_result['is_warning']) {
      return [$item, FALSE];
    }
    if (($item['code'] ?? '') === 'NO_FAST_BACKEND_MODULE' && $this->isModuleNotNeeded('redis') && $this->isModuleNotNeeded('memcache')) {
      return [$this->acknowledgeNotNeededModule($item), FALSE];
    }
    if ($accept_database) {
      $reason = (string) $this->t('database cache backend accepted in the audit settings');
      return [$this->acknowledgeResultItem($item, $reason), FALSE];
    }
    return [$item, TRUE];
  }

  /**
   * Analyzes the page cache and dynamic page cache modules.
   *
   * @return array{results: array<int, array<string, mixed>>, errors: int, warnings: int}
   *   The result items and the counts that affect the score.
   */
  private function collectPageCacheResults(): array {
    $page_cache_enabled = $this->moduleHandler->moduleExists('page_cache');
    $dynamic_page_cache_enabled = $this->moduleHandler->moduleExists('dynamic_page_cache');

    $part = ['results' => [], 'errors' => 0, 'warnings' => 0];
    foreach ([
      $this->analyzePageCache($page_cache_enabled),
      $this->analyzeDynamicPageCache($dynamic_page_cache_enabled),
    ] as $cache_result) {
      if ($cache_result === NULL) {
        continue;
      }
      if ($this->isModuleNotNeeded((string) $cache_result['item']['details']['module'])) {
        $part['results'][] = $this->acknowledgeNotNeededModule($cache_result['item']);
        continue;
      }
      $part['results'][] = $cache_result['item'];
      $part['errors'] += $cache_result['error_count'];
    }
    return $part;
  }

  /**
   * Analyzes the page cache max-age from system.performance.
   *
   * @return array{results: array<int, array<string, mixed>>, errors: int, warnings: int}
   *   The result items and the counts that affect the score.
   */
  private function collectPageCacheMaxAgeResults(): array {
    $perf_config = $this->configFactory->get('system.performance');
    $max_age = (int) ($perf_config->get('cache.page.max_age') ?? 0);

    $max_age_result = $this->analyzePageCacheMaxAge($max_age);
    $accepted = (int) $max_age_result['error_count'] + (int) $max_age_result['warning_count'] > 0
      ? $this->acceptEnvironmentOverride($max_age_result['item'], $perf_config, 'cache.page.max_age', fn ($stored): bool => (int) $stored >= 3600)
      : NULL;
    if ($accepted !== NULL) {
      return ['results' => [$accepted], 'errors' => 0, 'warnings' => 0];
    }
    return [
      'results' => [$max_age_result['item']],
      'errors' => $max_age_result['error_count'],
      'warnings' => $max_age_result['warning_count'],
    ];
  }

  /**
   * Analyzes the default cache backend configuration.
   *
   * @param bool $is_database
   *   Whether the backend is database-based.
   * @param string $backend_class
   *   The backend class name.
   * @param string $backend_label
   *   The human-readable backend label.
   *
   * @return array<string, mixed>
   *   Array with 'item' (result item) and 'is_warning' flag.
   */
  private function analyzeDefaultBackend(bool $is_database, string $backend_class, string $backend_label): array {
    if ($is_database) {
      return [
        'item' => $this->createResultItem(
          'warning',
          'DEFAULT_BACKEND_DATABASE',
          (string) $this->t('Default cache backend is database. For production, Redis or Memcache is recommended.'),
          [
            'backend_class' => $backend_class,
            'backend_label' => $backend_label,
            'recommendation' => (string) $this->t('Install and configure drupal/redis or drupal/memcache for better performance'),
          ]
        ),
        'is_warning' => TRUE,
      ];
    }

    return [
      'item' => $this->createResultItem(
        'info',
        'DEFAULT_BACKEND_FAST',
        $this->t('Default cache backend is @backend.', [
          '@backend' => $backend_label,
        ]),
        [
          'backend_class' => $backend_class,
          'backend_label' => $backend_label,
        ]
      ),
      'is_warning' => FALSE,
    ];
  }

  /**
   * Analyzes fast backend module installation status.
   *
   * @param bool $has_redis
   *   Whether Redis module is installed.
   * @param bool $has_memcache
   *   Whether Memcache module is installed.
   *
   * @return array<string, mixed>
   *   Array with 'item' (result item) and 'is_warning' flag.
   */
  private function analyzeFastBackendModules(bool $has_redis, bool $has_memcache): array {
    if (!$has_redis && !$has_memcache) {
      return [
        'item' => $this->createResultItem(
          'warning',
          'NO_FAST_BACKEND_MODULE',
          (string) $this->t('Neither Redis nor Memcache module is installed. A fast cache backend improves performance significantly.'),
          [
            'redis_installed' => FALSE,
            'memcache_installed' => FALSE,
            'recommendation' => (string) $this->t('Install drupal/redis (recommended) or drupal/memcache via Composer'),
          ]
        ),
        'is_warning' => TRUE,
      ];
    }

    $module_name = $has_redis ? 'Redis' : 'Memcache';

    return [
      'item' => $this->createResultItem(
        'info',
        'FAST_BACKEND_MODULE_INSTALLED',
        $this->t('Fast cache backend module installed: @module.', [
          '@module' => $module_name,
        ]),
        [
          'redis_installed' => $has_redis,
          'memcache_installed' => $has_memcache,
        ]
      ),
      'is_warning' => FALSE,
    ];
  }

  /**
   * Analyzes page cache module status.
   *
   * @param bool $page_cache_enabled
   *   Whether the page cache module is enabled.
   *
   * @return array<string, mixed>|null
   *   Array with 'item' and 'error_count', or null if no issue.
   */
  private function analyzePageCache(bool $page_cache_enabled): ?array {
    if ($page_cache_enabled) {
      return NULL;
    }

    return [
      'item' => $this->createResultItem(
        'error',
        'PAGE_CACHE_DISABLED',
        (string) $this->t('Internal Page Cache module is not enabled. Anonymous page caching is disabled.'),
        [
          'module' => 'page_cache',
          'recommendation' => (string) $this->t('Enable the Internal Page Cache module for anonymous user performance'),
        ]
      ),
      'error_count' => 1,
    ];
  }

  /**
   * Analyzes dynamic page cache module status.
   *
   * @param bool $dynamic_page_cache_enabled
   *   Whether the dynamic page cache module is enabled.
   *
   * @return array<string, mixed>|null
   *   Array with 'item' and 'error_count', or null if no issue.
   */
  private function analyzeDynamicPageCache(bool $dynamic_page_cache_enabled): ?array {
    if ($dynamic_page_cache_enabled) {
      return NULL;
    }

    return [
      'item' => $this->createResultItem(
        'error',
        'DYNAMIC_PAGE_CACHE_DISABLED',
        (string) $this->t('Internal Dynamic Page Cache module is not enabled. Authenticated user caching is limited.'),
        [
          'module' => 'dynamic_page_cache',
          'recommendation' => (string) $this->t('Enable the Internal Dynamic Page Cache module'),
        ]
      ),
      'error_count' => 1,
    ];
  }

  /**
   * Analyzes page cache max-age configuration.
   *
   * @param int $max_age
   *   The max-age value in seconds.
   *
   * @return array<string, mixed>
   *   Array with 'item', 'error_count', and 'warning_count'.
   */
  private function analyzePageCacheMaxAge(int $max_age): array {
    if ($max_age === 0) {
      return [
        'item' => $this->createResultItem(
          'error',
          'PAGE_CACHE_MAX_AGE_ZERO',
          (string) $this->t('Page cache max-age is 0. Pages are sent with Cache-Control: max-age=0, so browsers, reverse proxies and CDNs do not cache them. The Internal Page Cache is not affected.'),
          [
            'setting' => 'system.performance.cache.page.max_age',
            'value' => $max_age,
            'recommendation' => (string) $this->t('Set "Browser and proxy cache maximum age" (Performance settings) to at least 3600 (1 hour) for production'),
          ]
        ),
        'error_count' => 1,
        'warning_count' => 0,
      ];
    }

    if ($max_age < 3600) {
      return [
        'item' => $this->createResultItem(
          'warning',
          'PAGE_CACHE_MAX_AGE_LOW',
          $this->t('Page cache max-age is @seconds seconds (@minutes minutes). Browsers, reverse proxies and CDNs revalidate pages that often; consider increasing it.', [
            '@seconds' => $max_age,
            '@minutes' => round($max_age / 60),
          ]),
          [
            'setting' => 'system.performance.cache.page.max_age',
            'value' => $max_age,
            'recommendation' => (string) $this->t('Set "Browser and proxy cache maximum age" to at least 3600 (1 hour) for production sites'),
          ]
        ),
        'error_count' => 0,
        'warning_count' => 1,
      ];
    }

    return [
      'item' => $this->createResultItem(
        'info',
        'PAGE_CACHE_MAX_AGE_OK',
        $this->t('Page cache max-age is @seconds seconds (@hours hours).', [
          '@seconds' => $max_age,
          '@hours' => round($max_age / 3600, 1),
        ]),
        [
          'setting' => 'system.performance.cache.page.max_age',
          'value' => $max_age,
        ]
      ),
      'error_count' => 0,
      'warning_count' => 0,
    ];
  }

  /**
   * Analyzes cache tag usage patterns in custom code.
   *
   * Scans custom modules and themes for problematic cache tag patterns
   * like generic list tags that cause over-invalidation.
   *
   * @return array<string, mixed>
   *   Result array with tag usage analysis.
   */
  protected function analyzeCacheTagUsage(): array {
    $results = [];
    $file_count = 0;

    // Scan directories are relative to the project root (the parent of the
    // Drupal root), like in the other code analyzers.
    $files = $this->findScanFiles(dirname($this->appRoot), ['php', 'module', 'inc', 'install', 'theme']);
    foreach ($files as $file => $file_relative) {
      $content = is_file($file) && is_readable($file) ? file_get_contents($file) : FALSE;
      if ($content === FALSE) {
        continue;
      }
      $file_count++;
      // The detectors also update counters; they are recounted below, once
      // overrides and audit-ignore markers have changed the severities.
      $file_results = [];
      $file_counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
      $this->scanFileForTagPatterns($content, $file_relative, $file_results, $file_counters);
      $this->scanFileForContextCacheIssues($content, $file_relative, $file_results, $file_counters);
      $results = array_merge($results, $this->applyFindingOverrides($file_results, $content));
    }

    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    foreach ($results as $item) {
      $this->incrementSeverityCounter($counters, (string) $item['severity']);
    }

    $results[] = $this->createResultItem(
      'info',
      'TAG_SCAN_SUMMARY',
      $this->t('Scanned @count PHP files for cache tag usage patterns.', [
        '@count' => $file_count,
      ]),
      ['files_scanned' => $file_count]
    );

    return $this->createResult($results, $counters['errors'], $counters['warnings'], $counters['notices']);
  }

  /**
   * Runs context-aware cache detectors on a single file.
   *
   * These detectors parse function/method bodies and class context (block
   * plugins, controllers, hooks) to catch cacheability problems that flat
   * pattern matching misses. Ported from EventHorizon CLI.
   *
   * @param string $content
   *   The file content.
   * @param string $file
   *   The relative file path.
   * @param array<int, mixed> $results
   *   Results array, passed by reference.
   * @param array<string, int> $counters
   *   Severity counters, passed by reference.
   */
  protected function scanFileForContextCacheIssues(string $content, string $file, array &$results, array &$counters): void {
    $this->detectBlockCacheabilityLeak($content, $file, $results, $counters);
    $this->detectMetadataBubblingLost($content, $file, $results, $counters);
    $this->detectEarlyRendering($content, $file, $results, $counters);
    $this->detectMissedDrupalStatic($content, $file, $results, $counters);
    $this->detectCacheBinOpportunity($content, $file, $results, $counters);
    $this->detectMissingUrlContext($content, $file, $results, $counters);
  }

  /**
   * Flags Block build() using currentUser()/request() without cache contexts.
   *
   * @param string $content
   *   File content.
   * @param string $file
   *   Relative file path.
   * @param array<int, mixed> $results
   *   Results, by reference.
   * @param array<string, int> $counters
   *   Counters, by reference.
   */
  protected function detectBlockCacheabilityLeak(string $content, string $file, array &$results, array &$counters): void {
    $is_block = str_contains($content, '@Block')
      || str_contains($content, 'BlockBase')
      || (bool) preg_match('/#\[\s*Block\b/', $content);
    if (!$is_block) {
      return;
    }
    if (!preg_match('/public\s+function\s+build\s*\(\s*\)\s*\{/', $content, $match, PREG_OFFSET_CAPTURE)) {
      return;
    }
    $brace_pos = strpos($content, '{', (int) $match[0][1]);
    if ($brace_pos === FALSE) {
      return;
    }
    $body = $this->extractBraceBlock($content, $brace_pos);
    $line = $this->lineAt($content, (int) $match[0][1]);

    if (preg_match('/\\\\Drupal::currentUser\s*\(|->currentUser\s*\(/', $body)
      && !preg_match('/[\'"]user[\'"]/', $body)) {
      $this->addContextCacheIssue(
        $results, $counters, 'warning', 'BLOCK_CACHE_LEAK_USER',
        (string) $this->t('Block build() uses the current user without a user cache context, which can leak per-user content.'),
        $file, $line,
        (string) $this->t("Add a 'user' (or more specific 'user.permissions'/'user.roles') cache context to the returned render array.")
      );
    }
    if (preg_match('/\\\\Drupal::request\s*\(|->getRequest\s*\(/', $body)
      && !preg_match('/[\'"]url\.|[\'"]route\./', $body)) {
      $this->addContextCacheIssue(
        $results, $counters, 'warning', 'BLOCK_CACHE_LEAK_REQUEST',
        (string) $this->t('Block build() reads the request without a url/route cache context, which can cache incorrect content.'),
        $file, $line,
        (string) $this->t("Add a 'url' or 'route' cache context (e.g. 'url.path', 'route') to the returned render array.")
      );
    }
  }

  /**
   * Flags array_merge() on render arrays that drops cache metadata.
   *
   * @param string $content
   *   File content.
   * @param string $file
   *   Relative file path.
   * @param array<int, mixed> $results
   *   Results, by reference.
   * @param array<string, int> $counters
   *   Counters, by reference.
   */
  protected function detectMetadataBubblingLost(string $content, string $file, array &$results, array &$counters): void {
    if (!preg_match_all('/\barray_merge\s*\(/', $content, $matches, PREG_OFFSET_CAPTURE)) {
      return;
    }
    foreach ($matches[0] as $match) {
      $pos = (int) $match[1];
      if ($this->isCommentedAt($content, $pos)) {
        continue;
      }
      $args = $this->extractDelimitedBlock($content, $pos + strlen($match[0]) - 1, '(', ')');
      $scope = $this->enclosingFunctionBody($content, $pos) ?? $content;
      if (!$this->mergesRenderArrays($args, $scope)
        || preg_match('/addCacheableDependency|CacheableMetadata::createFromRenderArray/', $this->surrounding($content, $pos, 600))) {
        continue;
      }
      $this->addContextCacheIssue(
        $results, $counters, 'warning', 'METADATA_BUBBLING_LOST',
        (string) $this->t('array_merge() on render arrays loses cache metadata.'),
        $file, $this->lineAt($content, $pos),
        (string) $this->t('Use CacheableMetadata::createFromRenderArray()->merge() or addCacheableDependency() to preserve cacheability.')
      );
    }
  }

  /**
   * Checks whether array_merge() arguments are render arrays.
   *
   * @param string $args
   *   The arguments of the array_merge() call.
   * @param string $scope
   *   The code where the argument variables are defined.
   *
   * @return bool
   *   TRUE if an argument is a literal with render keys ('#...') or a variable
   *   used with render keys in the scope.
   */
  protected function mergesRenderArrays(string $args, string $scope): bool {
    if (preg_match('/[\'"]#\w/', $args)) {
      return TRUE;
    }
    preg_match_all('/\$(\w+)/', $args, $variables);
    foreach (array_unique($variables[1]) as $variable) {
      if ($variable !== 'this' && preg_match('/\$' . $variable . '\s*\[\s*[\'"]#\w/', $scope)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Flags early render()/drupal_render() calls in controllers and hooks.
   *
   * @param string $content
   *   File content.
   * @param string $file
   *   Relative file path.
   * @param array<int, mixed> $results
   *   Results, by reference.
   * @param array<string, int> $counters
   *   Counters, by reference.
   */
  protected function detectEarlyRendering(string $content, string $file, array &$results, array &$counters): void {
    $is_controller = (bool) preg_match('/class\s+\w+Controller\b|extends\s+ControllerBase/', $content);
    if (!preg_match_all('/->renderRoot\s*\(|->renderPlain\s*\(|\bdrupal_render\s*\(/', $content, $matches, PREG_OFFSET_CAPTURE)) {
      return;
    }
    foreach ($matches[0] as $match) {
      $pos = (int) $match[1];
      if ($this->isCommentedAt($content, $pos)) {
        continue;
      }
      $function = $this->enclosingFunctionName($content, $pos);
      $in_hook = $function !== NULL
        && (bool) preg_match('/_(preprocess|page_attachments|page_build|init)/', $function);
      if (!$is_controller && !$in_hook) {
        continue;
      }
      $this->addContextCacheIssue(
        $results, $counters, 'warning', 'EARLY_RENDERING',
        (string) $this->t('Early rendering detected in a controller or hook, which breaks cacheability bubbling.'),
        $file, $this->lineAt($content, $pos),
        (string) $this->t('Return a render array and let Drupal render it, so cache metadata bubbles up correctly.')
      );
    }
  }

  /**
   * Flags repeated expensive functions that could use drupal_static().
   *
   * @param string $content
   *   File content.
   * @param string $file
   *   Relative file path.
   * @param array<int, mixed> $results
   *   Results, by reference.
   * @param array<string, int> $counters
   *   Counters, by reference.
   */
  protected function detectMissedDrupalStatic(string $content, string $file, array &$results, array &$counters): void {
    if (!preg_match_all('/function\s+(\w+)\s*\([^)]*\)\s*\{/', $content, $matches, PREG_OFFSET_CAPTURE)) {
      return;
    }
    foreach ($matches[1] as $index => $name_match) {
      $name = (string) $name_match[0];
      $brace_pos = strpos($content, '{', (int) $matches[0][$index][1]);
      if ($brace_pos === FALSE) {
        continue;
      }
      $body = $this->extractBraceBlock($content, $brace_pos);
      // Entity storage loads are left out: core already caches loaded
      // entities for the request.
      if (!preg_match('/entityQuery\s*\(|\bdb_query\s*\(/', $body)) {
        continue;
      }
      if (str_contains($body, 'drupal_static')) {
        continue;
      }
      // Calls only: the definition itself ("function name(") does not count.
      $call_count = preg_match_all('/(?<!function )\b' . preg_quote($name, '/') . '\s*\(/', $content);
      if ($call_count !== FALSE && $call_count > 1) {
        $this->addContextCacheIssue(
          $results, $counters, 'info', 'MISSED_DRUPAL_STATIC',
          $this->plainText($this->t('Function "@name" runs expensive operations and is called multiple times.', ['@name' => $name])),
          $file, $this->lineAt($content, (int) $matches[0][$index][1]),
          (string) $this->t('Cache the result with drupal_static() so repeated calls within a request are cheap.')
        );
      }
    }
  }

  /**
   * Suggests a custom cache bin when the default bin is used heavily.
   *
   * @param string $content
   *   File content.
   * @param string $file
   *   Relative file path.
   * @param array<int, mixed> $results
   *   Results, by reference.
   * @param array<string, int> $counters
   *   Counters, by reference.
   */
  protected function detectCacheBinOpportunity(string $content, string $file, array &$results, array &$counters): void {
    $count = preg_match_all('/(?:->|::)cache\s*\(\s*\)\s*->|cache_get\s*\(|cache_set\s*\(/', $content);
    if ($count !== FALSE && $count > 3) {
      $this->addContextCacheIssue(
        $results, $counters, 'info', 'CACHE_BIN_OPPORTUNITY',
        $this->plainText($this->t('This file uses the default cache bin @count times.', ['@count' => $count])),
        $file, 1,
        (string) $this->t('Consider declaring a dedicated cache bin so this data can be cleared and tuned independently.')
      );
    }
  }

  /**
   * Flags route-dependent code whose #cache lacks a url.* context.
   *
   * @param string $content
   *   File content.
   * @param string $file
   *   Relative file path.
   * @param array<int, mixed> $results
   *   Results, by reference.
   * @param array<string, int> $counters
   *   Counters, by reference.
   */
  protected function detectMissingUrlContext(string $content, string $file, array &$results, array &$counters): void {
    if (!str_contains($content, 'routeMatch') && !str_contains($content, 'getParameter')) {
      return;
    }
    if (!preg_match_all('/[\'"]#cache[\'"]\s*=>\s*\[/', $content, $matches, PREG_OFFSET_CAPTURE)) {
      return;
    }
    foreach ($matches[0] as $match) {
      $pos = (int) $match[1];
      // Only the function that builds the #cache must depend on the route.
      $scope = $this->enclosingFunctionBody($content, $pos) ?? $content;
      if (!str_contains($scope, 'routeMatch') && !str_contains($scope, 'getParameter')) {
        continue;
      }
      // 'url', 'url.*', 'route' and 'route.*' all vary by route.
      $block = $this->extractDelimitedBlock($content, $pos + strlen($match[0]) - 1, '[', ']');
      if (preg_match('/[\'"](url|route)(\.[\w.:]*)?[\'"]/', $block)) {
        continue;
      }
      $this->addContextCacheIssue(
        $results, $counters, 'warning', 'MISSING_URL_CONTEXT',
        (string) $this->t('Code depends on the route/URL but a nearby #cache has no url or route cache context.'),
        $file, $this->lineAt($content, $pos),
        (string) $this->t("Add a 'route' or 'url' cache context (e.g. 'url.path' or 'route') so the cache varies per route.")
      );
    }
  }

  /**
   * Appends a context-aware cache finding and updates counters.
   *
   * @param array<int, mixed> $results
   *   Results, by reference.
   * @param array<string, int> $counters
   *   Counters, by reference.
   * @param string $severity
   *   Severity: error, warning, info.
   * @param string $code
   *   Finding code.
   * @param string $message
   *   Finding message.
   * @param string $file
   *   Relative file path.
   * @param int $line
   *   Line number.
   * @param string $recommendation
   *   How to fix it.
   */
  protected function addContextCacheIssue(array &$results, array &$counters, string $severity, string $code, string $message, string $file, int $line, string $recommendation): void {
    $results[] = $this->createResultItem($severity, $code, $message, [
      'file' => $file,
      'line' => $line,
      'recommendation' => $recommendation,
      'tags' => ['cache', 'context'],
    ]);
    // Informational findings are listed but not counted in the summary.
    if ($severity === 'info') {
      return;
    }
    $key = match ($severity) {
      'error' => 'errors',
      'notice' => 'notices',
      default => 'warnings',
    };
    $counters[$key]++;
  }

  /**
   * Returns the substring inside the matching braces from an opening brace.
   *
   * @param string $content
   *   The full content.
   * @param int $brace_pos
   *   Position of the opening '{'.
   *
   * @return string
   *   The body between the matching braces.
   */
  protected function extractBraceBlock(string $content, int $brace_pos): string {
    $depth = 0;
    $length = strlen($content);
    for ($i = $brace_pos; $i < $length; $i++) {
      $char = $content[$i];
      if ($char === '{') {
        $depth++;
      }
      elseif ($char === '}') {
        $depth--;
        if ($depth === 0) {
          return substr($content, $brace_pos + 1, $i - $brace_pos - 1);
        }
      }
    }
    return substr($content, $brace_pos);
  }

  /**
   * Returns the text between a delimiter and its matching closing one.
   *
   * @param string $content
   *   The full content.
   * @param int $open_pos
   *   Position of the opening delimiter.
   * @param string $open
   *   The opening delimiter, such as '(' or '['.
   * @param string $close
   *   The closing delimiter.
   *
   * @return string
   *   The text between the delimiters.
   */
  protected function extractDelimitedBlock(string $content, int $open_pos, string $open, string $close): string {
    $depth = 0;
    $length = strlen($content);
    for ($i = $open_pos; $i < $length; $i++) {
      if ($content[$i] === $open) {
        $depth++;
      }
      elseif ($content[$i] === $close && --$depth === 0) {
        return substr($content, $open_pos + 1, $i - $open_pos - 1);
      }
    }
    return substr($content, $open_pos + 1);
  }

  /**
   * Checks whether an offset is inside a '#cache' => [...] array.
   *
   * @param string $content
   *   The content.
   * @param int $pos
   *   Byte offset.
   *
   * @return bool
   *   TRUE if the closest preceding #cache array is still open at the offset.
   */
  protected function isInsideCacheArray(string $content, int $pos): bool {
    if (!preg_match_all('/[\'"]#cache[\'"]\s*=>\s*\[/', substr($content, 0, $pos), $matches, PREG_OFFSET_CAPTURE)) {
      return FALSE;
    }
    $last = end($matches[0]);
    if ($last === FALSE) {
      return FALSE;
    }
    $open_pos = (int) $last[1] + strlen($last[0]) - 1;
    $block = $this->extractDelimitedBlock($content, $open_pos, '[', ']');
    return $pos <= $open_pos + strlen($block);
  }

  /**
   * Returns the body of the named function enclosing an offset, if any.
   *
   * @param string $content
   *   The content.
   * @param int $pos
   *   Byte offset.
   *
   * @return string|null
   *   The function body, or NULL when the offset is not inside a function.
   */
  protected function enclosingFunctionBody(string $content, int $pos): ?string {
    if (!preg_match_all('/function\s+\w+\s*\([^)]*\)[^{;]*\{/', substr($content, 0, $pos), $matches, PREG_OFFSET_CAPTURE)) {
      return NULL;
    }
    $last = end($matches[0]);
    if ($last === FALSE) {
      return NULL;
    }
    $brace_pos = (int) $last[1] + strlen($last[0]) - 1;
    $body = $this->extractBraceBlock($content, $brace_pos);
    return $pos <= $brace_pos + strlen($body) ? $body : NULL;
  }

  /**
   * Returns the 1-indexed line number for a byte offset.
   *
   * @param string $content
   *   The content.
   * @param int $pos
   *   Byte offset.
   *
   * @return int
   *   The line number.
   */
  protected function lineAt(string $content, int $pos): int {
    return substr_count(substr($content, 0, $pos), "\n") + 1;
  }

  /**
   * Returns a window of code around a byte offset.
   *
   * @param string $content
   *   The content.
   * @param int $pos
   *   Byte offset.
   * @param int $length
   *   Window length.
   *
   * @return string
   *   The surrounding code.
   */
  protected function surrounding(string $content, int $pos, int $length = 600): string {
    $start = max(0, $pos - intdiv($length, 2));
    return substr($content, $start, $length);
  }

  /**
   * Determines whether the line at the given offset is a comment line.
   *
   * @param string $content
   *   The content.
   * @param int $pos
   *   Byte offset.
   *
   * @return bool
   *   TRUE if the line is a comment.
   */
  protected function isCommentedAt(string $content, int $pos): bool {
    $line_start = strrpos(substr($content, 0, $pos), "\n");
    $line_start = $line_start === FALSE ? 0 : $line_start + 1;
    $line_end = strpos($content, "\n", $pos);
    $line = trim(substr($content, $line_start, ($line_end === FALSE ? strlen($content) : $line_end) - $line_start));
    return $line !== '' && (str_starts_with($line, '//') || str_starts_with($line, '*') || str_starts_with($line, '#'));
  }

  /**
   * Returns the name of the function enclosing a byte offset, if any.
   *
   * @param string $content
   *   The content.
   * @param int $pos
   *   Byte offset.
   *
   * @return string|null
   *   The function name, or NULL if none precedes the offset.
   */
  protected function enclosingFunctionName(string $content, int $pos): ?string {
    $before = substr($content, 0, $pos);
    if (preg_match_all('/function\s+(\w+)\s*\(/', $before, $matches)) {
      $names = $matches[1];
      return (string) end($names);
    }
    return NULL;
  }

  /**
   * Cache tag checksum backend type: database (core default).
   */
  protected const TAG_BACKEND_DATABASE = 'database';

  /**
   * Cache tag checksum backend type: Redis.
   */
  protected const TAG_BACKEND_REDIS = 'redis';

  /**
   * Cache tag checksum backend type: Memcache.
   */
  protected const TAG_BACKEND_MEMCACHE = 'memcache';

  /**
   * Cache tag checksum backend type: unknown.
   */
  protected const TAG_BACKEND_UNKNOWN = 'unknown';

  /**
   * Known cache tag type classifications.
   *
   * Maps regex patterns to human-readable type labels for grouping.
   *
   * @var array<string, string>
   */
  protected const TAG_TYPE_PATTERNS = [
    '/^config:/' => 'Configuration',
    '/^node_list/' => 'Node list',
    '/^taxonomy_term_list/' => 'Taxonomy term list',
    '/^user_list/' => 'User list',
    '/^media_list/' => 'Media list',
    '/^[a-z_]+_list/' => 'Entity list',
    '/^4xx-response$/' => 'HTTP response',
    '/^http_response$/' => 'HTTP response',
    '/^route_match$/' => 'Routing',
    '/^routes$/' => 'Routing',
    '/^local_task$/' => 'Menu',
    '/^entity_field_info$/' => 'Entity system',
    '/^entity_types$/' => 'Entity system',
    '/^entity_bundles$/' => 'Entity system',
    '/^rendered$/' => 'Render system',
    '/^breakpoints$/' => 'Theme',
    '/^[a-z_]+$/' => 'Module/custom',
    '/^[a-z_]+:[a-z]/' => 'Module/custom',
  ];

  /**
   * Thresholds for flagging excessive invalidation counts.
   *
   * Tags exceeding these multiples of the average invalidation count
   * are flagged as potentially problematic.
   */
  protected const INVALIDATION_WARNING_MULTIPLIER = 5;
  protected const INVALIDATION_ERROR_MULTIPLIER = 20;

  /**
   * Tags that core invalidates on cache, router and plugin rebuilds.
   *
   * A high count on these reflects how often caches were rebuilt (drush cr,
   * module installs, deployments), not a problem in the site's code.
   */
  protected const REBUILD_TAGS = [
    'breakpoints',
    'entity_bundles',
    'entity_field_info',
    'entity_types',
    'http_response',
    'library_info',
    'local_action',
    'local_task',
    'rendered',
    'route_match',
    'routes',
    'theme_registry',
  ];

  /**
   * Minimum number of outlier tags with the same count to treat as a rebuild.
   *
   * Tags invalidated exactly the same number of times were invalidated
   * together, which is what a cache or router rebuild does.
   */
  protected const REBUILD_GROUP_MIN = 3;

  /**
   * Threshold for flagging table bloat (too many rows in cachetags).
   */
  protected const TAG_COUNT_WARNING_THRESHOLD = 5000;
  protected const TAG_COUNT_ERROR_THRESHOLD = 50000;

  /**
   * Hard safety cap on rows enumerated from the cachetags table.
   *
   * Prevents exhausting PHP's memory limit when the table has grown far
   * beyond the error threshold (e.g. millions of rows). The real total
   * row count (used for accurate bloat reporting) is still obtained via
   * a cheap COUNT(*) query, regardless of this cap.
   */
  protected const TAG_COUNT_HARD_CAP = 100000;

  /**
   * Matches entity-specific cache tags (node:42, user:1...).
   *
   * Valid for the REGEXP operator of every core database driver and PCRE.
   */
  protected const ENTITY_ID_TAG_REGEX = ':[0-9]+$';

  /**
   * State API key for storing the cache tag snapshot.
   *
   * The snapshot is a single serialized array stored in the key_value
   * table. Even with 3,000+ tags it only occupies ~150 KB.
   */
  protected const SNAPSHOT_STATE_KEY = 'audit_cache.cachetag_snapshot';

  /**
   * Minimum interval in seconds between snapshot overwrites.
   *
   * When an audit is run and the previous snapshot is younger than
   * this interval, the system shows the delta comparison without
   * overwriting — preventing rapid reloads from producing useless
   * zero-delta snapshots. 12 hours by default (43200 seconds).
   */
  protected const SNAPSHOT_MIN_INTERVAL = 43200;

  /**
   * Analyzes cache tag invalidation counts with snapshot comparison.
   *
   * Detects the active cache tag checksum backend (Database, Redis, or
   * Memcache) and reads invalidation counts from the correct source.
   * Compares against the stored snapshot. The snapshot is only overwritten
   * when it is older than SNAPSHOT_MIN_INTERVAL (12h), so the reference
   * point stays fixed for at least 12 hours.
   *
   * Entity-specific tags (node:42, user:1, etc.) are excluded.
   *
   * @return array<string, mixed>
   *   Result array with tag invalidation and snapshot data.
   */
  protected function analyzeCacheTagInvalidations(): array {
    $now = time();

    // 1. Detect which backend handles cache tag invalidations.
    $backend_type = $this->detectCacheTagBackend();
    $backend = $this->analyzeTagBackend($backend_type);
    $results = $backend['results'];
    $errors = $backend['errors'];
    $warnings = $backend['warnings'];
    $notices = 0;

    // 2. Read tag data from the backend that stores the invalidations.
    $read = $this->readRelevantTagEntries($backend_type);
    $merged = $read['entries'];
    if (empty($merged)) {
      $results[] = $read['item'];
      return $this->createResult($results, $errors, $warnings, 0);
    }

    // The filtered current map (active backend values) for snapshots.
    $current = array_column($merged, 'invalidations', 'tag');
    $total_tags = count($current);
    $results[] = $this->buildTagSourcesItem($merged);

    // 3. Always load the stored snapshot.
    $stored = $this->state->get(self::SNAPSHOT_STATE_KEY) ?? [];
    $snapshot_tags = $stored['tags'] ?? [];
    $snapshot_ts = (int) ($stored['timestamp'] ?? 0);
    $has_snapshot = !empty($snapshot_tags) && $snapshot_ts > 0;
    $snapshot_age = $now - $snapshot_ts;

    // 4. Compare current vs stored snapshot, preserving source metadata.
    $comparison = $this->compareTagsWithSnapshot($merged, $snapshot_tags, $has_snapshot);
    $tags_data = $comparison['tags'];
    $total_inv = $comparison['total_invalidations'];
    $total_delta = $comparison['total_delta'];
    $avg_inv = $total_inv / $total_tags;

    $outlier_summary = $this->summarizeOutliers($tags_data, $has_snapshot, $total_delta, $total_tags, $avg_inv);
    array_push($results, ...$outlier_summary['results']);
    $errors += $outlier_summary['errors'];
    $warnings += $outlier_summary['warnings'];
    $notices += $outlier_summary['notices'];

    // Only overwrite snapshot when older than 12h.
    $should_save = !$has_snapshot
      || $snapshot_age >= self::SNAPSHOT_MIN_INTERVAL;

    $snap_meta = $this->buildSnapshotMeta($has_snapshot, $snapshot_ts, $now, $should_save);

    $results[] = $this->buildSnapshotStatusItem($has_snapshot, $should_save, $snapshot_age, $total_delta, $snap_meta);
    $results[] = $this->buildTagInvalidationDataItem($comparison, $total_tags, $avg_inv, $snap_meta);

    // Save snapshot only when interval has elapsed.
    if ($should_save) {
      $this->state->set(self::SNAPSHOT_STATE_KEY, [
        'timestamp' => $now,
        'tags' => $current,
      ]);
    }

    return $this->createResult(
      $results,
      $errors,
      $warnings,
      $notices
    );
  }

  /**
   * Reads the tag invalidations that are worth analyzing.
   *
   * @param string $backend_type
   *   One of the TAG_BACKEND_* constants.
   *
   * @return array{entries: list<array{tag: string, invalidations: int, source: string}>, item: array<string, mixed>}
   *   The merged entries without entity-specific tags (node:42, user:1), and
   *   the informational item that explains why there are none (an empty array
   *   when there are entries).
   */
  private function readRelevantTagEntries(string $backend_type): array {
    $active_tags = $this->readCacheTagsFromActiveBackend($backend_type);
    if (empty($active_tags)) {
      $unavailable_message = $this->getBackendUnavailableMessage($backend_type);
      return [
        'entries' => [],
        'item' => $this->createResultItem(
          'info',
          'CACHETAGS_UNAVAILABLE',
          $unavailable_message['message'],
          $unavailable_message['details']
        ),
      ];
    }

    // Merge all sources into a unified tag map with source metadata.
    $source_label = $backend_type === self::TAG_BACKEND_REDIS ? 'Redis' : 'Database';
    $merged = $this->mergeCacheTagSources([$source_label => $active_tags], $backend_type);
    $entries = $this->filterEntityIdTagEntries($merged);
    if (empty($entries)) {
      return [
        'entries' => [],
        'item' => $this->createResultItem(
          'info',
          'CACHETAGS_EMPTY',
          (string) $this->t('No relevant cache tags found (entity-specific tags like node:42 are excluded).'),
          []
        ),
      ];
    }
    return ['entries' => $entries, 'item' => []];
  }

  /**
   * Builds the snapshot metadata attached to the snapshot and data items.
   *
   * @param bool $has_snapshot
   *   Whether a previous snapshot exists.
   * @param int $snapshot_ts
   *   Timestamp of the previous snapshot.
   * @param int $now
   *   The current timestamp.
   * @param bool $should_save
   *   Whether the snapshot is overwritten by this run.
   *
   * @return array<string, mixed>
   *   The metadata.
   */
  private function buildSnapshotMeta(bool $has_snapshot, int $snapshot_ts, int $now, bool $should_save): array {
    return [
      'has_previous' => $has_snapshot,
      'snapshot_timestamp' => $snapshot_ts,
      'current_timestamp' => $now,
      'snapshot_age_seconds' => $now - $snapshot_ts,
      'snapshot_saved' => $should_save,
      'min_interval' => self::SNAPSHOT_MIN_INTERVAL,
    ];
  }

  /**
   * Reports the cache tag backend and the state of the cachetags table.
   *
   * @param string $backend_type
   *   One of the TAG_BACKEND_* constants.
   *
   * @return array{results: list<array<string, mixed>>, errors: int, warnings: int}
   *   The result items and the error and warning counts they carry.
   */
  private function analyzeTagBackend(string $backend_type): array {
    $backend_labels = [
      self::TAG_BACKEND_DATABASE => 'Database (MySQL/MariaDB)',
      self::TAG_BACKEND_REDIS => 'Redis',
      self::TAG_BACKEND_MEMCACHE => 'Memcache',
      self::TAG_BACKEND_UNKNOWN => 'Unknown',
    ];
    $backend_label = $backend_labels[$backend_type] ?? 'Unknown';

    $results = [];
    $errors = 0;
    $warnings = 0;
    $results[] = $this->createResultItem(
      'info',
      'CACHETAGS_BACKEND_DETECTED',
      $this->t('Cache tag invalidations backend: @backend.', [
        '@backend' => $backend_label,
      ]),
      [
        'backend_type' => $backend_type,
        'backend_class' => get_class($this->cacheTagsChecksum),
      ]
    );

    // The cachetags table is only used by the core database checksum: with
    // another backend, rows left in it are outdated and only reported.
    if ($backend_type === self::TAG_BACKEND_DATABASE) {
      // The real row count, entity-specific tags included: the read below
      // skips them and is capped.
      $bloat = $this->analyzeTagTableBloat($this->getCachetagsRowCount());
      $results[] = $bloat['item'];
      $warnings += (int) $bloat['warning_count'];
      $errors += (int) $bloat['error_count'];
    }
    else {
      $unused_rows = $this->getCachetagsRowCount();
      if ($unused_rows > 0) {
        $results[] = $this->createResultItem(
          'info',
          'CACHETAGS_TABLE_UNUSED',
          $this->t('The cachetags table has @count rows, but cache tag invalidations are stored in @backend. The table is not used and can be emptied.', [
            '@count' => number_format($unused_rows),
            '@backend' => $backend_type === self::TAG_BACKEND_UNKNOWN ? get_class($this->cacheTagsChecksum) : $backend_label,
          ]),
          [
            'total_tags' => $unused_rows,
            'backend_type' => $backend_type,
            'recommendation' => (string) $this->t('Truncate the cachetags table during maintenance.'),
          ]
        );
      }
    }

    return ['results' => $results, 'errors' => $errors, 'warnings' => $warnings];
  }

  /**
   * Builds the item that summarizes how many tags each source provided.
   *
   * @param list<array{tag: string, invalidations: int, source: string}> $merged
   *   Merged tag entries.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  private function buildTagSourcesItem(array $merged): array {
    $source_counts = $this->countTagsBySource($merged);
    $source_parts = [];
    foreach ($source_counts as $src => $count) {
      $source_parts[] = $this->plainText($this->t('@count from @source', [
        '@count' => $count,
        '@source' => $src,
      ]));
    }
    return $this->createResultItem(
      'info',
      'CACHETAGS_SOURCES',
      $this->t('Tag sources: @sources.', [
        '@sources' => implode(', ', $source_parts),
      ]),
      ['source_counts' => $source_counts]
    );
  }

  /**
   * Compares the current tag counts with the stored snapshot.
   *
   * @param list<array{tag: string, invalidations: int, source: string}> $merged
   *   Merged tag entries.
   * @param array<string, int> $snapshot_tags
   *   Invalidation counts of the stored snapshot, keyed by tag.
   * @param bool $has_snapshot
   *   Whether a usable snapshot exists; without one all deltas are zero.
   *
   * @return array{tags: list<array<string, mixed>>, total_invalidations: int, total_delta: int}
   *   The tags with their delta, sorted by delta then by total descending,
   *   and the totals.
   */
  private function compareTagsWithSnapshot(array $merged, array $snapshot_tags, bool $has_snapshot): array {
    $tags_data = [];
    $total_inv = 0;
    $total_delta = 0;

    foreach ($merged as $entry) {
      $tag = $entry['tag'];
      $inv = $entry['invalidations'];
      $snap_count = $snapshot_tags[$tag] ?? 0;
      $delta = $has_snapshot
        ? (int) max(0, $inv - $snap_count)
        : 0;
      $total_inv += $inv;
      $total_delta += $delta;

      $tags_data[] = [
        'tag' => $tag,
        'invalidations' => $inv,
        'delta' => $delta,
        'type' => $this->classifyCacheTag($tag),
        'source' => $entry['source'],
      ];
    }

    // Sort by delta desc, then by total desc.
    usort($tags_data, function (array $a, array $b): int {
      $dd = (int) $b['delta'] - (int) $a['delta'];
      return $dd !== 0
        ? $dd
        : (int) $b['invalidations'] - (int) $a['invalidations'];
    });

    return [
      'tags' => $tags_data,
      'total_invalidations' => $total_inv,
      'total_delta' => $total_delta,
    ];
  }

  /**
   * Calculates the invalidations per hour since the snapshot.
   *
   * @param bool $has_snapshot
   *   Whether a usable snapshot exists.
   * @param int $snapshot_age
   *   Age of the snapshot in seconds.
   * @param int $total_delta
   *   Invalidations since the snapshot.
   *
   * @return float
   *   The frequency, 0 when it cannot be computed.
   */
  private function calculateInvalidationFrequency(bool $has_snapshot, int $snapshot_age, int $total_delta): float {
    if (!$has_snapshot || $snapshot_age <= 0 || $total_delta <= 0) {
      return 0.0;
    }
    return $total_delta / ($snapshot_age / 3600);
  }

  /**
   * Detects the outlier tags and counts the findings they carry.
   *
   * @param array<int, array<string, mixed>> $tags_data
   *   Enriched tag data.
   * @param bool $has_snapshot
   *   Whether a previous snapshot exists.
   * @param int $total_delta
   *   Invalidations since the previous snapshot.
   * @param int $total_tags
   *   Number of analyzed tags.
   * @param float $avg_inv
   *   Average total invalidations per tag.
   *
   * @return array{results: list<array<string, mixed>>, errors: int, warnings: int, notices: int}
   *   The outlier result items and the counts they carry.
   */
  private function summarizeOutliers(array $tags_data, bool $has_snapshot, int $total_delta, int $total_tags, float $avg_inv): array {
    $summary = ['results' => [], 'errors' => 0, 'warnings' => 0, 'notices' => 0];
    $outliers = $this->detectOutliers($tags_data, $has_snapshot, $total_delta, $total_tags, $avg_inv);
    foreach ($this->collapseRebuildOutliers($outliers) as $outlier) {
      $summary['results'][] = $outlier['item'];
      $summary['warnings'] += (int) $outlier['warning_count'];
      $summary['errors'] += (int) $outlier['error_count'];
      $summary['notices'] += (int) ($outlier['notice_count'] ?? 0);
    }
    return $summary;
  }

  /**
   * Builds the main item with the totals and the per-tag data.
   *
   * @param array{tags: list<array<string, mixed>>, total_invalidations: int, total_delta: int} $comparison
   *   Output of compareTagsWithSnapshot().
   * @param int $total_tags
   *   Number of analyzed tags.
   * @param float $avg_inv
   *   Average total invalidations per tag.
   * @param array<string, mixed> $snap_meta
   *   Snapshot metadata.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  private function buildTagInvalidationDataItem(array $comparison, int $total_tags, float $avg_inv, array $snap_meta): array {
    $tags_data = $comparison['tags'];
    $total_inv = $comparison['total_invalidations'];
    $total_delta = $comparison['total_delta'];
    $frequency = $this->calculateInvalidationFrequency(
      $snap_meta['has_previous'],
      $snap_meta['snapshot_age_seconds'],
      $total_delta,
    );
    return $this->createResultItem(
      'info',
      'TAG_INVALIDATION_DATA',
      $this->t('@count cache tags, @total total invalidations (avg @avg/tag).', [
        '@count' => $total_tags,
        '@total' => number_format($total_inv),
        '@avg' => number_format($avg_inv, 1),
      ]),
      [
        'total_tags' => $total_tags,
        'total_invalidations' => $total_inv,
        'total_delta' => $total_delta,
        'average_invalidations' => round($avg_inv, 2),
        'frequency_per_hour' => round($frequency, 1),
        'tags' => $tags_data,
        'type_distribution' => $this->calculateTypeDistribution($tags_data),
        'snapshot' => $snap_meta,
      ]
    );
  }

  /**
   * Builds the item that tells how the snapshot was used.
   *
   * @param bool $has_snapshot
   *   Whether a previous snapshot exists.
   * @param bool $should_save
   *   Whether the snapshot is overwritten by this run.
   * @param int $snapshot_age
   *   Age of the previous snapshot in seconds.
   * @param int $total_delta
   *   Invalidations since the previous snapshot.
   * @param array<string, mixed> $snap_meta
   *   Snapshot metadata attached to the item.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  private function buildSnapshotStatusItem(bool $has_snapshot, bool $should_save, int $snapshot_age, int $total_delta, array $snap_meta): array {
    if (!$has_snapshot) {
      return $this->createResultItem(
        'info',
        'SNAPSHOT_FIRST',
        $this->t('First snapshot saved. Run the audit again to see deltas grow over time. Snapshot renews after @min.', [
          '@min' => $this->formatDuration(self::SNAPSHOT_MIN_INTERVAL),
        ]),
        $snap_meta
      );
    }
    if ($should_save) {
      return $this->createResultItem(
        'info',
        'SNAPSHOT_RENEWED',
        $this->t('Snapshot renewed (@age since previous). @delta invalidations occurred. New reference point saved.', [
          '@age' => $this->formatDuration($snapshot_age),
          '@delta' => number_format($total_delta),
        ]),
        $snap_meta
      );
    }
    return $this->createResultItem(
      'info',
      'SNAPSHOT_ACTIVE',
      $this->t('Comparing against snapshot from @age ago. @delta invalidations since then. Snapshot renews in @remaining.', [
        '@age' => $this->formatDuration($snapshot_age),
        '@delta' => number_format($total_delta),
        '@remaining' => $this->formatDuration(self::SNAPSHOT_MIN_INTERVAL - $snapshot_age),
      ]),
      $snap_meta
    );
  }

  /**
   * Filters out entity-specific tags from merged tag entries.
   *
   * Tags like node:42, user:1, taxonomy_term:15, paragraph:8
   * are excluded. Tags like node_list, config:system.site,
   * node_list:article are kept.
   *
   * @param list<array{tag: string, invalidations: int, source: string}> $entries
   *   Merged tag entries.
   *
   * @return list<array{tag: string, invalidations: int, source: string}>
   *   Filtered entries with entity ID tags removed.
   */
  private function filterEntityIdTagEntries(array $entries): array {
    return array_values(array_filter(
      $entries,
      fn(array $entry): bool => !preg_match('/' . self::ENTITY_ID_TAG_REGEX . '/', $entry['tag'])
    ));
  }

  /**
   * Detects outlier tags and returns their analysis results.
   *
   * @param array<int, array<string, mixed>> $tags_data
   *   Enriched tag data.
   * @param bool $has_previous
   *   Whether a previous snapshot exists.
   * @param int $total_delta
   *   Sum of all deltas.
   * @param int $total_tags
   *   Number of tags.
   * @param float $avg_inv
   *   Average all-time invalidations per tag.
   *
   * @return list<array<string, mixed>>
   *   Array of outlier results with item, warning_count, error_count.
   */
  private function detectOutliers(
    array $tags_data,
    bool $has_previous,
    int $total_delta,
    int $total_tags,
    float $avg_inv,
  ): array {
    $outliers = [];

    if ($has_previous && $total_delta > 0) {
      $avg_delta = $total_delta / $total_tags;
      foreach ($tags_data as $t) {
        if (((int) $t['delta']) <= 0) {
          continue;
        }
        $o = $this->analyzeTagOutlier(
          [
            'tag' => (string) $t['tag'],
            'invalidations' => (int) $t['delta'],
            'type' => (string) $t['type'],
          ],
          $avg_delta
        );
        if ($o !== NULL) {
          $outliers[] = $o;
        }
      }
      return $outliers;
    }

    foreach ($tags_data as $t) {
      $o = $this->analyzeTagOutlier(
        [
          'tag' => (string) $t['tag'],
          'invalidations' => (int) $t['invalidations'],
          'type' => (string) $t['type'],
        ],
        $avg_inv
      );
      if ($o !== NULL) {
        $outliers[] = $o;
      }
    }

    return $outliers;
  }

  /**
   * Replaces the outliers caused by cache rebuilds with one informational item.
   *
   * Rebuild outliers are the REBUILD_TAGS and the tags invalidated exactly as
   * many times as at least REBUILD_GROUP_MIN - 1 other outliers.
   *
   * @param list<array<string, mixed>> $outliers
   *   Outliers from detectOutliers().
   *
   * @return list<array<string, mixed>>
   *   The other outliers, followed by the rebuild summary when there is one.
   */
  private function collapseRebuildOutliers(array $outliers): array {
    $group_sizes = array_count_values(array_map(
      fn (array $outlier): int => (int) $outlier['item']['details']['invalidations'],
      $outliers,
    ));
    $kept = [];
    $rebuild = [];
    foreach ($outliers as $outlier) {
      $details = $outlier['item']['details'];
      if (in_array($details['tag'], self::REBUILD_TAGS, TRUE)
        || $group_sizes[(int) $details['invalidations']] >= self::REBUILD_GROUP_MIN) {
        $rebuild[(string) $details['tag']] = (int) $details['invalidations'];
      }
      else {
        $kept[] = $outlier;
      }
    }
    if ($rebuild === []) {
      return $kept;
    }

    arsort($rebuild);
    $kept[] = [
      'item' => $this->createResultItem(
        'info',
        'TAG_REBUILD_INVALIDATIONS',
        $this->t('@count cache tags are invalidated by cache and router rebuilds (drush cr, module installs, deployments): @tags.', [
          '@count' => count($rebuild),
          '@tags' => implode(', ', array_map(
            fn (string $tag, int $count): string => $tag . ' (' . $count . ')',
            array_keys($rebuild),
            $rebuild,
          )),
        ]),
        ['tags' => $rebuild],
      ),
      'warning_count' => 0,
      'error_count' => 0,
    ];
    return $kept;
  }

  /**
   * Detects which backend handles cache tag invalidation checksums.
   *
   * Inspects the active `cache_tags.invalidator.checksum` service class
   * to determine if it is the core database implementation, Redis, or
   * Memcache.
   *
   * @return string
   *   One of the TAG_BACKEND_* constants.
   */
  protected function detectCacheTagBackend(): string {
    $class = get_class($this->cacheTagsChecksum);

    // Redis: Drupal\redis\Cache\RedisCacheTagsChecksum.
    if (str_contains($class, 'redis') || str_contains($class, 'Redis')) {
      return self::TAG_BACKEND_REDIS;
    }

    // Memcache: Drupal\memcache\Cache\TimestampCacheTagsChecksum
    // or Drupal\memcache\Cache\MemcacheCacheTagsChecksum.
    if (str_contains($class, 'memcache') || str_contains($class, 'Memcache')) {
      return self::TAG_BACKEND_MEMCACHE;
    }

    // Core database: Drupal\Core\Cache\DatabaseCacheTagsChecksum.
    if (str_contains($class, 'Database')) {
      return self::TAG_BACKEND_DATABASE;
    }

    return self::TAG_BACKEND_UNKNOWN;
  }

  /**
   * Reads cache tag invalidation counts from the active backend.
   *
   * Dispatches to the appropriate reader method based on the detected
   * backend type.
   *
   * @param string $backend_type
   *   The detected backend type (TAG_BACKEND_* constant).
   *
   * @return array<string, int>|null
   *   Map of tag => invalidation count, or NULL if unavailable.
   */
  protected function readCacheTagsFromActiveBackend(string $backend_type): ?array {
    return match ($backend_type) {
      self::TAG_BACKEND_REDIS => $this->readCacheTagsFromRedis(),
      self::TAG_BACKEND_DATABASE => $this->readCacheTagsFromDatabase(),
      // Memcache cannot list its keys, and an unknown backend cannot be read.
      default => NULL,
    };
  }

  /**
   * Merges cache tag data from multiple backends into a unified list.
   *
   * Each tag gets the invalidation count from the active backend when
   * available. Tags only present in non-active backends are marked as
   * stale. The source field shows where the data originates.
   *
   * @param array<string, array<string, int>> $sources
   *   Tag data keyed by source label. Each value is tag => count.
   * @param string $active_backend
   *   The detected active backend type (TAG_BACKEND_* constant).
   *
   * @return list<array{tag: string, invalidations: int, source: string}>
   *   Unified list of tag entries with source metadata.
   */
  protected function mergeCacheTagSources(array $sources, string $active_backend): array {
    // Determine which source label corresponds to the active backend.
    $active_label = match ($active_backend) {
      self::TAG_BACKEND_REDIS => 'Redis',
      self::TAG_BACKEND_MEMCACHE => 'Memcache',
      self::TAG_BACKEND_DATABASE => 'Database',
      default => 'Database',
    };

    // Collect all unique tag names across all sources.
    $all_tags = [];
    foreach ($sources as $source_label => $tags) {
      foreach (array_keys($tags) as $tag) {
        $all_tags[$tag] = TRUE;
      }
    }

    $merged = [];
    foreach (array_keys($all_tags) as $tag) {
      $in_sources = [];
      foreach ($sources as $source_label => $tags) {
        if (isset($tags[$tag])) {
          $in_sources[$source_label] = $tags[$tag];
        }
      }

      // Determine the display source and invalidation count.
      if (isset($in_sources[$active_label])) {
        // Tag exists in the active backend — use its value.
        $source = $active_label;
        $inv = $in_sources[$active_label];
      }
      else {
        // Tag only exists in non-active backends (stale/residual data).
        $stale_source = array_key_first($in_sources);
        if ($stale_source === NULL) {
          continue;
        }
        $source = $stale_source . ' (stale)';
        $inv = $in_sources[$stale_source];
      }

      $merged[] = [
        'tag' => $tag,
        'invalidations' => $inv,
        'source' => $source,
      ];
    }

    return $merged;
  }

  /**
   * Counts how many tags come from each source.
   *
   * @param list<array{tag: string, invalidations: int, source: string}> $merged
   *   The merged tag list.
   *
   * @return array<string, int>
   *   Source label => count map.
   */
  protected function countTagsBySource(array $merged): array {
    $counts = [];
    foreach ($merged as $entry) {
      $source = $entry['source'];
      $counts[$source] = ($counts[$source] ?? 0) + 1;
    }
    arsort($counts);
    return $counts;
  }

  /**
   * Reads cache tag invalidation counts from Redis using SCAN + MGET.
   *
   * Uses the same prefix as RedisCacheTagsChecksum to find all keys
   * matching `{prefix}:cachetags:*`, then reads their integer values.
   *
   * @return array<string, int>|null
   *   Map of tag => invalidation count, or NULL if unavailable.
   */
  protected function readCacheTagsFromRedis(): ?array {
    try {
      $prefix = $this->getRedisCacheTagPrefix();
      if ($prefix === NULL) {
        return NULL;
      }

      $client = $this->getRedisClient();
      if ($client === NULL) {
        return NULL;
      }

      $pattern = $prefix . ':cachetags:*';
      $prefix_length = strlen($prefix . ':cachetags:');

      // Keys are scanned (non-blocking) and read in batches. Like the
      // database read, entity-specific tags, most of the keys of a large
      // site, are skipped before reading their values, and at most
      // TAG_COUNT_HARD_CAP tags are kept, so millions of keys do not
      // exhaust PHP's memory limit. The client is a PhpRedis, Predis or
      // Relay instance, which PHPStan cannot infer.
      $tags = [];
      // PhpRedis scan() modifies $iterator by reference: starts at NULL,
      // returns 0 when iteration is complete. PHPStan cannot track the
      // by-reference mutation, so we use an int type and check !== 0.
      /** @var int|null $iterator */
      $iterator = NULL;
      do {
        /** @var list<string>|false $batch */
        $batch = $client->scan($iterator, $pattern, 500);
        $keys = [];
        foreach ($batch ?: [] as $key) {
          if (!preg_match('/' . self::ENTITY_ID_TAG_REGEX . '/', $key)) {
            $keys[] = $key;
          }
        }
        $keys = array_slice($keys, 0, self::TAG_COUNT_HARD_CAP - count($tags));
        if ($keys) {
          /** @var list<string|null>|false $values */
          $values = $client->mget($keys);
          if (!is_array($values)) {
            return NULL;
          }
          foreach ($keys as $index => $key) {
            $tags[substr($key, $prefix_length)] = (int) ($values[$index] ?? 0);
          }
        }
      } while ($iterator !== 0 && count($tags) < self::TAG_COUNT_HARD_CAP);

      return $tags;
    }
    catch (\Throwable $e) {
      // Catch Throwable (not just Exception) to also handle Error/TypeError
      // raised by Redis client API mismatches across PhpRedis/Predis/Relay
      // versions. Returning NULL lets callers fall back gracefully instead
      // of fatal-erroring the whole page.
      return NULL;
    }
  }

  /**
   * Gets the Redis cache tag key prefix.
   *
   * Reads the `cache_prefix` setting to determine the prefix used by
   * RedisCacheTagsChecksum for its key pattern `{prefix}:cachetags:{tag}`.
   *
   * @return string|null
   *   The prefix string, or NULL if it cannot be determined.
   */
  protected function getRedisCacheTagPrefix(): ?string {
    $cache_prefix = Settings::get('cache_prefix', '');

    if (is_string($cache_prefix) && $cache_prefix !== '') {
      return $cache_prefix;
    }

    if (is_array($cache_prefix)) {
      if (isset($cache_prefix['default']) && $cache_prefix['default'] !== FALSE) {
        return (string) $cache_prefix['default'];
      }
    }

    // Fallback: use the same logic as RedisPrefixTrait.
    return Settings::getApcuPrefix('redis', $this->appRoot);
  }

  /**
   * Gets the Redis client instance.
   *
   * Tries multiple strategies for cross-version compatibility with the
   * drupal/redis contrib module:
   *
   * 1. Read the already-initialized client from the cache tags checksum
   *    service. When the site uses Redis for cache tags this is the most
   *    reliable path: the service holds a live client and bypasses
   *    ClientFactory entirely, avoiding API drift in that class
   *    (e.g. methods being declared static in some versions and
   *    non-static in others, which can fatal-error PHP 8 sites).
   * 2. Fall back to redis.factory. Wrapped in Throwable so any incompatible
   *    method signature degrades gracefully instead of crashing the page.
   *
   * @return mixed
   *   The Redis client (PhpRedis, Predis, or Relay), or NULL if unavailable.
   */
  protected function getRedisClient(): mixed {
    // Preferred path: pull the live client out of RedisCacheTagsChecksum.
    try {
      $checksum = $this->cacheTagsChecksum;
      if (property_exists($checksum, 'client')) {
        // The Redis module exposes no getter for the client, and its
        // ClientFactory API changed between versions, so the live client is
        // read from the checksum service. Since PHP 8.1 reflected properties
        // are accessible without setAccessible(), deprecated as of PHP 8.5.
        $reflection = new \ReflectionObject($checksum);
        $property = $reflection->getProperty('client');
        $client = $property->getValue($checksum);
        if (is_object($client)) {
          return $client;
        }
      }
    }
    catch (\Throwable $e) {
      // Fall through to the legacy factory path.
    }

    // Legacy fallback: redis.factory service.
    try {
      $factory = $this->redisFactory;
      if ($factory !== NULL
        && method_exists($factory, 'hasClient')
        && method_exists($factory, 'getClient')
        && $factory->hasClient()
      ) {
        return $factory->getClient();
      }
    }
    catch (\Throwable $e) {
      // Redis not available or factory in an unexpected state.
    }

    return NULL;
  }

  /**
   * Reads cache tag invalidation counts from the database cachetags table.
   *
   * This is the original behavior for sites using the core database
   * backend for cache tag checksums.
   *
   * Entity-specific tags (node:42, user:1...), which are most of the rows of
   * a large table and are not analyzed, are filtered out in the query, and
   * at most self::TAG_COUNT_HARD_CAP of the most invalidated tags are read,
   * so a table with millions of rows does not exhaust PHP's memory limit.
   * Use getCachetagsRowCount() for the real, uncapped row count.
   *
   * @return array<string, int>|null
   *   Map of tag => invalidation count, or NULL if unavailable.
   */
  protected function readCacheTagsFromDatabase(): ?array {
    try {
      $result = $this->database->select('cachetags', 'ct')
        ->fields('ct', ['tag', 'invalidations'])
        ->condition('ct.tag', self::ENTITY_ID_TAG_REGEX, 'NOT REGEXP')
        ->orderBy('ct.invalidations', 'DESC')
        ->range(0, self::TAG_COUNT_HARD_CAP)
        ->execute();
      if ($result === NULL) {
        return NULL;
      }
      $tags = [];
      foreach ($result as $row) {
        $tags[$row->tag] = (int) $row->invalidations;
      }
      return $tags;
    }
    catch (\Throwable $e) {
      return NULL;
    }
  }

  /**
   * Returns the exact number of rows in the cachetags table.
   *
   * A cheap COUNT(*) query, used to accurately report table bloat even
   * when readCacheTagsFromDatabase() caps how many rows it enumerates.
   *
   * @return int
   *   Row count, or 0 if the table is unavailable.
   */
  protected function getCachetagsRowCount(): int {
    try {
      return (int) $this->database->select('cachetags')->countQuery()->execute()?->fetchField();
    }
    catch (\Throwable $e) {
      return 0;
    }
  }

  /**
   * Returns a backend-specific unavailability message.
   *
   * @param string $backend_type
   *   The detected backend type.
   *
   * @return array{message: string, details: array<string, mixed>}
   *   Array with 'message' and 'details' keys.
   */
  protected function getBackendUnavailableMessage(string $backend_type): array {
    if ($backend_type === self::TAG_BACKEND_MEMCACHE) {
      return [
        'message' => (string) $this->t('Cache tag invalidation tracking uses Memcache. Memcache does not support key enumeration, so a full listing of cache tags and their invalidation counts is not available. Memcache uses timestamps (not counters) for invalidation, which means tags that are evicted get automatically re-invalidated on next access — a safe but opaque approach.'),
        'details' => [
          'backend_type' => self::TAG_BACKEND_MEMCACHE,
          'limitation' => 'Memcache protocol does not support SCAN or KEYS operations to enumerate stored tags.',
          'recommendation' => (string) $this->t('For detailed tag invalidation analysis, consider using Redis as the cache tag backend, or inspect your application logs for invalidation patterns.'),
        ],
      ];
    }

    if ($backend_type === self::TAG_BACKEND_REDIS) {
      return [
        'message' => (string) $this->t('Redis cache tag data is unavailable. The Redis client may not be connected or the cachetags keys could not be read.'),
        'details' => [
          'backend_type' => self::TAG_BACKEND_REDIS,
          'recommendation' => (string) $this->t('Verify Redis connectivity and that the redis module is properly configured in settings.php.'),
        ],
      ];
    }

    if ($backend_type === self::TAG_BACKEND_UNKNOWN) {
      return [
        'message' => $this->plainText($this->t('Cache tag invalidations are stored by @class, which the audit cannot read, so their invalidation counts are not available.', [
          '@class' => get_class($this->cacheTagsChecksum),
        ])),
        'details' => [
          'backend_type' => $backend_type,
          'backend_class' => get_class($this->cacheTagsChecksum),
        ],
      ];
    }

    return [
      'message' => (string) $this->t('The cachetags table is not available. Cache tag invalidation data could not be read.'),
      'details' => [
        'backend_type' => $backend_type,
        'recommendation' => (string) $this->t('Check database connectivity and ensure the cachetags table exists.'),
      ],
    ];
  }

  /**
   * Formats a duration in seconds as a human-readable string.
   *
   * @param int $seconds
   *   Duration in seconds.
   *
   * @return string
   *   Formatted string like "2 h 30 min", "45 min", or "30 s".
   */
  private function formatDuration(int $seconds): string {
    if ($seconds < 60) {
      return $this->plainText($this->t('@sec s', ['@sec' => $seconds]));
    }
    $hours = (int) floor($seconds / 3600);
    $minutes = (int) floor(($seconds % 3600) / 60);
    if ($hours > 0 && $minutes > 0) {
      return $this->plainText($this->t('@h h @m min', [
        '@h' => $hours,
        '@m' => $minutes,
      ]));
    }
    if ($hours > 0) {
      return $this->plainText($this->t('@h h', ['@h' => $hours]));
    }
    return $this->plainText($this->t('@m min', ['@m' => $minutes]));
  }

  /**
   * Classifies a cache tag into a human-readable type.
   *
   * @param string $tag
   *   The cache tag string.
   *
   * @return string
   *   The classification label.
   */
  protected function classifyCacheTag(string $tag): string {
    foreach (self::TAG_TYPE_PATTERNS as $pattern => $label) {
      if (preg_match($pattern, $tag)) {
        return $label;
      }
    }
    return 'Other';
  }

  /**
   * Analyzes the cachetags table size for potential bloat.
   *
   * @param int $total_tags
   *   Total number of rows in the cachetags table.
   *
   * @return array<string, mixed>
   *   Array with 'item', 'warning_count', and 'error_count'.
   */
  private function analyzeTagTableBloat(int $total_tags): array {
    if ($total_tags >= self::TAG_COUNT_ERROR_THRESHOLD) {
      return [
        'item' => $this->createResultItem(
          'error',
          'CACHETAGS_TABLE_BLOAT',
          $this->t('The cachetags table has @count rows. This indicates significant table bloat that may impact database performance.', [
            '@count' => number_format($total_tags),
          ]),
          [
            'total_tags' => $total_tags,
            'threshold' => self::TAG_COUNT_ERROR_THRESHOLD,
            'recommendation' => (string) $this->t('Consider truncating the cachetags table during maintenance. Core issue #3097393 tracks automatic cleanup.'),
          ]
        ),
        'warning_count' => 0,
        'error_count' => 1,
      ];
    }

    if ($total_tags >= self::TAG_COUNT_WARNING_THRESHOLD) {
      return [
        'item' => $this->createResultItem(
          'warning',
          'CACHETAGS_TABLE_GROWING',
          $this->t('The cachetags table has @count rows. This is above the typical range and may grow over time.', [
            '@count' => number_format($total_tags),
          ]),
          [
            'total_tags' => $total_tags,
            'threshold' => self::TAG_COUNT_WARNING_THRESHOLD,
            'recommendation' => (string) $this->t('Monitor table growth. Sites with volatile custom entities can accumulate thousands of rows.'),
          ]
        ),
        'warning_count' => 1,
        'error_count' => 0,
      ];
    }

    return [
      'item' => $this->createResultItem(
        'info',
        'CACHETAGS_TABLE_SIZE_OK',
        $this->t('The cachetags table has @count rows, within normal range.', [
          '@count' => number_format($total_tags),
        ]),
        ['total_tags' => $total_tags]
      ),
      'warning_count' => 0,
      'error_count' => 0,
    ];
  }

  /**
   * Calculates the distribution of tags by type.
   *
   * @param array<int, array<string, mixed>> $tags_data
   *   Array of tag data with type classification.
   *
   * @return array<string, array{count: int, total_invalidations: int, total_delta: int, sources: array<string, int>}>
   *   Distribution data keyed by type label.
   */
  private function calculateTypeDistribution(array $tags_data): array {
    $distribution = [];
    foreach ($tags_data as $tag_info) {
      $type = $tag_info['type'];
      if (!isset($distribution[$type])) {
        $distribution[$type] = [
          'count' => 0,
          'total_invalidations' => 0,
          'total_delta' => 0,
          'sources' => [],
        ];
      }
      $distribution[$type]['count']++;
      $distribution[$type]['total_invalidations'] += $tag_info['invalidations'];
      $distribution[$type]['total_delta'] += $tag_info['delta'] ?? 0;
      $source = $tag_info['source'] ?? 'Unknown';
      $distribution[$type]['sources'][$source] = ($distribution[$type]['sources'][$source] ?? 0) + 1;
    }
    // Sort by total delta desc, then total invalidations.
    uasort($distribution, function ($a, $b) {
      if ($a['total_delta'] !== $b['total_delta']) {
        return $b['total_delta'] - $a['total_delta'];
      }
      return $b['total_invalidations'] - $a['total_invalidations'];
    });
    return $distribution;
  }

  /**
   * Analyzes a single tag for outlier invalidation behavior.
   *
   * @param array{tag: string, invalidations: int, type: string} $tag_info
   *   The tag data.
   * @param float $avg_invalidations
   *   The average invalidation count across all tags.
   *
   * @return array<string, mixed>|null
   *   Array with 'item', 'warning_count', 'error_count',
   *   or NULL if not an outlier.
   */
  private function analyzeTagOutlier(
    array $tag_info,
    float $avg_invalidations,
  ): ?array {
    // Only flag if average is meaningful and tag exceeds threshold.
    if ($avg_invalidations <= 0) {
      return NULL;
    }

    $ratio = $tag_info['invalidations'] / $avg_invalidations;

    if ($ratio >= self::INVALIDATION_ERROR_MULTIPLIER) {
      return [
        'item' => $this->createResultItem(
          'warning',
          'TAG_EXCESSIVE_INVALIDATIONS',
          $this->t('Cache tag "@tag" has @count invalidations (@ratio× the average). This tag is likely causing excessive cache clearing.', [
            '@tag' => $tag_info['tag'],
            '@count' => number_format($tag_info['invalidations']),
            '@ratio' => number_format($ratio, 1),
          ]),
          [
            'tag' => $tag_info['tag'],
            'invalidations' => $tag_info['invalidations'],
            'average' => round($avg_invalidations, 2),
            'ratio' => round($ratio, 1),
            'type' => $tag_info['type'],
            'recommendation' => $this->getTagRecommendation($tag_info['tag']),
          ]
        ),
        'warning_count' => 1,
        'error_count' => 0,
      ];
    }

    if ($ratio >= self::INVALIDATION_WARNING_MULTIPLIER) {
      return [
        'item' => $this->createResultItem(
          'notice',
          'TAG_HIGH_INVALIDATIONS',
          $this->t('Cache tag "@tag" has @count invalidations (@ratio× the average), which is higher than typical.', [
            '@tag' => $tag_info['tag'],
            '@count' => number_format($tag_info['invalidations']),
            '@ratio' => number_format($ratio, 1),
          ]),
          [
            'tag' => $tag_info['tag'],
            'invalidations' => $tag_info['invalidations'],
            'average' => round($avg_invalidations, 2),
            'ratio' => round($ratio, 1),
            'type' => $tag_info['type'],
            'recommendation' => $this->getTagRecommendation($tag_info['tag']),
          ]
        ),
        'warning_count' => 0,
        'error_count' => 0,
        'notice_count' => 1,
      ];
    }

    return NULL;
  }

  /**
   * Gets a specific recommendation for a known problematic cache tag.
   *
   * @param string $tag
   *   The cache tag string.
   *
   * @return string
   *   A recommendation string.
   */
  protected function getTagRecommendation(string $tag): string {
    if ($tag === 'node_list') {
      return (string) $this->t('The "node_list" tag is invalidated on every node save. Use bundle-specific tags like "node_list:article" via the views_custom_cache_tag module. See core issue #3055371.');
    }
    if ($tag === 'taxonomy_term_list') {
      return (string) $this->t('The "taxonomy_term_list" tag is invalidated on every term save. Use vocabulary-specific tags like "taxonomy_term_list:tags".');
    }
    if ($tag === '4xx-response') {
      return (string) $this->t('High 4xx-response invalidations may indicate frequent 404 errors causing cache churn. Check your watchdog logs for 404 patterns.');
    }
    if ($tag === 'rendered') {
      return (string) $this->t('The "rendered" tag is invalidated on nearly every cache clear. Avoid using it directly; prefer specific entity or config tags.');
    }
    if (str_starts_with($tag, 'config:')) {
      return (string) $this->t('Frequent config tag invalidation may indicate configuration being saved programmatically in a loop.');
    }
    return (string) $this->t('Investigate why this tag is invalidated more frequently than expected. Check for bulk operations or programmatic saves.');
  }

  /**
   * Gets the cache bins that benefit most from a fast backend.
   *
   * These bins (Redis, Memcache, APCu) are hit frequently and their
   * performance has a direct impact on page load times.
   *
   * @return array<string, string>
   *   Bin descriptions keyed by bin name.
   */
  protected function getHighTrafficBins(): array {
    return [
      'cache_default' => (string) $this->t('General default cache'),
      'cache_render' => (string) $this->t('Render cache (page fragments)'),
      'cache_dynamic_page_cache' => (string) $this->t('Dynamic page cache'),
      'cache_page' => (string) $this->t('Full page cache for anonymous users'),
      'cache_entity' => (string) $this->t('Entity cache'),
      'cache_discovery' => (string) $this->t('Plugin and service discovery'),
      'cache_data' => (string) $this->t('Persistent data cache'),
    ];
  }

  /**
   * Gets the translated message and recommendation of each tag pattern.
   *
   * @return array<string, array{message: string, recommendation: string}>
   *   The texts, keyed by pattern ID (see TAG_USAGE_PATTERNS).
   */
  protected function getTagPatternTexts(): array {
    return [
      'generic_node_list' => [
        'message' => (string) $this->t('Generic "node_list" tag causes invalidation on ANY node save'),
        'recommendation' => (string) $this->t('Use "node_list:{bundle}" (e.g., "node_list:article") for targeted invalidation'),
      ],
      'generic_taxonomy_list' => [
        'message' => (string) $this->t('Generic "taxonomy_term_list" tag invalidates on ANY term save'),
        'recommendation' => (string) $this->t('Use "taxonomy_term_list:{vocabulary}" for targeted invalidation'),
      ],
      'rendered_tag' => [
        'message' => (string) $this->t('"rendered" tag invalidates on nearly every cache clear'),
        'recommendation' => (string) $this->t('Use specific entity or config cache tags instead of "rendered"'),
      ],
      'generic_config_tag' => [
        'message' => (string) $this->t('Generic "config" tag invalidates on ANY config change'),
        'recommendation' => (string) $this->t('Use specific config tag like "config:system.site"'),
      ],
      'max_age_zero' => [
        'message' => (string) $this->t('Cache max-age set to 0 disables caching entirely'),
        'recommendation' => (string) $this->t('Use lazy_builder for dynamic content instead of disabling cache'),
      ],
      'cache_kill_switch' => [
        'message' => (string) $this->t('Page cache kill switch disables page caching for entire request'),
        'recommendation' => (string) $this->t('Use cache contexts or lazy_builder instead of kill switch'),
      ],
      'cache_clear_all' => [
        'message' => (string) $this->t('Programmatic cache clear is very expensive'),
        'recommendation' => (string) $this->t('Use Cache::invalidateTags() for targeted invalidation'),
      ],
      'permanent_no_tags' => [
        'message' => (string) $this->t('Permanent cache without tags may serve stale content indefinitely'),
        'recommendation' => (string) $this->t('Add cache tags so content can be invalidated when data changes'),
      ],
    ];
  }

  /**
   * Scans file content for cache tag usage patterns.
   *
   * @param string $content
   *   The file content to scan.
   * @param string $file_relative
   *   The relative file path.
   * @param array<int, mixed> $results
   *   Results array to append to.
   * @param array<string, int> $counters
   *   Counters array with errors, warnings, notices keys.
   */
  private function scanFileForTagPatterns(string $content, string $file_relative, array &$results, array &$counters): void {
    $texts = $this->getTagPatternTexts();
    foreach (self::TAG_USAGE_PATTERNS as $pattern_id => $pattern_config) {
      if (!preg_match_all($pattern_config['pattern'], $content, $matches, PREG_OFFSET_CAPTURE)) {
        continue;
      }

      foreach ($matches[0] as $match) {
        if (!empty($pattern_config['cache_array']) && !$this->isInsideCacheArray($content, (int) $match[1])) {
          continue;
        }
        $line = substr_count(substr($content, 0, (int) $match[1]), "\n") + 1;
        $severity = $pattern_config['severity'];

        $results[] = $this->createResultItem(
          $severity,
          $pattern_config['code'],
          $texts[$pattern_id]['message'],
          [
            'file' => $file_relative,
            'line' => $line,
            'pattern_id' => $pattern_id,
            'recommendation' => $texts[$pattern_id]['recommendation'],
          ]
        );

        $this->incrementSeverityCounter($counters, $severity);
      }
    }
  }

  /**
   * Increments the appropriate severity counter.
   *
   * @param array<string, int> $counters
   *   Counters array with errors, warnings, notices keys.
   * @param string $severity
   *   The severity level.
   */
  private function incrementSeverityCounter(array &$counters, string $severity): void {
    match ($severity) {
      'error' => $counters['errors']++,
      'warning' => $counters['warnings']++,
      'notice' => $counters['notices']++,
      // Informational and acknowledged items are not counted.
      default => NULL,
    };
  }

  /**
   * Calculates scores for all analyzed factors.
   *
   * @param array<string, mixed> $files
   *   The analysis results keyed by section.
   *
   * @return array<string, mixed>
   *   Score data with factors.
   */
  protected function calculateScores(array $files): array {
    return [
      'factors' => [
        'backend_config' => $this->calculateBackendConfigFactor($files),
        'bin_config' => $this->calculateBinConfigFactor($files),
        'tag_usage' => $this->calculateTagUsageFactor($files),
      ],
    ];
  }

  /**
   * Calculates the backend configuration score factor.
   *
   * @param array<string, mixed> $files
   *   The analysis results keyed by section.
   *
   * @return array<string, mixed>
   *   Score factor array with score, weight, label, and description.
   */
  private function calculateBackendConfigFactor(array $files): array {
    $backend_data = $files['backend_config'] ?? [];
    $errors = $backend_data['summary']['errors'] ?? 0;
    $warnings = $backend_data['summary']['warnings'] ?? 0;
    $score = $this->computeScoreFromIssues($errors, 25, 0, $warnings, 20, 40);

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['backend_config'],
      'label' => (string) $this->t('Cache Backend'),
      'description' => $this->describeIssues(
        $errors,
        $this->plainText($this->t('@count critical cache configuration issues', ['@count' => $errors])),
        $warnings,
        $this->plainText($this->t('@count cache backend warnings', ['@count' => $warnings])),
        (string) $this->t('Cache backend properly configured'),
      ),
    ];
  }

  /**
   * Calculates the bin configuration score factor.
   *
   * @param array<string, mixed> $files
   *   The analysis results keyed by section.
   *
   * @return array<string, mixed>
   *   Score factor array with score, weight, label, and description.
   */
  private function calculateBinConfigFactor(array $files): array {
    $bin_data = $files['bin_config'] ?? [];
    $warnings = $bin_data['summary']['warnings'] ?? 0;
    $score = 100;
    if ($warnings > 0) {
      $score = max(40, 100 - ($warnings * 15));
    }

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['bin_config'],
      'label' => (string) $this->t('Cache Bins'),
      'description' => $warnings > 0
        ? $this->plainText($this->t('@count high-traffic bins on database backend', ['@count' => $warnings]))
        : (string) $this->t('All cache bins properly configured'),
    ];
  }

  /**
   * Calculates the tag usage score factor.
   *
   * @param array<string, mixed> $files
   *   The analysis results keyed by section.
   *
   * @return array<string, mixed>
   *   Score factor array with score, weight, label, and description.
   */
  private function calculateTagUsageFactor(array $files): array {
    $tag_data = $files['tag_usage'] ?? [];
    $errors = $tag_data['summary']['errors'] ?? 0;
    $warnings = $tag_data['summary']['warnings'] ?? 0;
    $score = $this->computeScoreFromIssues($errors, 25, 0, $warnings, 15, 40);

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['tag_usage'],
      'label' => (string) $this->t('Cache Tag Usage'),
      'description' => $this->describeIssues(
        $errors,
        $this->plainText($this->t('@count critical cache tag issues', ['@count' => $errors])),
        $warnings,
        $this->plainText($this->t('@count cache tag warnings', ['@count' => $warnings])),
        (string) $this->t('Cache tags used correctly'),
      ),
    ];
  }

  /**
   * Computes a score based on error and warning counts.
   *
   * Errors and warnings are subtracted together, each with its own penalty
   * per occurrence, so fixing an issue never lowers the score. The floor is
   * the error floor when there are errors, and the warning floor otherwise.
   *
   * @param int $errors
   *   Number of errors.
   * @param int $errorPenalty
   *   Penalty points per error.
   * @param int $errorFloor
   *   Minimum score when errors exist.
   * @param int $warnings
   *   Number of warnings.
   * @param int $warningPenalty
   *   Penalty points per warning.
   * @param int $warningFloor
   *   Minimum score when warnings exist.
   *
   * @return int
   *   Calculated score between the floor and 100.
   */
  private function computeScoreFromIssues(
    int $errors,
    int $errorPenalty,
    int $errorFloor,
    int $warnings,
    int $warningPenalty,
    int $warningFloor,
  ): int {
    $floor = $errors > 0 ? $errorFloor : $warningFloor;
    return max($floor, 100 - ($errors * $errorPenalty) - ($warnings * $warningPenalty));
  }

  /**
   * Generates a description string based on error and warning counts.
   *
   * Returns the error message if errors exist, the warning message
   * if warnings exist, or the success message if neither.
   *
   * @param int $errors
   *   Number of errors.
   * @param string $errorMessage
   *   Message to display when errors exist.
   * @param int $warnings
   *   Number of warnings.
   * @param string $warningMessage
   *   Message to display when warnings exist.
   * @param string $successMessage
   *   Message to display when no issues exist.
   *
   * @return string
   *   The appropriate description string.
   */
  private function describeIssues(
    int $errors,
    string $errorMessage,
    int $warnings,
    string $warningMessage,
    string $successMessage,
  ): string {
    if ($errors > 0) {
      return $errorMessage;
    }
    if ($warnings > 0) {
      return $warningMessage;
    }
    return $successMessage;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   Audit check definitions keyed by check ID.
   */
  public function getAuditChecks(): array {
    return [
      // Sections that affect score - use faceted lists.
      'backend_issues' => [
        'label' => $this->t('Cache Backend Issues'),
        'description' => $this->t('Issues with the default cache backend, page cache configuration, and cache module availability.'),
        'file_key' => 'backend_config',
        'affects_score' => TRUE,
        'score_factor_key' => 'backend_config',
        'weight' => self::SCORE_WEIGHTS['backend_config'],
      ],
      'bin_issues' => [
        'label' => $this->t('Cache Bin Issues'),
        'description' => $this->t('High-traffic cache bins using slow database backend instead of Redis or Memcache.'),
        'file_key' => 'bin_config',
        'affects_score' => TRUE,
        'score_factor_key' => 'bin_config',
        'weight' => self::SCORE_WEIGHTS['bin_config'],
      ],
      'tag_issues' => [
        'label' => $this->t('Cache Tag Usage Issues'),
        'description' => $this->t('Problematic cache tag patterns in custom code: generic list tags, max-age zero, kill switch usage, missing tags on permanent cache.'),
        'file_key' => 'tag_usage',
        'affects_score' => TRUE,
        'score_factor_key' => 'tag_usage',
        'weight' => self::SCORE_WEIGHTS['tag_usage'],
      ],
      // Informational sections - no score impact.
      'bin_inventory' => [
        'label' => $this->t('Cache Bin Inventory'),
        'description' => $this->t('Complete list of active cache bins with their backend assignments.'),
        'file_key' => 'bin_config',
        'affects_score' => FALSE,
      ],
      'backend_status' => [
        'label' => $this->t('Cache Configuration Status'),
        'description' => $this->t('Overview of page cache, dynamic page cache, and backend module status.'),
        'file_key' => 'backend_config',
        'affects_score' => FALSE,
      ],
      'tag_invalidations' => [
        'label' => $this->t('Cache Tag Invalidations'),
        'description' => $this->t('Snapshot-based comparison of cache tag invalidation frequency. Shows which tags are most actively invalidated between audit runs, with per-hour rates.'),
        'file_key' => 'tag_invalidations',
        'affects_score' => FALSE,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @param string $check_id
   *   The check identifier.
   * @param array<string, mixed> $data
   *   The analysis data including files and scores.
   *
   * @return array<string, mixed>
   *   Render array for the check content.
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];

    return match ($check_id) {
      'backend_issues' => $this->buildBackendIssues($files),
      'bin_issues' => $this->buildBinIssues($files),
      'tag_issues' => $this->buildTagIssues($files),
      'bin_inventory' => $this->buildBinInventory($files),
      'backend_status' => $this->buildBackendStatus($files),
      'tag_invalidations' => $this->buildTagInvalidations($files),
      default => [],
    };
  }

  /**
   * Builds faceted list for cache backend issues.
   *
   * @param array<string, mixed> $files
   *   Analysis data files.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildBackendIssues(array $files): array {
    $backend_data = $files['backend_config'] ?? [];
    $results = $backend_data['results'] ?? [];

    $issue_results = $this->filterIssueResults($results);

    if (empty($issue_results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('Cache backend is properly configured. Page cache and dynamic page cache are enabled with appropriate settings.'),
          'success'
        ),
      ];
    }

    return $this->ui->buildIssueListFromResults(
      $issue_results,
      (string) $this->t('No cache backend issues detected.'),
      fn(array $item, $ui): array => $this->buildBackendIssueItem($item, $ui)
    );
  }

  /**
   * Filters results to only include issues (errors and warnings).
   *
   * @param array<array<string, mixed>> $results
   *   The full results array.
   *
   * @return array<array<string, mixed>>
   *   Filtered results containing only issues.
   */
  private function filterIssueResults(array $results): array {
    return array_filter(
      $results,
      fn($r) => in_array($r['severity'] ?? '', ['error', 'warning'], TRUE)
    );
  }

  /**
   * Builds a single backend issue item for the issue list.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param mixed $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The issue item render array.
   */
  private function buildBackendIssueItem(array $item, $ui): array {
    $details = $item['details'] ?? [];
    $description = $this->extractRecommendation($details);

    return [
      'severity' => $item['severity'] ?? 'warning',
      'code' => $item['code'] ?? 'CACHE_ISSUE',
      'label' => $item['message'] ?? '',
      'file' => $details['setting'] ?? $details['module'] ?? '',
      'description' => $this->formatDescriptionMarkup($description),
      'tags' => ['backend', 'config'],
    ];
  }

  /**
   * Extracts recommendation from details if available.
   *
   * @param array<string, mixed> $details
   *   The item details.
   *
   * @return string
   *   The recommendation text or empty string.
   */
  private function extractRecommendation(array $details): string {
    return $details['recommendation'] ?? '';
  }

  /**
   * Formats a description string as markup render array.
   *
   * @param string $description
   *   The description text.
   *
   * @return array<string, mixed>|null
   *   Render array with markup, or null if empty.
   */
  private function formatDescriptionMarkup(string $description): ?array {
    if (empty($description)) {
      return NULL;
    }

    return ['#markup' => '<p>' . $description . '</p>'];
  }

  /**
   * Builds faceted list for cache bin issues.
   *
   * @param array<string, mixed> $files
   *   Analysis data files.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildBinIssues(array $files): array {
    $bin_data = $files['bin_config'] ?? [];
    $results = $bin_data['results'] ?? [];

    $issue_results = $this->filterIssueResults($results);

    if (empty($issue_results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('All high-traffic cache bins are using a fast backend.'),
          'success'
        ),
      ];
    }

    return $this->ui->buildIssueListFromResults(
      $issue_results,
      (string) $this->t('No cache bin issues detected.'),
      fn(array $item, $ui): array => $this->buildBinIssueItem($item, $ui)
    );
  }

  /**
   * Builds a single bin issue item for the issue list.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param mixed $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The issue item render array.
   */
  private function buildBinIssueItem(array $item, $ui): array {
    $details = $item['details'] ?? [];
    $description = $this->buildBinIssueDescription($details);

    return [
      'severity' => $item['severity'] ?? 'warning',
      'code' => $item['code'] ?? 'BIN_ISSUE',
      'label' => $item['message'] ?? '',
      'file' => $details['bin'] ?? '',
      'description' => $this->formatDescriptionMarkup($description),
      'tags' => ['bin', $details['backend_label'] ?? 'database'],
    ];
  }

  /**
   * Builds the description for a bin issue.
   *
   * @param array<string, mixed> $details
   *   The item details.
   *
   * @return string
   *   The combined description and recommendation.
   */
  private function buildBinIssueDescription(array $details): string {
    $description = $details['description'] ?? '';
    $recommendation = $details['recommendation'] ?? '';

    if (!empty($recommendation)) {
      $description .= ' ' . $recommendation;
    }

    return $description;
  }

  /**
   * Builds faceted list for cache tag usage issues.
   *
   * @param array<string, mixed> $files
   *   Analysis data files.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildTagIssues(array $files): array {
    $tag_data = $files['tag_usage'] ?? [];
    $results = $tag_data['results'] ?? [];

    $issue_results = $this->filterIssueResults($results);

    if (empty($issue_results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No problematic cache tag patterns found in custom code.'),
          'success'
        ),
      ];
    }

    return $this->ui->buildIssueListFromResults(
      $issue_results,
      (string) $this->t('No cache tag issues detected.'),
      fn(array $item, $ui): array => $this->buildTagIssueItem($item, $ui)
    );
  }

  /**
   * Builds a single tag issue item for the issue list.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param mixed $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The issue item render array.
   */
  private function buildTagIssueItem(array $item, $ui): array {
    $details = $item['details'] ?? [];
    $description = $this->extractRecommendation($details);
    $file_info = $this->buildFileInfo($details);

    return [
      'severity' => $item['severity'] ?? 'warning',
      'code' => $item['code'] ?? 'TAG_ISSUE',
      'label' => $item['message'] ?? '',
      'file' => $file_info,
      'description' => $this->formatDescriptionMarkup($description),
      'tags' => ['cache-tag', $details['pattern_id'] ?? 'unknown'],
    ];
  }

  /**
   * Builds file info string with optional line number.
   *
   * @param array<string, mixed> $details
   *   The item details.
   *
   * @return string
   *   The file info string (e.g., "file.php:42" or "file.php").
   */
  private function buildFileInfo(array $details): string {
    $file = $details['file'] ?? '';
    if (empty($file)) {
      return '';
    }

    $line = $details['line'] ?? NULL;
    if ($line !== NULL && $line !== '') {
      return $file . ':' . $line;
    }

    return $file;
  }

  /**
   * Builds cache bin inventory table (informational).
   *
   * @param array<string, mixed> $files
   *   Analysis data files.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildBinInventory(array $files): array {
    $bin_data = $files['bin_config'] ?? [];
    $results = $bin_data['results'] ?? [];

    $bins = $this->extractBinsFromResults($results);

    if (empty($bins)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No cache bin data available.'),
          'info'
        ),
      ];
    }

    $headers = $this->buildBinInventoryHeaders();
    $rows = $this->buildBinInventoryRows($bins);

    return ['table' => $this->ui->table($headers, $rows)];
  }

  /**
   * Extracts bin data from results array.
   *
   * @param array<array<string, mixed>> $results
   *   The analysis results.
   *
   * @return array<string, array{backend_class: string, backend_label: string}>
   *   The bins data keyed by bin name.
   */
  private function extractBinsFromResults(array $results): array {
    foreach ($results as $result) {
      if (($result['code'] ?? '') === 'BIN_SUMMARY') {
        return $result['details']['bins'] ?? [];
      }
    }

    return [];
  }

  /**
   * Builds headers for the bin inventory table.
   *
   * @return array<int, mixed>
   *   Array of header cells.
   */
  private function buildBinInventoryHeaders(): array {
    return [
      $this->ui->header((string) $this->t('Cache Bin'), 'left', '30%'),
      $this->ui->header((string) $this->t('Backend'), 'left', '25%'),
      $this->ui->header((string) $this->t('Traffic'), 'left', '15%'),
      $this->ui->header((string) $this->t('Status'), 'left', '30%'),
    ];
  }

  /**
   * Builds table rows for bin inventory.
   *
   * @param array<string, array{backend_class: string, backend_label: string}> $bins
   *   The bins data.
   *
   * @return array<array<string, mixed>>
   *   Array of table rows.
   */
  private function buildBinInventoryRows(array $bins): array {
    $rows = [];

    foreach ($bins as $bin_name => $bin_info) {
      $rows[] = $this->buildBinInventoryRow($bin_name, $bin_info);
    }

    return $rows;
  }

  /**
   * Builds a single row for the bin inventory table.
   *
   * @param string $bin_name
   *   The cache bin name.
   * @param array<string, mixed> $bin_info
   *   The bin information.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildBinInventoryRow(string $bin_name, array $bin_info): array {
    $is_high_traffic = isset($this->getHighTrafficBins()[$bin_name]);
    $is_database = $this->isDatabaseBackend($bin_info['backend_class']);
    $is_problematic = $is_high_traffic && $is_database;

    $traffic_label = $this->getTrafficLabel($is_high_traffic);
    $status = $this->getBinStatusBadge($is_problematic);
    $row_severity = $is_problematic ? 'warning' : NULL;

    return $this->ui->row([
      $this->ui->itemName($bin_name),
      $this->ui->cell($bin_info['backend_label']),
      $this->ui->cell($traffic_label),
      $this->ui->cell($status),
    ], $row_severity);
  }

  /**
   * Gets the traffic label based on high traffic status.
   *
   * @param bool $is_high_traffic
   *   Whether the bin is high traffic.
   *
   * @return string
   *   The traffic label.
   */
  private function getTrafficLabel(bool $is_high_traffic): string {
    return $is_high_traffic
      ? (string) $this->t('High')
      : (string) $this->t('Normal');
  }

  /**
   * Gets the status badge for a bin based on problematic status.
   *
   * @param bool $is_problematic
   *   Whether the bin configuration is problematic.
   *
   * @return mixed
   *   The status badge.
   */
  private function getBinStatusBadge(bool $is_problematic): mixed {
    if ($is_problematic) {
      return $this->ui->badge((string) $this->t('Needs fast backend'), 'warning');
    }

    return $this->ui->badge((string) $this->t('OK'), 'success');
  }

  /**
   * Builds cache configuration status table (informational).
   *
   * @param array<string, mixed> $files
   *   Analysis data files.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildBackendStatus(array $files): array {
    $backend_data = $files['backend_config'] ?? [];
    $results = $backend_data['results'] ?? [];

    $headers = [
      $this->ui->header((string) $this->t('Setting'), 'left', '35%'),
      $this->ui->header((string) $this->t('Value'), 'left', '30%'),
      $this->ui->header((string) $this->t('Status'), 'left', '35%'),
    ];

    $rows = [];

    foreach ($results as $result) {
      $row = $this->buildBackendStatusRow($result);
      if ($row !== NULL) {
        $rows[] = $row;
      }
    }

    if (empty($rows)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No cache configuration data available.'),
          'info'
        ),
      ];
    }

    return ['table' => $this->ui->table($headers, $rows)];
  }

  /**
   * Builds a single row for the backend status table.
   *
   * Dispatches to the appropriate row builder based on result code.
   *
   * @param array<string, mixed> $result
   *   A single analysis result item.
   *
   * @return array<string, mixed>|null
   *   A table row render array, or NULL if no row for this result code.
   */
  private function buildBackendStatusRow(array $result): ?array {
    $code = $result['code'] ?? '';
    $severity = $result['severity'] ?? 'notice';
    $details = $result['details'] ?? [];

    $status_type = match ($severity) {
      'error' => 'error',
      'warning' => 'warning',
      default => 'ok',
    };

    return match ($code) {
      'DEFAULT_BACKEND_DATABASE',
      'DEFAULT_BACKEND_FAST' => $this->buildDefaultBackendRow($details, $severity, $status_type),
      'NO_FAST_BACKEND_MODULE',
      'FAST_BACKEND_MODULE_INSTALLED' => $this->buildFastBackendModuleRow($details, $severity, $status_type),
      'PAGE_CACHE_DISABLED' => $this->buildPageCacheDisabledRow(),
      'DYNAMIC_PAGE_CACHE_DISABLED' => $this->buildDynamicPageCacheDisabledRow(),
      'PAGE_CACHE_MAX_AGE_ZERO',
      'PAGE_CACHE_MAX_AGE_LOW',
      'PAGE_CACHE_MAX_AGE_OK' => $this->buildPageCacheMaxAgeRow($details, $severity, $status_type, $result['message'] ?? ''),
      default => NULL,
    };
  }

  /**
   * Builds the default backend status row.
   *
   * @param array<string, mixed> $details
   *   Result details.
   * @param string $severity
   *   The result severity.
   * @param string $status_type
   *   The status type for cell styling.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildDefaultBackendRow(array $details, string $severity, string $status_type): array {
    return $this->ui->row([
      (string) $this->t('Default Backend'),
      $this->ui->cell(
        $details['backend_label'] ?? 'Unknown',
        ['status' => $status_type]
      ),
      $severity === 'warning'
        ? (string) $this->t('Consider Redis or Memcache')
        : (string) $this->t('Fast backend configured'),
    ]);
  }

  /**
   * Builds the fast backend module status row.
   *
   * @param array<string, mixed> $details
   *   Result details.
   * @param string $severity
   *   The result severity.
   * @param string $status_type
   *   The status type for cell styling.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildFastBackendModuleRow(array $details, string $severity, string $status_type): array {
    $label = ($details['redis_installed'] ?? FALSE) ? 'Redis' : (($details['memcache_installed'] ?? FALSE) ? 'Memcache' : 'None');
    return $this->ui->row([
      (string) $this->t('Fast Backend Module'),
      $this->ui->cell($label, ['status' => $status_type]),
      $severity === 'warning'
        ? (string) $this->t('Install Redis or Memcache')
        : (string) $this->t('Available'),
    ]);
  }

  /**
   * Builds the page cache disabled status row.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildPageCacheDisabledRow(): array {
    return $this->ui->row([
      (string) $this->t('Internal Page Cache'),
      $this->ui->cell((string) $this->t('Disabled'), ['status' => 'error']),
      (string) $this->t('Enable for anonymous caching'),
    ], 'error');
  }

  /**
   * Builds the dynamic page cache disabled status row.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildDynamicPageCacheDisabledRow(): array {
    return $this->ui->row([
      (string) $this->t('Dynamic Page Cache'),
      $this->ui->cell((string) $this->t('Disabled'), ['status' => 'error']),
      (string) $this->t('Enable for authenticated caching'),
    ], 'error');
  }

  /**
   * Builds the page cache max-age status row.
   *
   * @param array<string, mixed> $details
   *   Result details.
   * @param string $severity
   *   The result severity.
   * @param string $status_type
   *   The status type for cell styling.
   * @param string $message
   *   The result message.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildPageCacheMaxAgeRow(array $details, string $severity, string $status_type, string $message): array {
    $value = $details['value'] ?? 0;
    $display = $this->formatMaxAgeDisplay($value);
    $row_severity = $severity === 'error' ? 'error' : ($severity === 'warning' ? 'warning' : NULL);

    return $this->ui->row([
      (string) $this->t('Page Cache Max-Age'),
      $this->ui->cell($display, ['status' => $status_type]),
      Html::escape($message),
    ], $row_severity);
  }

  /**
   * Formats a max-age value for display.
   *
   * @param int $value
   *   The max-age value in seconds.
   *
   * @return string
   *   Human-readable display string.
   */
  private function formatMaxAgeDisplay(int $value): string {
    if ($value === 0) {
      return (string) $this->t('Disabled');
    }

    return $value > 3600
      ? (string) $this->t('@hours hours', ['@hours' => round($value / 3600, 1)])
      : (string) $this->t('@minutes minutes', ['@minutes' => round($value / 60)]);
  }

  /**
   * Builds the cache tag invalidations section.
   *
   * Shows snapshot metadata, a type distribution summary, and a
   * detailed tag-by-tag listing with delta/frequency columns when
   * a previous snapshot is available.
   *
   * @param array<string, mixed> $files
   *   Analysis data files.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildTagInvalidations(array $files): array {
    $results = $files['tag_invalidations']['results'] ?? [];
    $data_item = $this->findResultItem($results, ['TAG_INVALIDATION_DATA'], TRUE);
    $empty_state = $this->buildTagInvalidationsEmptyState($results, $data_item);
    if ($empty_state !== NULL) {
      return $empty_state;
    }

    $details = $data_item['details'] ?? [];
    $snapshot = $details['snapshot'] ?? [];
    $has_delta = ($snapshot['has_previous'] ?? FALSE) === TRUE;

    $build = $this->buildSnapshotStatusBanner($results);
    $build['summary'] = $this->buildTagSummary($details);

    // Snapshot date comparison when available.
    if ($has_delta) {
      $build['comparison'] = $this->buildSnapshotComparison($details, $snapshot);
    }

    // How to read this data.
    $build['help'] = [
      '#markup' => '<p><em>'
      . $this->t('Hover over column headers for detailed explanations. Tags with entity IDs (node:42, user:1) are excluded to keep the table manageable.')
      . '</em></p>',
    ];

    return $build
      + $this->buildTypeDistributionSection($details['type_distribution'] ?? [], $has_delta)
      + $this->buildTagDetailSection($details, $snapshot, $has_delta);
  }

  /**
   * Builds the message shown when there is no invalidation data to list.
   *
   * @param array<int, array<string, mixed>> $results
   *   The tag_invalidations result items.
   * @param array<string, mixed>|null $data_item
   *   The TAG_INVALIDATION_DATA item, if any.
   *
   * @return array<string, mixed>|null
   *   Render array, or NULL when there is data to list.
   */
  private function buildTagInvalidationsEmptyState(array $results, ?array $data_item): ?array {
    $empty_item = $this->findResultItem($results, [
      'CACHETAGS_TABLE_UNAVAILABLE',
      'CACHETAGS_EMPTY',
    ]);
    if ($empty_item !== NULL) {
      return [
        'message' => $this->ui->message(
          Html::escape($empty_item['message'] ?? (string) $this->t('No data.')),
          'info'
        ),
      ];
    }
    if ($data_item === NULL) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No cache tag invalidation data.'),
          'info'
        ),
      ];
    }
    return NULL;
  }

  /**
   * Builds the snapshot status banner.
   *
   * @param array<int, array<string, mixed>> $results
   *   The tag_invalidations result items.
   *
   * @return array<string, mixed>
   *   The banner keyed by element, empty without a snapshot status item.
   */
  private function buildSnapshotStatusBanner(array $results): array {
    $snapshot_item = $this->findResultItem($results, [
      'SNAPSHOT_FIRST',
      'SNAPSHOT_RENEWED',
      'SNAPSHOT_ACTIVE',
    ], TRUE);
    if ($snapshot_item === NULL) {
      return [];
    }
    $type = ($snapshot_item['code'] ?? '') === 'SNAPSHOT_FIRST' ? 'warning' : 'info';
    return [
      'snapshot_status' => $this->ui->message(
        Html::escape($snapshot_item['message'] ?? ''),
        $type
      ),
    ];
  }

  /**
   * Builds the line with the number of tags and invalidations.
   *
   * @param array<string, mixed> $details
   *   The TAG_INVALIDATION_DATA details.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  private function buildTagSummary(array $details): array {
    return [
      '#markup' => '<p>' . $this->t(
        '@count unique tags, @total total invalidations.',
        [
          '@count' => number_format($details['total_tags'] ?? 0),
          '@total' => number_format(
            $details['total_invalidations'] ?? 0
          ),
        ]
      ) . '</p>',
    ];
  }

  /**
   * Finds a result item by its code.
   *
   * @param array<int, array<string, mixed>> $results
   *   The result items.
   * @param list<string> $codes
   *   The codes to look for.
   * @param bool $last
   *   TRUE to return the last matching item instead of the first.
   *
   * @return array<string, mixed>|null
   *   The item, or NULL when none matches.
   */
  private function findResultItem(array $results, array $codes, bool $last = FALSE): ?array {
    $found = NULL;
    foreach ($results as $result) {
      if (!in_array($result['code'] ?? '', $codes, TRUE)) {
        continue;
      }
      if (!$last) {
        return $result;
      }
      $found = $result;
    }
    return $found;
  }

  /**
   * Builds the line that compares the snapshot period with the activity.
   *
   * @param array<string, mixed> $details
   *   The TAG_INVALIDATION_DATA details.
   * @param array<string, mixed> $snapshot
   *   The snapshot metadata.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  private function buildSnapshotComparison(array $details, array $snapshot): array {
    $snap_ts = (int) ($snapshot['snapshot_timestamp'] ?? 0);
    $now_ts = (int) ($snapshot['current_timestamp'] ?? time());
    $age = (int) ($snapshot['snapshot_age_seconds'] ?? 0);
    $delta = $details['total_delta'] ?? 0;
    $freq = $details['frequency_per_hour'] ?? 0;

    $snap_date = $this->dateFormatter->format($snap_ts, 'short');
    $now_date = $this->dateFormatter->format($now_ts, 'short');

    return [
      '#markup' => '<p><strong>'
      . $this->t('Comparison period:')
      . '</strong> '
      . $this->t('@from → @to (@duration)', [
        '@from' => $snap_date,
        '@to' => $now_date,
        '@duration' => $this->formatDuration($age),
      ])
      . '<br><strong>'
      . $this->t('Activity:')
      . '</strong> '
      . $this->t(
          '@delta invalidations (@freq/hour)',
          [
            '@delta' => number_format($delta),
            '@freq' => number_format($freq, 1),
          ]
      )
      . '</p>',
    ];
  }

  /**
   * Builds the heading and table of the invalidations by tag type.
   *
   * @param array<string, array<string, mixed>> $type_dist
   *   Distribution data keyed by type label.
   * @param bool $has_delta
   *   Whether to show delta columns.
   *
   * @return array<string, mixed>
   *   Render arrays keyed by element, empty without distribution data.
   */
  private function buildTypeDistributionSection(array $type_dist, bool $has_delta): array {
    if (empty($type_dist)) {
      return [];
    }
    return [
      'distribution_label' => [
        '#markup' => '<h4>'
        . $this->t('Invalidations by tag type')
        . '</h4><p>'
        . $this->t('Groups tags by category to identify which area of the site generates the most cache clearing activity.')
        . '</p>',
      ],
      'distribution' => $this->buildTypeDistributionTable($type_dist, $has_delta),
    ];
  }

  /**
   * Builds the heading and table of the detailed tag listing.
   *
   * @param array<string, mixed> $details
   *   The TAG_INVALIDATION_DATA details.
   * @param array<string, mixed> $snapshot
   *   The snapshot metadata.
   * @param bool $has_delta
   *   Whether to show delta columns.
   *
   * @return array<string, mixed>
   *   Render arrays keyed by element, empty without tags.
   */
  private function buildTagDetailSection(array $details, array $snapshot, bool $has_delta): array {
    $tags = $details['tags'] ?? [];
    if (empty($tags)) {
      return [];
    }
    $sort_label = $has_delta
      ? $this->t('sorted by recent activity')
      : $this->t('sorted by total invalidations');
    return [
      'tags_label' => [
        '#markup' => '<h4>'
        . $this->t('Cache tag detail (@sort)', [
          '@sort' => $sort_label,
        ])
        . '</h4><p>'
        . $this->t('Each row is one cache tag. Tags that invalidate frequently force Drupal to rebuild cached pages more often, reducing performance.')
        . '</p>',
      ],
      'tags' => $this->buildTagDetailTable(
        $tags,
        $details['average_invalidations'] ?? 0,
        $has_delta,
        $snapshot['snapshot_age_seconds'] ?? 0
      ),
    ];
  }

  /**
   * Builds the type distribution summary table.
   *
   * @param array<string, array<string, mixed>> $distribution
   *   Distribution data keyed by type label.
   * @param bool $show_delta
   *   Whether to show delta columns.
   *
   * @return array<string, mixed>
   *   Table render array.
   */
  private function buildTypeDistributionTable(
    array $distribution,
    bool $show_delta = FALSE,
  ): array {
    $tip_type = (string) $this->t('Classification of the cache tag: Configuration, Entity list, Routing, etc.');
    $tip_count = (string) $this->t('Number of distinct cache tags in this category.');
    $tip_total = (string) $this->t('Sum of all invalidations since the last drush cr (cache rebuild). Higher values indicate more cache clearing activity.');
    $tip_source = (string) $this->t('Where the tag data was read from: Redis, Database, or Database (stale) for residual data from an inactive backend.');

    $headers = [
      $this->ui->header(
        '<span title="' . $tip_type . '">' . (string) $this->t('Tag type') . '</span>',
        'left', '30%'
      ),
      $this->ui->header(
        '<span title="' . $tip_count . '">' . (string) $this->t('Tag count') . '</span>',
        'left', '10%'
      ),
      $this->ui->header(
        '<span title="' . $tip_total . '">' . (string) $this->t('Total inv.') . '</span>',
        'left', '15%'
      ),
      $this->ui->header(
        '<span title="' . $tip_source . '">' . (string) $this->t('Source') . '</span>',
        'left', '20%'
      ),
    ];
    if ($show_delta) {
      $headers[] = $this->ui->header(
        '<span title="' . (string) $this->t('Invalidations that occurred since the reference snapshot.') . '">'
        . (string) $this->t('Since snapshot') . '</span>',
        'left', '25%'
      );
    }

    $rows = [];
    foreach ($distribution as $type => $data) {
      // Build a compact source summary like "Redis: 3, Database (stale): 2".
      $source_parts = [];
      foreach ($data['sources'] ?? [] as $src => $count) {
        $source_parts[] = $src . ': ' . $count;
      }
      $source_display = implode(', ', $source_parts);

      $cells = [
        $this->ui->cell($type),
        $this->ui->cell(number_format($data['count'])),
        $this->ui->cell(number_format($data['total_invalidations'])),
        $this->ui->cell($source_display),
      ];
      if ($show_delta) {
        $delta = $data['total_delta'] ?? 0;
        $cells[] = $this->ui->cell(
          $delta > 0 ? '+' . number_format($delta) : '0'
        );
      }
      $rows[] = $this->ui->row($cells);
    }

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds the detailed tag-by-tag table.
   *
   * @param array<int, array<string, mixed>> $tags
   *   Array of tag data (with delta when snapshot exists).
   * @param float $avg
   *   The average all-time invalidation count.
   * @param bool $show_delta
   *   Whether to show delta/frequency columns.
   * @param int $period_seconds
   *   Snapshot period in seconds (for frequency calc).
   *
   * @return array<string, mixed>
   *   Table render array.
   */
  private function buildTagDetailTable(
    array $tags,
    float $avg,
    bool $show_delta = FALSE,
    int $period_seconds = 0,
  ): array {
    $tip_tag = (string) $this->t('The cache tag identifier as used by Drupal. Entity-specific tags (node:42, user:1) are excluded.');
    $tip_type = (string) $this->t('Category: Configuration, Entity list, Routing, Module/custom, etc.');
    $tip_total = (string) $this->t('Total invalidations since the last full cache rebuild (drush cr). This counter never resets on its own.');
    $tip_source = (string) $this->t('Backend where this tag data was read from. "Database (stale)" means the tag exists in MySQL but the active backend is Redis or Memcache — the data is likely outdated.');
    $tip_since = (string) $this->t('Invalidations since the reference snapshot. Compares the current value against the stored copy.');
    $tip_freq = (string) $this->t('Average invalidations per hour during the comparison period. Values above 10/h deserve attention; above 100/h indicate a problem.');
    $tip_status = (string) $this->t('Normal = expected activity. High = above 10/h. Excessive = above 100/h, likely causing cache thrashing.');

    $headers = [
      $this->ui->header(
        '<span title="' . $tip_tag . '">'
        . (string) $this->t('Cache tag') . '</span>',
        'left', '25%'
      ),
      $this->ui->header(
        '<span title="' . $tip_type . '">'
        . (string) $this->t('Type') . '</span>',
        'left', '12%'
      ),
      $this->ui->header(
        '<span title="' . $tip_source . '">'
        . (string) $this->t('Source') . '</span>',
        'left', '13%'
      ),
      $this->ui->header(
        '<span title="' . $tip_total . '">'
        . (string) $this->t('Total inv.') . '</span>',
        'left', '10%'
      ),
    ];
    if ($show_delta) {
      $headers[] = $this->ui->header(
        '<span title="' . $tip_since . '">'
        . (string) $this->t('Since snapshot') . '</span>',
        'left', '10%'
      );
      $headers[] = $this->ui->header(
        '<span title="' . $tip_freq . '">'
        . (string) $this->t('Inv./hour') . '</span>',
        'left', '10%'
      );
    }
    $headers[] = $this->ui->header(
      '<span title="' . $tip_status . '">'
      . (string) $this->t('Status') . '</span>',
      'left', $show_delta ? '20%' : '40%'
    );

    $rows = [];
    foreach ($tags as $tag_info) {
      $rows[] = $this->buildTagDetailRow(
        $tag_info,
        $avg,
        $show_delta,
        $period_seconds
      );
    }

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds a single row for the tag detail table.
   *
   * @param array<string, mixed> $tag_info
   *   The tag data including optional delta.
   * @param float $avg
   *   The average all-time invalidation count.
   * @param bool $show_delta
   *   Whether to show delta/frequency columns.
   * @param int $period_seconds
   *   Snapshot period in seconds.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildTagDetailRow(
    array $tag_info,
    float $avg,
    bool $show_delta = FALSE,
    int $period_seconds = 0,
  ): array {
    $invalidations = $tag_info['invalidations'] ?? 0;
    $delta = $tag_info['delta'] ?? 0;

    // Status based on delta when a snapshot exists, on the all-time ratio
    // for the first snapshot.
    $row_severity = $show_delta
      ? $this->getDeltaSeverity($delta, $period_seconds)
      : $this->getInvalidationRatioSeverity($invalidations, $avg);
    $status = match ($row_severity) {
      'error' => $this->ui->badge((string) $this->t('Excessive'), 'error'),
      'warning' => $this->ui->badge((string) $this->t('High'), 'warning'),
      default => $this->ui->badge((string) $this->t('Normal'), 'success'),
    };

    // Determine source display with visual cue for stale data.
    $source = $tag_info['source'] ?? 'Unknown';
    $is_stale = str_contains($source, 'stale');
    if ($is_stale && $row_severity === NULL) {
      $row_severity = 'warning';
    }

    $cells = [
      $this->ui->itemName($tag_info['tag'] ?? ''),
      $this->ui->cell($tag_info['type'] ?? 'Other'),
      $this->ui->cell($source, $is_stale ? ['status' => 'warning'] : []),
      $this->ui->cell(number_format($invalidations)),
    ];
    if ($show_delta) {
      array_push($cells, ...$this->buildDeltaCells($delta, $period_seconds));
    }
    $cells[] = $this->ui->cell($status);

    return $this->ui->row($cells, $row_severity);
  }

  /**
   * Builds the "since snapshot" and "per hour" cells of a tag row.
   *
   * @param int|float $delta
   *   Invalidations since the snapshot.
   * @param int $period_seconds
   *   Snapshot period in seconds.
   *
   * @return list<array<string, mixed>>
   *   The two table cells.
   */
  private function buildDeltaCells(int|float $delta, int $period_seconds): array {
    $hours = $period_seconds > 0 ? $period_seconds / 3600 : 0;
    $freq = ($hours > 0 && $delta > 0)
      ? number_format($delta / $hours, 1)
      : '-';
    return [
      $this->ui->cell($delta > 0 ? '+' . number_format($delta) : '0'),
      $this->ui->cell($freq),
    ];
  }

  /**
   * Gets the severity of a tag from its invalidations since the snapshot.
   *
   * @param int|float $delta
   *   Invalidations since the snapshot.
   * @param int $period_seconds
   *   Snapshot period in seconds; one hour is assumed when unknown.
   *
   * @return string|null
   *   'error' from 100 per hour, 'warning' from 10 per hour, else NULL.
   */
  private function getDeltaSeverity(int|float $delta, int $period_seconds): ?string {
    if ($delta <= 0) {
      return NULL;
    }
    $per_hour = $delta / ($period_seconds > 0 ? $period_seconds / 3600 : 1);
    return match (TRUE) {
      $per_hour >= 100 => 'error',
      $per_hour >= 10 => 'warning',
      default => NULL,
    };
  }

  /**
   * Gets the severity of a tag from its all-time share of the average.
   *
   * @param int|float $invalidations
   *   Total invalidations of the tag.
   * @param float $avg
   *   The average all-time invalidation count.
   *
   * @return string|null
   *   'error' or 'warning' above the multipliers, else NULL.
   */
  private function getInvalidationRatioSeverity(int|float $invalidations, float $avg): ?string {
    if ($avg <= 0) {
      return NULL;
    }
    $ratio = $invalidations / $avg;
    return match (TRUE) {
      $ratio >= self::INVALIDATION_ERROR_MULTIPLIER => 'error',
      $ratio >= self::INVALIDATION_WARNING_MULTIPLIER => 'warning',
      default => NULL,
    };
  }

  /**
   * Discovers all active cache bins and their backends.
   *
   * The bins come from the services tagged 'cache.bin' (the cache_bins
   * container parameter), so only bins that really exist on the site are
   * listed, whatever the cache backend and the database driver are.
   *
   * @return array<string, array{backend_class: string, backend_label: string}>
   *   Array keyed by bin name (cache_BIN) with backend info.
   */
  protected function discoverCacheBins(): array {
    $bins = [];

    foreach ($this->cacheBins as $bin_id) {
      try {
        $backend_class = get_class($this->cacheFactory->get($bin_id));
      }
      catch (\Exception $e) {
        // The bin backend cannot be instantiated; skip it.
        continue;
      }
      $bins['cache_' . $bin_id] = [
        'backend_class' => $backend_class,
        'backend_label' => $this->getBackendLabel($backend_class),
      ];
    }

    ksort($bins);
    return $bins;
  }

  /**
   * Gets the default cache backend class.
   *
   * @return string
   *   The backend class name.
   */
  protected function getDefaultBackendClass(): string {
    try {
      $cache = $this->cacheFactory->get('default');
      return get_class($cache);
    }
    catch (\Exception $e) {
      return 'unknown';
    }
  }

  /**
   * Checks if a backend class is database-based.
   *
   * @param string $backend_class
   *   The backend class name.
   *
   * @return bool
   *   TRUE if database backend.
   */
  protected function isDatabaseBackend(string $backend_class): bool {
    foreach (self::DATABASE_BACKENDS as $db_class => $label) {
      if ($backend_class === $db_class || is_subclass_of($backend_class, $db_class)) {
        return TRUE;
      }
    }

    // Also check by class name pattern.
    return str_contains($backend_class, 'Database');
  }

  /**
   * Gets a human-readable label for a backend class.
   *
   * @param string $backend_class
   *   The backend class name.
   *
   * @return string
   *   Human-readable label.
   */
  protected function getBackendLabel(string $backend_class): string {
    foreach (self::FAST_BACKENDS as $class => $label) {
      if ($backend_class === $class || is_subclass_of($backend_class, $class)) {
        return $label;
      }
    }

    foreach (self::DATABASE_BACKENDS as $class => $label) {
      if ($backend_class === $class || is_subclass_of($backend_class, $class)) {
        return $label;
      }
    }

    // Extract short name from class.
    $parts = explode('\\', $backend_class);
    return end($parts);
  }

}
