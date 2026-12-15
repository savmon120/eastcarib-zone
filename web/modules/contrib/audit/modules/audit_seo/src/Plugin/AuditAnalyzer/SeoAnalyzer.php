<?php

declare(strict_types=1);

namespace Drupal\audit_seo\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes SEO technical configuration.
 */
#[AuditAnalyzer(
  id: 'seo',
  label: new TranslatableMarkup('SEO Audit'),
  description: new TranslatableMarkup('Analyzes SEO modules, URL patterns, metatag configuration, and media optimization.'),
  menu_title: new TranslatableMarkup('SEO'),
  output_directory: 'seo',
  weight: 3,
)]
class SeoAnalyzer extends AuditAnalyzerBase {

  /**
   * Score weights for different factors.
   *
   * Priority: Essential Modules (40%) > URL Structure (30%)
   * > Robots.txt (15%) > Media SEO (15%)
   * Note: Recommended modules are notice-only and do NOT affect scoring.
   */
  protected const SCORE_WEIGHTS = [
    'essential_modules' => 40,
    'url_structure' => 30,
    'robots_txt' => 15,
    'media_seo' => 15,
  ];

  /**
   * Gets the essential SEO modules (error if missing).
   *
   * @return array<string, array{label: string, description: string}>
   *   Module info keyed by module machine name.
   */
  protected function getEssentialModules(): array {
    return [
      'metatag' => [
        'label' => (string) $this->t('Metatag'),
        'description' => (string) $this->t('Provides meta tags for SEO optimization'),
      ],
      'pathauto' => [
        'label' => (string) $this->t('Pathauto'),
        'description' => (string) $this->t('Automatically generates URL aliases'),
      ],
      'simple_sitemap' => [
        'label' => (string) $this->t('Simple XML Sitemap'),
        'description' => (string) $this->t('Generates XML sitemaps for search engines'),
      ],
      'redirect' => [
        'label' => (string) $this->t('Redirect'),
        'description' => (string) $this->t('Manages URL redirections (301/302) to preserve SEO'),
      ],
    ];
  }

  /**
   * Gets the recommended SEO modules (notice if missing).
   *
   * @return array<string, array{label: string, description: string}>
   *   Module info keyed by module machine name.
   */
  protected function getRecommendedModules(): array {
    return [
      'schema_metatag' => [
        'label' => (string) $this->t('Schema.org Metatag'),
        'description' => (string) $this->t('Adds structured data for rich snippets'),
      ],
      'metatag_open_graph' => [
        'label' => (string) $this->t('Metatag Open Graph'),
        'description' => (string) $this->t('Adds Open Graph tags for social sharing'),
      ],
      'metatag_twitter_cards' => [
        'label' => (string) $this->t('Metatag Twitter Cards'),
        'description' => (string) $this->t('Adds Twitter Card tags for Twitter sharing'),
      ],
      'easy_breadcrumb' => [
        'label' => (string) $this->t('Easy Breadcrumb'),
        'description' => (string) $this->t('Automatic breadcrumb navigation for better UX'),
      ],
    ];
  }

  /**
   * Entity types to check for SEO configuration.
   */
  protected const SEO_ENTITY_TYPES = [
    'node' => 'Content',
    'taxonomy_term' => 'Taxonomy',
    'media' => 'Media',
    'user' => 'User',
  ];

  /**
   * The entity field manager service.
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * The entity type bundle info service.
   *
   * @var \Drupal\Core\Entity\EntityTypeBundleInfoInterface
   */
  protected EntityTypeBundleInfoInterface $entityTypeBundleInfo;

