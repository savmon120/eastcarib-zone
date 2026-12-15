<?php

declare(strict_types=1);

namespace Drupal\audit_images\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\field\FieldConfigInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes image display configuration.
 */
#[AuditAnalyzer(
  id: 'images',
  label: new TranslatableMarkup('Images Audit'),
  description: new TranslatableMarkup('Analyzes image display configuration including image styles, responsive styles, breakpoints, and field formatters.'),
  menu_title: new TranslatableMarkup('Images'),
  output_directory: 'images',
  weight: 3,
)]
class ImagesAnalyzer extends AuditAnalyzerBase {

  /**
   * Weights of the score factors.
   *
   * The four factors weigh the same, as they did when the factors carried no
   * explicit weight (the score calculation then defaults each one to 1).
   */
  protected const SCORE_WEIGHTS = [
    'modules' => 25,
    'image_fields' => 25,
    'unused_styles' => 25,
    'lazy_loading' => 25,
  ];

  /**
   * Score weights for image formatters.
   *
   * If responsive_image module is not installed, score is 0.
   * Otherwise, score is 100% based on image field configuration.
   */
  protected const FORMATTER_SCORES = [
    'responsive' => 100,
    'styled' => 60,
    'no_style' => 0,
  ];

  /**
   * Largest width, in pixels, of a style that gains nothing from srcset.
   *
   * Avatars and thumbnails bounded to this width are small enough on every
   * screen, so they do not need responsive images.
   */
  protected const SMALL_STYLE_MAX_WIDTH = 220;

  /**
   * Image style effects that bound the width of the derivative.
   */
  protected const WIDTH_BOUNDING_EFFECTS = ['image_scale', 'image_scale_and_crop', 'image_resize', 'image_crop'];

  /**
   * Whether each image style is small, keyed by style ID.
   *
   * @var array<string, bool>
   */
  protected array $smallStyles = [];

  /**
   * Table and value column of each text field storage, built on demand.
   *
   * @var array<string, array{0: string, 1: string}>|null
   */
  protected ?array $textFieldColumns = NULL;

  /**
   * The entity field manager.
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * The entity type bundle info service.
   */
  protected EntityTypeBundleInfoInterface $entityTypeBundleInfo;

  /**
   * The entity display repository.
   */
  protected EntityDisplayRepositoryInterface $entityDisplayRepository;

  /**
   * The config manager, to find the config that depends on a style.
   */
  protected ?ConfigManagerInterface $configManager = NULL;

  /**
   * The theme handler, to find the styles shipped by installed themes.
   */
  protected ?ThemeHandlerInterface $themeHandler = NULL;

  /**
   * The Drupal root, to find the config files shipped by extensions.
   */
  protected string $appRoot = '';

