<?php

declare(strict_types=1);

namespace Drupal\audit_views\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit\Service\ViewRouteAccess;
use Drupal\Component\Utility\Html;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\RoleInterface;
use Drupal\views\ViewsData;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes Views configuration.
 */
#[AuditAnalyzer(
  id: 'views',
  label: new TranslatableMarkup('Views Audit'),
  description: new TranslatableMarkup('Analyzes Views displays, cache configuration, relationships, and Search API usage.'),
  menu_title: new TranslatableMarkup('Views'),
  output_directory: 'views',
  weight: 3,
)]
class ViewsAnalyzer extends AuditAnalyzerBase {

  /**
   * Default threshold for relationship warnings.
   */
  protected const DEFAULT_RELATIONSHIPS_THRESHOLD = 3;

  /**
   * Whether disabled views are excluded from the audit by default.
   *
   * Disabled views are never executed by Drupal, so they should not penalize
   * the score nor clutter the listings unless an administrator opts in.
   */
  protected const DEFAULT_EXCLUDE_DISABLED_VIEWS = TRUE;

  /**
   * Minimum recommended cache time in seconds (5 minutes).
   */
  protected const MIN_RECOMMENDED_CACHE_TIME = 300;

  /**
   * Path prefixes of administration pages, without slashes.
   */
  protected const ADMIN_PATH_PATTERNS = [
    'admin',
  ];

  /**
   * Ids of the core and contrib views that are administration listings.
   */
  protected const ADMIN_VIEW_IDS = [
    'block_content',
    'comment',
    'content',
    'files',
    'media',
    'media_library',
    'moderated_content',
    'redirect',
    'redirect_404',
    'user_admin_people',
    'watchdog',
  ];

  /**
   * Base tables that only administration views list.
   *
   * Terms and users are not here: they are common frontend content (term
   * pages, author lists), so those views need an admin id or path instead.
   */
  protected const ADMIN_BASE_TABLES = [
    'node_field_revision',
    'watchdog',
    'file_managed',
  ];

  /**
   * Default views excluded from cache audit.
   *
   * These views intentionally have no cache configured by design.
   * Used as default value for the configurable 'cache_excluded_views' setting.
   * - 'watchdog': Real-time log entries should not be cached.
   * - 'redirect_404': 404 tracking needs fresh data to detect new 404s.
   */
  protected const DEFAULT_CACHE_EXCLUDED_VIEWS = [
    'watchdog',
    'redirect_404',
  ];

  /**
   * Default views excluded from the anonymous access checks.
   *
   * Their access is enforced outside the view's access plugin, so the plugin
   * alone does not tell who can see them. Used as default value for the
   * configurable 'access_excluded_views' setting.
   * - 'media_library': the media_library module adds its own access check
   *   (MediaLibraryUiBuilder::checkAccess()) to the widget display routes.
   */
  protected const DEFAULT_ACCESS_EXCLUDED_VIEWS = [
    'media_library',
  ];

  /**
   * Gets the cache type labels.
   *
   * @return array<string, string>
   *   Labels keyed by cache plugin ID.
   */
  protected function getCacheTypeLabels(): array {
    return [
      'none' => (string) $this->t('No cache'),
      'tag' => (string) $this->t('Tag based'),
      'time' => (string) $this->t('Time based'),
      'search_api_none' => (string) $this->t('Search API (none)'),
      'search_api_tag' => (string) $this->t('Search API (tag)'),
      'search_api_time' => (string) $this->t('Search API (time)'),
      'advanced_views_cache' => (string) $this->t('Advanced Views Cache'),
    ];
  }

  /**
   * Gets the display type labels.
   *
   * @return array<string, string>
   *   Labels keyed by display plugin ID.
   */
  protected function getDisplayTypeLabels(): array {
    return [
      'default' => (string) $this->t('Master'),
      'page' => (string) $this->t('Page'),
      'block' => (string) $this->t('Block'),
      'feed' => (string) $this->t('Feed'),
      'attachment' => (string) $this->t('Attachment'),
      'embed' => (string) $this->t('Embed'),
      'entity_reference' => (string) $this->t('Entity Reference'),
      'rest_export' => (string) $this->t('REST Export'),
      'data_export' => (string) $this->t('Data Export'),
      'eva' => (string) $this->t('EVA'),
    ];
  }

  /**
   * Search API field plugins that don't cause MySQL queries.
   *
   * These plugins are safe to ignore in Search API field analysis
   * because they don't trigger additional database queries.
   */
  protected const SEARCH_API_SAFE_PLUGINS = [
    // Global: Custom text (just HTML/Twig).
    'nothing',
    // Global: View result counter.
    'counter',
    // Global: Custom text.
    'custom',
    // Dropbutton (uses other fields).
    'dropbutton',
    // Already handled separately.
    'rendered_entity',
  ];

  /**
   * Gets the style plugin labels (format).
   *
   * @return array<string, string>
   *   Labels keyed by style plugin ID.
   */
  protected function getStylePluginLabels(): array {
    return [
      'default' => (string) $this->t('Unformatted list'),
      'table' => (string) $this->t('Table'),
      'grid' => (string) $this->t('Grid'),
      'html_list' => (string) $this->t('HTML List'),
      'list' => (string) $this->t('List'),
      'rss' => (string) $this->t('RSS Feed'),
      'opml' => (string) $this->t('OPML'),
      'serializer' => (string) $this->t('Serializer'),
      'data_export' => (string) $this->t('Data Export'),
    ];
  }

  /**
   * Base table to entity type mapping.
   */
  protected const BASE_TABLE_ENTITY_MAP = [
    'node_field_data' => 'node',
    'node' => 'node',
    'users_field_data' => 'user',
    'users' => 'user',
    'taxonomy_term_field_data' => 'taxonomy_term',
    'taxonomy_term' => 'taxonomy_term',
    'media_field_data' => 'media',
    'media' => 'media',
    'file_managed' => 'file',
    'comment_field_data' => 'comment',
    'comment' => 'comment',
    'block_content_field_data' => 'block_content',
    'block_content' => 'block_content',
    'paragraphs_item_field_data' => 'paragraph',
    'paragraphs_item' => 'paragraph',
    'commerce_product_field_data' => 'commerce_product',
    'commerce_product' => 'commerce_product',
    'commerce_product_variation_field_data' => 'commerce_product_variation',
    'commerce_order' => 'commerce_order',
    'webform_submission' => 'webform_submission',
  ];

  /**
   * Gets the entity type labels.
   *
   * @return array<string, string>
   *   Labels keyed by entity type ID.
   */
  protected function getEntityTypeLabels(): array {
    return [
      'node' => (string) $this->t('Content'),
      'user' => (string) $this->t('User'),
      'taxonomy_term' => (string) $this->t('Taxonomy'),
      'media' => (string) $this->t('Media'),
      'file' => (string) $this->t('File'),
      'comment' => (string) $this->t('Comment'),
      'block_content' => (string) $this->t('Block'),
      'paragraph' => (string) $this->t('Paragraph'),
      'commerce_product' => (string) $this->t('Product'),
      'commerce_product_variation' => (string) $this->t('Product Variation'),
      'commerce_order' => (string) $this->t('Order'),
      'webform_submission' => (string) $this->t('Webform Submission'),
    ];
  }

  /**
   * Bundle filter field names by entity type.
   */
  protected const BUNDLE_FILTER_FIELDS = [
    'node' => ['type', 'node_type'],
    'taxonomy_term' => ['vid', 'vocabulary'],
    'media' => ['bundle', 'media_type'],
    'comment' => ['comment_type'],
    'block_content' => ['type', 'block_content_type'],
    'paragraph' => ['type', 'paragraphs_type'],
    'commerce_product' => ['type', 'commerce_product_type'],
  ];

  /**
   * The Views data, used to find the entity types reached by relationships.
   */
  protected ?ViewsData $viewsData = NULL;

  /**
   * Finds the access requirements of the routes serving view displays.
   */
  protected ?ViewRouteAccess $viewRouteAccess = NULL;