  /**
   * The language manager service.
   *
   * @var \Drupal\Core\Language\LanguageManagerInterface
   */
  protected LanguageManagerInterface $languageManager;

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
    $instance->entityFieldManager = $container->get('entity_field.manager');
    $instance->entityTypeBundleInfo = $container->get('entity_type.bundle.info');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->configFactory = $container->get('config.factory');
    $instance->languageManager = $container->get('language_manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    $form = [];

    // Simple Sitemap module check.
    $form['ignore_simple_sitemap'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ignore Simple XML Sitemap module check'),
      '#description' => $this->t('When enabled, the missing Simple XML Sitemap module will not generate errors or affect the score. Use this for sites that use an alternative sitemap solution or do not need XML sitemaps.'),
      '#default_value' => $config['ignore_simple_sitemap'] ?? FALSE,
    ];

    // Sitemap reference in robots.txt.
    $form['ignore_robots_sitemap'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ignore sitemap reference in robots.txt'),
      '#description' => $this->t('When enabled, a missing Sitemap directive in robots.txt will not generate warnings or affect the score.'),
      '#default_value' => $config['ignore_robots_sitemap'] ?? FALSE,
    ];

    // Metatag module check.
    $form['ignore_metatag'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ignore Metatag module check'),
      '#description' => $this->t('When enabled, the missing Metatag module will not generate errors or affect the score. Use this for sites where Metatag is intentionally not installed.'),
      '#default_value' => $config['ignore_metatag'] ?? FALSE,
    ];

    // Redirect module check.
    $form['ignore_redirect'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ignore Redirect module check'),
      '#description' => $this->t('When enabled, the missing Redirect module will not generate errors or affect the score. Use this for sites that do not need to manage URL redirects.'),
      '#default_value' => $config['ignore_redirect'] ?? FALSE,
    ];

    // Pathauto global ignore.
    $form['ignore_pathauto'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ignore Pathauto (module and pattern checks)'),
      '#description' => $this->t('When enabled, a missing Pathauto module and missing Pathauto patterns will not generate errors or warnings or affect the score for any entity type.'),
      '#default_value' => $config['ignore_pathauto'] ?? FALSE,
    ];

    // Pathauto per entity type - collapsible section.
    // This is a presentation-only wrapper; it maps to a config key
    // that holds the sub-values as an associative array.
    $form['pathauto_entity_types'] = [
      '#type' => 'details',
      '#title' => $this->t('Ignore Pathauto by entity type'),
      '#description' => $this->t('Select specific entity types to exclude from Pathauto pattern checks. Only applies when the global ignore above is disabled.'),
      '#open' => FALSE,
      '#states' => [
        'visible' => [
          ':input[name="submodules[seo][audit_seo_ignore_pathauto]"]' => ['checked' => FALSE],
        ],
      ],
      'ignore_pathauto_node' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore Pathauto checks for Content (nodes)'),
        '#description' => $this->t('When enabled, missing Pathauto patterns for content types will not affect the score.'),
        '#default_value' => $config['ignore_pathauto_node'] ?? FALSE,
      ],
      'ignore_pathauto_taxonomy_term' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore Pathauto checks for Taxonomy terms'),
        '#description' => $this->t('When enabled, missing Pathauto patterns for taxonomy vocabularies will not affect the score.'),
        '#default_value' => $config['ignore_pathauto_taxonomy_term'] ?? FALSE,
      ],
      'ignore_pathauto_user' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore Pathauto checks for Users'),
        '#description' => $this->t('When enabled, missing Pathauto patterns for user entities will not affect the score.'),
        '#default_value' => $config['ignore_pathauto_user'] ?? FALSE,
      ],
      'ignore_pathauto_media' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore Pathauto checks for Media'),
        '#description' => $this->t('When enabled, missing Pathauto patterns for media entities will not affect the score.'),
        '#default_value' => $config['ignore_pathauto_media'] ?? FALSE,
      ],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    // The pathauto_entity_types key is a details container that returns
    // an array of sub-values. These are flattened and saved individually
    // by the settings form.
    if ($key === 'pathauto_entity_types' && is_array($value)) {
      return $value;
    }
    // All other config values are booleans.
    return (bool) $value;
  }

  /**
   * Gets the SEO ignore configuration flags.
   *
   * @return array<string, bool>
   *   Array of ignore flags.
   */
  protected function getIgnoreConfig(): array {
    $config = $this->configFactory->get('audit_seo.settings');
    return [
      'ignore_simple_sitemap' => (bool) ($config->get('ignore_simple_sitemap') ?? FALSE),
      'ignore_robots_sitemap' => (bool) ($config->get('ignore_robots_sitemap') ?? FALSE),
      'ignore_metatag' => (bool) ($config->get('ignore_metatag') ?? FALSE),
      'ignore_pathauto' => (bool) ($config->get('ignore_pathauto') ?? FALSE),
      'ignore_redirect' => (bool) ($config->get('ignore_redirect') ?? FALSE),
      'ignore_pathauto_node' => (bool) ($config->get('ignore_pathauto_node') ?? FALSE),
      'ignore_pathauto_taxonomy_term' => (bool) ($config->get('ignore_pathauto_taxonomy_term') ?? FALSE),
      'ignore_pathauto_user' => (bool) ($config->get('ignore_pathauto_user') ?? FALSE),
      'ignore_pathauto_media' => (bool) ($config->get('ignore_pathauto_media') ?? FALSE),
    ];
  }

  /**
   * Checks if Pathauto is ignored for a specific entity type.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param array<string, bool> $ignore_config
   *   The ignore configuration.
   *
   * @return bool
   *   TRUE if Pathauto checks should be ignored for this entity type.
   */
  protected function isPathautoIgnoredForEntityType(string $entity_type_id, array $ignore_config): bool {
    if ($ignore_config['ignore_pathauto']) {
      return TRUE;
    }

    $key = 'ignore_pathauto_' . $entity_type_id;
    return $ignore_config[$key] ?? FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $ignore_config = $this->getIgnoreConfig();

    // Analyze each category.
    $url_structure = $this->analyzeUrlStructure($ignore_config);
    $media_seo = $this->analyzeMediaSeo();
    $robots_txt = $this->analyzeRobotsTxt($ignore_config);

    // Build essential modules issues file (for faceted list).
    $essential_modules_issues = $this->buildEssentialModulesIssuesFile($ignore_config);

    // Build URL structure issues file (errors and warnings only).
    $url_structure_issues = $this->buildUrlStructureIssuesFile($url_structure);

    // Build media SEO issues file (warnings only - alt disabled).
    $media_seo_issues = $this->buildMediaSeoIssuesFile($media_seo);

    // Build robots.txt issues file (errors and warnings only).
    $robots_txt_issues = $this->buildRobotsTxtIssuesFile($robots_txt);

    // Calculate scores.
    $scores = $this->calculateScores($url_structure, $media_seo, $robots_txt, $ignore_config);

    return [
      '_files' => [
        // Issue files for faceted lists (scoring).
        'essential_modules_issues' => $essential_modules_issues,
        'url_structure_issues' => $url_structure_issues,
        'media_seo_issues' => $media_seo_issues,
        'robots_txt_issues' => $robots_txt_issues,
        // Status files for tables (informational).
        'modules_status' => $this->createResult([], 0, 0, 0),
        'url_structure_status' => $url_structure,
        'media_seo_status' => $media_seo,
        'robots_txt_status' => $robots_txt,
      ],
      'score' => $scores,
    ];
  }

  /**
   * Builds the essential modules issues file.
   *
   * Contains only missing essential modules as errors.
   *
   * @param array<string, bool> $ignore_config
   *   The ignore configuration flags.
   *
   * @return array<string, mixed>
   *   The result array.
   */
  protected function buildEssentialModulesIssuesFile(array $ignore_config): array {
    $results = [];
    $errors = 0;

    foreach ($this->getEssentialModules() as $module => $info) {
      // Skip modules that are ignored by configuration.
      if ($this->isEssentialModuleIgnored($module, $ignore_config)) {
        continue;
      }

      if (!$this->moduleHandler->moduleExists($module)) {
        $item = $this->createResultItem(
          'error',
          'ESSENTIAL_MODULE_MISSING',
          $this->t('@label module is not installed', ['@label' => $info['label']]),
          [
            'module' => $module,
            'label' => $info['label'],
            'description' => $info['description'],
          ]
        );
        if ($this->isModuleNotNeeded($module)) {
          $results[] = $this->acknowledgeNotNeededModule($item);
          continue;
        }
        $results[] = $item;
        $errors++;
      }
    }

    return $this->createResult($results, $errors, 0, 0);
  }

  /**
   * Builds the URL structure issues file.
   *
   * Contains only errors and warnings (missing patterns, missing languages).
   *
   * @param array<string, mixed> $url_structure
   *   The full URL structure analysis result.
   *
   * @return array<string, mixed>
   *   The filtered result array.
   */
  protected function buildUrlStructureIssuesFile(array $url_structure): array {
    $results = [];
    $errors = 0;
    $warnings = 0;

    // Filter only errors and warnings from the full analysis.
    foreach ($url_structure['results'] ?? [] as $item) {
      $severity = $item['severity'] ?? 'notice';
      if ($severity === 'error') {
        $results[] = $item;
        $errors++;
      }
      elseif ($severity === 'warning') {
        $results[] = $item;
        $warnings++;
      }
    }

    return $this->createResult($results, $errors, $warnings, 0);
  }

  /**
   * Builds the media SEO issues file.
   *
   * Contains only warnings (image fields with alt disabled).
   *
   * @param array<string, mixed> $media_seo
   *   The full media SEO analysis result.
   *
   * @return array<string, mixed>
   *   The filtered result array.
   */
  protected function buildMediaSeoIssuesFile(array $media_seo): array {
    $results = [];
    $warnings = 0;

    // Filter only warnings (alt disabled).
    foreach ($media_seo['results'] ?? [] as $item) {
      $severity = $item['severity'] ?? 'notice';
      if ($severity === 'warning') {
        $results[] = $item;
        $warnings++;
      }
    }

    return $this->createResult($results, 0, $warnings, 0);
  }

  /**
   * Analyzes URL structure (Pathauto patterns).
   *
   * @param array<string, bool> $ignore_config
   *   The ignore configuration flags.
   *
   * @return array<string, mixed>
   *   The analysis result including stats, patterns, and bundle analysis.
   */
  protected function analyzeUrlStructure(array $ignore_config): array {
    // If all Pathauto checks are ignored, return early with a notice.
    if ($ignore_config['ignore_pathauto']) {
      return $this->buildIgnoredUrlStructureResult();
    }

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $pathauto_installed = $this->moduleHandler->moduleExists('pathauto');

    if (!$pathauto_installed) {
      $item = $this->createResultItem(
        'error',
        'PATHAUTO_NOT_INSTALLED',
        (string) $this->t('Pathauto module is not installed. URLs will not be SEO-friendly.'),
        ['module' => 'pathauto']
      );
      $not_needed = $this->isModuleNotNeeded('pathauto');
      if ($not_needed) {
        $results[] = $this->acknowledgeNotNeededModule($item);
      }
      else {
        $results[] = $item;
        $errors++;
      }

      $result = $this->createResult($results, $errors, $warnings, $notices);
      $result['stats'] = [
        'pathauto_installed' => FALSE,
        'not_needed' => $not_needed,
      ];
      return $result;
    }

    $results[] = $this->createResultItem(
      'info',
      'PATHAUTO_INSTALLED',
      (string) $this->t('Pathauto module is installed.'),
      ['module' => 'pathauto']
    );

    // Get all active languages.
    $languages = $this->languageManager->getLanguages();
    $langcodes = array_keys($languages);
    $is_multilingual = count($langcodes) > 1;

    // Get all patterns with detailed info.
    $patterns_data = $this->getPathautoPatterns();

    // Analyze each bundle+language combination.
    $bundle_analysis = [];
    $missing_combinations = [];
    $configured_combinations = [];

    $this->analyzeBundlesForUrlStructure(
      $languages,
      $langcodes,
      $ignore_config,
      $patterns_data,
      $bundle_analysis,
      $missing_combinations,
      $configured_combinations,
      $results,
      $errors,
      $warnings
    );

    $result = $this->createResult($results, $errors, $warnings, $notices);
    $result['stats'] = [
      'pathauto_installed' => $pathauto_installed,
      'is_multilingual' => $is_multilingual,
      'languages' => $langcodes,
      'language_names' => array_map(fn($l) => $l->getName(), $languages),
      'bundles_fully_configured' => count($configured_combinations),
      'bundles_with_issues' => count($missing_combinations),
      'total_bundles' => count($bundle_analysis),
    ];
    $result['patterns'] = $patterns_data;
    $result['bundle_analysis'] = $bundle_analysis;

    return $result;
  }

  /**
   * Builds the result when all URL structure checks are ignored.
   *
   * @return array<string, mixed>
   *   The analysis result with ignored status.
   */
  private function buildIgnoredUrlStructureResult(): array {
    $results = [];
    $results[] = $this->createResultItem(
      'info',
      'PATHAUTO_IGNORED',
      (string) $this->t('Pathauto pattern checks are ignored by configuration.'),
      ['ignored' => TRUE]
    );

    $result = $this->createResult($results, 0, 0, 0);
    $result['stats'] = [
      'pathauto_installed' => $this->moduleHandler->moduleExists('pathauto'),
      'is_multilingual' => FALSE,
      'languages' => [],
      'language_names' => [],
      'bundles_fully_configured' => 0,
      'bundles_with_issues' => 0,
      'total_bundles' => 0,
      'ignored' => TRUE,
    ];
    $result['patterns'] = [];
    $result['bundle_analysis'] = [];

    return $result;
  }

  /**
   * Analyzes all entity type bundles for URL structure patterns.
   *
   * Iterates over configured SEO entity types and their bundles to check
   * Pathauto pattern coverage and language completeness.
   *
   * @param array<string, \Drupal\Core\Language\LanguageInterface> $languages
   *   All active language objects keyed by langcode.
   * @param array<int, string> $langcodes
   *   All active language codes.
   * @param array<string, bool> $ignore_config
   *   The ignore configuration flags.
   * @param array<int, array<string, mixed>> $patterns_data
   *   All Pathauto patterns with detailed info.
   * @param array<string, array<string, mixed>> &$bundle_analysis
   *   Accumulated bundle analysis data, keyed by entity_type:bundle.
   * @param array<int, array<string, mixed>> &$missing_combinations
   *   Accumulated bundles with missing or incomplete patterns.
   * @param array<int, array<string, mixed>> &$configured_combinations
   *   Accumulated bundles that are fully configured.
   * @param array<int, array<string, mixed>> &$results
   *   Accumulated result items.
   * @param int &$errors
   *   Accumulated error count.
   * @param int &$warnings
   *   Accumulated warning count.
   */
  private function analyzeBundlesForUrlStructure(
    array $languages,
    array $langcodes,
    array $ignore_config,
    array $patterns_data,
    array &$bundle_analysis,
    array &$missing_combinations,
    array &$configured_combinations,
    array &$results,
    int &$errors,
    int &$warnings,
  ): void {
    $is_multilingual = count($langcodes) > 1;

    foreach (self::SEO_ENTITY_TYPES as $entity_type_id => $entity_type_label) {
      if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
        continue;
      }

      // Skip entity types that are ignored by configuration.
      if ($this->isPathautoIgnoredForEntityType($entity_type_id, $ignore_config)) {
        continue;
      }

      $bundles = $this->entityTypeBundleInfo->getBundleInfo($entity_type_id);

      foreach ($bundles as $bundle_id => $bundle_info) {
        $bundle_label = (string) ($bundle_info['label'] ?? $bundle_id);

        // Get pattern coverage for this bundle.
        $coverage = $this->getBundlePatternCoverage($entity_type_id, $bundle_id, $patterns_data, $langcodes);

        $bundle_key = "{$entity_type_id}:{$bundle_id}";
        $bundle_analysis[$bundle_key] = [
          'entity_type' => $entity_type_id,
          'entity_type_label' => $entity_type_label,
          'bundle' => $bundle_id,
          'bundle_label' => $bundle_label,
          'has_pattern' => $coverage['has_pattern'],
          'applies_to_all_bundles' => $coverage['applies_to_all_bundles'],
          'pattern_id' => $coverage['pattern_id'],
          'pattern_string' => $coverage['pattern_string'],
          'languages_covered' => $coverage['languages_covered'],
          'languages_missing' => $coverage['languages_missing'],
          'all_languages_covered' => $coverage['all_languages_covered'],
        ];

        $this->addBundleUrlStructureResults(
          $bundle_analysis[$bundle_key],
          $entity_type_label,
          $bundle_label,
          $languages,
          $is_multilingual,
          $coverage,
          $missing_combinations,
          $configured_combinations,
          $results,
          $errors,
          $warnings
        );
      }
    }
  }

  /**
   * Adds result items for a single bundle's URL structure analysis.
   *
   * @param array<string, mixed> $analysis
   *   The bundle analysis data.
   * @param string $entity_type_label
   *   The human-readable entity type label.
   * @param string $bundle_label
   *   The human-readable bundle label.
   * @param array<string, \Drupal\Core\Language\LanguageInterface> $languages
   *   All active language objects keyed by langcode.
   * @param bool $is_multilingual
   *   Whether the site has multiple languages.
   * @param array<string, mixed> $coverage
   *   The pattern coverage data for this bundle.
   * @param array<int, array<string, mixed>> &$missing_combinations
   *   Accumulated bundles with missing or incomplete patterns.
   * @param array<int, array<string, mixed>> &$configured_combinations
   *   Accumulated bundles that are fully configured.
   * @param array<int, array<string, mixed>> &$results
   *   Accumulated result items.
   * @param int &$errors
   *   Accumulated error count.
   * @param int &$warnings
   *   Accumulated warning count.
   */
  private function addBundleUrlStructureResults(
    array $analysis,
    string $entity_type_label,
    string $bundle_label,
    array $languages,
    bool $is_multilingual,
    array $coverage,
    array &$missing_combinations,
    array &$configured_combinations,
    array &$results,
    int &$errors,
    int &$warnings,
  ): void {
    if (!$coverage['has_pattern']) {
      // No pattern at all for this bundle.
      $results[] = $this->createResultItem(
        'warning',
        'PATHAUTO_PATTERN_MISSING',
        $this->t('No URL pattern for @type: @bundle', [
          '@type' => $entity_type_label,
          '@bundle' => $bundle_label,
        ]),
        $analysis
      );
      $warnings++;
      $missing_combinations[] = $analysis;
    }
    elseif ($is_multilingual && !$coverage['all_languages_covered']) {
      // Has pattern but not for all languages.
      foreach ($coverage['languages_missing'] as $langcode) {
        $lang_name = $languages[$langcode]->getName();
        $results[] = $this->createResultItem(
          'error',
          'PATHAUTO_LANGUAGE_MISSING',
          $this->t('No URL pattern for @type: @bundle in language @lang', [
            '@type' => $entity_type_label,
            '@bundle' => $bundle_label,
            '@lang' => $lang_name,
          ]),
          [
            'entity_type' => $analysis['entity_type'],
            'entity_type_label' => $entity_type_label,
            'bundle' => $analysis['bundle'],
            'bundle_label' => $bundle_label,
            'language' => $langcode,
            'language_name' => $lang_name,
          ]
        );
        $errors++;
      }
      $missing_combinations[] = $analysis;
    }
    else {
      // Fully configured.
      $results[] = $this->createResultItem(
        'info',
        'PATHAUTO_PATTERN_EXISTS',
        $this->t('URL pattern configured for @type: @bundle', [
          '@type' => $entity_type_label,
          '@bundle' => $bundle_label,
        ]),
        $analysis
      );
      $configured_combinations[] = $analysis;
    }
  }

  /**
   * Gets all Pathauto patterns from config with detailed info.
   *
   * @return array<int, array<string, mixed>>
   *   List of parsed pattern data arrays, sorted by weight.
   */
  protected function getPathautoPatterns(): array {
    $patterns = [];
    $config_names = $this->configFactory->listAll('pathauto.pattern.');

    foreach ($config_names as $config_name) {
      $patterns[] = $this->parsePathautoPattern($config_name);
    }

    // Sort by weight (lower weight = higher priority).
    usort($patterns, fn($a, $b) => $a['weight'] <=> $b['weight']);

    return $patterns;
  }

  /**
   * Parses a single Pathauto pattern config into a structured array.
   *
   * @param string $config_name
   *   The config name (e.g., 'pathauto.pattern.default_node').
   *
   * @return array<string, mixed>
   *   Structured pattern data with bundles, languages, and coverage info.
   */
  private function parsePathautoPattern(string $config_name): array {
    $config = $this->configFactory->get($config_name);
    $selection_criteria = $config->get('selection_criteria') ?? [];
    $parsed = $this->parseSelectionCriteria($selection_criteria);

    return [
      'id' => $config->get('id'),
      'label' => $config->get('label'),
      'type' => $config->get('type'),
      'pattern' => $config->get('pattern'),
      'weight' => $config->get('weight') ?? 0,
      'selection_criteria' => $selection_criteria,
      'bundles' => array_unique($parsed['bundles']),
      'has_bundle_condition' => $parsed['has_bundle_condition'],
      'applies_to_all_bundles' => !$parsed['has_bundle_condition'],
      'langcodes' => array_unique($parsed['langcodes']),
      'has_language_condition' => $parsed['has_language_condition'],
      'applies_to_all_languages' => !$parsed['has_language_condition'] || empty($parsed['langcodes']),
    ];
  }

  /**
   * Parses selection criteria to extract bundles and language conditions.
   *
   * @param array<int, array<string, mixed>> $selection_criteria
   *   The selection criteria from a Pathauto pattern config.
   *
   * @return array<string, mixed>
   *   Parsed criteria with keys: bundles, langcodes,
   *   has_bundle_condition, has_language_condition.
   */
  private function parseSelectionCriteria(array $selection_criteria): array {
    $bundles = [];
    $langcodes = [];
    $has_bundle_condition = FALSE;
    $has_language_condition = FALSE;

    foreach ($selection_criteria as $criteria) {
      $criteria_id = $criteria['id'] ?? '';

      if (str_starts_with($criteria_id, 'entity_bundle:')) {
        $has_bundle_condition = TRUE;
        if (!empty($criteria['bundles'])) {
          $bundles = array_merge($bundles, array_keys($criteria['bundles']));
        }
      }

      if ($criteria_id === 'language') {
        $has_language_condition = TRUE;
        if (!empty($criteria['langcodes'])) {
          $langcodes = array_merge($langcodes, array_keys(array_filter($criteria['langcodes'])));
        }
      }
    }

    return [
      'bundles' => $bundles,
      'langcodes' => $langcodes,
      'has_bundle_condition' => $has_bundle_condition,
      'has_language_condition' => $has_language_condition,
    ];
  }

  /**
   * Gets pattern coverage for a specific bundle.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $bundle
   *   The bundle ID.
   * @param array<int, array<string, mixed>> $patterns
   *   All Pathauto patterns.
   * @param array<int, string> $all_langcodes
   *   All active language codes.
   *
   * @return array<string, mixed>
   *   Coverage information including which languages are covered.
   */
  protected function getBundlePatternCoverage(string $entity_type, string $bundle, array $patterns, array $all_langcodes): array {
    $pathauto_type_map = [
      'node' => 'canonical_entities:node',
      'taxonomy_term' => 'canonical_entities:taxonomy_term',
      'media' => 'canonical_entities:media',
      'user' => 'canonical_entities:user',
    ];

    $pathauto_type = $pathauto_type_map[$entity_type] ?? "canonical_entities:{$entity_type}";

    $coverage = [
      'has_pattern' => FALSE,
      'applies_to_all_bundles' => FALSE,
      'pattern_id' => NULL,
      'pattern_string' => NULL,
      'languages_covered' => [],
      'languages_missing' => $all_langcodes,
      'all_languages_covered' => FALSE,
    ];

    // Find patterns that apply to this bundle.
    $matching_patterns = [];

    foreach ($patterns as $pattern) {
      if ($pattern['type'] !== $pathauto_type) {
        continue;
      }

      // Check if pattern applies to this bundle.
      $applies_to_bundle = FALSE;

      if ($pattern['applies_to_all_bundles']) {
        // No bundle restriction - applies to all.
        $applies_to_bundle = TRUE;
      }
      elseif (in_array($bundle, $pattern['bundles'], TRUE)) {
        // Bundle explicitly listed.
        $applies_to_bundle = TRUE;
      }

      if ($applies_to_bundle) {
        $matching_patterns[] = $pattern;
      }
    }

    if (empty($matching_patterns)) {
      return $coverage;
    }

    // We have at least one pattern.
    $coverage['has_pattern'] = TRUE;

    // Use the first matching pattern (highest priority by weight).
    $primary_pattern = $matching_patterns[0];
    $coverage['pattern_id'] = $primary_pattern['id'];
    $coverage['pattern_string'] = $primary_pattern['pattern'];
    $coverage['applies_to_all_bundles'] = $primary_pattern['applies_to_all_bundles'];

    // Calculate language coverage from all matching patterns.
    $languages_covered = [];

    foreach ($matching_patterns as $pattern) {
      if ($pattern['applies_to_all_languages']) {
        // Pattern applies to all languages.
        $languages_covered = $all_langcodes;
        break;
      }
      else {
        // Pattern applies to specific languages.
        $languages_covered = array_merge($languages_covered, $pattern['langcodes']);
      }
    }

    $languages_covered = array_unique($languages_covered);
    $languages_missing = array_diff($all_langcodes, $languages_covered);

    $coverage['languages_covered'] = array_values($languages_covered);
    $coverage['languages_missing'] = array_values($languages_missing);
    $coverage['all_languages_covered'] = empty($languages_missing);

    return $coverage;
  }

  /**
   * Analyzes Media SEO (image alt/title configuration).
   *
   * Lists all image fields and checks if alt and title fields are enabled.
   *
   * @return array<string, mixed>
   *   The analysis result including stats and field list.
   */
  protected function analyzeMediaSeo(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    // Analyze image fields for alt/title configuration.
    $image_fields_data = $this->analyzeImageFieldsConfig();

    if (empty($image_fields_data['fields'])) {
      $results[] = $this->createResultItem(
        'info',
        'NO_IMAGE_FIELDS',
        (string) $this->t('No image fields found in the system.'),
        []
      );
    }
    else {
      foreach ($image_fields_data['fields'] as $field_data) {
        $alt_enabled = $field_data['alt_enabled'];
        $title_enabled = $field_data['title_enabled'];

        // Determine overall status for this field.
        if ($alt_enabled && $title_enabled) {
          $results[] = $this->createResultItem(
            'info',
            'IMAGE_FIELD_OK',
            $this->t('Image field @field (@type: @bundle) has alt and title enabled.', [
              '@field' => $field_data['field_label'],
              '@type' => $field_data['entity_type_label'],
              '@bundle' => $field_data['bundle_label'],
            ]),
            $field_data
          );
        }
        elseif (!$alt_enabled) {
          // Alt disabled is a warning (important for accessibility/SEO).
          $results[] = $this->createResultItem(
            'warning',
            'IMAGE_ALT_DISABLED',
            $this->t('Alt text disabled on @field (@type: @bundle)', [
              '@field' => $field_data['field_label'],
              '@type' => $field_data['entity_type_label'],
              '@bundle' => $field_data['bundle_label'],
            ]),
            $field_data
          );
          $warnings++;
        }
        else {
          // The title attribute is neither an SEO nor an accessibility
          // requirement: informational only.
          $results[] = $this->createResultItem(
            'info',
            'IMAGE_TITLE_DISABLED',
            $this->t('Title field disabled on @field (@type: @bundle)', [
              '@field' => $field_data['field_label'],
              '@type' => $field_data['entity_type_label'],
              '@bundle' => $field_data['bundle_label'],
            ]),
            $field_data
          );
        }
      }
    }

    $result = $this->createResult($results, $errors, $warnings, $notices);
    $result['stats'] = [
      'total_image_fields' => $image_fields_data['total'],
      'fields_with_alt_enabled' => $image_fields_data['alt_enabled_count'],
      'fields_without_alt_enabled' => $image_fields_data['total'] - $image_fields_data['alt_enabled_count'],
      'fields_with_title_enabled' => $image_fields_data['title_enabled_count'],
      'fields_without_title_enabled' => $image_fields_data['total'] - $image_fields_data['title_enabled_count'],
    ];
    $result['fields'] = $image_fields_data['fields'];

    return $result;
  }

  /**
   * Analyzes image field configurations.
   *
   * Checks if alt and title fields are enabled (user can fill them).
   *
   * @return array<string, mixed>
   *   Fields data with counts for alt/title enabled states.
   */
  protected function analyzeImageFieldsConfig(): array {
    $fields = [];
    $alt_enabled_count = 0;
    $title_enabled_count = 0;

    foreach (self::SEO_ENTITY_TYPES as $entity_type_id => $entity_type_label) {
      if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
        continue;
      }

      $bundle_fields = $this->collectImageFieldsForEntityType(
        $entity_type_id,
        $entity_type_label
      );

      foreach ($bundle_fields as $field) {
        if ($field['alt_enabled']) {
          $alt_enabled_count++;
        }
        if ($field['title_enabled']) {
          $title_enabled_count++;
        }
        $fields[] = $field;
      }
    }

    return [
      'fields' => $fields,
      'total' => count($fields),
      'alt_enabled_count' => $alt_enabled_count,
      'title_enabled_count' => $title_enabled_count,
    ];
  }

  /**
   * Collects image field data for all bundles of an entity type.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $entity_type_label
   *   The human-readable entity type label.
   *
   * @return array<int, array<string, mixed>>
   *   List of image field data arrays.
   */
  private function collectImageFieldsForEntityType(string $entity_type_id, string $entity_type_label): array {
    $fields = [];
    $bundles = $this->entityTypeBundleInfo->getBundleInfo($entity_type_id);

    foreach ($bundles as $bundle_id => $bundle_info) {
      try {
        $field_definitions = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle_id);

        foreach ($field_definitions as $field_name => $field_definition) {
          if ($field_definition->getType() !== 'image') {
            continue;
          }

          $settings = $field_definition->getSettings();
          $fields[] = [
            'entity_type' => $entity_type_id,
            'entity_type_label' => $entity_type_label,
            'bundle' => $bundle_id,
            'bundle_label' => (string) ($bundle_info['label'] ?? $bundle_id),
            'field_name' => $field_name,
            'field_label' => (string) $field_definition->getLabel(),
            'alt_enabled' => $settings['alt_field'] ?? TRUE,
            'title_enabled' => !empty($settings['title_field']),
          ];
        }
      }
      catch (\Exception $e) {
        // Skip bundles that don't support fields.
      }
    }

    return $fields;
  }

  /**
   * Calculates scores for all factors.
   *
   * Factors:
   * - Essential Modules (40%): % of essential modules
   *   installed (respects ignore_metatag)
   * - URL Structure (30%): % of bundles with
   *   Pathauto patterns (respects ignore_pathauto per entity type)
   * - Robots.txt (15%): Robots.txt file configuration quality
   *   (respects ignore_robots_sitemap)
   * - Media SEO (15%): % of image fields with alt/title enabled.
   *
   * Note: Recommended modules are notice-only and do NOT affect scoring.
   * When a check is ignored, it scores 100% to avoid penalizing.
   *
   * @param array<string, mixed> $url_structure
   *   The URL structure analysis results.
   * @param array<string, mixed> $media_seo
   *   The media SEO analysis results.
   * @param array<string, mixed> $robots_txt
   *   The robots.txt analysis results.
   * @param array<string, bool> $ignore_config
   *   The ignore configuration flags.
   *
   * @return array<string, mixed>
   *   The calculated scores.
   */
  protected function calculateScores(
    array $url_structure,
    array $media_seo,
    array $robots_txt,
    array $ignore_config,
  ): array {
    $factors = [];
    $factors['essential_modules'] = $this->calculateEssentialModulesFactor($ignore_config);
    $factors['url_structure'] = $this->calculateUrlStructureFactor($url_structure, $ignore_config);
    $factors['media_seo'] = $this->calculateMediaSeoFactor($media_seo);
    $factors['robots_txt'] = $this->calculateRobotsTxtFactor($robots_txt);

    return [
      'factors' => $factors,
    ];
  }

  /**
   * Calculates the essential modules score factor.
   *
   * @param array<string, bool> $ignore_config
   *   The ignore configuration flags.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   The score factor data.
   */
  protected function calculateEssentialModulesFactor(array $ignore_config): array {
    $essential_installed = 0;
    $essential_total = 0;
    $missing_modules = [];

    foreach ($this->getEssentialModules() as $module => $info) {
      if ($this->isEssentialModuleIgnored($module, $ignore_config)
        || (!$this->moduleHandler->moduleExists($module) && $this->isModuleNotNeeded($module))) {
        continue;
      }

      $essential_total++;
      if ($this->moduleHandler->moduleExists($module)) {
        $essential_installed++;
      }
      else {
        $missing_modules[] = $info['label'];
      }
    }

    $score = $essential_total > 0
      ? (int) round(($essential_installed / $essential_total) * 100)
      : 100;

    $description = empty($missing_modules)
      ? $this->plainText($this->t('All @total essential modules installed', [
        '@total' => $essential_total,
      ]))
      : $this->plainText($this->t('@installed/@total installed. Missing: @missing', [
        '@installed' => $essential_installed,
        '@total' => $essential_total,
        '@missing' => implode(', ', $missing_modules),
      ]));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['essential_modules'],
      'label' => (string) $this->t('Essential Modules'),
      'description' => $description,
    ];
  }

  /**
   * Checks if an essential module should be ignored in scoring.
   *
   * @param string $module
   *   The module machine name.
   * @param array<string, bool> $ignore_config
   *   The ignore configuration flags.
   *
   * @return bool
   *   TRUE if the module should be skipped in scoring.
   */
  protected function isEssentialModuleIgnored(string $module, array $ignore_config): bool {
    $ignore_map = [
      'metatag' => 'ignore_metatag',
      'simple_sitemap' => 'ignore_simple_sitemap',
      'pathauto' => 'ignore_pathauto',
      'redirect' => 'ignore_redirect',
    ];

    $config_key = $ignore_map[$module] ?? NULL;

    return $config_key !== NULL && !empty($ignore_config[$config_key]);
  }

  /**
   * Calculates the URL structure score factor.
   *
   * @param array<string, mixed> $url_structure
   *   The URL structure analysis results.
   * @param array<string, bool> $ignore_config
   *   The ignore configuration flags.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   The score factor data.
   */
  protected function calculateUrlStructureFactor(array $url_structure, array $ignore_config): array {
    $url_stats = $url_structure['stats'] ?? [];
    $pathauto_ignored = $url_stats['ignored'] ?? FALSE;

    if ($pathauto_ignored || $ignore_config['ignore_pathauto']) {
      $score = 100;
      $description = (string) $this->t('Pathauto checks ignored by configuration');
    }
    elseif (!empty($url_stats['not_needed'])) {
      $score = 100;
      $description = (string) $this->t('Pathauto declared as not needed in the audit settings');
    }
    elseif (!($url_stats['pathauto_installed'] ?? FALSE)) {
      $score = 0;
      $description = (string) $this->t('Pathauto not installed');
    }
    else {
      [$score, $description] = $this->calculateUrlStructureFromStats($url_stats);
    }

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['url_structure'],
      'label' => (string) $this->t('URL Structure'),
      'description' => $description,
    ];
  }

  /**
   * Calculates URL structure score from bundle statistics.
   *
   * @param array<string, mixed> $url_stats
   *   The URL structure statistics.
   *
   * @return array{0: int, 1: string}
   *   Tuple of [score, description].
   */
  protected function calculateUrlStructureFromStats(array $url_stats): array {
    $total = $url_stats['total_bundles'] ?? 1;
    $fully_configured = $url_stats['bundles_fully_configured'] ?? 0;
    $score = $total > 0 ? (int) round(($fully_configured / $total) * 100) : 100;

    $is_multilingual = $url_stats['is_multilingual'] ?? FALSE;
    $description = $is_multilingual
      ? $this->plainText($this->t('@configured/@total bundles configured (all languages)', [
        '@configured' => $fully_configured,
        '@total' => $total,
      ]))
      : $this->plainText($this->t('@configured/@total bundles have URL patterns', [
        '@configured' => $fully_configured,
        '@total' => $total,
      ]));

    return [$score, $description];
  }

  /**
   * Calculates the media SEO score factor.
   *
   * @param array<string, mixed> $media_seo
   *   The media SEO analysis results.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   The score factor data.
   */
  protected function calculateMediaSeoFactor(array $media_seo): array {
    $media_stats = $media_seo['stats'] ?? [];
    $total_image_fields = $media_stats['total_image_fields'] ?? 0;

    if ($total_image_fields === 0) {
      $score = 100;
      $description = (string) $this->t('No image fields found');
    }
    else {
      $alt_enabled = $media_stats['fields_with_alt_enabled'] ?? 0;
      $title_enabled = $media_stats['fields_with_title_enabled'] ?? 0;

      // Only the alt text is scored: the title attribute is not an SEO or
      // accessibility requirement.
      $score = (int) round(($alt_enabled / $total_image_fields) * 100);

      $description = $this->plainText($this->t('@alt/@total alt enabled, @title/@total title enabled', [
        '@alt' => $alt_enabled,
        '@title' => $title_enabled,
        '@total' => $total_image_fields,
      ]));
    }

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['media_seo'],
      'label' => (string) $this->t('Media SEO'),
      'description' => $description,
    ];
  }

  /**
   * Calculates the robots.txt score factor.
   *
   * Score deductions:
   * - File not found: score = 50.
   * - Each error: -25 points.
   * - Each warning: -15 points.
   *
   * @param array<string, mixed> $robots_txt
   *   The robots.txt analysis results.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   The score factor data.
   */
  protected function calculateRobotsTxtFactor(array $robots_txt): array {
    $robots_stats = $robots_txt['stats'] ?? [];
    $robots_errors = $robots_txt['summary']['errors'] ?? 0;
    $robots_warnings = $robots_txt['summary']['warnings'] ?? 0;

    if (!($robots_stats['file_exists'] ?? FALSE)) {
      $score = 50;
      $description = (string) $this->t('robots.txt file not found');
    }
    elseif ($robots_errors > 0 || $robots_warnings > 0) {
      $score = (int) max(0, 100 - ($robots_errors * 25) - ($robots_warnings * 15));
      $description = $this->plainText($this->t('@errors error(s), @warnings warning(s) found', [
        '@errors' => $robots_errors,
        '@warnings' => $robots_warnings,
      ]));
    }
    else {
      $score = 100;
      $description = (string) $this->t('robots.txt properly configured');
    }

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['robots_txt'],
      'label' => (string) $this->t('Robots.txt'),
      'description' => $description,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      // Scoring sections - faceted lists.
      'essential_modules_issues' => [
        'label' => $this->t('Essential SEO Modules'),
        'description' => $this->t('Missing essential SEO modules that impact site indexing and URL management.'),
        'file_key' => 'essential_modules_issues',
        'affects_score' => TRUE,
        'score_factor_key' => 'essential_modules',
        'weight' => self::SCORE_WEIGHTS['essential_modules'],
      ],
      'url_structure_issues' => [
        'label' => $this->t('URL Pattern Issues'),
        'description' => $this->t('Entity bundles without proper Pathauto URL patterns or missing language coverage.'),
        'file_key' => 'url_structure_issues',
        'affects_score' => TRUE,
        'score_factor_key' => 'url_structure',
        'weight' => self::SCORE_WEIGHTS['url_structure'],
      ],
      'media_seo_issues' => [
        'label' => $this->t('Image Field Issues'),
        'description' => $this->t('Image fields missing alt text configuration, affecting accessibility and SEO.'),
        'file_key' => 'media_seo_issues',
        'affects_score' => TRUE,
        'score_factor_key' => 'media_seo',
        'weight' => self::SCORE_WEIGHTS['media_seo'],
      ],
      'robots_txt_issues' => [
        'label' => $this->t('Robots.txt Issues'),
        'description' => $this->t('Issues with the robots.txt file that may affect search engine crawling.'),
        'file_key' => 'robots_txt_issues',
        'affects_score' => TRUE,
        'score_factor_key' => 'robots_txt',
        'weight' => self::SCORE_WEIGHTS['robots_txt'],
      ],
      // Informational sections - tables.
      'modules_status' => [
        'label' => $this->t('SEO Modules Status'),
        'description' => $this->t('Overview of all essential and recommended SEO modules installation status.'),
        'file_key' => 'modules_status',
        'affects_score' => FALSE,
      ],
      'url_structure_status' => [
        'label' => $this->t('URL Patterns Overview'),
        'description' => $this->t('Complete list of entity bundles and their Pathauto URL pattern configuration.'),
        'file_key' => 'url_structure_status',
        'affects_score' => FALSE,
      ],
      'media_seo_status' => [
        'label' => $this->t('Image Fields Overview'),
        'description' => $this->t('Complete list of image fields and their alt/title configuration.'),
        'file_key' => 'media_seo_status',
        'affects_score' => FALSE,
      ],
      'robots_txt_status' => [
        'label' => $this->t('Robots.txt Analysis'),
        'description' => $this->t('Detailed analysis of robots.txt file content and configuration.'),
        'file_key' => 'robots_txt_status',
        'affects_score' => FALSE,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];

    return match ($check_id) {
      // Issue sections (faceted lists).
      'essential_modules_issues' => $this->getEssentialModulesIssuesContent($files),
      'url_structure_issues' => $this->getUrlStructureIssuesContent($files),
      'media_seo_issues' => $this->getMediaSeoIssuesContent($files),
      'robots_txt_issues' => $this->getRobotsTxtIssuesContent($files),
      // Status sections (tables).
      'modules_status' => $this->getModulesStatusContent($files),
      'url_structure_status' => $this->getUrlStructureStatusContent($files),
      'media_seo_status' => $this->getMediaSeoStatusContent($files),
      'robots_txt_status' => $this->getRobotsTxtStatusContent($files),
      default => [],
    };
  }

  /**
   * Gets the essential modules issues content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the issues.
   */
  protected function getEssentialModulesIssuesContent(array $files): array {
    $results = $files['essential_modules_issues']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('All essential SEO modules are installed.'),
          'success'
        ),
      ];
    }

    $issues = [];
    foreach ($results as $item) {
      $issues[] = $this->ui->issue($this->buildEssentialModuleIssueData($item));
    }

    return [
      'list' => $this->ui->issueList($issues),
    ];
  }

  /**
   * Builds issue data for a single essential module result item.
   *
   * @param array<string, mixed> $item
   *   The result item with severity, code, and details.
   *
   * @return array<string, mixed>
   *   The issue data array for ui->issue().
   */
  private function buildEssentialModuleIssueData(array $item): array {
    $details = $item['details'] ?? [];
    $module_name = $details['label'] ?? '';
    $module_machine = $details['module'] ?? '';

    return [
      'severity' => $item['severity'] ?? 'error',
      'code' => $item['code'] ?? 'ESSENTIAL_MODULE_MISSING',
      'file' => $module_name,
      'label' => (string) $this->t('Essential Module Missing'),
      'description' => $this->t('@description This module is essential for SEO. Install it with: <code>composer require drupal/@machine</code>', [
        '@description' => $details['description'] ?? '',
        '@machine' => $module_machine,
      ]),
      'tags' => ['module'],
    ];
  }

  /**
   * Gets the URL structure issues content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the issues.
   */
  protected function getUrlStructureIssuesContent(array $files): array {
    $results = $files['url_structure_issues']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('All entity bundles have properly configured URL patterns.'),
          'success'
        ),
      ];
    }

    $issues = [];
    foreach ($results as $item) {
      $issues[] = $this->ui->issue($this->buildUrlStructureIssueData($item));
    }

    return [
      'list' => $this->ui->issueList($issues),
    ];
  }

  /**
   * Builds issue data for a single URL structure result item.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return array<string, mixed>
   *   The issue data array for ui->issue().
   */
  private function buildUrlStructureIssueData(array $item): array {
    $details = $item['details'] ?? [];
    $code = $item['code'] ?? '';

    $tags = $this->buildUrlStructureIssueTags($details, $code);
    [$label, $description] = $this->buildUrlStructureIssueText($details, $code);

    $entity_type_label = $details['entity_type_label'] ?? $details['entity_type'] ?? '';
    $bundle_label = $details['bundle_label'] ?? $details['bundle'] ?? '';

    return [
      'severity' => $item['severity'] ?? 'warning',
      'code' => $code,
      'file' => $entity_type_label . ': ' . $bundle_label,
      'label' => $label,
      'description' => $description,
      'tags' => $tags,
    ];
  }

  /**
   * Builds tags for a URL structure issue.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   * @param string $code
   *   The issue code.
   *
   * @return array<string>
   *   The tags array.
   */
  private function buildUrlStructureIssueTags(array $details, string $code): array {
    $tags = [];
    if (!empty($details['entity_type'])) {
      $tags[] = $details['entity_type'];
    }

    $code_tags = [
      'PATHAUTO_LANGUAGE_MISSING' => 'language',
      'PATHAUTO_PATTERN_MISSING' => 'missing_pattern',
    ];
    if (isset($code_tags[$code])) {
      $tags[] = $code_tags[$code];
    }

    return $tags;
  }

  /**
   * Builds label and description text for a URL structure issue.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   * @param string $code
   *   The issue code.
   *
   * @return array{0: string, 1: string}
   *   Tuple of [label, description].
   */
  private function buildUrlStructureIssueText(array $details, string $code): array {
    if ($code === 'PATHAUTO_LANGUAGE_MISSING') {
      $language_name = $details['language_name'] ?? $details['language'] ?? '';
      return [
        (string) $this->t('URL Pattern Missing for Language'),
        // The issue description is filtered as HTML, not escaped, so the
        // translated text keeps its escaped placeholder.
        (string) $this->t('This bundle does not have a URL pattern configured for the @lang language. URLs in this language will not be SEO-friendly and may use internal node IDs instead of meaningful paths.', [
          '@lang' => $language_name,
        ]),
      ];
    }

    return [
      (string) $this->t('URL Pattern Missing'),
      (string) $this->t('This bundle does not have a Pathauto URL pattern configured. Content of this type will not have SEO-friendly URLs, potentially hurting search engine rankings.'),
    ];
  }

  /**
   * Gets the media SEO issues content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the issues.
   */
  protected function getMediaSeoIssuesContent(array $files): array {
    $results = $files['media_seo_issues']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('All image fields have alt text properly configured.'),
          'success'
        ),
      ];
    }

    $issues = [];
    foreach ($results as $item) {
      $issues[] = $this->buildMediaSeoIssue($item);
    }

    return [
      'list' => $this->ui->issueList($issues),
    ];
  }

  /**
   * Builds a single media SEO issue item.
   *
   * @param array<string, mixed> $item
   *   The result item with severity, code, and details.
   *
   * @return array<string, mixed>
   *   A UI issue render array.
   */
  private function buildMediaSeoIssue(array $item): array {
    $details = $item['details'] ?? [];

    $field_label = $details['field_label'] ?? $details['field_name'] ?? '';
    $entity_type_label = $details['entity_type_label'] ?? '';
    $bundle_label = $details['bundle_label'] ?? '';
    $file = $field_label . ' (' . $entity_type_label . ': ' . $bundle_label . ')';

    return $this->ui->issue([
      'severity' => $item['severity'] ?? 'warning',
      'code' => $item['code'] ?? 'IMAGE_ALT_DISABLED',
      'file' => $file,
      'label' => (string) $this->t('Alt Text Disabled'),
      'description' => (string) $this->t('This image field does not have alt text enabled. Alt text is essential for accessibility (screen readers) and SEO. Search engines use alt text to understand image content. Enable it in the field settings.'),
      'tags' => [$details['entity_type'] ?? 'unknown'],
    ]);
  }

  /**
   * Gets the modules status content (table).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the modules status tables.
   */
  protected function getModulesStatusContent(array $files): array {
    // Essential modules table.
    $essential_headers = [
      (string) $this->t('Module'),
      (string) $this->t('Machine Name'),
      (string) $this->t('Description'),
      (string) $this->t('Status'),
    ];

    $essential_rows = [];
    foreach ($this->getEssentialModules() as $module => $info) {
      $installed = $this->moduleHandler->moduleExists($module);
      $not_needed = !$installed && $this->isModuleNotNeeded($module);
      if ($installed) {
        $status_label = (string) $this->t('Installed');
        $status = 'ok';
      }
      elseif ($not_needed) {
        $status_label = (string) $this->t('Not needed');
        $status = 'info';
      }
      else {
        $status_label = (string) $this->t('MISSING');
        $status = 'error';
      }
      $essential_rows[] = $this->ui->row([
        $info['label'],
        $this->ui->cell('<code>' . $module . '</code>'),
        $info['description'],
        $this->ui->cell($status_label, ['status' => $status]),
      ], $status === 'error' ? 'error' : NULL);
    }

    // Recommended modules table.
    $recommended_rows = [];
    foreach ($this->getRecommendedModules() as $module => $info) {
      $installed = $this->moduleHandler->moduleExists($module);
      $recommended_rows[] = $this->ui->row([
        $info['label'],
        $this->ui->cell('<code>' . $module . '</code>'),
        $info['description'],
        $this->ui->cell(
          $installed ? (string) $this->t('Installed') : (string) $this->t('Recommended'),
          ['status' => $installed ? 'ok' : 'notice']
        ),
      ]);
    }

    return [
      'essential_title' => ['#markup' => '<h4>' . (string) $this->t('Essential Modules') . '</h4>'],
      'essential_table' => $this->ui->table($essential_headers, $essential_rows),
      'recommended_title' => ['#markup' => '<h4>' . (string) $this->t('Recommended Modules') . '</h4>'],
      'recommended_table' => $this->ui->table($essential_headers, $recommended_rows),
    ];
  }

  /**
   * Gets the URL structure status content (table).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the URL structure status table.
   */
  protected function getUrlStructureStatusContent(array $files): array {
    $url_data = $files['url_structure_status'] ?? [];
    $stats = $url_data['stats'] ?? [];
    $bundle_analysis = $url_data['bundle_analysis'] ?? [];

    if (!($stats['pathauto_installed'] ?? FALSE)) {
      return [
        'error' => $this->ui->message(
          (string) $this->t('Pathauto module is not installed. Install it to generate SEO-friendly URLs automatically.'),
          'error'
        ),
      ];
    }

    $is_multilingual = $stats['is_multilingual'] ?? FALSE;
    $language_names = $stats['language_names'] ?? [];

    $summary_text = $this->buildUrlStructureSummary($stats, $is_multilingual, $language_names);
    $headers = $this->buildUrlStructureHeaders($is_multilingual);
    $rows = $this->buildUrlStructureRows($bundle_analysis, $is_multilingual, $language_names);

    return [
      'summary' => $this->ui->message($summary_text, 'info'),
      'table' => $this->ui->table($headers, $rows),
    ];
  }

  /**
   * Builds the summary text for URL structure status.
   *
   * @param array<string, mixed> $stats
   *   The URL structure statistics.
   * @param bool $is_multilingual
   *   Whether the site is multilingual.
   * @param array<string, string> $language_names
   *   Map of language codes to names.
   *
   * @return string
   *   The summary text.
   */
  protected function buildUrlStructureSummary(array $stats, bool $is_multilingual, array $language_names): string {
    $summary_text = (string) $this->t('@configured of @total bundles fully configured.', [
      '@configured' => $stats['bundles_fully_configured'] ?? 0,
      '@total' => $stats['total_bundles'] ?? 0,
    ]);

    if ($is_multilingual) {
      $summary_text .= ' ' . (string) $this->t('Site has @count languages: @langs.', [
        '@count' => count($language_names),
        '@langs' => implode(', ', $language_names),
      ]);
    }

    return $summary_text;
  }

  /**
   * Builds the table headers for URL structure status.
   *
   * @param bool $is_multilingual
   *   Whether the site is multilingual.
   *
   * @return array<string>
   *   The table headers.
   */
  protected function buildUrlStructureHeaders(bool $is_multilingual): array {
    $headers = [
      (string) $this->t('Entity Type'),
      (string) $this->t('Bundle'),
      (string) $this->t('Machine Name'),
      (string) $this->t('Pattern'),
    ];

    if ($is_multilingual) {
      $headers[] = (string) $this->t('Languages');
    }

    $headers[] = (string) $this->t('Status');

    return $headers;
  }

  /**
   * Builds the table rows for URL structure status.
   *
   * @param array<int, array<string, mixed>> $bundle_analysis
   *   The bundle analysis data.
   * @param bool $is_multilingual
   *   Whether the site is multilingual.
   * @param array<string, string> $language_names
   *   Map of language codes to names.
   *
   * @return array<int, array<string, mixed>>
   *   The table rows.
   */
  protected function buildUrlStructureRows(array $bundle_analysis, bool $is_multilingual, array $language_names): array {
    $rows = [];

    foreach ($bundle_analysis as $data) {
      $rows[] = $this->buildUrlStructureRow($data, $is_multilingual, $language_names);
    }

    return $rows;
  }

  /**
   * Builds a single table row for URL structure status.
   *
   * @param array<string, mixed> $data
   *   The bundle data.
   * @param bool $is_multilingual
   *   Whether the site is multilingual.
   * @param array<string, string> $language_names
   *   Map of language codes to names.
   *
   * @return array<string, mixed>
   *   The table row render data.
   */
  protected function buildUrlStructureRow(array $data, bool $is_multilingual, array $language_names): array {
    $has_pattern = $data['has_pattern'] ?? FALSE;
    $status_info = $this->resolveUrlStructureStatus($data, $is_multilingual, $language_names);
    $pattern_info = $this->resolvePatternInfo($data, $has_pattern);

    $cells = [
      $data['entity_type_label'] ?? '',
      $data['bundle_label'] ?? '',
      $this->ui->cell('<code>' . ($data['bundle'] ?? '') . '</code>'),
      $this->ui->cell($pattern_info),
    ];

    if ($is_multilingual) {
      $cells[] = $this->resolveLanguagesCell($data, $has_pattern, $language_names);
    }

    $cells[] = $status_info['cell'];

    return $this->ui->row($cells, $status_info['severity']);
  }

  /**
   * Resolves the status cell and row severity for a bundle.
   *
   * @param array<string, mixed> $data
   *   The bundle data.
   * @param bool $is_multilingual
   *   Whether the site is multilingual.
   * @param array<string, string> $language_names
   *   Map of language codes to names.
   *
   * @return array{cell: array<string, mixed>, severity: string|null}
   *   The status cell and row severity.
   */
  protected function resolveUrlStructureStatus(array $data, bool $is_multilingual, array $language_names): array {
    if (!($data['has_pattern'] ?? FALSE)) {
      return [
        'cell' => $this->ui->cell((string) $this->t('No pattern'), ['status' => 'warning']),
        'severity' => 'warning',
      ];
    }

    if ($is_multilingual && !($data['all_languages_covered'] ?? FALSE)) {
      $missing_langs = $data['languages_missing'] ?? [];
      $missing_names = array_map(
        fn($code) => $language_names[$code] ?? $code,
        $missing_langs
      );
      $status = (string) $this->t('Missing: @langs', ['@langs' => implode(', ', $missing_names)]);
      return [
        'cell' => $this->ui->cell($status, ['status' => 'error']),
        'severity' => 'error',
      ];
    }

    return [
      'cell' => $this->ui->cell((string) $this->t('OK'), ['status' => 'ok']),
      'severity' => NULL,
    ];
  }

  /**
   * Resolves the pattern info display string for a bundle.
   *
   * @param array<string, mixed> $data
   *   The bundle data.
   * @param bool $has_pattern
   *   Whether the bundle has a pattern.
   *
   * @return string
   *   The pattern info string.
   */
  protected function resolvePatternInfo(array $data, bool $has_pattern): string {
    if (!$has_pattern) {
      return '-';
    }

    $pattern_info = $data['pattern_string'] ?? '';
    if ($data['applies_to_all_bundles'] ?? FALSE) {
      $pattern_info .= ' <small>' . $this->t('(all bundles)') . '</small>';
    }

    return $pattern_info;
  }

  /**
   * Resolves the languages cell display string for a bundle.
   *
   * @param array<string, mixed> $data
   *   The bundle data.
   * @param bool $has_pattern
   *   Whether the bundle has a pattern.
   * @param array<string, string> $language_names
   *   Map of language codes to names.
   *
   * @return string
   *   The languages cell string.
   */
  protected function resolveLanguagesCell(array $data, bool $has_pattern, array $language_names): string {
    if (!$has_pattern) {
      return '-';
    }

    $covered_langs = $data['languages_covered'] ?? [];
    if (count($covered_langs) >= count($language_names)) {
      return (string) $this->t('All');
    }

    $covered_names = array_map(
      fn($code) => $language_names[$code] ?? $code,
      $covered_langs
    );

    return implode(', ', $covered_names);
  }

  /**
   * Gets the media SEO status content (table).
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the media SEO status table.
   */
  protected function getMediaSeoStatusContent(array $files): array {
    $media_data = $files['media_seo_status'] ?? [];
    $stats = $media_data['stats'] ?? [];
    $fields = $media_data['fields'] ?? [];

    $total = $stats['total_image_fields'] ?? 0;

    if ($total === 0) {
      return [
        'no_fields' => $this->ui->message(
          (string) $this->t('No image fields found in the system.'),
          'info'
        ),
      ];
    }

    $summary_text = (string) $this->t('@total image fields found. @alt have alt enabled, @title have title enabled.', [
      '@total' => $total,
      '@alt' => $stats['fields_with_alt_enabled'] ?? 0,
      '@title' => $stats['fields_with_title_enabled'] ?? 0,
    ]);

    $headers = [
      (string) $this->t('Entity Type'),
      (string) $this->t('Bundle'),
      (string) $this->t('Field'),
      (string) $this->t('Machine Name'),
      (string) $this->t('Alt Text'),
      (string) $this->t('Title'),
    ];

    $rows = [];
    foreach ($fields as $field_data) {
      $rows[] = $this->buildMediaSeoFieldRow($field_data);
    }

    return [
      'summary' => $this->ui->message($summary_text, 'info'),
      'table' => $this->ui->table($headers, $rows),
    ];
  }

  /**
   * Builds a single table row for a media SEO image field.
   *
   * @param array<string, mixed> $field_data
   *   The field data containing entity type, bundle, field info,
   *   and alt/title configuration.
   *
   * @return array<string, mixed>
   *   The table row render data.
   */
  protected function buildMediaSeoFieldRow(array $field_data): array {
    $alt_enabled = (bool) ($field_data['alt_enabled'] ?? FALSE);
    $title_enabled = (bool) ($field_data['title_enabled'] ?? FALSE);
    $row_severity = !$alt_enabled ? 'warning' : NULL;

    return $this->ui->row([
      $field_data['entity_type_label'] ?? '',
      $field_data['bundle_label'] ?? '',
      $field_data['field_label'] ?? '',
      $this->ui->cell('<code>' . ($field_data['field_name'] ?? '') . '</code>'),
      $this->buildEnabledDisabledCell($alt_enabled),
      $this->buildEnabledDisabledCell($title_enabled),
    ], $row_severity);
  }

  /**
   * Builds an enabled/disabled status cell.
   *
   * @param bool $enabled
   *   Whether the feature is enabled.
   *
   * @return array<string, mixed>
   *   The cell render data.
   */
  protected function buildEnabledDisabledCell(bool $enabled): array {
    return $this->ui->cell(
      $enabled ? (string) $this->t('Enabled') : (string) $this->t('Disabled'),
      ['status' => $enabled ? 'ok' : 'warning']
    );
  }

  /**
   * Gets the important paths that should NOT be blocked in robots.txt.
   *
   * @return array<string, string>
   *   Path descriptions keyed by path.
   */
  protected function getImportantPaths(): array {
    return [
      '/' => (string) $this->t('Root path - blocks entire site'),
      '/node/' => (string) $this->t('Content nodes'),
      '/taxonomy/' => (string) $this->t('Taxonomy pages'),
      '/user/' => (string) $this->t('User pages (may be intentional)'),
    ];
  }

  /**
   * Gets the paths that SHOULD be blocked in production robots.txt.
   *
   * @return array<string, string>
   *   Path descriptions keyed by path.
   */
  protected function getShouldBlockPaths(): array {
    return [
      '/admin/' => (string) $this->t('Admin pages'),
      '/node/add/' => (string) $this->t('Content creation'),
      '/user/login' => (string) $this->t('Login page'),
      '/user/register' => (string) $this->t('Registration page'),
      '/search/' => (string) $this->t('Search pages (optional)'),
    ];
  }

  /**
   * Analyzes the robots.txt file.
   *
   * Checks for:
   * - File existence
   * - Sitemap reference (unless ignored by configuration)
   * - Blocking important paths
   * - Common misconfigurations.
   *
   * @param array<string, bool> $ignore_config
   *   The ignore configuration flags.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeRobotsTxt(array $ignore_config): array {
    $file_info = $this->findRobotsTxtFile();

    if ($file_info === NULL) {
      return $this->buildRobotsTxtNotFoundResult();
    }

    $parsed = $this->parseRobotsTxtContent($file_info['content']);
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $this->addSitemapResults($parsed, $ignore_config, $results, $warnings);
    $this->addUserAgentResults($parsed, $results, $warnings);
    $this->addBlockedPathResults($parsed, $results, $errors, $warnings);
    $this->addAdminBlockingResults($parsed, $results, $notices);

    // Add general info about the file.
    $results[] = $this->createResultItem(
      'info',
      'ROBOTS_FILE_INFO',
      $this->t('robots.txt found with @disallow disallow rules.', [
        '@disallow' => count($parsed['disallowed_paths']),
      ]),
      [
        'path' => $file_info['path'],
        'disallowed_paths' => $parsed['disallowed_paths'],
        'sitemaps' => $parsed['sitemaps'],
      ]
    );

    $result = $this->createResult($results, $errors, $warnings, $notices);
    $result['stats'] = [
      'file_exists' => TRUE,
      'file_path' => $file_info['path'],
      'file_size' => strlen($file_info['content']),
      'has_sitemap' => $parsed['has_sitemap'],
      'has_user_agent' => $parsed['has_user_agent'],
      'sitemaps_count' => count($parsed['sitemaps']),
      'disallow_count' => count($parsed['disallowed_paths']),
    ];
    $result['content'] = $file_info['content'];
    $result['sitemaps'] = $parsed['sitemaps'];
    $result['disallowed_paths'] = $parsed['disallowed_paths'];

    return $result;
  }

  /**
   * Finds the robots.txt file in common locations.
   *
   * @return array{content: string, path: string}|null
   *   File info with content and path, or NULL if not found.
   */
  protected function findRobotsTxtFile(): ?array {
    $robots_paths = [
      DRUPAL_ROOT . '/robots.txt',
      DRUPAL_ROOT . '/../robots.txt',
    ];

    foreach ($robots_paths as $path) {
      $real_path = realpath($path);
      if ($real_path && file_exists($real_path) && is_readable($real_path)) {
        $content = file_get_contents($real_path);
        if ($content !== FALSE) {
          return ['content' => $content, 'path' => $real_path];
        }
      }
    }

    return NULL;
  }

  /**
   * Builds the result when robots.txt is not found.
   *
   * @return array<string, mixed>
   *   The analysis result with error.
   */
  protected function buildRobotsTxtNotFoundResult(): array {
    $robots_paths = [
      DRUPAL_ROOT . '/robots.txt',
      DRUPAL_ROOT . '/../robots.txt',
    ];

    $results = [];
    $results[] = $this->createResultItem(
      'error',
      'ROBOTS_NOT_FOUND',
      (string) $this->t('robots.txt file not found. Search engines may have unrestricted access to all paths.'),
      ['searched_paths' => $robots_paths]
    );

    $result = $this->createResult($results, 1, 0, 0);
    $result['stats'] = [
      'file_exists' => FALSE,
      'file_path' => NULL,
      'file_size' => 0,
    ];
    return $result;
  }

  /**
   * Parses robots.txt content into structured data.
   *
   * @param string $content
   *   The raw robots.txt content.
   *
   * @return array<string, mixed>
   *   Parsed data structure with keys: has_sitemap, has_user_agent, sitemaps,
   *   disallowed_paths, blocked_important, blocked_should_block, lines.
   */
  protected function parseRobotsTxtContent(string $content): array {
    $lines = explode("\n", $content);
    $parsed = [
      'has_sitemap' => FALSE,
      'has_user_agent' => FALSE,
      'sitemaps' => [],
      'disallowed_paths' => [],
      'blocked_important' => [],
      'blocked_should_block' => [],
      'lines' => $lines,
    ];

    foreach ($lines as $line_number => $line) {
      $trimmed_line = trim($line);

      if (empty($trimmed_line) || str_starts_with($trimmed_line, '#')) {
        continue;
      }

      $this->parseRobotsTxtDirective($trimmed_line, $line, $line_number, $parsed);
    }

    return $parsed;
  }

  /**
   * Parses a single robots.txt directive line.
   *
   * @param string $trimmed_line
   *   The trimmed line content.
   * @param string $original_line
   *   The original line content (with whitespace).
   * @param int $line_number
   *   The 0-indexed line number.
   * @param array<string, mixed> $parsed
   *   The parsed data structure (passed by reference).
   */
  protected function parseRobotsTxtDirective(string $trimmed_line, string $original_line, int $line_number, array &$parsed): void {
    if (preg_match('/^User-agent:\s*(.+)$/i', $trimmed_line)) {
      $parsed['has_user_agent'] = TRUE;
    }
    elseif (preg_match('/^Sitemap:\s*(.+)$/i', $trimmed_line, $matches)) {
      $parsed['has_sitemap'] = TRUE;
      $parsed['sitemaps'][] = trim($matches[1]);
    }
    elseif (preg_match('/^Disallow:\s*(.*)$/i', $trimmed_line, $matches)) {
      $path = trim($matches[1]);
      if (!empty($path)) {
        $parsed['disallowed_paths'][] = $path;
        $this->classifyDisallowedPath($path, $original_line, $line_number, $parsed);
      }
    }
  }

  /**
   * Classifies a disallowed path as important or should-block.
   *
   * @param string $path
   *   The disallowed path.
   * @param string $original_line
   *   The original line content.
   * @param int $line_number
   *   The 0-indexed line number.
   * @param array<string, mixed> $parsed
   *   The parsed data structure (passed by reference).
   */
  protected function classifyDisallowedPath(string $path, string $original_line, int $line_number, array &$parsed): void {
    foreach ($this->getImportantPaths() as $important => $description) {
      if ($path === $important || ($important !== '/' && str_starts_with($important, $path))) {
        $parsed['blocked_important'][$path] = [
          'description' => $description,
          'line_number' => $line_number,
          'line_content' => $original_line,
        ];
      }
    }

    foreach ($this->getShouldBlockPaths() as $should_block => $description) {
      if (str_starts_with($should_block, $path) || $path === $should_block) {
        $parsed['blocked_should_block'][$should_block] = TRUE;
      }
    }
  }

  /**
   * Adds sitemap-related results to the results array.
   *
   * @param array<string, mixed> $parsed
   *   The parsed robots.txt data.
   * @param array<string, bool> $ignore_config
   *   The ignore configuration flags.
   * @param array<int, array<string, mixed>> $results
   *   The results array (passed by reference).
   * @param int $warnings
   *   The warnings counter (passed by reference).
   */
  protected function addSitemapResults(array $parsed, array $ignore_config, array &$results, int &$warnings): void {
    if (!$parsed['has_sitemap'] && !$ignore_config['ignore_robots_sitemap']) {
      $results[] = $this->createResultItem(
        'warning',
        'ROBOTS_NO_SITEMAP',
        (string) $this->t('No Sitemap directive found in robots.txt. Add a Sitemap line to help search engines discover your content.'),
        ['recommendation' => 'Sitemap: https://example.com/sitemap.xml']
      );
      $warnings++;
    }
    elseif ($parsed['has_sitemap']) {
      $results[] = $this->createResultItem(
        'info',
        'ROBOTS_HAS_SITEMAP',
        $this->t('Sitemap reference found: @sitemaps', [
          '@sitemaps' => implode(', ', $parsed['sitemaps']),
        ]),
        ['sitemaps' => $parsed['sitemaps']]
      );
    }
  }

  /**
   * Adds User-agent related results to the results array.
   *
   * @param array<string, mixed> $parsed
   *   The parsed robots.txt data.
   * @param array<int, array<string, mixed>> $results
   *   The results array (passed by reference).
   * @param int $warnings
   *   The warnings counter (passed by reference).
   */
  protected function addUserAgentResults(array $parsed, array &$results, int &$warnings): void {
    if (!$parsed['has_user_agent']) {
      $results[] = $this->createResultItem(
        'warning',
        'ROBOTS_NO_USER_AGENT',
        (string) $this->t('No User-agent directive found. Robots.txt may not be effective.'),
        ['recommendation' => 'Add "User-agent: *" as the first directive']
      );
      $warnings++;
    }
  }

  /**
   * Adds blocked important path results to the results array.
   *
   * @param array<string, mixed> $parsed
   *   The parsed robots.txt data.
   * @param array<int, array<string, mixed>> $results
   *   The results array (passed by reference).
   * @param int $errors
   *   The errors counter (passed by reference).
   * @param int $warnings
   *   The warnings counter (passed by reference).
   */
  protected function addBlockedPathResults(array $parsed, array &$results, int &$errors, int &$warnings): void {
    foreach ($parsed['blocked_important'] as $path => $info) {
      $severity = ($path === '/') ? 'error' : 'warning';
      $code_snippet = $this->buildCodeSnippet($parsed['lines'], $info['line_number'], 2);

      $results[] = $this->createResultItem(
        $severity,
        'ROBOTS_BLOCKING_IMPORTANT',
        $this->t('Blocking important path: @path - @description', [
          '@path' => $path,
          '@description' => $info['description'],
        ]),
        [
          'path' => $path,
          'description' => $info['description'],
          'line_number' => $info['line_number'] + 1,
          'line_content' => $info['line_content'],
          'code_snippet' => $code_snippet,
        ]
      );
      if ($severity === 'error') {
        $errors++;
      }
      else {
        $warnings++;
      }
    }
  }

  /**
   * Adds admin blocking notice results to the results array.
   *
   * @param array<string, mixed> $parsed
   *   The parsed robots.txt data.
   * @param array<int, array<string, mixed>> $results
   *   The results array (passed by reference).
   * @param int $notices
   *   The notices counter (passed by reference).
   */
  protected function addAdminBlockingResults(array $parsed, array &$results, int &$notices): void {
    if (empty($parsed['blocked_should_block'])) {
      $results[] = $this->createResultItem(
        'notice',
        'ROBOTS_ADMIN_NOT_BLOCKED',
        (string) $this->t('Admin and sensitive paths are not explicitly blocked. Consider adding Disallow rules for /admin/, /node/add/, etc.'),
        ['suggested_blocks' => array_keys($this->getShouldBlockPaths())]
      );
      $notices++;
    }
  }

  /**
   * Builds the robots.txt issues file (errors and warnings only).
   *
   * @param array<string, mixed> $robots_txt
   *   The full robots.txt analysis.
   *
   * @return array<string, mixed>
   *   Filtered results containing only errors and warnings.
   */
  protected function buildRobotsTxtIssuesFile(array $robots_txt): array {
    $results = [];
    $errors = 0;
    $warnings = 0;

    foreach ($robots_txt['results'] ?? [] as $item) {
      $severity = $item['severity'] ?? 'notice';
      if ($severity === 'error') {
        $results[] = $item;
        $errors++;
      }
      elseif ($severity === 'warning') {
        $results[] = $item;
        $warnings++;
      }
    }

    return $this->createResult($results, $errors, $warnings, 0);
  }

  /**
   * Gets the robots.txt issues content (faceted list).
   *
   * @param array<string, mixed> $files
   *   The analysis files.
   *
   * @return array<string, mixed>
   *   Render array for the issues.
   */
  protected function getRobotsTxtIssuesContent(array $files): array {
    $results = $files['robots_txt_issues']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('robots.txt is properly configured with no issues.'),
          'success'
        ),
      ];
    }

    $issues = [];
    foreach ($results as $item) {
      $issue_data = $this->buildRobotsTxtIssueData($item);
      $issues[] = $this->ui->issue($issue_data);
    }

    return [
      'list' => $this->ui->issueList($issues),
    ];
  }

  /**
   * Builds issue data for a single robots.txt result item.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return array<string, mixed>
   *   The issue data array for ui->issue().
   */
  private function buildRobotsTxtIssueData(array $item): array {
    $details = $item['details'] ?? [];
    $code = $item['code'] ?? '';

    $issue_parts = $this->getRobotsTxtIssueParts($code, $details, $item);

    return [
      'severity' => $item['severity'] ?? 'warning',
      'code' => $code,
      'file' => $issue_parts['file'],
      'label' => $issue_parts['label'],
      'description' => $issue_parts['description'],
      'tags' => $issue_parts['tags'],
      'code_snippet' => $issue_parts['code_snippet'],
    ];
  }

  /**
   * Gets the display parts for a robots.txt issue by code.
   *
   * @param string $code
   *   The issue code.
   * @param array<string, mixed> $details
   *   The issue details.
   * @param array<string, mixed> $item
   *   The full result item.
   *
   * @return array<string, mixed>
   *   Array with file, label, description, tags, and code_snippet keys.
   */
  private function getRobotsTxtIssueParts(string $code, array $details, array $item): array {
    if ($code === 'ROBOTS_BLOCKING_IMPORTANT') {
      return $this->buildBlockingImportantIssueParts($details, $item);
    }

    return $this->getStaticRobotsTxtIssueParts($code, $item);
  }

  /**
   * Gets the display parts for a static (non-dynamic) robots.txt issue.
   *
   * @param string $code
   *   The issue code.
   * @param array<string, mixed> $item
   *   The full result item.
   *
   * @return array<string, mixed>
   *   Array with file, label, description, tags, and code_snippet keys.
   */
  private function getStaticRobotsTxtIssueParts(string $code, array $item): array {
    $map = [
      'ROBOTS_NOT_FOUND' => [
        'file' => 'robots.txt',
        'label' => (string) $this->t('File Not Found'),
        'description' => (string) $this->t('The robots.txt file does not exist. Create one in your web root to control search engine crawling. Without it, all paths are accessible to crawlers.'),
        'tags' => ['missing', 'critical'],
      ],
      'ROBOTS_NO_SITEMAP' => [
        'file' => 'Sitemap directive',
        'label' => (string) $this->t('Missing Sitemap Reference'),
        'description' => $this->t('Add a Sitemap directive to help search engines discover your content. Example: <code>Sitemap: https://yoursite.com/sitemap.xml</code>'),
        'tags' => ['sitemap', 'seo'],
      ],
      'ROBOTS_NO_USER_AGENT' => [
        'file' => 'User-agent directive',
        'label' => (string) $this->t('Missing User-agent'),
        'description' => $this->t('The robots.txt should start with a User-agent directive. Add <code>User-agent: *</code> to apply rules to all crawlers.'),
        'tags' => ['syntax'],
      ],
    ];

    $parts = $map[$code] ?? [
      'file' => 'robots.txt',
      'label' => $item['message'] ?? '',
      'description' => '',
      'tags' => ['other'],
    ];
    $parts['code_snippet'] = NULL;

    return $parts;
  }

  /**
   * Builds the display parts for a ROBOTS_BLOCKING_IMPORTANT issue.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   * @param array<string, mixed> $item
   *   The full result item.
   *
   * @return array<string, mixed>
   *   Array with file, label, description, tags, and code_snippet keys.
   */
  private function buildBlockingImportantIssueParts(array $details, array $item): array {
    return [
      'file' => $this->buildBlockingImportantFile($details),
      'label' => $this->buildBlockingImportantLabel($details),
      'description' => $this->buildBlockingImportantDescription($details),
      'tags' => ['blocking', 'seo'],
      'code_snippet' => $this->buildBlockingImportantCodeSnippet($details, $item),
    ];
  }

  /**
   * Builds the file identifier for a blocking important path issue.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   *
   * @return string
   *   The file identifier string.
   */
  private function buildBlockingImportantFile(array $details): string {
    return 'robots.txt:' . ($details['line_number'] ?? '');
  }

  /**
   * Builds the label for a blocking important path issue.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   *
   * @return string
   *   The human-readable label.
   */
  private function buildBlockingImportantLabel(array $details): string {
    return $this->plainText($this->t('Blocking Important Path: @path', [
      '@path' => $details['path'] ?? '',
    ]));
  }

  /**
   * Builds the description for a blocking important path issue.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   *
   * @return string
   *   The description text.
   */
  private function buildBlockingImportantDescription(array $details): string {
    $path = $details['path'] ?? '';
    // The issue description is filtered as HTML, not escaped.
    return (string) $this->t('This disallow rule blocks @desc. If this is unintentional, remove or modify this rule. Blocking important content paths hurts SEO.', [
      '@desc' => $details['description'] ?? $path,
    ]);
  }

  /**
   * Builds the code snippet for a blocking important path issue.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   * @param array<string, mixed> $item
   *   The full result item.
   *
   * @return array<string, mixed>|null
   *   The code snippet render array, or NULL if not available.
   */
  private function buildBlockingImportantCodeSnippet(array $details, array $item): ?array {
    $code_context = $details['code_snippet'] ?? NULL;
    if ($code_context && !empty($code_context['lines'])) {
      return $this->ui->code(
        $code_context['lines'],
        [
          'highlight_line' => $code_context['highlight_line'] ?? NULL,
          'severity' => $item['severity'] ?? 'warning',
        ]
      );
    }
    return NULL;
  }

  /**
   * Gets the robots.txt status content (informational table).
   *
   * @param array<string, mixed> $files
   *   The analysis files.
   *
   * @return array<string, mixed>
   *   Render array for the status table.
   */
  protected function getRobotsTxtStatusContent(array $files): array {
    $data = $files['robots_txt_status'] ?? [];
    $stats = $data['stats'] ?? [];

    if (!($stats['file_exists'] ?? FALSE)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('robots.txt file not found. Create one in your web root to control search engine access.'),
          'warning'
        ),
      ];
    }

    return $this->buildRobotsTxtSections($data, $stats);
  }

  /**
   * Builds the robots.txt status sections when the file exists.
   *
   * @param array<string, mixed> $data
   *   The robots.txt analysis data.
   * @param array<string, mixed> $stats
   *   The robots.txt stats (file_path, disallow_count, sitemaps_count).
   *
   * @return array<string, mixed>
   *   Render array with summary and detail sections.
   */
  private function buildRobotsTxtSections(array $data, array $stats): array {
    $summary_text = (string) $this->t('File found at @path. @disallow disallow rules, @sitemaps sitemap reference(s).', [
      '@path' => $stats['file_path'] ?? 'unknown',
      '@disallow' => $stats['disallow_count'] ?? 0,
      '@sitemaps' => $stats['sitemaps_count'] ?? 0,
    ]);

    $content = [];
    $content['summary'] = $this->ui->message($summary_text, 'info');

    $this->addRobotsSitemapsSection($data['sitemaps'] ?? [], $content);
    $this->addRobotsDisallowSection($data['disallowed_paths'] ?? [], $content);
    $this->addRobotsRawContentSection($data['content'] ?? '', $content);

    return $content;
  }

  /**
   * Adds the sitemaps section to the robots.txt status content.
   *
   * @param array<string> $sitemaps
   *   The sitemap URLs.
   * @param array<string, mixed> $content
   *   The content render array to append to.
   */
  private function addRobotsSitemapsSection(array $sitemaps, array &$content): void {
    if (empty($sitemaps)) {
      return;
    }

    $content['sitemaps_title'] = ['#markup' => '<h4>' . (string) $this->t('Sitemap References') . '</h4>'];
    $sitemap_rows = [];
    foreach ($sitemaps as $sitemap) {
      $sitemap_link = '<a href="' . htmlspecialchars($sitemap) . '" target="_blank">' . htmlspecialchars($sitemap) . '</a>';
      $sitemap_rows[] = $this->ui->row([$this->ui->cell($sitemap_link)]);
    }
    $content['sitemaps_table'] = $this->ui->table(
      [(string) $this->t('Sitemap URL')],
      $sitemap_rows
    );
  }

  /**
   * Adds the disallow rules section to the robots.txt status content.
   *
   * @param array<string> $disallowed
   *   The disallowed paths.
   * @param array<string, mixed> $content
   *   The content render array to append to.
   */
  private function addRobotsDisallowSection(array $disallowed, array &$content): void {
    if (empty($disallowed)) {
      return;
    }

    $content['disallow_title'] = ['#markup' => '<h4>' . (string) $this->t('Disallow Rules') . '</h4>'];
    $disallow_rows = [];
    foreach ($disallowed as $path) {
      $disallow_rows[] = $this->ui->row([
        $this->ui->cell('<code>' . htmlspecialchars($path) . '</code>'),
      ]);
    }
    $content['disallow_table'] = $this->ui->table(
      [(string) $this->t('Blocked Path')],
      $disallow_rows
    );
  }

  /**
   * Adds the raw file content section to the robots.txt status content.
   *
   * @param string $raw_content
   *   The raw robots.txt content.
   * @param array<string, mixed> $content
   *   The content render array to append to.
   */
  private function addRobotsRawContentSection(string $raw_content, array &$content): void {
    if (empty($raw_content)) {
      return;
    }

    $content['raw_title'] = ['#markup' => '<h4>' . (string) $this->t('File Content') . '</h4>'];
    $content['raw_content'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-code-block']],
      'code' => [
        '#markup' => '<pre><code>' . htmlspecialchars($raw_content) . '</code></pre>',
      ],
    ];
  }

  /**
   * Builds a code snippet with context lines.
   *
   * @param array<int, string> $lines
   *   All lines of the file.
   * @param int $target_line
   *   The target line number (0-indexed).
   * @param int $context
   *   Number of lines to show before and after.
   *
   * @return array<string, mixed>
   *   Array with 'lines' containing line data and
   *   'highlight_line' for the target.
   */
  protected function buildCodeSnippet(array $lines, int $target_line, int $context = 2): array {
    $total_lines = count($lines);
    $start = max(0, $target_line - $context);
    $end = min($total_lines - 1, $target_line + $context);

    $snippet_lines = [];
    for ($i = $start; $i <= $end; $i++) {
      $snippet_lines[] = [
        'number' => $i + 1,
        'content' => $lines[$i],
        'is_highlight' => ($i === $target_line),
      ];
    }

    return [
      'lines' => $snippet_lines,
      'highlight_line' => $target_line + 1,
    ];
  }

}
