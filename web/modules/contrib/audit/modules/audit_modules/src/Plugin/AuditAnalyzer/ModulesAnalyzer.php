<?php

declare(strict_types=1);

namespace Drupal\audit_modules\Plugin\AuditAnalyzer;

use Symfony\Component\Yaml\Yaml;
use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Component\Utility\Html;
use Drupal\Core\Extension\ExtensionLifecycle;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes installed modules and themes, and provides recommendations.
 */
#[AuditAnalyzer(
  id: 'modules',
  label: new TranslatableMarkup('Modules & Themes Audit'),
  description: new TranslatableMarkup('Analyzes active modules/themes, detects unused extensions, and provides recommendations based on project configuration.'),
  menu_title: new TranslatableMarkup('Modules & Themes'),
  output_directory: 'modules',
  weight: 3,
)]
class ModulesAnalyzer extends AuditAnalyzerBase {

  protected const SCORE_WEIGHTS = [
    'removable_modules' => 10,
    'removable_themes' => 5,
    'redundant_themes' => 10,
    'recommended_modules' => 30,
    'not_recommended' => 25,
    'ui_modules' => 10,
    'duplicate_modules' => 20,
  ];

  /**
   * Module recommendations indexed by module name.
   *
   * Keys: label, description, user_types[],
   * requires_dedicated_server, priority, category.
   */
  protected const MODULE_RECOMMENDATIONS = [
    'page_cache' => [
      'label' => 'Internal Page Cache',
      'description' => 'Caches pages for anonymous users. Essential for sites with anonymous traffic.',
      'user_types' => ['anonymous', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'required',
      'category' => 'cache',
    ],
    'dynamic_page_cache' => [
      'label' => 'Internal Dynamic Page Cache',
      'description' => 'Caches pages for all users, with placeholders for dynamic content.',
      'user_types' => ['anonymous', 'registered', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'required',
      'category' => 'cache',
    ],
    'purge' => [
      'label' => 'Purge',
      'description' => 'External cache invalidation framework. Required for Varnish integration.',
      'user_types' => ['anonymous', 'mixed'],
      'requires_dedicated_server' => TRUE,
      'priority' => 'recommended',
      'category' => 'cache',
    ],
    'varnish_purge' => [
      'label' => 'Varnish Purge',
      'description' => 'Varnish cache invalidation. Requires Varnish reverse proxy.',
      'user_types' => ['anonymous', 'mixed'],
      'requires_dedicated_server' => TRUE,
      'priority' => 'recommended',
      'category' => 'cache',
    ],
    'big_pipe' => [
      'label' => 'BigPipe',
      'description' => 'Sends pages using BigPipe technique for faster perceived performance for authenticated users.',
      'user_types' => ['registered', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'required',
      'category' => 'performance',
    ],
    'big_pipe_sessionless' => [
      'label' => 'BigPipe Sessionless',
      'description' => 'BigPipe for anonymous users. Improves perceived performance for anonymous traffic.',
      'user_types' => ['anonymous', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'performance',
    ],
    'imageapi_optimize' => [
      'label' => 'ImageAPI Optimize',
      'description' => 'Recompresses and strips metadata from image derivatives using jpegoptim, optipng, pngquant, or external services (TinyPNG, reSmush.it). Complements core\'s WebP/AVIF conversion (Drupal 11.2+) with additional lossless/lossy optimization. Recommended for sites seeking maximum file-size reduction beyond format conversion.',
      'user_types' => ['anonymous', 'registered', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'performance',
    ],
    'fast_404' => [
      'label' => 'Fast 404',
      'description' => 'Reduces memory usage for 404 errors from 60-100MB to less than 1MB per request. Essential for sites with missing assets or crawled paths.',
      'user_types' => ['anonymous', 'registered', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'performance',
    ],
    'seckit' => [
      'label' => 'Security Kit',
      'description' => 'Provides security hardening options including CSP, clickjacking protection.',
      'user_types' => ['anonymous', 'registered', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'security',
    ],
    'password_policy' => [
      'label' => 'Password Policy',
      'description' => 'Enforces password strength requirements for user accounts.',
      'user_types' => ['registered', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'security',
    ],
    'flood_control' => [
      'label' => 'Flood Control',
      'description' => 'Configurable flood control to prevent brute force attacks.',
      'user_types' => ['registered', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'security',
    ],
    'username_enumeration_prevention' => [
      'label' => 'Username Enumeration Prevention',
      'description' => 'Prevents username discovery through login/password reset forms.',
      'user_types' => ['registered', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'security',
    ],
    'responsive_image' => [
      'label' => 'Responsive Image',
      'description' => 'Provides responsive images for different screen sizes, so mobile devices download smaller files.',
      'user_types' => ['anonymous', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'required',
      'category' => 'images',
    ],
    'metatag' => [
      'label' => 'Metatag',
      'description' => 'Manages meta tags for better SEO and social sharing.',
      'user_types' => ['anonymous', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'required',
      'category' => 'seo',
    ],
    'pathauto' => [
      'label' => 'Pathauto',
      'description' => 'Automatically generates URL aliases for better SEO.',
      'user_types' => ['anonymous', 'registered', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'required',
      'category' => 'seo',
    ],
    'redirect' => [
      'label' => 'Redirect',
      'description' => 'Manages URL redirects to prevent 404 errors and preserve SEO.',
      'user_types' => ['anonymous', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'seo',
    ],
    'simple_sitemap' => [
      'label' => 'Simple XML Sitemap',
      'description' => 'Generates XML sitemaps for search engine indexing.',
      'user_types' => ['anonymous', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'seo',
    ],
    'schema_metatag' => [
      'label' => 'Schema.org Metatag',
      'description' => 'Adds structured data for rich search results.',
      'user_types' => ['anonymous', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'seo',
    ],
    'session_limit' => [
      'label' => 'Session Limit',
      'description' => 'Limits concurrent user sessions for better security.',
      'user_types' => ['registered', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'security',
    ],
    'autologout' => [
      'label' => 'Automated Logout',
      'description' => 'Automatically logs out inactive users for security.',
      'user_types' => ['registered', 'mixed'],
      'requires_dedicated_server' => FALSE,
      'priority' => 'recommended',
      'category' => 'security',
    ],
  ];

  /**
   * Modules NOT recommended for production environments.
   *
   * These modules should generate warnings when detected as active.
   */
  protected const NOT_RECOMMENDED_MODULES = [
    // Development modules - NEVER in production.
    'devel' => [
      'label' => 'Devel',
      'description' => 'Debug and development module. Must be disabled in production environments.',
      'category' => 'development',
      'severity' => 'error',
    ],
    'devel_php' => [
      'label' => 'Devel PHP',
      'description' => 'Allows arbitrary PHP execution. Extremely dangerous security risk in production.',
      'category' => 'development',
      'severity' => 'error',
    ],
    'devel_debug_log' => [
      'label' => 'Devel Debug Log',
      'description' => 'Debug logging module. Should not be active in production.',
      'category' => 'development',
      'severity' => 'warning',
    ],
    'devel_generate' => [
      'label' => 'Devel Generate',
      'description' => 'Content generation for testing. Should not be active in production.',
      'category' => 'development',
      'severity' => 'warning',
    ],
    'migrate_devel' => [
      'label' => 'Migrate Devel',
      'description' => 'Migration debugging tools. Only needed during development.',
      'category' => 'development',
      'severity' => 'warning',
    ],
    'config_devel' => [
      'label' => 'Config Devel',
      'description' => 'Configuration development tools. Should not be active in production.',
      'category' => 'development',
      'severity' => 'warning',
    ],
    'kint' => [
      'label' => 'Kint',
      'description' => 'Debug output library. Must be disabled in production environments.',
      'category' => 'development',
      'severity' => 'error',
    ],
    'stage_file_proxy' => [
      'label' => 'Stage File Proxy',
      'description' => 'Downloads files from production server. Only for development/staging environments.',
      'category' => 'development',
      'severity' => 'warning',
    ],
    'reroute_email' => [
      'label' => 'Reroute Email',
      'description' => 'Redirects all emails to test addresses. Only for development/staging environments.',
      'category' => 'development',
      'severity' => 'warning',
    ],
    'styleguide' => [
      'label' => 'Style Guide',
      'description' => 'Theme development tool. Should not be active in production.',
      'category' => 'development',
      'severity' => 'warning',
    ],
    'storybook' => [
      'label' => 'Storybook',
      'description' => 'Component development tool. Should not be active in production.',
      'category' => 'development',
      'severity' => 'warning',
    ],
    // Security risk modules.
    'backup_migrate' => [
      'label' => 'Backup and Migrate',
      'description' => 'Security risk if misconfigured. Use server-level backups instead.',
      'category' => 'security_risk',
      'severity' => 'warning',
    ],
    'masquerade' => [
      'label' => 'Masquerade',
      'description' => 'User impersonation module. Security risk if permissions are misconfigured.',
      'category' => 'security_risk',
      'severity' => 'warning',
    ],
    'php' => [
      'label' => 'PHP Filter',
      'description' => 'Allows PHP in content. Extreme security risk - never use in production.',
      'category' => 'security_risk',
      'severity' => 'error',
    ],
  ];

  /**
   * Maps recommendation categories to their corresponding audit submodules.
   *
   * When a submodule is not enabled, recommendations for its category
   * are automatically skipped. This eliminates the need for manual
   * "ignore category" checkboxes in the configuration form.
   */
  protected const CATEGORY_SUBMODULE_MAP = [
    'cache' => 'audit_cache',
    'performance' => 'audit_performance',
    'security' => 'audit_security',
    'seo' => 'audit_seo',
    'images' => 'audit_images',
  ];

  /**
   * Settings of other audits that make a module recommendation unnecessary.
   *
   * Keyed by module name; values are [config name, boolean key, the value
   * that makes the recommendation unnecessary].
   */
  protected const RECOMMENDATION_IGNORE_SETTINGS = [
    'metatag' => ['audit_seo.settings', 'ignore_metatag', TRUE],
    'schema_metatag' => ['audit_seo.settings', 'ignore_metatag', TRUE],
    'pathauto' => ['audit_seo.settings', 'ignore_pathauto', TRUE],
    'simple_sitemap' => ['audit_seo.settings', 'ignore_simple_sitemap', TRUE],
    'redirect' => ['audit_seo.settings', 'ignore_redirect', TRUE],
    'responsive_image' => ['audit_images.settings', 'require_responsive_image', FALSE],
  ];

  /**
   * Grouped requirements where one of the modules must be installed.
   */
  protected const GROUPED_REQUIREMENTS = [
    'cache_backend' => [
      'label' => 'Memcache or Redis',
      'description' => 'High-performance caching backend. One of these modules is required for optimal performance.',
      'modules' => ['memcache', 'redis'],
      'user_types' => ['anonymous', 'registered', 'mixed'],
      'requires_dedicated_server' => TRUE,
      'priority' => 'required',
      'category' => 'cache',
    ],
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
   * The theme handler service.
   *
   * @var \Drupal\Core\Extension\ThemeHandlerInterface
   */
  protected ThemeHandlerInterface $themeHandler;

  /**
   * The site path (e.g. 'sites/default').
   *
   * @var string
   */
  protected string $sitePath;

  /**
   * The Drupal root.
   */
  protected string $appRoot = '';

  /**
   * Development-only Drupal projects, read once from composer.lock.
   *
   * @var array<int, string>|null
   */
  protected ?array $devProjects = NULL;

  /**
   * Projects required by an installed package, read once from composer.lock.
   *
   * @var array<int, string>|null
   */
  protected ?array $requiredProjects = NULL;

  /**
   * The decoded composer.lock, read once; empty when missing or malformed.
   *
   * @var array<mixed>|null
   */
  protected ?array $composerLock = NULL;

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
    $instance->moduleExtensionList = $container->get('extension.list.module');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->themeExtensionList = $container->get('extension.list.theme');
    $instance->themeHandler = $container->get('theme_handler');
    $instance->configFactory = $container->get('config.factory');
    $param = $container->getParameter('site.path');
    $instance->sitePath = is_string($param) ? $param : '';
    $app_root = $container->getParameter('app.root');
    $instance->appRoot = is_string($app_root) ? $app_root : '';
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $config = $this->configFactory->get('audit_modules.settings');
    $audit_config = $this->configFactory->get('audit.settings');
    $user_type = $audit_config->get('user_type') ?? 'mixed';
    $shared_hosting = (bool) $config->get('shared_hosting');
    $ignore_ui_modules = (bool) $config->get('ignore_ui_modules');

    // Derive ignored categories from active submodules: if the
    // corresponding audit submodule is not enabled, the category
    // is automatically ignored (no manual checkbox needed).
    $ignored_categories = [];
    foreach (self::CATEGORY_SUBMODULE_MAP as $category => $submodule) {
      $ignored_categories[$category] = !$this->moduleHandler->moduleExists($submodule);
    }

    $active_modules = $this->analyzeActiveModules();
    $removable_modules = $this->analyzeRemovableModules();
    $active_themes = $this->analyzeActiveThemes();
    $removable_themes = $this->analyzeRemovableThemes();
    $redundant_themes = $this->analyzeRedundantThemes();
    $recommendations = $this->analyzeRecommendations($user_type, $shared_hosting, $ignored_categories);
    $recommendations_issues = $this->buildMissingRecommendationsFile($recommendations);
    $not_recommended = $this->analyzeNotRecommendedModules();
    $ui_modules = $this->analyzeUiModules($ignore_ui_modules);
    $duplicate_modules = $this->analyzeDuplicateModules();
    $composer_patches = $this->analyzeComposerPatches();

    $scores = $this->calculateScores(
      $removable_modules,
      $removable_themes,
      $redundant_themes,
      $recommendations,
      $not_recommended,
      $ui_modules,
      $ignore_ui_modules,
      $duplicate_modules
    );

    return [
      '_files' => [
        'active' => $active_modules,
        'removable' => $removable_modules,
        'active_themes' => $active_themes,
        'removable_themes' => $removable_themes,
        'redundant_themes' => $redundant_themes,
        'recommendations' => $recommendations,
        'recommendations_issues' => $recommendations_issues,
        'not_recommended' => $not_recommended,
        'ui_modules' => $ui_modules,
        'duplicate_modules' => $duplicate_modules,
        'composer_patches' => $composer_patches,
      ],
      'score' => $scores,
      'module_counts' => $this->getModuleCounts($active_modules),
      'theme_counts' => $this->getThemeCounts($active_themes),
      'config' => [
        'user_type' => $user_type,
        'shared_hosting' => $shared_hosting,
        'ignore_ui_modules' => $ignore_ui_modules,
        'ignored_categories' => $ignored_categories,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      // Sections that affect score - use faceted lists.
      'not_recommended' => [
        'label' => $this->t('Production Readiness Issues'),
        'description' => $this->t('Development and risky modules that should not be active in production.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'not_recommended',
        'score_factor_key' => 'not_recommended',
        'weight' => self::SCORE_WEIGHTS['not_recommended'],
      ],
      'duplicate_modules' => [
        'label' => $this->t('Duplicate Module Issues'),
        'description' => $this->t('Modules installed in multiple locations causing potential conflicts.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'duplicate_modules',
        'score_factor_key' => 'duplicate_modules',
        'weight' => self::SCORE_WEIGHTS['duplicate_modules'],
      ],
      'ui_modules' => [
        'label' => $this->t('UI Module Issues'),
        'description' => $this->t('Administration UI modules that can impact performance in production.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'ui_modules',
        'score_factor_key' => 'ui_modules',
        'weight' => self::SCORE_WEIGHTS['ui_modules'],
      ],
      'recommendations_issues' => [
        'label' => $this->t('Missing Required Modules'),
        'description' => $this->t('Required modules that are not installed.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'recommendations_issues',
        'score_factor_key' => 'recommended_modules',
        'weight' => self::SCORE_WEIGHTS['recommended_modules'],
      ],
      'removable_modules' => [
        'label' => $this->t('Removable Module Issues'),
        'description' => $this->t('Modules that exist in code but are not enabled.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'removable',
        'score_factor_key' => 'removable_modules',
        'weight' => self::SCORE_WEIGHTS['removable_modules'],
      ],
      'removable_themes' => [
        'label' => $this->t('Removable Theme Issues'),
        'description' => $this->t('Themes that exist in code but are not enabled.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'removable_themes',
        'score_factor_key' => 'removable_themes',
        'weight' => self::SCORE_WEIGHTS['removable_themes'],
      ],
      'redundant_themes' => [
        'label' => $this->t('Redundant Active Themes'),
        'description' => $this->t('Themes that are active but not used as default, admin, or base theme. These consume memory and add maintenance overhead.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'redundant_themes',
        'score_factor_key' => 'redundant_themes',
        'weight' => self::SCORE_WEIGHTS['redundant_themes'],
      ],
      // Informational sections - use tables (no score impact).
      'recommendations_analysis' => [
        'label' => $this->t('Recommended Modules Analysis'),
        'description' => $this->t('Overview of recommended modules and their installation status.'),
        'file_types' => ['config'],
        'affects_score' => FALSE,
        'file_key' => 'recommendations',
      ],
      'active_modules' => [
        'label' => $this->t('Active Modules Analysis'),
        'description' => $this->t('Overview of currently active modules.'),
        'file_types' => ['config'],
        'affects_score' => FALSE,
        'file_key' => 'active',
      ],
      'active_themes' => [
        'label' => $this->t('Active Themes Analysis'),
        'description' => $this->t('Overview of currently active themes.'),
        'file_types' => ['config'],
        'affects_score' => FALSE,
        'file_key' => 'active_themes',
      ],
      'composer_patches' => [
        'label' => $this->t('Composer Patches'),
        'description' => $this->t('Patches applied via composer.json to modules and packages.'),
        'file_types' => ['config'],
        'affects_score' => FALSE,
        'file_key' => 'composer_patches',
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
      // Faceted lists for scoring sections.
      'not_recommended' => $this->buildNotRecommendedIssues($files),
      'duplicate_modules' => $this->buildDuplicateModulesIssues($files),
      'ui_modules' => $this->buildUiModulesIssues($files, $config),
      'recommendations_issues' => $this->buildRecommendationsIssues($files),
      'removable_modules' => $this->buildRemovableModulesIssues($files),
      'removable_themes' => $this->buildRemovableThemesIssues($files),
      'redundant_themes' => $this->buildRedundantThemesIssues($files),
      // Tables for informational sections.
      'recommendations_analysis' => $this->buildRecommendationsAnalysis($files),
      'active_modules' => $this->buildActiveModulesContent($files, $data),
      'active_themes' => $this->buildActiveThemesContent($files, $data),
      'composer_patches' => $this->buildComposerPatchesContent($files),
      default => [],
    };
  }

  /**
   * Builds faceted list for not recommended modules issues.
   *
   * @param array<string, mixed> $files
   *   The files array containing analysis results.
   *
   * @return array<string, mixed>
   *   The render array for the issues list.
   */
  protected function buildNotRecommendedIssues(array $files): array {
    $results = $files['not_recommended']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No development or risky modules are active. The site is ready for production.'),
          'success'
        ),
      ];
    }

    $issues = $this->buildNotRecommendedIssueItems($results);

    $custom_filters = [
      'category' => [
        'label' => (string) $this->t('Category'),
        'attribute' => 'data-category',
      ],
    ];

    return [
      'list' => $this->ui->issueList(
        $issues,
        (string) $this->t('No issues match the selected filters.'),
        $custom_filters
      ),
    ];
  }

  /**
   * Builds issue items for not recommended modules.
   *
   * @param array<int, array<string, mixed>> $results
   *   The analysis results.
   *
   * @return array<int, array<string, mixed>>
   *   The issue items.
   */
  private function buildNotRecommendedIssueItems(array $results): array {
    $issues = [];
    foreach ($results as $item) {
      $issues[] = $this->buildNotRecommendedIssueItem($item);
    }
    return $issues;
  }

  /**
   * Builds a single issue item for a not recommended module.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return array<string, mixed>
   *   The issue item.
   */
  private function buildNotRecommendedIssueItem(array $item): array {
    $resolved = $this->resolveNotRecommendedDefaults($item);

    return $this->ui->issue([
      'severity' => $resolved['severity'],
      'code' => $resolved['code'],
      'label' => $resolved['label'],
      'file' => $resolved['module'],
      'description' => $resolved['description'],
      'tags' => [$resolved['category']],
      'custom_data' => [
        'category' => $resolved['category'],
        'module' => $resolved['module'],
      ],
    ]);
  }

  /**
   * Resolves default values for a not-recommended module issue item.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return array<string, string>
   *   Resolved values with keys: severity, code, label, module, description,
   *   category.
   */
  private function resolveNotRecommendedDefaults(array $item): array {
    $details = $item['details'] ?? [];
    $module = $details['module'] ?? '';

    return [
      'severity' => $item['severity'] ?? 'warning',
      'code' => $item['code'] ?? 'NOT_RECOMMENDED_MODULE',
      'label' => $details['label'] ?? $module,
      'module' => $module,
      'description' => $details['description'] ?? Html::escape($item['message'] ?? ''),
      'category' => $details['category'] ?? 'development',
    ];
  }

  /**
   * Builds faceted list for duplicate modules issues.
   *
   * @param array<string, mixed> $files
   *   The files array containing analysis results.
   *
   * @return array<string, mixed>
   *   The render array for the issues list.
   */
  protected function buildDuplicateModulesIssues(array $files): array {
    $results = $files['duplicate_modules']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No duplicate modules detected. All modules are installed in single locations.'),
          'success'
        ),
      ];
    }

    $issues = $this->buildDuplicateModuleIssueItems($results);

    return [
      'list' => $this->ui->issueList(
        $issues,
        (string) $this->t('No issues match the selected filters.')
      ),
    ];
  }

  /**
   * Builds issue items for duplicate modules.
   *
   * @param array<int, array<string, mixed>> $results
   *   The analysis results.
   *
   * @return array<int, array<string, mixed>>
   *   The issue items.
   */
  private function buildDuplicateModuleIssueItems(array $results): array {
    $issues = [];
    foreach ($results as $item) {
      $issues[] = $this->buildDuplicateModuleIssueItem($item);
    }
    return $issues;
  }

  /**
   * Builds a single issue item for a duplicate module.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return array<string, mixed>
   *   The issue item.
   */
  private function buildDuplicateModuleIssueItem(array $item): array {
    $details = $item['details'] ?? [];
    $locations = $details['locations'] ?? [];
    $paths = array_column($locations, 'path');

    $description = $this->buildDuplicateModuleDescription($locations, count($paths));

    return $this->ui->issue([
      'severity' => 'error',
      'code' => $item['code'] ?? 'DUPLICATE_MODULE',
      'label' => $details['module'] ?? '',
      'file' => $details['module'] ?? '',
      // The description is HTML built from escaped values.
      'description' => ['#markup' => $description],
      'tags' => ['integrity'],
      'custom_data' => [
        'module' => $details['module'] ?? '',
        'count' => (string) count($paths),
      ],
    ]);
  }

  /**
   * Builds the HTML description for duplicate module locations.
   *
   * @param array<int, array<string, mixed>> $locations
   *   The location data.
   * @param int $count
   *   The number of locations.
   *
   * @return string
   *   The HTML description.
   */
  private function buildDuplicateModuleDescription(array $locations, int $count): string {
    $description = (string) $this->t('Found in @count locations:', ['@count' => $count]);
    $description .= '<ul>';

    foreach ($locations as $loc) {
      $description .= $this->buildDuplicateModuleLocationLine($loc);
    }

    $description .= '</ul>';
    return $description;
  }

  /**
   * Builds a single location line for duplicate module description.
   *
   * @param array<string, mixed> $loc
   *   The location data.
   *
   * @return string
   *   The HTML list item.
   */
  private function buildDuplicateModuleLocationLine(array $loc): string {
    $line = '<li><code>' . htmlspecialchars($loc['path'] ?? '', ENT_QUOTES, 'UTF-8') . '</code>';

    if (!empty($loc['version'])) {
      $line .= ' (v' . htmlspecialchars($loc['version'], ENT_QUOTES, 'UTF-8') . ')';
    }

    $line .= '</li>';
    return $line;
  }

  /**
   * Builds faceted list for UI modules issues.
   *
   * @param array<string, mixed> $files
   *   The files array containing analysis results.
   * @param array<string, mixed> $config
   *   The configuration array.
   *
   * @return array<string, mixed>
   *   The render array for the issues list.
   */
  protected function buildUiModulesIssues(array $files, array $config): array {
    $results = $files['ui_modules']['results'] ?? [];
    $is_ignored = !empty($config['ignore_ui_modules']);

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('No administration UI modules are active. Great for production performance!'),
        'success'
        ),
      ];
    }

    $issues = $this->buildUiModulesIssueItems($results, $is_ignored);

    $custom_filters = [
      'package' => [
        'label' => (string) $this->t('Package'),
        'attribute' => 'data-package',
      ],
    ];

    $content = [];

    if ($is_ignored) {
      $content['message'] = $this->ui->message(
        (string) $this->t('UI module warnings are ignored per configuration.'),
        'info'
      );
    }

    $content['list'] = $this->ui->issueList(
      $issues,
      (string) $this->t('No issues match the selected filters.'),
      $custom_filters
    );

    return $content;
  }

  /**
   * Builds individual issue items for UI modules.
   *
   * @param array<int, array<string, mixed>> $results
   *   The UI module analysis results.
   * @param bool $is_ignored
   *   Whether UI module warnings are ignored.
   *
   * @return array<int, array<string, mixed>>
   *   The issue items for the faceted list.
   */
  private function buildUiModulesIssueItems(array $results, bool $is_ignored): array {
    $issues = [];
    foreach ($results as $item) {
      $issues[] = $this->buildUiModuleIssueItem($item, $is_ignored);
    }
    return $issues;
  }

  /**
   * Builds a single issue item for a UI module.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param bool $is_ignored
   *   Whether UI module warnings are ignored.
   *
   * @return array<string, mixed>
   *   The issue item.
   */
  private function buildUiModuleIssueItem(array $item, bool $is_ignored): array {
    $resolved = $this->resolveUiModuleDefaults($item, $is_ignored);

    return $this->ui->issue([
      'severity' => $resolved['severity'],
      'code' => $resolved['code'],
      'label' => $resolved['label'],
      'file' => $resolved['module'],
      'description' => $resolved['description'],
      'tags' => ['performance'],
      'custom_data' => [
        'module' => $resolved['module'],
        'package' => $resolved['package'],
      ],
    ]);
  }

  /**
   * Resolves default values for a UI module issue item.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param bool $is_ignored
   *   Whether UI module warnings are ignored.
   *
   * @return array<string, string>
   *   Resolved values with keys: severity, code, label, module, description,
   *   package.
   */
  private function resolveUiModuleDefaults(array $item, bool $is_ignored): array {
    $details = $item['details'] ?? [];
    $module = $details['module'] ?? '';
    $severity = $this->resolveUiModuleSeverity($item, $is_ignored);

    return [
      'severity' => $severity,
      'code' => $item['code'] ?? 'UI_MODULE_ACTIVE',
      'label' => $details['label'] ?? $module,
      'module' => $module,
      'description' => $details['description'] ?? Html::escape($item['message'] ?? ''),
      'package' => $details['package'] ?? 'Other',
    ];
  }

  /**
   * Resolves severity for a UI module based on ignore setting.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param bool $is_ignored
   *   Whether UI module warnings are ignored.
   *
   * @return string
   *   The severity string.
   */
  private function resolveUiModuleSeverity(array $item, bool $is_ignored): string {
    if ($is_ignored) {
      return 'notice';
    }
    return $item['severity'] ?? 'warning';
  }

  /**
   * Builds faceted list for missing required modules issues.
   *
   * @param array<string, mixed> $files
   *   The files array containing analysis results.
   *
   * @return array<string, mixed>
   *   The render array for the issues list.
   */
  protected function buildRecommendationsIssues(array $files): array {
    // Use the pre-filtered recommendations_issues file.
    $results = $files['recommendations_issues']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('All required modules are installed and active.'),
        'success'
        ),
      ];
    }

    $issues = array_map(
      fn(array $item) => $this->buildRecommendationIssueItem($item),
      $results
    );

    $custom_filters = [
      'category' => [
        'label' => (string) $this->t('Category'),
        'attribute' => 'data-category',
      ],
      'priority' => [
        'label' => (string) $this->t('Priority'),
        'attribute' => 'data-priority',
      ],
    ];

    return [
      'list' => $this->ui->issueList(
        $issues,
        (string) $this->t('No issues match the selected filters.'),
        $custom_filters
      ),
    ];
  }

  /**
   * Build a single recommendation issue item.
   *
   * @param array<string, mixed> $item
   *   The result item from the analysis.
   *
   * @return array<string, mixed>
   *   The formatted issue item for the UI.
   */
  private function buildRecommendationIssueItem(array $item): array {
    $resolved = $this->resolveRecommendationDefaults($item);

    return $this->ui->issue([
      'severity' => $resolved['severity'],
      'code' => $resolved['code'],
      'label' => $resolved['label'],
      'file' => $resolved['module'],
      'description' => $resolved['description'],
      'tags' => [$resolved['category'], $resolved['priority']],
      'custom_data' => [
        'category' => $resolved['category'],
        'priority' => $resolved['priority'],
        'module' => $resolved['module'],
      ],
    ]);
  }

  /**
   * Resolves default values for a recommendation issue item.
   *
   * @param array<string, mixed> $item
   *   The result item from the analysis.
   *
   * @return array<string, string>
   *   Resolved values with keys: severity, code, label, module, description,
   *   category, priority.
   */
  private function resolveRecommendationDefaults(array $item): array {
    $details = $item['details'] ?? [];

    return $this->buildRecommendationValues($item, $details);
  }

  /**
   * Builds the resolved values array for a recommendation item.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param array<string, mixed> $details
   *   The item details.
   *
   * @return array<string, string>
   *   Resolved values.
   */
  private function buildRecommendationValues(array $item, array $details): array {
    $module = $details['module'] ?? '';

    return [
      'severity' => $item['severity'] ?? 'warning',
      'code' => $item['code'] ?? 'RECOMMENDATION_MISSING',
      'label' => $details['label'] ?? $module,
      'module' => $module,
      'description' => $details['description'] ?? Html::escape($item['message'] ?? ''),
      'category' => $details['category'] ?? 'other',
      'priority' => $details['priority'] ?? 'recommended',
    ];
  }

  /**
   * Builds table for recommendations analysis (informational).
   *
   * @param array<string, mixed> $files
   *   The analysis files structure.
   *
   * @return array<string, mixed>
   *   Render array for the recommendations table.
   */
  protected function buildRecommendationsAnalysis(array $files): array {
    $results = $files['recommendations']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('No module recommendations configured for this site.'),
        'info'
        ),
      ];
    }

    $by_category = $this->groupResultsByCategory($results);

    $categories = [
      'cache' => (string) $this->t('Cache'),
      'performance' => (string) $this->t('Performance'),
      'security' => (string) $this->t('Security'),
      'seo' => (string) $this->t('SEO'),
    ];

    $content = [];
    foreach ($categories as $category => $label) {
      if (empty($by_category[$category])) {
        continue;
      }
      $content[$category] = $this->buildRecommendationCategorySection(
        $label,
        $by_category[$category]
      );
    }

    return $content;
  }

  /**
   * Groups recommendation results by category.
   *
   * @param array<int, array<string, mixed>> $results
   *   The recommendation results.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Results grouped by category key.
   */
  private function groupResultsByCategory(array $results): array {
    $by_category = [];
    foreach ($results as $item) {
      $category = $item['details']['category'] ?? 'other';
      $by_category[$category][] = $item;
    }
    return $by_category;
  }

  /**
   * Builds a collapsible section for a recommendation category.
   *
   * @param string $label
   *   The category label.
   * @param array<int, array<string, mixed>> $items
   *   The recommendation items for this category.
   *
   * @return array<string, mixed>
   *   The render array for the section.
   */
  private function buildRecommendationCategorySection(string $label, array $items): array {
    $headers = [
      $this->ui->header((string) $this->t('Status'), 'center'),
      (string) $this->t('Module'),
      (string) $this->t('Description'),
      (string) $this->t('Priority'),
    ];

    $rows = [];
    foreach ($items as $item) {
      $rows[] = $this->buildRecommendationRow($item);
    }

    return $this->ui->section(
      $label,
      $this->ui->table($headers, $rows),
      ['open' => FALSE, 'count' => count($items)]
    );
  }

  /**
   * Builds a single table row for a recommendation item.
   *
   * @param array<string, mixed> $item
   *   The recommendation result item.
   *
   * @return array<string, mixed>
   *   The render array for the table row.
   */
  private function buildRecommendationRow(array $item): array {
    $details = $item['details'] ?? [];
    $installed = $details['installed'] ?? FALSE;
    $priority = $details['priority'] ?? 'recommended';

    $status_badge = $installed
      ? $this->ui->badge((string) $this->t('Installed'), 'success')
      : $this->ui->badge((string) $this->t('Not installed'), 'warning');

    $priority_badge = match ($priority) {
      'required' => $this->ui->badge((string) $this->t('Required'), 'error'),
      'recommended' => $this->ui->badge((string) $this->t('Recommended'), 'warning'),
      default => $this->ui->badge((string) $this->t('Optional'), 'info'),
    };

    return $this->ui->row([
      $status_badge,
      $this->ui->itemName($details['label'] ?? '', $details['module'] ?? ''),
      $details['description'] ?? '',
      $priority_badge,
    ], $installed ? NULL : 'warning');
  }

  /**
   * Builds faceted list for removable modules issues.
   *
   * @param array<string, mixed> $files
   *   The analysis files structure.
   *
   * @return array<string, mixed>
   *   Render array for the issues list.
   */
  protected function buildRemovableModulesIssues(array $files): array {
    $results = $files['removable']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('No removable modules detected. All modules in the codebase are either active or are core modules.'),
        'success'
        ),
      ];
    }

    $issues = array_map(
      fn(array $item) => $this->buildRemovableModuleIssueItem($item),
      $results
    );

    $custom_filters = [
      'type' => [
        'label' => (string) $this->t('Type'),
        'attribute' => 'data-type',
      ],
      'package' => [
        'label' => (string) $this->t('Package'),
        'attribute' => 'data-package',
      ],
    ];

    return [
      'list' => $this->ui->issueList(
        $issues,
        (string) $this->t('No issues match the selected filters.'),
        $custom_filters
      ),
    ];
  }

  /**
   * Builds a single issue item for a removable module.
   *
   * @param array<string, mixed> $item
   *   The result item from the analysis.
   *
   * @return array<string, mixed>
   *   The formatted issue item for the UI.
   */
  private function buildRemovableModuleIssueItem(array $item): array {
    $details = $item['details'] ?? [];
    $name = $details['name'] ?? '';
    $type = $details['type'] ?? 'contrib';

    return $this->ui->issue([
      'severity' => 'warning',
      'code' => $item['code'] ?? 'MODULE_REMOVABLE',
      'label' => $details['label'] ?? $name,
      'file' => $details['path'] ?? '',
      'description' => (string) $this->t('This module exists in the codebase but is not enabled. Consider removing it to reduce codebase size.'),
      'tags' => ['cleanup'],
      'custom_data' => [
        'module' => $name,
        'type' => $type,
        'package' => $details['package'] ?? 'Other',
      ],
    ]);
  }

  /**
   * Builds faceted list for removable themes issues.
   *
   * @param array<string, mixed> $files
   *   The analysis files structure.
   *
   * @return array<string, mixed>
   *   Render array for the issues list.
   */
  protected function buildRemovableThemesIssues(array $files): array {
    return $this->buildThemeIssuesList(
      $files['removable_themes']['results'] ?? [],
      $this->t('No removable themes detected. All themes in the codebase are either active or are core themes.'),
      fn(array $item) => $this->buildRemovableThemeIssueItem($item),
    );
  }

  /**
   * Builds a faceted issue list for a theme check, filterable by type.
   *
   * @param array<int, array<string, mixed>> $results
   *   The result items of the check.
   * @param \Stringable $emptyMessage
   *   The success message shown when there are no results.
   * @param callable $buildItem
   *   Builds the issue item for one result item.
   *
   * @return array<string, mixed>
   *   Render array for the issues list.
   */
  private function buildThemeIssuesList(array $results, \Stringable $emptyMessage, callable $buildItem): array {
    if (empty($results)) {
      return [
        'message' => $this->ui->message((string) $emptyMessage, 'success'),
      ];
    }

    $custom_filters = [
      'type' => [
        'label' => (string) $this->t('Type'),
        'attribute' => 'data-type',
      ],
    ];

    return [
      'list' => $this->ui->issueList(
        array_map($buildItem, $results),
        (string) $this->t('No issues match the selected filters.'),
        $custom_filters
      ),
    ];
  }

  /**
   * Builds a single issue item for a removable theme.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return array<string, mixed>
   *   The issue item.
   */
  private function buildRemovableThemeIssueItem(array $item): array {
    $details = $item['details'] ?? [];
    $name = $details['name'] ?? '';

    return $this->ui->issue([
      'severity' => 'notice',
      'code' => $item['code'] ?? 'THEME_REMOVABLE',
      'label' => $details['label'] ?? $name,
      'file' => $details['path'] ?? '',
      'description' => (string) $this->t('This theme exists in the codebase but is not enabled. Consider removing it to reduce codebase size.'),
      'tags' => ['cleanup'],
      'custom_data' => [
        'theme' => $name,
        'type' => $details['type'] ?? 'contrib',
      ],
    ]);
  }

  /**
   * Builds content for the active modules check.
   *
   * @param array<string, mixed> $files
   *   The analysis files structure.
   * @param array<string, mixed> $data
   *   The full analysis data.
   *
   * @return array<string, mixed>
   *   Render array for the active modules table.
   */
  protected function buildActiveModulesContent(array $files, array $data): array {
    $results = $files['active']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No active modules found.'),
          'info'
        ),
      ];
    }

    $by_type = $this->groupModuleResultsByType($results);
    return $this->buildActiveModulesSections($by_type);
  }

  /**
   * Groups module results by extension type.
   *
   * @param array<int, array<string, mixed>> $results
   *   The module results.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Results grouped by type.
   */
  private function groupModuleResultsByType(array $results): array {
    $by_type = [];
    foreach ($results as $item) {
      $type = $item['details']['type'] ?? 'contrib';
      $by_type[$type][] = $item;
    }
    return $by_type;
  }

  /**
   * Builds content sections for active modules grouped by type.
   *
   * @param array<string, array<int, array<string, mixed>>> $by_type
   *   Results grouped by type.
   *
   * @return array<string, mixed>
   *   The content sections.
   */
  private function buildActiveModulesSections(array $by_type): array {
    $types = [
      'custom' => (string) $this->t('Custom Modules'),
      'contrib' => (string) $this->t('Contributed Modules'),
      'core' => (string) $this->t('Core Modules'),
    ];

    $content = [];
    foreach ($types as $type => $label) {
      if (!empty($by_type[$type])) {
        $content[$type] = $this->buildActiveModuleTypeSection($label, $by_type[$type]);
      }
    }

    return $content;
  }

  /**
   * Builds a section for a specific module type.
   *
   * @param string $label
   *   The section label.
   * @param array<int, array<string, mixed>> $items
   *   The module items.
   *
   * @return array<string, mixed>
   *   The section render array.
   */
  private function buildActiveModuleTypeSection(string $label, array $items): array {
    $headers = [
      (string) $this->t('Module'),
      (string) $this->t('Version'),
      (string) $this->t('Package'),
    ];

    $rows = $this->buildActiveModuleRows($items);

    return $this->ui->section(
      $label . ' (' . count($items) . ')',
      $this->ui->table($headers, $rows),
      ['open' => FALSE, 'count' => count($items)]
    );
  }

  /**
   * Builds table rows for active module items.
   *
   * @param array<int, array<string, mixed>> $items
   *   The module items.
   *
   * @return array<int, array<int, mixed>>
   *   The table rows.
   */
  private function buildActiveModuleRows(array $items): array {
    $rows = [];
    foreach ($items as $item) {
      $rows[] = $this->buildActiveModuleRow($item);
    }
    return $rows;
  }

  /**
   * Builds a single table row for an active module.
   *
   * @param array<string, mixed> $item
   *   The module item.
   *
   * @return array<int, mixed>
   *   The table row.
   */
  private function buildActiveModuleRow(array $item): array {
    $details = $item['details'] ?? [];
    return [
      $this->ui->itemName($details['label'] ?? '', $details['name'] ?? ''),
      $details['version'] ?? '-',
      $details['package'] ?? 'Other',
    ];
  }

  /**
   * Builds content for the active themes check.
   *
   * @param array<string, mixed> $files
   *   The analysis files structure.
   * @param array<string, mixed> $data
   *   The full analysis data.
   *
   * @return array<string, mixed>
   *   Render array for the active themes table.
   */
  protected function buildActiveThemesContent(array $files, array $data): array {
    $results = $files['active_themes']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No active themes found.'),
          'info'
        ),
      ];
    }

    $headers = [
      (string) $this->t('Theme'),
      (string) $this->t('Version'),
      (string) $this->t('Type'),
      (string) $this->t('Status'),
    ];

    $rows = $this->buildActiveThemeRows($results);

    return ['table' => $this->ui->table($headers, $rows)];
  }

  /**
   * Builds table rows for active themes.
   *
   * @param array<int, array<string, mixed>> $results
   *   The theme results.
   *
   * @return array<int, array<int, mixed>>
   *   The table rows.
   */
  private function buildActiveThemeRows(array $results): array {
    $rows = [];
    foreach ($results as $item) {
      $rows[] = $this->buildActiveThemeRow($item);
    }
    return $rows;
  }

  /**
   * Builds a single table row for an active theme.
   *
   * @param array<string, mixed> $item
   *   The theme item.
   *
   * @return array<int, mixed>
   *   The table row.
   */
  private function buildActiveThemeRow(array $item): array {
    $details = $item['details'] ?? [];
    $status_badges = $this->buildThemeStatusBadges($details);

    return [
      $this->ui->itemName($details['label'] ?? '', $details['name'] ?? ''),
      $details['version'] ?? '-',
      $details['type'] ?? 'contrib',
      $this->formatThemeStatus($status_badges),
    ];
  }

  /**
   * Builds status badges for a theme based on its configuration.
   *
   * @param array<string, mixed> $details
   *   The theme details.
   *
   * @return array<int, mixed>
   *   The status badges.
   */
  private function buildThemeStatusBadges(array $details): array {
    $status = [];
    $is_default = $details['is_default'] ?? FALSE;
    $is_admin = $details['is_admin'] ?? FALSE;

    if ($is_default) {
      $status[] = $this->ui->badge((string) $this->t('Default'), 'success');
    }
    if ($is_admin) {
      $status[] = $this->ui->badge((string) $this->t('Admin'), 'info');
    }

    return $status;
  }

  /**
   * Formats theme status badges as a display string.
   *
   * @param array<int, mixed> $badges
   *   The status badges.
   *
   * @return string
   *   The formatted status or '-' if empty.
   */
  private function formatThemeStatus(array $badges): string {
    return empty($badges) ? '-' : implode(' ', $badges);
  }

  /**
   * Builds faceted list for redundant active themes issues.
   *
   * @param array<string, mixed> $files
   *   The analysis files structure.
   *
   * @return array<string, mixed>
   *   Render array for the issues list.
   */
  protected function buildRedundantThemesIssues(array $files): array {
    return $this->buildThemeIssuesList(
      $files['redundant_themes']['results'] ?? [],
      $this->t('No redundant themes detected. All active themes are being used.'),
      fn(array $item) => $this->buildRedundantThemeIssueItem($item),
    );
  }

  /**
   * Builds a single issue item for a redundant theme.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return array<string, mixed>
   *   The issue item.
   */
  private function buildRedundantThemeIssueItem(array $item): array {
    $details = $item['details'] ?? [];
    $name = $details['name'] ?? '';

    return $this->ui->issue([
      'severity' => 'warning',
      'code' => $item['code'] ?? 'THEME_REDUNDANT',
      'label' => $details['label'] ?? $name,
      'file' => $details['path'] ?? '',
      'description' => (string) $this->t('This theme is active but not used as default, admin, or base theme. It consumes memory and adds maintenance overhead. Consider disabling it unless there is custom logic that switches themes dynamically.'),
      'tags' => ['maintenance', 'performance'],
      'custom_data' => [
        'theme' => $name,
        'type' => $details['type'] ?? 'contrib',
      ],
    ]);
  }

  /**
   * Filters results to include only actionable items for the summary.
   *
   * @param array<int, array<string, mixed>> $results
   *   The result items to filter.
   *
   * @return array<int, array<string, mixed>>
   *   Filtered result items.
   */
  protected function filterActionableResults(array $results): array {
    return array_values(array_filter(
      $results,
      fn(array $result) => $this->isActionableResult($result)
    ));
  }

  /**
   * Determines if a result item is actionable.
   *
   * @param array<string, mixed> $result
   *   The result item.
   *
   * @return bool
   *   TRUE if the result is actionable.
   */
  private function isActionableResult(array $result): bool {
    $severity = $result['severity'] ?? 'notice';

    if ($severity === 'error' || $severity === 'warning') {
      return TRUE;
    }

    return $this->isActionableNotice($result);
  }

  /**
   * Checks if a notice-level result is actionable.
   *
   * @param array<string, mixed> $result
   *   The result item.
   *
   * @return bool
   *   TRUE if the notice is actionable (missing recommendation).
   */
  private function isActionableNotice(array $result): bool {
    $actionable_codes = ['RECOMMENDATION_MISSING', 'GROUPED_REQUIREMENT_MISSING'];
    $code = $result['code'] ?? '';
    $is_installed = $result['details']['installed'] ?? TRUE;

    return in_array($code, $actionable_codes, TRUE) && !$is_installed;
  }

  /**
   * Analyzes active modules.
   *
   * @return array<string, mixed>
   *   Analysis results with active module items.
   */
  protected function analyzeActiveModules(): array {
    $results = [];

    foreach ($this->moduleHandler->getModuleList() as $name => $extension) {
      $info = $this->moduleExtensionList->getExtensionInfo($name);
      $path = $this->moduleExtensionList->getPath($name);

      $results[] = $this->createResultItem(
        'info',
        'MODULE_ACTIVE',
        $this->t('Module @name is active', ['@name' => $name]),
        [
          'name' => $name,
          'label' => $info['name'] ?? $name,
          'version' => $info['version'] ?? 'unknown',
          'package' => $info['package'] ?? 'Other',
          'type' => $this->getExtensionType($path, $info),
          'path' => $path,
        ]
      );
    }

    return $this->createResult($results, 0, 0, count($results));
  }

  /**
   * Analyzes modules that exist in code but are not enabled.
   *
   * @return array<string, mixed>
   *   Analysis results with removable module items.
   */
  protected function analyzeRemovableModules(): array {
    $results = [];
    $warnings = 0;

    $all_modules = $this->moduleExtensionList->getList();
    $enabled_modules = $this->moduleHandler->getModuleList();
    $enabled_names = array_keys($enabled_modules);

    $all_module_paths = $this->buildModulePathMap($all_modules);
    $candidates = $this->collectRemovableCandidates($all_modules, $enabled_modules, $enabled_names);
    $parent_modules = $this->filterSubmodules($candidates, $all_module_paths);

    foreach ($parent_modules as $name => $data) {
      $results[] = $this->buildRemovableModuleResult($name, $data);
      $warnings++;
    }

    return $this->createResult($results, 0, $warnings, 0);
  }

  /**
   * Builds a map of all module paths.
   *
   * @param array<string, mixed> $all_modules
   *   All available modules.
   *
   * @return array<string, string>
   *   Map of module names to paths.
   */
  private function buildModulePathMap(array $all_modules): array {
    $paths = [];
    foreach ($all_modules as $name => $extension) {
      $paths[$name] = $extension->getPath();
    }
    return $paths;
  }

  /**
   * Collects candidate modules that could be removable.
   *
   * @param array<string, mixed> $all_modules
   *   All available modules.
   * @param array<string, mixed> $enabled_modules
   *   Currently enabled modules.
   * @param array<int, string> $enabled_names
   *   Names of enabled modules.
   *
   * @return array<string, array<string, mixed>>
   *   Candidate modules keyed by name.
   */
  private function collectRemovableCandidates(
    array $all_modules,
    array $enabled_modules,
    array $enabled_names,
  ): array {
    $candidates = [];

    foreach ($all_modules as $name => $extension) {
      if ($this->shouldSkipRemovableModule($name, $extension, $enabled_modules, $enabled_names, $all_modules)) {
        continue;
      }

      $candidates[$name] = [
        'info' => $extension->info,
        'path' => $extension->getPath(),
        'type' => $this->getExtensionType($extension->getPath(), $extension->info),
      ];
    }

    return $candidates;
  }

  /**
   * Determines if a module should be skipped from removable analysis.
   *
   * @param string $name
   *   The module name.
   * @param mixed $extension
   *   The module extension object.
   * @param array<string, mixed> $enabled_modules
   *   Enabled modules.
   * @param array<int, string> $enabled_names
   *   Enabled module names.
   * @param array<string, mixed> $all_modules
   *   All available modules.
   *
   * @return bool
   *   TRUE if the module should be skipped.
   */
  private function shouldSkipRemovableModule(
    string $name,
    mixed $extension,
    array $enabled_modules,
    array $enabled_names,
    array $all_modules,
  ): bool {
    if (isset($enabled_modules[$name])) {
      return TRUE;
    }

    $info = $extension->info;

    if (!empty($info['hidden']) || str_contains($name, '_test')) {
      return TRUE;
    }

    $type = $this->getExtensionType($extension->getPath(), $info);
    if ($type === 'core') {
      return TRUE;
    }

    if ($this->isSubmoduleOfActiveModule($info['dependencies'] ?? [], $enabled_names, $all_modules)) {
      return TRUE;
    }

    // Development dependencies are present on purpose and are not deployed
    // with composer install --no-dev. A project required by another installed
    // package cannot be removed while that package stays installed.
    if (preg_match('#(?:^|/)modules/contrib/([^/]+)#', (string) $extension->getPath(), $matches)
      && (in_array($matches[1], $this->getDevProjects(), TRUE)
        || in_array($matches[1], $this->getRequiredProjects(), TRUE))) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Returns the Drupal projects required only as development dependencies.
   *
   * @return array<int, string>
   *   Project names (drupal/eca gives eca) from composer.lock packages-dev.
   */
  protected function getDevProjects(): array {
    if ($this->devProjects !== NULL) {
      return $this->devProjects;
    }
    $this->devProjects = [];
    foreach ($this->getComposerLockPackages('packages-dev') as $package) {
      $name = (string) ($package['name'] ?? '');
      if (str_starts_with($name, 'drupal/')) {
        $this->devProjects[] = substr($name, strlen('drupal/'));
      }
    }
    return $this->devProjects;
  }

  /**
   * Returns the Drupal projects required by another installed package.
   *
   * The root composer.json is not a package of composer.lock, so a project
   * required only by the site itself is not returned.
   *
   * @return array<int, string>
   *   Project names (drupal/ctools gives ctools) found in the "require" of any
   *   package of composer.lock.
   */
  protected function getRequiredProjects(): array {
    if ($this->requiredProjects !== NULL) {
      return $this->requiredProjects;
    }
    $this->requiredProjects = [];
    $packages = array_merge(
      $this->getComposerLockPackages('packages'),
      $this->getComposerLockPackages('packages-dev'),
    );
    foreach ($packages as $package) {
      $requires = is_array($package['require'] ?? NULL) ? $package['require'] : [];
      foreach (array_keys($requires) as $name) {
        $name = (string) $name;
        if (str_starts_with($name, 'drupal/')) {
          $this->requiredProjects[] = substr($name, strlen('drupal/'));
        }
      }
    }
    return $this->requiredProjects;
  }

  /**
   * Returns one package section of the project's composer.lock.
   *
   * @param string $section
   *   Either 'packages' or 'packages-dev'.
   *
   * @return array<int, array<mixed>>
   *   The package entries; empty when the lock file is missing or malformed.
   */
  private function getComposerLockPackages(string $section): array {
    if ($this->composerLock === NULL) {
      $lock_file = dirname($this->appRoot) . '/composer.lock';
      $lock = is_file($lock_file) ? json_decode((string) file_get_contents($lock_file), TRUE) : NULL;
      $this->composerLock = is_array($lock) ? $lock : [];
    }
    $packages = $this->composerLock[$section] ?? [];
    return is_array($packages) ? array_values(array_filter($packages, 'is_array')) : [];
  }

  /**
   * Builds a result item for a removable module.
   *
   * @param string $name
   *   The module name.
   * @param array<string, mixed> $data
   *   The module data.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  private function buildRemovableModuleResult(string $name, array $data): array {
    return $this->createResultItem(
      'warning',
      'MODULE_REMOVABLE',
      $this->t('Module @name is not enabled and can be removed from the codebase.', ['@name' => $name]),
      [
        'name' => $name,
        'label' => $data['info']['name'] ?? $name,
        'version' => $data['info']['version'] ?? 'unknown',
        'package' => $data['info']['package'] ?? 'Other',
        'type' => $data['type'],
        'path' => $data['path'],
      ]
    );
  }

  /**
   * Filters out submodules from a list of candidate modules.
   *
   * A submodule is detected when its path is contained
   * within another module's path.
   * For example, 'modules/contrib/metatag/metatag_views' is a submodule of
   * 'modules/contrib/metatag'.
   *
   * @param array<string, array<string, mixed>> $candidates
   *   Array of candidate modules keyed by name,
   *   with 'path', 'info', and 'type'.
   * @param array<string, string> $all_module_paths
   *   Array of ALL module paths (active and inactive)
   *   keyed by module name.
   *
   * @return array<string, array<string, mixed>>
   *   Filtered array containing only parent modules (not submodules).
   */
  protected function filterSubmodules(array $candidates, array $all_module_paths): array {
    // For each candidate, check if its path is contained
    // within ANY module's path.
    $parent_modules = [];
    foreach ($candidates as $name => $data) {
      $module_path = $data['path'];
      $is_submodule = FALSE;

      foreach ($all_module_paths as $other_name => $other_path) {
        // Skip comparing with itself.
        if ($name === $other_name) {
          continue;
        }

        // Check if this module's path starts with another module's path.
        // Add trailing slash to avoid false positives
        // (e.g., 'metatag' vs 'metatag_views').
        if (str_starts_with($module_path . '/', $other_path . '/')) {
          // This module's path is inside another module's
          // path - it's a submodule.
          $is_submodule = TRUE;
          break;
        }
      }

      if (!$is_submodule) {
        $parent_modules[$name] = $data;
      }
    }

    return $parent_modules;
  }

  /**
   * Checks if a module is a submodule of an active non-core module.
   *
   * @param array<int, string> $dependencies
   *   The module's dependency list.
   * @param array<int, string> $enabled_names
   *   Names of enabled modules.
   * @param array<string, mixed> $all_modules
   *   All available modules keyed by name.
   *
   * @return bool
   *   TRUE if this is a submodule of an active module.
   */
  protected function isSubmoduleOfActiveModule(array $dependencies, array $enabled_names, array $all_modules): bool {
    foreach ($dependencies as $dependency) {
      if (str_starts_with($dependency, 'drupal:')) {
        continue;
      }

      $dep_name = $this->parseDependencyName($dependency);

      if (!in_array($dep_name, $enabled_names, TRUE) || !isset($all_modules[$dep_name])) {
        continue;
      }

      $dep_path = $all_modules[$dep_name]->getPath();
      if ($this->getExtensionType($dep_path, $all_modules[$dep_name]->info ?? []) !== 'core') {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Parses a dependency string to extract the module name.
   */
  protected function parseDependencyName(string $dependency): string {
    if (str_contains($dependency, ':')) {
      $dependency = explode(':', $dependency, 2)[1] ?? $dependency;
    }

    if (str_contains($dependency, ' ')) {
      $dependency = explode(' ', $dependency, 2)[0];
    }

    return trim($dependency);
  }

  /**
   * Analyzes active themes.
   *
   * @return array<string, mixed>
   *   Analysis results with active theme items.
   */
  protected function analyzeActiveThemes(): array {
    $results = [];
    $themes = $this->themeHandler->listInfo();
    $context = $this->buildThemeContext($themes);

    foreach ($themes as $name => $theme) {
      $results[] = $this->buildActiveThemeResult($name, $theme, $context);
    }

    return $this->createResult($results, 0, 0, count($themes));
  }

  /**
   * Builds the theme analysis context with config and base theme map.
   *
   * @param array<string, \Drupal\Core\Extension\Extension> $themes
   *   The list of theme extension objects keyed by name.
   *
   * @return array<string, mixed>
   *   Context with keys: admin_theme, default_theme, base_theme_map.
   */
  private function buildThemeContext(array $themes): array {
    $theme_config = $this->configFactory->get('system.theme');

    $base_theme_map = [];
    foreach ($themes as $name => $theme) {
      $base = $theme->info['base theme'] ?? NULL;
      if ($base) {
        $base_theme_map[$base][] = $name;
      }
    }

    return [
      'admin_theme' => $theme_config->get('admin'),
      'default_theme' => $theme_config->get('default'),
      'base_theme_map' => $base_theme_map,
    ];
  }

  /**
   * Builds a single active theme result item.
   *
   * @param string $name
   *   The theme machine name.
   * @param object $theme
   *   The theme extension object.
   * @param array<string, mixed> $context
   *   The theme analysis context.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  private function buildActiveThemeResult(string $name, object $theme, array $context): array {
    $info = $theme->info ?? [];
    // @phpstan-ignore method.notFound
    $path = $theme->getPath();

    return $this->createResultItem(
      'info',
      'THEME_ACTIVE',
      $this->t('Theme @name is active', ['@name' => $name]),
      [
        'name' => $name,
        'label' => $info['name'] ?? $name,
        'version' => $info['version'] ?? 'unknown',
        'package' => $info['package'] ?? 'Other',
        'type' => $this->getExtensionType($path, $info),
        'path' => $path,
        'base_theme' => $info['base theme'] ?? NULL,
        'is_base_for' => $context['base_theme_map'][$name] ?? [],
        'is_admin_theme' => ($name === $context['admin_theme']),
        'is_default_theme' => ($name === $context['default_theme']),
      ]
    );
  }

  /**
   * Analyzes themes that are active but not used.
   *
   * @return array<string, mixed>
   *   Analysis results with redundant theme items.
   */
  protected function analyzeRedundantThemes(): array {
    $results = [];
    $warnings = 0;
    $themes = $this->themeHandler->listInfo();
    $context = $this->buildThemeContext($themes);

    foreach ($themes as $name => $theme) {
      if ($this->isThemeInUse($name, $context)) {
        continue;
      }

      $results[] = $this->buildRedundantThemeResult($name, $theme);
      $warnings++;
    }

    return $this->createResult($results, 0, $warnings, 0);
  }

  /**
   * Checks if a theme is in use as default, admin, or base theme.
   *
   * @param string $name
   *   The theme machine name.
   * @param array<string, mixed> $context
   *   The theme analysis context.
   *
   * @return bool
   *   TRUE if the theme is in use.
   */
  private function isThemeInUse(string $name, array $context): bool {
    $is_base_for = $context['base_theme_map'][$name] ?? [];

    return !empty($is_base_for)
      || $name === $context['admin_theme']
      || $name === $context['default_theme'];
  }

  /**
   * Builds a result item for a redundant theme.
   *
   * @param string $name
   *   The theme machine name.
   * @param object $theme
   *   The theme extension object.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  private function buildRedundantThemeResult(string $name, object $theme): array {
    $info = $theme->info ?? [];

    return $this->createResultItem(
      'warning',
      'THEME_REDUNDANT',
      $this->t('Theme @name is active but not used. Consider disabling.', ['@name' => $name]),
      [
        'name' => $name,
        'label' => $info['name'] ?? $name,
        // @phpstan-ignore method.notFound
        'type' => $this->getExtensionType($theme->getPath(), $info),
        // @phpstan-ignore method.notFound
        'path' => $theme->getPath(),
      ]
    );
  }

  /**
   * Analyzes themes that exist in code but are not enabled.
   *
   * @return array<string, mixed>
   *   Analysis results with removable theme items.
   */
  protected function analyzeRemovableThemes(): array {
    $results = [];
    $notices = 0;

    $all_themes = $this->themeExtensionList->getList();
    $enabled_themes = $this->themeHandler->listInfo();

    foreach ($all_themes as $name => $extension) {
      if (isset($enabled_themes[$name])) {
        continue;
      }

      $info = $extension->info;
      $path = $extension->getPath();

      if (!empty($info['hidden'])) {
        continue;
      }

      $type = $this->getExtensionType($path, $info);
      if ($type === 'core') {
        continue;
      }

      $results[] = $this->createResultItem(
        'notice',
        'THEME_REMOVABLE',
        $this->t('Theme @name exists but is not enabled. Consider removing.', ['@name' => $name]),
        [
          'name' => $name,
          'label' => $info['name'] ?? $name,
          'version' => $info['version'] ?? 'unknown',
          'package' => $info['package'] ?? 'Other',
          'type' => $type,
          'path' => $path,
          'base_theme' => $info['base theme'] ?? NULL,
          'is_admin_theme' => FALSE,
          'is_default_theme' => FALSE,
          'is_base_for' => [],
        ]
      );
      $notices++;
    }

    return $this->createResult($results, 0, 0, $notices);
  }

  /**
   * Analyzes module recommendations based on configuration.
   *
   * @param string $user_type
   *   The site user type (anonymous, registered, mixed).
   * @param bool $shared_hosting
   *   Whether the site is on shared hosting.
   * @param array<string, bool> $ignored_categories
   *   Categories to ignore, keyed by category name.
   *
   * @return array<string, mixed>
   *   Analysis results with recommendation items.
   */
  protected function analyzeRecommendations(string $user_type, bool $shared_hosting, array $ignored_categories): array {
    $results = [];
    $errors = 0;
    $notices = 0;

    // Process grouped requirements.
    foreach (self::GROUPED_REQUIREMENTS as $group_id => $group) {
      $group_result = $this->processGroupedRequirement($group_id, $group, $user_type, $shared_hosting, $ignored_categories);
      if ($group_result !== NULL) {
        $results[] = $group_result['item'];
        if (!empty($group_result['acknowledged'])) {
          continue;
        }
        if ($group_result['is_error']) {
          $errors++;
        }
        else {
          $notices++;
        }
      }
    }

    // Process individual recommendations.
    foreach (self::MODULE_RECOMMENDATIONS as $module_name => $rec) {
      $rec_result = $this->processModuleRecommendation($module_name, $rec, $user_type, $shared_hosting, $ignored_categories);
      if ($rec_result !== NULL) {
        $results[] = $rec_result['item'];
        if (!empty($rec_result['acknowledged'])) {
          continue;
        }
        if ($rec_result['is_error']) {
          $errors++;
        }
        else {
          $notices++;
        }
      }
    }

    return $this->createResult($results, $errors, 0, $notices);
  }

  /**
   * Processes a grouped requirement.
   *
   * @param string $group_id
   *   The group identifier.
   * @param array<string, mixed> $group
   *   The group configuration.
   * @param string $user_type
   *   The user type.
   * @param bool $shared_hosting
   *   Whether on shared hosting.
   * @param array<string, bool> $ignored_categories
   *   Categories to ignore.
   *
   * @return array<string, mixed>|null
   *   Array with 'item' and 'is_error' keys, or NULL if skipped.
   */
  private function processGroupedRequirement(
    string $group_id,
    array $group,
    string $user_type,
    bool $shared_hosting,
    array $ignored_categories,
  ): ?array {
    if ($this->shouldSkipRecommendation($group, $user_type, $shared_hosting, $ignored_categories)) {
      return NULL;
    }

    $installed_module = $this->findInstalledModule($group['modules']);
    $is_installed = ($installed_module !== NULL);

    if ($is_installed) {
      $item = $this->createResultItem(
        'info',
        'GROUPED_REQUIREMENT_MET',
        $this->t('@label: @module is installed.', [
          '@label' => $group['label'],
          '@module' => $installed_module,
        ]),
        $this->buildGroupDetails($group_id, $group, $installed_module, TRUE)
      );
      return ['item' => $item, 'is_error' => FALSE];
    }

    // Missing requirement: always error severity.
    $item = $this->createResultItem(
      'error',
      'GROUPED_REQUIREMENT_MISSING',
      $this->t('@label is required but not installed.', ['@label' => $group['label']]),
      $this->buildGroupDetails($group_id, $group, NULL, FALSE)
    );

    // Acknowledged only when the site declared every alternative not needed.
    $needed = array_filter($group['modules'], fn (string $module): bool => !$this->isModuleNotNeeded($module));
    if ($needed === []) {
      return [
        'item' => $this->acknowledgeNotNeededModule($item),
        'is_error' => FALSE,
        'acknowledged' => TRUE,
      ];
    }

    return ['item' => $item, 'is_error' => TRUE];
  }

  /**
   * Processes a single module recommendation.
   *
   * @param string $module_name
   *   The module name.
   * @param array<string, mixed> $rec
   *   The recommendation config.
   * @param string $user_type
   *   The user type.
   * @param bool $shared_hosting
   *   Whether on shared hosting.
   * @param array<string, bool> $ignored_categories
   *   Categories to ignore.
   *
   * @return array<string, mixed>|null
   *   Array with 'item' and 'is_error' keys, or NULL if skipped.
   */
  private function processModuleRecommendation(
    string $module_name,
    array $rec,
    string $user_type,
    bool $shared_hosting,
    array $ignored_categories,
  ): ?array {
    if ($this->shouldSkipRecommendation($rec, $user_type, $shared_hosting, $ignored_categories)) {
      return NULL;
    }

    $is_installed = $this->moduleHandler->moduleExists($module_name);
    $is_required = ($rec['priority'] === 'required');

    if ($is_installed) {
      $item = $this->createResultItem(
        'info',
        'RECOMMENDATION_MET',
        $this->t('@label is installed.', ['@label' => $rec['label']]),
        $this->buildModuleDetails($module_name, $rec, TRUE)
      );
      return ['item' => $item, 'is_error' => FALSE];
    }

    // Missing: required = error, recommended = notice.
    $severity = $is_required ? 'error' : 'notice';
    $message = $is_required
      ? $this->t('@label is required but not installed.', ['@label' => $rec['label']])
      : $this->t('@label is recommended.', ['@label' => $rec['label']]);

    $item = $this->createResultItem(
      $severity,
      'RECOMMENDATION_MISSING',
      $message,
      $this->buildModuleDetails($module_name, $rec, FALSE)
    );

    $ignore_reason = $this->getRecommendationIgnoreReason($module_name);
    if ($ignore_reason !== NULL) {
      return [
        'item' => $this->acknowledgeResultItem($item, $ignore_reason),
        'is_error' => FALSE,
        'acknowledged' => TRUE,
      ];
    }

    return ['item' => $item, 'is_error' => $is_required];
  }

  /**
   * Returns why a missing recommended module is not needed, if it is not.
   *
   * The reason comes from audit.settings:not_needed_modules or, for modules
   * that other audits can switch off, from the matching setting of that audit.
   *
   * @param string $module_name
   *   The recommended module.
   *
   * @return string|null
   *   The reason, or NULL when the recommendation applies.
   */
  protected function getRecommendationIgnoreReason(string $module_name): ?string {
    if ($this->isModuleNotNeeded($module_name)) {
      return (string) $this->t('declared as not needed in the audit settings');
    }
    if (isset(self::RECOMMENDATION_IGNORE_SETTINGS[$module_name])) {
      [$config_name, $key, $ignore_value] = self::RECOMMENDATION_IGNORE_SETTINGS[$module_name];
      $value = $this->configFactory->get($config_name)->get($key);
      if ($value !== NULL && (bool) $value === $ignore_value) {
        return $this->plainText($this->t('@key is @value in @config', [
          '@key' => $key,
          '@value' => $ignore_value ? 'TRUE' : 'FALSE',
          '@config' => $config_name,
        ]));
      }
    }
    return NULL;
  }

  /**
   * Builds a file with only missing recommendations.
   *
   * Used for correct counter display.
   *
   * @param array<string, mixed> $recommendations
   *   The full recommendations analysis results.
   *
   * @return array<string, mixed>
   *   Filtered results with only missing modules and correct severity counts.
   */
  protected function buildMissingRecommendationsFile(array $recommendations): array {
    $all_items = $recommendations['results'] ?? [];
    $results = $this->filterMissingRecommendations($all_items);

    $errors = 0;
    $notices = 0;
    foreach ($results as $result) {
      if ($result['severity'] === 'error') {
        $errors++;
      }
      else {
        $notices++;
      }
    }

    return $this->createResult($results, $errors, 0, $notices);
  }

  /**
   * Filters recommendation items to only include missing modules.
   *
   * @param array<int, array<string, mixed>> $items
   *   The recommendation result items.
   *
   * @return array<int, array<string, mixed>>
   *   Filtered items with resolved severity based on priority.
   */
  private function filterMissingRecommendations(array $items): array {
    $results = [];
    foreach ($items as $item) {
      $result = $this->buildMissingRecommendationItem($item);
      if ($result !== NULL) {
        $results[] = $result;
      }
    }
    return $results;
  }

  /**
   * Builds a single missing recommendation result item.
   *
   * Returns NULL if the module is already installed.
   *
   * @param array<string, mixed> $item
   *   The recommendation item.
   *
   * @return array<string, mixed>|null
   *   The result item or NULL if the module is installed.
   */
  private function buildMissingRecommendationItem(array $item): ?array {
    $is_installed = $item['details']['installed'] ?? TRUE;
    if ($is_installed || !empty($item['details']['acknowledged'])) {
      return NULL;
    }

    $priority = $item['details']['priority'] ?? 'recommended';
    $severity = $priority === 'required' ? 'error' : 'notice';

    return [
      'severity' => $severity,
      'code' => $item['code'] ?? 'RECOMMENDATION_MISSING',
      'message' => $item['message'] ?? '',
      'details' => $item['details'] ?? [],
    ];
  }

  /**
   * Analyzes active modules that are not recommended for production.
   *
   * @return array<string, mixed>
   *   Analysis results with errors and warnings for problematic modules.
   */
  protected function analyzeNotRecommendedModules(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;

    foreach (self::NOT_RECOMMENDED_MODULES as $module_name => $config) {
      if (!$this->moduleHandler->moduleExists($module_name)) {
        continue;
      }

      $severity = $config['severity'];
      $category_labels = [
        'development' => $this->t('Development module'),
        'security_risk' => $this->t('Security risk'),
      ];

      $category_label = $category_labels[$config['category']];

      $message = $severity === 'error'
        ? $this->t('@label is active - @category. Must be disabled immediately.', [
          '@label' => $config['label'],
          '@category' => $category_label,
        ])
        : $this->t('@label is active - @category. Should be disabled in production.', [
          '@label' => $config['label'],
          '@category' => $category_label,
        ]);

      $item = $this->createResultItem(
        $severity,
        'NOT_RECOMMENDED_MODULE',
        $message,
        [
          'module' => $module_name,
          'label' => $config['label'],
          'description' => $config['description'],
          'category' => $config['category'],
          'severity' => $severity,
        ]
      );
      if ($this->isModuleAllowed($module_name)) {
        $results[] = $this->acknowledgeResultItem($item, (string) $this->t('allowed in the audit settings'));
        continue;
      }
      $results[] = $item;

      if ($severity === 'error') {
        $errors++;
      }
      else {
        $warnings++;
      }
    }

    return $this->createResult($results, $errors, $warnings, 0);
  }

  /**
   * Analyzes active UI modules that are not needed in production.
   *
   * Detects modules with '_ui' or 'ui_' in their machine name, which are
   * typically administration interfaces not needed in production environments.
   *
   * @param bool $ignore_warnings
   *   If TRUE, report as notices instead of warnings (don't affect score).
   *
   * @return array<string, mixed>
   *   Analysis results with UI module items.
   */
  protected function analyzeUiModules(bool $ignore_warnings): array {
    $results = [];
    $warnings = 0;
    $notices = 0;

    foreach ($this->moduleHandler->getModuleList() as $name => $extension) {
      if (!$this->isUiModule($name)) {
        continue;
      }

      $results[] = $this->buildUiModuleResult($name, $ignore_warnings);

      if ($ignore_warnings) {
        $notices++;
      }
      else {
        $warnings++;
      }
    }

    return $this->createResult($results, 0, $warnings, $notices);
  }

  /**
   * Builds a result item for a detected UI module.
   *
   * @param string $name
   *   The module machine name.
   * @param bool $ignore_warnings
   *   Whether to report as notice instead of warning.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  private function buildUiModuleResult(string $name, bool $ignore_warnings): array {
    $info = $this->moduleExtensionList->getExtensionInfo($name);
    $severity = $ignore_warnings ? 'notice' : 'warning';

    return $this->createResultItem(
      $severity,
      'UI_MODULE_ACTIVE',
      $this->buildUiModuleMessage($ignore_warnings, $info['name'] ?? $name),
      [
        'module' => $name,
        'label' => $info['name'] ?? $name,
        'description' => $info['description'] ?? '',
        'package' => $info['package'] ?? 'Other',
      ]
    );
  }

  /**
   * Check if a module name matches UI module patterns.
   *
   * @param string $name
   *   The module machine name.
   *
   * @return bool
   *   TRUE if the module is detected as a UI module.
   */
  private function isUiModule(string $name): bool {
    // Modules to exclude from UI detection (false positives).
    $excluded_modules = [
      'jquery_ui',
      'jquery_ui_autocomplete',
      'jquery_ui_datepicker',
      'jquery_ui_draggable',
      'jquery_ui_droppable',
      'jquery_ui_menu',
      'jquery_ui_slider',
      'jquery_ui_touch_punch',
      'js_cookie',
    ];

    if (in_array($name, $excluded_modules, TRUE)) {
      return FALSE;
    }

    // Patterns to detect UI modules.
    $ui_patterns = ['_ui', 'ui_'];
    foreach ($ui_patterns as $pattern) {
      if (str_contains($name, $pattern)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Build the message for a UI module detection.
   *
   * @param bool $ignore_warnings
   *   Whether to use informational tone instead of warning.
   * @param string $label
   *   The module label.
   *
   * @return string
   *   The formatted message.
   */
  private function buildUiModuleMessage(bool $ignore_warnings, string $label): string {
    return $ignore_warnings
      ? $this->plainText($this->t('@label is an administration UI module.', [
        '@label' => $label,
      ]))
      : $this->plainText($this->t('@label is an administration UI module - not needed in production.', [
        '@label' => $label,
      ]));
  }

  /**
   * Detects duplicate modules in the codebase.
   *
   * A duplicate module is one that exists in multiple
   * locations in the codebase.
   * This can happen when the same module is in both contrib
   * and custom directories,
   * or when different versions exist in different locations.
   *
   * @return array<string, mixed>
   *   The analysis results with duplicate module warnings.
   */
  protected function analyzeDuplicateModules(): array {
    $results = [];
    $errors = 0;

    // Scan all potential module directories.
    $module_locations = [];
    $scan_paths = [
      DRUPAL_ROOT . '/modules',
      DRUPAL_ROOT . '/sites/all/modules',
    ];

    // Add site-specific paths.
    if ($this->sitePath) {
      $scan_paths[] = DRUPAL_ROOT . '/' . $this->sitePath . '/modules';
    }

    foreach ($scan_paths as $scan_path) {
      if (!is_dir($scan_path)) {
        continue;
      }
      $this->scanForModules($scan_path, $module_locations);
    }

    // Find duplicates (modules that exist in multiple locations).
    foreach ($module_locations as $module_name => $locations) {
      $locations = $this->withoutDeprecatedCopies($module_name, $locations);
      if (count($locations) > 1) {
        // Get versions for each location.
        $location_details = [];
        foreach ($locations as $path) {
          $info_file = $path . '/' . $module_name . '.info.yml';
          $version = 'unknown';
          if (file_exists($info_file)) {
            $info = Yaml::parseFile($info_file);
            $version = $info['version'] ?? 'unknown';
          }
          $location_details[] = [
            'path' => str_replace(DRUPAL_ROOT . '/', '', $path),
            'version' => $version,
          ];
        }

        $results[] = $this->createResultItem(
          'error',
          'DUPLICATE_MODULE',
          $this->t('Module @name exists in @count locations. This can cause unpredictable behavior and should be resolved.', [
            '@name' => $module_name,
            '@count' => count($locations),
          ]),
          [
            'module' => $module_name,
            'locations' => $location_details,
            'count' => count($locations),
          ]
        );
        $errors++;
      }
    }

    return $this->createResult($results, $errors, 0, 0);
  }

  /**
   * Drops deprecated or obsolete copies of a module found in several places.
   *
   * A project that moves a submodule to its own project keeps shipping the old
   * copy with "lifecycle: deprecated" and requires the new project, so the
   * site can remove neither copy. Such a copy is not a duplicate as long as a
   * maintained copy exists.
   *
   * @param string $module_name
   *   The module machine name.
   * @param array<int, string> $locations
   *   The absolute directories that contain the module.
   *
   * @return array<int, string>
   *   The locations without deprecated or obsolete copies, or all of them
   *   when no maintained copy is left.
   */
  protected function withoutDeprecatedCopies(string $module_name, array $locations): array {
    if (count($locations) < 2) {
      return $locations;
    }
    $maintained = array_values(array_filter($locations, function (string $path) use ($module_name): bool {
      $info = Yaml::parseFile($path . '/' . $module_name . '.info.yml');
      return !is_array($info) || !in_array(
        $info['lifecycle'] ?? NULL,
        [ExtensionLifecycle::DEPRECATED, ExtensionLifecycle::OBSOLETE],
        TRUE,
      );
    }));
    return $maintained === [] ? $locations : $maintained;
  }

  /**
   * Recursively scans a directory for module directories.
   *
   * @param string $dir
   *   The directory to scan.
   * @param array<string, array<int, string>> &$module_locations
   *   Reference to array mapping module names to their locations.
   * @param int $depth
   *   Current recursion depth.
   */
  protected function scanForModules(string $dir, array &$module_locations, int $depth = 0): void {
    // Limit recursion depth to prevent infinite loops.
    if ($depth > 4) {
      return;
    }

    $items = $this->getDirectoryItems($dir);
    if ($items === []) {
      return;
    }

    foreach ($items as $item) {
      $path = $dir . '/' . $item;
      $this->processModuleDirectory($path, $item, $module_locations, $depth);
    }
  }

  /**
   * Gets filtered directory items, excluding dots and non-directories.
   *
   * @param string $dir
   *   The directory path.
   *
   * @return array<int, string>
   *   The filtered directory items.
   */
  private function getDirectoryItems(string $dir): array {
    if (!is_dir($dir) || !is_readable($dir)) {
      return [];
    }

    $items = scandir($dir);
    if ($items === FALSE) {
      return [];
    }

    return array_values(array_filter(
      $items,
      fn(string $item) => $item !== '.' && $item !== '..'
    ));
  }

  /**
   * Processes a single directory entry during module scanning.
   *
   * @param string $path
   *   The full path to the directory entry.
   * @param string $item
   *   The directory entry name.
   * @param array<string, array<int, string>> &$module_locations
   *   Reference to the module locations map.
   * @param int $depth
   *   Current recursion depth.
   */
  private function processModuleDirectory(string $path, string $item, array &$module_locations, int $depth): void {
    if (!is_dir($path)) {
      return;
    }

    // Test modules are only discoverable by the test runner, never installable
    // on the site. Skip 'tests' directories like core's extension discovery
    // does, unless the site opted in to scanning them.
    // @see \Drupal\Core\Extension\ExtensionDiscovery::scan()
    // @see \Drupal\Core\Extension\Discovery\RecursiveExtensionFilterCallback
    if ($item === 'tests' && !Settings::get('extension_discovery_scan_tests', FALSE)) {
      return;
    }

    // Check if this directory contains a .info.yml file (making it a module).
    $info_file = $path . '/' . $item . '.info.yml';
    if (file_exists($info_file)) {
      $module_locations[$item][] = $path;
    }

    // Recurse into subdirectories (for nested modules like contrib/custom).
    $this->scanForModules($path, $module_locations, $depth + 1);
  }

  /**
   * Checks if a recommendation should be skipped based on config.
   *
   * @param array<string, mixed> $rec
   *   The recommendation configuration.
   * @param string $user_type
   *   The site user type.
   * @param bool $shared_hosting
   *   Whether the site is on shared hosting.
   * @param array<string, bool> $ignored_categories
   *   Categories to ignore.
   *
   * @return bool
   *   TRUE if this recommendation should be skipped.
   */
  protected function shouldSkipRecommendation(array $rec, string $user_type, bool $shared_hosting, array $ignored_categories): bool {
    $category = $rec['category'] ?? 'other';

    if (!empty($ignored_categories[$category])) {
      return TRUE;
    }

    if (!in_array($user_type, $rec['user_types'], TRUE)) {
      return TRUE;
    }

    if ($shared_hosting && !empty($rec['requires_dedicated_server'])) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Finds the first installed module from a list.
   *
   * @param array<int, string> $modules
   *   List of module machine names to check.
   *
   * @return string|null
   *   The first installed module name, or NULL if none are installed.
   */
  protected function findInstalledModule(array $modules): ?string {
    foreach ($modules as $module) {
      if ($this->moduleHandler->moduleExists($module)) {
        return $module;
      }
    }
    return NULL;
  }

  /**
   * Builds details array for grouped requirements.
   *
   * @param string $group_id
   *   The group identifier.
   * @param array<string, mixed> $group
   *   The group configuration.
   * @param string|null $installed_module
   *   The installed module name, or NULL if none installed.
   * @param bool $is_installed
   *   Whether the requirement is met.
   *
   * @return array<string, mixed>
   *   The details array for the result item.
   */
  protected function buildGroupDetails(string $group_id, array $group, ?string $installed_module, bool $is_installed): array {
    return [
      'group_id' => $group_id,
      'label' => $group['label'],
      'description' => $group['description'],
      'modules' => $group['modules'],
      'installed_module' => $installed_module,
      'priority' => $group['priority'],
      'category' => $group['category'],
      'installed' => $is_installed,
      'requires_dedicated_server' => $group['requires_dedicated_server'],
    ];
  }

  /**
   * Builds details array for module recommendations.
   *
   * @param string $module_name
   *   The module machine name.
   * @param array<string, mixed> $rec
   *   The recommendation configuration.
   * @param bool $is_installed
   *   Whether the module is installed.
   *
   * @return array<string, mixed>
   *   The details array for the result item.
   */
  protected function buildModuleDetails(string $module_name, array $rec, bool $is_installed): array {
    return [
      'module' => $module_name,
      'label' => $rec['label'],
      'description' => $rec['description'],
      'priority' => $rec['priority'],
      'category' => $rec['category'],
      'installed' => $is_installed,
      'requires_dedicated_server' => $rec['requires_dedicated_server'],
    ];
  }

  /**
   * Determines the extension type from its path.
   *
   * @param string $path
   *   The extension path.
   * @param array<string, mixed> $info
   *   The extension info array.
   *
   * @return string
   *   One of 'core', 'contrib', or 'custom'.
   */
  protected function getExtensionType(string $path, array $info): string {
    if (str_starts_with($path, 'core/')) {
      return 'core';
    }

    if (str_contains($path, '/contrib/') || str_starts_with($path, 'modules/contrib/') || str_starts_with($path, 'themes/contrib/')) {
      return 'contrib';
    }

    if (str_contains($path, '/custom/') || str_starts_with($path, 'modules/custom/') || str_starts_with($path, 'themes/custom/')) {
      return 'custom';
    }

    if (!empty($info['project'])) {
      return 'contrib';
    }

    return 'custom';
  }

  /**
   * Gets module counts by type.
   *
   * @param array<string, mixed> $active_results
   *   Active modules analysis results.
   *
   * @return array<string, int>
   *   Module counts keyed by type ('core', 'contrib', 'custom', 'total').
   */
  protected function getModuleCounts(array $active_results): array {
    return $this->countByType($active_results['results'] ?? []);
  }

  /**
   * Gets theme counts by type.
   *
   * @param array<string, mixed> $active_results
   *   Active themes analysis results.
   *
   * @return array<string, int>
   *   Theme counts keyed by type ('core', 'contrib', 'custom', 'total').
   */
  protected function getThemeCounts(array $active_results): array {
    $items = array_filter(
      $active_results['results'] ?? [],
      fn($item) => ($item['code'] ?? '') === 'THEME_ACTIVE'
    );
    return $this->countByType($items);
  }

  /**
   * Counts items by extension type.
   *
   * @param array<int, array<string, mixed>> $items
   *   Result items with 'details.type' keys.
   *
   * @return array<string, int>
   *   Counts keyed by type ('core', 'contrib', 'custom', 'total').
   */
  protected function countByType(array $items): array {
    $counts = ['core' => 0, 'contrib' => 0, 'custom' => 0, 'total' => 0];

    foreach ($items as $item) {
      $type = $item['details']['type'] ?? 'custom';
      $counts[$type]++;
      $counts['total']++;
    }

    return $counts;
  }

  /**
   * Calculates scores for all factors.
   *
   * @param array<string, mixed> $removable_modules
   *   Removable modules analysis results.
   * @param array<string, mixed> $removable_themes
   *   Removable themes analysis results.
   * @param array<string, mixed> $redundant_themes
   *   Redundant themes analysis results.
   * @param array<string, mixed> $recommendations
   *   Recommendations analysis results.
   * @param array<string, mixed> $not_recommended
   *   Not-recommended modules analysis results.
   * @param array<string, mixed> $ui_modules
   *   UI modules analysis results.
   * @param bool $ignore_ui_modules
   *   Whether UI module warnings are ignored.
   * @param array<string, mixed> $duplicate_modules
   *   Duplicate modules analysis results.
   *
   * @return array<string, mixed>
   *   Score structure with factors keyed by factor name.
   */
  protected function calculateScores(
    array $removable_modules,
    array $removable_themes,
    array $redundant_themes,
    array $recommendations,
    array $not_recommended,
    array $ui_modules,
    bool $ignore_ui_modules,
    array $duplicate_modules = [],
  ): array {
    return [
      'factors' => [
        'removable_modules' => $this->calculateRemovableModulesFactor($removable_modules),
        'removable_themes' => $this->calculateRemovableThemesFactor($removable_themes),
        'redundant_themes' => $this->calculateRedundantThemesFactor($redundant_themes),
        'recommended_modules' => $this->calculateRecommendedModulesFactor($recommendations),
        'not_recommended' => $this->calculateNotRecommendedFactor($not_recommended),
        'ui_modules' => $this->calculateUiModulesFactor($ui_modules, $ignore_ui_modules),
        'duplicate_modules' => $this->calculateDuplicateModulesFactor($duplicate_modules),
      ],
    ];
  }

  /**
   * Calculates the removable modules score factor.
   *
   * @param array<string, mixed> $removable_modules
   *   The removable modules analysis results.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   The score factor.
   */
  private function calculateRemovableModulesFactor(array $removable_modules): array {
    $count = count($removable_modules['results'] ?? []);
    $score = max(70, 100 - ($count * 3));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['removable_modules'],
      'label' => (string) $this->t('Removable Modules'),
      'description' => $count === 0
        ? (string) $this->t('No unused modules in codebase')
        : $this->plainText($this->t('@count unused module(s) could be removed', ['@count' => $count])),
    ];
  }

  /**
   * Calculates the removable themes score factor.
   *
   * @param array<string, mixed> $removable_themes
   *   The removable themes analysis results.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   The score factor.
   */
  private function calculateRemovableThemesFactor(array $removable_themes): array {
    $count = count($removable_themes['results'] ?? []);
    $score = max(70, 100 - ($count * 5));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['removable_themes'],
      'label' => (string) $this->t('Removable Themes'),
      'description' => $count === 0
        ? (string) $this->t('No unused themes in codebase')
        : $this->plainText($this->t('@count unused theme(s) could be removed', ['@count' => $count])),
    ];
  }

  /**
   * Calculates the redundant themes score factor.
   *
   * Each redundant theme = -15 points (memory/maintenance overhead).
   *
   * @param array<string, mixed> $redundant_themes
   *   The redundant themes analysis results.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   The score factor.
   */
  private function calculateRedundantThemesFactor(array $redundant_themes): array {
    $count = count($redundant_themes['results'] ?? []);
    $score = max(50, 100 - ($count * 15));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['redundant_themes'],
      'label' => (string) $this->t('Redundant Themes'),
      'description' => $count === 0
        ? (string) $this->t('All active themes are being used')
        : $this->plainText($this->t('@count active theme(s) not in use - consider disabling', ['@count' => $count])),
    ];
  }

  /**
   * Calculates the recommended modules score factor.
   *
   * @param array<string, mixed> $recommendations
   *   The recommendations analysis results.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   The score factor.
   */
  private function calculateRecommendedModulesFactor(array $recommendations): array {
    $required_missing = (int) ($recommendations['summary']['errors'] ?? 0);
    $score = $required_missing === 0 ? 100 : max(0, 100 - ($required_missing * 20));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['recommended_modules'],
      'label' => (string) $this->t('Required Modules'),
      'description' => $required_missing === 0
        ? (string) $this->t('All required modules are installed')
        : $this->plainText($this->t('@count required module(s) missing', ['@count' => $required_missing])),
    ];
  }

  /**
   * Calculates the not-recommended modules score factor.
   *
   * Errors (critical dev modules like devel, kint) = -25 points each.
   * Warnings (less critical) = -15 points each.
   *
   * @param array<string, mixed> $not_recommended
   *   The not-recommended modules analysis results.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   The score factor.
   */
  private function calculateNotRecommendedFactor(array $not_recommended): array {
    $errors = (int) ($not_recommended['summary']['errors'] ?? 0);
    $warnings = (int) ($not_recommended['summary']['warnings'] ?? 0);
    $score = max(0, 100 - ($errors * 25) - ($warnings * 15));
    $total = $errors + $warnings;

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['not_recommended'],
      'label' => (string) $this->t('Production Readiness'),
      'description' => $total === 0
        ? (string) $this->t('No development or risky modules detected')
        : $this->plainText($this->t('@errors critical, @warnings risky modules active', [
          '@errors' => $errors,
          '@warnings' => $warnings,
        ])),
    ];
  }

  /**
   * Calculates the UI modules score factor.
   *
   * If ignored, UI modules don't affect the score (100%).
   * If not ignored, each UI module deducts 10 points.
   *
   * @param array<string, mixed> $ui_modules
   *   The UI modules analysis results.
   * @param bool $ignore_ui_modules
   *   Whether UI module warnings are ignored.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   The score factor.
   */
  private function calculateUiModulesFactor(array $ui_modules, bool $ignore_ui_modules): array {
    $count = count($ui_modules['results'] ?? []);
    $score = $ignore_ui_modules ? 100 : max(0, 100 - ($count * 10));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['ui_modules'],
      'label' => (string) $this->t('UI Modules'),
      'description' => $this->getUiModulesDescription($count, $ignore_ui_modules),
    ];
  }

  /**
   * Gets the description text for the UI modules factor.
   *
   * @param int $count
   *   Number of active UI modules.
   * @param bool $ignore_ui_modules
   *   Whether UI module warnings are ignored.
   *
   * @return string
   *   The description text.
   */
  private function getUiModulesDescription(int $count, bool $ignore_ui_modules): string {
    if ($count === 0) {
      return (string) $this->t('No administration UI modules detected');
    }

    if ($ignore_ui_modules) {
      return $this->plainText($this->t('@count UI module(s) active (ignored)', ['@count' => $count]));
    }

    return $this->plainText($this->t('@count UI module(s) active - consider disabling', ['@count' => $count]));
  }

  /**
   * Calculates the duplicate modules score factor.
   *
   * Duplicate modules are critical - 30 points per duplicate.
   *
   * @param array<string, mixed> $duplicate_modules
   *   The duplicate modules analysis results.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   The score factor.
   */
  private function calculateDuplicateModulesFactor(array $duplicate_modules): array {
    $count = (int) ($duplicate_modules['summary']['errors'] ?? 0);
    $score = max(0, 100 - ($count * 30));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['duplicate_modules'],
      'label' => (string) $this->t('Module Integrity'),
      'description' => $count === 0
        ? (string) $this->t('No duplicate modules detected')
        : $this->plainText($this->t('@count duplicate module(s) found - critical issue', ['@count' => $count])),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    $form = [
      'shared_hosting' => [
        '#type' => 'checkbox',
        '#title' => $this->t('No server-level cache services available (shared hosting, local or test environment)'),
        '#description' => $this->t('Check this when the environment cannot run server-level cache services, such as shared hosting or a local or test environment. This will skip recommendations for advanced caching services (Memcache, Redis, Varnish) that require server-level installation.'),
        '#default_value' => $config['shared_hosting'] ?? FALSE,
      ],
      'ignore_ui_modules' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore UI modules warnings'),
        '#description' => $this->t('By default, administration UI modules (views_ui, field_ui, webform_ui, etc.) generate warnings because they are not needed in production. Check this to ignore these warnings if your editors need these modules to manage content.'),
        '#default_value' => $config['ignore_ui_modules'] ?? FALSE,
      ],
    ];

    // Show informational message about category-based recommendations.
    $active_categories = [];
    $inactive_categories = [];
    foreach (self::CATEGORY_SUBMODULE_MAP as $category => $submodule) {
      if ($this->moduleHandler->moduleExists($submodule)) {
        $active_categories[] = ucfirst($category);
      }
      else {
        $inactive_categories[] = ucfirst($category);
      }
    }

    $message_parts = [];
    if (!empty($active_categories)) {
      $message_parts[] = (string) $this->t('Module recommendations for <strong>@categories</strong> are active because their audit submodules are enabled.', [
        '@categories' => implode(', ', $active_categories),
      ]);
    }
    if (!empty($inactive_categories)) {
      $message_parts[] = (string) $this->t('Recommendations for <strong>@categories</strong> are skipped because their audit submodules are not enabled.', [
        '@categories' => implode(', ', $inactive_categories),
      ]);
    }

    if (!empty($message_parts)) {
      $form['category_info'] = [
        '#type' => 'item',
        '#markup' => '<p>' . implode('<br>', $message_parts) . '</p>',
        '#weight' => 10,
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    // Skip informational elements that should not be persisted to config.
    if ($key === 'category_info') {
      return NULL;
    }

    return $value;
  }

  /**
   * Analyzes composer patches from composer.json.
   *
   * @return array<string, mixed>
   *   The analysis results with patches information.
   */
  protected function analyzeComposerPatches(): array {
    $composer = $this->loadComposerJson();

    if ($composer === NULL) {
      $searched_paths = [
        DRUPAL_ROOT . '/../composer.json',
        DRUPAL_ROOT . '/composer.json',
      ];
      $results = [
        $this->createResultItem(
          'info',
          'COMPOSER_NOT_FOUND',
          (string) $this->t('Could not find or parse composer.json file.'),
          ['searched_paths' => $searched_paths]
        ),
      ];
      return $this->createResult($results, 0, 0, 0);
    }

    $patches = $this->extractPatchesFromComposer($composer['json'], $composer['path']);

    if (empty($patches)) {
      $results = [
        $this->createResultItem(
          'info',
          'NO_PATCHES',
          (string) $this->t('No composer patches detected.'),
          ['composer_path' => $composer['path']]
        ),
      ];
      return $this->createResult($results, 0, 0, 0);
    }

    return $this->buildPatchResults($patches);
  }

  /**
   * Loads and parses composer.json from known paths.
   *
   * @return array{json: array<string, mixed>, path: string}|null
   *   Array with 'json' and 'path' keys, or NULL if not found.
   */
  protected function loadComposerJson(): ?array {
    $composer_paths = [
      DRUPAL_ROOT . '/../composer.json',
      DRUPAL_ROOT . '/composer.json',
    ];

    foreach ($composer_paths as $path) {
      $real_path = realpath($path);
      if (!$real_path || !file_exists($real_path)) {
        continue;
      }
      $content = file_get_contents($real_path);
      if ($content === FALSE) {
        continue;
      }
      $composer_json = json_decode($content, TRUE);
      if (json_last_error() === JSON_ERROR_NONE) {
        return ['json' => $composer_json, 'path' => $real_path];
      }
    }

    return NULL;
  }

  /**
   * Extracts patches from composer.json data.
   *
   * Supports both inline patches (extra.patches) and external patches-file
   * (extra.patches-file) formats used by cweagans/composer-patches.
   *
   * @param array<string, mixed> $composer_json
   *   The parsed composer.json data.
   * @param string $composer_path
   *   The absolute path to the composer.json file.
   *
   * @return array<int, array{package: string, description: string, path: string, source: string}>
   *   List of patch definitions.
   */
  protected function extractPatchesFromComposer(array $composer_json, string $composer_path): array {
    $patches = [];

    // Format 1: cweagans/composer-patches - extra.patches (inline).
    $inline_patches = $composer_json['extra']['patches'] ?? [];
    if (!empty($inline_patches) && is_array($inline_patches)) {
      $patches = $this->extractPatchesFromArray($inline_patches);
    }

    // Format 2: extra.patches-file pointing to external file.
    $patches_file = $composer_json['extra']['patches-file'] ?? '';
    if (!empty($patches_file)) {
      $file_patches = $this->loadPatchesFromFile(
        dirname($composer_path) . '/' . $patches_file
      );
      $patches = array_merge($patches, $file_patches);
    }

    return $patches;
  }

  /**
   * Extracts patches from a package-keyed patches array.
   *
   * Supports the composer-patches 1.x format (description => path pairs)
   * and the 2.x expanded format (a list of objects with "description" and
   * "url" keys). Entries in any other shape are skipped.
   *
   * @param array<string, mixed> $packages_patches
   *   Array keyed by package name, with the patches of each package.
   *
   * @return array<int, array{package: string, description: string, path: string, source: string}>
   *   List of patch definitions.
   */
  protected function extractPatchesFromArray(array $packages_patches): array {
    $patches = [];
    foreach ($packages_patches as $package => $package_patches) {
      if (!is_array($package_patches)) {
        continue;
      }
      foreach ($package_patches as $key => $definition) {
        if (is_string($definition)) {
          $patch_path = $definition;
          $description = is_string($key) ? $key : $definition;
        }
        elseif (is_array($definition) && is_string($definition['url'] ?? NULL)) {
          $patch_path = $definition['url'];
          $description = is_string($definition['description'] ?? NULL) ? $definition['description'] : $patch_path;
        }
        else {
          continue;
        }
        $patches[] = [
          'package' => (string) $package,
          'description' => $description,
          'path' => $patch_path,
          'source' => $this->determinePatchSource($patch_path),
        ];
      }
    }
    return $patches;
  }

  /**
   * Loads and parses patches from an external patches JSON file.
   *
   * @param string $file_path
   *   The absolute path to the patches file.
   *
   * @return array<int, array{package: string, description: string, path: string, source: string}>
   *   List of patch definitions, or empty array if file cannot be loaded.
   */
  protected function loadPatchesFromFile(string $file_path): array {
    if (!file_exists($file_path)) {
      return [];
    }
    $content = file_get_contents($file_path);
    if ($content === FALSE) {
      return [];
    }
    $patches_json = json_decode($content, TRUE);
    if (json_last_error() !== JSON_ERROR_NONE || empty($patches_json['patches'])) {
      return [];
    }
    return $this->extractPatchesFromArray($patches_json['patches']);
  }

  /**
   * Builds result items and stats from extracted patches.
   *
   * @param array<int, array{package: string, description: string, path: string, source: string}> $patches
   *   List of patch definitions.
   *
   * @return array<string, mixed>
   *   The analysis result array with results and stats.
   */
  protected function buildPatchResults(array $patches): array {
    $results = [];
    foreach ($patches as $patch) {
      $results[] = $this->createResultItem(
        'info',
        'COMPOSER_PATCH',
        $this->t('Patch applied to @package: @description', [
          '@package' => $patch['package'],
          '@description' => $patch['description'],
        ]),
        [
          'package' => $patch['package'],
          'description' => $patch['description'],
          'path' => $patch['path'],
          'source' => $patch['source'],
          'source_label' => $patch['source'] === 'external' ?
          (string) $this->t('External URL') :
          (string) $this->t('Local file'),
        ]
      );
    }

    $result = $this->createResult($results, 0, 0, 0);
    $result['stats'] = [
      'total_patches' => count($patches),
      'external_patches' => count(array_filter($patches, fn($p) => $p['source'] === 'external')),
      'local_patches' => count(array_filter($patches, fn($p) => $p['source'] === 'local')),
      'packages_patched' => count(array_unique(array_column($patches, 'package'))),
    ];

    return $result;
  }

  /**
   * Determines if a patch path is external (URL) or local (file path).
   *
   * @param string $path
   *   The patch path.
   *
   * @return string
   *   Either 'external' or 'local'.
   */
  protected function determinePatchSource(string $path): string {
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
      return 'external';
    }
    return 'local';
  }

  /**
   * Builds the composer patches content (table).
   *
   * @param array<string, mixed> $files
   *   The analysis files.
   *
   * @return array<string, mixed>
   *   Render array for the patches table.
   */
  protected function buildComposerPatchesContent(array $files): array {
    $data = $files['composer_patches'] ?? [];
    $results = $data['results'] ?? [];
    $stats = $data['stats'] ?? [];

    if ($this->hasNoPatchResults($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No composer patches are applied to this project.'),
          'info'
        ),
      ];
    }

    $content = [];

    if (!empty($stats)) {
      $content['stats'] = $this->buildPatchStatsSummary($stats);
    }

    $content['table'] = $this->buildPatchTable($results);

    return $content;
  }

  /**
   * Checks if the results indicate no patches were found.
   *
   * @param array<int, array<string, mixed>> $results
   *   The patch analysis results.
   *
   * @return bool
   *   TRUE if no patches were detected.
   */
  protected function hasNoPatchResults(array $results): bool {
    return count($results) === 1
      && isset($results[0]['code'])
      && in_array($results[0]['code'], ['NO_PATCHES', 'COMPOSER_NOT_FOUND'], TRUE);
  }

  /**
   * Builds the stats summary section for composer patches.
   *
   * @param array<string, int> $stats
   *   The patch statistics array.
   *
   * @return array<string, mixed>
   *   Render array for the stats summary.
   */
  protected function buildPatchStatsSummary(array $stats): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-stats-summary']],
      'text' => [
        '#markup' => '<p><strong>' . $this->t('Summary:') . '</strong> ' .
        $this->t('@total patches applied to @packages package(s). @external external, @local local.', [
          '@total' => $stats['total_patches'] ?? 0,
          '@packages' => $stats['packages_patched'] ?? 0,
          '@external' => $stats['external_patches'] ?? 0,
          '@local' => $stats['local_patches'] ?? 0,
        ]) . '</p>',
      ],
    ];
  }

  /**
   * Builds the patches table with headers and rows.
   *
   * @param array<int, array<string, mixed>> $results
   *   The patch analysis results.
   *
   * @return array<string, mixed>
   *   Render array for the table.
   */
  protected function buildPatchTable(array $results): array {
    $headers = [
      $this->ui->header((string) $this->t('Package')),
      $this->ui->header((string) $this->t('Description')),
      $this->ui->header((string) $this->t('Source')),
      $this->ui->header((string) $this->t('Path/URL')),
    ];

    $rows = [];
    foreach ($results as $item) {
      if (($item['code'] ?? '') !== 'COMPOSER_PATCH') {
        continue;
      }
      $rows[] = $this->buildPatchTableRow($item['details'] ?? []);
    }

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds a single table row for a patch entry.
   *
   * @param array<string, mixed> $details
   *   The patch details.
   *
   * @return array<string, mixed>
   *   Render array for the table row.
   */
  protected function buildPatchTableRow(array $details): array {
    $is_external = ($details['source'] ?? 'local') === 'external';
    $path = $details['path'] ?? '';

    $path_display = $is_external
      ? $this->formatExternalPatchPath($path)
      : '<code>' . htmlspecialchars($path) . '</code>';

    $source_display = $is_external
      ? '<span class="color-warning">' . $this->t('External URL') . '</span>'
      : '<span class="color-success">' . $this->t('Local file') . '</span>';

    return $this->ui->row([
      $this->ui->cell('<code>' . htmlspecialchars($details['package'] ?? '') . '</code>'),
      $this->ui->cell(htmlspecialchars($details['description'] ?? '')),
      $this->ui->cell($source_display),
      $this->ui->cell($path_display),
    ]);
  }

  /**
   * Formats an external patch URL as a clickable truncated link.
   *
   * @param string $path
   *   The external URL.
   *
   * @return string
   *   HTML link with truncated display text.
   */
  protected function formatExternalPatchPath(string $path): string {
    $truncated = strlen($path) > 60 ? substr($path, 0, 57) . '...' : $path;
    return '<a href="' . htmlspecialchars($path) . '" target="_blank" title="'
      . htmlspecialchars($path) . '">'
      . htmlspecialchars($truncated) . '</a>';
  }

}
