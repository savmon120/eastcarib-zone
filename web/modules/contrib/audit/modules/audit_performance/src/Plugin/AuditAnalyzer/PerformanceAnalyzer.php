<?php

declare(strict_types=1);

namespace Drupal\audit_performance\Plugin\AuditAnalyzer;

use Drupal\Core\Routing\AdminContext;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Drupal\Core\Config\Entity\ConfigEntityTypeInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\audit\StaticAnalysis\CodeContextTrait;
use Drupal\audit\StaticAnalysis\CommentStripper;
use Drupal\audit\StaticAnalysis\SuppressionMap;
use Twig\Environment;
use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Component\Serialization\Exception\InvalidDataTypeException;
use Drupal\Component\Serialization\Yaml;
use Drupal\Component\Utility\Html;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes performance configuration and cache usage in custom code.
 *
 * Also detects production configuration issues (debug code, error display,
 * Twig debug) that impact both performance and security.
 */
#[AuditAnalyzer(
  id: 'performance',
  label: new TranslatableMarkup('Performance Audit'),
  description: new TranslatableMarkup('Analyzes cache configuration, CSS/JS aggregation, cache modules, production settings (error display, Twig debug), and detects debug code and cache issues in custom code.'),
  menu_title: new TranslatableMarkup('Performance'),
  output_directory: 'performance',
  weight: 4,
)]
class PerformanceAnalyzer extends AuditAnalyzerBase {

  use CodeContextTrait;

  /**
   * Score weights for different factors.
   *
   * Priority:
   * - Production settings (20%): Error display, Twig debug
   *   - critical for security/performance
   * - System config (25%): CSS/JS aggregation, page cache
   *   - critical for performance
   * - Cache modules (15%): Important but can be compensated
   * - Code issues (20%): Debug code + cache issues in custom code
   * - Performance patterns (20%): N+1 queries, saves in
   *   loops, S3/remote issues.
   */
  protected const SCORE_WEIGHTS = [
    'production_settings' => 20,
    'system_config' => 25,
    'cache_modules' => 15,
    'code_issues' => 20,
    'performance_patterns' => 20,
  ];

  /**
   * Default recommended cache max-age in seconds (6 hours).
   */
  protected const DEFAULT_RECOMMENDED_CACHE_MAX_AGE = 21600;

  /**
   * Patterns that indicate cache problems in PHP code.
   *
   * Organized by category for better understanding of cache anti-patterns.
   */
  protected const CACHE_PROBLEM_PATTERNS = [
    // ==========================================================================
    // CRITICAL: Cache completely disabled
    // ==========================================================================
    'max_age_zero' => [
      // 'max-age' => 0 anywhere in the '#cache' array, also after other keys
      // whose values are arrays one level deep (e.g. 'contexts' => ['user']).
      'pattern' => '/[\'"]#cache[\'"]\s*=>\s*\[(?:[^\[\]]|\[[^\[\]]*\])*?[\'"]max-age[\'"]\s*=>\s*0\s*[,\]]/',
      'severity' => 'error',
      'notice_on_admin_routes' => TRUE,
      'code' => 'CACHE_MAX_AGE_ZERO',
    ],
    'cache_disable_assignment' => [
      'pattern' => '/\[\s*[\'"]#cache[\'"]\s*\]\s*\[\s*[\'"]max-age[\'"]\s*\]\s*=\s*0\s*;/',
      'severity' => 'error',
      'notice_on_admin_routes' => TRUE,
      'code' => 'CACHE_DISABLED_ASSIGNMENT',
    ],
    'kill_switch' => [
      'pattern' => '/page_cache_kill_switch[\'"]?\s*\)\s*->\s*trigger\s*\(/',
      'severity' => 'error',
      'code' => 'PAGE_CACHE_KILL_SWITCH',
    ],
    'nocachepreview' => [
      'pattern' => '/[\'"]#cache[\'"]\s*=>\s*\[\s*[\'"]max-age[\'"]\s*=>\s*0.*?(?:preview|draft|unpublished)/i',
      'severity' => 'warning',
      'code' => 'CACHE_DISABLED_PREVIEW',
    ],

    // ==========================================================================
    // WARNING: Generic cache tags (cause over-invalidation)
    // ==========================================================================
    'generic_node_list_tag' => [
      'pattern' => '/[\'"]tags[\'"]\s*=>\s*\[(?:[^\]]*,)?\s*[\'"]node_list[\'"]\s*(?:,|\])/',
      'severity' => 'warning',
      'code' => 'GENERIC_NODE_LIST_TAG',
    ],
    'generic_taxonomy_list_tag' => [
      'pattern' => '/[\'"]tags[\'"]\s*=>\s*\[(?:[^\]]*,)?\s*[\'"]taxonomy_term_list[\'"]\s*(?:,|\])/',
      'severity' => 'warning',
      'code' => 'GENERIC_TAXONOMY_LIST_TAG',
    ],
    'generic_user_list_tag' => [
      'pattern' => '/[\'"]tags[\'"]\s*=>\s*\[(?:[^\]]*,)?\s*[\'"]user_list[\'"]\s*(?:,|\])/',
      'severity' => 'warning',
      'code' => 'GENERIC_USER_LIST_TAG',
    ],
    'generic_config_tag' => [
      'pattern' => '/[\'"]tags[\'"]\s*=>\s*\[(?:[^\]]*,)?\s*[\'"]config[\'"]\s*(?:,|\])/',
      'severity' => 'warning',
      'code' => 'GENERIC_CONFIG_TAG',
    ],
    'rendered_tag' => [
      'pattern' => '/[\'"]tags[\'"]\s*=>\s*\[(?:[^\]]*,)?\s*[\'"]rendered[\'"]\s*(?:,|\])/',
      'severity' => 'error',
      'code' => 'RENDERED_TAG_USED',
    ],

    // ==========================================================================
    // WARNING: Missing cache metadata
    // ==========================================================================
    'permanent_no_tags' => [
      'pattern' => '/[\'"]#cache[\'"]\s*=>\s*\[\s*[\'"]max-age[\'"]\s*=>\s*(?:Cache::PERMANENT|-1)\s*\]/',
      'severity' => 'warning',
      'code' => 'PERMANENT_CACHE_NO_TAGS',
    ],
    // Dynamic data without proper handling.
    'time_function_in_render' => [
      'pattern' => '/(?:date|time|strtotime|DateTime|now)\s*\([^)]*\).*?[\'"]#markup[\'"]/',
      'severity' => 'warning',
      'code' => 'TIME_IN_RENDER',
    ],
    'request_in_render' => [
      'pattern' => '/(?:\\\\Drupal::request\(\)|->getRequest\(\)).*?(?:[\'"]#markup[\'"]|[\'"]#cache[\'"])/s',
      'severity' => 'warning',
      'code' => 'REQUEST_DATA_IN_RENDER',
    ],
    'session_in_render' => [
      'pattern' => '/\$_SESSION|->getSession\(\).*?[\'"]#(?:markup|cache)[\'"]/',
      'severity' => 'warning',
      'code' => 'SESSION_DATA_IN_RENDER',
    ],

    // ==========================================================================
    // NOTICE: Patterns that need manual review
    // ==========================================================================
    'cache_set_permanent' => [
      'pattern' => '/->set\s*\([^)]+,\s*Cache::PERMANENT\s*[,\)]/',
      'severity' => 'notice',
      'code' => 'CACHE_PERMANENT',
    ],
    'entity_query_no_tag' => [
      'pattern' => '/entityQuery\s*\(\s*[\'"](\w+)[\'"]\s*\)(?:(?!addTag|cache).)*?->execute\s*\(\s*\)/',
      'severity' => 'notice',
      'code' => 'ENTITY_QUERY_NO_CACHE_TAG',
    ],
    'markup_only' => [
      // String literals and t() of a literal vary only by the cache contexts
      // the renderer always adds (language, theme, permissions).
      'pattern' => '/return\s*\[\s*[\'"]#markup[\'"]\s*=>\s*+(?!(?:\$this->)?t\(\s*[\'"][^\'"]*[\'"]\s*\)\s*\]|[\'"][^\'"]*[\'"]\s*\])[^,\]]+\s*\]\s*;/',
      'severity' => 'notice',
      'code' => 'MARKUP_WITHOUT_CACHE',
      'requires_no_cache_in_class' => TRUE,
    ],

    // ==========================================================================
    // WARNING: Improper cache bubbling
    // ==========================================================================
    'render_without_bubble' => [
      'pattern' => '/(?:node_view|entity_view|block_view)_alter.*?\$build\s*\[[\'"][^#]/',
      'severity' => 'notice',
      'code' => 'ALTER_WITHOUT_CACHE_BUBBLE',
    ],

    // ==========================================================================
    // WARNING: Known bad practices
    // ==========================================================================
    'drupal_static_reset_cache' => [
      'pattern' => '/drupal_static_reset\s*\(\s*\)/',
      'severity' => 'warning',
      'code' => 'DRUPAL_STATIC_RESET_ALL',
    ],
    'cache_clear_all' => [
      'pattern' => '/\\\\Drupal::cache\(\)->deleteAll\(\)|cache_clear_all\s*\(/',
      'severity' => 'error',
      'code' => 'CACHE_CLEAR_ALL',
    ],
  ];

  /**
   * Patterns that indicate cache problems in Twig templates.
   */
  protected const TWIG_CACHE_PATTERNS = [
    'twig_cache_zero' => [
      'pattern' => '/\{\%\s*set\s+.*#cache.*max-age.*0/',
      'severity' => 'error',
      'code' => 'TWIG_CACHE_ZERO',
    ],
    'twig_raw_user_input' => [
      'pattern' => '/\{\{\s*(?:raw|content)\s*\}\}.*?(?:user|input|form)/i',
      'severity' => 'notice',
      'code' => 'TWIG_RAW_POSSIBLE_USER',
    ],
  ];

  /**
   * Debug code patterns that should not be in production.
   *
   * These functions expose internal data, slow down execution,
   * and indicate code that was not properly reviewed before deployment.
   */
  protected const DEBUG_CODE_PATTERNS = [
    // ==========================================================================
    // CRITICAL: Devel module debug functions
    // ==========================================================================
    'dpm' => [
      'pattern' => '/\bdpm\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_DPM',
    ],
    'dsm' => [
      'pattern' => '/\bdsm\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_DSM',
    ],
    'dvm' => [
      'pattern' => '/\bdvm\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_DVM',
    ],
    'dpr' => [
      'pattern' => '/\bdpr\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_DPR',
    ],
    'dpq' => [
      'pattern' => '/\bdpq\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_DPQ',
    ],
    'dargs' => [
      'pattern' => '/\bdargs\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_DARGS',
    ],
    'ddebug_backtrace' => [
      'pattern' => '/\bddebug_backtrace\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_DDEBUG_BACKTRACE',
    ],
    'kpr' => [
      'pattern' => '/\bkpr\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_KPR',
    ],

    // ==========================================================================
    // CRITICAL: Kint debug functions
    // ==========================================================================
    'kint' => [
      'pattern' => '/\bkint\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_KINT',
    ],
    'ksm' => [
      'pattern' => '/\bksm\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_KSM',
    ],
    'd_function' => [
      'pattern' => '/\b[Kk]int::[dDs]\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_KINT_STATIC',
    ],

    // ==========================================================================
    // CRITICAL: Symfony VarDumper / dd()
    // ==========================================================================
    'dd' => [
      'pattern' => '/\bdd\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_DD',
    ],
    'dump' => [
      'pattern' => '/\bdump\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_DUMP',
    ],

    // ==========================================================================
    // WARNING: PHP native debug functions
    // ==========================================================================
    'var_dump' => [
      'pattern' => '/\bvar_dump\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_VAR_DUMP',
    ],
    'print_r' => [
      'pattern' => '/\bprint_r\s*\([^,)]+\s*\)/',
      'severity' => 'error',
      'code' => 'DEBUG_PRINT_R',
    ],
    'var_export_echo' => [
      'pattern' => '/(?:echo|print)\s+var_export\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_VAR_EXPORT_ECHO',
    ],
    'debug_print_backtrace' => [
      'pattern' => '/\bdebug_print_backtrace\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_PRINT_BACKTRACE',
    ],
    'debug_backtrace_echo' => [
      'pattern' => '/(?:print_r|var_dump|var_export)\s*\(\s*debug_backtrace\s*\(/',
      'severity' => 'error',
      'code' => 'DEBUG_BACKTRACE_OUTPUT',
    ],

    // ==========================================================================
    // NOTICE: Patterns that might be intentional but should be reviewed
    // ==========================================================================
    'error_log_variable' => [
      'pattern' => '/error_log\s*\(\s*(?:print_r|var_export)\s*\(/',
      'severity' => 'notice',
      'code' => 'DEBUG_ERROR_LOG_DUMP',
    ],
  ];

  /**
   * Debug patterns for Twig templates.
   */
  protected const TWIG_DEBUG_PATTERNS = [
    'twig_dump' => [
      'pattern' => '/\{\{\s*dump\s*\(/',
      'severity' => 'error',
      'code' => 'TWIG_DEBUG_DUMP',
    ],
    'twig_kint' => [
      'pattern' => '/\{\{\s*kint\s*\(/',
      'severity' => 'error',
      'code' => 'TWIG_DEBUG_KINT',
    ],
    'twig_devel_dump' => [
      'pattern' => '/\{\{\s*devel_dump\s*\(/',
      'severity' => 'error',
      'code' => 'TWIG_DEBUG_DEVEL',
    ],
    'twig_print_var' => [
      'pattern' => '/\{\{\s*_context\s*\}\}/',
      'severity' => 'warning',
      'code' => 'TWIG_DEBUG_CONTEXT',
    ],
    'twig_debug_comment' => [
      'pattern' => '/\{\#\s*debug/',
      // Looks for "{# debug" comments, so it runs on the raw content.
      'matches_comments' => TRUE,
      'severity' => 'warning',
      'code' => 'TWIG_DEBUG_CONTEXT',
    ],
  ];

  /**
   * Drupal performance anti-patterns that require context analysis.
   *
   * These patterns detect common performance issues in Drupal code that
   * cause N+1 queries, unnecessary database hits, S3/remote file problems,
   * and other performance bottlenecks.
   *
   * Note: Some patterns like N+1 queries and saves in loops require
   * multi-line context analysis and are handled by dedicated methods.
   */
  protected const DRUPAL_PERF_PATTERNS = [
    // ========================================================================
    // CRITICAL: N+1 Query Patterns (detected via context analysis)
    // ========================================================================
    'n1_load' => [
      'pattern' => '/->load\s*\(/',
      'requires_loop_context' => TRUE,
      'severity' => 'error',
      'code' => 'N1_ENTITY_LOAD',
    ],
    'n1_referenced_entities' => [
      'pattern' => '/->referencedEntities\s*\(\s*\)/',
      'requires_loop_context' => TRUE,
      // A loop over field definitions runs once per field of a bundle, not
      // once per entity: each call is a single loadMultiple().
      'skip_field_definition_loop' => TRUE,
      'severity' => 'error',
      'code' => 'N1_REFERENCED_ENTITIES',
    ],

    // ========================================================================
    // HIGH: Missing Range/Limit on Queries
    // ========================================================================
    'query_no_range' => [
      'pattern' => '/(?:entityQuery|getQuery)\s*\([^)]*\)/',
      'requires_no_range' => TRUE,
      'severity' => 'warning',
      'code' => 'QUERY_NO_RANGE',
    ],
    'db_select_no_limit' => [
      'pattern' => '/(?:\\\\Drupal::database\(\)|->database\(\))->select\s*\(/',
      'requires_no_range' => TRUE,
      'severity' => 'warning',
      'code' => 'DB_SELECT_NO_LIMIT',
    ],

    // ========================================================================
    // HIGH: Missing Access Check (Drupal 10 Requirement)
    // ========================================================================
    'missing_access_check' => [
      'pattern' => '/(?:entityQuery|getQuery)\s*\([^)]*\)/',
      'requires_no_access_check' => TRUE,
      'severity' => 'error',
      'code' => 'MISSING_ACCESS_CHECK',
    ],

    // ========================================================================
    // HIGH: Entity Save in Loop
    // ========================================================================
    'save_in_loop' => [
      'pattern' => '/->save\s*\(\s*\)/',
      'requires_loop_context' => TRUE,
      'skip_config_save' => TRUE,
      'severity' => 'warning',
      'code' => 'SAVE_IN_LOOP',
    ],

    // ========================================================================
    // S3/Remote File Operations (only reported when s3fs module is enabled)
    // ========================================================================
    'getimagesize_remote' => [
      'pattern' => '/getimagesize\s*\(\s*\$/',
      'severity' => 'warning',
      'code' => 'GETIMAGESIZE_REMOTE',
      'requires_s3' => TRUE,
    ],
    'file_get_contents_variable' => [
      'pattern' => '/file_get_contents\s*\(\s*\$/',
      'severity' => 'notice',
      'code' => 'FILE_GET_CONTENTS_VARIABLE',
      'requires_s3' => TRUE,
    ],
    'realpath_usage' => [
      'pattern' => '/(?:->realpath\s*\(\s*\)|\\\\realpath\s*\(|\brealpath\s*\()/',
      'severity' => 'warning',
      'code' => 'REALPATH_USAGE',
      'requires_s3' => TRUE,
    ],

    // ========================================================================
    // MEDIUM: Static Service Calls in Loops
    // ========================================================================
    'static_service_in_loop' => [
      'pattern' => '/\\\\Drupal::(service|entityTypeManager|currentUser|database|cache)\s*\(/',
      'requires_loop_context' => TRUE,
      'skip_loop_dependent_argument' => TRUE,
      'severity' => 'notice',
      'code' => 'STATIC_SERVICE_IN_LOOP',
    ],

    // ========================================================================
    // HIGH: Queries in Preprocess/Render Hooks
    // ========================================================================
    'query_in_preprocess' => [
      'pattern' => '/function\s+(?:template_)?(?:\w+)_preprocess_/',
      'requires_query_in_body' => TRUE,
      'severity' => 'notice',
      'code' => 'QUERY_IN_PREPROCESS',
    ],
    'query_in_page_attachments' => [
      'pattern' => '/function\s+\w+_page_attachments/',
      'requires_query_in_body' => TRUE,
      'severity' => 'warning',
      'code' => 'QUERY_IN_PAGE_ATTACHMENTS',
    ],

    // ========================================================================
    // MEDIUM: Deprecated D7 Functions
    // ========================================================================
    'deprecated_node_load' => [
      'pattern' => '/\bnode_load\s*\(/',
      'severity' => 'warning',
      'code' => 'DEPRECATED_NODE_LOAD',
    ],
    'deprecated_user_load' => [
      'pattern' => '/\buser_load\s*\(/',
      'severity' => 'warning',
      'code' => 'DEPRECATED_USER_LOAD',
    ],
    'deprecated_entity_load' => [
      'pattern' => '/\bentity_load\s*\(/',
      'severity' => 'warning',
      'code' => 'DEPRECATED_ENTITY_LOAD',
    ],
    'deprecated_db_query' => [
      'pattern' => '/\bdb_query\s*\(/',
      'severity' => 'warning',
      'code' => 'DEPRECATED_DB_QUERY',
    ],
    'deprecated_db_select' => [
      'pattern' => '/\bdb_select\s*\(/',
      'severity' => 'warning',
      'code' => 'DEPRECATED_DB_SELECT',
    ],

    // ========================================================================
    // HIGH: loadByProperties (Ignores Access Check)
    // ========================================================================
    'load_by_properties' => [
      'pattern' => '/->loadByProperties\s*\(/',
      'requires_query_access' => TRUE,
      'requires_user_facing_context' => TRUE,
      'severity' => 'warning',
      'code' => 'LOAD_BY_PROPERTIES',
    ],

    // ========================================================================
    // File Operations (only reported when s3fs module is enabled)
    // ========================================================================
    'fopen_variable' => [
      'pattern' => '/\bfopen\s*\(\s*\$/',
      'severity' => 'notice',
      'code' => 'FOPEN_VARIABLE',
      'requires_s3' => TRUE,
    ],
    'is_file_variable' => [
      'pattern' => '/\bis_file\s*\(\s*\$/',
      'severity' => 'notice',
      'code' => 'IS_FILE_VARIABLE',
      'requires_s3' => TRUE,
    ],

    // ========================================================================
    // Deprecated APIs, global state and broad cache contexts (static).
    // ========================================================================
    'deprecated_asset_lib' => [
      'pattern' => '/\b(?:drupal_add_js|drupal_add_css)\s*\(/',
      'severity' => 'warning',
      'code' => 'DEPRECATED_ASSET_LIB',
    ],
    'php_static_instead_drupal' => [
      'pattern' => '/\bstatic\s+\$\w+\s*=\s*NULL\b/',
      'severity' => 'notice',
      'code' => 'PHP_STATIC_NULL',
    ],
    'kernel_events_request_response' => [
      'pattern' => '/KernelEvents::(?:REQUEST|RESPONSE)\b/',
      'severity' => 'notice',
      'code' => 'KERNEL_REQUEST_RESPONSE_SUBSCRIBER',
    ],
    'logger_in_loop' => [
      'pattern' => '/->(?:info|warning|notice|debug|alert|critical|emergency)\s*\(/',
      'requires_loop_context' => TRUE,
      'severity' => 'notice',
      'code' => 'LOGGER_IN_LOOP',
    ],
    'load_multiple_all' => [
      'pattern' => '/->loadMultiple\s*\(\s*\)/',
      'requires_content_entity_storage' => TRUE,
      'severity' => 'warning',
      'code' => 'LOAD_MULTIPLE_ALL',
    ],
    'load_multiple_in_loop' => [
      'pattern' => '/->loadMultiple\s*\(/',
      'requires_loop_context' => TRUE,
      'severity' => 'warning',
      'code' => 'N1_LOAD_MULTIPLE',
    ],
    'user_cache_context_broad' => [
      'pattern' => '/->addCacheContexts\s*\(\s*\[[^\]]*[\'"]user[\'"]\s*\]/',
      'severity' => 'notice',
      'code' => 'USER_CACHE_CONTEXT_BROAD',
    ],
  ];

