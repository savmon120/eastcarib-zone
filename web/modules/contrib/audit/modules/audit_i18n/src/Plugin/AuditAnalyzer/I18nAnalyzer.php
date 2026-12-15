<?php

declare(strict_types=1);

namespace Drupal\audit_i18n\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes multilingual configuration.
 */
#[AuditAnalyzer(
  id: 'i18n',
  label: new TranslatableMarkup('Internationalization Audit'),
  description: new TranslatableMarkup('Analyzes language configuration and translation status.'),
  menu_title: new TranslatableMarkup('Internationalization'),
  output_directory: 'i18n',
  weight: 2,
)]
class I18nAnalyzer extends AuditAnalyzerBase {

  /**
   * Score weights for different factors.
   */
  protected const SCORE_WEIGHTS = [
    'modules_installed' => 40,
    'translation_coverage' => 40,
    'hreflang_seo' => 20,
  ];

  /**
   * Gets the required modules for multilingual sites (core modules).
   *
   * @return array<string, array{label: string, description: string}>
   *   Module info keyed by module machine name.
   */
  protected function getRequiredModules(): array {
    return [
      'language' => [
        'label' => (string) $this->t('Language'),
        'description' => (string) $this->t('Allows adding and managing languages on the site. This is the foundation module required for any multilingual setup.'),
      ],
      'locale' => [
        'label' => (string) $this->t('Interface Translation'),
        'description' => (string) $this->t('Translates the built-in user interface, including strings from modules and themes. Essential for displaying the admin and frontend UI in multiple languages.'),
      ],
      'content_translation' => [
        'label' => (string) $this->t('Content Translation'),
        'description' => (string) $this->t('Allows content entities (nodes, taxonomy terms, blocks, etc.) to be translated into different languages. Required if you need multilingual content.'),
      ],
      'config_translation' => [
        'label' => (string) $this->t('Configuration Translation'),
        'description' => (string) $this->t('Allows configuration (site name, views, menus, field labels, etc.) to be translated. Required for a fully localized experience.'),
      ],
    ];
  }

  /**
   * Gets the recommended modules for multilingual sites (contributed modules).
   *
   * @return array<string, array{label: string, description: string}>
   *   Module info keyed by module machine name.
   */
  protected function getRecommendedModules(): array {
    return [
      'drush_language' => [
        'label' => (string) $this->t('Drush Language'),
        'description' => (string) $this->t('Provides Drush commands to export and import interface translations between environments (local, development, production). Allows storing translations as code in Git and deploying them consistently across environments.'),
      ],
    ];
  }

  /**
   * Gets the SEO modules for multilingual sites (hreflang implementation).
   *
   * The hreflang attribute is critical for multilingual SEO as it tells
   * search engines which language version of a page to show users.
   *
   * @return array<string, array<string, string>>
   *   Module info keyed by module machine name.
   */
  protected function getHreflangModules(): array {
    return [
      'content_translation' => [
        'label' => (string) $this->t('Content Translation (core)'),
        'description' => (string) $this->t('Adds hreflang link elements for every viewable translation on the pages of translatable content entities. It does not add an x-default tag and does not cover pages that are not content entities.'),
      ],
      'hreflang' => [
        'label' => (string) $this->t('Hreflang'),
        'description' => (string) $this->t('Adds hreflang link elements to pages to improve multilingual SEO. This is the standalone solution that works out of the box.'),
        'project_url' => 'https://www.drupal.org/project/hreflang',
      ],
      'metatag_hreflang' => [
        'label' => (string) $this->t('Metatag: Hreflang'),
        'description' => (string) $this->t('Provides hreflang meta tags through the Metatag module. Offers more granular control per content type but requires Metatag to be installed.'),
        'requires' => 'metatag',
      ],
    ];
  }

  /**
   * Default minimum translation percentage.
   */
  protected const DEFAULT_MIN_TRANSLATION_PERCENTAGE = 80;