  /**
   * Permissions of the anonymous role, loaded once per analyzer instance.
   *
   * @var array<int, string>|null
   */
  protected ?array $anonymousPermissions = NULL;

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
    $instance->configFactory = $container->get('config.factory');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->viewsData = $container->get('views.views_data');
    $instance->viewRouteAccess = $container->get('audit.view_route_access');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $config
   *   The current configuration values.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildConfigurationForm(array $config): array {
    $form = [];

    $form['relationships_threshold'] = [
      '#type' => 'number',
      '#title' => $this->t('Relationships warning threshold'),
      '#description' => $this->t('Number of relationships in a view display above which a performance warning is shown. Views with many relationships can be slow.'),
      '#default_value' => $config['relationships_threshold'] ?? self::DEFAULT_RELATIONSHIPS_THRESHOLD,
      '#min' => 1,
      '#max' => 20,
    ];

    $form['exclude_disabled_views'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Exclude disabled views'),
      '#description' => $this->t('When checked, disabled (archived) views are ignored entirely: they do not affect the score and are not listed. Uncheck to audit them as well; disabled views are then flagged as such in the listings.'),
      '#default_value' => $config['exclude_disabled_views'] ?? self::DEFAULT_EXCLUDE_DISABLED_VIEWS,
    ];

    $default_excluded = implode("\n", self::DEFAULT_CACHE_EXCLUDED_VIEWS);
    $form['cache_excluded_views'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Views excluded from cache audit'),
      '#description' => $this->t('View machine names to exclude from cache-related warnings and scoring (one per line). These views intentionally have no cache configured by design and should not penalize the audit score. Examples: <code>watchdog</code> (real-time logs), <code>redirect_404</code> (404 tracking).'),
      '#default_value' => $config['cache_excluded_views'] ?? $default_excluded,
      '#rows' => 4,
    ];

    $form['access_excluded_views'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Views excluded from anonymous access audit'),
      '#description' => $this->t('View machine names to exclude from the anonymous access warnings and scoring (one per line), for views whose access is intended or enforced by other means than the view access settings. Example: <code>media_library</code> (its widget routes have their own access check).'),
      '#default_value' => $config['access_excluded_views'] ?? implode("\n", self::DEFAULT_ACCESS_EXCLUDED_VIEWS),
      '#rows' => 4,
    ];

    if ($this->moduleHandler->moduleExists('search_api')) {
      $form['ignore_searchapi_mysql_warnings'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore Search API MySQL rendering warnings'),
        '#description' => $this->t('When checked, Search API views rendering fields from MySQL will be listed as acknowledged information and will not affect the score.'),
        '#default_value' => $config['ignore_searchapi_mysql_warnings'] ?? FALSE,
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  public function analyze(): array {
    $views_config = $this->configFactory->get('audit_views.settings');

    $relationships_threshold = (int) ($views_config->get('relationships_threshold') ?? self::DEFAULT_RELATIONSHIPS_THRESHOLD);
    $ignore_searchapi_warnings = (bool) ($views_config->get('ignore_searchapi_mysql_warnings') ?? FALSE);
    $exclude_disabled_views = (bool) ($views_config->get('exclude_disabled_views') ?? self::DEFAULT_EXCLUDE_DISABLED_VIEWS);

    // Parse cache excluded views from config (one view ID per line).
    $cache_excluded_raw = (string) ($views_config->get('cache_excluded_views') ?? '');
    $cache_excluded_views = $this->parseCacheExcludedViews($cache_excluded_raw);
    $access_excluded_views = $this->parseViewIdList(
      (string) ($views_config->get('access_excluded_views') ?? ''),
      self::DEFAULT_ACCESS_EXCLUDED_VIEWS,
    );

    // Load views once and reuse for all analysis.
    $views_storage = $this->entityTypeManager->getStorage('view');
    $views = $views_storage->loadMultiple();

    // Disabled views are archived or intentionally inactive: Drupal never
    // executes them, so by default they must not affect the score or appear
    // in any listing. Administrators can opt in to auditing them.
    if ($exclude_disabled_views) {
      $views = array_filter($views, static fn($view): bool => $view->status());
    }

    $displays_results = $this->analyzeDisplays($views, $relationships_threshold, $cache_excluded_views, $access_excluded_views);

    // Build issue files for faceted lists (only warnings).
    $cache_issues = $this->buildCacheIssuesFile($displays_results);
    $relationship_issues = $this->buildRelationshipIssuesFile($displays_results, $relationships_threshold);
    $cache_tag_issues = $this->buildCacheTagIssuesFile($displays_results);
    $anonymous_access_issues = $this->buildAnonymousAccessIssuesFile($displays_results);

    $files = [
      'displays' => $displays_results,
      'cache_issues' => $cache_issues,
      'relationship_issues' => $relationship_issues,
      'cache_tag_issues' => $cache_tag_issues,
      'anonymous_access_issues' => $anonymous_access_issues,
    ];

    $searchapi_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];
    $searchapi_cache_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];
    $has_searchapi = $this->moduleHandler->moduleExists('search_api');
    if ($has_searchapi) {
      $searchapi_results = $this->analyzeSearchApi($views, $ignore_searchapi_warnings);
      $files['searchapi'] = $searchapi_results;

      // Analyze Search API views cache (excluding those with facets).
      $searchapi_cache_results = $this->analyzeSearchApiCache($views);
      $files['searchapi_cache'] = $searchapi_cache_results;

      // Build Search API cache issues file (only warnings - no cache).
      $searchapi_cache_issues = $this->buildSearchApiCacheIssuesFile($searchapi_cache_results);
      $files['searchapi_cache_issues'] = $searchapi_cache_issues;
    }

    $scores = $this->calculateScores($displays_results, $searchapi_results, $searchapi_cache_results, $relationships_threshold);

    return [
      '_files' => $files,
      'score' => $scores,
      'config' => [
        'relationships_threshold' => $relationships_threshold,
        'ignore_searchapi_mysql_warnings' => $ignore_searchapi_warnings,
        'cache_excluded_views' => $cache_excluded_views,
        'access_excluded_views' => $access_excluded_views,
        'exclude_disabled_views' => $exclude_disabled_views,
      ],
      'has_searchapi' => $has_searchapi,
    ];
  }

  /**
   * Builds the cache issues file (warnings only).
   *
   * @param array<string, mixed> $displays_results
   *   The displays analysis results.
   *
   * @return array<string, mixed>
   *   The cache issues results.
   */
  protected function buildCacheIssuesFile(array $displays_results): array {
    $results = [];
    $warnings = 0;

    foreach ($displays_results['results'] ?? [] as $item) {
      $code = $item['code'] ?? '';
      $severity = $item['severity'] ?? 'info';

      // Only include cache-related warnings.
      if ($severity === 'warning' && in_array($code, ['NO_CACHE', 'LOW_CACHE_TIME'], TRUE)) {
        $results[] = $item;
        $warnings++;
      }
    }

    return $this->createResult($results, 0, $warnings, 0);
  }

  /**
   * Builds the relationship issues file (warnings only).
   *
   * @param array<string, mixed> $displays_results
   *   The displays analysis results.
   * @param int $threshold
   *   The threshold for relationship warnings.
   *
   * @return array<string, mixed>
   *   The relationship issues results.
   */
  protected function buildRelationshipIssuesFile(array $displays_results, int $threshold): array {
    $results = [];
    $warnings = 0;

    foreach ($displays_results['results'] ?? [] as $item) {
      $code = $item['code'] ?? '';
      $severity = $item['severity'] ?? 'info';

      // Only include relationship warnings.
      if ($severity === 'warning' && $code === 'EXCESSIVE_RELATIONSHIPS') {
        $results[] = $item;
        $warnings++;
      }
    }

    return $this->createResult($results, 0, $warnings, 0);
  }

  /**
   * Builds the Search API cache issues file (warnings only - no cache).
   *
   * @param array<string, mixed> $searchapi_cache_results
   *   The Search API cache analysis results.
   *
   * @return array<string, mixed>
   *   The Search API cache issues results.
   */
  protected function buildSearchApiCacheIssuesFile(array $searchapi_cache_results): array {
    $results = [];
    $warnings = 0;

    foreach ($searchapi_cache_results['results'] ?? [] as $item) {
      $severity = $item['severity'] ?? 'info';

      // Only include warnings (no cache configured).
      if ($severity === 'warning') {
        $results[] = $item;
        $warnings++;
      }
    }

    return $this->createResult($results, 0, $warnings, 0);
  }

  /**
   * Builds the cache tag issues file (generic tags).
   *
   * @param array<string, mixed> $displays_results
   *   The displays analysis results.
   *
   * @return array<string, mixed>
   *   The cache tag issues results.
   */
  protected function buildCacheTagIssuesFile(array $displays_results): array {
    $results = [];
    $warnings = 0;

    foreach ($displays_results['results'] ?? [] as $item) {
      $code = $item['code'] ?? '';

      // Only include cache tag warnings.
      if ($code === 'CACHE_TAG_GENERIC' || $code === 'CACHE_TAG_INCOMPLETE') {
        $results[] = $item;
        $warnings++;
      }
    }

    return $this->createResult($results, 0, $warnings, 0);
  }

  /**
   * Builds the anonymous access issues file (errors and notices).
   *
   * Filters display results to include only anonymous access issues:
   * - ANON_ACCESS_ADMIN (error): Admin views accessible by anonymous.
   * - ANON_ACCESS_UNRESTRICTED (notice): Views with no access restriction.
   *
   * @param array<string, mixed> $displays_results
   *   The displays analysis results.
   *
   * @return array<string, mixed>
   *   The anonymous access issues results.
   */
  protected function buildAnonymousAccessIssuesFile(array $displays_results): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    foreach ($displays_results['results'] ?? [] as $item) {
      $code = $item['code'] ?? '';

      if ($code === 'ANON_ACCESS_ADMIN') {
        $results[] = $item;
        $errors++;
      }
      elseif ($code === 'ANON_ACCESS_UNRESTRICTED') {
        $results[] = $item;
        $notices++;
      }
    }

    return $this->createResult($results, $errors, $warnings, $notices);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The audit checks configuration.
   */
  public function getAuditChecks(): array {
    $checks = [
      // Scoring sections - faceted lists.
      'cache_issues' => [
        'label' => $this->t('Cache Issues'),
        'description' => $this->t('View displays with no cache or very low cache time configured.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'cache_issues',
        'score_factor_key' => 'cache_config',
        'weight' => 40,
      ],
      'relationship_issues' => [
        'label' => $this->t('Relationship Issues'),
        'description' => $this->t('View displays with excessive relationships that may cause performance problems.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'relationship_issues',
        'score_factor_key' => 'relationships',
        'weight' => 15,
      ],
      'cache_tag_issues' => [
        'label' => $this->t('Generic Cache Tags'),
        'description' => $this->t('Views using tag-based cache with generic tags (node_list, taxonomy_term_list) that invalidate too frequently.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'cache_tag_issues',
        'score_factor_key' => 'cache_tags',
        'weight' => 15,
      ],
      'anonymous_access_issues' => [
        'label' => $this->t('Anonymous Access'),
        'description' => $this->t('View displays accessible by anonymous users. Administration views with anonymous access are a security risk.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'anonymous_access_issues',
        'score_factor_key' => 'anonymous_access',
        'weight' => 10,
      ],
      // Informational sections - tables.
      'displays_status' => [
        'label' => $this->t('View Displays Overview'),
        'description' => $this->t('Complete list of all view displays with their cache configuration and render modes.'),
        'file_types' => ['config'],
        'affects_score' => FALSE,
        'file_key' => 'displays',
      ],
    ];

    // Add Search API checks only if module exists.
    if ($this->moduleHandler->moduleExists('search_api')) {
      // Scoring sections for Search API.
      $checks['searchapi_issues'] = [
        'label' => $this->t('Search API Rendering Issues'),
        'description' => $this->t('Search API views rendering fields from database instead of indexed data.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'searchapi',
        'score_factor_key' => 'searchapi_rendering',
        'weight' => 20,
      ];
      $checks['searchapi_cache_issues'] = [
        'label' => $this->t('Search API Cache Issues'),
        'description' => $this->t('Search API views without facets that have no cache configured.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'searchapi_cache_issues',
        'score_factor_key' => 'searchapi_cache',
        'weight' => 10,
      ];
      // Informational section for Search API.
      $checks['searchapi_cache_status'] = [
        'label' => $this->t('Search API Cache Overview'),
        'description' => $this->t('Complete list of Search API views without facets and their cache configuration.'),
        'file_types' => ['config'],
        'affects_score' => FALSE,
        'file_key' => 'searchapi_cache',
      ];
    }

    return $checks;
  }

  /**
   * {@inheritdoc}
   *
   * @param string $check_id
   *   The check ID.
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   The check content.
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];
    $config = $data['config'] ?? [];

    return match ($check_id) {
      // Scoring sections (faceted lists).
      'cache_issues' => $this->getCacheIssuesContent($files),
      'relationship_issues' => $this->getRelationshipIssuesContent($files, $config),
      'cache_tag_issues' => $this->getCacheTagIssuesContent($files),
      'anonymous_access_issues' => $this->getAnonymousAccessIssuesContent($files),
      'searchapi_issues' => $this->getSearchApiIssuesContent($files),
      'searchapi_cache_issues' => $this->getSearchApiCacheIssuesContent($files),
      // Informational sections (tables).
      'displays_status' => $this->buildDisplaysContent($files, $config),
      'searchapi_cache_status' => $this->buildSearchApiCacheContent($files),
      default => [],
    };
  }

  /**
   * Gets the cache issues content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   The cache issues content.
   */
  protected function getCacheIssuesContent(array $files): array {
    $results = $files['cache_issues']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('All view displays have proper cache configured.'),
          'success'
        ),
      ];
    }

    $issues = array_map(
      fn(array $item) => $this->buildCacheIssue($item),
      $results
    );

    return [
      'list' => $this->ui->issueList($issues),
    ];
  }

  /**
   * Builds a single cache issue item.
   *
   * @param array<string, mixed> $item
   *   The result item from the analysis.
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildCacheIssue(array $item): array {
    $details = $item['details'] ?? [];
    $code = $item['code'] ?? '';
    $file = $this->formatViewDisplayLabel($details);

    [$label, $description] = $this->getCacheIssueText($code);

    return $this->ui->issue([
      'severity' => $item['severity'] ?? 'warning',
      'code' => $code,
      'file' => $file,
      'label' => $label,
      'description' => $description,
      'tags' => [$details['display_plugin'] ?? 'view', $details['is_admin'] ? 'admin' : 'frontend'],
    ]);
  }

  /**
   * Gets label and description text for a cache issue code.
   *
   * @param string $code
   *   The cache issue code.
   *
   * @return array{0: string, 1: string}
   *   Array with [label, description].
   */
  private function getCacheIssueText(string $code): array {
    if ($code === 'NO_CACHE') {
      return [
        (string) $this->t('No Cache Configured'),
        (string) $this->t('This view display has no cache configured. Every page load will execute the full query against the database, causing unnecessary load. Enable tag-based or time-based caching for better performance.'),
      ];
    }

    return [
      (string) $this->t('Low Cache Time'),
      (string) $this->t('This view display has a very low cache time configured. Consider increasing the cache time to at least 5 minutes for better performance.'),
    ];
  }

  /**
   * Formats a view display label for issue display.
   *
   * @param array<string, mixed> $details
   *   The display details containing view_label, display_title, display_id.
   *
   * @return string
   *   Formatted label as "View: Display".
   */
  private function formatViewDisplayLabel(array $details): string {
    $view_label = $details['view_label'] ?? '';
    $display_title = $details['display_title'] ?: ($details['display_id'] ?? '');
    return $view_label . ': ' . $display_title;
  }

  /**
   * Gets the relationship issues content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   * @param array<string, mixed> $config
   *   The configuration data.
   *
   * @return array<string, mixed>
   *   The relationship issues content.
   */
  protected function getRelationshipIssuesContent(array $files, array $config): array {
    $results = $files['relationship_issues']['results'] ?? [];
    $threshold = $config['relationships_threshold'] ?? self::DEFAULT_RELATIONSHIPS_THRESHOLD;

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('All view displays have an optimal number of relationships (≤@threshold).', [
            '@threshold' => $threshold,
          ]),
          'success'
        ),
      ];
    }

    $issues = array_map(
      fn(array $item) => $this->buildRelationshipIssue($item, $threshold),
      $results
    );

    return [
      'list' => $this->ui->issueList($issues),
    ];
  }

  /**
   * Builds a single relationship issue item.
   *
   * @param array<string, mixed> $item
   *   The result item from the analysis.
   * @param int $threshold
   *   The relationships threshold.
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildRelationshipIssue(array $item, int $threshold): array {
    $details = $item['details'] ?? [];
    $rel_count = $details['relationships_count'] ?? 0;

    return $this->ui->issue([
      'severity' => $item['severity'] ?? 'warning',
      'code' => 'EXCESSIVE_RELATIONSHIPS',
      'file' => $this->formatViewDisplayLabel($details),
      'label' => $this->t('Excessive Relationships (@count)', ['@count' => $rel_count]),
      'description' => $this->t('This view display has @count relationships, which exceeds the recommended threshold of @threshold. Each relationship adds JOIN operations to the query, significantly impacting performance. Consider reducing relationships or using a different approach.', [
        '@count' => $rel_count,
        '@threshold' => $threshold,
      ]),
      'tags' => [$details['display_plugin'] ?? 'view', $details['is_admin'] ? 'admin' : 'frontend'],
    ]);
  }

  /**
   * Gets the cache tag issues content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   The cache tag issues content.
   */
  protected function getCacheTagIssuesContent(array $files): array {
    $results = $files['cache_tag_issues']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('All views with tag-based cache use specific cache tags or do not filter by bundle.'),
          'success'
        ),
      ];
    }

    $issues = array_map(
      fn(array $item) => $this->buildCacheTagIssue($item),
      $results
    );

    return [
      'list' => $this->ui->issueList($issues),
    ];
  }

  /**
   * Builds a single cache tag issue item.
   *
   * @param array<string, mixed> $item
   *   The result item from the analysis.
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildCacheTagIssue(array $item): array {
    $details = $item['details'] ?? [];
    $entity_type = $details['entity_type'] ?? 'entity';
    if (($item['code'] ?? '') === 'CACHE_TAG_INCOMPLETE') {
      return $this->ui->issue([
        'severity' => $item['severity'] ?? 'warning',
        'code' => 'CACHE_TAG_INCOMPLETE',
        'file' => $this->formatViewDisplayLabel($details),
        'label' => (string) $this->t('Incomplete Cache Tags'),
        'description' => Html::escape($item['message'] ?? ''),
        'tags' => [$details['display_plugin'] ?? 'view', $entity_type],
      ]);
    }
    $suggested_tags = $this->buildSuggestedCacheTags($entity_type, $details['entity_bundles'] ?? []);
    $description = $this->buildCacheTagDescription($entity_type, $details, $suggested_tags);

    return $this->ui->issue([
      'severity' => $item['severity'] ?? 'warning',
      'code' => 'CACHE_TAG_GENERIC',
      'file' => $this->formatViewDisplayLabel($details),
      'label' => (string) $this->t('Generic Cache Tags'),
      'description' => $description,
      'tags' => [$details['display_plugin'] ?? 'view', $entity_type],
    ]);
  }

  /**
   * Builds suggested cache tags from entity bundles.
   *
   * @param string $entity_type
   *   The entity type machine name.
   * @param array<int, string> $bundles
   *   Array of bundle names.
   *
   * @return array<int, string>
   *   Array of suggested cache tag strings.
   */
  private function buildSuggestedCacheTags(string $entity_type, array $bundles): array {
    return array_map(
      fn(string $bundle) => $entity_type . '_list:' . preg_replace('/\s*\(contextual\)$/', '', $bundle),
      $bundles
    );
  }

  /**
   * Builds the description text for a cache tag issue.
   *
   * @param string $entity_type
   *   The entity type machine name.
   * @param array<string, mixed> $details
   *   The issue details.
   * @param array<int, string> $suggested_tags
   *   The suggested cache tags.
   *
   * @return string
   *   The full description HTML string.
   */
  private function buildCacheTagDescription(string $entity_type, array $details, array $suggested_tags): string {
    $description = (string) $this->t('This view uses tag-based cache with generic entity list tags (@entity_list). Any time a @entity is created, edited or deleted, this view cache is invalidated. If this view is a block used on multiple pages, all those pages will also be invalidated.', [
      '@entity_list' => $entity_type . '_list',
      '@entity' => $details['entity_label'] ?? $entity_type,
    ]);

    $description .= '<br><br><strong>' . (string) $this->t('Recommendations:') . '</strong><ul>';
    $description .= '<li>' . (string) $this->t('Configure bundle-specific cache tags: @tags', [
      '@tags' => implode(', ', $suggested_tags),
    ]) . '</li>';
    $related_note = $this->buildRelatedListTagsNote($details);
    if ($related_note !== '') {
      $description .= '<li>' . Html::escape($related_note) . '</li>';
    }
    $description .= '<li>' . (string) $this->t('Install <a href="@url">Views Advanced Cache</a> module for advanced cache tag and context management', ['@url' => 'https://www.drupal.org/project/views_advanced_cache']) . '</li>';
    $description .= '<li>' . (string) $this->t('Configure BigPipe placeholder for view blocks to prevent page cache invalidation') . '</li>';
    $description .= '</ul>';

    return $description;
  }

  /**
   * Gets the anonymous access issues content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   The anonymous access issues content.
   */
  protected function getAnonymousAccessIssuesContent(array $files): array {
    $results = $files['anonymous_access_issues']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No anonymous access issues detected. All administration views are properly restricted.'),
          'success'
        ),
      ];
    }

    $issues = [];
    foreach ($results as $item) {
      $issue = $this->buildAnonymousAccessIssue($item);
      if ($issue) {
        $issues[] = $issue;
      }
    }

    return [
      'list' => $this->ui->issueList($issues),
    ];
  }

  /**
   * Builds a single anonymous access issue item.
   *
   * @param array<string, mixed> $item
   *   The result item from the analysis.
   *
   * @return array<string, mixed>|null
   *   The issue render array, or NULL if the code is unrecognized.
   */
  private function buildAnonymousAccessIssue(array $item): ?array {
    $details = $item['details'] ?? [];
    $code = $item['code'] ?? '';

    $view_label = $details['view_label'] ?? '';
    $display_title = $details['display_title'] ?: ($details['display_id'] ?? '');
    $file = $view_label . ': ' . $display_title;

    return match ($code) {
      'ANON_ACCESS_ADMIN' => $this->buildAnonAccessAdminIssue($details, $file),
      'ANON_ACCESS_UNRESTRICTED' => $this->buildAnonAccessUnrestrictedIssue($details, $file),
      default => NULL,
    };
  }

  /**
   * Builds an issue for admin views accessible by anonymous users.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   * @param string $file
   *   The file label (View: Display).
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildAnonAccessAdminIssue(array $details, string $file): array {
    $path = $details['path'] ?? '';
    $access_label = $details['access_label'] ?? '';
    $is_admin = $details['is_admin'] ?? FALSE;

    $description = (string) $this->t('This administration view is accessible by anonymous users. Access configuration: <strong>@access</strong>.', [
      '@access' => $access_label,
    ]);
    if ($path) {
      $description .= ' ' . (string) $this->t('Path: <code>/@path</code>.', [
        '@path' => $path,
      ]);
    }
    $description .= '<br><br><strong>' . (string) $this->t('Recommendations:') . '</strong><ul>';
    $description .= '<li>' . (string) $this->t('Add permission-based access control (e.g., "access content overview")') . '</li>';
    $description .= '<li>' . (string) $this->t('Or use role-based access to restrict to authenticated users') . '</li>';
    $description .= '<li>' . (string) $this->t('Admin views should never be publicly accessible') . '</li>';
    $description .= '</ul>';

    return $this->ui->issue([
      'severity' => 'error',
      'code' => 'ANON_ACCESS_ADMIN',
      'file' => $file,
      'label' => (string) $this->t('Admin view accessible by anonymous'),
      'description' => $description,
      'tags' => array_filter([
        'security',
        $is_admin ? 'admin' : 'frontend',
        $details['display_plugin'] ?? 'view',
      ]),
    ]);
  }

  /**
   * Builds an issue for views with no access restriction.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   * @param string $file
   *   The file label (View: Display).
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildAnonAccessUnrestrictedIssue(array $details, string $file): array {
    $path = $details['path'] ?? '';
    $is_admin = $details['is_admin'] ?? FALSE;

    $description = (string) $this->t('This view has no access restriction configured. Any user, including anonymous, can access it.');
    if ($path) {
      $description .= ' ' . (string) $this->t('Path: <code>/@path</code>.', [
        '@path' => $path,
      ]);
    }
    $description .= '<br><br>' . (string) $this->t('Consider adding permission-based access control if this view should not be public.');

    return $this->ui->issue([
      'severity' => 'notice',
      'code' => 'ANON_ACCESS_UNRESTRICTED',
      'file' => $file,
      'label' => (string) $this->t('No access restriction'),
      'description' => $description,
      'tags' => array_filter([
        'access',
        $is_admin ? 'admin' : 'frontend',
        $details['display_plugin'] ?? 'view',
      ]),
    ]);
  }

  /**
   * Gets the Search API issues content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   The Search API issues content.
   */
  protected function getSearchApiIssuesContent(array $files): array {
    $results = $files['searchapi']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('All Search API views are properly optimized to use indexed data.'),
          'success'
        ),
      ];
    }

    $issues = [];
    foreach ($results as $item) {
      $issues[] = $this->buildSearchApiMysqlRenderIssue($item);
    }

    return [
      'list' => $this->ui->issueList($issues),
    ];
  }

  /**
   * Builds a single Search API MySQL render issue item.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildSearchApiMysqlRenderIssue(array $item): array {
    $details = $item['details'] ?? [];
    $view_label = $details['view_label'] ?? '';
    $display_id = $details['display_id'] ?? '';
    $field_id = $details['field_id'] ?? '';
    $file = $view_label . ': ' . $display_id . ' - ' . $field_id;

    $reason = $details['reason'] ?? '';
    $issue_info = $this->resolveSearchApiIssueInfo($reason);

    return $this->ui->issue([
      'severity' => ($item['severity'] ?? 'warning') === 'info' ? NULL : 'warning',
      'code' => 'SEARCHAPI_MYSQL_RENDER',
      'file' => $file,
      'label' => $issue_info['label'],
      'description' => $issue_info['description'],
      'tags' => ['search_api', $details['plugin_id'] ?? 'unknown'],
    ]);
  }

  /**
   * Resolves label and description based on the Search API issue reason.
   *
   * @param string $reason
   *   The reason string from the analysis.
   *
   * @return array{label: string, description: string}
   *   The label and description.
   */
  private function resolveSearchApiIssueInfo(string $reason): array {
    if (str_contains($reason, 'link_to_item')) {
      return [
        'label' => (string) $this->t('Link to Item Enabled'),
        'description' => (string) $this->t('This field has "Link to item" enabled, which requires loading the entity from the database to generate the URL. Disable this option and use a dedicated indexed link field instead.'),
      ];
    }

    if (str_contains($reason, 'link_to_entity')) {
      return [
        'label' => (string) $this->t('Link to Entity Enabled'),
        'description' => (string) $this->t('This field has "Link to entity" enabled, which requires loading the entity from the database. Disable this option and use indexed URL data instead.'),
      ];
    }

    if (str_contains($reason, 'field_rendering')) {
      return [
        'label' => (string) $this->t('Field Rendering from Database'),
        'description' => (string) $this->t('This field uses entity field rendering, which loads data from the database instead of the search index. Disable this option to use indexed values.'),
      ];
    }

    return [
      'label' => (string) $this->t('Non-Search API Plugin'),
      'description' => (string) $this->t('This field uses a standard Drupal Views plugin instead of a Search API plugin, causing entity loads from the database. Replace it with a Search API field handler.'),
    ];
  }

  /**
   * Gets the Search API cache issues content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   The Search API cache issues content.
   */
  protected function getSearchApiCacheIssuesContent(array $files): array {
    $results = $files['searchapi_cache_issues']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('All Search API views without facets have proper cache configured.'),
          'success'
        ),
      ];
    }

    $issues = array_map(
      fn(array $item) => $this->buildSearchApiCacheIssue($item),
      $results,
    );

    return [
      'list' => $this->ui->issueList($issues),
    ];
  }

  /**
   * Builds a single Search API cache issue for display.
   *
   * @param array<string, mixed> $item
   *   A single result item from the search API cache analysis.
   *
   * @return array<string, mixed>
   *   The issue array for the UI.
   */
  private function buildSearchApiCacheIssue(array $item): array {
    $details = $item['details'] ?? [];
    $view_label = $details['view_label'] ?? '';
    $display_title = $details['display_title'] ?: ($details['display_id'] ?? '');

    return $this->ui->issue([
      'severity' => $item['severity'] ?? 'warning',
      'code' => 'SEARCHAPI_NO_CACHE',
      'file' => $view_label . ': ' . $display_title,
      'label' => (string) $this->t('No Cache Configured'),
      'description' => (string) $this->t('This Search API view has no facets and no cache configured. Since facets are not used, caching can safely be enabled to improve performance. Enable time-based or tag-based caching.'),
      'tags' => ['search_api', $details['display_plugin'] ?? 'view'],
    ]);
  }

  /**
   * Builds content for the displays check.
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   * @param array<string, mixed> $config
   *   The configuration data.
   *
   * @return array<string, mixed>
   *   The displays content.
   */
  protected function buildDisplaysContent(array $files, array $config): array {
    $relationships_threshold = $config['relationships_threshold'] ?? self::DEFAULT_RELATIONSHIPS_THRESHOLD;

    $categories = $this->categorizeDisplayResults($files['displays']['results'] ?? []);

    $enabled_displays = array_merge($categories['enabled_admin'], $categories['enabled_frontend']);
    $disabled_displays = array_merge($categories['disabled_admin'], $categories['disabled_frontend']);

    $content = [
      'enabled_displays' => $this->buildDisplayGroupSection(
        (string) $this->t('Enabled Views'),
        $enabled_displays,
        $categories['enabled_admin'],
        $categories['enabled_frontend'],
        $relationships_threshold,
        (string) $this->t('No enabled view displays found.'),
        TRUE
      ),
    ];

    // Only render the Disabled Views section when there is something to show.
    // With disabled views excluded (the default), this section would otherwise
    // always render empty (Views: 0, Displays: 0).
    if (!empty($disabled_displays)) {
      $content['disabled_displays'] = $this->buildDisplayGroupSection(
        (string) $this->t('Disabled Views'),
        $disabled_displays,
        $categories['disabled_admin'],
        $categories['disabled_frontend'],
        $relationships_threshold,
        (string) $this->t('No disabled view displays found.'),
        FALSE
      );
    }

    return $content;
  }

  /**
   * Categorizes display results into enabled/disabled admin/frontend groups.
   *
   * @param array<int, array<string, mixed>> $results
   *   The display results to categorize.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Categorized displays with keys: enabled_admin, enabled_frontend,
   *   disabled_admin, disabled_frontend.
   */
  private function categorizeDisplayResults(array $results): array {
    $categories = [
      'enabled_admin' => [],
      'enabled_frontend' => [],
      'disabled_admin' => [],
      'disabled_frontend' => [],
    ];

    foreach ($results as $item) {
      if (($item['code'] ?? '') !== 'VIEW_DISPLAY') {
        continue;
      }

      $details = $item['details'] ?? [];
      $enabled = $details['enabled'] ?? TRUE;
      $is_admin = $details['is_admin'] ?? FALSE;
      $prefix = $enabled ? 'enabled' : 'disabled';
      $suffix = $is_admin ? 'admin' : 'frontend';
      $categories[$prefix . '_' . $suffix][] = $item;
    }

    return $categories;
  }

  /**
   * Builds a display group section with admin and non-admin subgroups.
   *
   * @param string $title
   *   The section title.
   * @param array<int, array<string, mixed>> $all_displays
   *   All displays in this group (admin + frontend combined).
   * @param array<int, array<string, mixed>> $admin_displays
   *   Admin displays in this group.
   * @param array<int, array<string, mixed>> $frontend_displays
   *   Frontend displays in this group.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   * @param string $empty_message
   *   Message to show when the group has no displays.
   * @param bool $open
   *   Whether the section should be open by default.
   *
   * @return array<string, mixed>
   *   The section render array.
   */
  private function buildDisplayGroupSection(
    string $title,
    array $all_displays,
    array $admin_displays,
    array $frontend_displays,
    int $relationships_threshold,
    string $empty_message,
    bool $open,
  ): array {
    $stats = $this->calculateGroupStats($all_displays, $relationships_threshold);

    if (empty($all_displays)) {
      $group_content = [
        'message' => $this->ui->message($empty_message, 'info'),
      ];
    }
    else {
      $group_content = [
        'admin' => $this->buildDisplaySubgroup(
          (string) $this->t('Administration Views'),
          $admin_displays,
          $relationships_threshold,
          (string) $this->t('No administration views found.')
        ),
        'non_admin' => $this->buildDisplaySubgroup(
          (string) $this->t('Non-administration Views'),
          $frontend_displays,
          $relationships_threshold,
          (string) $this->t('No non-administration views found.')
        ),
      ];
    }

    return $this->ui->section(
      $this->buildGroupTitle($title, $stats),
      $group_content,
      [
        'open' => $open,
        'severity' => $this->getSeverityFromStats($stats),
      ]
    );
  }

  /**
   * Builds a display subgroup section (admin or non-admin).
   *
   * @param string $title
   *   The subgroup title.
   * @param array<int, array<string, mixed>> $displays
   *   The displays for this subgroup.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   * @param string $empty_message
   *   Message to show when the subgroup is empty.
   *
   * @return array<string, mixed>
   *   The subgroup section render array.
   */
  private function buildDisplaySubgroup(
    string $title,
    array $displays,
    int $relationships_threshold,
    string $empty_message,
  ): array {
    $stats = $this->calculateGroupStats($displays, $relationships_threshold);
    $content = !empty($displays)
      ? $this->buildDisplaysTable($displays, $relationships_threshold)
      : $this->ui->message($empty_message, 'info');

    return $this->ui->section(
      $this->buildGroupTitle($title, $stats),
      $content,
      [
        'open' => TRUE,
        'severity' => $this->getSeverityFromStats($stats),
      ]
    );
  }

  /**
   * Builds content for the Search API cache check.
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   The Search API cache content.
   */
  protected function buildSearchApiCacheContent(array $files): array {
    $results = $files['searchapi_cache']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('No Search API views without facets found.'),
        'info'
        ),
      ];
    }

    return $this->buildSearchApiCacheSection($files['searchapi_cache']);
  }

  /**
   * Analyzes all view displays.
   *
   * @param array<string, \Drupal\views\ViewEntityInterface> $views
   *   Array of view entities keyed by entity ID.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   * @param array<int, string> $cache_excluded_views
   *   View IDs excluded from cache scoring.
   * @param array<int, string> $access_excluded_views
   *   View IDs excluded from the anonymous access checks.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeDisplays(array $views, int $relationships_threshold, array $cache_excluded_views = [], array $access_excluded_views = []): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    foreach ($views as $view) {
      $view_id = (string) ($view->id() ?? '');
      $view_label = (string) ($view->label() ?: $view_id);
      $view_enabled = $view->status();
      $base_table = $view->get('base_table');
      $displays = $view->get('display');
      $default_display = $displays['default']['display_options'] ?? [];
      $view_context = $this->buildViewContext($view_id, $base_table, $displays, $default_display);

      foreach ($displays as $display_id => $display) {
        $display_items = $this->analyzeOneDisplay(
          $view_id, $view_label, $view_enabled, $base_table,
          $display_id, $display, $default_display,
          $relationships_threshold, $cache_excluded_views, $displays,
          $access_excluded_views, $view_context
        );

        foreach ($display_items as $item) {
          $results[] = $item['result'];
          $errors += $item['errors'];
          $warnings += $item['warnings'];
          $notices += $item['notices'];
        }
      }
    }

    return $this->createResult($results, $errors, $warnings, $notices);
  }

  /**
   * Builds the view-level facts that apply to all its displays.
   *
   * @param string $view_id
   *   The view machine name.
   * @param string $base_table
   *   The view's base table.
   * @param array<string, array<string, mixed>> $displays
   *   All displays of the view.
   * @param array<string, mixed> $default_display
   *   The default display options.
   *
   * @return array{is_admin: bool, has_other_displays: bool}
   *   'is_admin' is TRUE when the view has displays with a path and all of
   *   them are admin paths; 'has_other_displays' when it has enabled displays
   *   besides the master.
   */
  protected function buildViewContext(string $view_id, string $base_table, array $displays, array $default_display): array {
    $has_routes = FALSE;
    $all_admin = TRUE;
    $has_other_displays = FALSE;
    foreach ($displays as $display) {
      if (($display['display_plugin'] ?? '') === 'default') {
        continue;
      }
      $options = array_merge($default_display, $display['display_options'] ?? []);
      if (!($options['enabled'] ?? TRUE)) {
        continue;
      }
      $has_other_displays = TRUE;
      if (!empty($options['path'])) {
        $has_routes = TRUE;
        $all_admin = $all_admin && $this->isAdminView($view_id, $base_table, $options);
      }
    }
    return [
      'is_admin' => $has_routes && $all_admin,
      'has_other_displays' => $has_other_displays,
    ];
  }

  /**
   * Returns the access requirements a route adds to a view display.
   *
   * @param string $view_id
   *   The view machine name.
   * @param string $display_id
   *   The display ID.
   *
   * @return array<string, string>
   *   The added requirements, keyed by name.
   */
  protected function getRouteRequirements(string $view_id, string $display_id): array {
    return $this->viewRouteAccess?->getAddedRequirements($view_id, $display_id) ?? [];
  }

  /**
   * Analyzes a single view display and returns result items.
   *
   * @param string $view_id
   *   The view machine name.
   * @param string $view_label
   *   The view human-readable label.
   * @param bool $view_enabled
   *   Whether the parent view entity is enabled.
   * @param string $base_table
   *   The view's base table.
   * @param string $display_id
   *   The display machine name.
   * @param array<string, mixed> $display
   *   The display configuration array.
   * @param array<string, mixed> $default_display
   *   The default display options for inheritance.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   * @param array<int, string> $cache_excluded_views
   *   View IDs excluded from cache scoring.
   * @param array<string, array<string, mixed>> $displays
   *   All displays of the view, used to find the host of an attachment.
   * @param array<int, string> $access_excluded_views
   *   View IDs excluded from the anonymous access checks.
   * @param array{is_admin?: bool, has_other_displays?: bool} $view_context
   *   View-level facts from buildViewContext().
   *
   * @return array<int, array{result: array<string, mixed>, errors: int, warnings: int, notices: int}>
   *   Array of result items with their severity counts.
   */
  private function analyzeOneDisplay(
    string $view_id,
    string $view_label,
    bool $view_enabled,
    string $base_table,
    string $display_id,
    array $display,
    array $default_display,
    int $relationships_threshold,
    array $cache_excluded_views,
    array $displays = [],
    array $access_excluded_views = [],
    array $view_context = [],
  ): array {
    $common_details = $this->buildDisplayDetails(
      $view_id, $view_label, $base_table,
      $display_id, $display, $default_display,
      $cache_excluded_views
    );
    $common_details['view_enabled'] = $view_enabled;

    // The master display has no path of its own and attachments render with
    // their host displays: both belong to the admin side of an admin view.
    if (in_array($common_details['display_plugin'], ['default', 'attachment'], TRUE) && !empty($view_context['is_admin'])) {
      $common_details['is_admin'] = TRUE;
    }
    // When other displays are enabled, the master only provides the
    // settings they inherit; its problems are reported on those displays.
    $common_details['master_inherited'] = $common_details['display_plugin'] === 'default'
      && !empty($view_context['has_other_displays']);

    // Modules can protect or replace the route that serves a display.
    if ($common_details['anon_accessible']) {
      $route_requirements = $this->getRouteRequirements($view_id, $display_id);
      if ($route_requirements !== []) {
        $common_details['anon_accessible'] = FALSE;
        $common_details['route_requirements'] = $route_requirements;
        $common_details['access_label'] = $this->plainText($this->t('@access (route requires @requirements)', [
          '@access' => $common_details['access_label'],
          '@requirements' => implode(', ', array_keys($route_requirements)),
        ]));
      }
    }

    // An attachment is only rendered with the displays it is attached to, so
    // anonymous users only see it when they can also see one of them.
    if ($common_details['display_plugin'] === 'attachment'
      && $common_details['anon_accessible']
      && !$this->isAnyAttachmentHostAnonAccessible($view_id, $display, $displays, $default_display)) {
      $common_details['anon_accessible'] = FALSE;
      $common_details['access_label'] = $this->plainText($this->t('@access (attached to restricted displays)', [
        '@access' => $common_details['access_label'],
      ]));
    }
    $common_details['access_excluded'] = in_array($view_id, $access_excluded_views, TRUE);
    if ($common_details['access_excluded']) {
      $common_details['access_label'] = $this->plainText($this->t('@access (excluded from access audit)', [
        '@access' => $common_details['access_label'],
      ]));
    }

    $display_label = $common_details['display_title'] ?: $display_id;

    // Always create the VIEW_DISPLAY info item.
    $items = [];
    $items[] = [
      'result' => $this->createResultItem(
        'info',
        'VIEW_DISPLAY',
        $this->t('View @view: @display', [
          '@view' => $view_label,
          '@display' => $display_label,
        ]),
        $common_details
      ),
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
    ];

    // Generate issue items based on enabled/disabled state.
    if ($common_details['master_inherited']) {
      return $items;
    }
    if ($common_details['enabled']) {
      $issues = $this->detectDisplayIssues(
        $common_details, $base_table, $display,
        $relationships_threshold
      );
      $items = array_merge($items, $issues);
    }
    else {
      $items[] = $this->createIssueItem(
        'notice', 'DISABLED_DISPLAY',
        $this->plainText($this->t('@view (@display): Display is disabled. Review if needed or delete to keep the view clean.', [
          '@view' => $view_label,
          '@display' => $display_label,
        ])),
        $common_details
      );
    }

    return $items;
  }

  /**
   * Checks whether anonymous users can access a display an attachment uses.
   *
   * @param string $view_id
   *   The view machine name.
   * @param array<string, mixed> $attachment
   *   The attachment display configuration array.
   * @param array<string, array<string, mixed>> $displays
   *   All displays of the view.
   * @param array<string, mixed> $default_display
   *   The default display options for inheritance.
   *
   * @return bool
   *   TRUE if at least one host display is accessible by anonymous users, or
   *   if the host displays are unknown.
   */
  private function isAnyAttachmentHostAnonAccessible(string $view_id, array $attachment, array $displays, array $default_display): bool {
    $host_ids = array_keys(array_filter($attachment['display_options']['displays'] ?? []));
    $hosts = array_intersect_key($displays, array_flip($host_ids));
    if ($hosts === []) {
      return TRUE;
    }
    foreach ($hosts as $host_id => $host) {
      $host_options = array_merge($default_display, $host['display_options'] ?? []);
      if ($this->analyzeDisplayAccess($host['display_plugin'] ?? 'unknown', $host_options)['anon_accessible']
        && $this->getRouteRequirements($view_id, (string) $host_id) === []) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Builds common details for a single view display.
   *
   * @param string $view_id
   *   The view machine name.
   * @param string $view_label
   *   The view human-readable label.
   * @param string $base_table
   *   The view's base table.
   * @param string $display_id
   *   The display machine name.
   * @param array<string, mixed> $display
   *   The display configuration array.
   * @param array<string, mixed> $default_display
   *   The default display options for inheritance.
   * @param array<int, string> $cache_excluded_views
   *   View IDs excluded from cache scoring.
   *
   * @return array<string, mixed>
   *   The common details array for all result items from this display.
   */
  private function buildDisplayDetails(
    string $view_id,
    string $view_label,
    string $base_table,
    string $display_id,
    array $display,
    array $default_display,
    array $cache_excluded_views,
  ): array {
    $display_options = $display['display_options'] ?? [];
    $display_plugin = $display['display_plugin'] ?? 'unknown';

    $merged_options = $display_plugin === 'default'
      ? $display_options
      : array_merge($default_display, $display_options);

    $entity_bundle_info = $this->detectEntityAndBundles($base_table, $merged_options);

    return array_merge(
      $this->buildDisplayIdentity($view_id, $view_label, $display_id, $display_options, $display_plugin, $default_display, $merged_options, $base_table),
      $this->buildDisplayCacheDetails($merged_options, $view_id, $cache_excluded_views, $entity_bundle_info),
      $this->buildDisplayRenderDetails($merged_options, $display_plugin, $entity_bundle_info),
    );
  }

  /**
   * Builds the identity portion of display details.
   *
   * @param string $view_id
   *   The view machine name.
   * @param string $view_label
   *   The view label.
   * @param string $display_id
   *   The display machine name.
   * @param array<string, mixed> $display_options
   *   The display-specific options.
   * @param string $display_plugin
   *   The display plugin type.
   * @param array<string, mixed> $default_display
   *   The default display options.
   * @param array<string, mixed> $merged_options
   *   The merged display options.
   * @param string $base_table
   *   The base table.
   *
   * @return array<string, mixed>
   *   Identity fields for the display.
   */
  private function buildDisplayIdentity(
    string $view_id,
    string $view_label,
    string $display_id,
    array $display_options,
    string $display_plugin,
    array $default_display,
    array $merged_options,
    string $base_table,
  ): array {
    return [
      'view_id' => $view_id,
      'view_label' => $view_label,
      'display_id' => $display_id,
      'display_title' => $display_options['title'] ?? $default_display['title'] ?? '',
      'display_plugin' => $display_plugin,
      'display_type_label' => $this->getDisplayTypeLabels()[$display_plugin] ?? ucfirst($display_plugin),
      'enabled' => $merged_options['enabled'] ?? TRUE,
      'is_admin' => $this->isAdminView($view_id, $base_table, $merged_options),
      'base_table' => $base_table,
      'path' => $merged_options['path'] ?? '',
    ];
  }

  /**
   * Builds the cache portion of display details.
   *
   * @param array<string, mixed> $merged_options
   *   The merged display options.
   * @param string $view_id
   *   The view machine name.
   * @param array<int, string> $cache_excluded_views
   *   Views excluded from cache audit.
   * @param array<string, mixed> $entity_bundle_info
   *   Entity and bundle information.
   *
   * @return array<string, mixed>
   *   Cache fields for the display.
   */
  private function buildDisplayCacheDetails(
    array $merged_options,
    string $view_id,
    array $cache_excluded_views,
    array $entity_bundle_info,
  ): array {
    $cache_config = $merged_options['cache'] ?? [];
    $cache_type = $cache_config['type'] ?? 'none';
    $cache_details = $this->getCacheDetails($cache_config);
    $relationships = $merged_options['relationships'] ?? [];
    $cache_tag_status = $this->getCacheTagStatus($cache_type, $cache_config['options'] ?? [], $entity_bundle_info);

    return [
      'cache_type' => $cache_type,
      'cache_label' => $cache_details['label'],
      'cache_details' => $cache_details['details'],
      'cache_config' => $cache_config,
      'relationships_count' => count($relationships),
      'relationships' => array_keys($relationships),
      'cache_excluded' => in_array($view_id, $cache_excluded_views, TRUE),
      'cache_tag_status' => $cache_tag_status,
      'cache_tag_optimizable' => $cache_tag_status === 'generic',
      'cache_tag_incomplete' => $cache_tag_status === 'incomplete',
    ];
  }

  /**
   * Determines whether a display uses the right entity list cache tags.
   *
   * The 'tag' plugin always uses the generic list tag (node_list), which is
   * too broad when the view only lists some bundles. Advanced Views Cache
   * also keeps the generic tag unless it is excluded, and once excluded it
   * needs a bundle list tag (node_list:article) instead, or new content no
   * longer invalidates the display.
   *
   * @param string $cache_type
   *   The cache plugin ID.
   * @param array<string, mixed> $cache_options
   *   The cache plugin options.
   * @param array<string, mixed> $entity_bundle_info
   *   Entity and bundle information.
   *
   * @return string
   *   'generic' when the generic list tag is used although the view only lists
   *   some bundles, 'incomplete' when the generic list tag is excluded without
   *   a list tag for every listed bundle, 'ok' when bundle list tags replace
   *   it, or '' when the check does not apply.
   */
  protected function getCacheTagStatus(string $cache_type, array $cache_options, array $entity_bundle_info): string {
    $entity_type = $entity_bundle_info['entity_type'] ?? NULL;
    $bundles = preg_replace('/\s*\(contextual\)$/', '', $entity_bundle_info['bundles'] ?? []) ?? [];
    // A relationship to the same entity type lists entities of any bundle,
    // so the generic list tag is needed.
    $needs_list_tag = in_array($entity_type, $entity_bundle_info['related_entity_types'] ?? [], TRUE);
    $generic = $bundles && !$needs_list_tag ? 'generic' : '';
    if ($cache_type === 'tag') {
      return $generic;
    }
    if ($cache_type !== 'advanced_views_cache' || !$entity_type) {
      return '';
    }

    $list_tag = $entity_type . '_list';
    if (!$this->isCacheTagExcluded($list_tag, $cache_options)) {
      return $generic;
    }
    if ($needs_list_tag) {
      return 'incomplete';
    }
    return $this->getBundleListTagStatus($list_tag, $bundles, $cache_options);
  }

  /**
   * Checks that bundle list tags replace an excluded generic list tag.
   *
   * @param string $list_tag
   *   The generic list tag, for example node_list.
   * @param array<int|string, string> $bundles
   *   The bundles the view lists.
   * @param array<string, mixed> $cache_options
   *   The Advanced Views Cache plugin options.
   *
   * @return string
   *   'ok' when every listed bundle has a list tag (or a token resolves one
   *   per request), 'incomplete' otherwise.
   */
  private function getBundleListTagStatus(string $list_tag, array $bundles, array $cache_options): string {
    $bundle_tags = array_filter(
      (array) ($cache_options['cache_tags'] ?? []),
      static fn($tag): bool => is_string($tag) && str_starts_with($tag, $list_tag . ':'),
    );
    if ($bundle_tags === []) {
      return 'incomplete';
    }
    // Tokens such as node_list:{{ raw_arguments.type }} resolve per request.
    foreach ($bundle_tags as $tag) {
      if (str_contains($tag, '{{')) {
        return 'ok';
      }
    }
    $tagged_bundles = array_map(static fn(string $tag): string => substr($tag, strlen($list_tag) + 1), $bundle_tags);
    return array_diff($bundles, $tagged_bundles) === [] ? 'ok' : 'incomplete';
  }

  /**
   * Checks whether Advanced Views Cache options exclude a cache tag.
   *
   * @param string $tag
   *   The cache tag.
   * @param array<string, mixed> $cache_options
   *   The Advanced Views Cache plugin options.
   *
   * @return bool
   *   TRUE if the tag is excluded by name or by regular expression.
   */
  private function isCacheTagExcluded(string $tag, array $cache_options): bool {
    if (in_array($tag, (array) ($cache_options['cache_tags_exclude'] ?? []), TRUE)) {
      return TRUE;
    }
    foreach ((array) ($cache_options['cache_tags_exclude_regex'] ?? []) as $regex) {
      // Invalid expressions are ignored, as Advanced Views Cache does.
      if (is_string($regex) && @preg_match($regex, $tag) === 1) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Builds the render and entity portion of display details.
   *
   * @param array<string, mixed> $merged_options
   *   The merged display options.
   * @param string $display_plugin
   *   The display plugin type.
   * @param array<string, mixed> $entity_bundle_info
   *   Entity and bundle information.
   *
   * @return array<string, mixed>
   *   Render and entity fields for the display.
   */
  private function buildDisplayRenderDetails(
    array $merged_options,
    string $display_plugin,
    array $entity_bundle_info,
  ): array {
    $render_mode_info = $this->detectRenderMode($merged_options);
    $access_info = $this->analyzeDisplayAccess($display_plugin, $merged_options);

    return [
      'render_mode' => $render_mode_info['mode'],
      'render_mode_label' => $render_mode_info['label'],
      'is_fields_render' => $render_mode_info['is_fields'],
      'is_table_format' => $render_mode_info['is_table_format'],
      'row_plugin' => $render_mode_info['row_plugin'],
      'style_plugin' => $render_mode_info['style_plugin'],
      'fields_count' => $render_mode_info['fields_count'],
      'entity_type' => $entity_bundle_info['entity_type'],
      'entity_label' => $entity_bundle_info['entity_label'],
      'entity_bundles' => $entity_bundle_info['bundles'],
      'entity_bundle_label' => $entity_bundle_info['display_label'],
      'related_entity_types' => $entity_bundle_info['related_entity_types'] ?? [],
      'anon_accessible' => $access_info['anon_accessible'],
      'access_plugin' => $access_info['access_plugin'],
      'access_label' => $access_info['access_label'],
    ];
  }

  /**
   * Detects all issues for an enabled view display.
   *
   * @param array<string, mixed> $details
   *   The common display details.
   * @param string $base_table
   *   The view's base table.
   * @param array<string, mixed> $display
   *   The display configuration array.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   *
   * @return array<int, array{result: array<string, mixed>, errors: int, warnings: int, notices: int}>
   *   Array of issue items with severity counts.
   */
  private function detectDisplayIssues(
    array $details,
    string $base_table,
    array $display,
    int $relationships_threshold,
  ): array {
    $items = [];

    $items = array_merge($items, $this->detectCacheIssues($details));
    $items = array_merge($items, $this->detectRelationshipIssues($details, $relationships_threshold));
    $items = array_merge($items, $this->detectFieldsRenderIssues($details, $base_table));
    $items = array_merge($items, $this->detectCacheTagIssues($details));
    $items = array_merge($items, $this->detectAccessIssues($details));

    return $items;
  }

  /**
   * Detects cache-related issues for an enabled display.
   *
   * @param array<string, mixed> $details
   *   The common display details.
   *
   * @return array<int, array{result: array<string, mixed>, errors: int, warnings: int, notices: int}>
   *   Array of issue items.
   */
  private function detectCacheIssues(array $details): array {
    if ($details['cache_excluded']) {
      return [];
    }

    $view_label = $details['view_label'];
    $display_label = $details['display_title'] ?: $details['display_id'];

    // No cache configured.
    if ($details['cache_type'] === 'none') {
      return [$this->createIssueItem(
        'warning', 'NO_CACHE',
        $this->plainText($this->t('@view (@display): No cache configured. Enable tag-based or time-based cache to improve performance.', [
          '@view' => $view_label,
          '@display' => $display_label,
        ])),
        $details,
        ),
      ];
    }

    // Low cache time for time-based cache.
    if ($details['cache_type'] !== 'time') {
      return [];
    }

    return $this->detectLowCacheTime($details);
  }

  /**
   * Detects low cache time issues for time-based cache displays.
   *
   * @param array<string, mixed> $details
   *   The common display details.
   *
   * @return array<int, array{result: array<string, mixed>, errors: int, warnings: int, notices: int}>
   *   Array of issue items.
   */
  private function detectLowCacheTime(array $details): array {
    $cache_config = $details['cache_config'] ?? [];
    $cache_options = $cache_config['options'] ?? [];
    $results_lifespan = (int) ($cache_options['results_lifespan'] ?? 0);
    $output_lifespan = (int) ($cache_options['output_lifespan'] ?? 0);

    $low_parts = $this->buildLowCacheTimeParts($results_lifespan, $output_lifespan);
    if (empty($low_parts)) {
      return [];
    }

    $view_label = $details['view_label'];
    $display_label = $details['display_title'] ?: $details['display_id'];

    return [$this->createIssueItem(
      'warning', 'LOW_CACHE_TIME',
      $this->plainText($this->t('@view (@display): Cache time is very low (@times). Consider increasing to at least @recommended for better performance.', [
        '@view' => $view_label,
        '@display' => $display_label,
        '@times' => implode(', ', $low_parts),
        '@recommended' => $this->formatCacheTime(self::MIN_RECOMMENDED_CACHE_TIME),
      ])),
      array_merge($details, [
        'results_lifespan' => $results_lifespan,
        'output_lifespan' => $output_lifespan,
        'min_recommended' => self::MIN_RECOMMENDED_CACHE_TIME,
      ]),
      ),
    ];
  }

  /**
   * Builds descriptive parts for lifespans that are below the minimum.
   *
   * @param int $results_lifespan
   *   The results cache lifespan in seconds.
   * @param int $output_lifespan
   *   The output cache lifespan in seconds.
   *
   * @return array<int, string>
   *   Descriptions of which lifespans are too low. Empty if both are fine.
   */
  private function buildLowCacheTimeParts(int $results_lifespan, int $output_lifespan): array {
    $parts = [];
    if ($this->isLifespanTooLow($results_lifespan)) {
      $parts[] = $this->plainText($this->t('results: @time', ['@time' => $this->formatCacheTime($results_lifespan)]));
    }
    if ($this->isLifespanTooLow($output_lifespan)) {
      $parts[] = $this->plainText($this->t('output: @time', ['@time' => $this->formatCacheTime($output_lifespan)]));
    }
    return $parts;
  }

  /**
   * Checks if a cache lifespan is set but below the recommended minimum.
   *
   * @param int $lifespan
   *   The lifespan in seconds.
   *
   * @return bool
   *   TRUE if the lifespan is positive but below the minimum threshold.
   */
  private function isLifespanTooLow(int $lifespan): bool {
    return $lifespan > 0 && $lifespan < self::MIN_RECOMMENDED_CACHE_TIME;
  }

  /**
   * Detects relationship issues for an enabled display.
   *
   * @param array<string, mixed> $details
   *   The common display details.
   * @param int $threshold
   *   The threshold for relationship warnings.
   *
   * @return array<int, array{result: array<string, mixed>, errors: int, warnings: int, notices: int}>
   *   Array of issue items.
   */
  private function detectRelationshipIssues(array $details, int $threshold): array {
    if (($details['relationships_count'] ?? 0) <= $threshold) {
      return [];
    }

    $view_label = $details['view_label'];
    $display_label = $details['display_title'] ?: $details['display_id'];

    return [$this->createIssueItem(
      'warning', 'EXCESSIVE_RELATIONSHIPS',
      $this->plainText($this->t('@view (@display): Too many relationships (@count). Reduce relationships or consider using a custom query.', [
        '@view' => $view_label,
        '@display' => $display_label,
        '@count' => $details['relationships_count'],
      ])),
      $details,
      ),
    ];
  }

  /**
   * Detects fields render mode issues for an enabled display.
   *
   * Fields on non-table formats is a notice, except for Search API views
   * where using fields is the expected approach.
   *
   * @param array<string, mixed> $details
   *   The common display details.
   * @param string $base_table
   *   The view's base table.
   *
   * @return array<int, array{result: array<string, mixed>, errors: int, warnings: int, notices: int}>
   *   Array of issue items.
   */
  private function detectFieldsRenderIssues(array $details, string $base_table): array {
    $is_search_api_view = str_starts_with($base_table, 'search_api_index_');
    // Entity reference displays always use the fields-based entity_reference
    // style and row plugins, so a rendered entity is not an option there.
    $is_entity_reference = ($details['display_plugin'] ?? '') === 'entity_reference';
    if (!$details['is_fields_render'] || $details['is_table_format'] || $is_search_api_view || $is_entity_reference) {
      return [];
    }

    $view_label = $details['view_label'];
    $display_label = $details['display_title'] ?: $details['display_id'];

    return [$this->createIssueItem(
      'notice', 'FIELDS_NON_TABLE',
      $this->plainText($this->t('@view (@display): Using fields on non-table format. Consider using rendered entity with a view mode.', [
        '@view' => $view_label,
        '@display' => $display_label,
      ])),
      $details,
      ),
    ];
  }

  /**
   * Detects generic cache tag issues for an enabled display.
   *
   * @param array<string, mixed> $details
   *   The common display details.
   *
   * @return array<int, array{result: array<string, mixed>, errors: int, warnings: int, notices: int}>
   *   Array of issue items.
   */
  private function detectCacheTagIssues(array $details): array {
    if ($details['cache_excluded']) {
      return [];
    }
    if (($details['cache_tag_status'] ?? '') === 'incomplete') {
      return $this->detectIncompleteCacheTags($details);
    }
    if (($details['cache_tag_status'] ?? '') !== 'generic') {
      return [];
    }

    $entity_type = $details['entity_type'] ?? 'entity';
    $suggested_tags = $this->buildSuggestedCacheTags($entity_type, $details['entity_bundles']);

    $view_label = $details['view_label'];
    $display_label = $details['display_title'] ?: $details['display_id'];

    $message = $this->plainText($this->t('@view (@display): This view uses tag-based cache but relies on generic entity list tags, which invalidate the cache whenever any @entity_label is modified. For better performance, use bundle-specific cache tags (@tags) so the cache only invalidates when content of that specific type changes. Install the <a href="@module_url">Views Advanced Cache</a> module to add, remove, and configure custom cache tags, contexts, and max-age per view display.', [
      '@view' => $view_label,
      '@display' => $display_label,
      '@entity_label' => strtolower($details['entity_label'] ?? $entity_type),
      '@tags' => implode(', ', $suggested_tags),
      '@module_url' => 'https://www.drupal.org/project/views_advanced_cache',
    ]));
    $related_note = $this->buildRelatedListTagsNote($details);

    return [$this->createIssueItem(
      'warning', 'CACHE_TAG_GENERIC',
      $related_note === '' ? $message : $message . ' ' . $related_note,
      $details,
      ),
    ];
  }

  /**
   * Explains which list tags of related entity types must be kept.
   *
   * @param array<string, mixed> $details
   *   The common display details.
   *
   * @return string
   *   The explanation, or an empty string when the display has no relationship
   *   to another entity type.
   */
  private function buildRelatedListTagsNote(array $details): string {
    $entity_type = $details['entity_type'] ?? 'entity';
    $related = array_diff(array_unique($details['related_entity_types'] ?? []), [$entity_type]);
    if ($related === []) {
      return '';
    }
    return $this->plainText($this->t('Only replace @list_tag: this view also lists entities through relationships, so keep their list tags (@related_tags), otherwise adding or removing a related entity, for example a reference from a host entity in a reverse relationship, no longer invalidates the display.', [
      '@list_tag' => $entity_type . '_list',
      '@related_tags' => implode(', ', array_map(static fn(string $type): string => $type . '_list', $related)),
    ]));
  }

  /**
   * Reports a display whose generic list tag is excluded without a bundle tag.
   *
   * @param array<string, mixed> $details
   *   The common display details.
   *
   * @return array<int, array{result: array<string, mixed>, errors: int, warnings: int, notices: int}>
   *   Array of issue items.
   */
  private function detectIncompleteCacheTags(array $details): array {
    $entity_type = $details['entity_type'] ?? 'entity';
    $bundles = preg_replace('/\s*\(contextual\)$/', '', $details['entity_bundles'] ?? []) ?? [];
    $suggested_tags = $bundles
      ? array_map(static fn(string $bundle): string => $entity_type . '_list:' . $bundle, $bundles)
      : [$entity_type . '_list'];

    return [$this->createIssueItem(
      'warning', 'CACHE_TAG_INCOMPLETE',
      $this->plainText($this->t('@view (@display): Advanced Views Cache excludes the @list_tag cache tag but does not add a list tag for every listed bundle, so new or newly published content does not invalidate the cached display. Add @tags to the cache tags.', [
        '@view' => $details['view_label'],
        '@display' => $details['display_title'] ?: $details['display_id'],
        '@list_tag' => $entity_type . '_list',
        '@tags' => implode(', ', $suggested_tags),
      ])),
      $details,
      ),
    ];
  }

  /**
   * Detects anonymous access issues for an enabled display.
   *
   * @param array<string, mixed> $details
   *   The common display details.
   *
   * @return array<int, array{result: array<string, mixed>, errors: int, warnings: int, notices: int}>
   *   Array of issue items.
   */
  private function detectAccessIssues(array $details): array {
    return array_merge(
      $this->detectAnonAdminAccess($details),
      $this->detectUnrestrictedAccess($details),
    );
  }

  /**
   * Detects admin views accessible by anonymous users.
   *
   * @param array<string, mixed> $details
   *   The common display details.
   *
   * @return array<int, array{result: array<string, mixed>, errors: int, warnings: int, notices: int}>
   *   Array of issue items.
   */
  private function detectAnonAdminAccess(array $details): array {
    if (!$this->isAdminAnonAccessError($details)) {
      return [];
    }

    $view_label = $details['view_label'];
    $display_label = $details['display_title'] ?: $details['display_id'];

    return [
      $this->createIssueItem(
        'error', 'ANON_ACCESS_ADMIN',
        $this->plainText($this->t('@view (@display): Administration view is accessible by anonymous users. Access plugin: @access. This is a security risk — restrict access with appropriate permissions or roles.', [
          '@view' => $view_label,
          '@display' => $display_label,
          '@access' => $details['access_label'],
        ])),
        $details,
      ),
    ];
  }

  /**
   * Detects non-admin views with no access restriction.
   *
   * @param array<string, mixed> $details
   *   The common display details.
   *
   * @return array<int, array{result: array<string, mixed>, errors: int, warnings: int, notices: int}>
   *   Array of issue items.
   */
  private function detectUnrestrictedAccess(array $details): array {
    $is_unrestricted = ($details['access_plugin'] ?? '') === 'none'
      && ($details['anon_accessible'] ?? TRUE)
      && !($details['access_excluded'] ?? FALSE)
      && !($details['is_admin'] ?? FALSE)
      && ($details['display_plugin'] ?? '') !== 'default';

    if (!$is_unrestricted) {
      return [];
    }

    $view_label = $details['view_label'];
    $display_label = $details['display_title'] ?: $details['display_id'];

    return [
      $this->createIssueItem(
        'notice', 'ANON_ACCESS_UNRESTRICTED',
        $this->plainText($this->t('@view (@display): No access restriction configured. Any user can access this view. Consider adding permission-based access control.', [
          '@view' => $view_label,
          '@display' => $display_label,
        ])),
        $details,
      ),
    ];
  }

  /**
   * Creates a standardized issue item with severity counts.
   *
   * @param string $severity
   *   The severity level ('error', 'warning', or 'notice').
   * @param string $code
   *   The issue code.
   * @param string $message
   *   The issue message.
   * @param array<string, mixed> $details
   *   The issue details.
   *
   * @return array{result: array<string, mixed>, errors: int, warnings: int, notices: int}
   *   The issue item with severity counts.
   */
  private function createIssueItem(string $severity, string $code, string $message, array $details): array {
    return [
      'result' => $this->createResultItem($severity, $code, $message, $details),
      'errors' => $severity === 'error' ? 1 : 0,
      'warnings' => $severity === 'warning' ? 1 : 0,
      'notices' => $severity === 'notice' ? 1 : 0,
    ];
  }

  /**
   * Detects the base entity type and filtered bundles for a view.
   *
   * @param string $base_table
   *   The view's base table.
   * @param array<string, mixed> $display_options
   *   The merged display options.
   *
   * @return array<string, mixed>
   *   Array with entity_type, entity_label, bundles, and display_label.
   */
  protected function detectEntityAndBundles(string $base_table, array $display_options): array {
    $entity_type = self::BASE_TABLE_ENTITY_MAP[$base_table] ?? NULL;
    $entity_label = $entity_type
    // @phpstan-ignore nullCoalesce.offset (Map may not cover all entity types)
      ? ($this->getEntityTypeLabels()[$entity_type] ?? ucfirst($entity_type))
      : $base_table;

    $bundles = $entity_type
      ? $this->detectBundlesForEntity($entity_type, $display_options)
      : [];

    $display_label = empty($bundles)
      ? $entity_label
      : $entity_label . ': ' . implode(', ', $bundles);

    return [
      'entity_type' => $entity_type,
      'entity_label' => $entity_label,
      'bundles' => $bundles,
      'display_label' => $display_label,
      'base_table' => $base_table,
      'related_entity_types' => $this->detectRelatedEntityTypes($display_options['relationships'] ?? []),
    ];
  }

  /**
   * Finds the entity types a display reaches through its relationships.
   *
   * Views adds the list cache tag of each of them to the display, like the
   * one of the base entity type (QueryPluginBase::getEntityTableInfo()).
   *
   * @param array<string, mixed> $relationships
   *   The relationships configuration of the display.
   *
   * @return array<string, string>
   *   Entity type IDs keyed by relationship ID.
   */
  private function detectRelatedEntityTypes(array $relationships): array {
    if ($this->viewsData === NULL) {
      return [];
    }
    $entity_types = [];
    foreach ($relationships as $relationship_id => $relationship) {
      $table = (string) ($relationship['table'] ?? '');
      $field = (string) ($relationship['field'] ?? '');
      $target_table = $this->viewsData->get($table)[$field]['relationship']['base'] ?? NULL;
      $entity_type = $target_table ? ($this->viewsData->get($target_table)['table']['entity type'] ?? NULL) : NULL;
      if (is_string($entity_type)) {
        $entity_types[(string) $relationship_id] = $entity_type;
      }
    }
    return $entity_types;
  }

  /**
   * Detects bundles for a known entity type from display options.
   *
   * @param string $entity_type
   *   The entity type machine name.
   * @param array<string, mixed> $display_options
   *   The display options from the view.
   *
   * @return array<int, string>
   *   Unique list of detected bundle names.
   */
  private function detectBundlesForEntity(string $entity_type, array $display_options): array {
    $bundle_fields = self::BUNDLE_FILTER_FIELDS[$entity_type] ?? [];
    $bundles = $this->extractBundlesFromFilters(
      $display_options['filters'] ?? [],
      $bundle_fields,
    );
    $bundles = array_merge($bundles, $this->extractBundlesFromArguments(
      $display_options['arguments'] ?? [],
      $bundle_fields,
    ));

    return array_values(array_unique($bundles));
  }

  /**
   * Extracts bundle names from regular view filters.
   *
   * @param array<string, mixed> $filters
   *   The filters configuration from the view display.
   * @param array<int, string> $bundle_fields
   *   Field names that indicate a bundle filter for this entity type.
   *
   * @return array<int, string>
   *   List of detected bundle names.
   */
  private function extractBundlesFromFilters(array $filters, array $bundle_fields): array {
    $bundles = [];
    foreach ($filters as $filter_config) {
      if (!$this->isBundleFilter($filter_config, $bundle_fields) || !$this->filterFixesBundles($filter_config)) {
        continue;
      }
      $bundles = array_merge($bundles, $this->extractBundlesFromFilterValue($filter_config['value'] ?? []));
    }
    return $bundles;
  }

  /**
   * Checks whether a bundle filter restricts the results to its value.
   *
   * A "not in" filter lists the excluded bundles. An exposed filter lets the
   * visitor choose: unless it is required, "- Any -" removes the filter, and
   * unless it is reduced, every bundle can be selected. In those cases any
   * bundle can be listed, so the generic list tag is the right one.
   *
   * @param array<string, mixed> $filter_config
   *   A single filter configuration array.
   *
   * @return bool
   *   TRUE if only the bundles in the filter value can be listed.
   */
  private function filterFixesBundles(array $filter_config): bool {
    if (!in_array($filter_config['operator'] ?? 'in', ['in', '='], TRUE)) {
      return FALSE;
    }
    if (empty($filter_config['exposed'])) {
      return TRUE;
    }
    return empty($filter_config['is_grouped'])
      && !empty($filter_config['expose']['required'])
      && !empty($filter_config['expose']['reduce']);
  }

  /**
   * Extracts bundle names from a single filter's value.
   *
   * @param mixed $values
   *   The filter value (array or string).
   *
   * @return array<int, string>
   *   List of bundle names extracted from the filter value.
   */
  private function extractBundlesFromFilterValue(mixed $values): array {
    if (is_string($values) && $values !== '') {
      return [$values];
    }
    if (!is_array($values)) {
      return [];
    }
    $bundles = [];
    foreach ($values as $key => $value) {
      if ($value && !is_array($value)) {
        $bundles[] = is_string($key) ? $key : (string) $value;
      }
    }
    return $bundles;
  }

  /**
   * Checks whether a filter configuration targets a bundle field.
   *
   * @param array<string, mixed> $filter_config
   *   A single filter configuration array.
   * @param array<int, string> $bundle_fields
   *   Field names that indicate a bundle filter.
   *
   * @return bool
   *   TRUE if the filter targets a bundle field.
   */
  private function isBundleFilter(array $filter_config, array $bundle_fields): bool {
    $field = $filter_config['field'] ?? '';
    $plugin_id = $filter_config['plugin_id'] ?? '';

    return in_array($field, $bundle_fields, TRUE)
      || str_contains($plugin_id, 'bundle');
  }

  /**
   * Extracts bundle names from contextual filters (arguments).
   *
   * @param array<string, mixed> $arguments
   *   The arguments configuration from the view display.
   * @param array<int, string> $bundle_fields
   *   Field names that indicate a bundle filter for this entity type.
   *
   * @return array<int, string>
   *   List of detected bundle names.
   */
  private function extractBundlesFromArguments(array $arguments, array $bundle_fields): array {
    $bundles = [];
    foreach ($arguments as $arg_config) {
      if (!$this->isBundleArgument($arg_config, $bundle_fields)) {
        continue;
      }
      $bundles = array_merge(
        $bundles,
        $this->extractBundlesFromDefaultArgument($arg_config),
        $this->extractBundlesFromArgumentValidation($arg_config),
      );
    }
    return $bundles;
  }

  /**
   * Checks whether a contextual filter targets a bundle field.
   *
   * @param array<string, mixed> $arg_config
   *   A single argument configuration array.
   * @param array<int, string> $bundle_fields
   *   Field names that indicate a bundle filter.
   *
   * @return bool
   *   TRUE if the argument targets a bundle field.
   */
  private function isBundleArgument(array $arg_config, array $bundle_fields): bool {
    $field = $arg_config['field'] ?? '';
    $plugin_id = $arg_config['plugin_id'] ?? '';

    return in_array($field, $bundle_fields, TRUE)
      || str_contains($plugin_id, 'bundle')
      || str_contains($plugin_id, 'type');
  }

  /**
   * Extracts bundle name from an argument's default value.
   *
   * @param array<string, mixed> $arg_config
   *   A single argument configuration array.
   *
   * @return array<int, string>
   *   List with at most one bundle name if a default is set.
   */
  private function extractBundlesFromDefaultArgument(array $arg_config): array {
    $default_action = $arg_config['default_action'] ?? '';
    if ($default_action !== 'default') {
      return [];
    }
    $default = $arg_config['default_argument_options']['argument'] ?? NULL;
    if ($default && is_string($default)) {
      return [$default . ' (contextual)'];
    }
    return [];
  }

  /**
   * Extracts bundle names from an argument's validation options.
   *
   * @param array<string, mixed> $arg_config
   *   A single argument configuration array.
   *
   * @return array<int, string>
   *   List of bundle names from validation settings.
   */
  private function extractBundlesFromArgumentValidation(array $arg_config): array {
    $validate_type = $arg_config['validate']['type'] ?? '';
    if (!str_contains($validate_type, 'bundle') && !str_contains($validate_type, 'node_type')) {
      return [];
    }
    $bundles = [];
    $validate_bundles = $arg_config['validate_options']['bundles'] ?? [];
    foreach ($validate_bundles as $bundle => $enabled) {
      if ($enabled) {
        $bundles[] = $bundle;
      }
    }
    return $bundles;
  }

  /**
   * Gets detailed cache configuration information.
   *
   * @param array<string, mixed> $cache_config
   *   The cache configuration from the view display.
   *
   * @return array<string, mixed>
   *   Array with type, label, and details.
   */
  protected function getCacheDetails(array $cache_config): array {
    $type = $cache_config['type'] ?? 'none';
    $options = $cache_config['options'] ?? [];

    $resolved = match ($type) {
      'time' => $this->resolveTimeCacheDetails($options),
      'tag' => [
        'label' => (string) $this->t('Tag based (entity list)'),
        'details' => (string) $this->t('Invalidated when entities change'),
      ],
      'search_api_time' => $this->resolveSearchApiTimeCacheDetails($options),
      'search_api_tag', 'search_api_none' => [
        'label' => $this->getCacheTypeLabels()[$type],
        'details' => '',
      ],
      'none' => [
        'label' => (string) $this->t('No cache'),
        'details' => (string) $this->t('Performance risk'),
      ],
      default => [
        'label' => $this->getCacheTypeLabels()[$type] ?? ucfirst($type),
        'details' => '',
      ],
    };

    return [
      'type' => $type,
      'label' => $resolved['label'],
      'details' => $resolved['details'],
      'options' => $options,
    ];
  }

  /**
   * Resolves cache details for time-based cache.
   *
   * @param array<string, mixed> $options
   *   The cache options.
   *
   * @return array{label: string, details: string}
   *   The resolved label and details.
   */
  private function resolveTimeCacheDetails(array $options): array {
    $results_text = $this->formatLifespan($options['results_lifespan'] ?? 0);
    $output_text = $this->formatLifespan($options['output_lifespan'] ?? 0);

    $details = $this->plainText($this->t('Results: @results, Output: @output', [
      '@results' => $results_text,
      '@output' => $output_text,
    ]));

    return [
      'label' => $this->plainText($this->t('Time based (@details)', ['@details' => $details])),
      'details' => $details,
    ];
  }

  /**
   * Resolves cache details for Search API time-based cache.
   *
   * @param array<string, mixed> $options
   *   The cache options.
   *
   * @return array{label: string, details: string}
   *   The resolved label and details.
   */
  private function resolveSearchApiTimeCacheDetails(array $options): array {
    $results_lifespan = $options['results_lifespan'] ?? 0;

    if ($results_lifespan > 0) {
      $details = $this->formatCacheTime($results_lifespan);
      return [
        'label' => $this->plainText($this->t('Search API time (@time)', ['@time' => $details])),
        'details' => $details,
      ];
    }

    return [
      'label' => $this->getCacheTypeLabels()['search_api_time'],
      'details' => '',
    ];
  }

  /**
   * Formats a cache lifespan value to human-readable text.
   *
   * @param int $lifespan
   *   The lifespan in seconds. -1 means never expire, 0 means no cache.
   *
   * @return string
   *   Human-readable lifespan text.
   */
  private function formatLifespan(int $lifespan): string {
    if ($lifespan === -1) {
      return (string) $this->t('never');
    }
    if ($lifespan > 0) {
      return $this->formatCacheTime($lifespan);
    }
    return '0';
  }

  /**
   * Formats cache time in seconds to a human-readable format.
   *
   * @param int $seconds
   *   Time in seconds.
   *
   * @return string
   *   Human-readable time format.
   */
  protected function formatCacheTime(int $seconds): string {
    if ($seconds >= 86400) {
      $days = floor($seconds / 86400);
      return $days . 'd';
    }
    elseif ($seconds >= 3600) {
      $hours = floor($seconds / 3600);
      return $hours . 'h';
    }
    elseif ($seconds >= 60) {
      $minutes = floor($seconds / 60);
      return $minutes . 'm';
    }
    return $seconds . 's';
  }

  /**
   * Detects the render mode of a view display.
   *
   * @param array<string, mixed> $display_options
   *   The display options.
   *
   * @return array<string, mixed>
   *   Array with render mode information.
   */
  protected function detectRenderMode(array $display_options): array {
    $row_plugin = $display_options['row']['type'] ?? 'fields';
    $style_plugin = $display_options['style']['type'] ?? 'default';
    $fields_count = count($display_options['fields'] ?? []);

    $is_table_format = $this->isTableFormat($style_plugin);
    $is_entity = $this->isEntityRowPlugin($row_plugin);
    $is_fields = $row_plugin === 'fields' && !$is_entity;

    // The labels are plain text: they are stored in the results and escaped
    // when rendered.
    $format_label = $this->getStylePluginLabels()[$style_plugin] ?? ucfirst($style_plugin);
    [$mode, $row_label] = $this->determineRenderModeAndLabel($is_fields, $is_entity, $row_plugin, $fields_count, $display_options);

    return [
      'mode' => $mode,
      'label' => $format_label . ' - ' . $row_label,
      'format_label' => $format_label,
      'row_label' => $row_label,
      'is_fields' => $is_fields,
      'is_table_format' => $is_table_format,
      'row_plugin' => $row_plugin,
      'style_plugin' => $style_plugin,
      'fields_count' => $fields_count,
    ];
  }

  /**
   * Checks whether the style plugin is a table-like format.
   *
   * @param string $style_plugin
   *   The style plugin identifier.
   *
   * @return bool
   *   TRUE if it is a table-like format where fields are expected.
   */
  private function isTableFormat(string $style_plugin): bool {
    return in_array($style_plugin, ['table', 'grid', 'html_list', 'list'], TRUE);
  }

  /**
   * Checks whether the row plugin renders a full entity.
   *
   * @param string $row_plugin
   *   The row plugin identifier.
   *
   * @return bool
   *   TRUE if the row plugin renders a full entity.
   */
  private function isEntityRowPlugin(string $row_plugin): bool {
    if (str_starts_with($row_plugin, 'entity:')) {
      return TRUE;
    }
    return in_array($row_plugin, ['entity', 'node'], TRUE);
  }

  /**
   * Determines the render mode string and row label.
   *
   * @param bool $is_fields
   *   Whether the display uses fields mode.
   * @param bool $is_entity
   *   Whether the display renders full entities.
   * @param string $row_plugin
   *   The row plugin identifier.
   * @param int $fields_count
   *   The number of fields in the display.
   * @param array<string, mixed> $display_options
   *   The display options for extracting view mode.
   *
   * @return array{0: string, 1: string}
   *   A tuple of [mode, row_label].
   */
  private function determineRenderModeAndLabel(bool $is_fields, bool $is_entity, string $row_plugin, int $fields_count, array $display_options): array {
    if ($is_fields) {
      return ['fields', $this->plainText($this->t('Fields (@count)', ['@count' => $fields_count]))];
    }
    if ($is_entity) {
      $view_mode = $display_options['row']['options']['view_mode'] ?? 'default';
      return ['rendered_entity', $this->plainText($this->t('Rendered entity (@mode)', ['@mode' => $view_mode]))];
    }
    return ['other', ucfirst($row_plugin)];
  }

  /**
   * Determines if a view is an admin view.
   *
   * @param string $view_id
   *   The view ID.
   * @param string $base_table
   *   The view's base table.
   * @param array<string, mixed> $display_options
   *   The display options.
   *
   * @return bool
   *   TRUE if this is an admin view.
   */
  protected function isAdminView(string $view_id, string $base_table, array $display_options): bool {
    // Check by view ID. Only 'admin_' is a prefix: others such as 'content'
    // would also match frontend views like content_recent.
    if (str_starts_with($view_id, 'admin_') || in_array($view_id, self::ADMIN_VIEW_IDS, TRUE)) {
      return TRUE;
    }

    // Check by path. Views stores page paths without a leading slash
    // (admin/content), so both forms are normalized before comparing.
    $path = trim((string) ($display_options['path'] ?? ''), '/');
    foreach (self::ADMIN_PATH_PATTERNS as $pattern) {
      if ($path === $pattern || str_starts_with($path, $pattern . '/')) {
        return TRUE;
      }
    }

    // Check by base table.
    if (in_array($base_table, self::ADMIN_BASE_TABLES, TRUE)) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Parses cache excluded views from a multiline string.
   *
   * @param string $raw
   *   Multiline string with one view ID per line.
   *
   * @return array<int, string>
   *   Array of view machine names.
   */
  protected function parseCacheExcludedViews(string $raw): array {
    return $this->parseViewIdList($raw, self::DEFAULT_CACHE_EXCLUDED_VIEWS);
  }

  /**
   * Parses a list of view IDs from a multiline string.
   *
   * @param string $raw
   *   Multiline string with one view ID per line.
   * @param array<int, string> $defaults
   *   The view IDs to use when the string is empty.
   *
   * @return array<int, string>
   *   Array of view machine names.
   */
  protected function parseViewIdList(string $raw, array $defaults): array {
    if ($raw === '') {
      return $defaults;
    }

    $lines = explode("\n", $raw);
    $views = [];
    foreach ($lines as $line) {
      $trimmed = trim($line);
      if ($trimmed !== '') {
        $views[] = $trimmed;
      }
    }

    return $views;
  }

  /**
   * Analyzes access configuration for a view display.
   *
   * Determines whether anonymous users can access the display based on
   * the configured access plugin. This uses static config analysis:
   * - 'none': No restriction — anonymous CAN access.
   * - 'perm': Permission-based — check if anonymous role has the permission.
   * - 'role': Role-based — check if anonymous role is included.
   *
   * @param string $display_plugin
   *   The display plugin type (e.g., 'default', 'page', 'block').
   * @param array<string, mixed> $display_options
   *   The merged display options.
   *
   * @return array{anon_accessible: bool, access_plugin: string, access_label: string}
   *   Array with anonymous accessibility info.
   */
  protected function analyzeDisplayAccess(string $display_plugin, array $display_options): array {
    // Default/master displays don't have direct access — skip.
    if ($display_plugin === 'default') {
      return [
        'anon_accessible' => FALSE,
        'access_plugin' => 'default',
        'access_label' => (string) $this->t('Master display'),
      ];
    }

    $access_config = $display_options['access'] ?? [];
    $access_type = $access_config['type'] ?? 'none';
    $access_options = $access_config['options'] ?? [];

    return match ($access_type) {
      'none' => $this->buildUnrestrictedAccessResult(),
      'perm' => $this->buildPermissionAccessResult($access_options),
      'role' => $this->buildRoleAccessResult($access_options),
      default => $this->buildCustomAccessResult($access_type),
    };
  }

  /**
   * Builds the access result for unrestricted (no access control) displays.
   *
   * @return array{anon_accessible: bool, access_plugin: string, access_label: string}
   *   Access info indicating anyone can access.
   */
  private function buildUnrestrictedAccessResult(): array {
    return [
      'anon_accessible' => TRUE,
      'access_plugin' => 'none',
      'access_label' => (string) $this->t('Unrestricted'),
    ];
  }

  /**
   * Builds the access result for permission-based access control.
   *
   * @param array<string, mixed> $access_options
   *   The access plugin options.
   *
   * @return array{anon_accessible: bool, access_plugin: string, access_label: string}
   *   Access info with permission-based check.
   */
  private function buildPermissionAccessResult(array $access_options): array {
    $permission = $access_options['perm'] ?? 'access content';
    return [
      'anon_accessible' => $this->anonymousHasPermission($permission),
      'access_plugin' => 'perm',
      'access_label' => $this->plainText($this->t('Permission: @perm', ['@perm' => $permission])),
    ];
  }

  /**
   * Builds the access result for role-based access control.
   *
   * @param array<string, mixed> $access_options
   *   The access plugin options.
   *
   * @return array{anon_accessible: bool, access_plugin: string, access_label: string}
   *   Access info with role-based check.
   */
  private function buildRoleAccessResult(array $access_options): array {
    $allowed_roles = $access_options['role'] ?? [];
    $roles_list = array_keys(array_filter($allowed_roles));
    return [
      'anon_accessible' => !empty($allowed_roles['anonymous']),
      'access_plugin' => 'role',
      'access_label' => $this->plainText($this->t('Roles: @roles', [
        '@roles' => implode(', ', $roles_list) ?: 'none',
      ])),
    ];
  }

  /**
   * Builds the access result for custom access plugins.
   *
   * @param string $access_type
   *   The custom access plugin type.
   *
   * @return array{anon_accessible: bool, access_plugin: string, access_label: string}
   *   Access info assuming restricted access.
   */
  private function buildCustomAccessResult(string $access_type): array {
    return [
      'anon_accessible' => FALSE,
      'access_plugin' => $access_type,
      'access_label' => $this->plainText($this->t('Custom: @type', ['@type' => $access_type])),
    ];
  }

  /**
   * Checks if the anonymous role has a specific permission.
   *
   * @param string $permission
   *   The permission to check.
   *
   * @return bool
   *   TRUE if anonymous has the permission.
   */
  protected function anonymousHasPermission(string $permission): bool {
    if ($this->anonymousPermissions === NULL) {
      $anon_role = $this->entityTypeManager->getStorage('user_role')->load('anonymous');
      $this->anonymousPermissions = $anon_role instanceof RoleInterface ? $anon_role->getPermissions() : [];
    }

    return in_array($permission, $this->anonymousPermissions, TRUE);
  }

  /**
   * Analyzes Search API views for MySQL field rendering.
   *
   * Detects fields in Search API views that load data from the database
   * instead of using indexed values. This happens when:
   * - A field uses plugin_id 'search_api_field'
   *   with 'field_rendering: true'
   * - A field uses a non-Search API plugin
   *   (like 'field', 'entity_reference_label')
   * - A field has 'link_to_item: true' (Search API
   *   fields) which generates entity URLs
   * - A field has 'link_to_entity: true' (standard
   *   Views fields) which generates entity URLs.
   *
   * @param array<string, \Drupal\views\ViewEntityInterface> $views
   *   Array of view entities keyed by entity ID.
   * @param bool $ignore_warnings
   *   If TRUE, acknowledge the issues: they are listed as information and
   *   are not counted.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeSearchApi(array $views, bool $ignore_warnings = FALSE): array {
    $results = [];
    $warnings = 0;

    foreach ($views as $view) {
      if (!str_starts_with($view->get('base_table'), 'search_api_index_')) {
        continue;
      }

      foreach ($this->analyzeSearchApiViewFields($view) as $item) {
        if ($ignore_warnings) {
          $item = $this->acknowledgeResultItem($item, (string) $this->t('ignored in the Views audit settings'));
        }
        else {
          $warnings++;
        }
        $results[] = $item;
      }
    }

    return $this->createResult($results, 0, $warnings, 0);
  }

  /**
   * Analyzes fields of a single Search API view for MySQL query triggers.
   *
   * @param mixed $view
   *   The view entity to analyze.
   *
   * @return array<int, array<string, mixed>>
   *   Array of result items for fields that trigger MySQL queries.
   */
  private function analyzeSearchApiViewFields(mixed $view): array {
    $view_id = $view->id();
    $view_label = $view->label() ?: $view_id;
    $severity = 'warning';

    $displays = $view->get('display');
    $default_fields = $displays['default']['display_options']['fields'] ?? [];
    $items = [];

    foreach ($displays as $display_id => $display) {
      if ($display['display_plugin'] === 'default') {
        continue;
      }

      $fields = array_merge($default_fields, $display['display_options']['fields'] ?? []);
      $items = array_merge($items, $this->analyzeSearchApiDisplayFields(
        $severity, $view_id, $view_label, $display_id, $fields,
      ));
    }

    return $items;
  }

  /**
   * Analyzes fields of a single display for MySQL query triggers.
   *
   * @param string $severity
   *   The severity level to use for results.
   * @param string $view_id
   *   The view machine name.
   * @param string $view_label
   *   The view human-readable label.
   * @param string $display_id
   *   The display machine name.
   * @param array<string, mixed> $fields
   *   The merged fields configuration.
   *
   * @return array<int, array<string, mixed>>
   *   Array of result items for fields that trigger MySQL queries.
   */
  private function analyzeSearchApiDisplayFields(string $severity, string $view_id, string $view_label, string $display_id, array $fields): array {
    $items = [];
    foreach ($fields as $field_id => $field_config) {
      $reasons = $this->getFieldMysqlQueryReasons($field_config);
      if (!empty($reasons)) {
        $items[] = $this->createSearchApiFieldResult(
          $severity, $view_id, $view_label, $display_id, $field_id, $field_config, $reasons,
        );
      }
    }
    return $items;
  }

  /**
   * Determines reasons why a Search API field triggers MySQL queries.
   *
   * @param array<string, mixed> $field_config
   *   The field configuration array from the view display.
   *
   * @return array<int, string>
   *   Array of reason strings. Empty if no MySQL queries are triggered.
   */
  private function getFieldMysqlQueryReasons(array $field_config): array {
    $reasons = [];
    $plugin_reason = $this->getPluginMysqlReason($field_config);

    if ($plugin_reason !== NULL) {
      $reasons[] = $plugin_reason;
    }
    if (!empty($field_config['link_to_item'])) {
      $reasons[] = 'link_to_item enabled';
    }
    if ($this->hasLinkToEntity($field_config)) {
      $reasons[] = 'link_to_entity enabled';
    }

    return $reasons;
  }

  /**
   * Checks if a field plugin triggers MySQL queries.
   *
   * @param array<string, mixed> $field_config
   *   The field configuration.
   *
   * @return string|null
   *   The reason string, or NULL if no plugin-based reason.
   */
  private function getPluginMysqlReason(array $field_config): ?string {
    $plugin_id = $field_config['plugin_id'] ?? '';

    if ($plugin_id === 'search_api_field' && !empty($field_config['field_rendering'])) {
      return 'field_rendering enabled';
    }
    if ($plugin_id !== '' && !str_starts_with($plugin_id, 'search_api') && !in_array($plugin_id, self::SEARCH_API_SAFE_PLUGINS, TRUE)) {
      return 'non-Search API plugin';
    }

    return NULL;
  }

  /**
   * Checks if link_to_entity is enabled in field config.
   *
   * @param array<string, mixed> $field_config
   *   The field configuration.
   *
   * @return bool
   *   TRUE if link_to_entity is enabled.
   */
  private function hasLinkToEntity(array $field_config): bool {
    return !empty($field_config['link_to_entity'])
      || !empty($field_config['settings']['link_to_entity']);
  }

  /**
   * Creates a result item for a Search API field triggering MySQL queries.
   *
   * @param string $severity
   *   The severity level ('warning' or 'notice').
   * @param string $view_id
   *   The view machine name.
   * @param string $view_label
   *   The view human-readable label.
   * @param string $display_id
   *   The display machine name.
   * @param string $field_id
   *   The field machine name.
   * @param array<string, mixed> $field_config
   *   The field configuration array.
   * @param array<int, string> $reasons
   *   Array of reason strings for MySQL queries.
   *
   * @return array<string, mixed>
   *   The result item array.
   */
  private function createSearchApiFieldResult(
    string $severity,
    string $view_id,
    string $view_label,
    string $display_id,
    string $field_id,
    array $field_config,
    array $reasons,
  ): array {
    $reason = implode(', ', $reasons);
    $link_to_entity = $field_config['link_to_entity'] ?? FALSE;
    $settings_link_to_entity = $field_config['settings']['link_to_entity'] ?? FALSE;

    return $this->createResultItem(
      $severity,
      'SEARCHAPI_MYSQL_RENDER',
      $this->t('Search API view @view:@display renders field @field from database (@reason)', [
        '@view' => $view_label,
        '@display' => $display_id,
        '@field' => $field_id,
        '@reason' => $reason,
      ]),
      [
        'view_id' => $view_id,
        'view_label' => $view_label,
        'display_id' => $display_id,
        'field_id' => $field_id,
        'plugin_id' => $field_config['plugin_id'] ?? '',
        'field_rendering' => $field_config['field_rendering'] ?? FALSE,
        'link_to_item' => $field_config['link_to_item'] ?? FALSE,
        'link_to_entity' => $link_to_entity || $settings_link_to_entity,
        'reason' => $reason,
      ]
    );
  }

  /**
   * Analyzes Search API views cache configuration excluding those with facets.
   *
   * This analysis identifies Search API views that
   * don't have facets configured, showing their cache
   * settings to help optimize performance. Views with
   * facets are excluded because they typically require
   * special cache handling.
   *
   * @param array<string, \Drupal\views\ViewEntityInterface> $views
   *   Array of view entities keyed by entity ID.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeSearchApiCache(array $views): array {
    $results = [];
    $warnings = 0;
    $notices = 0;

    // First, collect all view/display combinations that have facets configured.
    $displays_with_facets = $this->getDisplaysWithFacets();

    // Analyze each Search API view display.
    foreach ($views as $view) {
      $base_table = $view->get('base_table');

      // Only process Search API views.
      if (!str_starts_with($base_table, 'search_api_index_')) {
        continue;
      }

      $display_results = $this->analyzeSearchApiViewDisplays(
        $view,
        $displays_with_facets
      );

      foreach ($display_results as $result) {
        $results[] = $result['item'];
        $warnings += (int) $result['warnings'];
        $notices += (int) $result['notices'];
      }
    }

    return $this->createResult($results, 0, $warnings, $notices);
  }

  /**
   * Analyzes all displays of a single Search API view for cache configuration.
   *
   * @param \Drupal\views\ViewEntityInterface $view
   *   The view entity to analyze.
   * @param array<string, array<int, array<string, string>>> $displays_with_facets
   *   Map of view/display keys that have facets configured.
   *
   * @return array<int, array{item: array<string, mixed>, warnings: int, notices: int}>
   *   Array of display analysis results.
   */
  private function analyzeSearchApiViewDisplays(
    mixed $view,
    array $displays_with_facets,
  ): array {
    $view_id = (string) ($view->id() ?? '');
    $view_label = (string) ($view->label() ?: $view_id);
    $index_id = str_replace('search_api_index_', '', $view->get('base_table'));

    $displays = $view->get('display');
    $default_display = $displays['default']['display_options'] ?? [];
    $display_results = [];

    foreach ($displays as $display_id => $display) {
      if ($display['display_plugin'] === 'default') {
        continue;
      }

      $result = $this->analyzeSearchApiSingleDisplay(
        $view_id,
        $view_label,
        $index_id,
        $display_id,
        $display,
        $default_display,
        $displays_with_facets
      );

      if ($result !== NULL) {
        $display_results[] = $result;
      }
    }

    return $display_results;
  }

  /**
   * Analyzes a single Search API view display for cache configuration.
   *
   * @param string $view_id
   *   The view machine name.
   * @param string $view_label
   *   The view human-readable label.
   * @param string $index_id
   *   The Search API index ID.
   * @param string $display_id
   *   The display machine name.
   * @param array<string, mixed> $display
   *   The display configuration array.
   * @param array<string, mixed> $default_display
   *   The default display options for inheritance.
   * @param array<string, array<int, array<string, string>>> $displays_with_facets
   *   Map of view/display keys that have facets configured.
   *
   * @return array{item: array<string, mixed>, warnings: int, notices: int}|null
   *   An array with 'item', 'warnings', and 'notices' keys, or NULL to skip.
   */
  private function analyzeSearchApiSingleDisplay(
    string $view_id,
    string $view_label,
    string $index_id,
    string $display_id,
    array $display,
    array $default_display,
    array $displays_with_facets,
  ): ?array {
    $display_options = $display['display_options'] ?? [];
    $merged_options = array_merge($default_display, $display_options);

    if ($this->shouldSkipSearchApiDisplay($view_id, $display_id, $merged_options, $displays_with_facets)) {
      return NULL;
    }

    $cache_config = $merged_options['cache'] ?? [];
    $cache_type = $cache_config['type'] ?? 'none';
    $cache_options = $cache_config['options'] ?? [];
    $cache_details = $this->getCacheDetails($cache_config);
    $cache_time_seconds = $this->calculateTimeCacheSeconds($cache_type, $cache_options);
    $severity = $this->determineCacheSeverity($cache_type, $cache_time_seconds);

    $details = $this->buildSearchApiCacheDetails(
      $view_id, $view_label, $index_id, $display_id,
      $display, $default_display, $merged_options,
      $cache_type, $cache_details, $cache_time_seconds
    );

    return [
      'item' => $this->createResultItem(
        $severity,
        'SEARCHAPI_CACHE',
        $this->t('Search API view @view:@display - Cache: @cache', [
          '@view' => $view_label,
          '@display' => $display_id,
          '@cache' => $cache_details['label'],
        ]),
        $details
      ),
      'warnings' => $severity === 'warning' ? 1 : 0,
      'notices' => $severity === 'notice' ? 1 : 0,
    ];
  }

  /**
   * Checks whether a Search API display should be skipped.
   *
   * @param string $view_id
   *   The view ID.
   * @param string $display_id
   *   The display ID.
   * @param array<string, mixed> $merged_options
   *   The merged display options.
   * @param array<string, array<int, array<string, string>>> $displays_with_facets
   *   Map of displays that have facets.
   *
   * @return bool
   *   TRUE if the display should be skipped.
   */
  private function shouldSkipSearchApiDisplay(
    string $view_id,
    string $display_id,
    array $merged_options,
    array $displays_with_facets,
  ): bool {
    $facet_key = $view_id . '__' . $display_id;
    if (isset($displays_with_facets[$facet_key])) {
      return TRUE;
    }
    return !($merged_options['enabled'] ?? TRUE);
  }

  /**
   * Builds the details array for a Search API cache analysis item.
   *
   * @param string $view_id
   *   The view ID.
   * @param string $view_label
   *   The view label.
   * @param string $index_id
   *   The Search API index ID.
   * @param string $display_id
   *   The display ID.
   * @param array<string, mixed> $display
   *   The display configuration.
   * @param array<string, mixed> $default_display
   *   The default display options.
   * @param array<string, mixed> $merged_options
   *   The merged display options.
   * @param string $cache_type
   *   The cache type identifier.
   * @param array<string, string> $cache_details
   *   The cache details with 'label' key.
   * @param int $cache_time_seconds
   *   The effective cache time in seconds.
   *
   * @return array<string, mixed>
   *   The details array.
   */
  private function buildSearchApiCacheDetails(
    string $view_id,
    string $view_label,
    string $index_id,
    string $display_id,
    array $display,
    array $default_display,
    array $merged_options,
    string $cache_type,
    array $cache_details,
    int $cache_time_seconds,
  ): array {
    $display_options = $display['display_options'] ?? [];
    $display_plugin = $display['display_plugin'] ?? 'unknown';

    return [
      'view_id' => $view_id,
      'view_label' => $view_label,
      'display_id' => $display_id,
      'display_title' => $display_options['title'] ?? $default_display['title'] ?? '',
      'display_plugin' => $display_plugin,
      'display_type_label' => $this->getDisplayTypeLabels()[$display_plugin] ?? ucfirst($display_plugin),
      'path' => $merged_options['path'] ?? '',
      'index_id' => $index_id,
      'cache_type' => $cache_type,
      'cache_label' => $cache_details['label'],
      'cache_time_seconds' => $cache_time_seconds,
      'cache_time_label' => $cache_time_seconds > 0 ? $this->formatCacheTime($cache_time_seconds) : '',
      'has_facets' => FALSE,
    ];
  }

  /**
   * Calculates the effective cache time in seconds for time-based cache.
   *
   * Uses the minimum of results_lifespan and output_lifespan when both are
   * positive, otherwise uses whichever is positive.
   *
   * @param string $cache_type
   *   The cache type (e.g., 'time', 'search_api_time').
   * @param array<string, mixed> $cache_options
   *   The cache options array.
   *
   * @return int
   *   The effective cache time in seconds, or 0 if not time-based.
   */
  private function calculateTimeCacheSeconds(string $cache_type, array $cache_options): int {
    if (!in_array($cache_type, ['time', 'search_api_time'], TRUE)) {
      return 0;
    }

    $results_lifespan = (int) ($cache_options['results_lifespan'] ?? 0);
    $output_lifespan = (int) ($cache_options['output_lifespan'] ?? 0);

    if ($results_lifespan > 0 && $output_lifespan > 0) {
      return min($results_lifespan, $output_lifespan);
    }

    return max($results_lifespan, $output_lifespan);
  }

  /**
   * Determines the severity level based on cache configuration.
   *
   * @param string $cache_type
   *   The cache type identifier.
   * @param int $cache_time_seconds
   *   The effective cache time in seconds.
   *
   * @return string
   *   The severity level: 'warning', 'notice', or 'info'.
   */
  private function determineCacheSeverity(string $cache_type, int $cache_time_seconds): string {
    if ($cache_type === 'none' || $cache_type === 'search_api_none') {
      return 'warning';
    }

    $is_time_based = in_array($cache_type, ['time', 'search_api_time'], TRUE);
    if ($is_time_based && $cache_time_seconds > 0 && $cache_time_seconds < self::MIN_RECOMMENDED_CACHE_TIME) {
      return 'notice';
    }

    return 'info';
  }

  /**
   * Gets all view displays that have facets configured.
   *
   * Reads facet configuration to determine which view/display combinations
   * have facets attached to them.
   *
   * @return array<string, array<int, array<string, string>>>
   *   Associative array where keys are "view_id__display_id" and values
   *   are arrays of facet IDs configured for that display.
   */
  protected function getDisplaysWithFacets(): array {
    $displays_with_facets = [];

    // Check if facets module is installed.
    if (!$this->moduleHandler->moduleExists('facets')) {
      return $displays_with_facets;
    }

    // Load all facet configurations.
    $facet_configs = $this->configFactory->listAll('facets.facet.');

    foreach ($facet_configs as $config_name) {
      $config = $this->configFactory->get($config_name);
      $facet_source_id = $config->get('facet_source_id');
      $facet_id = $config->get('id');
      $facet_name = $config->get('name');

      if (!$facet_source_id) {
        continue;
      }

      // Parse facet_source_id format:
      // "search_api:views_page__view_id__display_id"
      // or "search_api:views_block__view_id__display_id".
      if (preg_match('/^search_api:views_(?:page|block|rest_export|data_export|embed|attachment)__(.+)__(.+)$/', $facet_source_id, $matches)) {
        $view_id = $matches[1];
        $display_id = $matches[2];
        $key = $view_id . '__' . $display_id;

        if (!isset($displays_with_facets[$key])) {
          $displays_with_facets[$key] = [];
        }
        $displays_with_facets[$key][] = [
          'id' => $facet_id,
          'name' => $facet_name,
        ];
      }
    }

    return $displays_with_facets;
  }

  /**
   * Score weights for each factor.
   */
  protected const SCORE_WEIGHTS = [
    'cache_config' => 35,
    'relationships' => 10,
    'cache_tags' => 15,
    'anonymous_access' => 10,
    'searchapi_rendering' => 20,
    'searchapi_cache' => 10,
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
   * Weight for frontend issues (more critical).
   */
  protected const FRONTEND_WEIGHT = 1.0;

  /**
   * Weight for admin issues (less critical).
   */
  protected const ADMIN_WEIGHT = 0.5;

  /**
   * Calculates scores for all factors using volume-aware penalty scoring.
   *
   * Formula: score = 100 - (issue_percentage * PENALTY_MULTIPLIER)
   *
   * This considers both the volume of views and applies a multiplier
   * to make issues more impactful than simple percentages.
   *
   * Frontend issues have higher weight (1.0) than admin issues (0.5).
   *
   * @param array<string, mixed> $displays_results
   *   Displays analysis results.
   * @param array<string, mixed> $searchapi_results
   *   Search API analysis results.
   * @param array<string, mixed> $searchapi_cache_results
   *   Search API cache analysis results.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   *
   * @return array<string, mixed>
   *   Score data with overall and factors.
   */
  protected function calculateScores(array $displays_results, array $searchapi_results, array $searchapi_cache_results, int $relationships_threshold): array {
    $stats = $this->collectDisplayStatistics($displays_results, $relationships_threshold);

    $weighted_total = ($stats['total_frontend'] * self::FRONTEND_WEIGHT)
      + ($stats['total_admin'] * self::ADMIN_WEIGHT);

    $factors = [];
    $factors['cache_config'] = $this->buildCacheConfigFactor($stats, $weighted_total);
    $factors['relationships'] = $this->buildRelationshipsFactor($stats, $weighted_total, $relationships_threshold);
    $factors['cache_tags'] = $this->buildCacheTagsFactor($stats);
    $factors['anonymous_access'] = $this->buildAnonymousAccessFactor($stats);

    if ($this->moduleHandler->moduleExists('search_api')) {
      $factors['searchapi_rendering'] = $this->buildSearchApiRenderingFactor($searchapi_results);
      $factors['searchapi_cache'] = $this->buildSearchApiCacheFactor($searchapi_cache_results);
    }

    return [
      'factors' => $factors,
    ];
  }

  /**
   * Collects display statistics in a single pass through the results.
   *
   * @param array<string, mixed> $displays_results
   *   Displays analysis results.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   *
   * @return array<string, int>
   *   Statistics array with counts for all scoring factors.
   */
  private function collectDisplayStatistics(array $displays_results, int $relationships_threshold): array {
    $stats = $this->initializeDisplayStats();

    foreach ($displays_results['results'] ?? [] as $item) {
      $this->collectSingleDisplayStats($item, $relationships_threshold, $stats);
    }

    return $stats;
  }

  /**
   * Initializes the display statistics array with zero values.
   *
   * @return array<string, int>
   *   Statistics array with all counters set to zero.
   */
  private function initializeDisplayStats(): array {
    return [
      'total_enabled' => 0,
      'total_frontend' => 0,
      'total_admin' => 0,
      'total_tag_cache' => 0,
      'total_tag_cache_frontend' => 0,
      'total_tag_cache_admin' => 0,
      'cache_issues_frontend' => 0,
      'cache_issues_admin' => 0,
      'relationship_issues_frontend' => 0,
      'relationship_issues_admin' => 0,
      'cache_tag_issues_frontend' => 0,
      'cache_tag_issues_admin' => 0,
      'anon_access_admin' => 0,
    ];
  }

  /**
   * Collects statistics from a single display result item.
   *
   * @param array<string, mixed> $item
   *   A single result item from the displays analysis.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   * @param array<string, int> $stats
   *   Statistics array (passed by reference).
   */
  private function collectSingleDisplayStats(array $item, int $relationships_threshold, array &$stats): void {
    if (($item['code'] ?? '') !== 'VIEW_DISPLAY') {
      return;
    }

    $details = $item['details'] ?? [];
    if (!($details['enabled'] ?? TRUE) || !empty($details['master_inherited'])) {
      return;
    }

    $stats['total_enabled']++;
    $admin_key = ($details['is_admin'] ?? FALSE) ? 'admin' : 'frontend';
    $stats['total_' . $admin_key]++;

    $this->collectCacheStats($details, $admin_key, $stats);
    $this->collectRelationshipStats($details, $admin_key, $relationships_threshold, $stats);
    $this->collectCacheTagStats($details, $admin_key, $stats);
    $this->collectAnonAccessStats($details, $stats);
  }

  /**
   * Collects cache-related statistics for a single display.
   *
   * @param array<string, mixed> $details
   *   The display details.
   * @param string $admin_key
   *   Either 'admin' or 'frontend'.
   * @param array<string, int> $stats
   *   Statistics array (passed by reference).
   */
  private function collectCacheStats(array $details, string $admin_key, array &$stats): void {
    $is_cache_excluded = $details['cache_excluded'] ?? FALSE;
    if ($is_cache_excluded) {
      return;
    }

    $cache_type = $details['cache_type'] ?? 'none';
    if ($cache_type === 'none') {
      $stats['cache_issues_' . $admin_key]++;
      return;
    }

    if ($cache_type === 'time' && $this->hasLowCacheTimeFromDetails($details)) {
      $stats['cache_issues_' . $admin_key]++;
    }
  }

  /**
   * Checks if a display has low cache time from its stored details.
   *
   * @param array<string, mixed> $details
   *   The display details.
   *
   * @return bool
   *   TRUE if the cache time is below the recommended minimum.
   */
  private function hasLowCacheTimeFromDetails(array $details): bool {
    $cache_details = $details['cache_details'] ?? [];
    $cache_options = $cache_details['options'] ?? [];
    $results_lifespan = (int) ($cache_options['results_lifespan'] ?? 0);
    $output_lifespan = (int) ($cache_options['output_lifespan'] ?? 0);

    $results_too_low = $results_lifespan > 0 && $results_lifespan < self::MIN_RECOMMENDED_CACHE_TIME;
    $output_too_low = $output_lifespan > 0 && $output_lifespan < self::MIN_RECOMMENDED_CACHE_TIME;

    return $results_too_low || $output_too_low;
  }

  /**
   * Collects relationship statistics for a single display.
   *
   * @param array<string, mixed> $details
   *   The display details.
   * @param string $admin_key
   *   Either 'admin' or 'frontend'.
   * @param int $threshold
   *   The relationship warning threshold.
   * @param array<string, int> $stats
   *   Statistics array (passed by reference).
   */
  private function collectRelationshipStats(array $details, string $admin_key, int $threshold, array &$stats): void {
    if (($details['relationships_count'] ?? 0) > $threshold) {
      $stats['relationship_issues_' . $admin_key]++;
    }
  }

  /**
   * Collects cache tag statistics for a single display.
   *
   * @param array<string, mixed> $details
   *   The display details.
   * @param string $admin_key
   *   Either 'admin' or 'frontend'.
   * @param array<string, int> $stats
   *   Statistics array (passed by reference).
   */
  private function collectCacheTagStats(array $details, string $admin_key, array &$stats): void {
    $is_cache_excluded = $details['cache_excluded'] ?? FALSE;
    $cache_type = $details['cache_type'] ?? 'none';

    if ($is_cache_excluded || !in_array($cache_type, ['tag', 'advanced_views_cache'], TRUE)) {
      return;
    }

    $stats['total_tag_cache']++;
    $stats['total_tag_cache_' . $admin_key]++;

    if (($details['cache_tag_optimizable'] ?? FALSE) || ($details['cache_tag_incomplete'] ?? FALSE)) {
      $stats['cache_tag_issues_' . $admin_key]++;
    }
  }

  /**
   * Collects anonymous access statistics for a single display.
   *
   * @param array<string, mixed> $details
   *   The display details.
   * @param array<string, int> $stats
   *   Statistics array (passed by reference).
   */
  private function collectAnonAccessStats(array $details, array &$stats): void {
    if ($this->isAdminAnonAccessError($details)) {
      $stats['anon_access_admin']++;
    }
  }

  /**
   * Calculates a weighted penalty score from issue counts.
   *
   * @param int $frontend_issues
   *   Number of frontend issues.
   * @param int $admin_issues
   *   Number of admin issues.
   * @param float $weighted_total
   *   The weighted total of all displays.
   *
   * @return array{score: int, percentage: float}
   *   The calculated score and percentage.
   */
  private function calculateWeightedPenaltyScore(int $frontend_issues, int $admin_issues, float $weighted_total): array {
    $weighted_issues = ($frontend_issues * self::FRONTEND_WEIGHT)
      + ($admin_issues * self::ADMIN_WEIGHT);
    $percentage = $weighted_total > 0 ? ($weighted_issues / $weighted_total) * 100 : 0;
    $score = (int) max(0, round(100 - ($percentage * self::PENALTY_MULTIPLIER)));

    return ['score' => $score, 'percentage' => $percentage];
  }

  /**
   * Builds the cache configuration score factor.
   *
   * @param array<string, int> $stats
   *   The collected display statistics.
   * @param float $weighted_total
   *   The weighted total of all enabled displays.
   *
   * @return array<string, mixed>
   *   The factor array with score, weight, label, and description.
   */
  private function buildCacheConfigFactor(array $stats, float $weighted_total): array {
    $result = $this->calculateWeightedPenaltyScore(
      $stats['cache_issues_frontend'],
      $stats['cache_issues_admin'],
      $weighted_total
    );
    $issues_total = $stats['cache_issues_frontend'] + $stats['cache_issues_admin'];

    $description = $issues_total === 0
      ? $this->plainText($this->t('All @count enabled views have proper cache configured', [
        '@count' => $stats['total_enabled'],
      ]))
      : $this->plainText($this->t('@issues of @total views with cache issues (@frontend frontend, @admin admin) — @percent% weighted', [
        '@issues' => $issues_total,
        '@total' => $stats['total_enabled'],
        '@frontend' => $stats['cache_issues_frontend'],
        '@admin' => $stats['cache_issues_admin'],
        '@percent' => round($result['percentage'], 1),
      ]));

    return [
      'score' => $result['score'],
      'weight' => self::SCORE_WEIGHTS['cache_config'],
      'label' => (string) $this->t('Cache Configuration'),
      'description' => $description,
    ];
  }

  /**
   * Builds the relationships score factor.
   *
   * @param array<string, int> $stats
   *   The collected display statistics.
   * @param float $weighted_total
   *   The weighted total of all enabled displays.
   * @param int $relationships_threshold
   *   The relationship warning threshold.
   *
   * @return array<string, mixed>
   *   The factor array with score, weight, label, and description.
   */
  private function buildRelationshipsFactor(array $stats, float $weighted_total, int $relationships_threshold): array {
    $result = $this->calculateWeightedPenaltyScore(
      $stats['relationship_issues_frontend'],
      $stats['relationship_issues_admin'],
      $weighted_total
    );
    $issues_total = $stats['relationship_issues_frontend'] + $stats['relationship_issues_admin'];

    $description = $issues_total === 0
      ? $this->plainText($this->t('All views have optimal relationship count (≤@threshold)', [
        '@threshold' => $relationships_threshold,
      ]))
      : $this->plainText($this->t('@issues of @total views with excessive relationships (@frontend frontend, @admin admin) — @percent% weighted', [
        '@issues' => $issues_total,
        '@total' => $stats['total_enabled'],
        '@frontend' => $stats['relationship_issues_frontend'],
        '@admin' => $stats['relationship_issues_admin'],
        '@percent' => round($result['percentage'], 1),
      ]));

    return [
      'score' => $result['score'],
      'weight' => self::SCORE_WEIGHTS['relationships'],
      'label' => (string) $this->t('Relationships'),
      'description' => $description,
    ];
  }

  /**
   * Builds the cache tags score factor.
   *
   * Uses tag-cache views as the base for percentage calculation.
   *
   * @param array<string, int> $stats
   *   The collected display statistics.
   *
   * @return array<string, mixed>
   *   The factor array with score, weight, label, and description.
   */
  private function buildCacheTagsFactor(array $stats): array {
    $tag_weighted_total = ($stats['total_tag_cache_frontend'] * self::FRONTEND_WEIGHT)
      + ($stats['total_tag_cache_admin'] * self::ADMIN_WEIGHT);

    $result = $this->calculateWeightedPenaltyScore(
      $stats['cache_tag_issues_frontend'],
      $stats['cache_tag_issues_admin'],
      $tag_weighted_total
    );
    $issues_total = $stats['cache_tag_issues_frontend'] + $stats['cache_tag_issues_admin'];

    $description = $this->buildCacheTagsDescription($stats, $issues_total, $result['percentage']);

    return [
      'score' => $result['score'],
      'weight' => self::SCORE_WEIGHTS['cache_tags'],
      'label' => (string) $this->t('Cache Tags'),
      'description' => $description,
    ];
  }

  /**
   * Builds the description for the cache tags factor.
   *
   * @param array<string, int> $stats
   *   The collected display statistics.
   * @param int $issues_total
   *   Total number of cache tag issues.
   * @param float $percentage
   *   The weighted percentage of issues.
   *
   * @return string
   *   The factor description.
   */
  private function buildCacheTagsDescription(array $stats, int $issues_total, float $percentage): string {
    if ($issues_total === 0) {
      return $stats['total_tag_cache'] > 0
        ? $this->plainText($this->t('All @count views with tag-based cache use specific cache tags', [
          '@count' => $stats['total_tag_cache'],
        ]))
        : (string) $this->t('No views use tag-based cache');
    }

    return $this->plainText($this->t('@issues of @total tag-cached views use generic entity list tags (@frontend frontend, @admin admin) — @percent% weighted', [
      '@issues' => $issues_total,
      '@total' => $stats['total_tag_cache'],
      '@frontend' => $stats['cache_tag_issues_frontend'],
      '@admin' => $stats['cache_tag_issues_admin'],
      '@percent' => round($percentage, 1),
    ]));
  }

  /**
   * Builds the anonymous access score factor.
   *
   * Each admin view accessible by anonymous = 25 point penalty (harsh,
   * because this is a security issue — even one is significant).
   *
   * @param array<string, int> $stats
   *   The collected display statistics.
   *
   * @return array<string, mixed>
   *   The factor array with score, weight, label, and description.
   */
  private function buildAnonymousAccessFactor(array $stats): array {
    $anon_count = $stats['anon_access_admin'];
    $score = (int) max(0, 100 - ($anon_count * 25));

    $description = $anon_count === 0
      ? (string) $this->t('No administration views are accessible by anonymous users')
      : $this->plainText($this->formatPlural($anon_count, '1 administration view display accessible by anonymous users', '@count administration view displays accessible by anonymous users'));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['anonymous_access'],
      'label' => (string) $this->t('Anonymous Access'),
      'description' => $description,
    ];
  }

  /**
   * Builds the Search API rendering score factor.
   *
   * Uses penalty per issue since there is no "total fields" count.
   * Each warning = 10 points. Acknowledged findings are not counted.
   *
   * @param array<string, mixed> $searchapi_results
   *   Search API analysis results.
   *
   * @return array<string, mixed>
   *   The factor array with score, weight, label, and description.
   */
  private function buildSearchApiRenderingFactor(array $searchapi_results): array {
    $warnings = $searchapi_results['summary']['warnings'] ?? 0;
    $accepted = count(array_filter(
      $searchapi_results['results'] ?? [],
      fn(array $item): bool => !empty($item['details']['acknowledged']),
    ));
    $score = (int) max(0, 100 - ($warnings * 10));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['searchapi_rendering'],
      'label' => (string) $this->t('Search API Rendering'),
      'description' => match (TRUE) {
        $warnings > 0 => $this->plainText($this->formatPlural($warnings, '1 field loading from database', '@count fields loading from database')),
        $accepted > 0 => $this->plainText($this->formatPlural($accepted, '1 field loading from database, accepted in the settings', '@count fields loading from database, accepted in the settings')),
        default => (string) $this->t('All Search API fields use indexed data'),
      },
    ];
  }

  /**
   * Builds the Search API cache score factor.
   *
   * @param array<string, mixed> $searchapi_cache_results
   *   Search API cache analysis results.
   *
   * @return array<string, mixed>
   *   The factor array with score, weight, label, and description.
   */
  private function buildSearchApiCacheFactor(array $searchapi_cache_results): array {
    $total = count($searchapi_cache_results['results'] ?? []);
    $warnings = $searchapi_cache_results['summary']['warnings'] ?? 0;
    $percentage = $total > 0 ? ($warnings / $total) * 100 : 0;
    $score = (int) max(0, round(100 - ($percentage * self::PENALTY_MULTIPLIER)));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['searchapi_cache'],
      'label' => (string) $this->t('Search API Cache'),
      'description' => $warnings === 0
        ? $this->plainText($this->t('All @count Search API views (without facets) have cache configured', [
          '@count' => $total,
        ]))
        : $this->plainText($this->t('@issues of @total Search API views without cache — @percent%', [
          '@issues' => $warnings,
          '@total' => $total,
          '@percent' => round($percentage, 1),
        ])),
    ];
  }

  /**
   * Builds the Search API Cache section for views without facets.
   *
   * @param array<string, mixed> $searchapi_cache_data
   *   The searchapi_cache analysis data.
   *
   * @return array<string, mixed>
   *   Render array for the section.
   */
  protected function buildSearchApiCacheSection(array $searchapi_cache_data): array {
    $results = $searchapi_cache_data['results'] ?? [];
    $summary = $searchapi_cache_data['summary'] ?? [];

    $section_content = [];

    // Add explanation message.
    $section_content['explanation'] = $this->ui->message(
      (string) $this->t("These Search API views do not have facets configured. Since they don't need to handle facet interactions, they can safely use caching to improve performance."),
      'info'
    );

    // Build the table.
    $rows = [];
    foreach ($results as $item) {
      $rows[] = $this->buildSearchApiCacheRow($item);
    }

    $section_content['table'] = $this->ui->table(
      $this->buildSearchApiCacheHeaders(),
      $rows
    );

    // Determine section severity and build title.
    $warnings = $summary['warnings'] ?? 0;
    $notices = $summary['notices'] ?? 0;
    $severity = $this->determineSeverityFromCounts($warnings, $notices);
    $title = $this->buildSearchApiCacheSectionTitle(count($results), $warnings, $notices);

    return $this->ui->section(
      $title,
      $section_content,
      [
        'open' => TRUE,
        'severity' => $severity,
      ]
    );
  }

  /**
   * Builds table headers for the Search API cache section.
   *
   * @return array<int, array<string, mixed>>
   *   Array of header definitions.
   */
  private function buildSearchApiCacheHeaders(): array {
    return [
      $this->ui->header('', 'left', '40px'),
      $this->ui->header((string) $this->t('View')),
      $this->ui->header((string) $this->t('Display')),
      $this->ui->header((string) $this->t('Type')),
      $this->ui->header((string) $this->t('Index')),
      $this->ui->header((string) $this->t('Cache')),
      $this->ui->header((string) $this->t('Cache Time'), 'center', '100px'),
      $this->ui->header((string) $this->t('Path')),
    ];
  }

  /**
   * Builds a single table row for the Search API cache section.
   *
   * @param array<string, mixed> $item
   *   A result item from the analysis.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildSearchApiCacheRow(array $item): array {
    $details = $item['details'] ?? [];
    $type = $item['type'] ?? 'info';

    $display_title = $details['display_title'] ?: $details['display_id'];
    $row_severity = $this->mapItemTypeToRowSeverity($type);

    return $this->ui->row([
      $this->ui->cell($this->getItemSeverityIcon($type), ['align' => 'center']),
      $this->ui->cell($this->ui->itemName($details['view_label'], $details['view_id'])),
      $this->ui->cell($this->ui->itemName($display_title, $details['display_id'])),
      $this->ui->cell(Html::escape((string) ($details['display_type_label'] ?? $details['display_plugin']))),
      $this->ui->cell(Html::escape((string) ($details['index_id'] ?? ''))),
      $this->ui->cell($this->buildCacheBadge($details)),
      $this->ui->cell($details['cache_time_label'] ?? '-', ['align' => 'center']),
      $this->ui->cell(Html::escape((string) ($details['path'] ?? ''))),
    ], $row_severity);
  }

  /**
   * Returns the appropriate severity icon for an item type.
   *
   * @param string $type
   *   The item type ('warning', 'notice', or other).
   *
   * @return string
   *   The icon markup string.
   */
  private function getItemSeverityIcon(string $type): string {
    return match ($type) {
      'warning' => $this->ui->icon('warning'),
      'notice' => $this->ui->icon('info'),
      default => $this->ui->icon('check'),
    };
  }

  /**
   * Maps an item type to a row severity value.
   *
   * @param string $type
   *   The item type ('warning', 'notice', or other).
   *
   * @return string|null
   *   The row severity or NULL for default.
   */
  private function mapItemTypeToRowSeverity(string $type): ?string {
    return match ($type) {
      'warning' => 'warning',
      'notice' => 'notice',
      default => NULL,
    };
  }

  /**
   * Builds a cache badge based on cache type and time.
   *
   * @param array<string, mixed> $details
   *   The item details containing cache_type, cache_label, cache_time_seconds.
   *
   * @return string
   *   The badge markup string.
   */
  private function buildCacheBadge(array $details): string {
    $cache_type = $details['cache_type'] ?? 'none';
    $cache_label = $details['cache_label'] ?? '';

    if ($cache_type === 'none' || $cache_type === 'search_api_none') {
      return $this->ui->badge($cache_label, 'error');
    }

    if (in_array($cache_type, ['time', 'search_api_time'], TRUE)) {
      $cache_time = $details['cache_time_seconds'] ?? 0;
      $badge_type = ($cache_time > 0 && $cache_time < self::MIN_RECOMMENDED_CACHE_TIME) ? 'warning' : 'success';
      return $this->ui->badge($cache_label, $badge_type);
    }

    return $this->ui->badge($cache_label, 'success');
  }

  /**
   * Determines severity level from warning and notice counts.
   *
   * @param int $warnings
   *   Number of warnings.
   * @param int $notices
   *   Number of notices.
   *
   * @return string|null
   *   The severity level or NULL if no issues.
   */
  private function determineSeverityFromCounts(int $warnings, int $notices): ?string {
    if ($warnings > 0) {
      return 'warning';
    }
    if ($notices > 0) {
      return 'notice';
    }
    return NULL;
  }

  /**
   * Builds the title for the Search API cache section.
   *
   * @param int $display_count
   *   Number of displays.
   * @param int $warnings
   *   Number of warnings.
   * @param int $notices
   *   Number of notices.
   *
   * @return string
   *   The formatted section title.
   */
  private function buildSearchApiCacheSectionTitle(int $display_count, int $warnings, int $notices): string {
    $title_parts = [(string) $this->t('Displays: @count', ['@count' => $display_count])];
    if ($warnings > 0) {
      $title_parts[] = (string) $this->formatPlural($warnings, '1 warning', '@count warnings');
    }
    if ($notices > 0) {
      $title_parts[] = (string) $this->formatPlural($notices, '1 notice', '@count notices');
    }

    return (string) $this->t('Search API Cache (No Facets)') . ' (' . implode(', ', $title_parts) . ')';
  }

  /**
   * Determines severity level from statistics.
   *
   * @param array<string, int> $stats
   *   Statistics array from calculateGroupStats().
   *
   * @return string|null
   *   The severity level ('error', 'warning', 'notice') or NULL if none.
   */
  protected function getSeverityFromStats(array $stats): ?string {
    if ($stats['errors'] > 0) {
      return 'error';
    }
    if ($stats['warnings'] > 0) {
      return 'warning';
    }
    if ($stats['notices'] > 0) {
      return 'notice';
    }
    return NULL;
  }

  /**
   * Calculates statistics for a group of displays.
   *
   * @param array<int, array<string, mixed>> $displays
   *   Array of display items.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   *
   * @return array<string, int>
   *   Statistics array with views_count, displays_count,
   *   errors, warnings, notices.
   */
  protected function calculateGroupStats(array $displays, int $relationships_threshold): array {
    $views_set = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    foreach ($displays as $item) {
      $details = $item['details'] ?? [];
      $views_set[$details['view_id'] ?? ''] = TRUE;

      $counts = $this->countDisplayIssues($details, $relationships_threshold);
      $errors += $counts['errors'];
      $warnings += $counts['warnings'];
      $notices += $counts['notices'];
    }

    return [
      'views_count' => count($views_set),
      'displays_count' => count($displays),
      'errors' => $errors,
      'warnings' => $warnings,
      'notices' => $notices,
    ];
  }

  /**
   * Counts issues for a single display item.
   *
   * @param array<string, mixed> $details
   *   The display details from the analysis result item.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   *
   * @return array{errors: int, warnings: int, notices: int}
   *   Array with error, warning, and notice counts for this display.
   */
  private function countDisplayIssues(array $details, int $relationships_threshold): array {
    $enabled = $details['enabled'] ?? TRUE;

    if (!$enabled) {
      return ['errors' => 0, 'warnings' => 0, 'notices' => 1];
    }

    return [
      'errors' => $this->countDisplayErrors($details),
      'warnings' => $this->countDisplayWarnings($details, $relationships_threshold),
      'notices' => $this->countDisplayNotices($details),
    ];
  }

  /**
   * Counts errors for an enabled display.
   *
   * @param array<string, mixed> $details
   *   The display details.
   *
   * @return int
   *   The number of errors.
   */
  private function countDisplayErrors(array $details): int {
    // Admin view accessible by anonymous is an error.
    return $this->isAdminAnonAccessError($details) ? 1 : 0;
  }

  /**
   * Counts warnings for an enabled display.
   *
   * @param array<string, mixed> $details
   *   The display details.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   *
   * @return int
   *   The number of warnings.
   */
  private function countDisplayWarnings(array $details, int $relationships_threshold): int {
    $checks = [
      $this->hasNoCacheWarning($details),
      ($details['relationships_count'] ?? 0) > $relationships_threshold,
      $this->hasCacheTagWarning($details),
    ];
    return count(array_filter($checks));
  }

  /**
   * Checks if a display has a missing-cache warning.
   *
   * @param array<string, mixed> $details
   *   The display details.
   *
   * @return bool
   *   TRUE if cache is not configured and the view is not excluded.
   */
  private function hasNoCacheWarning(array $details): bool {
    return !($details['cache_excluded'] ?? FALSE)
      && ($details['cache_type'] ?? 'none') === 'none';
  }

  /**
   * Checks if a display has a cache tag warning.
   *
   * @param array<string, mixed> $details
   *   The display details.
   *
   * @return bool
   *   TRUE if the display uses generic or incomplete list tags and is not
   *   excluded.
   */
  private function hasCacheTagWarning(array $details): bool {
    return !($details['cache_excluded'] ?? FALSE)
      && (($details['cache_tag_optimizable'] ?? FALSE) || ($details['cache_tag_incomplete'] ?? FALSE));
  }

  /**
   * Counts notices for an enabled display.
   *
   * @param array<string, mixed> $details
   *   The display details.
   *
   * @return int
   *   The number of notices.
   */
  private function countDisplayNotices(array $details): int {
    $is_fields_render = $details['is_fields_render'] ?? FALSE;
    $is_table_format = $details['is_table_format'] ?? FALSE;

    // Fields render mode on non-table formats is a notice.
    return ($is_fields_render && !$is_table_format) ? 1 : 0;
  }

  /**
   * Builds a title with statistics for a group.
   *
   * @param string $base_title
   *   The base title.
   * @param array<string, int> $stats
   *   Statistics array from calculateGroupStats().
   *
   * @return string
   *   The formatted title.
   */
  protected function buildGroupTitle(string $base_title, array $stats): string {
    $parts = [];

    // Views and displays count.
    $parts[] = (string) $this->t('Views: @views', ['@views' => $stats['views_count']]);
    $parts[] = (string) $this->t('Displays: @displays', ['@displays' => $stats['displays_count']]);

    // Issues counts.
    $issues_parts = [];
    if ($stats['errors'] > 0) {
      $issues_parts[] = (string) $this->formatPlural($stats['errors'], '1 error', '@count errors');
    }
    if ($stats['warnings'] > 0) {
      $issues_parts[] = (string) $this->formatPlural($stats['warnings'], '1 warning', '@count warnings');
    }
    if ($stats['notices'] > 0) {
      $issues_parts[] = (string) $this->formatPlural($stats['notices'], '1 notice', '@count notices');
    }

    $title = $base_title . ' (' . implode(', ', $parts);
    if (!empty($issues_parts)) {
      $title .= ' - ' . implode(', ', $issues_parts);
    }
    $title .= ')';

    return $title;
  }

  /**
   * Builds a table for view displays.
   *
   * @param array<int, array<string, mixed>> $displays
   *   Array of display items.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   *
   * @return array<string, mixed>
   *   Render array for the table.
   */
  protected function buildDisplaysTable(array $displays, int $relationships_threshold): array {
    $headers = $this->buildDisplaysTableHeaders();
    $rows = [];

    foreach ($displays as $item) {
      $rows[] = $this->buildDisplaysTableRow($item['details'], $relationships_threshold);
    }

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds the table headers for the displays table.
   *
   * @return array<int, array<string, mixed>>
   *   Array of header definitions.
   */
  private function buildDisplaysTableHeaders(): array {
    return [
      $this->ui->header('', 'left', '40px'),
      $this->ui->header((string) $this->t('View')),
      $this->ui->header((string) $this->t('Display')),
      $this->ui->header((string) $this->t('Display Type')),
      $this->ui->header((string) $this->t('Render Mode')),
      $this->ui->header((string) $this->t('Entity/Bundle')),
      $this->ui->header((string) $this->t('Cache')),
      $this->ui->header((string) $this->t('Relations'), 'center', '80px'),
      $this->ui->header((string) $this->t('Anon'), 'center', '60px'),
      $this->ui->header((string) $this->t('Actions'), 'center', '100px'),
    ];
  }

  /**
   * Builds a single table row for the displays table.
   *
   * @param array<string, mixed> $details
   *   The display details from the analysis result item.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildDisplaysTableRow(array $details, int $relationships_threshold): array {
    $severity = $this->determineDisplayRowSeverity($details, $relationships_threshold);
    $display_title = $details['display_title'] ?: $details['display_id'];

    $view_name = $this->ui->itemName($details['view_label'], $details['view_id']);
    if (!($details['view_enabled'] ?? TRUE)) {
      $view_name .= ' ' . $this->ui->badge((string) $this->t('Disabled view'), 'neutral');
    }

    $cells = [
      $this->ui->cell($this->buildSeverityIcon($severity), ['align' => 'center']),
      $this->ui->cell($view_name),
      $this->ui->cell($this->ui->itemName($display_title, $details['display_id'])),
      $this->ui->cell(Html::escape((string) ($details['display_type_label'] ?? $details['display_plugin']))),
      $this->ui->cell(Html::escape((string) ($details['render_mode_label'] ?? 'Unknown'))),
      $this->ui->cell(Html::escape((string) ($details['entity_bundle_label'] ?? $details['base_table'] ?? ''))),
      $this->ui->cell($this->buildDisplayCacheBadge($details)),
      $this->ui->cell($this->buildRelationshipsBadge($details['relationships_count'] ?? 0, $relationships_threshold), ['align' => 'center']),
      $this->ui->cell($this->buildAnonAccessBadge($details), ['align' => 'center']),
      $this->ui->cell($this->buildEditButton($details['view_id'] ?? '', $details['display_id'] ?? ''), ['align' => 'center']),
    ];

    return $this->ui->row($cells, $severity);
  }

  /**
   * Determines the severity level for a display table row.
   *
   * @param array<string, mixed> $details
   *   The display details.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   *
   * @return string|null
   *   The severity level or NULL for no issues.
   */
  private function determineDisplayRowSeverity(array $details, int $relationships_threshold): ?string {
    $enabled = $details['enabled'] ?? TRUE;

    if (!$enabled) {
      return 'notice';
    }

    if ($this->isAdminAnonAccessError($details)) {
      return 'error';
    }

    if ($this->hasDisplayCacheWarning($details) || $this->hasRelationshipWarning($details, $relationships_threshold)) {
      return 'warning';
    }

    if ($this->isFieldsRenderNotice($details)) {
      return 'notice';
    }

    return NULL;
  }

  /**
   * Checks if admin view is accessible by anonymous users.
   *
   * @param array<string, mixed> $details
   *   The display details.
   *
   * @return bool
   *   TRUE if this is a security error.
   */
  private function isAdminAnonAccessError(array $details): bool {
    return ($details['is_admin'] ?? FALSE)
      && ($details['anon_accessible'] ?? FALSE)
      && !($details['access_excluded'] ?? FALSE);
  }

  /**
   * Checks if there's a cache-related warning for a display.
   *
   * @param array<string, mixed> $details
   *   The display details.
   *
   * @return bool
   *   TRUE if cache warning should be shown.
   */
  private function hasDisplayCacheWarning(array $details): bool {
    $is_cache_excluded = $details['cache_excluded'] ?? FALSE;
    if ($is_cache_excluded) {
      return FALSE;
    }

    $cache_type = $details['cache_type'] ?? 'none';
    return $cache_type === 'none' || ($details['cache_tag_optimizable'] ?? FALSE) || ($details['cache_tag_incomplete'] ?? FALSE);
  }

  /**
   * Checks if there's a relationship count warning.
   *
   * @param array<string, mixed> $details
   *   The display details.
   * @param int $relationships_threshold
   *   The threshold for relationship warnings.
   *
   * @return bool
   *   TRUE if relationship warning should be shown.
   */
  private function hasRelationshipWarning(array $details, int $relationships_threshold): bool {
    return ($details['relationships_count'] ?? 0) > $relationships_threshold;
  }

  /**
   * Checks if fields render on non-table format is a notice.
   *
   * @param array<string, mixed> $details
   *   The display details.
   *
   * @return bool
   *   TRUE if notice should be shown.
   */
  private function isFieldsRenderNotice(array $details): bool {
    return ($details['is_fields_render'] ?? FALSE) && !($details['is_table_format'] ?? FALSE);
  }

  /**
   * Builds a severity icon for the given severity level.
   *
   * @param string|null $severity
   *   The severity level or NULL for success.
   *
   * @return string
   *   The icon markup.
   */
  private function buildSeverityIcon(?string $severity): string {
    return match ($severity) {
      'error' => $this->ui->icon('error'),
      'warning' => $this->ui->icon('warning'),
      'notice' => $this->ui->icon('info'),
      default => $this->ui->icon('check'),
    };
  }

  /**
   * Builds a cache badge for a display row.
   *
   * @param array<string, mixed> $details
   *   The display details.
   *
   * @return string
   *   The badge markup.
   */
  private function buildDisplayCacheBadge(array $details): string {
    $cache_type = $details['cache_type'] ?? 'none';
    $cache_label = $details['cache_label'] ?? $cache_type;
    $badge_type = $this->determineCacheBadgeType($details, $cache_type);

    if ($badge_type === 'neutral') {
      return $this->ui->badge((string) $this->t('Excluded'), 'neutral');
    }

    return $this->ui->badge($cache_label, $badge_type);
  }

  /**
   * Determines the badge type for a display's cache configuration.
   *
   * @param array<string, mixed> $details
   *   The display details.
   * @param string $cache_type
   *   The cache type identifier.
   *
   * @return string
   *   The badge type: 'neutral', 'error', 'warning', or 'success'.
   */
  private function determineCacheBadgeType(array $details, string $cache_type): string {
    $is_excluded = $details['cache_excluded'] ?? FALSE;

    if ($is_excluded && $cache_type === 'none') {
      return 'neutral';
    }
    if ($cache_type === 'none') {
      return 'error';
    }
    if ($this->hasCacheTagWarning($details)) {
      return 'warning';
    }
    return 'success';
  }

  /**
   * Builds a relationships count badge.
   *
   * @param int $count
   *   The number of relationships.
   * @param int $threshold
   *   The warning threshold.
   *
   * @return string
   *   The badge markup.
   */
  private function buildRelationshipsBadge(int $count, int $threshold): string {
    if ($count > $threshold) {
      return $this->ui->badge((string) $count, 'warning');
    }
    if ($count > 0) {
      return $this->ui->badge((string) $count, 'info');
    }
    return $this->ui->badge((string) $count, 'neutral');
  }

  /**
   * Builds an anonymous access badge for a display.
   *
   * @param array<string, mixed> $details
   *   The display details.
   *
   * @return string
   *   The badge markup.
   */
  private function buildAnonAccessBadge(array $details): string {
    if (($details['display_plugin'] ?? '') === 'default') {
      return $this->ui->badge('—', 'neutral');
    }
    if ($details['anon_accessible'] ?? FALSE) {
      $badge_type = $this->isAdminAnonAccessError($details) ? 'error' : 'info';
      return $this->ui->badge((string) $this->t('Yes'), $badge_type);
    }
    return $this->ui->badge((string) $this->t('No'), 'success');
  }

  /**
   * Builds an edit button link for a view display.
   *
   * @param string $view_id
   *   The view machine name.
   * @param string $display_id
   *   The display machine name.
   *
   * @return string
   *   The edit button HTML markup, or an empty string when the Views UI
   *   module, which provides the edit page, is not installed.
   */
  private function buildEditButton(string $view_id, string $display_id): string {
    if ($view_id === '' || $display_id === '' || !$this->moduleHandler->moduleExists('views_ui')) {
      return '';
    }
    $edit_url = Url::fromRoute('entity.view.edit_display_form', [
      'view' => $view_id,
      'display_id' => $display_id,
    ])->toString();
    $edit_title = htmlspecialchars((string) $this->t('Edit view'), ENT_QUOTES, 'UTF-8');
    return '<a href="' . htmlspecialchars($edit_url, ENT_QUOTES, 'UTF-8') . '" class="button button--small" title="' . $edit_title . '">'
      . '<span aria-hidden="true">✎</span>'
      . '</a>';
  }

}