  /**
   * Views cache configuration issues in YAML files.
   */
  protected const VIEWS_CACHE_PATTERNS = [
    'views_no_cache' => [
      'pattern' => '/cache:\s*\n\s*type:\s*[\'"]?none[\'"]?/',
      'severity' => 'warning',
      'code' => 'VIEWS_NO_CACHE',
    ],
  ];

  /**
   * The translated pattern texts, built on first use.
   *
   * @var array<string, array{message: string, recommendation: string}>|null
   */
  private ?array $patternTexts = NULL;

  /**
   * The Twig environment service.
   *
   * @var \Twig\Environment|null
   */
  protected ?Environment $twig = NULL;

  /**
   * The event dispatcher, used to find Entity API query access subscribers.
   */
  protected ?EventDispatcherInterface $eventDispatcher = NULL;

  /**
   * The route provider, used to find the routes of a controller.
   */
  protected ?RouteProviderInterface $routeProvider = NULL;

  /**
   * The admin context, used to tell administration routes.
   */
  protected ?AdminContext $adminContext = NULL;

  /**
   * Whether each controller class only serves administration routes.
   *
   * @var array<string, bool>|null
   */
  protected ?array $adminControllers = NULL;

  /**
   * Entity types with query access rules on this site, once computed.
   *
   * @var array<int, string>|null
   */
  protected ?array $queryAccessEntityTypes = NULL;

  /**
   * The application root path.
   *
   * @var string
   */
  protected string $appRoot;