  /**
   * Cached module configuration.
   */
  protected ?ImmutableConfig $moduleConfig = NULL;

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
    $instance->languageManager = $container->get('language_manager');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->database = $container->get('database');
    $instance->configFactory = $container->get('config.factory');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'min_translation_percentage' => [
        '#type' => 'number',
        '#title' => $this->t('Minimum translation percentage'),
        '#description' => $this->t('Minimum required interface translation coverage for each language whose interface is translated (every non-English language, and English only when English translation is enabled). Recommended: 80% minimum for production, 100% ideal. Languages below this threshold will be flagged. Full translation coverage is easily achievable today using AI-powered automated translation tools.'),
        '#default_value' => $config['min_translation_percentage'] ?? self::DEFAULT_MIN_TRANSLATION_PERCENTAGE,
        '#min' => 0,
        '#max' => 100,
        '#step' => 1,
        '#field_suffix' => '%',
        '#required' => TRUE,
      ],
      'check_multilingual_seo' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Analyze multilingual SEO configuration'),
        '#description' => $this->t('When enabled, analyzes SEO-related configurations for multilingual sites. Disable this if SEO is not a priority for your site.'),
        '#default_value' => $config['check_multilingual_seo'] ?? TRUE,
      ],
      'accept_core_hreflang' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Core hreflang is enough for this site'),
        '#description' => $this->t('Core Content Translation adds hreflang tags only to content entity pages: no x-default tag, and none on Views pages, the user login and registration pages or custom routes. Enable this when the site accepts that and does not want an hreflang module: the HREFLANG_CORE finding is kept as acknowledged information and the Hreflang SEO factor scores 100. It does not affect any other hreflang finding.'),
        '#default_value' => $config['accept_core_hreflang'] ?? FALSE,
      ],
    ];
  }

  /**
   * Gets the module configuration.
   */
  protected function getConfig(): ImmutableConfig {
    if ($this->moduleConfig === NULL) {
      $this->moduleConfig = $this->configFactory->get('audit_i18n.settings');
    }
    return $this->moduleConfig;
  }

  /**
   * Gets the configured minimum translation percentage.
   */
  protected function getMinTranslationPercentage(): int {
    return (int) ($this->getConfig()->get('min_translation_percentage') ?? self::DEFAULT_MIN_TRANSLATION_PERCENTAGE);
  }

  /**
   * Checks if multilingual SEO analysis is enabled.
   */
  protected function isMultilingualSeoCheckEnabled(): bool {
    return (bool) ($this->getConfig()->get('check_multilingual_seo') ?? TRUE);
  }

  /**
   * Checks if the site declared core hreflang as enough.
   */
  protected function isCoreHreflangAccepted(): bool {
    return (bool) ($this->getConfig()->get('accept_core_hreflang') ?? FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $languages = $this->languageManager->getLanguages();
    $language_count = count($languages);

    // Monolingual site.
    if ($language_count === 1) {
      $results[] = $this->createResultItem(
        'info',
        'MONOLINGUAL_SITE',
        (string) $this->t('Site is configured with a single language. Multilingual analysis skipped.'),
        ['language_count' => 1]
      );

      $output = $this->createResult($results, 0, 0, $notices);
      $output['_filename'] = 'translations';
      $output['score'] = $this->calculateMonolingualScores();
      $output['stats'] = ['languages' => 1, 'is_multilingual' => FALSE];
      return $output;
    }

    // Build language data.
    $language_data = $this->buildLanguageData($languages);

    // Check for recommended multilingual modules.
    $module_status = $this->checkModuleStatus($results, $warnings, $notices);

    // Check multilingual SEO configuration (hreflang, etc.).
    $seo_check_enabled = $this->isMultilingualSeoCheckEnabled();
    $hreflang_status = [];
    if ($seo_check_enabled) {
      $hreflang_status = $this->checkHreflangStatus($results, $errors, $warnings, $notices);
    }

    // Calculate translation statistics.
    $translation_stats = [];
    if ($this->moduleHandler->moduleExists('locale')) {
      $translation_stats = $this->getTranslationStats($languages, $results, $errors, $warnings, $notices);
    }

    $stats = [
      'languages' => $language_count,
      'is_multilingual' => TRUE,
      'modules' => $module_status,
      'modules_installed' => $module_status['installed_count'],
      'modules_total' => $module_status['total_count'],
      'required_installed' => $module_status['required_installed'],
      'required_total' => $module_status['required_total'],
      'recommended_installed' => $module_status['recommended_installed'],
      'recommended_total' => $module_status['recommended_total'],
      'hreflang' => $hreflang_status,
      'seo_check_enabled' => $seo_check_enabled,
      'translation_stats' => $translation_stats,
    ];

    $scores = $this->calculateScores($stats, $translation_stats, $hreflang_status);

    $output = $this->createResult($results, $errors, $warnings, $notices);
    $output['_filename'] = 'translations';
    $output['score'] = $scores;
    $output['stats'] = $stats;
    $output['languages'] = $language_data;

    return $output;
  }

  /**
   * Builds language data array.
   *
   * @param \Drupal\Core\Language\LanguageInterface[] $languages
   *   Array of language objects.
   *
   * @return array<string, array{name: string, default: bool, direction: string}>
   *   Language data keyed by langcode.
   */
  protected function buildLanguageData(array $languages): array {
    $language_data = [];

    foreach ($languages as $langcode => $language) {
      $language_data[$langcode] = [
        'name' => $language->getName(),
        'default' => $language->isDefault(),
        'direction' => $language->getDirection(),
      ];
    }

    return $language_data;
  }

  /**
   * Checks the status of required and recommended multilingual modules.
   *
   * @param array<int, array<string, mixed>> $results
   *   Results array (passed by reference).
   * @param int $warnings
   *   Warning counter (passed by reference).
   * @param int $notices
   *   Notice counter (passed by reference).
   *
   * @return array<string, mixed>
   *   Module status data.
   */
  protected function checkModuleStatus(array &$results, int &$warnings, int &$notices): array {
    $required_count = count($this->getRequiredModules());
    $recommended_count = count($this->getRecommendedModules());

    $module_status = [
      'modules' => [],
      'installed_count' => 0,
      'total_count' => $required_count + $recommended_count,
      'required_installed' => 0,
      'required_total' => $required_count,
      'recommended_installed' => 0,
      'recommended_total' => $recommended_count,
    ];

    // Required modules warn when missing, recommended ones give a notice.
    $this->checkModuleGroup($this->getRequiredModules(), TRUE, $module_status, $results, $warnings);
    $this->checkModuleGroup($this->getRecommendedModules(), FALSE, $module_status, $results, $notices);

    return $module_status;
  }

  /**
   * Checks one group of multilingual modules and records the missing ones.
   *
   * @param array<string, array<string, mixed>> $modules
   *   Modules of the group keyed by machine name, with label and description.
   * @param bool $required
   *   TRUE for the required group, FALSE for the recommended one.
   * @param array<string, mixed> $module_status
   *   Module status data (modified by reference).
   * @param array<int, array<string, mixed>> $results
   *   Results array (modified by reference).
   * @param int $missing_count
   *   Counter of the severity of this group (modified by reference).
   */
  private function checkModuleGroup(array $modules, bool $required, array &$module_status, array &$results, int &$missing_count): void {
    $group = $required ? 'required' : 'recommended';
    foreach ($modules as $module => $info) {
      $is_installed = $this->moduleHandler->moduleExists($module);

      $module_status['modules'][$module] = [
        'label' => $info['label'],
        'description' => $info['description'],
        'installed' => $is_installed,
        'required' => $required,
      ];

      if ($is_installed) {
        $module_status['installed_count']++;
        $module_status[$group . '_installed']++;
        continue;
      }

      $item = $this->createResultItem(
        $required ? 'warning' : 'notice',
        $required ? 'MISSING_REQUIRED_MODULE' : 'MISSING_RECOMMENDED_MODULE',
        $required
          ? $this->t('Required multilingual module not installed: @module', ['@module' => $info['label']])
          : $this->t('Recommended multilingual module not installed: @module', ['@module' => $info['label']]),
        [
          'module' => $module,
          'label' => $info['label'],
          'required' => $required,
        ]
      );
      if ($this->isModuleNotNeeded($module)) {
        // Declared not needed: acknowledged and left out of the totals.
        $results[] = $this->acknowledgeNotNeededModule($item);
        $module_status[$group . '_total']--;
        $module_status['total_count']--;
        $module_status['modules'][$module]['not_needed'] = TRUE;
        continue;
      }
      $results[] = $item;
      $missing_count++;
    }
  }

  /**
   * Checks the hreflang implementation status.
   *
   * Hreflang is critical for multilingual SEO. Core Content Translation
   * already emits hreflang links on the pages of translatable content
   * entities (ContentTranslationHooks::pageAttachments()); the standalone
   * hreflang module and the metatag_hreflang submodule are the alternatives.
   *
   * Logic:
   * - hreflang module enabled: OK
   * - metatag_hreflang enabled: NOTICE (valid configuration)
   * - Only core Content Translation with translatable bundles: NOTICE (valid,
   *   but no x-default and no hreflang on non-entity pages), or acknowledged
   *   INFO when audit_i18n.settings:accept_core_hreflang is on
   * - Metatag installed but metatag_hreflang not enabled: WARNING
   * - Nothing: ERROR (critical SEO issue)
   * - Two implementations adding the same tags: WARNING (duplicates)
   *
   * @param array<int, array<string, mixed>> $results
   *   Results array (passed by reference).
   * @param int $errors
   *   Error counter (passed by reference).
   * @param int $warnings
   *   Warning counter (passed by reference).
   * @param int $notices
   *   Notice counter (passed by reference).
   *
   * @return array<string, mixed>
   *   Hreflang status data.
   */
  protected function checkHreflangStatus(array &$results, int &$errors, int &$warnings, int &$notices): array {
    $has_hreflang = $this->moduleHandler->moduleExists('hreflang');
    $has_metatag = $this->moduleHandler->moduleExists('metatag');
    $has_metatag_hreflang = $this->moduleHandler->moduleExists('metatag_hreflang');
    $translatable_bundles = $this->moduleHandler->moduleExists('content_translation')
      ? $this->getCoreHreflangBundles()
      : [];
    $has_core_hreflang = !empty($translatable_bundles);

    $status = [
      'hreflang_installed' => $has_hreflang,
      'metatag_installed' => $has_metatag,
      'metatag_hreflang_installed' => $has_metatag_hreflang,
      'content_translation_hreflang' => $has_core_hreflang,
      'translatable_bundles' => $translatable_bundles,
      'has_hreflang_support' => $has_hreflang || $has_metatag_hreflang || $has_core_hreflang,
      'implementation' => 'none',
      'duplicate_implementations' => [],
    ];

    // The hreflang module adds its own tags on content entity pages unless
    // "defer_to_content_translation" is enabled, so on those pages they are
    // printed next to core's (only identical tags are merged by core).
    // metatag_hreflang removes core's tags for the languages it defines, but
    // not the hreflang module's x-default, so it overlaps with that module.
    if ($has_hreflang) {
      if ($has_core_hreflang && !$this->configFactory->get('hreflang.settings')->get('defer_to_content_translation')) {
        $status['duplicate_implementations'] = ['content_translation', 'hreflang'];
      }
      elseif ($has_metatag_hreflang) {
        $status['duplicate_implementations'] = ['hreflang', 'metatag_hreflang'];
      }
    }

    $status['implementation'] = match (TRUE) {
      $has_hreflang => 'hreflang',
      $has_metatag_hreflang => 'metatag_hreflang',
      $has_core_hreflang => 'content_translation',
      $has_metatag => 'metatag_only',
      default => 'none',
    };

    // Only the core-only case can be accepted. The implementation is checked
    // first so the setting is not read for any other implementation.
    $status['core_hreflang_accepted'] = $status['implementation'] === 'content_translation' && $this->isCoreHreflangAccepted();

    $item = $this->buildHreflangImplementationItem($status['implementation'], $translatable_bundles);
    if ($status['core_hreflang_accepted']) {
      $item = $this->acknowledgeResultItem($item, (string) $this->t('core hreflang accepted in the Internationalization audit settings'));
    }
    $items = [$item];
    if (!empty($status['duplicate_implementations'])) {
      $items[] = $this->buildHreflangDuplicateItem($status['duplicate_implementations']);
    }
    foreach ($items as $item) {
      $results[] = $item;
      match ($item['severity']) {
        'error' => $errors++,
        'warning' => $warnings++,
        'notice' => $notices++,
        default => NULL,
      };
    }

    return $status;
  }

  /**
   * Builds the result item describing the active hreflang implementation.
   *
   * @param string $implementation
   *   One of hreflang, metatag_hreflang, content_translation, metatag_only
   *   or none.
   * @param array<int, string> $translatable_bundles
   *   Bundles for which core emits hreflang links.
   *
   * @return array<string, mixed>
   *   Result item.
   */
  private function buildHreflangImplementationItem(string $implementation, array $translatable_bundles): array {
    return match ($implementation) {
      // Best case: standalone hreflang module is active.
      'hreflang' => $this->createResultItem(
        'info',
        'HREFLANG_OK',
        (string) $this->t('Hreflang module is installed. Multilingual SEO is properly configured.'),
        [
          'module' => 'hreflang',
          'implementation' => 'standalone',
        ]
      ),
      // Good: metatag_hreflang submodule is active.
      'metatag_hreflang' => $this->createResultItem(
        'notice',
        'HREFLANG_METATAG',
        (string) $this->t('Metatag: Hreflang submodule is installed. Ensure hreflang tags are configured for each content type.'),
        [
          'module' => 'metatag_hreflang',
          'implementation' => 'metatag',
        ]
      ),
      // Valid: core Content Translation emits hreflang links on the pages of
      // translatable content entities.
      'content_translation' => $this->createResultItem(
        'notice',
        'HREFLANG_CORE',
        $this->t('Core Content Translation adds hreflang tags only to content entity pages, one per translation the visitor can view (translatable bundles: @count). It adds no x-default tag, and pages that are not content entities (Views pages, user login and registration, custom routes) get no hreflang tags even when they exist in every language. Install Hreflang or Metatag: Hreflang if the site needs those, or accept core hreflang in the Internationalization audit settings.', [
          '@count' => count($translatable_bundles),
        ]),
        [
          'module' => 'content_translation',
          'implementation' => 'core',
          'translatable_bundles' => $translatable_bundles,
        ]
      ),
      // Warning: Metatag is installed but hreflang submodule is not enabled.
      'metatag_only' => $this->createResultItem(
        'warning',
        'HREFLANG_METATAG_MISSING',
        (string) $this->t('Metatag module is installed but Metatag: Hreflang submodule is not enabled. Enable it to add hreflang tags for better multilingual SEO.'),
        [
          'metatag_installed' => TRUE,
          'metatag_hreflang_installed' => FALSE,
          'recommendation' => 'Enable metatag_hreflang submodule',
        ]
      ),
      // Error: No hreflang implementation at all.
      default => $this->createResultItem(
        'error',
        'HREFLANG_MISSING',
        (string) $this->t('No hreflang implementation found. This is critical for multilingual SEO. Install either the Hreflang module or enable Metatag with Metatag: Hreflang submodule.'),
        [
          'hreflang_installed' => FALSE,
          'metatag_installed' => FALSE,
          'recommendation' => 'Install hreflang module (https://www.drupal.org/project/hreflang) or metatag with metatag_hreflang',
        ]
      ),
    };
  }

  /**
   * Builds the warning for two hreflang implementations active together.
   *
   * @param array<int, string> $modules
   *   The overlapping implementations.
   *
   * @return array<string, mixed>
   *   Result item.
   */
  private function buildHreflangDuplicateItem(array $modules): array {
    $message = in_array('content_translation', $modules, TRUE)
      ? $this->t('Core Content Translation and the Hreflang module both add hreflang tags to content entity pages, so those pages can print duplicate or conflicting hreflang tags. Enable "Defer to Content Translation hreflang tags on content entity pages" in the Hreflang settings, or uninstall the Hreflang module.')
      : $this->t('Two hreflang implementations are active at the same time (@modules), so pages can print duplicate hreflang tags. Keep only one of them.', [
        '@modules' => implode(', ', $modules),
      ]);
    return $this->createResultItem(
      'warning',
      'HREFLANG_DUPLICATE',
      $message,
      [
        'modules' => $modules,
      ]
    );
  }

  /**
   * Gets the bundles for which core Content Translation emits hreflang links.
   *
   * Core adds the links on canonical routes of content entities whose bundle
   * has content translation enabled.
   *
   * @return array<int, string>
   *   Bundle identifiers in "entity_type_id.bundle" form.
   */
  protected function getCoreHreflangBundles(): array {
    $bundles = [];
    $names = $this->configFactory->listAll('language.content_settings.');
    foreach ($this->configFactory->loadMultiple($names) as $config) {
      if (!$config->get('third_party_settings.content_translation.enabled')) {
        continue;
      }
      $entity_type_id = (string) $config->get('target_entity_type_id');
      $entity_type = $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
      if ($entity_type !== NULL && $entity_type->hasLinkTemplate('canonical')) {
        $bundles[] = $entity_type_id . '.' . $config->get('target_bundle');
      }
    }
    return $bundles;
  }

  /**
   * Checks whether a language's interface is translated through locale.
   *
   * Mirrors locale_is_translatable(): interface source strings are English,
   * so English only has something to translate when the locale setting
   * "translate_english" is enabled. Every other language, including a
   * non-English default language, depends on interface translations.
   *
   * @param string $langcode
   *   The language code.
   *
   * @return bool
   *   TRUE if the language's interface translation coverage is relevant.
   */
  protected function isInterfaceTranslatable(string $langcode): bool {
    return $langcode !== 'en'
      || (bool) $this->configFactory->get('locale.settings')->get('translate_english');
  }

  /**
   * Gets translation statistics for languages whose interface is translated.
   *
   * The default language is not skipped: on a site whose default language
   * is not English it is the language that depends most on translations.
   *
   * @param \Drupal\Core\Language\LanguageInterface[] $languages
   *   Array of language objects.
   * @param array<int, array<string, mixed>> $results
   *   Results array (passed by reference).
   * @param int $errors
   *   Error counter (passed by reference).
   * @param int $warnings
   *   Warning counter (passed by reference).
   * @param int $notices
   *   Notice counter (passed by reference).
   *
   * @return array<string, array{total: int, translated: int, pending: int, percentage: float}>
   *   Translation statistics per language.
   */
  protected function getTranslationStats(array $languages, array &$results, int &$errors, int &$warnings, int &$notices): array {
    $stats = [];

    // Get total translatable strings count once.
    $total_strings = $this->getTotalTranslatableStrings();

    if ($total_strings === 0) {
      return $stats;
    }

    foreach ($languages as $langcode => $language) {
      if (!$this->isInterfaceTranslatable((string) $langcode)) {
        continue;
      }

      $translated = $this->getTranslatedStringsCount($langcode);
      $pending = $total_strings - $translated;
      $percentage = round(($translated / $total_strings) * 100, 1);

      $stats[$langcode] = [
        'total' => $total_strings,
        'translated' => $translated,
        'pending' => $pending,
        'percentage' => $percentage,
      ];

      $this->addTranslationResult($language, $percentage, $translated, $pending, $total_strings, $results, $warnings, $notices, $errors);
    }

    return $stats;
  }

  /**
   * Gets total count of translatable strings.
   */
  protected function getTotalTranslatableStrings(): int {
    try {
      $result = $this->database->select('locales_source', 'ls')
        ->countQuery()
        ->execute();
      return $result !== NULL ? (int) $result->fetchField() : 0;
    }
    catch (\Exception $e) {
      return 0;
    }
  }

  /**
   * Gets count of translated strings for a language.
   */
  protected function getTranslatedStringsCount(string $langcode): int {
    try {
      $result = $this->database->select('locales_target', 'lt')
        ->condition('lt.language', $langcode)
        ->countQuery()
        ->execute();
      return $result !== NULL ? (int) $result->fetchField() : 0;
    }
    catch (\Exception $e) {
      return 0;
    }
  }

  /**
   * Adds a translation result item.
   *
   * @param \Drupal\Core\Language\LanguageInterface $language
   *   The language object.
   * @param float $percentage
   *   The translation percentage.
   * @param int $translated
   *   Number of translated strings.
   * @param int $pending
   *   Number of pending strings.
   * @param int $total
   *   Total number of strings.
   * @param array<int, array<string, mixed>> $results
   *   Results array (passed by reference).
   * @param int $warnings
   *   Warning counter (passed by reference).
   * @param int $notices
   *   Notice counter (passed by reference).
   * @param int $errors
   *   Error counter (passed by reference).
   */
  protected function addTranslationResult(
    LanguageInterface $language,
    float $percentage,
    int $translated,
    int $pending,
    int $total,
    array &$results,
    int &$warnings,
    int &$notices,
    int &$errors,
  ): void {
    $min_percentage = $this->getMinTranslationPercentage();
    $warning_threshold = $min_percentage - 10;

    if ($percentage >= $min_percentage) {
      // At or above minimum: OK (notice).
      $severity = 'notice';
      $notices++;
    }
    elseif ($percentage >= $warning_threshold) {
      // Below minimum but within 10%: warning.
      $severity = 'warning';
      $warnings++;
    }
    else {
      // More than 10% below minimum: error.
      $severity = 'error';
      $errors++;
    }

    $results[] = $this->createResultItem(
      $severity,
      'TRANSLATION_COVERAGE',
      $this->t('@language: @percentage% translated (@translated/@total strings, @pending pending)', [
        '@language' => $language->getName(),
        '@percentage' => $percentage,
        '@translated' => number_format($translated),
        '@total' => number_format($total),
        '@pending' => number_format($pending),
      ]),
      [
        'langcode' => $language->getId(),
        'language' => $language->getName(),
        'total_strings' => $total,
        'translated_strings' => $translated,
        'pending_strings' => $pending,
        'percentage' => $percentage,
      ]
    );
  }

  /**
   * Calculates scores for monolingual sites.
   *
   * @return array{factors: array<string, array{score: int, weight: int, label: string, description: string}>}
   *   Score data with factor breakdown.
   */
  protected function calculateMonolingualScores(): array {
    $factors = [
      'modules_installed' => [
        'score' => 100,
        'weight' => self::SCORE_WEIGHTS['modules_installed'],
        'label' => (string) $this->t('Multilingual Modules'),
        'description' => (string) $this->t('Not applicable for monolingual sites'),
      ],
      'translation_coverage' => [
        'score' => 100,
        'weight' => self::SCORE_WEIGHTS['translation_coverage'],
        'label' => (string) $this->t('Translation Coverage'),
        'description' => (string) $this->t('Not applicable for monolingual sites'),
      ],
    ];

    // Include SEO factor only if check is enabled.
    if ($this->isMultilingualSeoCheckEnabled()) {
      $factors['hreflang_seo'] = [
        'score' => 100,
        'weight' => self::SCORE_WEIGHTS['hreflang_seo'],
        'label' => (string) $this->t('Hreflang SEO'),
        'description' => (string) $this->t('Not applicable for monolingual sites'),
      ];
    }

    return [
      'factors' => $factors,
    ];
  }

  /**
   * Calculates scores for all factors.
   *
   * @param array<string, mixed> $stats
   *   General statistics.
   * @param array<string, array{total: int, translated: int, pending: int, percentage: float}> $translation_stats
   *   Translation statistics per language.
   * @param array<string, mixed> $hreflang_status
   *   Hreflang implementation status.
   *
   * @return array{factors: array<string, array{score: int, weight: int, label: string, description: string}>}
   *   Score data with overall score and individual factors.
   */
  protected function calculateScores(array $stats, array $translation_stats, array $hreflang_status = []): array {
    $factors = [];
    $seo_check_enabled = $this->isMultilingualSeoCheckEnabled();

    // Modules installed score.
    // Only required modules affect the score (25 points penalty each).
    // Recommended modules do not penalize the score.
    $missing_required = $stats['required_total'] - $stats['required_installed'];
    $modules_penalty = $missing_required * 25;
    $modules_score = (int) max(0, 100 - $modules_penalty);

    $factors['modules_installed'] = [
      'score' => $modules_score,
      'weight' => self::SCORE_WEIGHTS['modules_installed'],
      'label' => (string) $this->t('Multilingual Modules'),
      'description' => $this->getModulesDescription($stats),
    ];

    // Translation coverage score.
    $factors['translation_coverage'] = $this->calculateTranslationCoverageFactor($translation_stats);

    // Multilingual SEO score (hreflang implementation).
    if ($seo_check_enabled) {
      $factors['hreflang_seo'] = $this->calculateHreflangFactor($hreflang_status);
    }

    return [
      'factors' => $factors,
    ];
  }

  /**
   * Gets the modules description for the score factor.
   *
   * @param array<string, mixed> $stats
   *   General statistics array.
   *
   * @return string
   *   Human-readable description of the modules status.
   */
  protected function getModulesDescription(array $stats): string {
    $missing_required = $stats['required_total'] - $stats['required_installed'];

    if ($missing_required > 0) {
      return $this->plainText($this->t('@count of @total required modules missing', [
        '@count' => $missing_required,
        '@total' => $stats['required_total'],
      ]));
    }

    return $this->plainText($this->t('All @count required modules installed', [
      '@count' => $stats['required_total'],
    ]));
  }

  /**
   * Calculates the translation coverage score factor.
   *
   * Languages at or above the minimum configured percentage count as 100%.
   * Languages below count with their actual percentage.
   *
   * @param array<string, array{total: int, translated: int, pending: int, percentage: float}> $translation_stats
   *   Translation statistics per language.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   Score factor array with score, weight, label, and description.
   */
  private function calculateTranslationCoverageFactor(array $translation_stats): array {
    $min_percentage = $this->getMinTranslationPercentage();
    $avg_translation = 0;
    $effective_scores = [];

    if (!empty($translation_stats)) {
      foreach ($translation_stats as $lang_stats) {
        $percentage = $lang_stats['percentage'];
        $effective_scores[] = $percentage >= $min_percentage ? 100 : $percentage;
      }
      $avg_translation = array_sum($effective_scores) / count($effective_scores);
    }

    $translation_score = (int) round($avg_translation);
    $actual_avg = !empty($translation_stats)
      ? array_sum(array_column($translation_stats, 'percentage')) / count($translation_stats)
      : 0;

    return [
      'score' => $translation_score,
      'weight' => self::SCORE_WEIGHTS['translation_coverage'],
      'label' => (string) $this->t('Translation Coverage'),
      'description' => $this->plainText($this->t('Average @percent% translation coverage (minimum required: @min%)', [
        '@percent' => round($actual_avg, 1),
        '@min' => $min_percentage,
      ])),
    ];
  }

  /**
   * Calculates the hreflang SEO score factor.
   *
   * Score based on implementation status:
   * - hreflang or metatag_hreflang installed: 100 points
   * - only core Content Translation with translatable bundles: 90 points
   *   (core does not emit x-default)
   * - the same, accepted in the audit settings: 100 points
   * - metatag installed but no hreflang submodule: 50 points (warning)
   * - nothing installed: 0 points (error)
   *
   * @param array<string, mixed> $hreflang_status
   *   Hreflang implementation status data.
   *
   * @return array{score: int, weight: int, label: string, description: string}
   *   Score factor array with score, weight, label, and description.
   */
  private function calculateHreflangFactor(array $hreflang_status): array {
    $implementation = $hreflang_status['implementation'] ?? 'none';
    [$score, $description] = !empty($hreflang_status['core_hreflang_accepted'])
      ? [100, (string) $this->t('Core Content Translation hreflang tags accepted in the audit settings')]
      : $this->getHreflangScoreAndDescription($implementation);

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['hreflang_seo'],
      'label' => (string) $this->t('Hreflang SEO'),
      'description' => $description,
    ];
  }

  /**
   * Gets the score and description for a given hreflang implementation.
   *
   * @param string $implementation
   *   The hreflang implementation type.
   *
   * @return array{int, string}
   *   A two-element array: [score, description].
   */
  private function getHreflangScoreAndDescription(string $implementation): array {
    return match ($implementation) {
      'hreflang' => [100, (string) $this->t('Hreflang module installed - SEO properly configured')],
      'metatag_hreflang' => [100, (string) $this->t('Metatag: Hreflang installed - SEO properly configured')],
      'content_translation' => [
        90,
        (string) $this->t('Core Content Translation adds hreflang tags to translatable content (no x-default)'),
      ],
      'metatag_only' => [50, (string) $this->t('Metatag installed but hreflang submodule missing')],
      default => [0, (string) $this->t('No hreflang implementation - critical SEO issue')],
    };
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    $checks = [
      'languages' => [
        'label' => $this->t('Configured Languages'),
        'description' => $this->t('Lists all configured languages on the site.'),
        'file_key' => 'translations',
        'affects_score' => FALSE,
        'score_factor_key' => NULL,
      ],
      'modules' => [
        'label' => $this->t('Multilingual Modules'),
        'description' => $this->t('Checks for required and recommended multilingual modules. Required modules (Language, Interface Translation, Content Translation, Configuration Translation) are essential for proper multilingual support.'),
        'file_key' => 'translations',
        'affects_score' => TRUE,
        'score_factor_key' => 'modules_installed',
      ],
      'translations' => [
        'label' => $this->t('Translation Coverage'),
        'description' => $this->t('Analyzes translation coverage for each language, based on interface translation status.'),
        'file_key' => 'translations',
        'affects_score' => TRUE,
        'score_factor_key' => 'translation_coverage',
      ],
    ];

    // Add hreflang check only if SEO check is enabled.
    if ($this->isMultilingualSeoCheckEnabled()) {
      $checks['hreflang'] = [
        'label' => $this->t('Hreflang SEO'),
        'description' => $this->t('Checks for hreflang implementation which is critical for multilingual SEO. Ensures search engines show the correct language version to users.'),
        'file_key' => 'translations',
        'affects_score' => TRUE,
        'score_factor_key' => 'hreflang_seo',
      ];
    }

    return $checks;
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $stats = $data['stats'] ?? [];

    // Handle monolingual sites.
    if (!($stats['is_multilingual'] ?? FALSE)) {
      return [
        'monolingual' => $this->ui->message(
          (string) $this->t('This is a monolingual site. No multilingual analysis available.'),
          'info'
        ),
      ];
    }

    return match ($check_id) {
      'languages' => $this->buildLanguagesContent($data),
      'modules' => $this->buildModulesContent($stats),
      'hreflang' => $this->buildHreflangContent($stats['hreflang'] ?? []),
      'translations' => $this->buildTranslationsContent($data, $stats),
      default => [],
    };
  }

  /**
   * Builds the languages content (without section wrapper).
   *
   * @param array<string, mixed> $data
   *   Full audit data array.
   *
   * @return array<string, mixed>
   *   Render array for the languages content.
   */
  protected function buildLanguagesContent(array $data): array {
    if (empty($data['languages'])) {
      return ['empty' => $this->ui->message((string) $this->t('No languages configured.'), 'info')];
    }

    $headers = [
      (string) $this->t('Language'),
      (string) $this->t('Code'),
      (string) $this->t('Status'),
    ];

    $rows = [];
    foreach ($data['languages'] as $langcode => $lang_data) {
      $status = $lang_data['default']
        ? $this->ui->icon('check') . ' ' . (string) $this->t('Default')
        : '';

      $rows[] = [
        $lang_data['name'],
        $langcode,
        $status,
      ];
    }

    $table = $this->ui->table($headers, $rows, [
      'empty' => (string) $this->t('No languages configured.'),
    ]);

    return ['table' => $table];
  }

  /**
   * Builds the modules content (without section wrapper).
   *
   * @param array<string, mixed> $stats
   *   Statistics array containing module status data.
   *
   * @return array<string, mixed>
   *   Render array for the modules content.
   */
  protected function buildModulesContent(array $stats): array {
    $modules = $stats['modules']['modules'] ?? [];

    if (empty($modules)) {
      return ['empty' => $this->ui->message((string) $this->t('No module information available.'), 'info')];
    }

    $headers = [
      $this->ui->header('', 'center', '40px'),
      $this->ui->header('', 'center'),
      (string) $this->t('Module'),
      (string) $this->t('Description'),
    ];

    $rows = [];
    foreach ($modules as $module => $info) {
      $rows[] = $this->buildModuleRow($module, $info);
    }

    $table = $this->ui->table($headers, $rows, [
      'empty' => (string) $this->t('No module information available.'),
    ]);

    return ['table' => $table];
  }

  /**
   * Builds a single table row for a multilingual module.
   *
   * @param string $module
   *   The module machine name.
   * @param array{label: string, description: string, installed: bool, required: bool} $info
   *   Module information with 'installed', 'required', 'label', 'description'.
   *
   * @return array<string, mixed>
   *   A render array for the table row.
   */
  private function buildModuleRow(string $module, array $info): array {
    $icon = $info['installed'] ? $this->ui->icon('check') : $this->ui->icon('cross');
    $badge = $this->buildModuleBadge($info);
    $severity = $this->getModuleRowSeverity($info);

    return $this->ui->row([
      $this->ui->cell($icon, ['align' => 'center']),
      $this->ui->cell($badge, ['align' => 'center']),
      $this->ui->itemName($info['label'], $module),
      $info['description'],
    ], $severity);
  }

  /**
   * Builds the badge for a multilingual module based on its status.
   *
   * @param array{label: string, description: string, installed: bool, required: bool} $info
   *   Module information with 'installed' and 'required' keys.
   *
   * @return string
   *   The badge markup string.
   */
  private function buildModuleBadge(array $info): string {
    if ($info['required']) {
      $variant = $info['installed'] ? 'success' : 'warning';
      $label = (string) $this->t('Required');
    }
    else {
      $variant = $info['installed'] ? 'success' : 'info';
      $label = (string) $this->t('Recommended');
    }

    return $this->ui->badge($label, $variant);
  }

  /**
   * Determines the row severity for a multilingual module.
   *
   * @param array{label: string, description: string, installed: bool, required: bool} $info
   *   Module information with 'installed' and 'required' keys.
   *
   * @return string|null
   *   The severity string or NULL if no severity.
   */
  private function getModuleRowSeverity(array $info): ?string {
    if ($info['installed']) {
      return NULL;
    }

    return $info['required'] ? 'warning' : 'notice';
  }

  /**
   * Builds the hreflang content (without section wrapper).
   *
   * @param array<string, mixed> $hreflang_status
   *   The hreflang status data.
   *
   * @return array<string, mixed>
   *   A render array for the hreflang content.
   */
  protected function buildHreflangContent(array $hreflang_status): array {
    $implementation = $hreflang_status['implementation'] ?? 'none';
    $content = [];

    // Determine status message and type based on implementation.
    [$message_type, $status_text] = $this->getHreflangStatusMessage($implementation);
    $content['status'] = $this->ui->message($status_text, $message_type);

    if (!empty($hreflang_status['duplicate_implementations'])) {
      $content['duplicate'] = $this->ui->message(
        (string) $this->t('Two hreflang implementations are active at the same time (@modules), so pages can print duplicate or conflicting hreflang tags. Keep only one of them.', [
          '@modules' => implode(', ', $hreflang_status['duplicate_implementations']),
        ]),
        'warning'
      );
    }

    // Build module status table.
    $content['table'] = $this->buildHreflangModuleTable($hreflang_status);

    // Add note about why hreflang is important.
    $content['note'] = $this->ui->message(
      (string) $this->t('The hreflang attribute tells search engines which language version of a page to show users based on their location and language preferences. Without it, search engines may index and display the wrong language version.'),
      'info'
    );

    return $content;
  }

  /**
   * Gets the status message and type for a given hreflang implementation.
   *
   * @param string $implementation
   *   The hreflang implementation type.
   *
   * @return array{string, string}
   *   A two-element array: [message_type, status_text].
   */
  private function getHreflangStatusMessage(string $implementation): array {
    return match ($implementation) {
      'hreflang' => [
        'success',
        (string) $this->t('Hreflang module is installed and active. Your site is using the standalone Hreflang module which automatically adds hreflang link elements to all pages. This is the recommended setup for multilingual SEO.'),
      ],
      'metatag_hreflang' => [
        'success',
        (string) $this->t('Metatag: Hreflang submodule is installed and active. Make sure hreflang tags are properly configured in your Metatag settings for each content type.'),
      ],
      'content_translation' => [
        'success',
        (string) $this->t('Core Content Translation adds hreflang link elements to content entity pages, one per translation the visitor can view. It adds no x-default tag, and pages that are not content entities (Views pages, user login and registration, custom routes) get no hreflang tags even when they exist in every language. Install Hreflang or Metatag: Hreflang if the site needs those. If these gaps do not matter for this site, enable "Core hreflang is enough for this site" in the Internationalization audit settings.'),
      ],
      'metatag_only' => [
        'warning',
        (string) $this->t('Metatag is installed but Hreflang submodule is missing. Enable it with: drush en metatag_hreflang'),
      ],
      default => [
        'error',
        (string) $this->t('No hreflang implementation found. Your multilingual site is missing hreflang tags, which is critical for SEO. Search engines may show the wrong language version to users. Install the Hreflang module (https://www.drupal.org/project/hreflang) or enable Metatag with the Metatag: Hreflang submodule.'),
      ],
    };
  }

  /**
   * Builds the hreflang module status table.
   *
   * @param array<string, mixed> $hreflang_status
   *   The hreflang status data.
   *
   * @return array<string, mixed>
   *   A render array for the module status table.
   */
  private function buildHreflangModuleTable(array $hreflang_status): array {
    $headers = [
      $this->ui->header('', 'center', '40px'),
      (string) $this->t('Module'),
      (string) $this->t('Description'),
    ];

    $rows = [];
    $rows[] = $this->buildHreflangModuleRow(
      'Content Translation (core)',
      'content_translation',
      $hreflang_status['content_translation_hreflang'] ?? FALSE,
      'notice'
    );
    $rows[] = $this->buildHreflangModuleRow(
      'Hreflang',
      'hreflang',
      $hreflang_status['hreflang_installed'] ?? FALSE,
      'warning'
    );
    $rows[] = $this->buildHreflangModuleRow(
      'Metatag: Hreflang',
      'metatag_hreflang',
      $hreflang_status['metatag_hreflang_installed'] ?? FALSE,
      'notice'
    );

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds a single hreflang module status row.
   *
   * @param string $label
   *   The display label for the module.
   * @param string $module_key
   *   The key in getHreflangModules().
   * @param bool $installed
   *   Whether the module is installed.
   * @param string $missing_severity
   *   The severity to apply when the module is not installed.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildHreflangModuleRow(string $label, string $module_key, bool $installed, string $missing_severity): array {
    $icon = $installed ? $this->ui->icon('check') : $this->ui->icon('cross');
    return $this->ui->row([
      $this->ui->cell($icon, ['align' => 'center']),
      $this->ui->itemName($label, $module_key),
      $this->getHreflangModules()[$module_key]['description'],
    ], $installed ? NULL : $missing_severity);
  }

  /**
   * Builds the translations content (without section wrapper).
   *
   * @param array<string, mixed> $data
   *   Full audit data array including language names.
   * @param array<string, mixed> $stats
   *   Statistics array containing translation_stats.
   *
   * @return array<string, mixed>
   *   Render array for the translations content.
   */
  protected function buildTranslationsContent(array $data, array $stats): array {
    if (empty($stats['translation_stats'])) {
      return [];
    }

    $min_percentage = $this->getMinTranslationPercentage();
    $warning_threshold = $min_percentage - 10;
    $content = [];

    $headers = [
      (string) $this->t('Language'),
      $this->ui->header((string) $this->t('Coverage'), 'center'),
      $this->ui->header((string) $this->t('Translated'), 'right'),
      $this->ui->header((string) $this->t('Pending'), 'right'),
      $this->ui->header((string) $this->t('Total'), 'right'),
    ];

    $rows = [];
    foreach ($stats['translation_stats'] as $langcode => $trans_stats) {
      $percentage = $trans_stats['percentage'];

      // Determine status and row severity based on thresholds.
      if ($percentage >= $min_percentage) {
        // At or above minimum: OK (green).
        $percentage_status = 'ok';
        $row_severity = NULL;
      }
      elseif ($percentage >= $warning_threshold) {
        // Below minimum but within 10%: warning (orange).
        $percentage_status = 'warning';
        $row_severity = 'warning';
      }
      else {
        // More than 10% below minimum: error (red).
        $percentage_status = 'error';
        $row_severity = 'error';
      }

      $language_name = $data['languages'][$langcode]['name'] ?? $langcode;

      // Determine pending status.
      $pending_status = $trans_stats['pending'] > 0 ? 'warning' : NULL;

      $rows[] = $this->ui->row([
        $language_name,
        $this->ui->cell($percentage . '%', ['align' => 'center', 'status' => $percentage_status]),
        $this->ui->cell(number_format($trans_stats['translated']), ['align' => 'right']),
        $this->ui->cell(number_format($trans_stats['pending']), ['align' => 'right', 'status' => $pending_status]),
        $this->ui->cell(number_format($trans_stats['total']), ['align' => 'right']),
      ], $row_severity);
    }

    $content['table'] = $this->ui->table($headers, $rows, [
      'empty' => (string) $this->t('No translation statistics available.'),
    ]);

    // Add note about minimum recommended percentage.
    $content['note'] = $this->ui->message(
      (string) $this->t('Configured minimum translation coverage: @percent%. Languages below @warning% are marked as errors.', [
        '@percent' => $min_percentage,
        '@warning' => $warning_threshold,
      ]),
      'info'
    );

    return $content;
  }

}