  /**
   * Field types whose values hold text that can embed image style URLs.
   */
  protected const TEXT_FIELD_TYPES = ['text', 'text_long', 'text_with_summary'];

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
    $instance->entityFieldManager = $container->get('entity_field.manager');
    $instance->entityTypeBundleInfo = $container->get('entity_type.bundle.info');
    $instance->entityDisplayRepository = $container->get('entity_display.repository');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->configFactory = $container->get('config.factory');
    $instance->configManager = $container->get('config.manager');
    $instance->themeHandler = $container->get('theme_handler');
    $instance->database = $container->get('database');
    $app_root = $container->getParameter('app.root');
    $instance->appRoot = is_string($app_root) ? $app_root : '';
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'require_responsive_image' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Require responsive images'),
        '#description' => $this->t('Uncheck for projects that deliberately use plain image styles: the missing Responsive Image module and image fields without responsive images are then not reported. Image fields without any style are still reported.'),
        '#default_value' => $config['require_responsive_image'] ?? TRUE,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    return $key === 'require_responsive_image' ? (bool) $value : $value;
  }

  /**
   * Whether the project requires responsive images.
   *
   * @return bool
   *   The audit_images.settings:require_responsive_image value (default TRUE).
   */
  protected function requiresResponsiveImages(): bool {
    $value = isset($this->configFactory) ? $this->configFactory->get('audit_images.settings')->get('require_responsive_image') : NULL;
    return $value === NULL || (bool) $value;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $image_styles = $this->analyzeImageStyles();
    $modules_analysis = $this->analyzeModules($image_styles);
    $responsive_styles = $this->analyzeResponsiveStyles();
    $image_fields = $this->analyzeImageFields();
    $ckeditor_styles = $this->analyzeCkeditorStyles($image_styles);
    $config_usage = $this->collectConfigDependentStyles($image_styles);

    // Analyze unused styles (requires image_fields + ckeditor data).
    $unused_styles = $this->analyzeUnusedStyles(
      $image_styles,
      $responsive_styles,
      $image_fields,
      $ckeditor_styles,
      $config_usage,
    );

    // Build the image styles summary (used/unused per context).
    $image_styles_summary = $this->buildImageStylesSummary(
      $image_styles,
      $image_fields,
      $responsive_styles,
      $ckeditor_styles,
      $config_usage,
      $unused_styles['likely_used_image_styles'],
    );

    // Analyze lazy loading configuration.
    $lazy_loading = $this->analyzeLazyLoading($image_fields);

    $scores = $this->calculateScores($modules_analysis, $image_fields, $unused_styles, $lazy_loading);

    // Build separate files for each section with their own results.
    $files = [
      'modules' => $this->buildModulesFile($modules_analysis),
      'image_styles' => $this->buildImageStylesFile($image_styles),
      'responsive_styles' => $this->buildResponsiveStylesFile($responsive_styles),
      'ckeditor_styles' => $this->buildCkeditorStylesFile($ckeditor_styles),
      'unused_styles' => $this->buildUnusedStylesFile($unused_styles),
      'lazy_loading' => $this->buildLazyLoadingFile($lazy_loading),
      'image_fields' => $this->buildImageFieldsFile($image_fields),
      'image_fields_issues' => $this->buildImageFieldsIssuesFile($image_fields),
    ];

    return [
      '_files' => $files,
      'score' => $scores,
      'stats' => [
        'modules' => $modules_analysis['stats'],
        'image_styles' => $image_styles['stats'],
        'responsive_styles' => $responsive_styles['stats'],
        'ckeditor_styles' => $ckeditor_styles['stats'],
        'image_fields' => $image_fields['stats'],
        'unused_styles' => $unused_styles['stats'],
        'lazy_loading' => $lazy_loading['stats'],
      ],
      'data' => [
        'modules' => $modules_analysis,
        'image_styles' => $image_styles,
        'responsive_styles' => $responsive_styles,
        'ckeditor_styles' => $ckeditor_styles,
        'image_fields' => $image_fields,
        'unused_styles' => $unused_styles,
        'lazy_loading' => $lazy_loading,
        'image_styles_summary' => $image_styles_summary,
      ],
    ];
  }

  /**
   * Builds the modules file with results.
   *
   * @param array<string, mixed> $modules_analysis
   *   The modules analysis data.
   *
   * @return array<string, mixed>
   *   Result array for this file section.
   */
  protected function buildModulesFile(array $modules_analysis): array {
    return $this->createResult(
      $modules_analysis['results'],
      $this->countBySeverity($modules_analysis['results'], 'error'),
      $this->countBySeverity($modules_analysis['results'], 'warning'),
      $this->countBySeverity($modules_analysis['results'], 'notice')
    );
  }

  /**
   * Builds the image styles file (informational, no results).
   *
   * @param array<string, mixed> $image_styles
   *   The image styles analysis data.
   *
   * @return array<string, mixed>
   *   Result array for this file section.
   */
  protected function buildImageStylesFile(array $image_styles): array {
    return $this->createResult([], 0, 0, 0);
  }

  /**
   * Builds the responsive styles file (informational, no results).
   *
   * @param array<string, mixed> $responsive_styles
   *   The responsive styles analysis data.
   *
   * @return array<string, mixed>
   *   Result array for this file section.
   */
  protected function buildResponsiveStylesFile(array $responsive_styles): array {
    return $this->createResult([], 0, 0, 0);
  }

  /**
   * Builds the CKEditor styles file (informational, no results).
   *
   * @param array<string, mixed> $ckeditor_styles
   *   The CKEditor styles analysis data.
   *
   * @return array<string, mixed>
   *   Result array for this file section.
   */
  protected function buildCkeditorStylesFile(array $ckeditor_styles): array {
    return $this->createResult([], 0, 0, 0);
  }

  /**
   * Builds the unused styles file with results.
   *
   * @param array<string, mixed> $unused_styles
   *   The unused styles analysis data.
   *
   * @return array<string, mixed>
   *   Result array for this file section.
   */
  protected function buildUnusedStylesFile(array $unused_styles): array {
    return $this->createResult(
      $unused_styles['results'],
      $this->countBySeverity($unused_styles['results'], 'error'),
      $this->countBySeverity($unused_styles['results'], 'warning'),
      $this->countBySeverity($unused_styles['results'], 'notice')
    );
  }

  /**
   * Builds the lazy loading file (informational, no results).
   *
   * @param array<string, mixed> $lazy_loading
   *   The lazy loading analysis data.
   *
   * @return array<string, mixed>
   *   Result array for this file section.
   */
  protected function buildLazyLoadingFile(array $lazy_loading): array {
    return $this->createResult([], 0, 0, 0);
  }

  /**
   * Builds the image fields file with results.
   *
   * @param array<string, mixed> $image_fields
   *   The image fields analysis data.
   *
   * @return array<string, mixed>
   *   Result array for this file section.
   */
  protected function buildImageFieldsFile(array $image_fields): array {
    return $this->createResult(
      $image_fields['results'],
      $this->countBySeverity($image_fields['results'], 'error'),
      $this->countBySeverity($image_fields['results'], 'warning'),
      $this->countBySeverity($image_fields['results'], 'notice')
    );
  }

  /**
   * Builds the image fields issues file (same results for faceted view).
   *
   * @param array<string, mixed> $image_fields
   *   The image fields analysis data.
   *
   * @return array<string, mixed>
   *   Result array for this file section.
   */
  protected function buildImageFieldsIssuesFile(array $image_fields): array {
    // Filter only the issue-type results (errors and warnings).
    $issues = array_filter($image_fields['results'], function ($result) {
      $code = $result['code'] ?? '';
      return in_array($code, ['IMAGE_WITHOUT_STYLE', 'IMAGE_NOT_RESPONSIVE'], TRUE);
    });

    return $this->createResult(
      array_values($issues),
      $this->countBySeverity($issues, 'error'),
      $this->countBySeverity($issues, 'warning'),
      $this->countBySeverity($issues, 'notice')
    );
  }

  /**
   * Counts results by severity.
   *
   * @param array<int, array<string, mixed>> $results
   *   The results array to count.
   * @param string $severity
   *   The severity level to count.
   *
   * @return int
   *   Number of results with the given severity.
   */
  protected function countBySeverity(array $results, string $severity): int {
    return count(array_filter($results, fn($r) => ($r['severity'] ?? '') === $severity));
  }

  /**
   * Gets the essential modules for responsive images.
   *
   * Only responsive_image is checked since image and breakpoint
   * are required dependencies that will be installed automatically.
   *
   * @return array<string, array{label: string, description: string}>
   *   Module info keyed by module machine name.
   */
  protected function getEssentialModules(): array {
    return [
      'responsive_image' => [
        'label' => (string) $this->t('Responsive Image'),
        'description' => (string) $this->t('Provides responsive image display formatters for optimal performance across devices'),
      ],
    ];
  }

  /**
   * Gets the recommended modules for image optimization.
   *
   * @return array<string, array{label: string, description: string}>
   *   Module info keyed by module machine name.
   */
  protected function getRecommendedModules(): array {
    return [
      'imageapi_optimize' => [
        'label' => (string) $this->t('ImageAPI Optimize'),
        'description' => (string) $this->t('Optimizes images to reduce file size without quality loss using various optimization tools'),
      ],
      'webp' => [
        'label' => (string) $this->t('WebP'),
        'description' => (string) $this->t('Provides WebP image format support for significantly smaller file sizes with equal quality'),
      ],
    ];
  }

  /**
   * Analyzes essential and recommended modules.
   *
   * @param array<string, mixed> $image_styles
   *   The image styles analysis, used to skip the WebP recommendation when
   *   styles already convert to a modern format.
   *
   * @return array<string, mixed>
   *   Analysis results with modules status.
   */
  protected function analyzeModules(array $image_styles = []): array {
    $results = [];
    $require_responsive = $this->requiresResponsiveImages();
    $essential_installed = [];
    $essential_missing = [];
    $recommended_installed = [];
    $recommended_missing = [];
    $essential_modules = $this->getEssentialModules();
    $recommended_modules = $this->getRecommendedModules();

    // Check essential modules (errors if missing).
    foreach ($essential_modules as $module => $info) {
      if ($this->moduleHandler->moduleExists($module)) {
        $essential_installed[$module] = $info;
      }
      else {
        $item = $this->createResultItem(
          'error',
          'MISSING_ESSENTIAL_MODULE',
          $this->t('Essential module "@module" is not installed. @description.', [
            '@module' => $info['label'],
            '@description' => $info['description'],
          ]),
          [
            'module' => $module,
            'label' => $info['label'],
            'required' => TRUE,
          ]
        );
        // The site declared it does not use the module: acknowledged and not
        // counted as missing.
        if ($this->isModuleNotNeeded($module)) {
          $results[] = $this->acknowledgeNotNeededModule($item);
          continue;
        }
        // Responsive Image is the only essential module, and the setting can
        // make it optional.
        if (!$require_responsive) {
          $results[] = $this->acknowledgeResultItem($item, (string) $this->t('responsive images are not required in the Images audit settings'));
          continue;
        }
        $essential_missing[$module] = $info;
        $results[] = $item;
      }
    }

    // Check recommended modules (notices if missing).
    foreach ($recommended_modules as $module => $info) {
      // Core's image_convert effect already produces modern formats.
      if ($module === 'webp' && $this->stylesConvertToModernFormat($image_styles)) {
        continue;
      }
      if ($this->moduleHandler->moduleExists($module)) {
        $recommended_installed[$module] = $info;
      }
      else {
        $item = $this->createResultItem(
          'notice',
          'MISSING_RECOMMENDED_MODULE',
          $this->t('Recommended module "@module" is not installed. @description.', [
            '@module' => $info['label'],
            '@description' => $info['description'],
          ]),
          [
            'module' => $module,
            'label' => $info['label'],
            'required' => FALSE,
          ]
        );
        if ($this->isModuleNotNeeded($module)) {
          $results[] = $this->acknowledgeNotNeededModule($item);
          continue;
        }
        $recommended_missing[$module] = $info;
        $results[] = $item;
      }
    }

    return [
      'results' => $results,
      'essential_installed' => $essential_installed,
      'essential_missing' => $essential_missing,
      'recommended_installed' => $recommended_installed,
      'recommended_missing' => $recommended_missing,
      'stats' => [
        'essential_installed' => count($essential_installed),
        'essential_missing' => count($essential_missing),
        'essential_total' => count($essential_modules),
        'recommended_installed' => count($recommended_installed),
        'recommended_missing' => count($recommended_missing),
        'recommended_total' => count($recommended_modules),
        // Legacy fields for compatibility.
        'installed_count' => count($essential_installed),
        'missing_count' => count($essential_missing),
        'total' => count($essential_modules),
      ],
    ];
  }

  /**
   * Checks whether an image style converts images to WebP or AVIF.
   *
   * @param array<string, mixed> $image_styles
   *   The image styles analysis from analyzeImageStyles().
   *
   * @return bool
   *   TRUE if at least one image style has a WebP or AVIF convert effect.
   */
  protected function stylesConvertToModernFormat(array $image_styles): bool {
    foreach ($image_styles['styles'] ?? [] as $style) {
      foreach ($style['effects'] ?? [] as $effect) {
        $extension = strtolower((string) ($effect['configuration']['data']['extension'] ?? ''));
        if ($effect['id'] === 'image_convert' && in_array($extension, ['webp', 'avif'], TRUE)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Checks whether an image style bounds images to a small width.
   *
   * @param string $style_id
   *   The image style ID.
   *
   * @return bool
   *   TRUE if an effect limits the width to SMALL_STYLE_MAX_WIDTH or less.
   */
  protected function isSmallImageStyle(string $style_id): bool {
    if (!isset($this->smallStyles[$style_id])) {
      $this->smallStyles[$style_id] = FALSE;
      try {
        $style = $this->entityTypeManager->getStorage('image_style')->load($style_id);
        foreach ($style !== NULL ? $style->getEffects() : [] as $effect) {
          $width = $effect->getConfiguration()['data']['width'] ?? NULL;
          if (in_array($effect->getPluginId(), self::WIDTH_BOUNDING_EFFECTS, TRUE)
            && is_numeric($width) && (int) $width <= self::SMALL_STYLE_MAX_WIDTH) {
            $this->smallStyles[$style_id] = TRUE;
          }
        }
      }
      catch (\Exception) {
        // Image styles not available.
      }
    }
    return $this->smallStyles[$style_id];
  }

  /**
   * Analyzes image styles.
   *
   * @return array<string, mixed>
   *   Analysis results with image styles.
   */
  protected function analyzeImageStyles(): array {
    $styles = [];

    try {
      $storage = $this->entityTypeManager->getStorage('image_style');
      $entities = $storage->loadMultiple();

      foreach ($entities as $style) {
        $effects = [];
        foreach ($style->getEffects() as $effect) {
          $effects[] = [
            'id' => $effect->getPluginId(),
            'label' => (string) $effect->label(),
            'configuration' => $effect->getConfiguration(),
          ];
        }

        $styles[(string) $style->id()] = [
          'id' => $style->id(),
          'label' => $style->label(),
          'effects' => $effects,
          'effects_count' => count($effects),
        ];
      }
    }
    catch (\Exception $e) {
      // Image styles not available.
    }

    return [
      'styles' => $styles,
      'stats' => [
        'total' => count($styles),
      ],
    ];
  }

  /**
   * Analyzes responsive image styles.
   *
   * @return array<string, mixed>
   *   Analysis results with responsive styles.
   */
  protected function analyzeResponsiveStyles(): array {
    $styles = [];

    if (!$this->moduleHandler->moduleExists('responsive_image')) {
      return [
        'styles' => [],
        'stats' => [
          'total' => 0,
          'module_missing' => TRUE,
        ],
      ];
    }

    try {
      $storage = $this->entityTypeManager->getStorage('responsive_image_style');
      $entities = $storage->loadMultiple();

      foreach ($entities as $style) {
        $styles[(string) $style->id()] = $this->buildResponsiveStyleData($style);
      }
    }
    catch (\Exception $e) {
      // Responsive image styles not available.
    }

    return [
      'styles' => $styles,
      'stats' => [
        'total' => count($styles),
      ],
    ];
  }

  /**
   * Builds data for a single responsive image style.
   *
   * @param mixed $style
   *   The responsive image style entity.
   *
   * @return array<string, mixed>
   *   Responsive style data array.
   */
  protected function buildResponsiveStyleData(mixed $style): array {
    $mappings = [];
    $image_styles_used = [];

    foreach ($style->getImageStyleMappings() as $mapping) {
      $this->processResponsiveMapping($mapping, $mappings, $image_styles_used);
    }

    // Add fallback style to the list.
    $fallback = $style->getFallbackImageStyle();
    if (!empty($fallback)) {
      $image_styles_used[$fallback] = $fallback;
    }

    return [
      'id' => $style->id(),
      'label' => $style->label(),
      'breakpoint_group' => $style->getBreakpointGroup(),
      'fallback_image_style' => $fallback,
      'mappings' => $mappings,
      'image_styles_used' => array_values($image_styles_used),
      'image_styles_count' => count($image_styles_used),
    ];
  }

  /**
   * Processes a single responsive image style mapping.
   *
   * @param array<string, mixed> $mapping
   *   The mapping data from getImageStyleMappings().
   * @param array<int, array<string, string>> &$mappings
   *   Mappings array to append to.
   * @param array<string, string> &$image_styles_used
   *   Image styles used tracker.
   */
  protected function processResponsiveMapping(
    array $mapping,
    array &$mappings,
    array &$image_styles_used,
  ): void {
    $mapping_type = $mapping['image_mapping_type'] ?? '';
    $mapping_data = $mapping['image_mapping'] ?? [];
    $breakpoint_name = $this->getSimplifiedBreakpointName(
      $mapping['breakpoint_id'] ?? '',
      $mapping['multiplier'] ?? '1x'
    );

    match ($mapping_type) {
      'image_style' => $this->processImageStyleMapping($mapping_data, $breakpoint_name, $mappings, $image_styles_used),
      'sizes' => $this->processSizesMapping($mapping_data, $breakpoint_name, $mappings, $image_styles_used),
      default => NULL,
    };
  }

  /**
   * Processes a single image_style type mapping.
   *
   * @param mixed $mapping_data
   *   The mapping data (image style ID string).
   * @param string $breakpoint_name
   *   The simplified breakpoint name.
   * @param array<int, array<string, string>> &$mappings
   *   Mappings array to append to.
   * @param array<string, string> &$image_styles_used
   *   Image styles used tracker.
   */
  private function processImageStyleMapping(mixed $mapping_data, string $breakpoint_name, array &$mappings, array &$image_styles_used): void {
    if (empty($mapping_data)) {
      return;
    }

    $image_styles_used[(string) $mapping_data] = (string) $mapping_data;
    $mappings[] = [
      'breakpoint' => $breakpoint_name,
      'image_style' => (string) $mapping_data,
    ];
  }

  /**
   * Processes a sizes type mapping.
   *
   * @param mixed $mapping_data
   *   The mapping data array with sizes_image_styles.
   * @param string $breakpoint_name
   *   The simplified breakpoint name.
   * @param array<int, array<string, string>> &$mappings
   *   Mappings array to append to.
   * @param array<string, string> &$image_styles_used
   *   Image styles used tracker.
   */
  private function processSizesMapping(mixed $mapping_data, string $breakpoint_name, array &$mappings, array &$image_styles_used): void {
    if (empty($mapping_data['sizes_image_styles'])) {
      return;
    }

    foreach ($mapping_data['sizes_image_styles'] as $img_style) {
      $image_styles_used[(string) $img_style] = (string) $img_style;
    }

    $mappings[] = [
      'breakpoint' => $breakpoint_name,
      'image_style' => implode(', ', $mapping_data['sizes_image_styles']),
    ];
  }

  /**
   * Analyzes image styles available through CKEditor media embed.
   *
   * Inspects filter formats for the media_embed filter, extracts allowed
   * view modes, then checks media entity view displays for image styles
   * configured in their field formatters. This is purely configuration-level
   * analysis — it does NOT scan content for embedded media.
   *
   * @param array<string, mixed> $image_styles
   *   Image styles analysis data (from analyzeImageStyles()).
   *
   * @return array<string, mixed>
   *   CKEditor image styles analysis with:
   *   - 'entries': Array of entries with format, view_mode, style details.
   *   - 'used_image_styles': Array of image style IDs used via CKEditor.
   *   - 'stats': Statistics about the analysis.
   */
  protected function analyzeCkeditorStyles(array $image_styles): array {
    $entries = [];
    $used_image_styles = [];

    // CKEditor5 and media modules are required for this analysis.
    $has_ckeditor = $this->moduleHandler->moduleExists('ckeditor5');
    $has_media = $this->moduleHandler->moduleExists('media');

    if (!$has_ckeditor || !$has_media) {
      return [
        'entries' => [],
        'used_image_styles' => [],
        'stats' => [
          'total_entries' => 0,
          'total_formats' => 0,
          'total_styles_used' => 0,
          'has_ckeditor' => $has_ckeditor,
          'has_media' => $has_media,
        ],
      ];
    }

    // All known image styles for label lookup.
    $all_styles = $image_styles['styles'] ?? [];

    try {
      $view_modes_by_format = $this->collectCkeditorViewModes();
      $this->collectCkeditorEntries($view_modes_by_format, $all_styles, $entries, $used_image_styles);
    }
    catch (\Exception $e) {
      // CKEditor/media analysis not available.
    }

    // Sort entries by image style ID.
    usort($entries, fn(array $a, array $b) => strcmp(
      $a['image_style_id'],
      $b['image_style_id'],
    ));

    $unique_formats = [];
    foreach ($entries as $entry) {
      $unique_formats[$entry['format_id']] = TRUE;
    }

    return [
      'entries' => $entries,
      'used_image_styles' => array_values($used_image_styles),
      'stats' => [
        'total_entries' => count($entries),
        'total_formats' => count($unique_formats),
        'total_styles_used' => count($used_image_styles),
        'has_ckeditor' => $has_ckeditor,
        'has_media' => $has_media,
      ],
    ];
  }

  /**
   * Collects view modes enabled per format via media_embed filter.
   *
   * @return array<string, list<array<string, string>>>
   *   View modes keyed by view mode ID, each containing format info arrays.
   */
  protected function collectCkeditorViewModes(): array {
    $formats = $this->entityTypeManager
      ->getStorage('filter_format')
      ->loadMultiple();

    $view_modes_by_format = [];
    foreach ($formats as $format) {
      $filters = $format->get('filters');
      if (!isset($filters['media_embed'])
          || empty($filters['media_embed']['settings']['allowed_view_modes'])) {
        continue;
      }
      $allowed = $filters['media_embed']['settings']['allowed_view_modes'];
      foreach ($allowed as $view_mode) {
        $view_modes_by_format[$view_mode][] = [
          'format_id' => (string) $format->id(),
          'format_label' => (string) $format->label(),
        ];
      }
    }

    return $view_modes_by_format;
  }

  /**
   * Collects CKEditor entries from media view displays for given view modes.
   *
   * @param array<string, list<array<string, string>>> $view_modes_by_format
   *   View modes keyed by view mode ID with format info arrays.
   * @param array<string, array<string, mixed>> $all_styles
   *   All known image styles for label lookup.
   * @param array<int, array<string, mixed>> &$entries
   *   Entries array to append to.
   * @param array<string, string> &$used_image_styles
   *   Used image styles tracker.
   */
  protected function collectCkeditorEntries(
    array $view_modes_by_format,
    array $all_styles,
    array &$entries,
    array &$used_image_styles,
  ): void {
    $display_storage = $this->entityTypeManager
      ->getStorage('entity_view_display');

    foreach ($view_modes_by_format as $view_mode => $formats_info) {
      $query = $display_storage->getQuery();
      $query->condition('targetEntityType', 'media');
      $query->condition('mode', $view_mode);
      $query->accessCheck(FALSE);
      $display_ids = $query->execute();

      if (empty($display_ids)) {
        continue;
      }

      $displays = $display_storage->loadMultiple($display_ids);

      foreach ($displays as $display) {
        $this->collectDisplayCkeditorEntries(
          $display,
          $view_mode,
          $formats_info,
          $all_styles,
          $entries,
          $used_image_styles,
        );
      }
    }
  }

  /**
   * Collects CKEditor entries from a single display's components.
   *
   * @param \Drupal\Core\Entity\Display\EntityViewDisplayInterface $display
   *   The view display.
   * @param string $view_mode
   *   The view mode ID.
   * @param list<array<string, string>> $formats_info
   *   Format info arrays for this view mode.
   * @param array<string, array<string, mixed>> $all_styles
   *   All known image styles for label lookup.
   * @param array<int, array<string, mixed>> &$entries
   *   Entries array to append to.
   * @param array<string, string> &$used_image_styles
   *   Used image styles tracker.
   */
  protected function collectDisplayCkeditorEntries(
    EntityViewDisplayInterface $display,
    string $view_mode,
    array $formats_info,
    array $all_styles,
    array &$entries,
    array &$used_image_styles,
  ): void {
    $components = $display->getComponents();

    foreach ($components as $field_name => $component) {
      $settings = $component['settings'] ?? [];
      $formatter_type = $component['type'] ?? '';
      $style_ids = $this->extractImageStyleIds($settings);

      foreach ($style_ids as $style_id) {
        $used_image_styles[$style_id] = $style_id;

        foreach ($formats_info as $format_info) {
          $entries[] = [
            'image_style_id' => $style_id,
            'image_style_label' => $all_styles[$style_id]['label'] ?? $style_id,
            'format_id' => $format_info['format_id'],
            'format_label' => $format_info['format_label'],
            'view_mode' => $view_mode,
            'media_bundle' => $display->getTargetBundle(),
            'field_name' => $field_name,
            'formatter_type' => $formatter_type,
          ];
        }
      }
    }
  }

  /**
   * Extracts image style IDs from formatter settings.
   *
   * Looks for setting keys ending in '_style' that are not responsive
   * image style keys. Returns unique image style IDs found.
   *
   * @param array<string, mixed> $settings
   *   The formatter settings array.
   *
   * @return list<string>
   *   Array of unique image style IDs.
   */
  protected function extractImageStyleIds(array $settings): array {
    $style_ids = [];

    foreach ($settings as $key => $value) {
      if ($this->isStyleKey($key) && !empty($value)) {
        $style_ids = array_merge(
          $style_ids,
          $this->extractStyleIdsFromValue($value)
        );
      }
    }

    // Also check direct 'image_style' key (most common case).
    $direct_style = $settings['image_style'] ?? NULL;
    if ($this->isValidStyleId($direct_style, $style_ids)) {
      $style_ids[] = $direct_style;
    }

    return array_values(array_unique($style_ids));
  }

  /**
   * Checks if a settings key is a style key (not responsive).
   *
   * @param string $key
   *   The settings key.
   *
   * @return bool
   *   TRUE if the key is a style key.
   */
  private function isStyleKey(string $key): bool {
    return (bool) preg_match(
      '/^(?!responsive_([^_]+_)?style($|_.+)).+_style($|_.+)?$/',
      $key
    );
  }

  /**
   * Extracts style IDs from a value (string or array).
   *
   * @param mixed $value
   *   The value to extract from.
   *
   * @return list<string>
   *   Array of style IDs.
   */
  private function extractStyleIdsFromValue(mixed $value): array {
    $ids = [];

    if (is_string($value)) {
      $ids[] = $value;
    }
    elseif (is_array($value)) {
      foreach ($value as $nested) {
        if (is_string($nested) && !empty($nested)) {
          $ids[] = $nested;
        }
      }
    }

    return $ids;
  }

  /**
   * Checks if a value is a valid style ID to add.
   *
   * @param mixed $style_id
   *   The style ID to check.
   * @param list<string> $existing_ids
   *   Existing style IDs.
   *
   * @return bool
   *   TRUE if valid and not already present.
   *
   * @phpstan-assert-if-true string $style_id
   */
  private function isValidStyleId(
    mixed $style_id,
    array $existing_ids,
  ): bool {
    return is_string($style_id)
      && !empty($style_id)
      && !in_array($style_id, $existing_ids, TRUE);
  }

  /**
   * Builds a summary of image style usage across all contexts.
   *
   * For each image style, indicates whether it is used in:
   * - Display modes (entity view displays)
   * - Responsive image styles
   * - CKEditor (via media embed)
   *
   * @param array<string, mixed> $image_styles
   *   Image styles analysis data.
   * @param array<string, mixed> $image_fields
   *   Image fields analysis data.
   * @param array<string, mixed> $responsive_styles
   *   Responsive styles analysis data.
   * @param array<string, mixed> $ckeditor_styles
   *   CKEditor styles analysis data.
   * @param array<string, list<string>> $config_usage
   *   Config depending on each style, from collectConfigDependentStyles().
   * @param array<string, array<string, string>> $likely_used
   *   Styles likely in use, from findLikelyUsedImageStyles().
   *
   * @return array<string, array<string, mixed>>
   *   Summary data keyed by image style ID.
   */
  protected function buildImageStylesSummary(
    array $image_styles,
    array $image_fields,
    array $responsive_styles,
    array $ckeditor_styles,
    array $config_usage = [],
    array $likely_used = [],
  ): array {
    $usage_context = $this->collectStyleUsageContext(
      $image_fields,
      $responsive_styles,
      $ckeditor_styles,
    );
    $usage_context['used_in_config'] = $config_usage;
    $usage_context['likely_used'] = $likely_used;

    $summary = [];
    foreach ($image_styles['styles'] ?? [] as $style_id => $style_data) {
      $summary[$style_id] = $this->buildStyleSummaryEntry(
        $style_id,
        $style_data,
        $usage_context,
      );
    }

    return $summary;
  }

  /**
   * Collects style usage context from all sources.
   *
   * @param array<string, mixed> $image_fields
   *   Image fields analysis data.
   * @param array<string, mixed> $responsive_styles
   *   Responsive styles analysis data.
   * @param array<string, mixed> $ckeditor_styles
   *   CKEditor styles analysis data.
   *
   * @return array<string, mixed>
   *   Usage context with keys: used_in_displays, used_in_responsive,
   *   used_in_ckeditor, has_responsive, ckeditor_available.
   */
  protected function collectStyleUsageContext(
    array $image_fields,
    array $responsive_styles,
    array $ckeditor_styles,
  ): array {
    return [
      'used_in_displays' => array_flip($image_fields['used_image_styles'] ?? []),
      'used_in_responsive' => $this->collectResponsiveStyleUsage($responsive_styles),
      'used_in_ckeditor' => array_flip($ckeditor_styles['used_image_styles'] ?? []),
      'has_responsive' => $this->moduleHandler->moduleExists('responsive_image'),
      'ckeditor_available' => !empty($ckeditor_styles['stats']['has_ckeditor']) && !empty($ckeditor_styles['stats']['has_media']),
    ];
  }

  /**
   * Collects image styles used in responsive image styles.
   *
   * @param array<string, mixed> $responsive_styles
   *   Responsive styles analysis data.
   *
   * @return array<string, true>
   *   Map of image style ID => TRUE for used styles.
   */
  private function collectResponsiveStyleUsage(array $responsive_styles): array {
    $used = [];

    foreach ($responsive_styles['styles'] ?? [] as $style_data) {
      foreach ($style_data['image_styles_used'] ?? [] as $img_style) {
        $used[$img_style] = TRUE;
      }
    }

    return $used;
  }

  /**
   * Builds a summary entry for a single image style.
   *
   * @param string $style_id
   *   The image style ID.
   * @param array<string, mixed> $style_data
   *   The image style data.
   * @param array<string, mixed> $usage_context
   *   The usage context from collectStyleUsageContext().
   *
   * @return array<string, mixed>
   *   Summary entry for this image style.
   */
  protected function buildStyleSummaryEntry(
    string $style_id,
    array $style_data,
    array $usage_context,
  ): array {
    $in_displays = isset($usage_context['used_in_displays'][$style_id]);
    $in_responsive = isset($usage_context['used_in_responsive'][$style_id]);
    $in_ckeditor = isset($usage_context['used_in_ckeditor'][$style_id]);
    $in_config = !empty($usage_context['used_in_config'][$style_id]);
    $has_responsive = $usage_context['has_responsive'];
    $ckeditor_available = $usage_context['ckeditor_available'];

    $is_used = $in_displays
      || $in_config
      || ($has_responsive && $in_responsive)
      || ($ckeditor_available && $in_ckeditor);

    return [
      'id' => $style_id,
      'label' => $style_data['label'],
      'effects_count' => $style_data['effects_count'],
      'in_displays' => $in_displays,
      'in_responsive' => $has_responsive ? $in_responsive : NULL,
      'in_ckeditor' => $ckeditor_available ? $in_ckeditor : NULL,
      'in_config' => $in_config,
      'is_used' => $is_used,
      'likely_used' => $is_used ? NULL : ($usage_context['likely_used'][$style_id]['reason'] ?? NULL),
    ];
  }

  /**
   * Gets a simplified breakpoint name from the full breakpoint ID.
   *
   * @param string $breakpoint_id
   *   The full breakpoint ID (e.g., "theme_name.breakpoint_name").
   * @param string $multiplier
   *   The multiplier (e.g., "1x", "2x").
   *
   * @return string
   *   A simplified name for display.
   */
  protected function getSimplifiedBreakpointName(string $breakpoint_id, string $multiplier): string {
    // Extract the last part of the breakpoint ID (after the last dot).
    $parts = explode('.', $breakpoint_id);
    $name = end($parts);

    // Clean up common prefixes/suffixes.
    $name = str_replace(['_', '-'], ' ', $name);
    $name = ucfirst($name);

    // Add multiplier if not 1x.
    if ($multiplier !== '1x') {
      $name .= " ({$multiplier})";
    }

    return $name;
  }

  /**
   * Gets all content entity types that can have fields.
   *
   * @return list<string>
   *   Array of entity type IDs.
   */
  protected function getContentEntityTypes(): array {
    $entity_types = [];

    foreach ($this->entityTypeManager->getDefinitions() as $entity_type_id => $entity_type) {
      // Only content entities with bundles can have configurable fields.
      if ($entity_type->getGroup() === 'content' && $entity_type->get('field_ui_base_route')) {
        $entity_types[] = $entity_type_id;
      }
    }

    return $entity_types;
  }

  /**
   * Analyzes image fields across all view modes.
   *
   * @return array<string, mixed>
   *   Analysis results with image field formatters.
   */
  protected function analyzeImageFields(): array {
    $results = [];
    $fields_data = [];
    $stats = [
      'fields_with_responsive' => 0,
      'fields_with_image_style' => 0,
      'fields_without_style' => 0,
      'fields_with_lazy_loading' => 0,
      'fields_without_lazy_loading' => 0,
    ];
    $used_image_styles = [];
    $used_responsive_styles = [];

    $entity_types = $this->getContentEntityTypes();

    foreach ($entity_types as $entity_type_id) {
      $this->analyzeEntityTypeImageFields(
        $entity_type_id,
        $results,
        $fields_data,
        $stats,
        $used_image_styles,
        $used_responsive_styles,
      );
    }

    return [
      'results' => $results,
      'fields' => $fields_data,
      'stats' => $stats,
      'used_image_styles' => array_keys($used_image_styles),
      'used_responsive_styles' => array_keys($used_responsive_styles),
    ];
  }

  /**
   * Analyzes image fields for a single entity type.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param array<string, mixed> &$fields_data
   *   Fields data array to append to.
   * @param array<string, int> &$stats
   *   Stats array to update.
   * @param array<string, true> &$used_image_styles
   *   Used image styles tracker.
   * @param array<string, true> &$used_responsive_styles
   *   Used responsive styles tracker.
   */
  protected function analyzeEntityTypeImageFields(
    string $entity_type_id,
    array &$results,
    array &$fields_data,
    array &$stats,
    array &$used_image_styles,
    array &$used_responsive_styles,
  ): void {
    try {
      $bundles = $this->entityTypeBundleInfo->getBundleInfo($entity_type_id);
    }
    catch (\Exception $e) {
      return;
    }

    $entity_type_label = (string) $this->entityTypeManager
      ->getDefinition($entity_type_id)
      ?->getLabel();

    foreach ($bundles as $bundle_id => $bundle_info) {
      $image_fields = $this->getImageFieldsForBundle($entity_type_id, $bundle_id);
      if (empty($image_fields)) {
        continue;
      }

      $context = [
        'entity_type_id' => $entity_type_id,
        'entity_type_label' => $entity_type_label,
        'bundle_id' => $bundle_id,
        'bundle_label' => $bundle_info['label'] ?? $bundle_id,
      ];

      $this->analyzeBundleViewModes(
        $context,
        $image_fields,
        $results,
        $fields_data,
        $stats,
        $used_image_styles,
        $used_responsive_styles,
      );
    }
  }

  /**
   * Gets image fields for a specific entity type and bundle.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $bundle_id
   *   The bundle ID.
   *
   * @return array<string, array<string, string>>
   *   Array of image field info keyed by field name.
   */
  protected function getImageFieldsForBundle(string $entity_type_id, string $bundle_id): array {
    $fields = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle_id);
    $image_fields = [];

    foreach ($fields as $field_name => $field_definition) {
      if (!$field_definition instanceof FieldConfigInterface) {
        continue;
      }
      if ($field_definition->getType() === 'image') {
        $image_fields[$field_name] = [
          'label' => (string) $field_definition->getLabel(),
        ];
      }
    }

    return $image_fields;
  }

  /**
   * Analyzes all view modes for a bundle's image fields.
   *
   * @param array<string, string> $context
   *   Context with entity_type_id, entity_type_label, bundle_id, bundle_label.
   * @param array<string, array<string, string>> $image_fields
   *   Image fields to analyze.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param array<string, mixed> &$fields_data
   *   Fields data array to append to.
   * @param array<string, int> &$stats
   *   Stats array to update.
   * @param array<string, true> &$used_image_styles
   *   Used image styles tracker.
   * @param array<string, true> &$used_responsive_styles
   *   Used responsive styles tracker.
   */
  protected function analyzeBundleViewModes(
    array $context,
    array $image_fields,
    array &$results,
    array &$fields_data,
    array &$stats,
    array &$used_image_styles,
    array &$used_responsive_styles,
  ): void {
    $entity_type_id = $context['entity_type_id'];
    $bundle_id = $context['bundle_id'];
    $view_modes = $this->entityDisplayRepository->getViewModeOptions($entity_type_id);

    foreach ($view_modes as $view_mode_id => $view_mode_label) {
      $display = $this->loadViewDisplay($entity_type_id, $bundle_id, $view_mode_id);
      if (!$display || !$display->status()) {
        continue;
      }

      foreach ($image_fields as $field_name => $field_info) {
        $component = $display->getComponent($field_name);
        if ($component === NULL) {
          continue;
        }

        $this->processFieldComponent(
          $context,
          $field_name,
          $field_info,
          $view_mode_id,
          (string) $view_mode_label,
          $component,
          $results,
          $fields_data,
          $stats,
          $used_image_styles,
          $used_responsive_styles,
        );
      }
    }
  }

  /**
   * Processes a single field component in a view display.
   *
   * @param array<string, string> $context
   *   Context with entity_type_id, entity_type_label, bundle_id, bundle_label.
   * @param string $field_name
   *   The field name.
   * @param array<string, string> $field_info
   *   The field info with 'label' key.
   * @param string $view_mode_id
   *   The view mode ID.
   * @param string $view_mode_label
   *   The view mode label.
   * @param array<string, mixed> $component
   *   The display component configuration.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param array<string, mixed> &$fields_data
   *   Fields data array to append to.
   * @param array<string, int> &$stats
   *   Stats array to update.
   * @param array<string, true> &$used_image_styles
   *   Used image styles tracker.
   * @param array<string, true> &$used_responsive_styles
   *   Used responsive styles tracker.
   */
  protected function processFieldComponent(
    array $context,
    string $field_name,
    array $field_info,
    string $view_mode_id,
    string $view_mode_label,
    array $component,
    array &$results,
    array &$fields_data,
    array &$stats,
    array &$used_image_styles,
    array &$used_responsive_styles,
  ): void {
    $formatter_type = $component['type'] ?? '';
    $formatter_settings = $component['settings'] ?? [];
    $formatter_analysis = $this->analyzeFormatter($formatter_type, $formatter_settings);

    $this->trackUsedStyles($formatter_analysis, $used_image_styles, $used_responsive_styles);
    $this->updateLazyLoadingStats($formatter_analysis, $stats);

    // A plain image style is fine when the project does not require
    // responsive images, or when the style is small on every screen.
    $severity = match ($formatter_analysis['status']) {
      'no_style' => 'error',
      'styled' => $this->requiresResponsiveImages() && !$this->isSmallImageStyle((string) $formatter_analysis['image_style']) ? 'warning' : 'ok',
      default => 'ok',
    };

    $entity_type_id = $context['entity_type_id'];
    $bundle_id = $context['bundle_id'];

    $this->ensureFieldsDataStructure($fields_data, $context);

    $fields_data[$entity_type_id]['bundles'][$bundle_id]['fields'][] = [
      'field_name' => $field_name,
      'field_label' => $field_info['label'],
      'view_mode' => $view_mode_id,
      'view_mode_label' => $view_mode_label,
      'formatter_type' => $formatter_type,
      'status' => $formatter_analysis['status'],
      'severity' => $severity,
      'image_style' => $formatter_analysis['image_style'],
      'responsive_style' => $formatter_analysis['responsive_style'],
      'has_lazy_loading' => $formatter_analysis['has_lazy_loading'] ?? FALSE,
      'entity_type' => $entity_type_id,
      'entity_type_label' => $context['entity_type_label'],
      'bundle' => $bundle_id,
      'bundle_label' => $context['bundle_label'],
    ];

    $this->updateSeverityCounters(
      $severity,
      $context,
      $field_name,
      $field_info,
      $view_mode_id,
      $view_mode_label,
      $formatter_type,
      $formatter_analysis,
      $results,
      $fields_data,
      $stats,
    );
  }

  /**
   * Tracks used image and responsive styles from a formatter analysis.
   *
   * @param array<string, mixed> $formatter_analysis
   *   The formatter analysis result.
   * @param array<string, true> &$used_image_styles
   *   Used image styles tracker.
   * @param array<string, true> &$used_responsive_styles
   *   Used responsive styles tracker.
   */
  protected function trackUsedStyles(
    array $formatter_analysis,
    array &$used_image_styles,
    array &$used_responsive_styles,
  ): void {
    if (!empty($formatter_analysis['image_style'])) {
      $used_image_styles[(string) $formatter_analysis['image_style']] = TRUE;
    }
    if (!empty($formatter_analysis['responsive_style'])) {
      $used_responsive_styles[(string) $formatter_analysis['responsive_style']] = TRUE;
    }
  }

  /**
   * Updates lazy loading statistics from a formatter analysis.
   *
   * @param array<string, mixed> $formatter_analysis
   *   The formatter analysis result.
   * @param array<string, int> &$stats
   *   Stats array to update.
   */
  protected function updateLazyLoadingStats(array $formatter_analysis, array &$stats): void {
    if ($formatter_analysis['explicit_eager'] ?? FALSE) {
      return;
    }
    if ($formatter_analysis['has_lazy_loading'] ?? FALSE) {
      $stats['fields_with_lazy_loading']++;
    }
    else {
      $stats['fields_without_lazy_loading']++;
    }
  }

  /**
   * Ensures the fields_data structure is initialized for entity/bundle.
   *
   * @param array<string, mixed> &$fields_data
   *   Fields data array to initialize.
   * @param array<string, string> $context
   *   Context with entity_type_id, entity_type_label, bundle_id, bundle_label.
   */
  protected function ensureFieldsDataStructure(array &$fields_data, array $context): void {
    $entity_type_id = $context['entity_type_id'];
    $bundle_id = $context['bundle_id'];

    if (!isset($fields_data[$entity_type_id])) {
      $fields_data[$entity_type_id] = [
        'label' => $context['entity_type_label'],
        'bundles' => [],
        'errors' => 0,
        'warnings' => 0,
      ];
    }

    if (!isset($fields_data[$entity_type_id]['bundles'][$bundle_id])) {
      $fields_data[$entity_type_id]['bundles'][$bundle_id] = [
        'label' => $context['bundle_label'],
        'fields' => [],
        'errors' => 0,
        'warnings' => 0,
      ];
    }
  }

  /**
   * Updates severity counters and creates result items.
   *
   * @param string $severity
   *   The determined severity ('error', 'warning', or 'ok').
   * @param array<string, string> $context
   *   Context with entity_type_id, entity_type_label, bundle_id, bundle_label.
   * @param string $field_name
   *   The field name.
   * @param array<string, string> $field_info
   *   The field info with 'label' key.
   * @param string $view_mode_id
   *   The view mode ID.
   * @param string $view_mode_label
   *   The view mode label.
   * @param string $formatter_type
   *   The formatter type.
   * @param array<string, mixed> $formatter_analysis
   *   The formatter analysis result.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param array<string, mixed> &$fields_data
   *   Fields data array to update counters.
   * @param array<string, int> &$stats
   *   Stats array to update.
   */
  protected function updateSeverityCounters(
    string $severity,
    array $context,
    string $field_name,
    array $field_info,
    string $view_mode_id,
    string $view_mode_label,
    string $formatter_type,
    array $formatter_analysis,
    array &$results,
    array &$fields_data,
    array &$stats,
  ): void {
    $entity_type_id = $context['entity_type_id'];
    $bundle_id = $context['bundle_id'];

    if ($severity === 'error') {
      $fields_data[$entity_type_id]['errors']++;
      $fields_data[$entity_type_id]['bundles'][$bundle_id]['errors']++;
      $stats['fields_without_style']++;

      $results[] = $this->createResultItem(
        'error',
        'IMAGE_WITHOUT_STYLE',
        $this->t('Image field "@field" in @entity:@bundle (@view_mode) displays the original image without any style. This causes serious performance issues.', [
          '@field' => $field_info['label'],
          '@entity' => $context['entity_type_label'],
          '@bundle' => $context['bundle_label'],
          '@view_mode' => $view_mode_label,
        ]),
        $this->buildFieldResultDetails($context, $field_name, $field_info, $view_mode_id, $view_mode_label, $formatter_type)
      );
    }
    elseif ($severity === 'warning') {
      $fields_data[$entity_type_id]['warnings']++;
      $fields_data[$entity_type_id]['bundles'][$bundle_id]['warnings']++;
      $stats['fields_with_image_style']++;

      $details = $this->buildFieldResultDetails($context, $field_name, $field_info, $view_mode_id, $view_mode_label, $formatter_type);
      $details['image_style'] = $formatter_analysis['image_style'];

      $results[] = $this->createResultItem(
        'warning',
        'IMAGE_NOT_RESPONSIVE',
        $this->t('Image field "@field" in @entity:@bundle (@view_mode) uses image style "@style" but not responsive images.', [
          '@field' => $field_info['label'],
          '@entity' => $context['entity_type_label'],
          '@bundle' => $context['bundle_label'],
          '@view_mode' => $view_mode_label,
          '@style' => $formatter_analysis['image_style'] ?? '',
        ]),
        $details
      );
    }
    else {
      $stats['fields_with_responsive']++;
    }
  }

  /**
   * Builds the details array for a field result item.
   *
   * @param array<string, string> $context
   *   Context with entity_type_id, entity_type_label, bundle_id, bundle_label.
   * @param string $field_name
   *   The field name.
   * @param array<string, string> $field_info
   *   The field info with 'label' key.
   * @param string $view_mode_id
   *   The view mode ID.
   * @param string $view_mode_label
   *   The view mode label.
   * @param string $formatter_type
   *   The formatter type.
   *
   * @return array<string, string>
   *   The details array for createResultItem().
   */
  protected function buildFieldResultDetails(
    array $context,
    string $field_name,
    array $field_info,
    string $view_mode_id,
    string $view_mode_label,
    string $formatter_type,
  ): array {
    return [
      'entity_type' => $context['entity_type_id'],
      'entity_type_label' => $context['entity_type_label'],
      'bundle' => $context['bundle_id'],
      'bundle_label' => $context['bundle_label'],
      'field_name' => $field_name,
      'field_label' => $field_info['label'],
      'view_mode' => $view_mode_id,
      'view_mode_label' => $view_mode_label,
      'formatter_type' => $formatter_type,
    ];
  }

  /**
   * Analyzes a formatter configuration.
   *
   * @param string $formatter_type
   *   The formatter type.
   * @param array<string, mixed> $settings
   *   The formatter settings.
   *
   * @return array<string, mixed>
   *   Analysis of the formatter.
   */
  protected function analyzeFormatter(string $formatter_type, array $settings): array {
    $analysis = [
      'uses_responsive' => FALSE,
      'uses_image_style' => FALSE,
      'image_style' => NULL,
      'responsive_style' => NULL,
      'status' => 'unknown',
      'has_lazy_loading' => FALSE,
      'explicit_eager' => FALSE,
    ];

    // Check for lazy loading setting (Drupal 10+ supports this natively).
    // The setting 'image_loading' can be 'lazy' or 'eager'.
    $image_loading = $settings['image_loading']['attribute'] ?? NULL;
    $analysis['has_lazy_loading'] = ($image_loading === 'lazy');
    // Lazy is the default since Drupal 10, so eager is a deliberate choice,
    // usually for the largest image of a full view mode.
    $analysis['explicit_eager'] = ($image_loading === 'eager');

    // Check for responsive image formatter.
    if ($formatter_type === 'responsive_image') {
      $analysis['uses_responsive'] = TRUE;
      $analysis['responsive_style'] = $settings['responsive_image_style'] ?? NULL;
      $analysis['status'] = 'responsive';
      return $analysis;
    }

    // Check for standard image formatter with style.
    if ($formatter_type === 'image' || $formatter_type === 'image_url') {
      $image_style = $settings['image_style'] ?? '';
      if (!empty($image_style)) {
        $analysis['uses_image_style'] = TRUE;
        $analysis['image_style'] = $image_style;
        $analysis['status'] = 'styled';
      }
      else {
        $analysis['status'] = 'no_style';
      }
      return $analysis;
    }

    // Other formatters (media, entity reference, etc.) - consider them OK.
    $analysis['status'] = 'other_formatter';
    return $analysis;
  }

  /**
   * Loads a view display configuration.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $bundle_id
   *   The bundle ID.
   * @param string $view_mode
   *   The view mode.
   *
   * @return \Drupal\Core\Entity\Display\EntityViewDisplayInterface|null
   *   The view display or NULL.
   */
  protected function loadViewDisplay(string $entity_type_id, string $bundle_id, string $view_mode): ?EntityViewDisplayInterface {
    try {
      $display = $this->entityTypeManager
        ->getStorage('entity_view_display')
        ->load($entity_type_id . '.' . $bundle_id . '.' . $view_mode);
      return $display instanceof EntityViewDisplayInterface ? $display : NULL;
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * Analyzes unused image styles and responsive image styles.
   *
   * Considers usage across display modes, responsive image styles, CKEditor
   * media embed configurations and any other config that depends on the
   * style (displays of base fields, Views, other modules) to avoid false
   * positives. Styles shipped by an installed extension, or whose URLs appear
   * in text content, are likely in use: they are informational, not unused.
   *
   * @param array<string, mixed> $image_styles
   *   All defined image styles.
   * @param array<string, mixed> $responsive_styles
   *   All defined responsive image styles.
   * @param array<string, mixed> $image_fields
   *   Image field analysis data with used styles.
   * @param array<string, mixed> $ckeditor_styles
   *   CKEditor styles analysis data with used styles.
   * @param array<string, list<string>> $config_usage
   *   Config depending on each style, from collectConfigDependentStyles().
   *
   * @return array<string, mixed>
   *   Unused styles analysis.
   */
  protected function analyzeUnusedStyles(
    array $image_styles,
    array $responsive_styles,
    array $image_fields,
    array $ckeditor_styles = [],
    array $config_usage = [],
  ): array {
    $results = [];
    $used_image_styles = $this->collectUsedImageStyles($image_fields, $responsive_styles, $ckeditor_styles);
    $used_image_styles = array_values(array_unique(array_merge($used_image_styles, array_keys(array_filter($config_usage)))));
    $used_responsive_styles = $image_fields['used_responsive_styles'] ?? [];

    $likely_used = $this->findLikelyUsedImageStyles($image_styles, $used_image_styles, $results);
    $unused_image_styles = $this->findUnusedImageStyles($image_styles, array_merge($used_image_styles, array_keys($likely_used)), $results);
    $unused_responsive_styles = $this->findUnusedResponsiveStyles($responsive_styles, $used_responsive_styles, $results);

    return [
      'results' => $results,
      'unused_image_styles' => $unused_image_styles,
      'unused_responsive_styles' => $unused_responsive_styles,
      'likely_used_image_styles' => $likely_used,
      'stats' => [
        'unused_image_styles' => count($unused_image_styles),
        'unused_responsive_styles' => count($unused_responsive_styles),
        'total_unused' => count($unused_image_styles) + count($unused_responsive_styles),
        'likely_used_image_styles' => count($likely_used),
      ],
    ];
  }

  /**
   * Collects the config entities that depend on each image style.
   *
   * Formatters, Views field handlers and other plugins declare the image
   * style they use as a config dependency (see
   * \Drupal\image\Plugin\Field\FieldFormatter\ImageFormatter::calculateDependencies()),
   * so this covers base fields such as the media thumbnail, Views and
   * contributed modules. Only direct and enabled dependents count: a
   * disabled display or view does not show the style.
   *
   * @param array<string, mixed> $image_styles
   *   Image styles analysis data.
   *
   * @return array<string, list<string>>
   *   Names of the config depending on each style, keyed by style ID. Styles
   *   without dependents are not listed.
   */
  protected function collectConfigDependentStyles(array $image_styles): array {
    if ($this->configManager === NULL || empty($image_styles['styles'])) {
      return [];
    }

    $usage = [];
    try {
      $dependency_manager = $this->configManager->getConfigDependencyManager();
      foreach (array_keys($image_styles['styles']) as $style_id) {
        $style_name = 'image.style.' . $style_id;
        foreach ($dependency_manager->getDependentEntities('config', $style_name) as $name => $dependent) {
          if (!$dependent->hasDependency('config', $style_name)
            || $this->configFactory->get((string) $name)->get('status') === FALSE) {
            continue;
          }
          $usage[(string) $style_id][] = (string) $name;
        }
      }
    }
    catch (\Exception $e) {
      // Without dependency data, fall back to the other usage sources.
    }

    return $usage;
  }

  /**
   * Finds the styles not known to be used that are likely in use.
   *
   * A style shipped by an installed extension may be used by its code (the
   * Linkit autocomplete thumbnail, for instance), and a style whose URLs
   * appear in text fields is used by the content, so neither is reported as
   * unused: they get an informational result that does not lower the score.
   *
   * @param array<string, mixed> $image_styles
   *   All image style data.
   * @param array<int, string> $used_image_styles
   *   Used image style IDs.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to (passed by reference).
   *
   * @return array<string, array<string, string>>
   *   Likely used styles keyed by style ID, with the 'reason' ('extension' or
   *   'content') and its 'source' (the extension or the field).
   */
  protected function findLikelyUsedImageStyles(array $image_styles, array $used_image_styles, array &$results): array {
    $likely_used = [];

    foreach ($image_styles['styles'] ?? [] as $style_id => $style_data) {
      $style_id = (string) $style_id;
      if (in_array($style_id, $used_image_styles, TRUE)) {
        continue;
      }
      $details = [
        'style_id' => $style_id,
        'style_label' => $style_data['label'] ?? $style_id,
        'style_type' => 'image_style',
      ];

      $extension = $this->findProvidingExtension($style_id);
      if ($extension !== NULL) {
        $likely_used[$style_id] = ['reason' => 'extension', 'source' => $extension];
        $results[] = $this->createResultItem(
          'info',
          'IMAGE_STYLE_PROVIDED_BY_EXTENSION',
          $this->t('Image style "@style" is not used by any configuration, but it is provided by the installed extension "@extension", whose code may use it.', [
            '@style' => $style_data['label'] ?? $style_id,
            '@extension' => $extension,
          ]),
          $details + ['extension' => $extension],
        );
        continue;
      }

      $field = $this->findStyleInTextContent($style_id);
      if ($field !== NULL) {
        $likely_used[$style_id] = ['reason' => 'content', 'source' => $field];
        $results[] = $this->createResultItem(
          'info',
          'IMAGE_STYLE_POSSIBLY_USED_IN_CONTENT',
          $this->t('Image style "@style" is not used by any configuration, but its URLs appear in the text field "@field": it is possibly used in content.', [
            '@style' => $style_data['label'] ?? $style_id,
            '@field' => $field,
          ]),
          $details + ['field' => $field],
        );
      }
    }

    return $likely_used;
  }

  /**
   * Finds the installed extension that ships an image style.
   *
   * @param string $style_id
   *   The image style ID.
   *
   * @return string|null
   *   The machine name of the installed module, theme or profile whose
   *   config/install or config/optional directory provides the style, or NULL.
   */
  protected function findProvidingExtension(string $style_id): ?string {
    if ($this->appRoot === '') {
      return NULL;
    }
    $extensions = $this->moduleHandler->getModuleList();
    if ($this->themeHandler !== NULL) {
      $extensions += $this->themeHandler->listInfo();
    }

    $file = 'image.style.' . $style_id . '.yml';
    foreach ($extensions as $name => $extension) {
      $path = $this->appRoot . '/' . $extension->getPath();
      if (is_file($path . '/config/install/' . $file) || is_file($path . '/config/optional/' . $file)) {
        return (string) $name;
      }
    }

    return NULL;
  }

  /**
   * Finds a text field whose stored values contain URLs of an image style.
   *
   * Runs one bounded existence query (LIKE '%/styles/ID/%', one row) per
   * text field table, only for the styles no configuration uses.
   *
   * @param string $style_id
   *   The image style ID.
   *
   * @return string|null
   *   The field, as "entity_type.field_name", or NULL if none was found.
   */
  protected function findStyleInTextContent(string $style_id): ?string {
    if (!isset($this->database)) {
      return NULL;
    }

    $pattern = '%' . $this->database->escapeLike('/styles/' . $style_id . '/') . '%';
    foreach ($this->getTextFieldColumns() as $field => [$table, $column]) {
      try {
        $found = $this->database->select($table, 't')
          ->fields('t', [$column])
          ->condition($column, $pattern, 'LIKE')
          ->range(0, 1)
          ->execute()
          ?->fetchField();
      }
      catch (\Exception $e) {
        continue;
      }
      if ($found !== FALSE && $found !== NULL) {
        return $field;
      }
    }

    return NULL;
  }

  /**
   * Gets the table and value column of every text field storage.
   *
   * @return array<string, array{0: string, 1: string}>
   *   Table and column names keyed by "entity_type.field_name".
   */
  protected function getTextFieldColumns(): array {
    if (isset($this->textFieldColumns)) {
      return $this->textFieldColumns;
    }

    $this->textFieldColumns = [];
    foreach ($this->entityTypeManager->getDefinitions() as $entity_type_id => $entity_type) {
      if ($entity_type->getGroup() !== 'content') {
        continue;
      }
      try {
        $storage = $this->entityTypeManager->getStorage($entity_type_id);
        if (!$storage instanceof SqlEntityStorageInterface) {
          continue;
        }
        $table_mapping = $storage->getTableMapping();
        foreach ($this->entityFieldManager->getFieldStorageDefinitions($entity_type_id) as $field_name => $definition) {
          if (!in_array($definition->getType(), self::TEXT_FIELD_TYPES, TRUE) || $definition->hasCustomStorage()) {
            continue;
          }
          $this->textFieldColumns[$entity_type_id . '.' . $field_name] = [
            $table_mapping->getFieldTableName($field_name),
            $table_mapping->getFieldColumnName($definition, 'value'),
          ];
        }
      }
      catch (\Exception $e) {
        // Skip entity types whose storage cannot be inspected.
      }
    }

    return $this->textFieldColumns;
  }

  /**
   * Collects all used image style IDs from various sources.
   *
   * @param array<string, mixed> $image_fields
   *   Image field analysis data.
   * @param array<string, mixed> $responsive_styles
   *   Responsive image style data.
   * @param array<string, mixed> $ckeditor_styles
   *   CKEditor style data.
   *
   * @return array<int, string>
   *   Unique list of used image style IDs.
   */
  private function collectUsedImageStyles(array $image_fields, array $responsive_styles, array $ckeditor_styles): array {
    $used = $image_fields['used_image_styles'] ?? [];

    // Collect image styles used within responsive image styles.
    foreach ($responsive_styles['styles'] ?? [] as $style_data) {
      foreach ($style_data['image_styles_used'] ?? [] as $img_style) {
        $used[] = $img_style;
      }
    }

    // Collect image styles used via CKEditor media embed.
    foreach ($ckeditor_styles['used_image_styles'] ?? [] as $ckeditor_style) {
      $used[] = $ckeditor_style;
    }

    return array_unique($used);
  }

  /**
   * Finds unused image styles and creates result items.
   *
   * @param array<string, mixed> $image_styles
   *   All image style data.
   * @param array<int, string> $used_image_styles
   *   Used image style IDs.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to (passed by reference).
   *
   * @return array<string, mixed>
   *   Unused image styles keyed by style ID.
   */
  private function findUnusedImageStyles(array $image_styles, array $used_image_styles, array &$results): array {
    $unused = [];

    foreach ($image_styles['styles'] ?? [] as $style_id => $style_data) {
      if (!in_array($style_id, $used_image_styles, TRUE)) {
        $unused[$style_id] = $style_data;
        $results[] = $this->createResultItem(
          'notice',
          'UNUSED_IMAGE_STYLE',
          $this->t('Image style "@style" is defined but not used in any display, view, responsive style, CKEditor or other configuration, nor found in text content.', [
            '@style' => $style_data['label'] ?? $style_id,
          ]),
          [
            'style_id' => $style_id,
            'style_label' => $style_data['label'] ?? $style_id,
            'effects_count' => $style_data['effects_count'] ?? 0,
            'style_type' => 'image_style',
          ]
        );
      }
    }

    return $unused;
  }

  /**
   * Finds unused responsive image styles and creates result items.
   *
   * @param array<string, mixed> $responsive_styles
   *   All responsive image style data.
   * @param array<int, string> $used_responsive_styles
   *   Used responsive image style IDs.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to (passed by reference).
   *
   * @return array<string, mixed>
   *   Unused responsive image styles keyed by style ID.
   */
  private function findUnusedResponsiveStyles(array $responsive_styles, array $used_responsive_styles, array &$results): array {
    $unused = [];

    foreach ($responsive_styles['styles'] ?? [] as $style_id => $style_data) {
      if (!in_array($style_id, $used_responsive_styles, TRUE)) {
        $unused[$style_id] = $style_data;
        $results[] = $this->createResultItem(
          'notice',
          'UNUSED_RESPONSIVE_STYLE',
          $this->t('Responsive image style "@style" is defined but not used in any image field.', [
            '@style' => $style_data['label'] ?? $style_id,
          ]),
          [
            'style_id' => $style_id,
            'style_label' => $style_data['label'] ?? $style_id,
            'image_styles_count' => $style_data['image_styles_count'] ?? 0,
            'style_type' => 'responsive_style',
          ]
        );
      }
    }

    return $unused;
  }

  /**
   * Analyzes lazy loading configuration.
   *
   * @param array<string, mixed> $image_fields
   *   Image field analysis data.
   *
   * @return array<string, mixed>
   *   Lazy loading analysis.
   */
  protected function analyzeLazyLoading(array $image_fields): array {
    $with_lazy = (int) ($image_fields['stats']['fields_with_lazy_loading'] ?? 0);
    $without_lazy = (int) ($image_fields['stats']['fields_without_lazy_loading'] ?? 0);
    $total = $with_lazy + $without_lazy;

    $percentage = $total > 0 ? round(($with_lazy / $total) * 100, 1) : 0;

    return [
      'stats' => [
        'with_lazy_loading' => $with_lazy,
        'without_lazy_loading' => $without_lazy,
        'total' => $total,
        'percentage' => $percentage,
      ],
    ];
  }

  /**
   * Points deducted per error.
   */
  protected const POINTS_PER_ERROR = 20;

  /**
   * Points deducted per warning.
   */
  protected const POINTS_PER_WARNING = 10;

  /**
   * Points deducted per notice (unused style).
   */
  protected const POINTS_PER_UNUSED_STYLE = 5;

  /**
   * Calculates scores for image configuration.
   *
   * @param array<string, mixed> $modules_analysis
   *   Module analysis data.
   * @param array<string, mixed> $image_fields
   *   Image field analysis data.
   * @param array<string, mixed> $unused_styles
   *   Unused styles analysis data.
   * @param array<string, mixed> $lazy_loading
   *   Lazy loading analysis data.
   *
   * @return array<string, mixed>
   *   Score data with factors.
   */
  protected function calculateScores(array $modules_analysis, array $image_fields, array $unused_styles, array $lazy_loading): array {
    return [
      'factors' => [
        'modules' => $this->calculateModulesFactor($modules_analysis),
        'image_fields' => $this->calculateImageFieldsFactor($image_fields),
        'unused_styles' => $this->calculateUnusedStylesFactor($unused_styles),
        'lazy_loading' => $this->calculateLazyLoadingFactor($lazy_loading),
      ],
    ];
  }

  /**
   * Calculates the essential modules score factor.
   *
   * @param array<string, mixed> $modules_analysis
   *   The modules analysis data.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateModulesFactor(array $modules_analysis): array {
    $missing_modules = $modules_analysis['stats']['missing_count'] ?? 0;

    return [
      'score' => $missing_modules > 0 ? 0 : 100,
      'weight' => self::SCORE_WEIGHTS['modules'],
      'label' => (string) $this->t('Essential Modules'),
      'description' => $missing_modules > 0
        ? (string) $this->t('Responsive Image module is not installed')
        : (string) $this->t('All essential modules installed'),
    ];
  }

  /**
   * Calculates the image fields score factor.
   *
   * @param array<string, mixed> $image_fields
   *   The image fields analysis data.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateImageFieldsFactor(array $image_fields): array {
    $fields_stats = $image_fields['stats'];
    $errors = $fields_stats['fields_without_style'] ?? 0;
    $warnings = $fields_stats['fields_with_image_style'] ?? 0;
    $ok = $fields_stats['fields_with_responsive'] ?? 0;
    $total = $errors + $warnings + $ok;

    if ($total === 0) {
      return [
        'score' => 100,
        'weight' => self::SCORE_WEIGHTS['image_fields'],
        'label' => (string) $this->t('Image Fields'),
        'description' => (string) $this->t('No image fields to analyze'),
      ];
    }

    return [
      'score' => max(0, 100 - ($errors * self::POINTS_PER_ERROR) - ($warnings * self::POINTS_PER_WARNING)),
      'weight' => self::SCORE_WEIGHTS['image_fields'],
      'label' => (string) $this->t('Image Fields'),
      'description' => $this->buildImageFieldsDescription($errors, $warnings, $ok),
    ];
  }

  /**
   * Builds the description for image fields score.
   *
   * @param int $errors
   *   Number of fields without style.
   * @param int $warnings
   *   Number of fields with non-responsive style.
   * @param int $ok
   *   Number of fields with responsive images.
   *
   * @return string
   *   The description string.
   */
  private function buildImageFieldsDescription(int $errors, int $warnings, int $ok): string {
    if ($errors > 0) {
      return $this->plainText($this->t('@errors without style (-@error_points), @warnings not responsive (-@warning_points)', [
        '@errors' => $errors,
        '@error_points' => $errors * self::POINTS_PER_ERROR,
        '@warnings' => $warnings,
        '@warning_points' => $warnings * self::POINTS_PER_WARNING,
      ]));
    }
    if ($warnings > 0) {
      return $this->plainText($this->t('@warnings not using responsive images (-@points points)', [
        '@warnings' => $warnings,
        '@points' => $warnings * self::POINTS_PER_WARNING,
      ]));
    }
    return $this->plainText($this->t('All @count image fields use responsive images', [
      '@count' => $ok,
    ]));
  }

  /**
   * Calculates the unused styles score factor.
   *
   * @param array<string, mixed> $unused_styles
   *   The unused styles analysis data.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateUnusedStylesFactor(array $unused_styles): array {
    $unused_stats = $unused_styles['stats'] ?? [];
    $total_unused = ($unused_stats['unused_image_styles'] ?? 0) + ($unused_stats['unused_responsive_styles'] ?? 0);

    if ($total_unused === 0) {
      return [
        'score' => 100,
        'weight' => self::SCORE_WEIGHTS['unused_styles'],
        'label' => (string) $this->t('Unused Styles'),
        'description' => (string) $this->t('All styles are in use'),
      ];
    }

    return [
      'score' => max(0, 100 - ($total_unused * self::POINTS_PER_UNUSED_STYLE)),
      'weight' => self::SCORE_WEIGHTS['unused_styles'],
      'label' => (string) $this->t('Unused Styles'),
      'description' => $this->plainText($this->t('@count unused styles (-@points points)', [
        '@count' => $total_unused,
        '@points' => $total_unused * self::POINTS_PER_UNUSED_STYLE,
      ])),
    ];
  }

  /**
   * Calculates the lazy loading score factor.
   *
   * @param array<string, mixed> $lazy_loading
   *   The lazy loading analysis data.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateLazyLoadingFactor(array $lazy_loading): array {
    $lazy_stats = $lazy_loading['stats'] ?? [];
    $lazy_percentage = $lazy_stats['percentage'] ?? 0;
    $with_lazy = $lazy_stats['with_lazy_loading'] ?? 0;
    $lazy_total = $lazy_stats['total'] ?? 0;

    if ($lazy_total === 0) {
      return [
        'score' => 100,
        'weight' => self::SCORE_WEIGHTS['lazy_loading'],
        'label' => (string) $this->t('Lazy Loading'),
        'description' => (string) $this->t('No image fields to analyze'),
      ];
    }

    return [
      'score' => (int) $lazy_percentage,
      'weight' => self::SCORE_WEIGHTS['lazy_loading'],
      'label' => (string) $this->t('Lazy Loading'),
      'description' => $this->buildLazyLoadingDescription($lazy_percentage, $with_lazy, $lazy_total),
    ];
  }

  /**
   * Builds the description for lazy loading score.
   *
   * @param int|float $percentage
   *   The percentage of fields with lazy loading.
   * @param int $with_lazy
   *   Number of fields with lazy loading.
   * @param int $total
   *   Total number of fields.
   *
   * @return string
   *   The description string.
   */
  private function buildLazyLoadingDescription(int|float $percentage, int $with_lazy, int $total): string {
    if ($percentage >= 80) {
      return $this->plainText($this->t('@percent% of fields have lazy loading (@with of @total)', [
        '@percent' => $percentage,
        '@with' => $with_lazy,
        '@total' => $total,
      ]));
    }
    if ($percentage >= 50) {
      return $this->plainText($this->t('@percent% have lazy loading, consider enabling more (@with of @total)', [
        '@percent' => $percentage,
        '@with' => $with_lazy,
        '@total' => $total,
      ]));
    }
    return $this->plainText($this->t('Only @percent% have lazy loading (@with of @total)', [
      '@percent' => $percentage,
      '@with' => $with_lazy,
      '@total' => $total,
    ]));
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'modules' => [
        'label' => $this->t('Modules'),
        'description' => $this->t('Checks essential and recommended modules for optimal image handling.'),
        'file_key' => 'modules',
        'affects_score' => TRUE,
        'score_factor_key' => 'modules',
        'weight' => self::SCORE_WEIGHTS['modules'],
      ],
      'image_styles' => [
        'label' => $this->t('Image Styles'),
        'description' => $this->t('Lists all configured image styles and their effects.'),
        'file_key' => 'image_styles',
        'affects_score' => FALSE,
      ],
      'responsive_styles' => [
        'label' => $this->t('Responsive Image Styles'),
        'description' => $this->t('Lists all configured responsive image styles and their breakpoint mappings.'),
        'file_key' => 'responsive_styles',
        'affects_score' => FALSE,
      ],
      'ckeditor_styles' => [
        'label' => $this->t('CKEditor Image Styles'),
        'description' => $this->t('Image styles available through CKEditor media embed configurations.'),
        'file_key' => 'ckeditor_styles',
        'affects_score' => FALSE,
      ],
      'unused_styles' => [
        'label' => $this->t('Unused Styles'),
        'description' => $this->t('Lists image styles and responsive styles that are defined but not used.'),
        'file_key' => 'unused_styles',
        'affects_score' => TRUE,
        'score_factor_key' => 'unused_styles',
        'weight' => self::SCORE_WEIGHTS['unused_styles'],
      ],
      'lazy_loading' => [
        'label' => $this->t('Lazy Loading'),
        'description' => $this->t('Analyzes lazy loading configuration for image fields.'),
        'file_key' => 'lazy_loading',
        'affects_score' => TRUE,
        'score_factor_key' => 'lazy_loading',
        'weight' => self::SCORE_WEIGHTS['lazy_loading'],
      ],
      'image_fields' => [
        'label' => $this->t('Image Field Analysis'),
        'description' => $this->t('Analyzes image field formatters across all view modes to ensure they use responsive images.'),
        'file_key' => 'image_fields',
        'affects_score' => FALSE,
      ],
      'image_fields_issues' => [
        'label' => $this->t('Image Field Issues'),
        'description' => $this->t('Filterable list of image field configuration issues.'),
        'file_key' => 'image_fields_issues',
        'affects_score' => TRUE,
        'score_factor_key' => 'image_fields',
        'weight' => self::SCORE_WEIGHTS['image_fields'],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    return match ($check_id) {
      'modules' => $this->getModulesContent($data),
      'image_styles' => $this->getImageStylesContent($data),
      'responsive_styles' => $this->getResponsiveStylesContent($data),
      'ckeditor_styles' => $this->getCkeditorStylesContent($data),
      'unused_styles' => $this->getUnusedStylesContent($data),
      'lazy_loading' => $this->getLazyLoadingContent($data),
      'image_fields' => $this->getImageFieldsContent($data),
      'image_fields_issues' => $this->getImageFieldsIssuesContent($data),
      default => [],
    };
  }

  /**
   * Gets the modules content (without section wrapper).
   *
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   Render array for modules content.
   */
  protected function getModulesContent(array $data): array {
    $modules_data = $data['data']['modules'] ?? [];

    $headers = [
      $this->ui->header('', 'center', '40px'),
      $this->ui->header('', 'center'),
      (string) $this->t('Module'),
      (string) $this->t('Description'),
    ];

    $rows = [];
    $categories = $this->getModuleCategoryConfig();

    foreach ($categories as $category_key => $config) {
      foreach ($modules_data[$category_key] ?? [] as $module => $info) {
        $rows[] = $this->buildModuleCategoryRow($module, $info, $config);
      }
    }

    return $this->ui->table($headers, $rows, [
      'empty' => (string) $this->t('No modules to display.'),
    ]);
  }

  /**
   * Gets the configuration for each module category.
   *
   * @return array<string, array<string, string|null>>
   *   Category key => config with icon, badge_label, badge_variant, severity.
   */
  private function getModuleCategoryConfig(): array {
    return [
      'essential_installed' => [
        'icon' => 'check',
        'badge_label' => (string) $this->t('Essential'),
        'badge_variant' => 'success',
        'severity' => NULL,
      ],
      'essential_missing' => [
        'icon' => 'cross',
        'badge_label' => (string) $this->t('Essential'),
        'badge_variant' => 'error',
        'severity' => 'error',
      ],
      'recommended_installed' => [
        'icon' => 'check',
        'badge_label' => (string) $this->t('Recommended'),
        'badge_variant' => 'success',
        'severity' => NULL,
      ],
      'recommended_missing' => [
        'icon' => 'cross',
        'badge_label' => (string) $this->t('Recommended'),
        'badge_variant' => 'info',
        'severity' => 'notice',
      ],
    ];
  }

  /**
   * Builds a single module row for a given category configuration.
   *
   * @param string $module
   *   The module machine name.
   * @param array<string, string> $info
   *   Module info with 'label' and 'description'.
   * @param array<string, string|null> $config
   *   Category config with icon, badge_label, badge_variant, severity.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildModuleCategoryRow(string $module, array $info, array $config): array {
    return $this->ui->row([
      $this->ui->cell($this->ui->icon((string) $config['icon']), ['align' => 'center']),
      $this->ui->cell($this->ui->badge((string) $config['badge_label'], (string) $config['badge_variant']), ['align' => 'center']),
      $this->ui->itemName($info['label'], $module),
      $info['description'],
    ], $config['severity']);
  }

  /**
   * Gets the image styles content (without section wrapper).
   *
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   Render array for image styles content.
   */
  protected function getImageStylesContent(array $data): array {
    $styles = $data['data']['image_styles']['styles'] ?? [];
    $summary = $data['data']['image_styles_summary'] ?? [];

    $headers = [
      (string) $this->t('Name'),
      (string) $this->t('Machine name'),
      (string) $this->t('Effects'),
      $this->ui->header((string) $this->t('Display Modes'), 'center'),
      $this->ui->header((string) $this->t('Responsive'), 'center'),
      $this->ui->header((string) $this->t('CKEditor'), 'center'),
      $this->ui->header((string) $this->t('Result'), 'center'),
    ];

    $rows = [];
    foreach ($styles as $style) {
      $rows[] = $this->buildImageStyleRow(
        $style,
        $summary[$style['id']] ?? NULL
      );
    }

    return $this->ui->table($headers, $rows, [
      'empty' => (string) $this->t('No image styles found.'),
    ]);
  }

  /**
   * Builds a table row for a single image style.
   *
   * @param array<string, mixed> $style
   *   The image style data.
   * @param array<string, mixed>|null $style_summary
   *   The style summary data.
   *
   * @return array<string, mixed>
   *   The row render array.
   */
  private function buildImageStyleRow(
    array $style,
    ?array $style_summary,
  ): array {
    $effects_list = $this->buildEffectsList($style['effects'] ?? []);
    $in_displays = $this->buildUsageCell(
      $style_summary['in_displays'] ?? FALSE
    );
    $in_responsive = $this->buildUsageCell(
      $style_summary['in_responsive'] ?? NULL
    );
    $in_ckeditor = $this->buildUsageCell(
      $style_summary['in_ckeditor'] ?? NULL
    );
    $is_used = $style_summary['is_used'] ?? FALSE;
    $likely_used = !$is_used && !empty($style_summary['likely_used']);

    $result_cell = $this->ui->cell(
      $likely_used
        ? $this->ui->badge((string) $this->t('Possibly used'), 'info')
        : $this->buildUsageBadge($is_used),
      ['align' => 'center']
    );

    return $this->ui->row([
      Html::escape((string) $style['label']),
      Html::escape((string) $style['id']),
      $effects_list,
      $in_displays,
      $in_responsive,
      $in_ckeditor,
      $result_cell,
    ], $is_used || $likely_used ? NULL : 'notice');
  }

  /**
   * Builds the effects list string for an image style.
   *
   * @param array<string, mixed> $effects
   *   The effects array.
   *
   * @return string
   *   Comma-separated effects or 'No effects'.
   */
  private function buildEffectsList(array $effects): string {
    $labels = [];
    foreach ($effects as $effect) {
      $labels[] = Html::escape((string) $effect['label']);
    }
    return implode(', ', $labels)
      ?: (string) $this->t('No effects');
  }

  /**
   * Builds a usage badge based on whether the style is used.
   *
   * @param bool $is_used
   *   Whether the style is used.
   *
   * @return string
   *   The badge markup.
   */
  private function buildUsageBadge(bool $is_used): string {
    return $is_used
      ? $this->ui->badge((string) $this->t('Used'), 'success')
      : $this->ui->badge((string) $this->t('Unused'), 'warning');
  }

  /**
   * Builds a usage indicator cell for the Image Styles summary table.
   *
   * @param bool|null $used
   *   TRUE if used, FALSE if not used, NULL if not applicable (module missing).
   *
   * @return array<string, mixed>
   *   A cell render array with the appropriate indicator.
   */
  protected function buildUsageCell(bool|null $used): array {
    if ($used === NULL) {
      return $this->ui->cell(
        $this->ui->badge((string) $this->t('N/A'), 'info'),
        ['align' => 'center']
      );
    }

    if ($used) {
      return $this->ui->cell(
        $this->ui->icon('check'),
        ['align' => 'center', 'status' => 'ok']
      );
    }

    return $this->ui->cell(
      $this->ui->icon('cross'),
      ['align' => 'center']
    );
  }

  /**
   * Gets the responsive image styles content (without section wrapper).
   *
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   Render array for responsive styles content.
   */
  protected function getResponsiveStylesContent(array $data): array {
    $styles = $data['data']['responsive_styles']['styles'] ?? [];

    if (!$this->moduleHandler->moduleExists('responsive_image')) {
      return $this->ui->message(
        (string) $this->t('The Responsive Image module is not installed. Install it to enable responsive image styles.'),
        'warning'
      );
    }

    $headers = [
      (string) $this->t('Name'),
      (string) $this->t('Machine name'),
      $this->ui->header((string) $this->t('Styles count'), 'center'),
      (string) $this->t('Breakpoint configuration'),
    ];

    $rows = [];
    foreach ($styles as $style) {
      // Build list items for breakpoint: image_style format.
      $mapping_items = [];
      foreach ($style['mappings'] ?? [] as $mapping) {
        $mapping_items[] = $mapping['breakpoint'] . ': ' . $mapping['image_style'];
      }

      // Add fallback as a separate item.
      if (!empty($style['fallback_image_style'])) {
        $mapping_items[] = $this->plainText($this->t('Fallback: @style', [
          '@style' => $style['fallback_image_style'],
        ]));
      }

      $rows[] = $this->ui->row([
        Html::escape((string) $style['label']),
        Html::escape((string) $style['id']),
        $this->ui->cell((string) ($style['image_styles_count'] ?? 0), ['align' => 'center']),
        implode('<br>', array_map('htmlspecialchars', $mapping_items)),
      ]);
    }

    return $this->ui->table($headers, $rows, [
      'empty' => (string) $this->t('No responsive image styles found. Consider creating responsive image styles for better performance.'),
    ]);
  }

  /**
   * Gets the CKEditor image styles content.
   *
   * Shows which image styles are available through CKEditor media embed
   * by analyzing filter format configurations and media view displays.
   *
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   Render array for CKEditor styles content.
   */
  protected function getCkeditorStylesContent(array $data): array {
    $ckeditor_data = $data['data']['ckeditor_styles'] ?? [];
    $stats = $ckeditor_data['stats'] ?? [];

    $missing_message = $this->buildCkeditorMissingModulesMessage($stats);
    if ($missing_message !== NULL) {
      return $missing_message;
    }

    $entries = $ckeditor_data['entries'] ?? [];

    if (empty($entries)) {
      return $this->ui->message(
        (string) $this->t('No image styles are configured through CKEditor media embed. This means either no filter formats have the media_embed filter enabled, or the media view displays for the allowed view modes do not use image formatters.'),
        'info'
      );
    }

    return $this->buildCkeditorStylesTable($entries, $stats);
  }

  /**
   * Builds a missing modules message for CKEditor styles analysis.
   *
   * @param array<string, mixed> $stats
   *   The CKEditor stats data containing module availability flags.
   *
   * @return array<string, mixed>|null
   *   A render array with the info message if modules are missing, or NULL.
   */
  private function buildCkeditorMissingModulesMessage(array $stats): ?array {
    $has_ckeditor = $stats['has_ckeditor'] ?? FALSE;
    $has_media = $stats['has_media'] ?? FALSE;

    if ($has_ckeditor && $has_media) {
      return NULL;
    }

    $missing = [];
    if (!$has_ckeditor) {
      $missing[] = 'CKEditor 5';
    }
    if (!$has_media) {
      $missing[] = 'Media';
    }

    return $this->ui->message(
      (string) $this->t('The @modules module(s) are not installed. This analysis requires CKEditor 5 and Media modules to detect image styles used in rich text editors.', [
        '@modules' => implode(' and ', $missing),
      ]),
      'info'
    );
  }

  /**
   * Builds the CKEditor image styles table with summary.
   *
   * @param array<string, mixed> $entries
   *   The CKEditor style entries to display.
   * @param array<string, mixed> $stats
   *   The CKEditor stats data for the summary message.
   *
   * @return array<string, mixed>
   *   Render array containing a summary message and styles table.
   */
  private function buildCkeditorStylesTable(array $entries, array $stats): array {
    $headers = [
      (string) $this->t('Image Style'),
      (string) $this->t('Filter Format'),
      (string) $this->t('View Mode'),
      (string) $this->t('Media Bundle'),
      (string) $this->t('Field'),
      (string) $this->t('Formatter'),
    ];

    $rows = [];
    foreach ($entries as $entry) {
      $rows[] = $this->ui->row([
        $this->ui->itemName($entry['image_style_label'], $entry['image_style_id']),
        $this->ui->itemName($entry['format_label'], $entry['format_id']),
        Html::escape((string) $entry['view_mode']),
        Html::escape((string) $entry['media_bundle']),
        Html::escape((string) $entry['field_name']),
        Html::escape((string) $entry['formatter_type']),
      ]);
    }

    $content = [];
    $content['summary'] = $this->ui->message(
      (string) $this->t('@count image style(s) are available through @formats filter format(s) via CKEditor media embed.', [
        '@count' => $stats['total_styles_used'],
        '@formats' => $stats['total_formats'],
      ]),
      'info'
    );
    $content['table'] = $this->ui->table($headers, $rows);

    return $content;
  }

  /**
   * Gets the image fields content (without section wrapper).
   *
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   Render array for image fields content.
   */
  protected function getImageFieldsContent(array $data): array {
    $fields_data = $data['data']['image_fields']['fields'] ?? [];

    if (empty($fields_data)) {
      return $this->ui->message(
        (string) $this->t('No image fields found.'),
        'info'
      );
    }

    // Build nested content for entity types.
    $content = [];

    // Build grouped details by entity type.
    foreach ($fields_data as $entity_type_id => $entity_type_data) {
      $entity_content = [];

      // Build grouped details by bundle.
      foreach ($entity_type_data['bundles'] as $bundle_id => $bundle_data) {
        $headers = [
          (string) $this->t('Field'),
          (string) $this->t('View mode'),
          (string) $this->t('Formatter'),
          (string) $this->t('Style'),
          (string) $this->t('Status'),
        ];

        $rows = [];
        foreach ($bundle_data['fields'] as $field) {
          $severity = match ($field['severity']) {
            'error' => 'error',
            'warning' => 'warning',
            default => NULL,
          };

          $style_display = match ($field['status']) {
            'responsive' => Html::escape((string) ($field['responsive_style'] ?? '-')),
            'styled' => Html::escape((string) ($field['image_style'] ?? '-')),
            'no_style' => (string) $this->t('Original'),
            default => '-',
          };

          $status_badge = match ($field['severity']) {
            'error' => $this->ui->badge((string) $this->t('Error'), 'error'),
            'warning' => $this->ui->badge((string) $this->t('Warning'), 'warning'),
            'ok' => $this->ui->badge((string) $this->t('OK'), 'success'),
            default => '-',
          };

          $status_cell = match ($field['severity']) {
            'error' => $this->ui->cell($status_badge, ['status' => 'error']),
            'warning' => $this->ui->cell($status_badge, ['status' => 'warning']),
            'ok' => $this->ui->cell($status_badge, ['status' => 'ok']),
            default => '-',
          };

          $rows[] = $this->ui->row([
            Html::escape((string) $field['field_label']),
            Html::escape((string) $field['view_mode_label']),
            Html::escape((string) $field['formatter_type']),
            $style_display,
            $status_cell,
          ], $severity);
        }

        $bundle_severity = $this->determineSeverity($bundle_data['errors'], $bundle_data['warnings']);

        $entity_content[$bundle_id] = $this->ui->section(
          Html::escape((string) $bundle_data['label']) . $this->buildCounterSuffix($bundle_data['errors'], $bundle_data['warnings']),
          $this->ui->table($headers, $rows),
          [
            'open' => $bundle_data['errors'] > 0,
            'severity' => $bundle_severity,
          ]
        );
      }

      $entity_severity = $this->determineSeverity($entity_type_data['errors'], $entity_type_data['warnings']);

      $content[$entity_type_id] = $this->ui->section(
        Html::escape((string) $entity_type_data['label']) . $this->buildCounterSuffix($entity_type_data['errors'], $entity_type_data['warnings']),
        $entity_content,
        [
          'open' => $entity_type_data['errors'] > 0,
          'severity' => $entity_severity,
        ]
      );
    }

    return $content;
  }

  /**
   * Determines severity based on error and warning counts.
   *
   * @param int $errors
   *   Number of errors.
   * @param int $warnings
   *   Number of warnings.
   *
   * @return string|null
   *   Severity level or NULL if no issues.
   */
  protected function determineSeverity(int $errors, int $warnings): ?string {
    if ($errors > 0) {
      return 'error';
    }
    if ($warnings > 0) {
      return 'warning';
    }
    return NULL;
  }

  /**
   * Builds a counter suffix string for titles.
   *
   * @param int $errors
   *   Number of errors.
   * @param int $warnings
   *   Number of warnings.
   *
   * @return string
   *   Formatted counter suffix.
   */
  protected function buildCounterSuffix(int $errors, int $warnings): string {
    $parts = [];

    if ($errors > 0) {
      $parts[] = $this->t('@count errors', ['@count' => $errors]);
    }
    if ($warnings > 0) {
      $parts[] = $this->t('@count warnings', ['@count' => $warnings]);
    }

    if (empty($parts)) {
      return '';
    }

    return ' (' . implode(', ', $parts) . ')';
  }

  /**
   * Gets the unused styles content.
   *
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   Render array for unused styles content.
   */
  protected function getUnusedStylesContent(array $data): array {
    $unused_data = $data['data']['unused_styles'] ?? [];
    $unused_image = $unused_data['unused_image_styles'] ?? [];
    $unused_responsive = $unused_data['unused_responsive_styles'] ?? [];
    $likely_used = $unused_data['likely_used_image_styles'] ?? [];

    $content = [];
    if (empty($unused_image) && empty($unused_responsive)) {
      $content['all_used'] = $this->ui->message(
        (string) $this->t('All defined image styles and responsive styles are in use.'),
        'success'
      );
    }
    $content['image_styles'] = $this->buildUnusedImageStylesSection(
      $unused_image
    );
    $content['responsive_styles'] = $this->buildUnusedResponsiveStylesSection(
      $unused_responsive
    );
    $content['likely_used'] = $this->buildLikelyUsedImageStylesSection(
      $likely_used,
      $data['data']['image_styles']['styles'] ?? []
    );
    if (!empty($unused_image) || !empty($unused_responsive)) {
      $content['note'] = $this->ui->message(
        (string) $this->t('Unused styles can be removed to simplify configuration. However, check if they are used in custom code before deleting.'),
        'info'
      );
    }

    return array_filter($content);
  }

  /**
   * Builds the section of image styles that are likely in use.
   *
   * @param array<string, array<string, string>> $likely_used
   *   Likely used styles from findLikelyUsedImageStyles().
   * @param array<string, mixed> $styles
   *   All image style data, keyed by style ID.
   *
   * @return array<string, mixed>|null
   *   The section render array or NULL if empty.
   */
  private function buildLikelyUsedImageStylesSection(array $likely_used, array $styles): ?array {
    if (empty($likely_used)) {
      return NULL;
    }

    $headers = [
      (string) $this->t('Name'),
      (string) $this->t('Machine name'),
      (string) $this->t('Reason'),
    ];

    $rows = [];
    foreach ($likely_used as $style_id => $info) {
      $reason = ($info['reason'] ?? '') === 'extension'
        ? $this->t('Provided by the installed extension @extension', ['@extension' => $info['source'] ?? ''])
        : $this->t('URLs found in the text field @field', ['@field' => $info['source'] ?? '']);
      $rows[] = $this->ui->row([
        Html::escape((string) ($styles[$style_id]['label'] ?? $style_id)),
        Html::escape((string) $style_id),
        (string) $reason,
      ]);
    }

    return $this->ui->section(
      (string) $this->t('Possibly Used Image Styles (@count)', [
        '@count' => count($likely_used),
      ]),
      $this->ui->table($headers, $rows),
      ['severity' => 'info']
    );
  }

  /**
   * Builds the unused image styles section.
   *
   * @param array<string, mixed> $unused_image
   *   The unused image styles data.
   *
   * @return array<string, mixed>|null
   *   The section render array or NULL if empty.
   */
  private function buildUnusedImageStylesSection(
    array $unused_image,
  ): ?array {
    if (empty($unused_image)) {
      return NULL;
    }

    $headers = [
      (string) $this->t('Name'),
      (string) $this->t('Machine name'),
      $this->ui->header(
        (string) $this->t('Effects'),
        'center'
      ),
    ];

    $rows = [];
    foreach ($unused_image as $style_id => $style_data) {
      $rows[] = $this->ui->row([
        Html::escape((string) ($style_data['label'] ?? $style_id)),
        Html::escape((string) $style_id),
        $this->ui->cell(
          (string) ($style_data['effects_count'] ?? 0),
          ['align' => 'center']
        ),
      ], 'notice');
    }

    return $this->ui->section(
      (string) $this->t('Unused Image Styles (@count)', [
        '@count' => count($unused_image),
      ]),
      $this->ui->table($headers, $rows),
      ['severity' => 'notice']
    );
  }

  /**
   * Builds the unused responsive styles section.
   *
   * @param array<string, mixed> $unused_responsive
   *   The unused responsive styles data.
   *
   * @return array<string, mixed>|null
   *   The section render array or NULL if empty.
   */
  private function buildUnusedResponsiveStylesSection(
    array $unused_responsive,
  ): ?array {
    if (empty($unused_responsive)) {
      return NULL;
    }

    $headers = [
      (string) $this->t('Name'),
      (string) $this->t('Machine name'),
      $this->ui->header(
        (string) $this->t('Styles count'),
        'center'
      ),
    ];

    $rows = [];
    foreach ($unused_responsive as $style_id => $style_data) {
      $rows[] = $this->ui->row([
        Html::escape((string) ($style_data['label'] ?? $style_id)),
        Html::escape((string) $style_id),
        $this->ui->cell(
          (string) ($style_data['image_styles_count'] ?? 0),
          ['align' => 'center']
        ),
      ], 'notice');
    }

    return $this->ui->section(
      (string) $this->t('Unused Responsive Styles (@count)', [
        '@count' => count($unused_responsive),
      ]),
      $this->ui->table($headers, $rows),
      ['severity' => 'notice']
    );
  }

  /**
   * Gets the lazy loading content.
   *
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   Render array for lazy loading content.
   */
  protected function getLazyLoadingContent(array $data): array {
    $lazy_stats = $data['stats']['lazy_loading'] ?? [];
    $with_lazy = $lazy_stats['with_lazy_loading'] ?? 0;
    $without_lazy = $lazy_stats['without_lazy_loading'] ?? 0;
    $total = $lazy_stats['total'] ?? 0;
    $percentage = $lazy_stats['percentage'] ?? 0;

    if ($total === 0) {
      return $this->ui->message(
        (string) $this->t('No image fields to analyze for lazy loading.'),
        'info'
      );
    }

    $content = [];
    $content['summary'] = $this->buildLazyLoadingMessage(
      $percentage,
      $with_lazy,
      $total
    );
    $content['table'] = $this->buildLazyLoadingTable(
      $with_lazy,
      $without_lazy,
      $percentage
    );
    $content['note'] = $this->ui->message(
      (string) $this->t('Lazy loading defers loading of off-screen images until they are needed, improving initial page load time. In Drupal 10+, you can enable lazy loading in the image formatter settings.'),
      'info'
    );

    return $content;
  }

  /**
   * Builds the lazy loading summary message.
   *
   * @param float|int $percentage
   *   The percentage of fields with lazy loading.
   * @param int $with_lazy
   *   Number of fields with lazy loading.
   * @param int $total
   *   Total number of fields.
   *
   * @return array<string, mixed>
   *   The message render array.
   */
  private function buildLazyLoadingMessage(
    float|int $percentage,
    int $with_lazy,
    int $total,
  ): array {
    $args = [
      '@percent' => $percentage,
      '@with' => $with_lazy,
      '@total' => $total,
    ];

    if ($percentage >= 80) {
      return $this->ui->message(
        (string) $this->t('Good! @percent% of image fields have lazy loading enabled (@with of @total).', $args),
        'success'
      );
    }

    if ($percentage >= 50) {
      return $this->ui->message(
        (string) $this->t('@percent% of image fields have lazy loading enabled (@with of @total). Consider enabling it for more fields.', $args),
        'warning'
      );
    }

    return $this->ui->message(
      (string) $this->t('Only @percent% of image fields have lazy loading enabled (@with of @total). Lazy loading improves page performance.', $args),
      'warning'
    );
  }

  /**
   * Builds the lazy loading stats table.
   *
   * @param int $with_lazy
   *   Number of fields with lazy loading.
   * @param int $without_lazy
   *   Number of fields without lazy loading.
   * @param float|int $percentage
   *   The percentage of fields with lazy loading.
   *
   * @return array<string, mixed>
   *   The table render array.
   */
  private function buildLazyLoadingTable(
    int $with_lazy,
    int $without_lazy,
    float|int $percentage,
  ): array {
    $headers = [
      (string) $this->t('Configuration'),
      $this->ui->header((string) $this->t('Count'), 'center'),
      $this->ui->header((string) $this->t('Percentage'), 'center'),
    ];

    $rows = [
      $this->ui->row([
        (string) $this->t('With lazy loading'),
        $this->ui->cell(
          (string) $with_lazy,
          ['align' => 'center']
        ),
        $this->ui->cell($percentage . '%', [
          'align' => 'center',
          'status' => $percentage >= 80 ? 'ok' : NULL,
        ]),
      ]),
      $this->ui->row([
        (string) $this->t('Without lazy loading'),
        $this->ui->cell(
          (string) $without_lazy,
          ['align' => 'center']
        ),
        $this->ui->cell(
          round(100 - $percentage, 1) . '%',
          [
            'align' => 'center',
            'status' => $without_lazy > 0 ? 'warning' : NULL,
          ]
        ),
      ], $without_lazy > 0 ? 'warning' : NULL),
    ];

    return $this->ui->table($headers, $rows);
  }

  /**
   * Gets the image fields issues content as a faceted list.
   *
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   Render array for image fields issues list.
   */
  protected function getImageFieldsIssuesContent(array $data): array {
    $results = $data['_files']['image_fields_issues']['results'] ?? [];

    // Filter only image field issues.
    $image_field_results = array_filter($results, function ($result) {
      $code = $result['code'] ?? '';
      return in_array(
        $code,
        ['IMAGE_WITHOUT_STYLE', 'IMAGE_NOT_RESPONSIVE'],
        TRUE
      );
    });

    if (empty($image_field_results)) {
      return $this->ui->message(
        (string) $this->t('No image field configuration issues found.'),
        'success'
      );
    }

    $custom_filters = $this->buildImageFieldFilters();
    $issues = $this->buildImageFieldIssues($image_field_results);

    return $this->ui->issueList(
      $issues,
      (string) $this->t('No image field issues found.'),
      $custom_filters
    );
  }

  /**
   * Builds custom filters for the image fields faceted list.
   *
   * @return array<string, mixed>
   *   The custom filters array.
   */
  private function buildImageFieldFilters(): array {
    return [
      'entity-type' => [
        'label' => (string) $this->t('Entity Type'),
        'attribute' => 'data-entity-type',
      ],
      'bundle' => [
        'label' => (string) $this->t('Bundle'),
        'attribute' => 'data-bundle',
      ],
      'view-mode' => [
        'label' => (string) $this->t('View Mode'),
        'attribute' => 'data-view-mode',
      ],
      'field-name' => [
        'label' => (string) $this->t('Field'),
        'attribute' => 'data-field-name',
      ],
    ];
  }

  /**
   * Builds issue items from image field results.
   *
   * @param array<string, mixed> $results
   *   The filtered image field results.
   *
   * @return array<int, array<string, mixed>>
   *   Array of issue render arrays.
   */
  private function buildImageFieldIssues(array $results): array {
    $issues = [];

    foreach ($results as $result) {
      $issues[] = $this->ui->issue($this->buildImageFieldIssueData($result));
    }

    return $issues;
  }

  /**
   * Builds issue data for a single image field result.
   *
   * @param array<string, mixed> $result
   *   The result item.
   *
   * @return array<string, mixed>
   *   Issue data array for ui->issue().
   */
  private function buildImageFieldIssueData(array $result): array {
    $details = $result['details'] ?? [];
    $code = $result['code'] ?? '';

    return [
      'severity' => $result['severity'] ?? 'warning',
      'code' => $code,
      'label' => $result['message'] ?? '',
      'file' => $details['entity_type_label'] . ':' . $details['bundle_label'],
      'line' => NULL,
      'description' => $this->getIssueDescription($code),
      'tags' => $this->buildImageFieldIssueTags($code),
      'custom_data' => [
        'entity-type' => $details['entity_type'] ?? '',
        'bundle' => $details['bundle'] ?? '',
        'view-mode' => $details['view_mode'] ?? '',
        'field-name' => $details['field_name'] ?? '',
      ],
    ];
  }

  /**
   * Builds tags for an image field issue based on its code.
   *
   * @param string $code
   *   The issue code.
   *
   * @return list<string>
   *   Array of tags.
   */
  private function buildImageFieldIssueTags(string $code): array {
    $tags = ['performance'];
    if ($code === 'IMAGE_WITHOUT_STYLE') {
      $tags[] = 'best_practice';
    }
    return $tags;
  }

  /**
   * Gets the description for an issue code.
   *
   * @param string $code
   *   The issue code.
   *
   * @return string
   *   The issue description.
   */
  protected function getIssueDescription(string $code): string {
    return match ($code) {
      'IMAGE_WITHOUT_STYLE' => (string) $this->t('This image field displays the original uploaded image without any resizing or optimization. This can cause serious performance issues as large images are loaded at full size. Configure an image style or responsive image style for this field.'),
      'IMAGE_NOT_RESPONSIVE' => (string) $this->t('This image field uses a fixed image style instead of a responsive image style. Responsive images serve appropriately sized images based on the viewport, improving performance on mobile devices. Consider switching to a responsive image formatter.'),
      default => '',
    };
  }

}