  /**
   * The site path, such as sites/default.
   */
  protected ?string $sitePath = NULL;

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
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->eventDispatcher = $container->get('event_dispatcher');
    $instance->routeProvider = $container->get('router.route_provider');
    $instance->adminContext = $container->get('router.admin_context');
    $instance->twig = $container->get('twig');
    $appRoot = $container->getParameter('app.root');
    assert(is_string($appRoot));
    $instance->appRoot = $appRoot;
    $sitePath = $container->getParameter('site.path');
    $instance->sitePath = is_string($sitePath) ? $sitePath : NULL;
    return $instance;
  }

  /**
   * Gets the cache modules to check by user type.
   *
   * These are reminder checks - the actual recommendations
   * are in audit_modules.
   *
   * @return array<string, array<string, array{label: string, description: string, required: bool}>>
   *   Module info keyed by user type and module machine name.
   */
  protected function getCacheModules(): array {
    $page_cache = [
      'label' => (string) $this->t('Internal Page Cache'),
      'description' => (string) $this->t('Caches pages for anonymous users'),
    ];
    $dynamic_page_cache = [
      'label' => (string) $this->t('Internal Dynamic Page Cache'),
      'description' => (string) $this->t('Caches pages with placeholders for dynamic content'),
    ];
    $big_pipe = [
      'label' => (string) $this->t('BigPipe'),
      'description' => (string) $this->t('Streams page content for faster perceived performance'),
    ];
    $big_pipe_sessionless = [
      'label' => (string) $this->t('BigPipe Sessionless'),
      'description' => (string) $this->t('BigPipe for anonymous users without sessions'),
    ];
    return [
      'anonymous' => [
        'page_cache' => $page_cache + ['required' => TRUE],
        'dynamic_page_cache' => $dynamic_page_cache + ['required' => TRUE],
        'big_pipe' => $big_pipe + ['required' => FALSE],
        'big_pipe_sessionless' => $big_pipe_sessionless + ['required' => FALSE],
      ],
      'registered' => [
        'dynamic_page_cache' => $dynamic_page_cache + ['required' => TRUE],
        'big_pipe' => $big_pipe + ['required' => TRUE],
      ],
      'mixed' => [
        'page_cache' => $page_cache + ['required' => TRUE],
        'dynamic_page_cache' => $dynamic_page_cache + ['required' => TRUE],
        'big_pipe' => $big_pipe + ['required' => TRUE],
        'big_pipe_sessionless' => $big_pipe_sessionless + ['required' => FALSE],
      ],
    ];
  }

  /**
   * Gets the translated message and recommendation of each code pattern.
   *
   * The pattern constants hold the regular expressions and codes; their
   * user-facing texts live here so they can be translated.
   *
   * @return array<string, array{message: string, recommendation: string}>
   *   The texts, keyed by pattern ID.
   */
  protected function getPatternTexts(): array {
    return $this->patternTexts ??= [
      'max_age_zero' => [
        'message' => (string) $this->t('Cache max-age set to 0 disables caching completely'),
        'recommendation' => (string) $this->t('Use lazy_builder for dynamic parts instead of disabling cache entirely'),
      ],
      'cache_disable_assignment' => [
        'message' => (string) $this->t('Cache disabled via direct assignment'),
        'recommendation' => (string) $this->t('Avoid disabling cache; use cache contexts or lazy_builder instead'),
      ],
      'kill_switch' => [
        'message' => (string) $this->t('Page cache kill switch triggered - disables page caching for entire request'),
        'recommendation' => (string) $this->t('Use cache contexts or placeholders instead of kill switch'),
      ],
      'nocachepreview' => [
        'message' => (string) $this->t('Cache disabled for preview/draft - verify this is intentional'),
        'recommendation' => (string) $this->t('Consider using cache contexts for preview mode instead'),
      ],
      'generic_node_list_tag' => [
        'message' => (string) $this->t('Using generic "node_list" tag invalidates cache for ALL node changes'),
        'recommendation' => (string) $this->t('Use "node_list:{bundle}" (e.g., "node_list:article") for targeted invalidation'),
      ],
      'generic_taxonomy_list_tag' => [
        'message' => (string) $this->t('Using generic "taxonomy_term_list" tag invalidates cache for ALL term changes'),
        'recommendation' => (string) $this->t('Use "taxonomy_term_list:{vocabulary}" for targeted invalidation'),
      ],
      'generic_user_list_tag' => [
        'message' => (string) $this->t('Using generic "user_list" tag invalidates cache on ANY user change'),
        'recommendation' => (string) $this->t('Consider more specific tags or cache contexts'),
      ],
      'generic_config_tag' => [
        'message' => (string) $this->t('Using generic "config" tag invalidates on ANY config change'),
        'recommendation' => (string) $this->t('Use specific config tag like "config:system.site"'),
      ],
      'rendered_tag' => [
        'message' => (string) $this->t('Using "rendered" tag causes invalidation on almost every cache clear'),
        'recommendation' => (string) $this->t('Use specific entity or config tags instead of "rendered"'),
      ],
      'permanent_no_tags' => [
        'message' => (string) $this->t('Permanent cache without tags - content may become stale'),
        'recommendation' => (string) $this->t('Add appropriate cache tags for invalidation'),
      ],
      'time_function_in_render' => [
        'message' => (string) $this->t('Time/date function near render array - may cause stale cached content'),
        'recommendation' => (string) $this->t('Use #lazy_builder for dynamic time display'),
      ],
      'request_in_render' => [
        'message' => (string) $this->t('Request data used near render array without proper cache handling'),
        'recommendation' => (string) $this->t('Add appropriate cache contexts (url, session, etc.)'),
      ],
      'session_in_render' => [
        'message' => (string) $this->t('Session data used in render without proper cache handling'),
        'recommendation' => (string) $this->t('Use "session" cache context or #lazy_builder'),
      ],
      'cache_set_permanent' => [
        'message' => (string) $this->t('Using Cache::PERMANENT - ensure cache tags are properly set'),
        'recommendation' => (string) $this->t('Verify that cache tags are provided for proper invalidation'),
      ],
      'entity_query_no_tag' => [
        'message' => (string) $this->t('EntityQuery result may need cache tag for list invalidation'),
        'recommendation' => (string) $this->t('Add "{entity_type}_list" or "{entity_type}_list:{bundle}" cache tag to render array'),
      ],
      'markup_only' => [
        'message' => (string) $this->t('Render array with only #markup - missing cache metadata'),
        'recommendation' => (string) $this->t('Add #cache with appropriate tags, contexts, and max-age. Note: if this render array is a sub-element of a larger render array that already has #cache metadata, cache will bubble up correctly and this warning can be ignored.'),
      ],
      'render_without_bubble' => [
        'message' => (string) $this->t('Alter hook modifying build array - verify cache metadata is bubbled'),
        'recommendation' => (string) $this->t('Use CacheableMetadata::createFromRenderArray()->merge()->applyTo()'),
      ],
      'drupal_static_reset_cache' => [
        'message' => (string) $this->t('Resetting all static caches can cause performance issues'),
        'recommendation' => (string) $this->t('Reset only specific static caches by providing the function name'),
      ],
      'cache_clear_all' => [
        'message' => (string) $this->t('Clearing all cache programmatically is very expensive'),
        'recommendation' => (string) $this->t('Use Cache::invalidateTags() for targeted invalidation'),
      ],
      'twig_cache_zero' => [
        'message' => (string) $this->t('Cache max-age 0 in Twig template'),
        'recommendation' => (string) $this->t('Avoid disabling cache in templates; handle dynamic content in preprocess'),
      ],
      'twig_raw_user_input' => [
        'message' => (string) $this->t('Possible user input rendered - verify cache contexts'),
        'recommendation' => (string) $this->t('Ensure user-specific content has proper cache contexts in preprocess'),
      ],
      'dpm' => [
        'message' => (string) $this->t('dpm() debug function found - Devel module debug output'),
        'recommendation' => (string) $this->t('Remove dpm() calls before deploying to production'),
      ],
      'dsm' => [
        'message' => (string) $this->t('dsm() debug function found - Devel module debug output'),
        'recommendation' => (string) $this->t('Remove dsm() calls before deploying to production'),
      ],
      'dvm' => [
        'message' => (string) $this->t('dvm() debug function found - Devel module variable dump'),
        'recommendation' => (string) $this->t('Remove dvm() calls before deploying to production'),
      ],
      'dpr' => [
        'message' => (string) $this->t('dpr() debug function found - Devel module print_r output'),
        'recommendation' => (string) $this->t('Remove dpr() calls before deploying to production'),
      ],
      'dpq' => [
        'message' => (string) $this->t('dpq() debug function found - Devel module query debug'),
        'recommendation' => (string) $this->t('Remove dpq() calls before deploying to production'),
      ],
      'dargs' => [
        'message' => (string) $this->t('dargs() debug function found - Devel module arguments dump'),
        'recommendation' => (string) $this->t('Remove dargs() calls before deploying to production'),
      ],
      'ddebug_backtrace' => [
        'message' => (string) $this->t('ddebug_backtrace() found - Devel module backtrace output'),
        'recommendation' => (string) $this->t('Remove ddebug_backtrace() calls before deploying to production'),
      ],
      'kpr' => [
        'message' => (string) $this->t('kpr() debug function found - Devel Kint print_r output'),
        'recommendation' => (string) $this->t('Remove kpr() calls before deploying to production'),
      ],
      'kint' => [
        'message' => (string) $this->t('kint() debug function found - Kint debugger output'),
        'recommendation' => (string) $this->t('Remove kint() calls before deploying to production'),
      ],
      'ksm' => [
        'message' => (string) $this->t('ksm() debug function found - Kint status message'),
        'recommendation' => (string) $this->t('Remove ksm() calls before deploying to production'),
      ],
      'd_function' => [
        'message' => (string) $this->t('Kint::d() or Kint::s() debug function found'),
        'recommendation' => (string) $this->t('Remove Kint static calls before deploying to production'),
      ],
      'dd' => [
        'message' => (string) $this->t('dd() (dump and die) found - stops execution and dumps variables'),
        'recommendation' => (string) $this->t('Remove dd() calls before deploying to production'),
      ],
      'dump' => [
        'message' => (string) $this->t('dump() function found - Symfony VarDumper output'),
        'recommendation' => (string) $this->t('Remove dump() calls before deploying to production'),
      ],
      'var_dump' => [
        'message' => (string) $this->t('var_dump() found - outputs raw variable data to browser'),
        'recommendation' => (string) $this->t('Remove var_dump() calls; use proper logging instead'),
      ],
      'print_r' => [
        'message' => (string) $this->t('print_r() without return flag found - outputs to browser'),
        'recommendation' => (string) $this->t('Remove print_r() calls or use with TRUE as second parameter for logging'),
      ],
      'var_export_echo' => [
        'message' => (string) $this->t('var_export() with echo/print found - outputs to browser'),
        'recommendation' => (string) $this->t('Remove debug output; use proper logging instead'),
      ],
      'debug_print_backtrace' => [
        'message' => (string) $this->t('debug_print_backtrace() found - outputs call stack to browser'),
        'recommendation' => (string) $this->t('Remove debug_print_backtrace() calls before deploying'),
      ],
      'debug_backtrace_echo' => [
        'message' => (string) $this->t('debug_backtrace() output found - exposes call stack'),
        'recommendation' => (string) $this->t('Remove backtrace debug output before deploying'),
      ],
      'error_log_variable' => [
        'message' => (string) $this->t('error_log() with variable dump found - verify this is intentional'),
        'recommendation' => (string) $this->t('Consider using Drupal logger service instead of error_log()'),
      ],
      'twig_dump' => [
        'message' => (string) $this->t('dump() in Twig template - debug output visible to users'),
        'recommendation' => (string) $this->t('Remove {{ dump() }} from templates before deploying to production'),
      ],
      'twig_kint' => [
        'message' => (string) $this->t('kint() in Twig template - debug output visible to users'),
        'recommendation' => (string) $this->t('Remove {{ kint() }} from templates before deploying to production'),
      ],
      'twig_devel_dump' => [
        'message' => (string) $this->t('devel_dump() in Twig template - debug output visible to users'),
        'recommendation' => (string) $this->t('Remove {{ devel_dump() }} from templates before deploying to production'),
      ],
      'twig_print_var' => [
        'message' => (string) $this->t('Debug comment or _context dump in Twig template'),
        'recommendation' => (string) $this->t('Remove debug comments and _context output before deploying'),
      ],
      'twig_debug_comment' => [
        'message' => (string) $this->t('Debug comment or _context dump in Twig template'),
        'recommendation' => (string) $this->t('Remove debug comments and _context output before deploying'),
      ],
      'n1_load' => [
        'message' => (string) $this->t('Entity load() inside a loop causes N+1 queries'),
        'recommendation' => (string) $this->t('Use loadMultiple() before the loop to load all entities at once'),
      ],
      'n1_referenced_entities' => [
        'message' => (string) $this->t('referencedEntities() inside a loop causes N+1 queries'),
        'recommendation' => (string) $this->t('Pre-load referenced entities using EntityRepository or custom query'),
      ],
      'query_no_range' => [
        'message' => (string) $this->t('EntityQuery without range() may load unlimited results'),
        'recommendation' => (string) $this->t('Add ->range(0, 50) or appropriate limit to prevent memory issues'),
      ],
      'db_select_no_limit' => [
        'message' => (string) $this->t('Database select without range/limit may return unlimited rows'),
        'recommendation' => (string) $this->t('Add ->range() or ->limit() to constrain result set'),
      ],
      'missing_access_check' => [
        'message' => (string) $this->t('EntityQuery without accessCheck() - Drupal 10 requires explicit access check'),
        'recommendation' => (string) $this->t('Add ->accessCheck(TRUE) or ->accessCheck(FALSE) with security justification'),
      ],
      'save_in_loop' => [
        'message' => (string) $this->t('Entity save() inside a loop - each save triggers hooks and cache invalidation'),
        'recommendation' => (string) $this->t('Consider using batch operations or queue workers for bulk saves'),
      ],
      'getimagesize_remote' => [
        'message' => (string) $this->t('getimagesize() with variable may cause slow S3/remote file access'),
        'recommendation' => (string) $this->t('Use file_exists() first, cache dimensions, or use Drupal image styles'),
      ],
      'file_get_contents_variable' => [
        'message' => (string) $this->t('file_get_contents() with variable URI may be slow for S3/remote files'),
        'recommendation' => (string) $this->t('For remote files, use Guzzle HTTP client with proper timeouts and caching'),
      ],
      'realpath_usage' => [
        'message' => (string) $this->t('realpath() fails silently with S3 and other stream wrappers'),
        'recommendation' => (string) $this->t('Use FileSystem::realpath() or avoid realpath with stream wrappers'),
      ],
      'static_service_in_loop' => [
        'message' => (string) $this->t('Static service call inside loop - minor overhead but bad practice'),
        'recommendation' => (string) $this->t('Move \\Drupal:: calls outside loop or use dependency injection. Note: in .module files, \\Drupal:: static calls are the standard pattern since dependency injection is not available.'),
      ],
      'query_in_preprocess' => [
        'message' => (string) $this->t('Database query in preprocess hook'),
        'recommendation' => (string) $this->t('Consider moving queries to controller/service layer and pass data via render arrays. Note: entity-specific preprocess hooks (e.g. template_preprocess_node) only run when that entity renders, not on every page. This is acceptable for entity display logic.'),
      ],
      'query_in_page_attachments' => [
        'message' => (string) $this->t('Database query in page_attachments runs on every page load'),
        'recommendation' => (string) $this->t('Cache results or move logic to a dedicated service with proper caching'),
      ],
      'deprecated_node_load' => [
        'message' => (string) $this->t('node_load() is deprecated since Drupal 8'),
        'recommendation' => (string) $this->t('Use \\Drupal::entityTypeManager()->getStorage("node")->load($nid)'),
      ],
      'deprecated_user_load' => [
        'message' => (string) $this->t('user_load() is deprecated since Drupal 8'),
        'recommendation' => (string) $this->t('Use \\Drupal::entityTypeManager()->getStorage("user")->load($uid)'),
      ],
      'deprecated_entity_load' => [
        'message' => (string) $this->t('entity_load() is deprecated since Drupal 8'),
        'recommendation' => (string) $this->t('Use \\Drupal::entityTypeManager()->getStorage($type)->load($id)'),
      ],
      'deprecated_db_query' => [
        'message' => (string) $this->t('db_query() is deprecated since Drupal 8'),
        'recommendation' => (string) $this->t('Use \\Drupal::database()->query() or entityQuery for entities'),
      ],
      'deprecated_db_select' => [
        'message' => (string) $this->t('db_select() is deprecated since Drupal 8'),
        'recommendation' => (string) $this->t('Use \\Drupal::database()->select() with dependency injection'),
      ],
      'load_by_properties' => [
        'message' => (string) $this->t('loadByProperties() skips the query access rules that this site applies to this entity type (for example node grants)'),
        'recommendation' => (string) $this->t('Use an entity query with ->accessCheck(TRUE) when the results are shown to users, so the query access rules of the site apply. Note: in internal services that perform backend logic (not directly exposing entities to users), loadByProperties() is acceptable.'),
      ],
      'fopen_variable' => [
        'message' => (string) $this->t('fopen() with variable path - verify S3 compatibility'),
        'recommendation' => (string) $this->t('Use Drupal file system service for stream wrapper compatibility'),
      ],
      'is_file_variable' => [
        'message' => (string) $this->t('is_file() may be slow or fail with S3 stream wrappers'),
        'recommendation' => (string) $this->t('Use file_exists() or FileSystem service for stream wrapper support'),
      ],
      'deprecated_asset_lib' => [
        'message' => (string) $this->t('drupal_add_js()/drupal_add_css() is removed; assets bypass aggregation'),
        'recommendation' => (string) $this->t('Define assets in a *.libraries.yml file and attach them to render arrays.'),
      ],
      'php_static_instead_drupal' => [
        'message' => (string) $this->t('PHP static cache variable used where drupal_static() may be more appropriate'),
        'recommendation' => (string) $this->t('Use drupal_static() so the value can be reset between tests and cron runs.'),
      ],
      'kernel_events_request_response' => [
        'message' => (string) $this->t('KernelEvents::REQUEST/RESPONSE subscriber runs on every request'),
        'recommendation' => (string) $this->t('Keep the logic lightweight and guard with early returns to avoid overhead.'),
      ],
      'logger_in_loop' => [
        'message' => (string) $this->t('Logger call inside a loop can add significant overhead on high-traffic pages'),
        'recommendation' => (string) $this->t('Aggregate messages and log once after the loop, or move logging out of the hot path.'),
      ],
      'load_multiple_all' => [
        'message' => (string) $this->t('loadMultiple() without an ID list loads ALL entities of that type into memory'),
        'recommendation' => (string) $this->t('Pass an explicit array of IDs or use an entity query with a range.'),
      ],
      'load_multiple_in_loop' => [
        'message' => (string) $this->t('loadMultiple() inside a loop defeats the purpose of batch loading'),
        'recommendation' => (string) $this->t('Collect all IDs first and call loadMultiple() once before the loop.'),
      ],
      'user_cache_context_broad' => [
        'message' => (string) $this->t('Broad "user" cache context creates a unique cache entry per authenticated user'),
        'recommendation' => (string) $this->t('Use a more specific context such as user.roles or user.permissions where possible.'),
      ],
      'views_no_cache' => [
        'message' => (string) $this->t('Views display has caching disabled'),
        'recommendation' => (string) $this->t('Enable tag-based or time-based caching for better performance'),
      ],
    ];
  }

  /**
   * Gets the primary user type from the audit settings.
   */
  protected function getUserType(): string {
    return $this->configFactory->get('audit.settings')->get('user_type') ?? 'mixed';
  }

  /**
   * Gets the recommended cache max-age from configuration.
   */
  protected function getRecommendedCacheMaxAge(): int {
    $value = $this->configFactory->get('audit_performance.settings')->get('recommended_cache_max_age');
    return $value ? (int) $value : self::DEFAULT_RECOMMENDED_CACHE_MAX_AGE;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $config
   *   The configuration array.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'recommended_cache_max_age' => [
        '#type' => 'number',
        '#title' => $this->t('Minimum page cache lifetime (seconds)'),
        '#description' => $this->t('Minimum recommended value for page cache duration. Pages cached for less time will trigger warnings. Guidelines: High-traffic/static sites: 24 hours (86400) | Medium sites: 6 hours (21600) | Dynamic sites: 1 hour (3600) | Real-time content: 15 min (900)'),
        '#default_value' => $config['recommended_cache_max_age'] ?? self::DEFAULT_RECOMMENDED_CACHE_MAX_AGE,
        '#min' => 60,
        '#max' => 604800,
        '#field_suffix' => $this->t('seconds'),
      ],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  public function analyze(): array {
    $user_type = $this->getUserType();

    $production_settings_results = $this->analyzeProductionSettings();
    $cache_modules_results = $this->analyzeCacheModules($user_type);
    $config_results = $this->analyzeSystemConfiguration();
    $code_results = $this->analyzeCodeIssues();
    $perf_patterns_results = $this->analyzePerformancePatterns();

    $scores = $this->calculateScores(
      $production_settings_results,
      $cache_modules_results,
      $config_results,
      $code_results,
      $perf_patterns_results
    );

    return [
      '_files' => [
        'production_settings' => $production_settings_results,
        'cache_modules' => $cache_modules_results,
        'configuration' => $config_results,
        'code_analysis' => $code_results,
        'performance_patterns' => $perf_patterns_results,
      ],
      'score' => $scores,
      'user_type' => $user_type,
    ];
  }

  /**
   * Analyzes production settings (error display, Twig debug, etc.).
   *
   * These settings should be disabled in production for
   * security and performance.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeProductionSettings(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    // Check error display level.
    $error_check = $this->checkErrorDisplaySettings();
    $results[] = $error_check['result'];
    $errors += $error_check['errors'];
    $error_level = $error_check['error_level'];

    // Check Twig settings.
    $twig_check = $this->checkTwigSettings();
    $results = array_merge($results, $twig_check['results']);
    $errors += $twig_check['errors'];
    $warnings += $twig_check['warnings'];
    $twig_debug = $twig_check['twig_debug'];
    $twig_auto_reload = $twig_check['twig_auto_reload'];

    // Check development modules.
    $dev_check = $this->checkDevModules();
    $results = array_merge($results, $dev_check['results']);
    $errors += $dev_check['errors'];
    $warnings += $dev_check['warnings'];

    $result = $this->createResult($results, $errors, $warnings, $notices);
    $result['stats'] = [
      'error_level' => $error_level,
      'twig_debug' => $twig_debug,
      'twig_auto_reload' => $twig_auto_reload,
      'devel_enabled' => $this->moduleHandler->moduleExists('devel'),
    ];

    return $result;
  }

  /**
   * Checks error display settings.
   *
   * @return array<string, mixed>
   *   Array with 'result', 'errors' count, and 'error_level'.
   */
  private function checkErrorDisplaySettings(): array {
    $logging_config = $this->configFactory->get('system.logging');
    $error_level = $logging_config->get('error_level') ?? 'hide';
    $errors = 0;

    if ($error_level === 'hide') {
      $result = $this->createResultItem(
        'info',
        'ERROR_DISPLAY_HIDDEN',
        (string) $this->t('Error messages are hidden from users.'),
        [
          'setting' => 'system.logging.error_level',
          'value' => $error_level,
          'is_production_safe' => TRUE,
        ]
      );
    }
    else {
      $error_level_labels = [
        'all' => $this->t('All messages'),
        'some' => $this->t('Errors and warnings'),
        'verbose' => $this->t('All messages with backtrace'),
      ];
      $level_label = $error_level_labels[$error_level] ?? $error_level;

      $message = $this->plainText($this->t('Error messages are visible to users (@level). This exposes sensitive information (file paths, database queries, stack traces).', ['@level' => $level_label]));
      $details = [
        'setting' => 'system.logging.error_level',
        'value' => $error_level,
        'is_production_safe' => FALSE,
        'recommended' => 'hide',
      ];
      $result = $this->createResultItem('error', 'ERROR_DISPLAY_VISIBLE', ...$this->addConfigValueSource($logging_config, 'error_level', $message, $details));
      $accepted = $this->acceptEnvironmentOverride($result, $logging_config, 'error_level', fn ($stored): bool => $stored === 'hide');
      if ($accepted !== NULL) {
        $result = $accepted;
      }
      else {
        $errors++;
      }
    }

    return [
      'result' => $result,
      'errors' => $errors,
      'error_level' => $error_level,
    ];
  }

  /**
   * Checks Twig debug and auto_reload settings.
   *
   * @return array<string, mixed>
   *   Array with 'results', 'errors', 'warnings', 'twig_debug',
   *   and 'twig_auto_reload'.
   */
  private function checkTwigSettings(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $twig_debug = FALSE;
    $twig_auto_reload = FALSE;

    // Check via Twig environment if available.
    if ($this->twig !== NULL) {
      try {
        $twig_debug = $this->twig->isDebug();
        $twig_auto_reload = $this->twig->isAutoReload();
      }
      catch (\Exception $e) {
        // Service not available, will check via config.
      }
    }

    // Check Twig debug status.
    if ($twig_debug) {
      $item = $this->createResultItem(
        'error',
        'TWIG_DEBUG_ENABLED',
        (string) $this->t('Twig debug mode is ENABLED. This exposes template file paths in HTML comments and severely impacts performance.'),
        [
          'setting' => 'twig.config.debug',
          'value' => TRUE,
          'is_production_safe' => FALSE,
          'recommended' => FALSE,
          'fix' => (string) $this->t('Set "debug: false" in services.yml or remove development.services.yml'),
        ]
      );
      $accepted = $this->acceptTwigEnvironmentOverride($item, 'debug');
      $results[] = $accepted ?? $item;
      if ($accepted === NULL) {
        $errors++;
      }
    }
    else {
      $results[] = $this->createResultItem(
        'info',
        'TWIG_DEBUG_DISABLED',
        (string) $this->t('Twig debug mode is disabled.'),
        [
          'setting' => 'twig.config.debug',
          'value' => FALSE,
          'is_production_safe' => TRUE,
        ]
      );
    }

    // Check Twig auto_reload status.
    if ($twig_auto_reload) {
      $item = $this->createResultItem(
        'warning',
        'TWIG_AUTO_RELOAD_ENABLED',
        (string) $this->t('Twig auto_reload is enabled. Templates are recompiled on every request if modified, impacting performance.'),
        [
          'setting' => 'twig.config.auto_reload',
          'value' => TRUE,
          'is_production_safe' => FALSE,
          'recommended' => FALSE,
        ]
      );
      $accepted = $this->acceptTwigEnvironmentOverride($item, 'auto_reload');
      $results[] = $accepted ?? $item;
      if ($accepted === NULL) {
        $warnings++;
      }
    }
    else {
      $results[] = $this->createResultItem(
        'info',
        'TWIG_AUTO_RELOAD_DISABLED',
        (string) $this->t('Twig auto_reload is disabled.'),
        [
          'setting' => 'twig.config.auto_reload',
          'value' => FALSE,
          'is_production_safe' => TRUE,
        ]
      );
    }

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
      'twig_debug' => $twig_debug,
      'twig_auto_reload' => $twig_auto_reload,
    ];
  }

  /**
   * Accepts a Twig finding caused by a setting made only in this environment.
   *
   * Twig debug and auto_reload come from the twig.config container parameter,
   * not from configuration. Development environments turn them on with a
   * services file that only their settings.local.php loads (such as
   * sites/development.services.yml), or with the development settings form
   * (Configuration > Development settings), which keeps them in the database
   * and \Drupal\Core\DependencyInjection\Compiler\DevelopmentSettingsPass
   * applies. Neither is deployed. When
   * audit.settings:accept_environment_overrides is set, the finding is
   * acknowledged as long as the shared services file of the site
   * ($site_path/services.yml, loaded by settings.php) or, without one, the
   * core defaults are production-safe.
   *
   * @param array<string, mixed> $item
   *   The result item built for the effective value.
   * @param string $key
   *   The twig.config key: 'debug' or 'auto_reload'.
   *
   * @return array<string, mixed>|null
   *   The acknowledged item, or NULL when the finding stands.
   */
  private function acceptTwigEnvironmentOverride(array $item, string $key): ?array {
    if (!$this->configFactory->get('audit.settings')->get('accept_environment_overrides')) {
      return NULL;
    }
    $shared = $this->getSharedTwigConfig();
    if ($shared === NULL || $shared[$key]) {
      return NULL;
    }
    return $this->acknowledgeResultItem($item, (string) $this->t('set only in this environment; the shared services.yml is production-safe'));
  }

  /**
   * Gets the Twig settings that the site's shared services file defines.
   *
   * @return array{debug: bool, auto_reload: bool}|null
   *   The debug and auto_reload values, or NULL when the file cannot be read.
   */
  private function getSharedTwigConfig(): ?array {
    if ($this->sitePath === NULL) {
      return NULL;
    }
    // Defaults of core.services.yml.
    $twig_config = ['debug' => FALSE, 'auto_reload' => NULL];
    // A relative site path is relative to the application root; tests use a
    // stream wrapper path.
    $site_path = str_contains($this->sitePath, '://') || str_starts_with($this->sitePath, '/') ? $this->sitePath : $this->appRoot . '/' . $this->sitePath;
    $file = $site_path . '/services.yml';
    if (is_file($file)) {
      $contents = file_get_contents($file);
      if ($contents === FALSE) {
        return NULL;
      }
      try {
        $services = Yaml::decode($contents);
      }
      catch (InvalidDataTypeException) {
        return NULL;
      }
      // Container parameters are not merged: a file that defines twig.config
      // replaces the whole parameter.
      if (is_array($services) && is_array($services['parameters']['twig.config'] ?? NULL)) {
        $twig_config = $services['parameters']['twig.config'] + ['debug' => FALSE, 'auto_reload' => NULL];
      }
    }
    $debug = (bool) $twig_config['debug'];
    // Twig turns auto_reload on with debug when it is not set.
    // @see \Twig\Environment::__construct()
    return [
      'debug' => $debug,
      'auto_reload' => $twig_config['auto_reload'] === NULL ? $debug : (bool) $twig_config['auto_reload'],
    ];
  }

  /**
   * Checks for development modules enabled in production.
   *
   * @return array<string, mixed>
   *   Array with 'results', 'errors', and 'warnings'.
   */
  private function checkDevModules(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;

    $dev_modules = [
      'devel' => [
        'warning',
        'DEVEL_MODULE_ENABLED',
        $this->t('Devel module is enabled. This development module should be disabled in production.'),
      ],
      'kint' => [
        'warning',
        'KINT_MODULE_ENABLED',
        $this->t('Kint module is enabled. This development module should be disabled in production.'),
      ],
      'webprofiler' => [
        'error',
        'WEBPROFILER_MODULE_ENABLED',
        $this->t('Webprofiler module is enabled. This significantly impacts performance and exposes debugging toolbar.'),
      ],
    ];
    foreach ($dev_modules as $module => [$severity, $code, $message]) {
      if (!$this->moduleHandler->moduleExists($module)) {
        continue;
      }
      $item = $this->createResultItem($severity, $code, (string) $message, [
        'module' => $module,
        'is_production_safe' => FALSE,
        'recommendation' => $this->plainText($this->t('Disable the module with: drush pm:uninstall @module', ['@module' => $module])),
      ]);
      // The site keeps the module enabled on purpose (audit settings).
      if ($this->isModuleAllowed($module)) {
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

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
    ];
  }

  /**
   * Analyzes cache modules status based on user type.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeCacheModules(string $user_type): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $cache_modules = $this->getCacheModules();
    $modules = $cache_modules[$user_type] ?? $cache_modules['mixed'];

    $installed_count = 0;
    $required_count = 0;
    $required_missing = 0;
    $counted = 0;

    foreach ($modules as $module_name => $module_info) {
      $counters = $this->analyzeSingleCacheModule($module_name, $module_info, $results);
      $counted += $counters['counted'];
      $installed_count += $counters['installed'];
      $required_count += $counters['required'];
      $required_missing += $counters['required_missing'];
      $errors += $counters['errors'];
      $warnings += $counters['warnings'];
    }

    $result = $this->createResult($results, $errors, $warnings, $notices);
    $result['stats'] = [
      'user_type' => $user_type,
      'total_modules' => $counted,
      'installed_count' => $installed_count,
      'required_count' => $required_count,
      'required_missing' => $required_missing,
    ];

    return $result;
  }

  /**
   * Analyzes a single cache module and returns counters.
   *
   * @param string $module_name
   *   The module machine name.
   * @param array<string, mixed> $module_info
   *   The module info (label, description, required).
   * @param array<int, array<string, mixed>> $results
   *   The results array (passed by reference).
   *
   * @return array<string, int>
   *   Counters: installed, required, required_missing, errors, warnings and
   *   counted (0 when the module is declared not needed, 1 otherwise).
   */
  private function analyzeSingleCacheModule(string $module_name, array $module_info, array &$results): array {
    $is_installed = $this->moduleHandler->moduleExists($module_name);
    $is_required = $module_info['required'];
    $counters = [
      'installed' => $is_installed ? 1 : 0,
      'required' => $is_required ? 1 : 0,
      'required_missing' => 0,
      'errors' => 0,
      'warnings' => 0,
      'counted' => 1,
    ];

    $details = [
      'module' => $module_name,
      'label' => $module_info['label'],
      'description' => $module_info['description'],
      'required' => $is_required,
      'installed' => $is_installed,
    ];

    if ($is_installed) {
      $results[] = $this->createResultItem(
        'info',
        'CACHE_MODULE_INSTALLED',
        $this->t('@label is installed.', ['@label' => $module_info['label']]),
        $details
      );
      return $counters;
    }

    $severity = $is_required ? 'error' : 'warning';
    $item = $this->createResultItem(
      $severity,
      'CACHE_MODULE_MISSING',
      $this->t('@label is not installed.', ['@label' => $module_info['label']]),
      $details
    );

    // The site declared it does not use this module: acknowledged, and left
    // out of the counts so the factor is not penalized.
    if ($this->isModuleNotNeeded($module_name)) {
      $results[] = $this->acknowledgeNotNeededModule($item);
      return [
        'installed' => 0,
        'required' => 0,
        'required_missing' => 0,
        'errors' => 0,
        'warnings' => 0,
        'counted' => 0,
      ];
    }

    $results[] = $item;
    if ($is_required) {
      $counters['errors'] = 1;
      $counters['required_missing'] = 1;
    }
    else {
      $counters['warnings'] = 1;
    }

    return $counters;
  }

  /**
   * Analyzes system performance configuration.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeSystemConfiguration(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $system_performance = $this->configFactory->get('system.performance');

    $this->checkCssAggregation($system_performance, $results, $errors);
    $this->checkJsAggregation($system_performance, $results, $errors);
    $this->checkPageCacheMaxAge($system_performance, $results, $errors);
    $this->checkGzipCompression($system_performance, $results, $notices);
    $this->checkFast404Configuration($results, $warnings);

    return $this->createResult($results, $errors, $warnings, $notices);
  }

  /**
   * Adds a finding, or its acknowledged form for an environment override.
   *
   * @param array<int, array<string, mixed>> $results
   *   The results array (passed by reference).
   * @param int $counter
   *   The counter of the finding's severity (passed by reference).
   * @param array<string, mixed> $item
   *   The finding.
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The configuration object the value was read from.
   * @param string $key
   *   The configuration key.
   * @param callable(mixed): bool $is_safe
   *   Tells whether a value passes the check.
   */
  private function addOrAcceptOverride(array &$results, int &$counter, array $item, ImmutableConfig $config, string $key, callable $is_safe): void {
    $accepted = $this->acceptEnvironmentOverride($item, $config, $key, $is_safe);
    if ($accepted !== NULL) {
      $results[] = $accepted;
      return;
    }
    $results[] = $item;
    $counter++;
  }

  /**
   * Checks CSS aggregation configuration.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The system.performance config.
   * @param array<int, array<string, mixed>> $results
   *   The results array (passed by reference).
   * @param int $errors
   *   The error counter (passed by reference).
   */
  private function checkCssAggregation(object $config, array &$results, int &$errors): void {
    $css_preprocess = (bool) $config->get('css.preprocess');
    if (!$css_preprocess) {
      $item = $this->createResultItem('error', 'CSS_AGGREGATION_DISABLED', ...$this->addConfigValueSource(
        $config,
        'css.preprocess',
        (string) $this->t('CSS aggregation is disabled. This significantly increases page load time by requiring multiple HTTP requests.'),
        ['setting' => 'css.preprocess', 'value' => FALSE, 'recommended' => TRUE],
      ));
      $this->addOrAcceptOverride($results, $errors, $item, $config, 'css.preprocess', fn ($stored): bool => (bool) $stored);
    }
    else {
      $results[] = $this->createResultItem(
        'info',
        'CSS_AGGREGATION_ENABLED',
        (string) $this->t('CSS aggregation is enabled.'),
        ['setting' => 'css.preprocess', 'value' => TRUE]
      );
    }
  }

  /**
   * Checks JavaScript aggregation configuration.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The system.performance config.
   * @param array<int, array<string, mixed>> $results
   *   The results array (passed by reference).
   * @param int $errors
   *   The error counter (passed by reference).
   */
  private function checkJsAggregation(object $config, array &$results, int &$errors): void {
    $js_preprocess = (bool) $config->get('js.preprocess');
    if (!$js_preprocess) {
      $item = $this->createResultItem('error', 'JS_AGGREGATION_DISABLED', ...$this->addConfigValueSource(
        $config,
        'js.preprocess',
        (string) $this->t('JavaScript aggregation is disabled. This significantly increases page load time by requiring multiple HTTP requests.'),
        ['setting' => 'js.preprocess', 'value' => FALSE, 'recommended' => TRUE],
      ));
      $this->addOrAcceptOverride($results, $errors, $item, $config, 'js.preprocess', fn ($stored): bool => (bool) $stored);
    }
    else {
      $results[] = $this->createResultItem(
        'info',
        'JS_AGGREGATION_ENABLED',
        (string) $this->t('JavaScript aggregation is enabled.'),
        ['setting' => 'js.preprocess', 'value' => TRUE]
      );
    }
  }

  /**
   * Checks page cache max-age configuration.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The system.performance config.
   * @param array<int, array<string, mixed>> $results
   *   The results array (passed by reference).
   * @param int $errors
   *   The error counter (passed by reference).
   */
  private function checkPageCacheMaxAge(object $config, array &$results, int &$errors): void {
    $cache_max_age = (int) $config->get('cache.page.max_age');
    $recommended_max_age = $this->getRecommendedCacheMaxAge();
    $stored_is_safe = fn ($stored): bool => (int) $stored >= $recommended_max_age;

    if ($cache_max_age === 0) {
      $item = $this->createResultItem('error', 'PAGE_CACHE_DISABLED', ...$this->addConfigValueSource(
        $config,
        'cache.page.max_age',
        (string) $this->t('Browser and proxy caching is disabled (page cache max-age = 0). Pages are sent with Cache-Control: max-age=0, so browsers, reverse proxies and CDNs do not cache them and every request reaches Drupal. The Internal Page Cache is not affected.'),
        [
          'setting' => 'cache.page.max_age',
          'value' => 0,
          'recommended' => $recommended_max_age,
          'level' => 'disabled',
        ],
      ));
      $this->addOrAcceptOverride($results, $errors, $item, $config, 'cache.page.max_age', $stored_is_safe);
      return;
    }

    if ($cache_max_age < $recommended_max_age) {
      $item = $this->createResultItem('error', 'PAGE_CACHE_BELOW_RECOMMENDED', ...$this->addConfigValueSource(
        $config,
        'cache.page.max_age',
        $this->plainText($this->t('Page cache max-age (@current) is significantly below the recommended value (@recommended). Browsers, reverse proxies and CDNs revalidate pages more often than needed.', [
          '@current' => $this->formatDuration($cache_max_age),
          '@recommended' => $this->formatDuration($recommended_max_age),
        ])),
        [
          'setting' => 'cache.page.max_age',
          'value' => $cache_max_age,
          'recommended' => $recommended_max_age,
          'level' => 'below_recommended',
        ],
      ));
      $this->addOrAcceptOverride($results, $errors, $item, $config, 'cache.page.max_age', $stored_is_safe);
      return;
    }

    $results[] = $this->createResultItem(
      'info',
      'PAGE_CACHE_OK',
      $this->t('Page cache max-age (@current) meets or exceeds the recommended value (@recommended).', [
        '@current' => $this->formatDuration($cache_max_age),
        '@recommended' => $this->formatDuration($recommended_max_age),
      ]),
      [
        'setting' => 'cache.page.max_age',
        'value' => $cache_max_age,
        'recommended' => $recommended_max_age,
        'level' => 'ok',
      ]
    );
  }

  /**
   * Checks the CSS and JavaScript compression settings.
   *
   * Drupal 11.4 replaced the css.gzip and js.gzip keys with css.compress and
   * js.compress, and its post update removes the old keys. The key a site
   * stores is checked, and compression is on when either key is set, as in
   * \Drupal\Core\Asset\AssetDumper::dumpToUri().
   *
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The system.performance config.
   * @param array<int, array<string, mixed>> $results
   *   The results array (passed by reference).
   * @param int $notices
   *   The notice counter (passed by reference).
   */
  private function checkGzipCompression(object $config, array &$results, int &$notices): void {
    $messages = [
      'css' => (string) $this->t('CSS compression is disabled. Consider enabling it if the server does not compress files.'),
      'js' => (string) $this->t('JavaScript compression is disabled. Consider enabling it if the server does not compress files.'),
    ];
    foreach ($messages as $type => $message) {
      if ($config->get($type . '.compress') || $config->get($type . '.gzip')) {
        continue;
      }
      // Cores before 11.4 store only the gzip key.
      $key = $config->get($type . '.compress') === NULL && $config->get($type . '.gzip') !== NULL ? $type . '.gzip' : $type . '.compress';
      $item = $this->createResultItem('notice', 'GZIP_DISABLED', ...$this->addConfigValueSource(
        $config,
        $key,
        $message,
        ['setting' => $key, 'value' => FALSE],
      ));
      $this->addOrAcceptOverride($results, $notices, $item, $config, $key, fn ($stored): bool => (bool) $stored);
    }
  }

  /**
   * Checks Fast 404 configuration.
   *
   * Fast 404 is configured in settings.php and prevents Drupal from
   * bootstrapping for common missing files (images, CSS, JS, etc.).
   *
   * @param array<int, array<string, mixed>> $results
   *   The results array (passed by reference).
   * @param int $warnings
   *   The warning counter (passed by reference).
   */
  private function checkFast404Configuration(array &$results, int &$warnings): void {
    $fast_404_enabled = $this->isFast404Enabled();
    if ($fast_404_enabled) {
      $results[] = $this->createResultItem(
        'info',
        'FAST_404_ENABLED',
        (string) $this->t('Fast 404 is enabled. Missing static files are handled quickly without full Drupal bootstrap.'),
        [
          'setting' => 'fast_404',
          'enabled' => TRUE,
          'is_production_safe' => TRUE,
        ]
      );
      return;
    }

    $results[] = $this->createResultItem('warning', 'FAST_404_DISABLED', ...$this->addConfigValueSource(
      $this->configFactory->get('system.performance'),
      'fast_404.enabled',
      (string) $this->t('Fast 404 is not enabled. Every 404 request for missing images, CSS, or JS files triggers a full Drupal bootstrap, impacting performance.'),
      [
        'setting' => 'fast_404',
        'enabled' => FALSE,
        'is_production_safe' => FALSE,
        'recommendation' => (string) $this->t('Add fast 404 configuration to settings.php. See default.settings.php for examples.'),
      ],
    ));
    $warnings++;
  }

  /**
   * Checks if Fast 404 is enabled.
   *
   * Fast 404 is typically configured in settings.php by including
   * $config['system.performance']['fast_404']['enabled'] = TRUE.
   *
   * @return bool
   *   TRUE if Fast 404 is enabled.
   */
  protected function isFast404Enabled(): bool {
    // Fast 404 configuration is in system.performance config.
    $fast_404_config = $this->configFactory->get('system.performance')->get('fast_404');

    // Check if fast_404 is explicitly enabled in config.
    if (is_array($fast_404_config) && !empty($fast_404_config['enabled'])) {
      return TRUE;
    }

    // Overrides from settings.php ($config) are already applied by the
    // config factory, so the value read above reflects them.
    return FALSE;
  }

  /**
   * Checks if S3 or remote file storage modules are enabled.
   *
   * This checks for common S3/remote storage modules:
   * - s3fs: Amazon S3 File System
   * - flysystem: Flysystem (supports S3, Azure, etc.)
   * - flysystem_s3: Flysystem S3 adapter.
   *
   * @return bool
   *   TRUE if any S3/remote storage module is enabled.
   */
  protected function isS3Enabled(): bool {
    $s3_modules = [
      's3fs',
      'flysystem',
      'flysystem_s3',
      's3_file_system',
      'amazons3',
    ];

    foreach ($s3_modules as $module) {
      if ($this->moduleHandler->moduleExists($module)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Formats a duration in seconds to a human-readable string.
   */
  protected function formatDuration(int $seconds): string {
    if ($seconds >= 86400) {
      $hours = $seconds / 3600;
      return $this->t('@hours hours', ['@hours' => round($hours)])->__toString();
    }
    if ($seconds >= 3600) {
      $hours = $seconds / 3600;
      return $this->t('@hours hour(s)', ['@hours' => round($hours, 1)])->__toString();
    }
    if ($seconds >= 60) {
      $minutes = $seconds / 60;
      return $this->t('@minutes minutes', ['@minutes' => round($minutes)])->__toString();
    }
    return $this->t('@seconds seconds', ['@seconds' => $seconds])->__toString();
  }

  /**
   * Analyzes custom code for cache issues and debug code.
   *
   * Scans PHP and Twig files for:
   * - Cache anti-patterns (max-age 0, generic tags, etc.)
   * - Debug functions (dpm, kint, var_dump, etc.)
   *
   * Note: The audit module directory is automatically excluded to avoid
   * false positives from pattern definitions in the analyzer code.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeCodeIssues(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    // Get directories and patterns from main audit module config.
    $audit_config = $this->configFactory->get('audit.settings');
    $directories = $this->parseDirectories($audit_config->get('scan_directories') ?? "web/modules/custom\nweb/themes/custom");
    // The audit module is excluded: its pattern definitions match themselves.
    $exclude_patterns = $this->getExcludePatterns(TRUE);

    // Use project root (parent of DRUPAL_ROOT) to allow scanning outside /web.
    $project_root = dirname($this->appRoot);

    $files_scanned = 0;
    $issues_found = [];

    foreach ($directories as $directory) {
      $full_path = $project_root . '/' . ltrim($directory, '/');

      if (!is_dir($full_path)) {
        continue;
      }

      $scan_result = $this->scanDirectoryForIssues($full_path, $project_root, $exclude_patterns);
      $files_scanned += $scan_result['files_scanned'];
      $issues_found = array_merge($issues_found, $scan_result['issues']);
    }

    // Convert issues to results. Acknowledged issues are listed as
    // informational items and left out of the counters and stats.
    $active_issues = [];
    foreach ($issues_found as $issue) {
      $item = $this->createResultItem(
        $issue['severity'],
        $issue['code'],
        $this->t('@message in @file:@line', [
          '@message' => $issue['message'],
          '@file' => $issue['file'],
          '@line' => $issue['line'],
        ]),
        [
          'file' => $issue['file'],
          'line' => $issue['line'],
          'pattern' => $issue['pattern_id'],
          'recommendation' => $issue['recommendation'],
          'code_context' => $issue['code_context'],
        ]
      );
      if (isset($issue['acknowledged'])) {
        $results[] = $this->acknowledgeResultItem($item, (string) $issue['acknowledged']);
        continue;
      }
      $results[] = $item;
      $active_issues[] = $issue;

      match ($issue['severity']) {
        'error' => $errors++,
        'warning' => $warnings++,
        default => $notices++,
      };
    }
    $acknowledged = count($issues_found) - count($active_issues);
    $issues_found = $active_issues;

    // Count issues by category.
    $debug_issues = array_filter($issues_found, fn($i) => ($i['category'] ?? '') === 'debug');
    $cache_issues = array_filter($issues_found, fn($i) => ($i['category'] ?? '') === 'cache');

    // Add summary if no issues found.
    if (empty($issues_found)) {
      $results[] = $this->createResultItem(
        'info',
        'NO_CODE_ISSUES',
        $this->t('No debug code or cache issues detected in @count scanned files.', [
          '@count' => $files_scanned,
        ]),
        ['files_scanned' => $files_scanned]
      );
    }

    $result = $this->createResult($results, $errors, $warnings, $notices);
    $result['stats'] = [
      'files_scanned' => $files_scanned,
      'issues_found' => count($issues_found),
      'debug_issues' => count($debug_issues),
      'cache_issues' => count($cache_issues),
      'acknowledged' => $acknowledged,
      'directories' => $directories,
    ];

    return $result;
  }

  /**
   * Scans a directory for code issues in PHP and Twig files.
   *
   * @param string $full_path
   *   The full filesystem path to the directory.
   * @param string $project_root
   *   The project root path for computing relative paths.
   * @param array<int, string> $exclude_patterns
   *   Patterns to exclude from scanning.
   *
   * @return array{files_scanned: int, issues: array<int, array<string, mixed>>}
   *   Array with file count and discovered issues.
   */
  private function scanDirectoryForIssues(string $full_path, string $project_root, array $exclude_patterns): array {
    $files_scanned = 0;
    $issues = [];

    $php_files = $this->findFiles($full_path, '*.php', $exclude_patterns);
    $twig_files = $this->findFiles($full_path, '*.twig', $exclude_patterns);

    // Scan PHP files for cache issues AND debug code.
    $php_pattern_sets = [
      ['patterns' => self::CACHE_PROBLEM_PATTERNS, 'category' => 'cache'],
      ['patterns' => self::DEBUG_CODE_PATTERNS, 'category' => 'debug'],
    ];
    foreach ($php_files as $file) {
      $files_scanned++;
      $file_issues = $this->scanFileForPatterns($file, $project_root, $php_pattern_sets);
      $issues = array_merge($issues, $file_issues);
    }

    // Scan Twig files for cache issues AND debug code.
    $twig_pattern_sets = [
      ['patterns' => self::TWIG_CACHE_PATTERNS, 'category' => 'cache'],
      ['patterns' => self::TWIG_DEBUG_PATTERNS, 'category' => 'debug'],
    ];
    foreach ($twig_files as $file) {
      $files_scanned++;
      $file_issues = $this->scanFileForPatterns($file, $project_root, $twig_pattern_sets);
      $issues = array_merge($issues, $file_issues);
    }

    return [
      'files_scanned' => $files_scanned,
      'issues' => $issues,
    ];
  }

  /**
   * Scans a single file against multiple pattern sets.
   *
   * @param string $file
   *   The full file path.
   * @param string $project_root
   *   The project root for computing relative paths.
   * @param array<int, array{patterns: array<string, array<string, mixed>>, category: string}> $pattern_sets
   *   Array of pattern set definitions, each with 'patterns' and 'category'.
   *
   * @return array<int, array<string, mixed>>
   *   Array of discovered issues.
   */
  private function scanFileForPatterns(string $file, string $project_root, array $pattern_sets): array {
    $content = is_file($file) && is_readable($file) ? file_get_contents($file) : FALSE;
    if ($content === FALSE) {
      return [];
    }

    // Blank out comments before scanning so patterns that only appear
    // inside a comment are never flagged, except for the patterns flagged
    // 'matches_comments'. Newlines are preserved so line numbers stay aligned.
    $scannable = $this->stripComments($content, $file);
    $source = [
      'content' => $content,
      'scannable' => $scannable,
      'lines' => explode("\n", $content),
      'scannable_lines' => explode("\n", $scannable),
      'relative_path' => str_replace($project_root . '/', '', $file),
      'texts' => $this->getPatternTexts(),
    ];

    $issues = [];
    foreach ($pattern_sets as $set) {
      foreach ($set['patterns'] as $pattern_id => $pattern_info) {
        $found = $this->findPatternIssues($pattern_id, $pattern_info, $set['category'], $source);
        array_push($issues, ...$found);
      }
    }

    return $this->markAcknowledged($this->applyRuleOverrides($issues), $content);
  }

  /**
   * Finds the issues of one pattern in one file.
   *
   * @param string $pattern_id
   *   The pattern ID.
   * @param array<string, mixed> $pattern_info
   *   The pattern definition.
   * @param string $category
   *   The category of the pattern set.
   * @param array<string, mixed> $source
   *   The file data prepared by scanFileForPatterns().
   *
   * @return array<int, array<string, mixed>>
   *   The issues, one per match.
   */
  private function findPatternIssues(string $pattern_id, array $pattern_info, string $category, array $source): array {
    // A few patterns look for comments themselves; the blanked content has
    // the same length, so offsets map to the same lines.
    $subject = empty($pattern_info['matches_comments']) ? $source['scannable'] : $source['content'];
    if (!preg_match_all($pattern_info['pattern'], $subject, $matches, PREG_OFFSET_CAPTURE)) {
      return [];
    }

    $issues = [];
    foreach ($matches[0] as $match) {
      $line_number = substr_count(substr($subject, 0, $match[1]), "\n") + 1;
      if ($this->isPatternExcludedByContext($pattern_info, $line_number, $source)) {
        continue;
      }
      $issues[] = $this->buildPatternIssue($pattern_id, $pattern_info, $category, $line_number, $source);
    }
    return $issues;
  }

  /**
   * Applies the context-aware checks that reduce false positives.
   *
   * @param array<string, mixed> $pattern_info
   *   The pattern definition.
   * @param int $line_number
   *   The 1-based line number of the match.
   * @param array<string, mixed> $source
   *   The file data prepared by scanFileForPatterns().
   *
   * @return bool
   *   TRUE if the match must not be reported.
   */
  private function isPatternExcludedByContext(array $pattern_info, int $line_number, array $source): bool {
    if (!empty($pattern_info['requires_no_cache_context_in_method']) && $this->hasCacheContextInMethod($source['scannable_lines'], $line_number)) {
      return TRUE;
    }
    return !empty($pattern_info['requires_no_cache_in_class']) && $this->hasCacheMetadataInClass($source['scannable']);
  }

  /**
   * Builds the issue for one pattern match.
   *
   * @param string $pattern_id
   *   The pattern ID.
   * @param array<string, mixed> $pattern_info
   *   The pattern definition.
   * @param string $category
   *   The category of the pattern set.
   * @param int $line_number
   *   The 1-based line number of the match.
   * @param array<string, mixed> $source
   *   The file data prepared by scanFileForPatterns().
   *
   * @return array<string, mixed>
   *   The issue.
   */
  private function buildPatternIssue(string $pattern_id, array $pattern_info, string $category, int $line_number, array $source): array {
    $severity = $pattern_info['severity'];
    $message = $source['texts'][$pattern_id]['message'];
    if (!empty($pattern_info['notice_on_admin_routes']) && $this->isAdminRouteController($source['scannable'])) {
      $severity = 'notice';
      $message = $this->plainText($this->t('@message (administration route: acceptable when the data has no cache tags that could invalidate a cached copy)', ['@message' => $message]));
    }

    return [
      'file' => $source['relative_path'],
      'line' => $line_number,
      'pattern_id' => $pattern_id,
      'severity' => $severity,
      'code' => $pattern_info['code'],
      'message' => $message,
      'recommendation' => $source['texts'][$pattern_id]['recommendation'],
      'code_context' => $this->extractCodeContext($source['lines'], $line_number),
      'category' => $category,
    ];
  }

  /**
   * Applies audit.settings:rule_overrides to the issues found in one file.
   *
   * @param array<int, array<string, mixed>> $issues
   *   Issues found in one file, each with 'code', 'file' (relative to the
   *   project root) and 'severity'.
   *
   * @return array<int, array<string, mixed>>
   *   The issues, without the disabled ones and with overridden severities.
   *
   * @see \Drupal\audit\StaticAnalysis\RuleOverrides
   */
  private function applyRuleOverrides(array $issues): array {
    $overridden = [];
    foreach ($issues as $issue) {
      $severity = $this->getRuleOverrides()->apply((string) $issue['code'], (string) $issue['file'], (string) $issue['severity']);
      if ($severity !== NULL) {
        $issue['severity'] = $severity;
        $overridden[] = $issue;
      }
    }
    return $overridden;
  }

  /**
   * Flags the issues acknowledged by inline audit-ignore markers.
   *
   * @param array<int, array<string, mixed>> $issues
   *   Issues found in one file, each with 'line' and 'code'.
   * @param string $content
   *   The raw file content, before comment stripping.
   *
   * @return array<int, array<string, mixed>>
   *   The issues, with an 'acknowledged' reason on the acknowledged ones.
   *
   * @see \Drupal\audit\StaticAnalysis\SuppressionMap
   */
  private function markAcknowledged(array $issues, string $content): array {
    if ($issues === []) {
      return $issues;
    }
    $suppressions = SuppressionMap::fromContent($content);
    foreach ($issues as &$issue) {
      $reason = $suppressions->reasonFor((int) $issue['line'], (string) $issue['code']);
      if ($reason !== NULL) {
        $issue['acknowledged'] = $reason;
      }
    }
    return $issues;
  }

  /**
   * Analyzes custom code for performance anti-patterns.
   *
   * Detects issues like:
   * - N+1 queries (load() in loops, referencedEntities() in loops)
   * - EntityQuery without range() or accessCheck()
   * - Entity save() in loops
   * - S3/remote file operations
   * - Queries in preprocess hooks
   * - Deprecated D7 functions
   * - loadByProperties without access control
   * - Views without caching.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzePerformancePatterns(): array {
    // Check if S3 file system modules are enabled.
    $s3_enabled = $this->isS3Enabled();

    // Get directories and patterns from main audit module config.
    $audit_config = $this->configFactory->get('audit.settings');
    $directories = $this->parseDirectories($audit_config->get('scan_directories') ?? "web/modules/custom\nweb/themes/custom");
    // The audit module is excluded: its pattern definitions match themselves.
    $exclude_patterns = $this->getExcludePatterns(TRUE);

    $project_root = dirname($this->appRoot);

    // Scan all directories for performance issues.
    $scan_result = $this->scanDirectoriesForPerfPatterns(
      $directories,
      $project_root,
      $exclude_patterns,
      $s3_enabled
    );

    // Convert issues to result items and build final result.
    return $this->buildPerfPatternResults($scan_result, $directories);
  }

  /**
   * Scans directories for performance anti-patterns.
   *
   * @param array<string> $directories
   *   The directories to scan.
   * @param string $project_root
   *   The project root path.
   * @param array<string> $exclude_patterns
   *   Patterns to exclude from scanning.
   * @param bool $s3_enabled
   *   Whether S3/remote file storage is enabled.
   *
   * @return array{files_scanned: int, yml_files_scanned: int, issues: array<int, array<string, mixed>>}
   *   Array with file counts and discovered issues.
   */
  private function scanDirectoriesForPerfPatterns(array $directories, string $project_root, array $exclude_patterns, bool $s3_enabled): array {
    $files_scanned = 0;
    $yml_files_scanned = 0;
    $issues = [];

    foreach ($directories as $directory) {
      $full_path = $project_root . '/' . ltrim($directory, '/');

      if (!is_dir($full_path)) {
        continue;
      }

      $php_files = $this->findFiles($full_path, '*.php', $exclude_patterns);
      $module_files = $this->findFiles($full_path, '*.module', $exclude_patterns);
      $yml_files = $this->findFiles($full_path, '*.yml', $exclude_patterns);

      // Combine PHP and module files.
      $code_files = array_unique(array_merge($php_files, $module_files));

      // Scan PHP/module files for performance patterns.
      foreach ($code_files as $file) {
        $files_scanned++;
        $file_issues = $this->scanCodeFileForPerfPatterns($file, $project_root, $s3_enabled);
        $issues = array_merge($issues, $file_issues);
      }

      // Scan YAML files for Views cache issues.
      foreach ($yml_files as $file) {
        if (!str_contains($file, 'views.view.')) {
          continue;
        }
        $yml_files_scanned++;
        $file_issues = $this->scanYmlFileForViewsCacheIssues($file, $project_root);
        $issues = array_merge($issues, $file_issues);
      }

      // Scan *.libraries.yml files for render-blocking head assets.
      foreach ($yml_files as $file) {
        if (!str_ends_with($file, '.libraries.yml')) {
          continue;
        }
        $yml_files_scanned++;
        $file_issues = $this->scanLibrariesFileForPerfPatterns($file, $project_root);
        $issues = array_merge($issues, $file_issues);
      }
    }

    return [
      'files_scanned' => $files_scanned,
      'yml_files_scanned' => $yml_files_scanned,
      'issues' => $issues,
    ];
  }

  /**
   * Scans a single PHP/module file for performance anti-patterns.
   *
   * @param string $file
   *   The full file path.
   * @param string $project_root
   *   The project root for computing relative paths.
   * @param bool $s3_enabled
   *   Whether S3/remote file storage is enabled.
   *
   * @return array<int, array<string, mixed>>
   *   Array of discovered issues.
   */
  private function scanCodeFileForPerfPatterns(string $file, string $project_root, bool $s3_enabled): array {
    $content = is_file($file) && is_readable($file) ? file_get_contents($file) : FALSE;
    if ($content === FALSE) {
      return [];
    }

    $lines = explode("\n", $content);
    $relative_path = str_replace($project_root . '/', '', $file);
    $issues = [];

    // Blank out comments before scanning so patterns that only appear
    // inside a comment are never flagged. Newlines are preserved so
    // line numbers stay aligned with $lines.
    $scannable = $this->stripComments($content, $file);
    $scannable_lines = explode("\n", $scannable);

    $texts = $this->getPatternTexts();
    foreach (self::DRUPAL_PERF_PATTERNS as $pattern_id => $pattern_info) {
      // Skip S3-related patterns if S3 is not enabled.
      if (!empty($pattern_info['requires_s3']) && !$s3_enabled) {
        continue;
      }

      if (!preg_match_all($pattern_info['pattern'], $scannable, $matches, PREG_OFFSET_CAPTURE)) {
        continue;
      }

      foreach ($matches[0] as $match) {
        $line_number = substr_count(substr($scannable, 0, $match[1]), "\n") + 1;

        if (!$this->isContextualPerfIssue($pattern_info, $scannable_lines, $line_number)) {
          continue;
        }

        $issues[] = [
          'file' => $relative_path,
          'line' => $line_number,
          'pattern_id' => $pattern_id,
          'severity' => $pattern_info['severity'],
          'code' => $pattern_info['code'],
          'message' => $texts[$pattern_id]['message'],
          'recommendation' => $texts[$pattern_id]['recommendation'],
          'code_context' => $this->extractCodeContext($lines, $line_number, 3),
          'category' => $this->getPerformanceCategory($pattern_info['code']),
        ];
      }
    }

    return $this->markAcknowledged($this->applyRuleOverrides($issues), $content);
  }

  /**
   * Scans a *.libraries.yml file for render-blocking head assets.
   *
   * @param string $file
   *   The full file path.
   * @param string $project_root
   *   The project root for computing relative paths.
   *
   * @return array<int, array<string, mixed>>
   *   Array of discovered issues.
   */
  private function scanLibrariesFileForPerfPatterns(string $file, string $project_root): array {
    $content = is_file($file) && is_readable($file) ? file_get_contents($file) : FALSE;
    if ($content === FALSE) {
      return [];
    }

    $lines = explode("\n", $content);
    $relative_path = str_replace($project_root . '/', '', $file);
    $issues = [];

    if (preg_match_all('/header:\s*true/i', $content, $matches, PREG_OFFSET_CAPTURE)) {
      foreach ($matches[0] as $match) {
        $line_number = substr_count(substr($content, 0, $match[1]), "\n") + 1;
        $issues[] = [
          'file' => $relative_path,
          'line' => $line_number,
          'pattern_id' => 'header_true_in_library',
          'severity' => 'notice',
          'code' => 'HEADER_TRUE_IN_LIBRARY',
          'message' => (string) $this->t('header: true loads the asset in <head>, which can block rendering'),
          'recommendation' => (string) $this->t('Load assets in the footer unless they are genuinely required in the head.'),
          'code_context' => $this->extractCodeContext($lines, $line_number, 2),
          'category' => $this->getPerformanceCategory('HEADER_TRUE_IN_LIBRARY'),
        ];
      }
    }

    return $this->markAcknowledged($this->applyRuleOverrides($issues), $content);
  }

  /**
   * Checks if a pattern match is a real issue based on context requirements.
   *
   * @param array<string, mixed> $pattern_info
   *   The pattern definition with context requirements.
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $line_number
   *   The line number where the match was found (1-indexed).
   *
   * @return bool
   *   TRUE if the match represents a real performance issue.
   */
  private function isContextualPerfIssue(array $pattern_info, array $lines, int $line_number): bool {
    if (!empty($pattern_info['requires_query_access']) && !$this->storageCallHasQueryAccess($lines, $line_number)) {
      return FALSE;
    }
    if (!empty($pattern_info['skip_config_save']) && $this->isConfigObjectSave($lines, $line_number)) {
      return FALSE;
    }
    if (!empty($pattern_info['skip_loop_dependent_argument']) && $this->hasLoopDependentServiceArgument($lines, $line_number)) {
      return FALSE;
    }
    if (!empty($pattern_info['requires_loop_context'])) {
      $loops = $this->findEnclosingLoops($lines, $line_number);
      if (!empty($pattern_info['skip_field_definition_loop'])) {
        $loops = array_filter($loops, fn (string $header): bool => !preg_match('/getFieldDefinitions\s*\(|getFields\s*\(|\$\w*field_?definitions\b/i', $header));
      }
      return $loops !== [];
    }
    if (!empty($pattern_info['requires_no_range'])) {
      return $this->lacksPaginationInContext($lines, $line_number);
    }
    if (!empty($pattern_info['requires_no_access_check'])) {
      return $this->lacksAccessCheckInContext($lines, $line_number);
    }
    if (!empty($pattern_info['requires_query_in_body'])) {
      return $this->hasQueryInFunctionBody($lines, $line_number);
    }
    if (!empty($pattern_info['requires_user_facing_context'])) {
      return $this->isUserFacingContext($lines);
    }
    if (!empty($pattern_info['requires_content_entity_storage'])) {
      return !$this->isConfigEntityStorageCall($lines, $line_number);
    }
    return TRUE;
  }

  /**
   * Checks whether a storage call on a line belongs to a config entity type.
   *
   * Config entities (image styles, roles, Search API indexes...) are few and
   * served from the config cache, so loading all of them is the normal usage.
   * The entity type is taken from a getStorage('type') call chained to the
   * same call, or from the assignment of the variable or property the call is
   * made on. Unresolved storages are treated as content entity storages.
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $line_number
   *   The line number of the call (1-indexed).
   *
   * @return bool
   *   TRUE if the call is made on the storage of a config entity type.
   */
  private function isConfigEntityStorageCall(array $lines, int $line_number): bool {
    if (!isset($this->entityTypeManager)) {
      return FALSE;
    }
    $entity_type_id = $this->resolveStorageEntityTypeId($lines, $line_number, 'loadMultiple\s*\(\s*\)');
    return $entity_type_id !== NULL
      && $this->entityTypeManager->getDefinition($entity_type_id, FALSE) instanceof ConfigEntityTypeInterface;
  }

  /**
   * Checks whether a \Drupal::service() or ::cache() argument changes per loop.
   *
   * \Drupal::service('extension.list.' . $type) inside a loop over $type
   * resolves a different service on each iteration and cannot be moved out of
   * the loop. Literal arguments, and variables that are not set by the
   * innermost loop before the call, can be.
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $line_number
   *   The line number of the call (1-indexed).
   *
   * @return bool
   *   TRUE if the argument uses a variable set by the loop.
   */
  private function hasLoopDependentServiceArgument(array $lines, int $line_number): bool {
    $line = $lines[$line_number - 1] ?? '';
    if (preg_match('/\\\\Drupal::(?:service|cache)\s*\(([^()]*(?:\([^()]*\)[^()]*)*)\)/', $line, $call) !== 1
      || preg_match_all('/\$(\w+)/', $call[1], $argument_variables) === 0) {
      return FALSE;
    }

    // The innermost loop is the last loop keyword in the 30 lines above.
    $start = max(0, $line_number - 31);
    $context = implode("\n", array_slice($lines, $start, $line_number - $start));
    if (preg_match_all('/\b(?:foreach|for|while)\s*\(/', $context, $loops, PREG_OFFSET_CAPTURE) === 0) {
      return FALSE;
    }
    $last_loop = array_pop($loops[0]);
    if ($last_loop === NULL) {
      return FALSE;
    }
    $loop = substr($context, $last_loop[1]);
    // Variables of the loop header (as $key => $value, for init) and the ones
    // assigned in its body before the call.
    preg_match('/^[^{]*/', $loop, $header);
    preg_match_all('/\$(\w+)\s*(?:\[[^\]]*\]\s*)*=(?![=>])/', $loop, $assigned);
    preg_match_all('/\bas\s+(?:\$(\w+)\s*=>\s*)?\$(\w+)/', $header[0] ?? '', $iterated);
    $loop_variables = array_merge($assigned[1], $iterated[1], $iterated[2]);
    return array_intersect($argument_variables[1], $loop_variables) !== [];
  }

  /**
   * Checks whether a save() call on a line saves a configuration object.
   *
   * Config objects come from ConfigFactory::getEditable() or, in config
   * forms, from $this->config(). Saving them does not run entity hooks, and
   * there is no bulk alternative. The object is taken from a getEditable() or
   * config() call chained to the save() (also over the two previous lines),
   * or from the closest assignment above of the variable the call is made on.
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $line_number
   *   The line number of the save() call (1-indexed).
   *
   * @return bool
   *   TRUE if the call saves a configuration object.
   */
  private function isConfigObjectSave(array $lines, int $line_number): bool {
    $config_call = '(?:->getEditable|\$this->config)\s*\(';
    $previous = implode("\n", array_slice($lines, max(0, $line_number - 3), min(2, $line_number - 1)));
    $line = $lines[$line_number - 1] ?? '';
    $statement = $previous === '' ? $line : $previous . "\n" . $line;
    if (preg_match_all('/' . $config_call . '[^;]*->\s*save\s*\(\s*\)/', $statement, $matches, PREG_OFFSET_CAPTURE) > 0) {
      $last = array_pop($matches[0]);
      if ($last !== NULL && $last[1] + strlen($last[0]) > strlen($statement) - strlen($line)) {
        return TRUE;
      }
    }
    if (preg_match('/(\$\w+(?:->\w+)?)\s*->\s*(?:set\s*\([^;]*\)\s*->\s*)?save\s*\(\s*\)/', $line, $matches) !== 1) {
      return FALSE;
    }
    // Use the closest assignment of that variable or property above.
    $assignment = '/' . preg_quote($matches[1], '/') . '\s*=(?!=)([^;]*)/';
    if (preg_match_all($assignment, implode("\n", array_slice($lines, 0, $line_number - 1)), $assigned) === 0) {
      return FALSE;
    }
    return preg_match('/' . $config_call . '/', (string) end($assigned[1])) === 1;
  }

  /**
   * Checks whether query access rules apply to the storage of a call.
   *
   * The loadByProperties() method runs its entity query with
   * accessCheck(FALSE), which only makes a difference for entity types whose
   * queries are altered for access on this site. Unresolved storages count
   * when any entity type has such rules.
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $line_number
   *   The line number of the call (1-indexed).
   *
   * @return bool
   *   TRUE if the entity type of the storage has query access rules.
   */
  private function storageCallHasQueryAccess(array $lines, int $line_number): bool {
    $entity_types = $this->getQueryAccessEntityTypes();
    if ($entity_types === []) {
      return FALSE;
    }
    $entity_type_id = $this->resolveStorageEntityTypeId($lines, $line_number, 'loadByProperties\s*\(');
    return $entity_type_id === NULL || in_array($entity_type_id, $entity_types, TRUE);
  }

  /**
   * Gets the entity types whose queries are altered for access on this site.
   *
   * An entity query with accessCheck(TRUE) gets the '<entity_type>_access'
   * tag, which only has an effect through
   * hook_query_<entity_type>_access_alter() (core's node implementation only
   * acts when a module implements hook_node_grants()) or a 'query_access'
   * handler of the Entity API module. That module gives every entity type an
   * event-only handler, which adds conditions only when something subscribes
   * to its query access events.
   *
   * @return array<int, string>
   *   The entity type IDs.
   */
  protected function getQueryAccessEntityTypes(): array {
    if ($this->queryAccessEntityTypes !== NULL) {
      return $this->queryAccessEntityTypes;
    }
    $entity_types = [];
    if (isset($this->entityTypeManager)) {
      foreach ($this->entityTypeManager->getDefinitions() as $id => $definition) {
        $altered = $this->moduleHandler->hasImplementations('query_' . $id . '_access_alter')
          && ($id !== 'node' || $this->moduleHandler->hasImplementations('node_grants'));
        if ($altered || $this->hasActiveQueryAccessHandler($definition)) {
          $entity_types[] = (string) $id;
        }
      }
    }
    return $this->queryAccessEntityTypes = $entity_types;
  }

  /**
   * Checks whether an Entity API query access handler restricts an entity type.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $definition
   *   The entity type definition.
   *
   * @return bool
   *   TRUE for a query access handler that adds its own conditions, or for
   *   the event-only handler when its events have subscribers.
   */
  private function hasActiveQueryAccessHandler(EntityTypeInterface $definition): bool {
    if (!$definition->hasHandlerClass('query_access')) {
      return FALSE;
    }
    // Compare the name too: is_a() is FALSE when the Entity API module is not
    // installed and its class cannot be loaded.
    $event_only = 'Drupal\entity\QueryAccess\EventOnlyQueryAccessHandler';
    $class = $definition->getHandlerClass('query_access');
    if (!is_string($class) || (ltrim($class, '\\') !== $event_only && !is_a($class, $event_only, TRUE))) {
      return TRUE;
    }
    return $this->eventDispatcher !== NULL
      && ($this->eventDispatcher->hasListeners('entity.query_access')
        || $this->eventDispatcher->hasListeners('entity.query_access.' . $definition->id()));
  }

  /**
   * Resolves the entity type of the storage a call is made on.
   *
   * The entity type is taken from a getStorage('type') call chained to the
   * call, also over the two previous lines (only a chain that ends on the
   * line counts), or from the closest assignment above of the variable or
   * property the call is made on.
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $line_number
   *   The line number of the call (1-indexed).
   * @param string $call
   *   Regular expression for the storage method call, e.g. 'getQuery\s*\('.
   *
   * @return string|null
   *   The entity type ID, or NULL if it cannot be resolved.
   */
  private function resolveStorageEntityTypeId(array $lines, int $line_number, string $call): ?string {
    $previous = implode("\n", array_slice($lines, max(0, $line_number - 3), min(2, $line_number - 1)));
    $line = $lines[$line_number - 1] ?? '';
    $statement = $previous === '' ? $line : $previous . "\n" . $line;
    $chained = '/getStorage\(\s*[\'"](\w+)[\'"]\s*\)\s*->\s*' . $call . '/';
    if (preg_match_all($chained, $statement, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
      $last = array_pop($matches);
      if ($last !== NULL && $last[0][1] + strlen($last[0][0]) > strlen($statement) - strlen($line)) {
        return $last[1][0];
      }
    }
    if (preg_match('/(\$\w+(?:->\w+)?)\s*->\s*' . $call . '/', $line, $matches) === 1) {
      // Use the closest assignment of that variable or property above.
      $assignment = '/' . preg_quote($matches[1], '/') . '\s*=\s*[^;]*getStorage\(\s*[\'"](\w+)[\'"]\s*\)/';
      if (preg_match_all($assignment, implode("\n", array_slice($lines, 0, $line_number)), $assigned) > 0) {
        return (string) end($assigned[1]);
      }
    }
    return NULL;
  }

  /**
   * Scans a Views YAML file for cache configuration issues.
   *
   * @param string $file
   *   The full file path.
   * @param string $project_root
   *   The project root for computing relative paths.
   *
   * @return array<int, array<string, mixed>>
   *   Array of discovered issues.
   */
  private function scanYmlFileForViewsCacheIssues(string $file, string $project_root): array {
    $content = is_file($file) && is_readable($file) ? file_get_contents($file) : FALSE;
    if ($content === FALSE) {
      return [];
    }

    $lines = explode("\n", $content);
    $relative_path = str_replace($project_root . '/', '', $file);
    $issues = [];

    $texts = $this->getPatternTexts();
    foreach (self::VIEWS_CACHE_PATTERNS as $pattern_id => $pattern_info) {
      if (!preg_match_all($pattern_info['pattern'], $content, $matches, PREG_OFFSET_CAPTURE)) {
        continue;
      }

      foreach ($matches[0] as $match) {
        $line_number = substr_count(substr($content, 0, $match[1]), "\n") + 1;
        $issues[] = [
          'file' => $relative_path,
          'line' => $line_number,
          'pattern_id' => $pattern_id,
          'severity' => $pattern_info['severity'],
          'code' => $pattern_info['code'],
          'message' => $texts[$pattern_id]['message'],
          'recommendation' => $texts[$pattern_id]['recommendation'],
          'code_context' => $this->extractCodeContext($lines, $line_number, 2),
          'category' => 'views',
        ];
      }
    }

    return $this->markAcknowledged($this->applyRuleOverrides($issues), $content);
  }

  /**
   * Builds the final performance pattern results from scanned issues.
   *
   * @param array{files_scanned: int, yml_files_scanned: int, issues: array<int, array<string, mixed>>} $scan_result
   *   The scan results with file counts and discovered issues.
   * @param array<string> $directories
   *   The scanned directories.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  private function buildPerfPatternResults(array $scan_result, array $directories): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;
    $issues_found = [];

    // Convert issues to results. Acknowledged issues are listed as
    // informational items and left out of the counters and stats.
    foreach ($scan_result['issues'] as $issue) {
      $item = $this->createResultItem(
        $issue['severity'],
        $issue['code'],
        $this->t('@message in @file:@line', [
          '@message' => $issue['message'],
          '@file' => $issue['file'],
          '@line' => $issue['line'],
        ]),
        [
          'file' => $issue['file'],
          'line' => $issue['line'],
          'pattern' => $issue['pattern_id'],
          'recommendation' => $issue['recommendation'],
          'code_context' => $issue['code_context'],
          'category' => $issue['category'],
        ]
      );
      if (isset($issue['acknowledged'])) {
        $results[] = $this->acknowledgeResultItem($item, (string) $issue['acknowledged']);
        continue;
      }
      $results[] = $item;
      $issues_found[] = $issue;

      match ($issue['severity']) {
        'error' => $errors++,
        'warning' => $warnings++,
        default => $notices++,
      };
    }

    // Group issues by category for stats.
    $categories = [];
    foreach ($issues_found as $issue) {
      $cat = $issue['category'];
      $categories[$cat] = ($categories[$cat] ?? 0) + 1;
    }

    // Add summary if no issues found.
    if (empty($issues_found)) {
      $results[] = $this->createResultItem(
        'info',
        'NO_PERF_ISSUES',
        $this->t('No performance anti-patterns detected in @count scanned files.', [
          '@count' => $scan_result['files_scanned'],
        ]),
        ['files_scanned' => $scan_result['files_scanned']]
      );
    }

    $result = $this->createResult($results, $errors, $warnings, $notices);
    $result['stats'] = [
      'files_scanned' => $scan_result['files_scanned'],
      'yml_files_scanned' => $scan_result['yml_files_scanned'],
      'issues_found' => count($issues_found),
      'categories' => $categories,
      'acknowledged' => count($scan_result['issues']) - count($issues_found),
      'directories' => $directories,
    ];

    return $result;
  }

  /**
   * Blanks out comments so they are ignored when scanning for anti-patterns.
   *
   * PHP comments are found with the PHP tokenizer, so strings such as
   * 'https://example.com' or '#cache' are kept; Twig templates only have
   * {# ... #} comments. Comments are replaced rather than deleted, so offsets
   * and line numbers stay aligned with the original content.
   *
   * @param string $content
   *   The raw file content.
   * @param string $file
   *   The file path, used to tell Twig templates from PHP code.
   *
   * @return string
   *   The content with all comments blanked out.
   *
   * @see \Drupal\audit\StaticAnalysis\CommentStripper
   */
  protected function stripComments(string $content, string $file = ''): string {
    return str_ends_with($file, '.twig') ? CommentStripper::twig($content) : CommentStripper::php($content);
  }

  /**
   * Checks if a line is inside a loop (foreach, for, while).
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $target_line
   *   The line number to check (1-indexed).
   *
   * @return bool
   *   TRUE if the line appears to be inside a loop.
   */
  protected function isInsideLoop(array $lines, int $target_line): bool {
    return $this->findEnclosingLoops($lines, $target_line) !== [];
  }

  /**
   * Finds the loops whose body contains a line.
   *
   * Looks at the 30 lines before the target line. A loop that starts on the
   * target line does not count: code on that line is its iterable
   * expression, which runs only once.
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $target_line
   *   The line number (1-indexed).
   *
   * @return array<int, string>
   *   The header of each enclosing loop (from the keyword to its opening
   *   brace), innermost last.
   */
  protected function findEnclosingLoops(array $lines, int $target_line): array {
    $start_line = max(0, $target_line - 31);
    $context = implode("\n", array_slice($lines, $start_line, $target_line - $start_line));
    $target_line_offset = (int) strrpos("\n" . $context, "\n");
    if (!preg_match_all('/(foreach|for\s*\(|while\s*\()/', $context, $matches, PREG_OFFSET_CAPTURE)) {
      return [];
    }

    $headers = [];
    foreach ($matches[0] as $match) {
      if ($match[1] >= $target_line_offset) {
        continue;
      }
      // Count braces from the loop keyword to the target line: the loop
      // encloses the target if its block is opened and not closed yet.
      $text_after_loop = substr($context, $match[1]);
      $brace_depth = 0;
      $found_opening_brace = FALSE;
      $closed = FALSE;
      for ($i = 0, $len = strlen($text_after_loop); $i < $len; $i++) {
        if ($text_after_loop[$i] === '{') {
          $brace_depth++;
          $found_opening_brace = TRUE;
        }
        elseif ($text_after_loop[$i] === '}') {
          $brace_depth--;
          if ($found_opening_brace && $brace_depth <= 0) {
            $closed = TRUE;
            break;
          }
        }
      }
      if ($found_opening_brace && !$closed && $brace_depth > 0) {
        $headers[] = strstr($text_after_loop, '{', TRUE) ?: $text_after_loop;
      }
    }
    return $headers;
  }

  /**
   * Checks if an entityQuery lacks pagination (range/limit).
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $target_line
   *   The line number where entityQuery was found (1-indexed).
   *
   * @return bool
   *   TRUE if the query lacks pagination.
   */
  protected function lacksPaginationInContext(array $lines, int $target_line): bool {
    $full_content = implode("\n", $lines);

    // Skip classes extending EntityListBuilder - they have built-in pagination
    // via the $this->limit property and adding range() would break it.
    if (preg_match('/extends\s+EntityListBuilder\b/', $full_content)) {
      return FALSE;
    }

    // Look at the 15 lines after the query, up to its first ->execute().
    $end_line = min(count($lines), $target_line + 14);
    $following_lines = array_slice($lines, $target_line - 1, $end_line - $target_line + 1);
    $following = implode("\n", $following_lines);

    // If there's no execute(), it's probably just a definition or comment.
    if (!preg_match('/->execute\s*\(/', $following, $execute, PREG_OFFSET_CAPTURE)) {
      return FALSE;
    }
    // A range() after the execute() line belongs to another query.
    $line_end = strpos($following, "\n", $execute[0][1]);
    $query = $line_end === FALSE ? $following : substr($following, 0, $line_end);

    // pager() also provides built-in pagination, and count queries return a
    // single row.
    if (preg_match('/->(?:range|pager|countQuery)\s*\(|->count\s*\(\s*\)/', $query)) {
      return FALSE;
    }
    return !$this->isQueryBoundedById($lines, $target_line, $query);
  }

  /**
   * Checks whether a query is restricted to one entity by its ID or UUID.
   *
   * The ID and UUID keys come from the entity type definition: column names
   * alone are ambiguous (uid is not the ID of a node, vid is the vocabulary of
   * a term). Database queries are resolved through the entity base or data
   * table they select from.
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $target_line
   *   The line number where the query starts (1-indexed).
   * @param string $query
   *   The code of the query, from its start to its execute() line.
   *
   * @return bool
   *   TRUE if the query has an equality condition on the entity ID or UUID.
   */
  private function isQueryBoundedById(array $lines, int $target_line, string $query): bool {
    if (!isset($this->entityTypeManager)) {
      return FALSE;
    }
    $line = $lines[$target_line - 1] ?? '';
    $entity_type = NULL;
    if (preg_match('/entityQuery\(\s*[\'"](\w+)[\'"]/', $line, $matches) === 1) {
      $entity_type = $this->entityTypeManager->getDefinition($matches[1], FALSE);
    }
    elseif (preg_match('/->select\s*\(\s*[\'"](\w+)[\'"]/', $line, $matches) === 1) {
      foreach ($this->entityTypeManager->getDefinitions() as $definition) {
        if (in_array($matches[1], [$definition->getBaseTable(), $definition->getDataTable()], TRUE)) {
          $entity_type = $definition;
          break;
        }
      }
    }
    else {
      $entity_type_id = $this->resolveStorageEntityTypeId($lines, $target_line, 'getQuery\s*\(');
      $entity_type = $entity_type_id === NULL ? NULL : $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
    }
    if ($entity_type === NULL) {
      return FALSE;
    }

    $keys = array_filter([$entity_type->getKey('id'), $entity_type->getKey('uuid')]);
    if ($keys === []) {
      return FALSE;
    }
    $key_condition = '/->condition\(\s*[\'"](?:\w+\.)?(?:' . implode('|', array_map('preg_quote', $keys)) . ')[\'"]\s*,([^\n]*)/';
    if (preg_match_all($key_condition, $query, $conditions) === 0) {
      return FALSE;
    }
    foreach ($conditions[1] as $rest) {
      // Only '=' (the default for a single value) or 'IN' limit the rows.
      if (!preg_match('/,\s*[\'"](?!=[\'"]|IN[\'"])[^\'"]+[\'"]\s*\)/i', $rest)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Checks if an entityQuery lacks accessCheck().
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $target_line
   *   The line number where entityQuery was found (1-indexed).
   *
   * @return bool
   *   TRUE if the query lacks accessCheck().
   */
  protected function lacksAccessCheckInContext(array $lines, int $target_line): bool {
    // Look at the 15 lines after the query.
    $end_line = min(count($lines), $target_line + 14);
    $following_lines = array_slice($lines, $target_line - 1, $end_line - $target_line + 1);
    $following = implode("\n", $following_lines);

    // If there's no execute(), it's probably just a definition or comment.
    if (!preg_match('/->execute\s*\(/', $following)) {
      return FALSE;
    }

    // Check if accessCheck() is present before execute().
    return !preg_match('/->accessCheck\s*\(/', $following);
  }

  /**
   * Checks if a function body contains database queries.
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $function_line
   *   The line number where the function definition starts (1-indexed).
   *
   * @return bool
   *   TRUE if the function body contains queries.
   */
  protected function hasQueryInFunctionBody(array $lines, int $function_line): bool {
    // Look at the next 50 lines for query patterns.
    $end_line = min(count($lines), $function_line + 49);
    $body_lines = array_slice($lines, $function_line - 1, $end_line - $function_line + 1);
    $body = implode("\n", $body_lines);

    // Check for query patterns.
    return (bool) preg_match('/(?:entityQuery|getQuery|->load\s*\(|db_select|::database\(\)|->select\s*\()/', $body);
  }

  /**
   * Checks if the method/function containing a line has cache contexts defined.
   *
   * Looks for '#cache' with 'contexts' in the surrounding method body.
   * This helps reduce false positives for USER_DATA_NO_CONTEXT when cache
   * contexts are defined elsewhere in the same method or return array.
   *
   * @param array<string> $lines
   *   All lines of the file.
   * @param int $target_line
   *   The line number to check (1-indexed).
   *
   * @return bool
   *   TRUE if cache contexts are found in the enclosing method.
   */
  protected function hasCacheContextInMethod(array $lines, int $target_line): bool {
    // Find the method containing this line by searching backwards
    // for a function definition, then forward to find the method body.
    $method_start = 0;
    for ($i = $target_line - 1; $i >= 0; $i--) {
      if (preg_match('/\bfunction\s+\w+\s*\(/', $lines[$i])) {
        $method_start = $i;
        break;
      }
    }

    // Look at up to 100 lines of the method body for cache contexts.
    $method_end = min(count($lines), $method_start + 100);
    $method_body = implode("\n", array_slice($lines, $method_start, $method_end - $method_start));

    // Check for cache contexts definition anywhere in the method.
    return (bool) preg_match('/[\'"]contexts[\'"]\s*=>\s*\[/', $method_body);
  }

  /**
   * Checks whether a file is a controller that only serves admin routes.
   *
   * Administration pages often report on data that has no cache tags (custom
   * log tables, batch results), so max-age 0 is the correct cacheability
   * there. A class counts when it is the controller or form of at least one
   * route and every one of its routes is an administration route according
   * to router.admin_context (paths under /admin or the _admin_route option).
   *
   * @param string $content
   *   The file content.
   *
   * @return bool
   *   TRUE if the class only serves administration routes.
   */
  protected function isAdminRouteController(string $content): bool {
    if ($this->routeProvider === NULL || $this->adminContext === NULL
      || preg_match('/\bclass\s+(\w+)/', $content, $class) !== 1) {
      return FALSE;
    }
    $namespace = preg_match('/^\s*namespace\s+([\w\\\\]+)\s*;/m', $content, $matches) === 1 ? $matches[1] . '\\' : '';
    return $this->getAdminControllers()[$namespace . $class[1]] ?? FALSE;
  }

  /**
   * Maps every controller and form class to whether all its routes are admin.
   *
   * @return array<string, bool>
   *   TRUE for classes whose routes are all administration routes, keyed by
   *   class name without a leading backslash.
   */
  protected function getAdminControllers(): array {
    if ($this->adminControllers !== NULL) {
      return $this->adminControllers;
    }
    $this->adminControllers = [];
    if ($this->routeProvider === NULL || $this->adminContext === NULL) {
      return $this->adminControllers;
    }
    foreach ($this->routeProvider->getAllRoutes() as $route) {
      $handler = (string) ($route->getDefault('_controller') ?? $route->getDefault('_form') ?? '');
      // Service notation (service.id:method) does not name a class.
      $class = ltrim(explode('::', $handler)[0], '\\');
      if ($class === '' || !str_contains($class, '\\')) {
        continue;
      }
      $is_admin = $this->adminContext->isAdminRoute($route);
      $this->adminControllers[$class] = ($this->adminControllers[$class] ?? TRUE) && $is_admin;
    }
    return $this->adminControllers;
  }

  /**
   * Checks if a class file has cache metadata defined anywhere.
   *
   * Reduces false positives for MARKUP_WITHOUT_CACHE when the render array
   * is a sub-element of a larger build that has #cache metadata. In Drupal,
   * cache metadata bubbles up from child elements to parents. Value objects
   * implementing MarkupInterface or RenderableInterface are skipped too: their
   * markup is built from constructor arguments, and its cacheability belongs
   * to the code that renders them.
   *
   * @param string $content
   *   The full file content.
   *
   * @return bool
   *   TRUE if cache metadata (#cache with tags/contexts) is found in the file.
   */
  protected function hasCacheMetadataInClass(string $content): bool {
    // Look for any #cache definition with tags or contexts in the file.
    // If the class defines cache metadata anywhere, sub-elements will
    // inherit it via Drupal's cache bubbling mechanism.
    // Match '#cache' => [...], $var['#cache'] = [...] and the cacheable
    // metadata API (CacheableMetadata::applyTo(), addCacheableDependency()).
    return (bool) preg_match('/[\'"]#cache[\'"]|\bCacheableMetadata\b|->(?:addCacheableDependency|addCacheTags|addCacheContexts|mergeCacheMaxAge)\s*\(/', $content)
      || (bool) preg_match('/\bimplements\s+[^{]*\b(?:MarkupInterface|RenderableInterface)\b/', $content);
  }

  /**
   * Checks if a loadByProperties call is in a user-facing context.
   *
   * Reduces false positives for LOAD_BY_PROPERTIES when used in internal
   * services (not controllers or forms that directly face users).
   *
   * @param array<string> $lines
   *   All lines of the file.
   *
   * @return bool
   *   TRUE if the code appears to be in a user-facing context.
   */
  protected function isUserFacingContext(array $lines): bool {
    $content = implode("\n", $lines);

    // If the class extends ControllerBase, FormBase, or similar, it's
    // user-facing. Services are generally internal.
    if (preg_match('/extends\s+(?:ControllerBase|FormBase|ConfigFormBase|ConfirmFormBase|BlockBase)\b/', $content)) {
      return TRUE;
    }

    // Service classes are generally internal (not user-facing).
    // Detect by: class name ending in Service/Manager, or implementing
    // an interface (service pattern in Drupal).
    if (preg_match('/class\s+\w+(?:Service|Manager|Handler|Resolver|Provider|Repository|Factory)\b/', $content)) {
      return FALSE;
    }

    // If the class implements a custom interface, it's likely a service.
    if (preg_match('/class\s+\w+\s+(?:extends\s+\w+\s+)?implements\s+\w+Interface\b/', $content)) {
      return FALSE;
    }

    // Default: assume it could be user-facing.
    return TRUE;
  }

  /**
   * Gets the category for a performance issue code.
   *
   * @param string $code
   *   The issue code.
   *
   * @return string
   *   The category name.
   */
  protected function getPerformanceCategory(string $code): string {
    return match (TRUE) {
      str_starts_with($code, 'N1_') => 'n1_queries',
      str_starts_with($code, 'QUERY_') || $code === 'DB_SELECT_NO_LIMIT' => 'queries',
      str_starts_with($code, 'MISSING_ACCESS') => 'security',
      $code === 'SAVE_IN_LOOP' => 'n1_queries',
      str_contains($code, 'IMAGESIZE') || str_contains($code, 'FILE_') || str_contains($code, 'REALPATH') || str_contains($code, 'FOPEN') || str_contains($code, 'IS_FILE') => 's3_files',
      $code === 'STATIC_SERVICE_IN_LOOP' => 'performance',
      str_contains($code, 'PREPROCESS') || str_contains($code, 'PAGE_ATTACHMENTS') => 'hooks',
      str_starts_with($code, 'DEPRECATED_') => 'deprecated',
      $code === 'LOAD_BY_PROPERTIES' => 'security',
      $code === 'VIEWS_NO_CACHE' => 'views',
      default => 'other',
    };
  }

  /**
   * Parses directory configuration into array.
   *
   * @param string $directories
   *   The directories configuration string.
   *
   * @return array<string>
   *   The parsed directory paths.
   */
  protected function parseDirectories(string $directories): array {
    return $this->filterScanDirectories(array_map('trim', explode("\n", $directories)));
  }

  /**
   * Finds files matching a pattern in a directory.
   *
   * @param string $directory
   *   The directory to search in.
   * @param string $pattern
   *   The file pattern to match.
   * @param array<string> $exclude_patterns
   *   Patterns to exclude from results.
   *
   * @return array<string>
   *   The matching file paths.
   */
  protected function findFiles(string $directory, string $pattern, array $exclude_patterns): array {
    $files = [];

    try {
      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS)
      );
    }
    catch (\Exception $e) {
      return $files;
    }

    foreach ($iterator as $file) {
      if (!$file->isFile()) {
        continue;
      }

      $filename = $file->getFilename();
      $filepath = $file->getPathname();

      // Check if matches pattern.
      $regex = '/^' . str_replace(
        ['\*', '\?'],
        ['.*', '.'],
        preg_quote($pattern, '/')
      ) . '$/';
      if (!preg_match($regex, $filename)) {
        continue;
      }

      if (!$this->isExcludedPath($filepath, $filename, $exclude_patterns)) {
        $files[] = $filepath;
      }
    }

    return $files;
  }

  /**
   * Calculates scores for all factors.
   *
   * @param array<string, mixed> $production_settings_results
   *   The production settings analysis results.
   * @param array<string, mixed> $cache_modules_results
   *   The cache modules analysis results.
   * @param array<string, mixed> $config_results
   *   The system configuration analysis results.
   * @param array<string, mixed> $code_results
   *   The code issues analysis results.
   * @param array<string, mixed> $perf_patterns_results
   *   The performance patterns analysis results.
   *
   * @return array<string, mixed>
   *   The calculated scores.
   */
  protected function calculateScores(
    array $production_settings_results,
    array $cache_modules_results,
    array $config_results,
    array $code_results,
    array $perf_patterns_results,
  ): array {
    return [
      'factors' => [
        'production_settings' => $this->calculateProductionSettingsScore($production_settings_results),
        'system_config' => $this->calculateSystemConfigScore($config_results),
        'cache_modules' => $this->calculateCacheModulesScore($cache_modules_results),
        'code_issues' => $this->calculateCodeIssuesScore($code_results),
        'performance_patterns' => $this->calculatePerformancePatternsScore($perf_patterns_results),
      ],
    ];
  }

  /**
   * Calculates the production settings score factor.
   *
   * Evaluates error display, Twig debug, and development module settings.
   * Each error reduces 25 points, warnings reduce 10 points.
   *
   * @param array<string, mixed> $results
   *   The production settings analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateProductionSettingsScore(array $results): array {
    $errors = $results['summary']['errors'] ?? 0;
    $warnings = $results['summary']['warnings'] ?? 0;
    $score = max(0, 100 - ($errors * 25) - ($warnings * 10));

    $issues = $errors + $warnings;
    $description = $issues === 0
      ? (string) $this->t('All production settings are correctly configured')
      : $this->plainText($this->t('@count production setting issue(s) found', ['@count' => $issues]));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['production_settings'],
      'label' => (string) $this->t('Production Settings'),
      'description' => $description,
    ];
  }

  /**
   * Calculates the system configuration score factor.
   *
   * Evaluates CSS/JS aggregation and page cache settings.
   * Each error reduces 33 points (3 errors = 0), warnings reduce 15 points.
   *
   * @param array<string, mixed> $results
   *   The system configuration analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateSystemConfigScore(array $results): array {
    $errors = $results['summary']['errors'] ?? 0;
    $warnings = $results['summary']['warnings'] ?? 0;
    $score = max(0, 100 - ($errors * 33) - ($warnings * 15));

    $description = $errors === 0 && $warnings === 0
      ? (string) $this->t('All system performance settings are properly configured')
      : $this->plainText($this->t('@errors critical issue(s) in configuration', [
        '@errors' => $errors,
      ]));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['system_config'],
      'label' => (string) $this->t('System Configuration'),
      'description' => $description,
    ];
  }

  /**
   * Calculates the cache modules score factor.
   *
   * Score based on required modules (primary, 80%) and optional modules
   * (bonus, 20%).
   *
   * @param array<string, mixed> $results
   *   The cache modules analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateCacheModulesScore(array $results): array {
    $stats = $results['stats'] ?? [];
    $required_count = $stats['required_count'] ?? 1;
    $required_missing = $stats['required_missing'] ?? 0;
    $installed_count = $stats['installed_count'] ?? 0;
    $total_modules = $stats['total_modules'] ?? 1;

    $required_installed = $required_count - $required_missing;
    $base_score = $required_count > 0
      ? (int) round(($required_installed / $required_count) * 80)
      : 80;
    $bonus_score = $total_modules > $required_count
      ? (int) round((($installed_count - $required_installed) / ($total_modules - $required_count)) * 20)
      : 20;
    $score = min(100, $base_score + $bonus_score);

    $description = $required_missing === 0
      ? $this->plainText($this->t('All required cache modules installed (@count/@total)', [
        '@count' => $installed_count,
        '@total' => $total_modules,
      ]))
      : $this->plainText($this->t('@missing required cache module(s) missing', ['@missing' => $required_missing]));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['cache_modules'],
      'label' => (string) $this->t('Cache Modules'),
      'description' => $description,
    ];
  }

  /**
   * Calculates the code issues score factor.
   *
   * Evaluates debug code and cache anti-patterns in custom code.
   * Each error reduces 10 points, warnings reduce 3 points.
   *
   * @param array<string, mixed> $results
   *   The code issues analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateCodeIssuesScore(array $results): array {
    $errors = $results['summary']['errors'] ?? 0;
    $warnings = $results['summary']['warnings'] ?? 0;
    $score = max(0, 100 - ($errors * 10) - ($warnings * 3));

    $description = $this->buildCodeIssuesDescription($results);

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['code_issues'],
      'label' => (string) $this->t('Code Analysis'),
      'description' => $description,
    ];
  }

  /**
   * Builds the description string for code issues score factor.
   *
   * @param array<string, mixed> $results
   *   The code issues analysis results.
   *
   * @return string
   *   The description string.
   */
  private function buildCodeIssuesDescription(array $results): string {
    $files_scanned = $results['stats']['files_scanned'] ?? 0;
    $debug_issues = $results['stats']['debug_issues'] ?? 0;
    $cache_issues = $results['stats']['cache_issues'] ?? 0;
    $total_issues = $results['stats']['issues_found'] ?? 0;

    if ($total_issues === 0) {
      return $this->plainText($this->t('No issues in @count files', ['@count' => $files_scanned]));
    }

    $parts = [];
    if ($debug_issues > 0) {
      $parts[] = $this->plainText($this->t('@count debug', ['@count' => $debug_issues]));
    }
    if ($cache_issues > 0) {
      $parts[] = $this->plainText($this->t('@count cache', ['@count' => $cache_issues]));
    }

    return $this->plainText($this->t('@issues issue(s): @details', [
      '@issues' => $total_issues,
      '@details' => implode(', ', $parts),
    ]));
  }

  /**
   * Calculates the performance patterns score factor.
   *
   * Evaluates N+1 queries, S3 issues, deprecated code, etc.
   * Each error reduces 15 points, warnings reduce 5 points.
   *
   * @param array<string, mixed> $results
   *   The performance patterns analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculatePerformancePatternsScore(array $results): array {
    $errors = $results['summary']['errors'] ?? 0;
    $warnings = $results['summary']['warnings'] ?? 0;
    $score = max(0, 100 - ($errors * 15) - ($warnings * 5));

    $description = $this->buildPerformancePatternsDescription($results);

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['performance_patterns'],
      'label' => (string) $this->t('Performance Anti-Patterns'),
      'description' => $description,
    ];
  }

  /**
   * Builds the description string for performance patterns score factor.
   *
   * @param array<string, mixed> $results
   *   The performance patterns analysis results.
   *
   * @return string
   *   The description string.
   */
  private function buildPerformancePatternsDescription(array $results): string {
    $files_scanned = $results['stats']['files_scanned'] ?? 0;
    $issues_found = $results['stats']['issues_found'] ?? 0;
    $categories = $results['stats']['categories'] ?? [];

    if ($issues_found === 0) {
      return $this->plainText($this->t('No anti-patterns in @count files', ['@count' => $files_scanned]));
    }

    $cat_parts = [];
    foreach ($categories as $cat => $count) {
      $cat_label = $this->getPerformanceCategoryLabel($cat);
      $cat_parts[] = $this->plainText($this->t('@count @cat', ['@count' => $count, '@cat' => $cat_label]));
    }

    return $this->plainText($this->t('@issues issue(s): @details', [
      '@issues' => $issues_found,
      '@details' => implode(', ', array_slice($cat_parts, 0, 3)),
    ]));
  }

  /**
   * Gets a human-readable label for a performance category.
   *
   * @param string $category
   *   The category key.
   *
   * @return string
   *   The human-readable label.
   */
  protected function getPerformanceCategoryLabel(string $category): string {
    return match ($category) {
      'n1_queries' => (string) $this->t('N+1'),
      'queries' => (string) $this->t('queries'),
      'security' => (string) $this->t('security'),
      's3_files' => (string) $this->t('S3/files'),
      'performance' => (string) $this->t('perf'),
      'hooks' => (string) $this->t('hooks'),
      'deprecated' => (string) $this->t('deprecated'),
      'views' => (string) $this->t('views'),
      default => $category,
    };
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The audit checks configuration.
   */
  public function getAuditChecks(): array {
    return [
      // =======================================================================
      // Sections that affect score - use faceted lists.
      // =======================================================================
      'production_issues' => [
        'label' => $this->t('Production Settings Issues'),
        'description' => $this->t('Critical issues: error display visible, Twig debug enabled, development modules active. These expose sensitive information and degrade performance.'),
        'file_key' => 'production_settings',
        'affects_score' => TRUE,
        'score_factor_key' => 'production_settings',
        'weight' => self::SCORE_WEIGHTS['production_settings'],
      ],
      'configuration_issues' => [
        'label' => $this->t('System Configuration Issues'),
        'description' => $this->t('Performance-critical settings that are misconfigured: CSS/JS aggregation disabled, page cache too low or disabled, Fast 404 not configured.'),
        'file_key' => 'configuration',
        'affects_score' => TRUE,
        'score_factor_key' => 'system_config',
        'weight' => self::SCORE_WEIGHTS['system_config'],
      ],
      'cache_modules_issues' => [
        'label' => $this->t('Cache Modules Issues'),
        'description' => $this->t('Required or recommended cache modules that are not installed.'),
        'file_key' => 'cache_modules',
        'affects_score' => TRUE,
        'score_factor_key' => 'cache_modules',
        'weight' => self::SCORE_WEIGHTS['cache_modules'],
      ],
      'code_issues' => [
        'label' => $this->t('Code Analysis Issues'),
        // The section description is a single paragraph string, so the label
        // is translated on its own and joined to the sentences.
        'description' => $this->t('Debug functions and cache anti-patterns found in custom PHP and Twig code.') . ' <strong>' . $this->t('Note:') . '</strong> ' . $this->t("Cache-related findings are heuristic recommendations. Drupal's cache metadata bubbles up from child elements, so a sub-element without explicit #cache may inherit it from a parent render array."),
        'file_key' => 'code_analysis',
        'affects_score' => TRUE,
        'score_factor_key' => 'code_issues',
        'weight' => self::SCORE_WEIGHTS['code_issues'],
      ],
      'performance_patterns' => [
        'label' => $this->t('Performance Anti-Patterns'),
        'description' => $this->t('N+1 queries, entity saves in loops, S3/remote file issues, queries in hooks, deprecated D7 functions, and missing access checks.') . ' <strong>' . $this->t('Note:') . '</strong> ' . $this->t('These results are based on heuristic static analysis (pattern matching) and may produce false positives. Each finding should be reviewed in context before making changes — not all detections require a fix.'),
        'file_key' => 'performance_patterns',
        'affects_score' => TRUE,
        'score_factor_key' => 'performance_patterns',
        'weight' => self::SCORE_WEIGHTS['performance_patterns'],
      ],
      // =======================================================================
      // Informational sections - use tables (no score impact).
      // =======================================================================
      'production_status' => [
        'label' => $this->t('Production Settings Status'),
        'description' => $this->t('Overview of all production-related settings and their current values.'),
        'file_key' => 'production_settings',
        'affects_score' => FALSE,
      ],
      'configuration_status' => [
        'label' => $this->t('System Configuration Status'),
        'description' => $this->t('Overview of all performance configuration settings.'),
        'file_key' => 'configuration',
        'affects_score' => FALSE,
      ],
      'cache_modules_status' => [
        'label' => $this->t('Cache Modules Status'),
        'description' => $this->t('Overview of cache modules and their installation status.'),
        'file_key' => 'cache_modules',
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
   *   The check data array.
   *
   * @return array<string, mixed>
   *   The render array for the check content.
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];
    $user_type = $data['user_type'] ?? 'mixed';

    return match ($check_id) {
      // Faceted lists for scoring sections.
      'production_issues' => $this->buildProductionIssues($files),
      'configuration_issues' => $this->buildConfigurationIssues($files),
      'cache_modules_issues' => $this->buildCacheModulesIssues($files),
      'code_issues' => $this->buildCodeIssues($files),
      'performance_patterns' => $this->buildPerformancePatternIssues($files),
      // Tables for informational sections.
      'production_status' => $this->buildProductionStatus($files),
      'configuration_status' => $this->buildConfigurationStatus($files),
      'cache_modules_status' => $this->buildCacheModulesStatus($files, $user_type),
      default => [],
    };
  }

  /**
   * Builds faceted list for production settings issues.
   *
   * @param array<string, mixed> $files
   *   The files data array.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildProductionIssues(array $files): array {
    $prod_data = $files['production_settings'] ?? [];

    return $this->buildFacetedIssueList(
      $prod_data['results'] ?? [],
      (string) $this->t('All production settings are correctly configured. Error display is hidden, Twig debug is disabled, and no development modules are active.'),
      fn(array $result): array => $this->buildSingleProductionIssue($result),
      $this->getCategoryFilter(),
    );
  }

  /**
   * Builds the faceted list of the errors and warnings of a section.
   *
   * @param array<int, array<string, mixed>> $results
   *   The result items of the section.
   * @param string $success_message
   *   The message shown when no error or warning is left.
   * @param callable $map_issue
   *   Maps one result item to an issue render array.
   * @param array<string, array<string, string>> $filters
   *   The filter definitions of the list.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function buildFacetedIssueList(array $results, string $success_message, callable $map_issue, array $filters): array {
    // Filter only issues (errors and warnings).
    $issue_results = array_filter($results, fn($r) => in_array($r['severity'] ?? '', ['error', 'warning'], TRUE));

    if (empty($issue_results)) {
      return [
        'message' => $this->ui->message($success_message, 'success'),
      ];
    }

    return [
      'list' => $this->ui->issueList(
        array_map($map_issue, array_values($issue_results)),
        (string) $this->t('No issues match the selected filters.'),
        $filters
      ),
    ];
  }

  /**
   * Gets the category filter definition of the issue lists.
   *
   * @return array<string, array<string, string>>
   *   The filter definitions.
   */
  private function getCategoryFilter(): array {
    return [
      'category' => [
        'label' => (string) $this->t('Category'),
        'attribute' => 'data-category',
      ],
    ];
  }

  /**
   * Builds a single production issue for the issue list.
   *
   * @param array<string, mixed> $result
   *   The result item from analysis.
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildSingleProductionIssue(array $result): array {
    $code = $result['code'] ?? '';
    $details = $result['details'] ?? [];
    $category = $this->getProductionIssueCategory($code);
    $description = $this->buildProductionIssueDescription($result['message'] ?? '', $details);
    $file = $details['setting'] ?? $details['module'] ?? '';

    return $this->ui->issue([
      'severity' => $result['severity'] ?? 'warning',
      'code' => $code,
      'label' => $this->getIssueLabel($code, $details),
      'file' => $file,
      'description' => $description,
      'tags' => [$category, 'production'],
      'custom_data' => [
        'category' => $category,
        'setting' => $details['setting'] ?? '',
      ],
    ]);
  }

  /**
   * Builds the description for a production issue.
   *
   * @param string $message
   *   The base message.
   * @param array<string, mixed> $details
   *   The result details.
   *
   * @return string
   *   The full description.
   */
  private function buildProductionIssueDescription(string $message, array $details): string {
    // The issue description is markup: escape the plain text values.
    if (!empty($details['recommendation'])) {
      return Html::escape($message) . ' ' . Html::escape((string) $details['recommendation']);
    }
    if (!empty($details['fix'])) {
      return Html::escape($message) . ' ' . Html::escape((string) $details['fix']);
    }
    return Html::escape($message);
  }

  /**
   * Determines the category for a production issue code.
   *
   * @param string $code
   *   The issue code.
   *
   * @return string
   *   The category: 'modules', 'twig', 'logging', or 'settings'.
   */
  private function getProductionIssueCategory(string $code): string {
    return match (TRUE) {
      str_contains($code, 'MODULE') => 'modules',
      str_contains($code, 'TWIG') => 'twig',
      str_contains($code, 'ERROR') => 'logging',
      default => 'settings',
    };
  }

  /**
   * Builds table for production settings status (informational).
   *
   * @param array<string, mixed> $files
   *   The files data array.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildProductionStatus(array $files): array {
    $prod_data = $files['production_settings'] ?? [];
    $results = $prod_data['results'] ?? [];

    $rows = [];
    $rows[] = $this->buildErrorDisplayRow($results);
    $rows[] = $this->buildTwigSettingRow($results, 'TWIG_DEBUG', (string) $this->t('Twig Debug'), 'error', (string) $this->t('Exposes template paths'));
    $rows[] = $this->buildTwigSettingRow($results, 'TWIG_AUTO_RELOAD', (string) $this->t('Twig Auto-reload'), 'warning', (string) $this->t('Impacts performance'));
    $rows = array_merge($rows, $this->buildDevModuleRows($results));

    $headers = [
      (string) $this->t('Setting'),
      (string) $this->t('Status'),
      (string) $this->t('Notes'),
    ];

    return ['table' => $this->ui->table($headers, $rows)];
  }

  /**
   * Builds the error display status row.
   *
   * @param array<int, array<string, mixed>> $results
   *   The production settings results.
   *
   * @return array<string, mixed>
   *   The table row render array.
   */
  private function buildErrorDisplayRow(array $results): array {
    $error_result = $this->findResultByCode($results, ['ERROR_DISPLAY_HIDDEN', 'ERROR_DISPLAY_VISIBLE']);
    $error_hidden = ($error_result['code'] ?? '') === 'ERROR_DISPLAY_HIDDEN';
    $error_value = $error_result['details']['value'] ?? 'unknown';

    $error_display_labels = [
      'hide' => (string) $this->t('Hidden'),
      'some' => (string) $this->t('Errors and warnings'),
      'all' => (string) $this->t('All messages'),
      'verbose' => (string) $this->t('All with backtrace'),
    ];

    return $this->ui->row([
      (string) $this->t('Error Display'),
      $this->ui->cell(
        $error_display_labels[$error_value] ?? $error_value,
        ['status' => $error_hidden ? 'ok' : 'error']
      ),
      $error_hidden ? (string) $this->t('Correctly hidden') : (string) $this->t('Visible to users'),
    ]);
  }

  /**
   * Builds a Twig setting status row.
   *
   * @param array<int, array<string, mixed>> $results
   *   The production settings results.
   * @param string $code_prefix
   *   The result code prefix (e.g. 'TWIG_DEBUG').
   * @param string $label
   *   The setting label.
   * @param string $enabled_severity
   *   The severity when setting is enabled ('error' or 'warning').
   * @param string $enabled_note
   *   The note text when setting is enabled.
   *
   * @return array<string, mixed>
   *   The table row render array.
   */
  private function buildTwigSettingRow(array $results, string $code_prefix, string $label, string $enabled_severity, string $enabled_note): array {
    $result = $this->findResultByCode($results, [$code_prefix . '_DISABLED', $code_prefix . '_ENABLED']);
    $is_disabled = ($result['code'] ?? '') === $code_prefix . '_DISABLED';

    return $this->ui->row([
      $label,
      $this->ui->cell(
        $is_disabled ? (string) $this->t('Disabled') : (string) $this->t('Enabled'),
        ['status' => $is_disabled ? 'ok' : $enabled_severity]
      ),
      $is_disabled ? (string) $this->t('Production safe') : $enabled_note,
    ]);
  }

  /**
   * Builds development module status rows.
   *
   * @param array<int, array<string, mixed>> $results
   *   The production settings results.
   *
   * @return array<int, array<string, mixed>>
   *   The table row render arrays.
   */
  private function buildDevModuleRows(array $results): array {
    $dev_modules = [
      'DEVEL_MODULE_ENABLED' => ['name' => 'Devel', 'severity' => 'warning'],
      'KINT_MODULE_ENABLED' => ['name' => 'Kint', 'severity' => 'warning'],
      'WEBPROFILER_MODULE_ENABLED' => ['name' => 'Webprofiler', 'severity' => 'error'],
    ];

    $rows = [];
    foreach ($dev_modules as $code => $info) {
      $module_result = $this->findResultByCode($results, [$code]);
      $is_enabled = !empty($module_result);

      $rows[] = $this->ui->row([
        (string) $this->t('@module Module', ['@module' => $info['name']]),
        $this->ui->cell(
          $is_enabled ? (string) $this->t('Enabled') : (string) $this->t('Not installed'),
          ['status' => $is_enabled ? $info['severity'] : 'ok']
        ),
        $is_enabled ? (string) $this->t('Should be disabled in production') : (string) $this->t('Not active'),
      ]);
    }

    return $rows;
  }

  /**
   * Gets a human-readable label for an issue code.
   *
   * @param string $code
   *   The issue code.
   * @param array<string, mixed> $details
   *   The issue details array.
   *
   * @return string
   *   The human-readable label.
   */
  protected function getIssueLabel(string $code, array $details): string {
    return match ($code) {
      'ERROR_DISPLAY_VISIBLE' => (string) $this->t('Error Display Visible'),
      'TWIG_DEBUG_ENABLED' => (string) $this->t('Twig Debug Enabled'),
      'TWIG_AUTO_RELOAD_ENABLED' => (string) $this->t('Twig Auto-reload Enabled'),
      'DEVEL_MODULE_ENABLED' => (string) $this->t('Devel Module Active'),
      'KINT_MODULE_ENABLED' => (string) $this->t('Kint Module Active'),
      'WEBPROFILER_MODULE_ENABLED' => (string) $this->t('Webprofiler Module Active'),
      'CSS_AGGREGATION_DISABLED' => (string) $this->t('CSS Aggregation Disabled'),
      'JS_AGGREGATION_DISABLED' => (string) $this->t('JavaScript Aggregation Disabled'),
      'PAGE_CACHE_DISABLED' => (string) $this->t('Browser and Proxy Caching Disabled'),
      'PAGE_CACHE_BELOW_RECOMMENDED' => (string) $this->t('Page Cache Below Threshold'),
      'FAST_404_DISABLED' => (string) $this->t('Fast 404 Not Configured'),
      'CACHE_MODULE_MISSING' => $details['label'] ?? (string) $this->t('Cache Module Missing'),
      default => $details['label'] ?? $code,
    };
  }

  /**
   * Builds faceted list for cache modules issues.
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis result files structure.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildCacheModulesIssues(array $files): array {
    $cache_data = $files['cache_modules'] ?? [];

    return $this->buildFacetedIssueList(
      $cache_data['results'] ?? [],
      (string) $this->t('All required and recommended cache modules are installed.'),
      fn(array $result): array => $this->buildSingleCacheModuleIssue($result),
      [
        'priority' => [
          'label' => (string) $this->t('Priority'),
          'attribute' => 'data-priority',
        ],
      ],
    );
  }

  /**
   * Builds a single cache module issue for the issue list.
   *
   * @param array<string, mixed> $result
   *   The result item from analysis.
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildSingleCacheModuleIssue(array $result): array {
    $details = $result['details'] ?? [];
    $is_required = !empty($details['required']);
    $priority_label = $is_required ? 'required' : 'recommended';
    $module = $details['module'] ?? '';
    $label = $details['label'] ?? $module;
    $description = $details['description'] ?? Html::escape($result['message'] ?? '');

    return $this->ui->issue([
      'severity' => $result['severity'] ?? 'warning',
      'code' => $result['code'] ?? 'CACHE_MODULE_MISSING',
      'label' => $label,
      'file' => $module,
      'description' => $description,
      'tags' => [$priority_label, 'cache'],
      'custom_data' => [
        'priority' => $priority_label,
        'module' => $module,
      ],
    ]);
  }

  /**
   * Builds table for cache modules status (informational).
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis result files structure.
   * @param string $user_type
   *   The user type ('anonymous', 'registered', or 'mixed').
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildCacheModulesStatus(array $files, string $user_type): array {
    $cache_data = $files['cache_modules'] ?? [];
    $results = $cache_data['results'] ?? [];
    $stats = $cache_data['stats'] ?? [];

    $content = [];
    $content['info'] = $this->ui->message(
      $this->buildCacheModulesInfoMessage($user_type, $stats),
      'info'
    );

    $rows = array_map(
      fn(array $result): array => $this->buildCacheModuleStatusRow($result),
      $results
    );

    $headers = [
      $this->ui->header((string) $this->t('Status'), 'center'),
      (string) $this->t('Priority'),
      (string) $this->t('Module'),
      (string) $this->t('Description'),
    ];

    $content['table'] = $this->ui->table($headers, $rows);

    return $content;
  }

  /**
   * Builds the info message for cache modules status.
   *
   * @param string $user_type
   *   The user type ('anonymous', 'registered', or 'mixed').
   * @param array<string, mixed> $stats
   *   The cache modules statistics.
   *
   * @return string
   *   The formatted info message.
   */
  private function buildCacheModulesInfoMessage(string $user_type, array $stats): string {
    $user_type_labels = [
      'anonymous' => (string) $this->t('Anonymous users'),
      'registered' => (string) $this->t('Registered users'),
      'mixed' => (string) $this->t('Mixed (anonymous + registered)'),
    ];

    $message = (string) $this->t('User type configuration: @type (from Modules Analysis settings). Installed: @installed/@total modules.', [
      '@type' => $user_type_labels[$user_type] ?? $user_type,
      '@installed' => $stats['installed_count'] ?? 0,
      '@total' => $stats['total_modules'] ?? 0,
    ]);

    return $message;
  }

  /**
   * Builds a single cache module status table row.
   *
   * @param array<string, mixed> $result
   *   The result item from analysis.
   *
   * @return array<string, mixed>
   *   The table row render array.
   */
  private function buildCacheModuleStatusRow(array $result): array {
    $details = $result['details'] ?? [];
    $is_installed = !empty($details['installed']);
    $is_required = !empty($details['required']);
    $acknowledged = !empty($details['acknowledged']);

    $status_icon = $is_installed ? $this->ui->icon('check') : $this->ui->icon('cross');
    $priority_badge = $this->getCacheModulePriorityBadge($is_installed, $is_required, $acknowledged);

    return $this->ui->row([
      $this->ui->cell($status_icon, ['align' => 'center']),
      $priority_badge,
      $this->ui->itemName((string) ($details['label'] ?? ''), (string) ($details['module'] ?? '')),
      $details['description'] ?? '',
    ]);
  }

  /**
   * Gets the priority badge for a cache module.
   *
   * @param bool $is_installed
   *   Whether the module is installed.
   * @param bool $is_required
   *   Whether the module is required.
   * @param bool $acknowledged
   *   Whether the missing module is declared as not needed.
   *
   * @return string
   *   The badge markup string.
   */
  private function getCacheModulePriorityBadge(bool $is_installed, bool $is_required, bool $acknowledged): string {
    if ($is_installed) {
      return $this->ui->badge((string) $this->t('Installed'), 'success');
    }

    if ($acknowledged) {
      return $this->ui->badge((string) $this->t('Not needed'), 'info');
    }

    return $is_required
      ? $this->ui->badge((string) $this->t('Required'), 'error')
      : $this->ui->badge((string) $this->t('Recommended'), 'info');
  }

  /**
   * Builds faceted list for configuration issues.
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis result files structure.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildConfigurationIssues(array $files): array {
    $config_data = $files['configuration'] ?? [];

    return $this->buildFacetedIssueList(
      $config_data['results'] ?? [],
      (string) $this->t('All performance configuration settings are correctly configured.'),
      fn(array $result): array => $this->buildSingleConfigurationIssue($result),
      $this->getCategoryFilter(),
    );
  }

  /**
   * Builds a single configuration issue for the issue list.
   *
   * @param array<string, mixed> $result
   *   The result item from analysis.
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildSingleConfigurationIssue(array $result): array {
    $code = $result['code'] ?? '';
    $details = $result['details'] ?? [];
    $category = $this->getConfigurationIssueCategory($code);

    return $this->ui->issue([
      'severity' => $result['severity'] ?? 'warning',
      'code' => $code,
      'label' => $this->getIssueLabel($code, $details),
      'file' => $details['setting'] ?? '',
      'description' => Html::escape($result['message'] ?? ''),
      'tags' => [$category, 'performance'],
      'custom_data' => [
        'category' => $category,
        'setting' => $details['setting'] ?? '',
      ],
    ]);
  }

  /**
   * Determines the category for a configuration issue code.
   *
   * @param string $code
   *   The issue code.
   *
   * @return string
   *   The category: 'aggregation', 'cache', 'fast404', or 'config'.
   */
  private function getConfigurationIssueCategory(string $code): string {
    return match (TRUE) {
      str_contains($code, 'CSS'), str_contains($code, 'JS') => 'aggregation',
      str_contains($code, 'CACHE') => 'cache',
      str_contains($code, '404') => 'fast404',
      default => 'config',
    };
  }

  /**
   * Builds table for configuration status (informational).
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis result files structure.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildConfigurationStatus(array $files): array {
    $config_data = $files['configuration'] ?? [];
    $results = $config_data['results'] ?? [];

    $rows = [];
    $rows[] = $this->buildAggregationStatusRow($results, 'CSS', (string) $this->t('CSS Aggregation'));
    $rows[] = $this->buildAggregationStatusRow($results, 'JS', (string) $this->t('JavaScript Aggregation'));

    $cache_row_data = $this->buildPageCacheStatusRow($results);
    $rows[] = $cache_row_data['row'];
    $recommended = $cache_row_data['recommended'];

    $rows[] = $this->buildFast404StatusRow($results);

    $headers = [
      (string) $this->t('Setting'),
      (string) $this->t('Value'),
      (string) $this->t('Notes'),
    ];

    return [
      'table' => $this->ui->table($headers, $rows),
      'thresholds' => $this->ui->message(
        (string) $this->t('Configured recommended cache max-age: @recommended (configurable in Performance Analysis settings)', [
          '@recommended' => $this->formatDuration($recommended),
        ]),
        'info'
      ),
    ];
  }

  /**
   * Builds a CSS/JS aggregation status row.
   *
   * @param array<int, array<string, mixed>> $results
   *   The configuration results.
   * @param string $type
   *   The aggregation type: 'CSS' or 'JS'.
   * @param string $label
   *   The row label text.
   *
   * @return array<string, mixed>
   *   The table row render array.
   */
  private function buildAggregationStatusRow(array $results, string $type, string $label): array {
    $result = $this->findResultByCode($results, [$type . '_AGGREGATION_ENABLED', $type . '_AGGREGATION_DISABLED']);
    $is_enabled = ($result['code'] ?? '') === $type . '_AGGREGATION_ENABLED';

    return $this->ui->row([
      $label,
      $this->ui->cell(
        $is_enabled ? (string) $this->t('Enabled') : (string) $this->t('Disabled'),
        ['status' => $is_enabled ? 'ok' : 'error']
      ),
      $is_enabled
        ? (string) $this->t('Reducing HTTP requests')
        : (string) $this->t('Multiple HTTP requests for @type', ['@type' => $type]),
    ]);
  }

  /**
   * Builds the page cache status row.
   *
   * @param array<int, array<string, mixed>> $results
   *   The configuration results.
   *
   * @return array{row: array<string, mixed>, recommended: int}
   *   The table row and recommended value.
   */
  private function buildPageCacheStatusRow(array $results): array {
    $cache_result = $this->findResultByCode($results, [
      'PAGE_CACHE_OK',
      'PAGE_CACHE_BELOW_RECOMMENDED',
      'PAGE_CACHE_DISABLED',
    ]);
    $cache_value = $cache_result['details']['value'] ?? 0;
    $cache_level = $cache_result['details']['level'] ?? 'unknown';
    $recommended = $cache_result['details']['recommended'] ?? $this->getRecommendedCacheMaxAge();

    $cache_status = $cache_level === 'ok' ? 'ok' : 'error';
    $cache_note = match ($cache_level) {
      'ok' => (string) $this->t('Meets threshold (@recommended)', ['@recommended' => $this->formatDuration($recommended)]),
      'below_recommended' => (string) $this->t('Below threshold (@recommended)', ['@recommended' => $this->formatDuration($recommended)]),
      default => (string) $this->t('Browser and proxy caching disabled'),
    };

    return [
      'row' => $this->ui->row([
        (string) $this->t('Page Cache Max-Age'),
        $this->ui->cell($this->formatDuration($cache_value), ['status' => $cache_status]),
        $cache_note,
      ]),
      'recommended' => $recommended,
    ];
  }

  /**
   * Builds the Fast 404 status row.
   *
   * @param array<int, array<string, mixed>> $results
   *   The configuration results.
   *
   * @return array<string, mixed>
   *   The table row render array.
   */
  private function buildFast404StatusRow(array $results): array {
    $fast404_result = $this->findResultByCode($results, ['FAST_404_ENABLED', 'FAST_404_DISABLED']);
    $fast404_enabled = ($fast404_result['code'] ?? '') === 'FAST_404_ENABLED';

    return $this->ui->row([
      (string) $this->t('Fast 404'),
      $this->ui->cell(
        $fast404_enabled ? (string) $this->t('Enabled') : (string) $this->t('Disabled'),
        ['status' => $fast404_enabled ? 'ok' : 'warning']
      ),
      $fast404_enabled ? (string) $this->t('Quick handling of missing files') : (string) $this->t('Full bootstrap for 404s'),
    ]);
  }

  /**
   * Builds faceted list for code analysis issues.
   *
   * @param array<string, mixed> $files
   *   The files data array.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildCodeIssues(array $files): array {
    $code_data = $files['code_analysis'] ?? [];
    $results = $code_data['results'] ?? [];
    $stats = $code_data['stats'] ?? [];

    // Filter out the "no issues" result.
    $issue_results = array_filter($results, fn($r) => ($r['code'] ?? '') !== 'NO_CODE_ISSUES');

    if (empty($issue_results)) {
      return $this->buildCodeIssuesEmptyState($stats);
    }

    $issues = array_map(
      fn(array $result): array => $this->buildCodeIssueItem($result),
      array_values($issue_results)
    );

    $content = [];
    $content['stats'] = $this->buildCodeIssuesStatsMessage($stats);
    $content['list'] = $this->ui->issueList(
      $issues,
      (string) $this->t('No issues match the selected filters.'),
      $this->getCodeIssueFilters()
    );

    return $content;
  }

  /**
   * Builds the empty state for code issues section.
   *
   * @param array<string, mixed> $stats
   *   The code analysis statistics.
   *
   * @return array<string, mixed>
   *   The render array with success message.
   */
  private function buildCodeIssuesEmptyState(array $stats): array {
    $dirs = implode(', ', $stats['directories'] ?? []);
    return [
      'message' => $this->ui->message(
        (string) $this->t('No debug code or cache issues found in @count scanned files. Directories: @dirs', [
          '@count' => $stats['files_scanned'] ?? 0,
          '@dirs' => $dirs,
        ]),
        'success'
      ),
    ];
  }

  /**
   * Builds a single code issue UI item.
   *
   * @param array<string, mixed> $result
   *   The result item data.
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildCodeIssueItem(array $result): array {
    $code = $result['code'] ?? '';
    $details = $result['details'] ?? [];
    $file = $details['file'] ?? '';
    $category = $this->getCodeCategory($code);
    $file_type = str_ends_with($file, '.twig') ? 'twig' : 'php';
    $description = $this->buildIssueDescriptionWithRecommendation($result['message'] ?? '', $details);

    return $this->ui->issue([
      'severity' => $result['severity'] ?? 'notice',
      'code' => $code,
      'label' => $this->getCodeIssueLabel($code),
      'file' => $file,
      'line' => $details['line'] ?? 0,
      'description' => $description,
      'tags' => [$category, $file_type],
      'code_snippet' => $this->buildCodeSnippet($details['code_context'] ?? []),
      'custom_data' => [
        'category' => $category,
        'file_type' => $file_type,
      ],
    ]);
  }

  /**
   * Gets the custom filter definitions for code issues.
   *
   * @return array<string, array<string, string>>
   *   The filter definitions.
   */
  private function getCodeIssueFilters(): array {
    return [
      'category' => [
        'label' => (string) $this->t('Category'),
        'attribute' => 'data-category',
      ],
      'file_type' => [
        'label' => (string) $this->t('File Type'),
        'attribute' => 'data-file_type',
      ],
    ];
  }

  /**
   * Builds the statistics info message for code issues.
   *
   * @param array<string, mixed> $stats
   *   The code analysis statistics.
   *
   * @return array<string, mixed>
   *   The message render array.
   */
  private function buildCodeIssuesStatsMessage(array $stats): array {
    $dirs = implode(', ', $stats['directories'] ?? []);
    return $this->ui->message(
      (string) $this->t('@files files scanned | @debug debug issues | @cache cache issues | Directories: @dirs', [
        '@files' => $stats['files_scanned'] ?? 0,
        '@debug' => $stats['debug_issues'] ?? 0,
        '@cache' => $stats['cache_issues'] ?? 0,
        '@dirs' => $dirs,
      ]),
      'info'
    );
  }

  /**
   * Builds faceted list for performance pattern issues.
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis result files structure.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildPerformancePatternIssues(array $files): array {
    $perf_data = $files['performance_patterns'] ?? [];
    $results = $perf_data['results'] ?? [];
    $stats = $perf_data['stats'] ?? [];

    // Filter out the "no issues" result.
    $issue_results = array_filter($results, fn($r) => ($r['code'] ?? '') !== 'NO_PERF_ISSUES');

    if (empty($issue_results)) {
      $dirs = implode(', ', $stats['directories'] ?? []);
      return [
        'message' => $this->ui->message(
        (string) $this->t('No performance anti-patterns found in @count scanned files. Directories: @dirs', [
          '@count' => $stats['files_scanned'] ?? 0,
          '@dirs' => $dirs,
        ]),
        'success'
        ),
      ];
    }

    $issues = [];
    foreach ($issue_results as $result) {
      $issues[] = $this->buildSinglePerformanceIssue($result);
    }

    $content = [];
    $content['stats'] = $this->buildPerformanceStatsSummary($stats);
    $content['list'] = $this->ui->issueList(
      $issues,
      (string) $this->t('No issues match the selected filters.'),
      [
        'category' => [
          'label' => (string) $this->t('Category'),
          'attribute' => 'data-category',
        ],
        'file_type' => [
          'label' => (string) $this->t('File Type'),
          'attribute' => 'data-file_type',
        ],
      ]
    );

    return $content;
  }

  /**
   * Builds a single performance pattern issue for the issue list.
   *
   * @param array<string, mixed> $result
   *   The result item from analysis.
   *
   * @return array<string, mixed>
   *   The issue render array.
   */
  private function buildSinglePerformanceIssue(array $result): array {
    $code = $result['code'] ?? '';
    $details = $result['details'] ?? [];
    $file = $details['file'] ?? '';
    $category = $details['category'] ?? $this->getPerformanceCategory($code);
    $file_type = $this->detectFileType($file);
    $description = $this->buildIssueDescriptionWithRecommendation($result['message'] ?? '', $details);

    return $this->ui->issue([
      'severity' => $result['severity'] ?? 'warning',
      'code' => $code,
      'label' => $this->getPerfPatternLabel($code),
      'file' => $file,
      'line' => $details['line'] ?? 0,
      'description' => $description,
      'tags' => [$category, $file_type],
      'code_snippet' => $this->buildCodeSnippet($details['code_context'] ?? []),
      'custom_data' => [
        'category' => $category,
        'file_type' => $file_type,
      ],
    ]);
  }

  /**
   * Builds an issue description appending recommendation if available.
   *
   * @param string $message
   *   The base message.
   * @param array<string, mixed> $details
   *   The result details.
   *
   * @return string
   *   The full description with recommendation appended.
   */
  private function buildIssueDescriptionWithRecommendation(string $message, array $details): string {
    // The issue description is markup: escape the plain text message.
    if (!empty($details['recommendation'])) {
      return Html::escape($message) . ' ' . (string) $this->t('Recommendation: @rec', ['@rec' => $details['recommendation']]);
    }
    return Html::escape($message);
  }

  /**
   * Detects the file type based on file extension.
   *
   * @param string $file
   *   The file path.
   *
   * @return string
   *   The file type: 'module', 'yml', or 'php'.
   */
  private function detectFileType(string $file): string {
    if (str_ends_with($file, '.module')) {
      return 'module';
    }
    if (str_ends_with($file, '.yml')) {
      return 'yml';
    }
    return 'php';
  }

  /**
   * Builds the stats summary message for performance patterns.
   *
   * @param array<string, mixed> $stats
   *   The scan statistics.
   *
   * @return array<string, mixed>
   *   A message render array.
   */
  private function buildPerformanceStatsSummary(array $stats): array {
    $dirs = implode(', ', $stats['directories'] ?? []);
    $cat_parts = [];
    foreach ($stats['categories'] ?? [] as $cat => $count) {
      $cat_label = $this->getPerformanceCategoryLabel($cat);
      $cat_parts[] = $this->plainText($this->t('@count @cat', ['@count' => $count, '@cat' => $cat_label]));
    }
    $cat_summary = !empty($cat_parts) ? ' | ' . implode(', ', $cat_parts) : '';

    return $this->ui->message(
      (string) $this->t('@files files scanned | @issues potential issues found@categories | Directories: @dirs | These are heuristic recommendations — review each in context before acting.', [
        '@files' => $stats['files_scanned'] ?? 0,
        '@issues' => $stats['issues_found'] ?? 0,
        '@categories' => $cat_summary,
        '@dirs' => $dirs,
      ]),
      'info'
    );
  }

  /**
   * Gets a human-readable label for a performance pattern issue code.
   */
  protected function getPerfPatternLabel(string $code): string {
    return match ($code) {
      // N+1 queries.
      'N1_ENTITY_LOAD' => (string) $this->t('N+1 Entity Load'),
      'N1_REFERENCED_ENTITIES' => (string) $this->t('N+1 Referenced Entities'),
      'SAVE_IN_LOOP' => (string) $this->t('Save in Loop'),
      // Query issues.
      'QUERY_NO_RANGE' => (string) $this->t('Query Without Range'),
      'DB_SELECT_NO_LIMIT' => (string) $this->t('DB Select No Limit'),
      'MISSING_ACCESS_CHECK' => (string) $this->t('Missing Access Check'),
      // S3/File issues.
      'GETIMAGESIZE_REMOTE' => (string) $this->t('getimagesize() Remote'),
      'FILE_GET_CONTENTS_VARIABLE' => (string) $this->t('file_get_contents() Variable'),
      'REALPATH_USAGE' => (string) $this->t('realpath() Usage'),
      'FOPEN_VARIABLE' => (string) $this->t('fopen() Variable'),
      'IS_FILE_VARIABLE' => (string) $this->t('is_file() Variable'),
      // Hook issues.
      'QUERY_IN_PREPROCESS' => (string) $this->t('Query in Preprocess'),
      'QUERY_IN_PAGE_ATTACHMENTS' => (string) $this->t('Query in Page Attachments'),
      // Static services.
      'STATIC_SERVICE_IN_LOOP' => (string) $this->t('Static Service in Loop'),
      // Deprecated D7.
      'DEPRECATED_NODE_LOAD' => (string) $this->t('node_load() Deprecated'),
      'DEPRECATED_USER_LOAD' => (string) $this->t('user_load() Deprecated'),
      'DEPRECATED_ENTITY_LOAD' => (string) $this->t('entity_load() Deprecated'),
      'DEPRECATED_DB_QUERY' => (string) $this->t('db_query() Deprecated'),
      'DEPRECATED_DB_SELECT' => (string) $this->t('db_select() Deprecated'),
      // Security.
      'LOAD_BY_PROPERTIES' => (string) $this->t('loadByProperties() No Access'),
      // Views.
      'VIEWS_NO_CACHE' => (string) $this->t('Views No Cache'),
      default => $code,
    };
  }

  /**
   * Gets the category for a code issue.
   */
  protected function getCodeCategory(string $code): string {
    // Debug categories.
    $debug_codes = [
      'DEBUG_DPM', 'DEBUG_DSM', 'DEBUG_DVM', 'DEBUG_DPR', 'DEBUG_DPQ',
      'DEBUG_DARGS', 'DEBUG_DDEBUG_BACKTRACE', 'DEBUG_KPR',
      'DEBUG_KINT', 'DEBUG_KSM', 'DEBUG_KINT_STATIC',
      'DEBUG_DD', 'DEBUG_DUMP',
      'DEBUG_VAR_DUMP', 'DEBUG_PRINT_R', 'DEBUG_VAR_EXPORT_ECHO',
      'DEBUG_PRINT_BACKTRACE', 'DEBUG_BACKTRACE_OUTPUT',
      'DEBUG_ERROR_LOG_DUMP',
      'TWIG_DEBUG_DUMP', 'TWIG_DEBUG_KINT', 'TWIG_DEBUG_DEVEL', 'TWIG_DEBUG_CONTEXT',
    ];

    if (in_array($code, $debug_codes, TRUE)) {
      return 'debug';
    }

    return 'cache';
  }

  /**
   * Gets a human-readable label for a code issue.
   */
  protected function getCodeIssueLabel(string $code): string {
    return match ($code) {
      // Debug codes.
      'DEBUG_DPM' => 'dpm()',
      'DEBUG_DSM' => 'dsm()',
      'DEBUG_DVM' => 'dvm()',
      'DEBUG_DPR' => 'dpr()',
      'DEBUG_DPQ' => 'dpq()',
      'DEBUG_DARGS' => 'dargs()',
      'DEBUG_DDEBUG_BACKTRACE' => 'ddebug_backtrace()',
      'DEBUG_KPR' => 'kpr()',
      'DEBUG_KINT' => 'kint()',
      'DEBUG_KSM' => 'ksm()',
      'DEBUG_KINT_STATIC' => 'Kint::d()',
      'DEBUG_DD' => 'dd()',
      'DEBUG_DUMP' => 'dump()',
      'DEBUG_VAR_DUMP' => 'var_dump()',
      'DEBUG_PRINT_R' => 'print_r()',
      'DEBUG_VAR_EXPORT_ECHO' => (string) $this->t('var_export() echo'),
      'DEBUG_PRINT_BACKTRACE' => 'debug_print_backtrace()',
      'DEBUG_BACKTRACE_OUTPUT' => (string) $this->t('debug_backtrace() output'),
      'DEBUG_ERROR_LOG_DUMP' => (string) $this->t('error_log() with dump'),
      'TWIG_DEBUG_DUMP' => '{{ dump() }}',
      'TWIG_DEBUG_KINT' => '{{ kint() }}',
      'TWIG_DEBUG_DEVEL' => '{{ devel_dump() }}',
      'TWIG_DEBUG_CONTEXT' => (string) $this->t('_context output'),
      // Cache codes.
      'CACHE_MAX_AGE_ZERO' => (string) $this->t('Cache max-age 0'),
      'CACHE_DISABLED_ASSIGNMENT' => (string) $this->t('Cache disabled'),
      'PAGE_CACHE_KILL_SWITCH' => (string) $this->t('Kill switch triggered'),
      'CACHE_DISABLED_PREVIEW' => (string) $this->t('Cache disabled (preview)'),
      'CACHE_CLEAR_ALL' => (string) $this->t('Cache clear all'),
      'TWIG_CACHE_ZERO' => (string) $this->t('Twig cache 0'),
      'GENERIC_NODE_LIST_TAG' => (string) $this->t('Generic node_list tag'),
      'GENERIC_TAXONOMY_LIST_TAG' => (string) $this->t('Generic taxonomy tag'),
      'GENERIC_USER_LIST_TAG' => (string) $this->t('Generic user_list tag'),
      'GENERIC_CONFIG_TAG' => (string) $this->t('Generic config tag'),
      'RENDERED_TAG_USED' => (string) $this->t('Rendered tag used'),
      'PERMANENT_CACHE_NO_TAGS' => (string) $this->t('Permanent cache no tags'),
      'USER_DATA_NO_CONTEXT' => (string) $this->t('User data no context'),
      'MARKUP_WITHOUT_CACHE' => (string) $this->t('Markup without cache'),
      'TIME_IN_RENDER' => (string) $this->t('Time in render'),
      'REQUEST_DATA_IN_RENDER' => (string) $this->t('Request data in render'),
      'SESSION_DATA_IN_RENDER' => (string) $this->t('Session data in render'),
      'CACHE_PERMANENT' => 'Cache::PERMANENT',
      'ENTITY_QUERY_NO_CACHE_TAG' => (string) $this->t('EntityQuery no cache tag'),
      'ALTER_WITHOUT_CACHE_BUBBLE' => (string) $this->t('Alter without cache bubble'),
      'DRUPAL_STATIC_RESET_ALL' => 'drupal_static_reset()',
      'TWIG_RAW_POSSIBLE_USER' => (string) $this->t('Twig raw user input'),
      default => $code,
    };
  }

  /**
   * Builds a code snippet render array from code context.
   *
   * @param array<string, mixed> $code_context
   *   The code context array with 'lines' and optional 'highlight_line'.
   *
   * @return array<string, mixed>|null
   *   The render array, or NULL if no lines provided.
   */
  protected function buildCodeSnippet(array $code_context): ?array {
    if (empty($code_context['lines'])) {
      return NULL;
    }

    return $this->ui->code(
      $code_context['lines'],
      [
        'highlight_line' => $code_context['highlight_line'] ?? NULL,
        'severity' => 'error',
      ]
    );
  }

  /**
   * Finds a result by one of the given codes.
   *
   * @param array<int, array<string, mixed>> $results
   *   The list of result items.
   * @param list<string> $codes
   *   The codes to search for.
   *
   * @return array<string, mixed>
   *   The matching result item, or an empty array if not found.
   */
  protected function findResultByCode(array $results, array $codes): array {
    foreach ($results as $result) {
      if (in_array($result['code'] ?? '', $codes, TRUE)) {
        return $result;
      }
    }
    return [];
  }

}
